<?php

declare(strict_types=1);

namespace ItkDev\VisualRegression;

/**
 * Small filesystem helpers the build needs.
 */
final class Files
{
    /**
     * Removes a file, link or directory tree. Does nothing if it doesn't exist.
     *
     * @param string $path the file or directory to remove
     */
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

    /**
     * Copies a directory tree, creating the target if needed.
     *
     * @param string $from the directory to copy
     * @param string $to   the directory to copy into
     */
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
