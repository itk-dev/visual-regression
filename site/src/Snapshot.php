<?php

declare(strict_types=1);

namespace ItkDev\VisualRegression;

/**
 * One release's screenshots (tests/visual/snapshots/ on a branch or tag),
 * converted in the cache.
 */
final class Snapshot
{
    /**
     * @param string                $version  the release, e.g. "1.2.3"
     * @param string                $ref      where it was read from: "release/1.2.3", a tag, or the default branch
     * @param bool                  $open     whether it was read from its release branch, i.e. it's not released yet
     * @param string                $dir      the converted snapshot in the cache
     * @param Manifest              $manifest the folder's manifest.json
     * @param array<string, string> $images   png path in the folder => converted path in $dir
     */
    public function __construct(
        public readonly string $version,
        public readonly string $ref,
        public readonly bool $open,
        public readonly string $dir,
        public readonly Manifest $manifest,
        public readonly array $images,
    ) {
    }

    /**
     * The snapshot's directory on the site.
     *
     * @return string the version, e.g. "1.2.3"
     */
    public function id(): string
    {
        return $this->version;
    }

    /**
     * The name shown on the site.
     *
     * @return string the version, e.g. "1.2.3"
     */
    public function label(): string
    {
        return $this->version;
    }

    /**
     * The converted image for a PNG in the folder.
     *
     * @param string $path the PNG's path in the folder, e.g. "screenshots/frontpage--desktop.png"
     *
     * @return string|null the converted file's path relative to the snapshot, or null if it isn't in the folder
     */
    public function image(string $path): ?string
    {
        return $this->images[$path] ?? null;
    }
}
