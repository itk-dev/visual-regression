<?php

declare(strict_types=1);

namespace ItkDev\VisualRegression;

/**
 * PNG to WebP with GD, to keep the Pages site small, and diff images of two
 * screenshots.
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

        return $this->save($this->load($png), $target);
    }

    /**
     * Draws where two screenshots differ: the new one faded to grey, with
     * every differing pixel in red. Where one image is larger than the
     * other, the extra area counts as different.
     *
     * @param string $oldPng the earlier screenshot
     * @param string $newPng the later screenshot
     * @param string $target the file to write, without extension
     *
     * @return array{file: string, percent: float} the file written (".webp" or ".png") and the share of differing pixels, at least 0.01 if any differ
     *
     * @throws \RuntimeException if either file isn't a readable PNG
     */
    public function diff(string $oldPng, string $newPng, string $target): array
    {
        $old = $this->load($oldPng);
        $new = $this->load($newPng);
        $oldWidth = imagesx($old);
        $oldHeight = imagesy($old);
        $newWidth = imagesx($new);
        $newHeight = imagesy($new);
        $width = max($oldWidth, $newWidth);
        $height = max($oldHeight, $newHeight);

        // The background: the new screenshot, grey and faded.
        $out = imagecreatetruecolor($width, $height);
        imagefill($out, 0, 0, imagecolorallocate($out, 255, 255, 255));
        imagecopy($out, $new, 0, 0, 0, 0, $newWidth, $newHeight);
        imagefilter($out, IMG_FILTER_GRAYSCALE);
        imagefilter($out, IMG_FILTER_BRIGHTNESS, 180);
        $red = imagecolorallocate($out, 255, 0, 0);

        $different = 0;
        for ($y = 0; $y < $height; ++$y) {
            for ($x = 0; $x < $width; ++$x) {
                $inOld = $x < $oldWidth && $y < $oldHeight;
                $inNew = $x < $newWidth && $y < $newHeight;
                if (!$inOld || !$inNew || imagecolorat($old, $x, $y) !== imagecolorat($new, $x, $y)) {
                    imagesetpixel($out, $x, $y, $red);
                    ++$different;
                }
            }
        }
        unset($old);
        unset($new);

        $file = $this->save($out, $target);
        $percent = 0 === $different ? 0.0 : max(round($different / ($width * $height) * 100, 2), 0.01);

        return ['file' => $file, 'percent' => $percent];
    }

    /**
     * Reads a PNG as a true-colour image.
     *
     * @param string $png the file
     *
     * @return \GdImage the image
     *
     * @throws \RuntimeException if it isn't a readable PNG
     */
    private function load(string $png): \GdImage
    {
        $image = @imagecreatefrompng($png);
        if (false === $image) {
            throw new \RuntimeException('Not a PNG: '.basename($png));
        }
        imagepalettetotruecolor($image);

        return $image;
    }

    /**
     * Writes an image as WebP, or as PNG if it's too large for WebP.
     *
     * @param \GdImage $image  the image
     * @param string   $target the file to write, without extension
     *
     * @return string the file written
     */
    private function save(\GdImage $image, string $target): string
    {
        if (imagesx($image) > self::WEBP_MAX || imagesy($image) > self::WEBP_MAX) {
            imagepng($image, $target.'.png');
            $file = $target.'.png';
        } else {
            imagewebp($image, $target.'.webp', self::QUALITY);
            $file = $target.'.webp';
        }
        unset($image);

        return $file;
    }
}
