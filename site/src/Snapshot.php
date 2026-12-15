<?php

declare(strict_types=1);

namespace ItkDev\VisualRegression;

/**
 * One release folder (tests/visual/snapshots/X.Y.Z/), converted in the cache.
 */
final class Snapshot
{
    /**
     * @param string                $version  the release, e.g. "1.2.3"
     * @param string                $branch   the branch it was read from, e.g. "release/1.2.3" or "develop"
     * @param bool                  $open     whether the release's own branch exists, i.e. it's not released yet
     * @param string                $dir      the converted snapshot in the cache
     * @param Manifest              $manifest the folder's manifest.json
     * @param array<string, string> $images   png path in the folder => converted path in $dir
     */
    public function __construct(
        public readonly string $version,
        public readonly string $branch,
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
