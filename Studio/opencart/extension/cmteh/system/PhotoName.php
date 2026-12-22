<?php

declare(strict_types=1);

namespace Cmteh;

require_once __DIR__ . '/CatalogInput.php';

/** The site serves only photos with latin names. This class gives such names to uploads and to files that are already on the server. */
final class PhotoName
{
    private const LETTERS = [
        "и\u{306}" => 'y', "И\u{306}" => 'Y', "е\u{308}" => 'e', "Е\u{308}" => 'E',
        'а' => 'a', 'б' => 'b', 'в' => 'v', 'г' => 'g', 'д' => 'd', 'е' => 'e', 'ё' => 'e', 'ж' => 'zh', 'з' => 'z', 'и' => 'i',
        'й' => 'y', 'к' => 'k', 'л' => 'l', 'м' => 'm', 'н' => 'n', 'о' => 'o', 'п' => 'p', 'р' => 'r', 'с' => 's', 'т' => 't',
        'у' => 'u', 'ф' => 'f', 'х' => 'h', 'ц' => 'ts', 'ч' => 'ch', 'ш' => 'sh', 'щ' => 'sch', 'ъ' => '', 'ы' => 'y', 'ь' => '',
        'э' => 'e', 'ю' => 'yu', 'я' => 'ya', 'і' => 'i', 'ї' => 'i', 'є' => 'e', 'ґ' => 'g',
        'А' => 'A', 'Б' => 'B', 'В' => 'V', 'Г' => 'G', 'Д' => 'D', 'Е' => 'E', 'Ё' => 'E', 'Ж' => 'Zh', 'З' => 'Z', 'И' => 'I',
        'Й' => 'Y', 'К' => 'K', 'Л' => 'L', 'М' => 'M', 'Н' => 'N', 'О' => 'O', 'П' => 'P', 'Р' => 'R', 'С' => 'S', 'Т' => 'T',
        'У' => 'U', 'Ф' => 'F', 'Х' => 'H', 'Ц' => 'Ts', 'Ч' => 'Ch', 'Ш' => 'Sh', 'Щ' => 'Sch', 'Ъ' => '', 'Ы' => 'Y', 'Ь' => '',
        'Э' => 'E', 'Ю' => 'Yu', 'Я' => 'Ya', 'І' => 'I', 'Ї' => 'I', 'Є' => 'E', 'Ґ' => 'G',
    ];

    public static function folder(string $name): string
    {
        return self::latin($name, 'papka');
    }

    /**
     * A latin name for a file that goes to $directory. A good name is returned as is. A changed name never takes the place
     * of another photo: "foto-1.jpg" becomes "foto-1-2.jpg", unless the file there is the same.
     */
    public static function file(string $name, string $directory, string $source, array $taken = []): string
    {
        $dot = strrpos($name, '.');
        if ($dot === false || preg_match('/^[a-zA-Z0-9_-][a-zA-Z0-9_.-]*$/D', $name)) {
            return $name;
        }
        $stem = self::latin(substr($name, 0, $dot), 'foto');
        $extension = substr($name, $dot);
        for ($number = 1; $number < 1000; $number++) {
            $free = $stem . ($number > 1 ? '-' . $number : '') . $extension;
            $target = $directory . '/' . $free;
            if (!in_array(strtolower($free), $taken, true) && (!file_exists($target) || self::same($source, $target))) {
                return $free;
            }
        }
        return $stem . '-' . bin2hex(random_bytes(4)) . $extension;
    }

    /** For a photo already on the server: makes a copy with a latin path and returns it. The file itself stays, other pages may use it. */
    public static function visiblePath(string $path): string
    {
        $root = realpath(DIR_IMAGE . 'catalog');
        if ($path === '' || CatalogInput::publicImagePath($path) !== null || $root === false) {
            return $path;
        }
        $relative = preg_replace('~^/?image/~', '', $path);
        $source = str_contains($relative, "\0") ? false : realpath(DIR_IMAGE . $relative);
        if ($source === false || !str_starts_with($source, $root . DIRECTORY_SEPARATOR) || !is_file($source)
            || !preg_match('/\.(?:png|jpe?g|gif|webp)$/iD', $source)) {
            return $path;
        }
        $parts = explode(DIRECTORY_SEPARATOR, substr($source, strlen($root) + 1));
        $name = array_pop($parts);
        $folder = implode('/', array_map(self::folder(...), $parts));
        $directory = $root . ($folder === '' ? '' : '/' . $folder);
        if (!is_dir($directory) && !@mkdir($directory, 0755, true) && !is_dir($directory)) {
            return $path;
        }
        $free = self::file($name, $directory, $source);
        if (file_exists($directory . '/' . $free) && !self::same($source, $directory . '/' . $free)) {
            // A good file name inside a renamed folder, but another photo is already there.
            $free = self::file(' ' . $name, $directory, $source);
        }
        $target = $directory . '/' . $free;
        $visible = 'catalog/' . ($folder === '' ? '' : $folder . '/') . $free;
        if (CatalogInput::publicImagePath($visible) === null || (!file_exists($target) && !@copy($source, $target))) {
            return $path;
        }
        return $visible;
    }

    private static function latin(string $name, string $empty): string
    {
        if (preg_match('/^[a-zA-Z0-9_-][a-zA-Z0-9_.-]*$/D', $name)) {
            return $name;
        }
        $latin = preg_replace('/[^a-zA-Z0-9_.]+/', '-', strtr($name, self::LETTERS));
        $latin = trim(substr(trim($latin, '-.'), 0, 100), '-.');
        return $latin === '' ? $empty : $latin;
    }

    private static function same(string $one, string $two): bool
    {
        return is_file($one) && is_file($two) && filesize($one) === filesize($two) && sha1_file($one) === sha1_file($two);
    }
}
