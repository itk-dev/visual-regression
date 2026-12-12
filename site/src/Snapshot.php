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
     * @param array<string, string> $images png path in the zip => converted path in $dir
     */
    public function __construct(
        public readonly string $kind,
        public readonly string $version,
        public readonly string $dir,
        public readonly Manifest $manifest,
        public readonly array $images,
    ) {
    }

    /** "release-1.2.3" or "1.2.2": the snapshot's directory on the site. */
    public function id(): string
    {
        return self::RELEASE === $this->kind ? 'release-'.$this->version : $this->version;
    }

    /** "release/1.2.3" or "1.2.2". */
    public function label(): string
    {
        return self::RELEASE === $this->kind ? 'release/'.$this->version : $this->version;
    }

    /** The converted image for e.g. "screenshots/frontpage--desktop.png". */
    public function image(string $path): ?string
    {
        return $this->images[$path] ?? null;
    }

    public static function versionOf(string $ref): string
    {
        return ltrim($ref, 'v');
    }
}
