<?php

declare(strict_types=1);

namespace ItkDev\VisualRegression;

/**
 * Finds a project's screenshots (tests/visual/snapshots/) on its open release
 * branches, its newest version tags and its default branch, compares each
 * with the release before it, and converts the images it needs in the
 * cache. Images are cached by blob id and diffs by pair of blob ids, so a
 * screenshot is only converted once, however many refs hold it.
 */
final class SnapshotFetcher
{
    public const string SNAPSHOTS_PATH = 'tests/visual/snapshots';

    public const string PACKAGE_PATH = 'tests/visual/package.json';

    /** How many of the newest version tags are shown (the history). */
    public const int TAGS = 6;

    private const string VERSION_PATTERN = '/^v?(\d+\.\d+\.\d+)$/';

    // One part of a file name: letters, digits, _ and single dashes.
    private const string NAME_PATTERN = '/^[A-Za-z0-9_]+(-[A-Za-z0-9_]+)*$/';

    /** @var array<string, true> cache entries used by this build */
    private array $used = [];

    /**
     * @param ImageConverter $converter converts the screenshots to WebP and draws the diffs
     * @param string         $cacheDir  where clones, images and diffs are kept between builds
     * @param string|null    $localDir  read repos from <dir>/<owner>/<repo> instead of GitHub (local preview)
     */
    public function __construct(
        private readonly ImageConverter $converter,
        private readonly string $cacheDir,
        private readonly ?string $localDir = null,
    ) {
    }

    /**
     * Reads a project's snapshots and comparisons, and converts its images:
     * - each release/X.Y.Z branch (an open release; pending if it has no
     *   screenshots), compared with the highest tag below X.Y.Z,
     * - the newest X.Y.Z tags, each compared with the tag before it,
     * - the default branch, compared with the newest tag.
     * A version that is both a branch and a tag is taken from the branch.
     *
     * @param Project $project the project to read
     * @param bool    $refresh convert its images and diffs again even if they're cached
     *
     * @throws \RuntimeException if the repo can't be read or a screenshot isn't a PNG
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
            $isBranch = 'heads' === $kind;
            $name = $isBranch ? substr($name, strlen('release/')) : $name;
            if (preg_match(self::VERSION_PATTERN, $name, $matches)) {
                if ($isBranch) {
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

        // Release branches first (open), then tags, then the default branch.
        $sources = [];
        foreach (array_keys($branches) as $version) {
            $sources[] = ['ref' => $local['release/'.$version], 'version' => (string) $version, 'kind' => 'release', 'label' => 'release/'.$version];
        }
        foreach (array_keys($tags) as $version) {
            $sources[] = ['ref' => $local['tags/'.$version], 'version' => (string) $version, 'kind' => 'tag', 'label' => (string) $version];
        }
        $sources[] = ['ref' => $local['default'], 'version' => null, 'kind' => 'branch', 'label' => $remote['default']];

        foreach ($sources as $source) {
            $id = $source['version'] ?? self::branchId($source['label']);
            if (isset($project->snapshots[$id])) {
                continue;
            }
            $tree = $git->treeId($source['ref'], self::SNAPSHOTS_PATH);
            $shots = null === $tree ? [] : self::shots($git->blobs($tree));
            if ([] === $shots) {
                if ('release' === $source['kind']) {
                    $project->pending[] = $source['version'];
                }
                continue;
            }
            $commit = $git->commit($source['ref']);
            $project->snapshots[$id] = new Snapshot(
                $id,
                $source['label'],
                $source['version'],
                $source['kind'],
                $commit['sha'],
                $tree,
                $commit['date'],
                $this->playwrightVersion($git, $source['ref']),
                $shots,
            );
        }

        $this->compare($project);
        $this->convert($git, $project, $refresh);
    }

    /**
     * Removes the cache entries this build didn't use (projects no longer
     * listed, images and diffs no ref holds any more), so the cache doesn't
     * grow. Call it after every fetch() of the build.
     */
    public function prune(): void
    {
        foreach ([...glob($this->cacheDir.'/git/*', GLOB_ONLYDIR), ...glob($this->cacheDir.'/{images,diffs}/*', GLOB_BRACE)] as $path) {
            if (!isset($this->used[substr($path, strlen($this->cacheDir) + 1)])) {
                Files::remove($path);
            }
        }
    }

    /**
     * Compares each snapshot with the release before it: a version with the
     * highest tag below it, the default branch with the newest tag.
     *
     * @param Project $project the project, with its snapshots read
     */
    private function compare(Project $project): void
    {
        $tags = array_values(array_filter($project->snapshots, static fn (Snapshot $s) => 'tag' === $s->kind));
        usort($tags, static fn (Snapshot $a, Snapshot $b) => version_compare($b->version, $a->version));

        foreach ($project->snapshots as $snapshot) {
            foreach ($tags as $tag) {
                if (null === $snapshot->version || version_compare($tag->version, $snapshot->version, '<')) {
                    $project->comparisons[$snapshot->id] = new Comparison($snapshot, $tag);
                    break;
                }
            }
        }
    }

    /**
     * Converts every screenshot the project's snapshots hold and draws the
     * diffs of its comparisons, unless they're cached. Only the files that
     * are missing are fetched from the repo.
     *
     * @param Git     $git     the project's clone
     * @param Project $project the project, with its snapshots and comparisons
     * @param bool    $refresh convert everything again
     *
     * @throws \RuntimeException if a screenshot isn't a PNG
     */
    private function convert(Git $git, Project $project, bool $refresh): void
    {
        // Where each blob can be read from: a tree and a file name in it.
        $sources = [];
        foreach ($project->snapshots as $snapshot) {
            foreach ($snapshot->shots as $file => $shot) {
                $sources[$shot['blob']] ??= [$snapshot->tree, $file];
            }
        }

        $missingImages = [];
        foreach (array_keys($sources) as $blob) {
            $cached = $refresh ? null : $this->cached('images/'.$blob);
            if (null === $cached) {
                $missingImages[] = $blob;
            } else {
                $project->images[$blob] = $cached;
            }
        }
        $missingDiffs = [];
        foreach ($project->comparisons as $comparison) {
            foreach ($comparison->changedPairs() as [$old, $new]) {
                $pair = $old.'-'.$new;
                $this->used['diffs/'.$pair.'.json'] = true;
                $info = $refresh ? null : $this->cachedDiff($pair);
                if (null === $info) {
                    $missingDiffs[$pair] = [$old, $new];
                } else {
                    $project->diffs[$pair] = $info;
                }
            }
        }

        $needed = array_unique([...$missingImages, ...array_merge(...array_values($missingDiffs))]);
        if ([] === $needed) {
            return;
        }

        // The PNGs, fetched per tree in one go.
        $work = $this->cacheDir.'/work';
        Files::remove($work);
        $byTree = [];
        foreach ($needed as $blob) {
            [$tree, $file] = $sources[$blob];
            $byTree[$tree][] = $file;
        }
        foreach ($byTree as $tree => $files) {
            $git->extract($tree, $files, $work.'/'.$tree);
        }
        $png = static fn (string $blob): string => $work.'/'.$sources[$blob][0].'/'.$sources[$blob][1];

        @mkdir($this->cacheDir.'/images', recursive: true);
        foreach ($missingImages as $blob) {
            $file = $this->converter->convert($png($blob), $this->cacheDir.'/images/'.$blob);
            $project->images[$blob] = $file;
            $this->used['images/'.basename($file)] = true;
        }

        @mkdir($this->cacheDir.'/diffs', recursive: true);
        foreach ($missingDiffs as $pair => [$old, $new]) {
            $diff = $this->converter->diff($png($old), $png($new), $this->cacheDir.'/diffs/'.$pair);
            file_put_contents($this->cacheDir.'/diffs/'.$pair.'.json', json_encode(['file' => basename($diff['file']), 'percent' => $diff['percent']]));
            $project->diffs[$pair] = $diff;
            $this->used['diffs/'.basename($diff['file'])] = true;
        }

        Files::remove($work);
    }

    /**
     * A converted image in the cache, marked as used.
     *
     * @param string $base its path relative to the cache, without extension
     *
     * @return string|null its full path, or null if it isn't cached
     */
    private function cached(string $base): ?string
    {
        foreach (['webp', 'png'] as $extension) {
            if (is_file($this->cacheDir.'/'.$base.'.'.$extension)) {
                $this->used[$base.'.'.$extension] = true;

                return $this->cacheDir.'/'.$base.'.'.$extension;
            }
        }

        return null;
    }

    /**
     * A diff in the cache, marked as used.
     *
     * @param string $pair "old-new" blob ids
     *
     * @return array{file: string, percent: float}|null the diff image's full path and share of differing pixels, or null if it isn't cached
     */
    private function cachedDiff(string $pair): ?array
    {
        $json = $this->cacheDir.'/diffs/'.$pair.'.json';
        if (!is_file($json)) {
            return null;
        }
        $info = json_decode(file_get_contents($json), true);
        $file = $this->cacheDir.'/diffs/'.($info['file'] ?? '');
        if (!is_file($file)) {
            return null;
        }
        $this->used['diffs/'.$info['file']] = true;

        return ['file' => $file, 'percent' => (float) $info['percent']];
    }

    /**
     * The Playwright version a commit's screenshots were taken with.
     *
     * @param Git    $git the project's clone
     * @param string $ref the commit
     *
     * @return string|null @playwright/test in tests/visual/package.json, or null if it isn't there
     */
    private function playwrightVersion(Git $git, string $ref): ?string
    {
        try {
            $package = json_decode($git->blob($ref.':'.self::PACKAGE_PATH), true, flags: JSON_THROW_ON_ERROR);
        } catch (\RuntimeException|\JsonException) {
            return null;
        }
        $version = $package['devDependencies']['@playwright/test'] ?? $package['dependencies']['@playwright/test'] ?? null;

        return is_string($version) ? $version : null;
    }

    /**
     * The screenshots among a folder's files: "[user--]name--viewport.png".
     * Other files are ignored.
     *
     * @param array<string, string> $blobs file name => blob id
     *
     * @return array<string, array{blob: string, user: string, name: string, viewport: string}> file name => the shot
     */
    private static function shots(array $blobs): array
    {
        $shots = [];
        foreach ($blobs as $file => $blob) {
            if (!str_ends_with($file, '.png')) {
                continue;
            }
            $parts = explode('--', substr($file, 0, -4));
            if (2 === count($parts)) {
                array_unshift($parts, 'anonymous');
            }
            if (3 !== count($parts) || [] !== array_filter($parts, static fn (string $part) => 1 !== preg_match(self::NAME_PATTERN, $part))) {
                continue;
            }
            [$user, $name, $viewport] = $parts;
            $shots[$file] = ['blob' => $blob, 'user' => $user, 'name' => $name, 'viewport' => $viewport];
        }

        return $shots;
    }

    /**
     * A branch name usable as a directory on the site.
     *
     * @param string $branch e.g. "develop" or "feature/x"
     *
     * @return string e.g. "develop" or "feature-x"
     */
    private static function branchId(string $branch): string
    {
        return trim(preg_replace('/[^a-z0-9_.-]+/', '-', strtolower($branch)), '-.') ?: 'default';
    }
}
