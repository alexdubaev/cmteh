<?php

declare(strict_types=1);

namespace Cmteh;

require_once __DIR__ . '/CatalogInput.php';

/** Makes light WebP copies of photos uploaded in OpenCart. The original stays as it is and is used whenever a copy cannot be made. */
final class PhotoSize
{
    public const CARD = 480;
    public const PAGE = 1200;
    private const FOLDER = 'cache/cmteh/';
    /** Seconds one request may spend on new copies: little for a visitor, more for the admin who uploads photos. */
    private const SECONDS_PER_PAGE = 1.0;
    private const SECONDS_PER_UPLOAD = 15.0;
    private static float $limit = self::SECONDS_PER_PAGE;
    private static float $spent = 0.0;

    /** Makes all copies in advance. Accepts paths like catalog/folder/photo.jpg. What does not fit in the time is made on the first visit. */
    public static function prepare(array $paths): void
    {
        $root = realpath(DIR_IMAGE . 'catalog');
        if ($root === false) {
            return;
        }
        self::$limit = self::SECONDS_PER_UPLOAD;
        foreach (array_unique(array_filter($paths, 'is_string')) as $path) {
            $file = realpath(DIR_IMAGE . $path);
            if ($file === false || !str_starts_with($file, $root . DIRECTORY_SEPARATOR) || !is_file($file)) {
                continue;
            }
            $url = '/image/catalog/' . str_replace(DIRECTORY_SEPARATOR, '/', substr($file, strlen($root) + 1));
            if (CatalogInput::publicImagePath($url) === null) {
                continue; // The site does not show files with such names.
            }
            foreach ([self::CARD, self::PAGE] as $width) {
                self::url($url, $width);
            }
        }
        self::$limit = self::SECONDS_PER_PAGE;
    }

    public static function url(?string $url, int $width): ?string
    {
        if ($url === null || !str_starts_with($url, '/image/catalog/') || !defined('DIR_IMAGE') || !function_exists('imagewebp')) {
            return $url;
        }
        $file = DIR_IMAGE . substr($url, strlen('/image/'));
        $changed = @filemtime($file);
        $bytes = @filesize($file);
        if (!$changed || !$bytes) {
            return $url;
        }
        $name = self::FOLDER . sha1($url . '|' . $changed . '|' . $bytes) . '-' . $width . '.webp';
        if (is_file(DIR_IMAGE . $name)) {
            return '/image/' . $name;
        }
        if (self::$spent >= self::$limit) {
            return $url;
        }
        $started = microtime(true);
        try {
            $made = self::make($file, $bytes, DIR_IMAGE . $name, $width);
        } catch (\Throwable) {
            $made = false;
        }
        self::$spent += microtime(true) - $started;
        return $made ? '/image/' . $name : $url;
    }

    private static function make(string $file, int $bytes, string $target, int $width): bool
    {
        $info = @getimagesize($file);
        if (!$info || !in_array($info[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP], true)
            || ($info[0] <= $width && $bytes < 60_000) || !self::fitsMemory($info[0] * $info[1] * 5)) {
            return false;
        }
        $turn = $info[2] === IMAGETYPE_JPEG ? self::turn($file) : 0;
        if ($turn === null) {
            return false;
        }
        $source = match ($info[2]) {
            IMAGETYPE_JPEG => @imagecreatefromjpeg($file),
            IMAGETYPE_PNG => @imagecreatefrompng($file),
            default => @imagecreatefromwebp($file),
        };
        if (!$source) {
            return false;
        }
        $side = $turn % 180 === 0 ? $info[0] : $info[1];
        $scale = min(1, $width / $side);
        $newWidth = max(1, (int) round($info[0] * $scale));
        $newHeight = max(1, (int) round($info[1] * $scale));
        $copy = imagecreatetruecolor($newWidth, $newHeight);
        imagealphablending($copy, false);
        imagesavealpha($copy, true);
        imagecopyresampled($copy, $source, 0, 0, 0, 0, $newWidth, $newHeight, $info[0], $info[1]);
        unset($source);
        if ($turn !== 0) {
            $copy = imagerotate($copy, $turn, 0);
        }
        $folder = dirname($target);
        if (!is_dir($folder) && !@mkdir($folder, 0755, true) && !is_dir($folder)) {
            return false;
        }
        // Written aside and renamed, so a visitor never gets half a picture.
        $draft = $target . '.' . bin2hex(random_bytes(4));
        if (@imagewebp($copy, $draft, 80) && (int) @filesize($draft) > 0 && @rename($draft, $target)) {
            return true;
        }
        @unlink($draft);
        return false;
    }

    private static function fitsMemory(int $needed): bool
    {
        $limit = ini_parse_quantity((string) ini_get('memory_limit'));
        return $limit <= 0 || $needed + memory_get_usage() < $limit * 0.8;
    }

    /** Degrees for imagerotate from the EXIF orientation that phones write. Null means a mirrored photo, which is left alone. */
    private static function turn(string $file): ?int
    {
        $head = (string) file_get_contents($file, false, null, 0, 131_072);
        $at = strpos($head, "Exif\0\0");
        if ($at === false) {
            return 0;
        }
        $tiff = substr($head, $at + 6);
        $little = str_starts_with($tiff, 'II');
        $read = static fn(int $offset, int $size): int => strlen($tiff) < $offset + $size ? 0
            : (int) unpack($size === 2 ? ($little ? 'v' : 'n') : ($little ? 'V' : 'N'), substr($tiff, $offset, $size))[1];
        $start = $read(4, 4);
        for ($i = 0, $count = min(200, $read($start, 2)); $i < $count; $i++) {
            $entry = $start + 2 + $i * 12;
            if ($read($entry, 2) === 0x0112) {
                return match ($read($entry + 8, 2)) { 3 => 180, 6 => 270, 8 => 90, 2, 4, 5, 7 => null, default => 0 };
            }
        }
        return 0;
    }
}
