<?php

declare(strict_types=1);

namespace ItkDev\VisualRegression;

final class Files
{
    public static function remove(string $path): void
    {
        if (is_link($path) || is_file($path)) {
            unlink($path);

            return;
        }
        if (!is_dir($path)) {
            return;
        }
        foreach (scandir($path) as $entry) {
            if ('.' !== $entry && '..' !== $entry) {
                self::remove($path.'/'.$entry);
            }
        }
        rmdir($path);
    }

    public static function copyDir(string $from, string $to): void
    {
        @mkdir($to, recursive: true);
        foreach (scandir($from) as $entry) {
            if ('.' === $entry || '..' === $entry) {
                continue;
            }
            is_dir($from.'/'.$entry)
                ? self::copyDir($from.'/'.$entry, $to.'/'.$entry)
                : copy($from.'/'.$entry, $to.'/'.$entry);
        }
    }
}
