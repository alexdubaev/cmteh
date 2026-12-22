<?php

declare(strict_types=1);

namespace Cmteh;

use DOMDocument;
use DOMElement;
use DOMNode;
use DOMXPath;

/**
 * Removes service text and unverified promises from product descriptions.
 * Markers are case-insensitive and cover word forms and descriptions cut off mid-word by the old import.
 */
final class ProductTextCleaner
{
    /** Everything from the marker to the end of its block is generated working text. */
    private const TAIL_MARKERS = [
        'service' => '/УНИКАЛЬНЫЕ\s+ФАКТЫ\s+ИЗ\s+ВХОДНЫХ\s+ДАН/iu',
    ];

    /** A comma clause is cut, the rest of the sentence stays. Without a clause the sentence is dropped. */
    private const CLAUSE_MARKERS = [
        'price' => '/,\s*(?:с\s+ощутимой\s+разницей\s+в\s+стоимости|при\s+более\s+доступной\s+цене)[^,.;!?]*/iu',
    ];

    /** The whole sentence or list item is dropped. */
    private const SENTENCE_MARKERS = [
        'stock' => '/в\s+наличии|на\s+склад(?:е|ах)\b|в\s+складс|складск\w*\s+(?:наличи|запас)|присутствует\s+на\s+склад/iu',
        'shipping' => '/отгрузк|отгруж|(?:быстр|оперативн|немедленн)\w*\s+(?:поставк|отгруз|достав)|доступн\w*\s+(?:для|к)\s+(?:быстр|оперативн|немедленн)/iu',
        'delivery' => '/доставк\w*\s+по\s+(?:России|РФ)|поставк\w*\s+по\s+(?:России|РФ)|\b1\s*[–—-]\s*2\s+дн/iu',
        'term' => '/в\s+день\s+(?:заказа|обращения)|срок\w*\s+(?:поставк|отгрузк|доставк)/iu',
        'price' => '/ощутим\w*\s+разниц|более\s+доступн\w*\s+цен|разниц\w*\s+в\s+стоимост/iu',
        'customers' => '/работаем\s+с\s+сервисн|снабжение\s+агропредприятий|поставки\s+для\s+торговых|инженерные\s+консультации/iu',
        'guarantee' => '/гаранти/iu',
    ];

    private const BLOCKS = ['p', 'li', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'div', 'td', 'th', 'dd', 'blockquote'];

    /** @return array{html: string, removed: list<array{type: string, text: string}>} */
    public static function clean(string $html): array
    {
        if ($html === '' || !self::mentions(strip_tags($html))) {
            return ['html' => $html, 'removed' => []];
        }
        $document = new DOMDocument();
        $document->loadHTML('<!doctype html><html><head><meta charset="UTF-8"></head><body>' . $html . '</body></html>',
            LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        $body = $document->getElementsByTagName('body')->item(0);
        if ($body === null) {
            return ['html' => $html, 'removed' => []];
        }
        $removed = [];
        $xpath = new DOMXPath($document);
        $query = '//' . implode('|//', self::BLOCKS);
        foreach (iterator_to_array($xpath->query($query)) as $block) {
            if (!$block instanceof DOMElement || self::hasBlockChild($block) || $block->parentNode === null) {
                continue;
            }
            $text = trim(preg_replace('/\s+/u', ' ', $block->textContent) ?? '');
            if (!self::mentions($text)) {
                continue;
            }
            [$kept, $found] = self::cleanText($text);
            array_push($removed, ...$found);
            if ($kept === '') {
                self::removeWithEmptyParents($block, $body);
                continue;
            }
            while ($block->firstChild !== null) {
                $block->removeChild($block->firstChild);
            }
            $block->appendChild($document->createTextNode($kept));
        }
        if ($removed === []) {
            return ['html' => $html, 'removed' => []];
        }
        $result = '';
        foreach ($body->childNodes as $child) {
            $result .= $document->saveHTML($child);
        }

        return ['html' => trim($result), 'removed' => $removed];
    }

    /** @return array{0: string, 1: list<array{type: string, text: string}>} */
    public static function cleanText(string $text): array
    {
        $removed = [];
        foreach (self::TAIL_MARKERS as $type => $pattern) {
            if (preg_match($pattern, $text, $match, PREG_OFFSET_CAPTURE)) {
                $removed[] = ['type' => $type, 'text' => trim(substr($text, $match[0][1]))];
                $text = substr($text, 0, $match[0][1]);
            }
        }
        $sentences = preg_split('/(?<=[.!?…])\s+/u', trim($text), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $kept = [];
        foreach ($sentences as $sentence) {
            $original = $sentence;
            foreach (self::CLAUSE_MARKERS as $type => $pattern) {
                if (preg_match($pattern, $sentence)) {
                    $sentence = preg_replace($pattern, '', $sentence) ?? $sentence;
                    $removed[] = ['type' => $type, 'text' => trim(mb_substr($original, 0, 220))];
                }
            }
            $type = self::sentenceType($sentence);
            if ($type !== null) {
                if ($sentence === $original) {
                    $removed[] = ['type' => $type, 'text' => trim($original)];
                }
                continue;
            }
            if ($sentence !== $original && !preg_match('/[.!?…]$/u', $sentence)) {
                $sentence .= '.';
            }
            $kept[] = $sentence;
        }
        $result = trim(implode(' ', $kept));

        return [preg_match('/[\p{L}\p{N}]/u', $result) ? $result : '', $removed];
    }

    /** Marker types found in a text, for preview and tests. */
    public static function types(string $text): array
    {
        $types = [];
        foreach ([self::TAIL_MARKERS, self::CLAUSE_MARKERS, self::SENTENCE_MARKERS] as $set) {
            foreach ($set as $type => $pattern) {
                if (preg_match($pattern, $text)) {
                    $types[$type] = true;
                }
            }
        }

        return array_keys($types);
    }

    public static function mentions(string $text): bool
    {
        return self::types($text) !== [];
    }

    private static function sentenceType(string $sentence): ?string
    {
        foreach (self::SENTENCE_MARKERS as $type => $pattern) {
            if (preg_match($pattern, $sentence)) {
                return $type;
            }
        }

        return null;
    }

    private static function hasBlockChild(DOMElement $element): bool
    {
        foreach ($element->getElementsByTagName('*') as $child) {
            if (in_array(strtolower($child->tagName), self::BLOCKS, true)) {
                return true;
            }
        }

        return false;
    }

    private static function removeWithEmptyParents(DOMNode $node, DOMNode $stop): void
    {
        while ($node->parentNode !== null && $node !== $stop) {
            $parent = $node->parentNode;
            $parent->removeChild($node);
            if ($parent === $stop || trim($parent->textContent) !== '' || !in_array(strtolower($parent->nodeName), ['li', 'ul', 'ol', 'div', 'span'], true)) {
                return;
            }
            $node = $parent;
        }
    }
}
