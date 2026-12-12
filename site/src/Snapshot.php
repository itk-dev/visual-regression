<?php

declare(strict_types=1);

namespace ItkDev\VisualRegression;

/**
 * One unpacked vr--<kind>--<version>.zip in the cache.
 */
final class Snapshot
{
    public const string RELEASE = 'release';
    public const string TAG = 'tag';

    public const string ASSET_PATTERN = '/^vr--(release|tag)--(\d+\.\d+\.\d+)\.zip$/';

    /**
     * @param string                $kind     self::RELEASE or self::TAG
     * @param string                $version  the version, e.g. "1.2.3"
     * @param string                $dir      the unpacked snapshot in the cache
     * @param Manifest              $manifest the snapshot's manifest.json
     * @param array<string, string> $images   png path in the zip => converted path in $dir
     */
    public function __construct(
        public readonly string $kind,
        public readonly string $version,
        public readonly string $dir,
        public readonly Manifest $manifest,
        public readonly array $images,
    ) {
    }

    /**
     * The snapshot's directory on the site.
     *
     * @return string "release-1.2.3" or "1.2.2"
     */
    public function id(): string
    {
        return self::RELEASE === $this->kind ? 'release-'.$this->version : $this->version;
    }

    /**
     * The branch or tag name shown on the site.
     *
     * @return string "release/1.2.3" or "1.2.2"
     */
    public function label(): string
    {
        return self::RELEASE === $this->kind ? 'release/'.$this->version : $this->version;
    }

    /**
     * The converted image for a PNG in the zip.
     *
     * @param string $path the PNG's path in the zip, e.g. "screenshots/frontpage--desktop.png"
     *
     * @return string|null the converted file's path relative to the snapshot, or null if it isn't in the zip
     */
    public function image(string $path): ?string
    {
        return $this->images[$path] ?? null;
    }

    /**
     * The version in a tag name.
     *
     * @param string $ref a tag, e.g. "v1.2.2" or "1.2.2"
     *
     * @return string the version without a leading "v"
     */
    public static function versionOf(string $ref): string
    {
        return ltrim($ref, 'v');
    }
}
