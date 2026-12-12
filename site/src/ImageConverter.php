<?php

declare(strict_types=1);

namespace ItkDev\VisualRegression;

/**
 * PNG to WebP with GD, to keep the Pages site small.
 */
final class ImageConverter
{
    private const int QUALITY = 85;

    // WebP can't store images taller or wider than this.
    private const int WEBP_MAX = 16383;

    /**
     * Converts a PNG to WebP. Images too large for WebP are kept as PNG.
     *
     * @param string $png    the PNG to convert
     * @param string $target the file to write, without extension
     *
     * @return string the file written: $target with ".webp" or ".png"
     *
     * @throws \RuntimeException if $png isn't a readable PNG
     */
    public function convert(string $png, string $target): string
    {
        [$width, $height] = getimagesize($png) ?: [0, 0];
        if ($width > self::WEBP_MAX || $height > self::WEBP_MAX) {
            copy($png, $target.'.png');

            return $target.'.png';
        }

        $image = imagecreatefrompng($png);
        if (false === $image) {
            throw new \RuntimeException('Not a PNG: '.basename($png));
        }
        imagepalettetotruecolor($image);
        imagewebp($image, $target.'.webp', self::QUALITY);
        imagedestroy($image);

        return $target.'.webp';
    }
}
