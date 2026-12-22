<?php

declare(strict_types=1);

use Cmteh\Database;

/*
 * Publishes (or unpublishes) one article through the regular catalog import.
 *   php publish-article.php --config=/path/config.php --file=article.md [--image=cover.jpg] --preview
 *   php publish-article.php --config=/path/config.php --file=article.md [--image=cover.jpg] --apply --confirm=SHA256 [--run-key=KEY]
 *   php publish-article.php --config=/path/config.php --slug=article-slug --unpublish --preview|--apply --confirm=SHA256
 * The file is Markdown or HTML with a front matter block (title, slug, date, description, status, author, image, image_alt, seo_title).
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

const ARTICLE_MAX_BYTES = 1048576;
const ARTICLE_IMAGE_BYTES = 5242880;

function fail(string $message, int $code = 1): never
{
    fwrite(STDERR, $message . PHP_EOL);
    exit($code);
}

/** @return array{0: array<string,string>, 1: string} front matter and the body after it */
function split_front_matter(string $text): array
{
    $text = preg_replace('/^\xEF\xBB\xBF/', '', str_replace("\r\n", "\n", $text)) ?? $text;
    if (!preg_match('/\A---\n(.*?)\n---[ \t]*(?:\n|\z)(.*)\z/s', $text, $match)) {
        return [[], $text];
    }
    $meta = [];
    foreach (explode("\n", $match[1]) as $line) {
        if (trim($line) === '' || str_starts_with(ltrim($line), '#')) {
            continue;
        }
        if (!preg_match('/^([a-z_]+)\s*:\s*(.*)$/', $line, $pair)) {
            throw new InvalidArgumentException('Строка заголовка не распознана: ' . $line);
        }
        $value = trim($pair[2]);
        if (strlen($value) >= 2 && ($value[0] === '"' || $value[0] === "'") && str_ends_with($value, $value[0])) {
            $value = substr($value, 1, -1);
        }
        $meta[$pair[1]] = $value;
    }
    return [$meta, $match[2]];
}

function escape(string $text): string
{
    return htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function inline_markdown(string $text): string
{
    $codes = [];
    $text = preg_replace_callback('/`([^`]+)`/u', static function (array $m) use (&$codes): string {
        $codes[] = '<code>' . escape($m[1]) . '</code>';
        return "\x01" . (count($codes) - 1) . "\x02";
    }, $text) ?? $text;
    $text = escape($text);
    $text = preg_replace_callback('/\[([^\]]+)\]\(([^)\s]+)\)/u', static function (array $m): string {
        $url = html_entity_decode($m[2], ENT_QUOTES, 'UTF-8');
        $safe = preg_match('~^(?:https?://|mailto:|/(?!/))~i', $url) === 1;
        return $safe ? '<a href="' . escape($url) . '">' . $m[1] . '</a>' : $m[1];
    }, $text) ?? $text;
    $text = preg_replace('/\*\*(.+?)\*\*/su', '<strong>$1</strong>', $text) ?? $text;
    $text = preg_replace('/(?<![\w*])\*(?!\s)(.+?)(?<!\s)\*(?![\w*])/su', '<em>$1</em>', $text) ?? $text;
    $text = preg_replace('/(?<![\w_])_(?!\s)(.+?)(?<!\s)_(?![\w_])/su', '<em>$1</em>', $text) ?? $text;
    return preg_replace_callback('/\x01(\d+)\x02/', static fn (array $m): string => $codes[(int) $m[1]], $text) ?? $text;
}

function markdown_to_html(string $markdown): string
{
    $blocks = [];
    $lines = explode("\n", str_replace("\r\n", "\n", $markdown));
    $paragraph = [];
    $flush = static function () use (&$paragraph, &$blocks): void {
        if ($paragraph !== []) {
            $blocks[] = '<p>' . inline_markdown(implode(' ', $paragraph)) . '</p>';
            $paragraph = [];
        }
    };
    for ($i = 0, $count = count($lines); $i < $count; $i++) {
        $line = rtrim($lines[$i]);
        if (trim($line) === '') {
            $flush();
        } elseif (preg_match('/^```/', $line)) {
            $flush();
            $code = [];
            while (++$i < $count && !preg_match('/^```/', $lines[$i])) {
                $code[] = $lines[$i];
            }
            $blocks[] = '<pre><code>' . escape(implode("\n", $code)) . '</code></pre>';
        } elseif (preg_match('/^(#{1,4})\s+(.+?)\s*#*$/u', $line, $m)) {
            $flush();
            // The page title is the only h1, so "#" and "##" both become h2.
            $level = max(2, strlen($m[1]));
            $blocks[] = "<h$level>" . inline_markdown($m[2]) . "</h$level>";
        } elseif (preg_match('/^(?:-{3,}|\*{3,})$/', $line)) {
            $flush();
            $blocks[] = '<hr>';
        } elseif (preg_match('/^>\s?(.*)$/', $line, $m)) {
            $flush();
            $quote = [$m[1]];
            while ($i + 1 < $count && preg_match('/^>\s?(.*)$/', rtrim($lines[$i + 1]), $next)) {
                $quote[] = $next[1];
                $i++;
            }
            $blocks[] = '<blockquote><p>' . inline_markdown(implode(' ', $quote)) . '</p></blockquote>';
        } elseif (preg_match('/^(?:([-*+])|(\d+)[.)])\s+(.+)$/u', $line, $m)) {
            $flush();
            $tag = $m[1] !== '' ? 'ul' : 'ol';
            $items = [$m[3]];
            while ($i + 1 < $count && preg_match('/^(?:([-*+])|(\d+)[.)])\s+(.+)$/u', rtrim($lines[$i + 1]), $next)
                && (($next[1] !== '') === ($tag === 'ul'))) {
                $items[] = $next[3];
                $i++;
            }
            $blocks[] = "<$tag>" . implode('', array_map(static fn (string $item): string => '<li>' . inline_markdown($item) . '</li>', $items)) . "</$tag>";
        } else {
            $paragraph[] = trim($line);
        }
    }
    $flush();
    return implode('', $blocks);
}

function transliterate(string $text): string
{
    $map = ['а' => 'a', 'б' => 'b', 'в' => 'v', 'г' => 'g', 'д' => 'd', 'е' => 'e', 'ё' => 'e', 'ж' => 'zh', 'з' => 'z', 'и' => 'i',
        'й' => 'y', 'к' => 'k', 'л' => 'l', 'м' => 'm', 'н' => 'n', 'о' => 'o', 'п' => 'p', 'р' => 'r', 'с' => 's', 'т' => 't',
        'у' => 'u', 'ф' => 'f', 'х' => 'h', 'ц' => 'ts', 'ч' => 'ch', 'ш' => 'sh', 'щ' => 'sch', 'ъ' => '', 'ы' => 'y', 'ь' => '',
        'э' => 'e', 'ю' => 'yu', 'я' => 'ya'];
    $slug = strtr(mb_strtolower($text, 'UTF-8'), $map);
    $slug = trim(preg_replace('/[^a-z0-9]+/', '-', $slug) ?? '', '-');
    return substr($slug, 0, 100);
}

function publication_date(?string $value): string
{
    if ($value === null || $value === '') {
        return gmdate('Y-m-d') . 'T00:00:00Z';
    }
    if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
        $value .= 'T00:00:00Z';
    }
    try {
        $date = new DateTimeImmutable($value, new DateTimeZone('UTC'));
    } catch (Exception) {
        throw new InvalidArgumentException('date: ожидается ГГГГ-ММ-ДД или дата ISO 8601');
    }
    return $date->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z');
}

/** @return array{0: string, 1: array{code:int, out:string, err:string}} */
function run_import(string $config, string $input, array $extra): array
{
    $command = [PHP_BINARY, __DIR__ . '/import-catalog.php', '--config=' . $config, '--input=' . $input, ...$extra];
    $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    if (!is_resource($process)) {
        throw new RuntimeException('Не удалось запустить импорт.');
    }
    $out = (string) stream_get_contents($pipes[1]);
    $err = (string) stream_get_contents($pipes[2]);
    $code = proc_close($process);
    return [$input, ['code' => $code, 'out' => $out, 'err' => trim($err)]];
}

$options = getopt('', ['config:', 'file:', 'image:', 'slug:', 'preview', 'apply', 'confirm:', 'run-key:', 'unpublish'], $rest);
if ($rest !== $argc || !is_string($options['config'] ?? null) || isset($options['preview']) === isset($options['apply'])
    || (isset($options['unpublish']) ? !is_string($options['slug'] ?? null) : !is_string($options['file'] ?? null))) {
    fwrite(STDERR, "Usage: php publish-article.php --config=/path/config.php --file=article.md [--image=cover.jpg] --preview\n"
        . "   or: php publish-article.php --config=... --file=article.md [--image=...] --apply --confirm=SHA256 [--run-key=KEY]\n"
        . "   or: php publish-article.php --config=... --slug=article-slug --unpublish --preview|--apply --confirm=SHA256\n");
    exit(2);
}

try {
    $config = realpath($options['config']);
    if ($config === false || !is_file($config)) {
        throw new InvalidArgumentException('Конфигурация не найдена');
    }
    require $config;
    $development = dirname(__DIR__) . '/extension/cmteh/system';
    $library = is_file($development . '/Database.php') ? $development : DIR_EXTENSION . 'cmteh/system';
    require_once $library . '/Database.php';
    $pdo = Database::connectFromOpenCart();
    $table = DB_PREFIX . 'cmteh_content';
    $find = static function (string $slug) use ($pdo, $table): ?array {
        $statement = $pdo->prepare("SELECT source_id, data FROM `$table` WHERE type = 'article' AND slug = ?");
        $statement->execute([$slug]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);
        return $row === false ? null : ['id' => $row['source_id'], 'data' => json_decode((string) $row['data'], true, 32, JSON_THROW_ON_ERROR)];
    };

    $image = null;
    if (isset($options['unpublish'])) {
        $slug = (string) $options['slug'];
        $existing = $find($slug) ?? throw new InvalidArgumentException('Статья со slug «' . $slug . '» не найдена.');
        $record = array_replace($existing['data'], ['id' => $existing['id'], 'status' => 'draft']);
        $action = 'unpublish';
    } else {
        $path = realpath((string) $options['file']);
        if ($path === false || !is_file($path) || filesize($path) > ARTICLE_MAX_BYTES) {
            throw new InvalidArgumentException('Файл статьи не найден или больше 1 МБ.');
        }
        $source = (string) file_get_contents($path);
        if (!mb_check_encoding($source, 'UTF-8')) {
            throw new InvalidArgumentException('Файл должен быть в кодировке UTF-8.');
        }
        [$meta, $body] = split_front_matter($source);
        $html = preg_match('/\.html?$/i', $path) === 1;
        $title = trim($meta['title'] ?? '');
        if ($title === '' && $html && preg_match('~<h1[^>]*>(.*?)</h1>~is', $body, $h1)) {
            $title = trim(strip_tags($h1[1]));
        }
        if ($title === '') {
            throw new InvalidArgumentException('title: обязательное поле заголовка (front matter).');
        }
        $slug = $meta['slug'] ?? transliterate($title);
        if (!preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/D', $slug) || strlen($slug) > 120) {
            throw new InvalidArgumentException('slug: только латиница, цифры и дефис, до 120 знаков.');
        }
        $status = match ($meta['status'] ?? 'draft') {
            'published', '1' => 'published',
            'draft', '0' => 'draft',
            'archived' => 'archived',
            default => throw new InvalidArgumentException('status: published, draft или archived'),
        };
        $description = trim($meta['description'] ?? '');
        if ($status === 'published' && $description === '') {
            throw new InvalidArgumentException('description: обязательное поле для опубликованной статьи.');
        }
        if (mb_strlen($description, 'UTF-8') > 255) {
            throw new InvalidArgumentException('description: не больше 255 знаков.');
        }
        $content = $html ? trim($body) : markdown_to_html($body);
        if ($html) {
            $content = trim(preg_replace('~<h1[^>]*>.*?</h1>~is', '', $content, 1) ?? $content);
        }
        if (mb_strlen(strip_tags($content), 'UTF-8') < 50) {
            throw new InvalidArgumentException('Текст статьи слишком короткий или пустой.');
        }
        $existing = $find($slug);
        $record = array_replace($existing['data'] ?? [], array_filter([
            'id' => $existing['id'] ?? 'article-' . $slug,
            'slug' => $slug,
            'title' => $title,
            'status' => $status,
            'published_at' => publication_date($meta['date'] ?? null),
            'excerpt' => $description !== '' ? $description : null,
            'seo_description' => $description !== '' ? $description : null,
            'seo_title' => ($meta['seo_title'] ?? '') !== '' ? $meta['seo_title'] : null,
            'author' => ($meta['author'] ?? '') !== '' ? $meta['author'] : null,
            'content' => $content,
            'is_indexable' => true,
            'sort_order' => 0,
        ], static fn (mixed $value): bool => $value !== null));

        $imageOption = $options['image'] ?? (($meta['image'] ?? '') !== '' ? dirname($path) . DIRECTORY_SEPARATOR . $meta['image'] : null);
        if (is_string($imageOption)) {
            $imagePath = realpath($imageOption);
            $info = $imagePath === false || !is_file($imagePath) || filesize($imagePath) > ARTICLE_IMAGE_BYTES ? false : getimagesize($imagePath);
            $extensions = [IMAGETYPE_JPEG => 'jpg', IMAGETYPE_PNG => 'png', IMAGETYPE_WEBP => 'webp'];
            if ($info === false || !isset($extensions[$info[2]])) {
                throw new InvalidArgumentException('image: нужен файл JPG, PNG или WebP до 5 МБ.');
            }
            $relative = 'catalog/articles/' . $slug . '.' . $extensions[$info[2]];
            $record['cover_image_path'] = $relative;
            $record['image_alt'] = ($meta['image_alt'] ?? '') !== '' ? $meta['image_alt'] : $title;
            $image = ['from' => $imagePath, 'relative' => $relative];
        }
        $action = 'publish';
    }

    $directory = Database::privateDir() . DIRECTORY_SEPARATOR . 'publish-article';
    if (!is_dir($directory) && !mkdir($directory, 0700, true) && !is_dir($directory)) {
        throw new RuntimeException('Не удалось создать рабочий каталог в приватном хранилище.');
    }
    $ndjson = $directory . DIRECTORY_SEPARATOR . $slug . '.ndjson';
    $line = json_encode(['type' => 'article', 'data' => $record], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";
    file_put_contents($ndjson, $line);
    $hash = hash('sha256', $line);

    $summary = [
        'action' => $action,
        'slug' => $slug,
        'title' => $record['title'] ?? null,
        'status' => $record['status'],
        'published_at' => $record['published_at'] ?? null,
        'url' => '/articles/' . $slug,
        'image' => $image['relative'] ?? ($record['cover_image_path'] ?? null),
        'sha256' => $hash,
    ];

    if (isset($options['preview'])) {
        [, $result] = run_import($config, $ndjson, ['--preview']);
        $summary['mode'] = 'preview';
    } else {
        if (!hash_equals($hash, (string) ($options['confirm'] ?? ''))) {
            throw new InvalidArgumentException('Хеш не совпадает. Выполните --preview для этого же файла и передайте его sha256 в --confirm.');
        }
        if ($image !== null) {
            $target = DIR_IMAGE . $image['relative'];
            if (!is_dir(dirname($target)) && !mkdir(dirname($target), 0755, true) && !is_dir(dirname($target))) {
                throw new RuntimeException('Не удалось создать каталог изображений.');
            }
            if (!copy($image['from'], $target)) {
                throw new RuntimeException('Не удалось скопировать изображение.');
            }
        }
        $runKey = (string) ($options['run-key'] ?? 'article-' . $slug . '-' . gmdate('YmdHis'));
        [, $result] = run_import($config, $ndjson, ['--apply', '--confirm=' . $hash, '--run-key=' . $runKey]);
        $summary['mode'] = 'apply';
        $summary['run_key'] = $runKey;
    }
    $report = json_decode($result['out'], true);
    $summary['import'] = is_array($report) ? $report : ['output' => $result['out']];
    if ($result['err'] !== '') {
        $summary['import_error'] = $result['err'];
    }
    if (isset($options['apply']) && $result['code'] === 0) {
        $stored = $find($slug);
        $summary['stored_status'] = $stored['data']['status'] ?? null;
    }
    echo json_encode($summary, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), PHP_EOL;
    exit($result['code'] === 0 ? 0 : 1);
} catch (Throwable $error) {
    $public = $error instanceof InvalidArgumentException || $error::class === RuntimeException::class
        ? $error->getMessage() : 'Не удалось выполнить публикацию. Проверьте конфигурацию и наличие миграций.';
    fail($public);
}
