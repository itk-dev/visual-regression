<?php

declare(strict_types=1);

namespace ItkDev\VisualRegression;

/**
 * Finds a project's screenshots (tests/visual/snapshots/) on its open release
 * branches, its newest version tags and its default branch, and turns each
 * into a converted Snapshot in the cache. Cache entries are keyed by the
 * folder's git tree id, so a folder is only processed again when its
 * contents change.
 */
final class SnapshotFetcher
{
    public const string SNAPSHOTS_PATH = 'tests/visual/snapshots';

    /** How many of the newest version tags are shown (the history). */
    public const int TAGS = 6;

    private const string VERSION_PATTERN = '/^v?(\d+\.\d+\.\d+)$/';

    // Only these files of the folder are used; other paths are never read.
    private const string FILE_PATTERN = '#^(manifest\.json|(screenshots|diffs)/[A-Za-z0-9_-]+\.png)$#';

    /** @var array<string, true> cache entries used by this build */
    private array $used = [];

    /**
     * @param ImageConverter $converter converts the screenshots to WebP
     * @param string         $cacheDir  where clones and converted snapshots are kept between builds
     * @param string|null    $localDir  read repos from <dir>/<owner>/<repo> instead of GitHub (local preview)
     */
    public function __construct(
        private readonly ImageConverter $converter,
        private readonly string $cacheDir,
        private readonly ?string $localDir = null,
    ) {
    }

    /**
     * Reads a project's screenshots into its snapshots, one per release:
     * - from each release/X.Y.Z branch, if its screenshots are of X.Y.Z
     *   (otherwise the release is pending),
     * - from the newest X.Y.Z tags, if their screenshots are of that version,
     * - from the default branch, whatever version it holds (e.g. screenshots
     *   taken of an old tag).
     * A version found in more than one place is taken from the first.
     *
     * @param Project $project the project to read
     * @param bool    $refresh convert its folders again even if they're cached
     *
     * @throws \RuntimeException if the repo can't be read, or a folder or its manifest is invalid
     * @throws \JsonException    if a manifest or cache file can't be decoded
     */
    public function fetch(Project $project, bool $refresh = false): void
    {
        $key = str_replace('/', '__', $project->repo);
        $this->used['git/'.$key.'.git'] = true;
        $url = null === $this->localDir ? sprintf('https://github.com/%s.git', $project->repo) : $this->localDir.'/'.$project->repo;
        $git = Git::open($this->cacheDir.'/git/'.$key.'.git', $url);

        // The release branches and the newest tags, by version.
        $remote = $git->remoteRefs();
        $branches = [];
        $tags = [];
        foreach ($remote['refs'] as $ref) {
            [, $kind, $name] = explode('/', $ref, 3);
            $kind = 'heads' === $kind ? 'release' : 'tags';
            $name = 'release' === $kind ? substr($name, strlen('release/')) : $name;
            if (preg_match(self::VERSION_PATTERN, $name, $matches)) {
                if ('release' === $kind) {
                    $branches[$matches[1]] = $ref;
                } else {
                    $tags[$matches[1]] = $ref;
                }
            }
        }
        uksort($tags, static fn (string $a, string $b) => version_compare($b, $a));
        $tags = array_slice($tags, 0, self::TAGS, true);

        $refs = [];
        foreach ($branches as $version => $ref) {
            $refs['release/'.$version] = $ref;
        }
        foreach ($tags as $version => $ref) {
            $refs['tags/'.$version] = $ref;
        }
        $local = $git->fetch($refs);

        // Release branches first (open), then tags (newest first), then the default branch.
        $sources = [];
        foreach (array_keys($branches) as $version) {
            $sources[] = ['ref' => $local['release/'.$version], 'label' => 'release/'.$version, 'version' => (string) $version, 'open' => true];
        }
        foreach (array_keys($tags) as $version) {
            $sources[] = ['ref' => $local['tags/'.$version], 'label' => (string) $version, 'version' => (string) $version, 'open' => false];
        }
        $sources[] = ['ref' => $local['default'], 'label' => $remote['default'], 'version' => null, 'open' => false];

        foreach ($sources as $source) {
            $tree = $git->treeId($source['ref'], self::SNAPSHOTS_PATH);
            $version = null === $tree ? null : $this->manifestVersion($git, $source['ref']);
            if (null === $version || (null !== $source['version'] && $version !== $source['version'])) {
                // An open release whose screenshots haven't been taken yet.
                if ($source['open']) {
                    $project->pending[] = $source['version'];
                }
                continue;
            }
            if (isset($project->snapshots[$version])) {
                continue;
            }

            $dir = sprintf('snapshots/%s/%s@%s', $key, $version, substr($tree, 0, 12));
            $this->used[$dir] = true;
            if ($refresh || !is_file($this->cacheDir.'/'.$dir.'/images.json')) {
                $this->convert($git, $tree, $this->cacheDir.'/'.$dir);
            }

            $project->snapshots[$version] = new Snapshot(
                $version,
                $source['label'],
                $source['open'],
                $this->cacheDir.'/'.$dir,
                Manifest::fromFile($this->cacheDir.'/'.$dir.'/manifest.json'),
                json_decode(file_get_contents($this->cacheDir.'/'.$dir.'/images.json'), true, flags: JSON_THROW_ON_ERROR),
            );
        }
    }

    /**
     * The release a commit's screenshots were taken of.
     *
     * @param Git    $git the project's clone
     * @param string $ref the commit
     *
     * @return string|null the manifest's head.version, or null if it has none
     */
    private function manifestVersion(Git $git, string $ref): ?string
    {
        try {
            $manifest = json_decode($git->blob($ref.':'.self::SNAPSHOTS_PATH.'/manifest.json'), true, flags: JSON_THROW_ON_ERROR);
        } catch (\RuntimeException|\JsonException) {
            return null;
        }
        $version = $manifest['head']['version'] ?? null;

        return is_string($version) && preg_match(self::VERSION_PATTERN, $version) ? ltrim($version, 'v') : null;
    }

    /**
     * Removes the cache entries this build didn't use (projects no longer
     * listed, folders that changed or were removed), so the cache doesn't
     * grow. Call it after every fetch() of the build.
     */
    public function prune(): void
    {
        foreach ([...glob($this->cacheDir.'/git/*', GLOB_ONLYDIR), ...glob($this->cacheDir.'/snapshots/*/*', GLOB_ONLYDIR)] as $dir) {
            if (!isset($this->used[substr($dir, strlen($this->cacheDir) + 1)])) {
                Files::remove($dir);
            }
        }
    }

    /**
     * Extracts a screenshots folder's expected files, validates the manifest and
     * converts the images into $dir.
     *
     * @param Git    $git  the project's clone
     * @param string $tree the folder's tree id
     * @param string $dir  the cache entry to create
     *
     * @throws \RuntimeException if the folder or its manifest is invalid
     * @throws \JsonException    if manifest.json isn't valid JSON
     */
    private function convert(Git $git, string $tree, string $dir): void
    {
        $work = $dir.'.tmp';
        Files::remove($work);
        Files::remove($dir);

        $paths = array_values(array_filter($git->files($tree), static fn (string $path) => 1 === preg_match(self::FILE_PATTERN, $path)));
        if (!in_array('manifest.json', $paths, true)) {
            throw new \RuntimeException('No manifest.json in '.basename($dir));
        }
        $git->extract($tree, $paths, $work.'/files');
        Manifest::fromFile($work.'/files/manifest.json');

        mkdir($work.'/out/screenshots', recursive: true);
        mkdir($work.'/out/diffs');
        copy($work.'/files/manifest.json', $work.'/out/manifest.json');
        $images = [];
        foreach (glob($work.'/files/{screenshots,diffs}/*.png', GLOB_BRACE) as $png) {
            $path = basename(dirname($png)).'/'.basename($png);
            $converted = $this->converter->convert($png, $work.'/out/'.substr($path, 0, -4));
            $images[$path] = substr($converted, strlen($work.'/out/'));
        }
        file_put_contents($work.'/out/images.json', json_encode($images, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

        // Moved into place last, so an interrupted build never leaves a half entry.
        rename($work.'/out', $dir);
        Files::remove($work);
    }
}
