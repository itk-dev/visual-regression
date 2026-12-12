<?php

declare(strict_types=1);

namespace ItkDev\VisualRegression;

use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;

/**
 * Lists a project's vr--* assets and turns each into an unpacked, converted
 * Snapshot in the cache. Cache entries are keyed by asset name and
 * updatedAt, so tag snapshots (which never change) are processed once.
 */
final class SnapshotFetcher
{
    private const string ENTRY_PATTERN = '#^(manifest\.json|(screenshots|diffs)/[A-Za-z0-9_-]+\.png)$#';

    /** @var array<string, true> cache entries used by this build */
    private array $used = [];

    /**
     * @param GitHub         $github    lists and downloads the assets
     * @param ImageConverter $converter converts the screenshots to WebP
     * @param string         $cacheDir  where unpacked snapshots are kept between builds
     * @param string|null    $localDir  read zips from <dir>/<owner>/<repo>/ instead of GitHub (local preview)
     */
    public function __construct(
        private readonly GitHub $github,
        private readonly ImageConverter $converter,
        private readonly string $cacheDir,
        private readonly ?string $localDir = null,
    ) {
    }

    /**
     * Lists a project's snapshot zips on its visual-snapshots pre-release.
     *
     * @param Project $project the project to list
     *
     * @return list<array{name: string, updatedAt: string, url: string}> the vr--* zips; empty if there's no release
     *
     * @throws ExceptionInterface if GitHub can't be reached
     */
    public function assets(Project $project): array
    {
        if (null !== $this->localDir) {
            $assets = [];
            foreach (glob($this->localDir.'/'.$project->repo.'/vr--*.zip') as $file) {
                $assets[] = ['name' => basename($file), 'updatedAt' => (string) filemtime($file), 'url' => $file];
            }

            return $this->onlySnapshots($assets);
        }

        $release = $this->github->get(sprintf('repos/%s/releases/tags/visual-snapshots', $project->repo));
        $assets = array_map(static fn (array $asset) => [
            'name' => $asset['name'],
            'updatedAt' => $asset['updated_at'],
            'url' => $asset['browser_download_url'],
        ], $release['assets'] ?? []);

        return $this->onlySnapshots($assets);
    }

    /**
     * Returns a snapshot zip as an unpacked, converted snapshot, using the
     * cache when the asset hasn't changed.
     *
     * @param Project                                             $project the project the asset belongs to
     * @param array{name: string, updatedAt: string, url: string} $asset   an asset from assets()
     * @param bool                                                $refresh download it again even if it's cached
     *
     * @return Snapshot the snapshot
     *
     * @throws \RuntimeException  if the zip or its manifest is invalid
     * @throws \JsonException     if a JSON file in the zip or cache can't be decoded
     * @throws ExceptionInterface if the download fails
     */
    public function fetch(Project $project, array $asset, bool $refresh = false): Snapshot
    {
        preg_match(Snapshot::ASSET_PATTERN, $asset['name'], $matches);
        [, $kind, $version] = $matches;

        $dir = sprintf('%s/%s/%s@%s', $this->cacheDir, str_replace('/', '__', $project->repo),
            basename($asset['name'], '.zip'), substr(sha1($asset['updatedAt']), 0, 12));
        $this->used[$dir] = true;

        if ($refresh || !is_file($dir.'/images.json')) {
            $this->unpack($asset['url'], $dir);
        }

        return new Snapshot(
            $kind,
            $version,
            $dir,
            Manifest::fromFile($dir.'/manifest.json'),
            json_decode(file_get_contents($dir.'/images.json'), true, flags: JSON_THROW_ON_ERROR),
        );
    }

    /**
     * Removes the cache entries this build didn't use, so the cache doesn't
     * grow. Call it after every fetch() of the build.
     */
    public function prune(): void
    {
        foreach (glob($this->cacheDir.'/*/*', GLOB_ONLYDIR) as $dir) {
            if (!isset($this->used[$dir])) {
                Files::remove($dir);
            }
        }
    }

    /**
     * Whether zips are read from disk instead of GitHub.
     *
     * @return bool true for a local preview
     */
    public function isLocal(): bool
    {
        return null !== $this->localDir;
    }

    /**
     * Downloads a zip, extracts the expected entries, validates the manifest
     * and converts the images into $dir.
     *
     * @param string $url the asset's download URL (or path, for a local preview)
     * @param string $dir the cache entry to create
     *
     * @throws \RuntimeException  if the zip or its manifest is invalid
     * @throws \JsonException     if manifest.json isn't valid JSON
     * @throws ExceptionInterface if the download fails
     */
    private function unpack(string $url, string $dir): void
    {
        $work = $dir.'.tmp';
        Files::remove($work);
        Files::remove($dir);
        mkdir($work.'/zip', recursive: true);

        $zipFile = $work.'/snapshot.zip';
        if (null !== $this->localDir) {
            copy($url, $zipFile);
        } else {
            $this->github->download($url, $zipFile);
        }

        // Only the expected entries are extracted; names are never trusted as paths otherwise.
        $zip = new \ZipArchive();
        if (true !== $zip->open($zipFile)) {
            throw new \RuntimeException('Not a zip: '.basename($url));
        }
        for ($i = 0; $i < $zip->numFiles; ++$i) {
            $name = $zip->getNameIndex($i);
            if (!preg_match(self::ENTRY_PATTERN, $name)) {
                continue;
            }
            @mkdir(dirname($work.'/zip/'.$name), recursive: true);
            file_put_contents($work.'/zip/'.$name, $zip->getStream($name));
        }
        $zip->close();

        if (!is_file($work.'/zip/manifest.json')) {
            throw new \RuntimeException('No manifest.json in '.basename($url));
        }
        Manifest::fromFile($work.'/zip/manifest.json');

        mkdir($dir.'.tmp/out/screenshots', recursive: true);
        mkdir($dir.'.tmp/out/diffs');
        copy($work.'/zip/manifest.json', $work.'/out/manifest.json');
        $images = [];
        foreach (glob($work.'/zip/{screenshots,diffs}/*.png', GLOB_BRACE) as $png) {
            $path = basename(dirname($png)).'/'.basename($png);
            $converted = $this->converter->convert($png, $work.'/out/'.substr($path, 0, -4));
            $images[$path] = substr($converted, strlen($work.'/out/'));
        }
        file_put_contents($work.'/out/images.json', json_encode($images, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

        // Moved into place last, so an interrupted build never leaves a half entry.
        rename($work.'/out', $dir);
        Files::remove($work);
    }

    /**
     * Keeps only assets named like snapshot zips.
     *
     * @param list<array{name: string, updatedAt: string, url: string}> $assets the release's assets
     *
     * @return list<array{name: string, updatedAt: string, url: string}> the vr--<kind>--<version>.zip assets
     */
    private function onlySnapshots(array $assets): array
    {
        return array_values(array_filter($assets, static fn (array $a) => 1 === preg_match(Snapshot::ASSET_PATTERN, $a['name'])));
    }
}
