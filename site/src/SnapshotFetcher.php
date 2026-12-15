<?php

declare(strict_types=1);

namespace ItkDev\VisualRegression;

/**
 * Finds a project's release folders (tests/visual/snapshots/X.Y.Z/) on its
 * default branch and its release branches, and turns each into a converted
 * Snapshot in the cache. Cache entries are keyed by the folder's git tree
 * id, so a folder is only processed again when its contents change.
 */
final class SnapshotFetcher
{
    public const string SNAPSHOTS_PATH = 'tests/visual/snapshots';

    private const string VERSION_PATTERN = '/^\d+\.\d+\.\d+$/';

    // Only these files of a release folder are used; other paths are never read.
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
     * Reads a project's release folders into its snapshots and baseline.
     * A version on its own release branch is taken from there (it's open);
     * otherwise from the default branch, or else from any release branch.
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

        $defaultBranch = $git->defaultBranch();
        $folders = [];
        foreach ($git->fetchBranches($defaultBranch) as $branch => $ref) {
            foreach ($git->listDir($ref, self::SNAPSHOTS_PATH) as $name => $entry) {
                if ('tree' === $entry['type'] && preg_match(self::VERSION_PATTERN, $name)) {
                    $folders[$name][$branch] = $entry['object'];
                } elseif ('baseline' === $name && '120000' === $entry['mode'] && $branch === $defaultBranch) {
                    $project->baseline = trim($git->blob($entry['object']));
                }
            }
        }

        foreach ($folders as $version => $trees) {
            $version = (string) $version;
            $open = isset($trees['release/'.$version]);
            $branch = $open ? 'release/'.$version : (isset($trees[$defaultBranch]) ? $defaultBranch : array_key_last($trees));
            $tree = $trees[$branch];

            $dir = sprintf('snapshots/%s/%s@%s', $key, $version, substr($tree, 0, 12));
            $this->used[$dir] = true;
            if ($refresh || !is_file($this->cacheDir.'/'.$dir.'/images.json')) {
                $this->convert($git, $tree, $this->cacheDir.'/'.$dir);
            }

            $project->snapshots[$version] = new Snapshot(
                $version,
                $branch,
                $open,
                $this->cacheDir.'/'.$dir,
                Manifest::fromFile($this->cacheDir.'/'.$dir.'/manifest.json'),
                json_decode(file_get_contents($this->cacheDir.'/'.$dir.'/images.json'), true, flags: JSON_THROW_ON_ERROR),
            );
        }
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
     * Extracts a release folder's expected files, validates the manifest and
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
