#!/usr/bin/env php
<?php

/**
 * Builds the overview site into site/build/.
 *
 *   php site/bin/build.php [--project=owner/repo] [--local=DIR]
 *
 * --project  convert that project's screenshots again instead of using the cache
 * --local    read the projects' git repos from DIR/<owner>/<repo> instead of GitHub (preview)
 *
 * Writes changed=true|false to $GITHUB_OUTPUT: whether any project or
 * snapshot differs from the previous build, so scheduled runs can skip the
 * deploy.
 */

declare(strict_types=1);

use ItkDev\VisualRegression\ImageConverter;
use ItkDev\VisualRegression\Project;
use ItkDev\VisualRegression\ProjectList;
use ItkDev\VisualRegression\Renderer;
use ItkDev\VisualRegression\Snapshot;
use ItkDev\VisualRegression\SnapshotFetcher;

require dirname(__DIR__).'/vendor/autoload.php';

// Full-page screenshots can be large.
ini_set('memory_limit', '-1');

$options = getopt('', ['project:', 'local:']);
$siteDir = dirname(__DIR__);
$repoDir = dirname($siteDir);

$fetcher = new SnapshotFetcher(new ImageConverter(), $siteDir.'/var/cache', $options['local'] ?? null);

$projects = (new ProjectList())->load($repoDir.'/projects.json');
foreach ($projects as $project) {
    try {
        $fetcher->fetch($project, ($options['project'] ?? null) === $project->repo);
        echo sprintf("%s: %d releases with screenshots\n", $project->repo, count($project->snapshots));
    } catch (Throwable $e) {
        // One broken project must not take the whole overview down.
        $project->problem = 'error: '.$e->getMessage();
        $project->snapshots = [];
        $project->comparisons = [];
        $project->pending = [];
        fwrite(STDERR, "{$project->repo}: {$e->getMessage()}\n");
    }
}

// A folder's tree id changes only when its screenshots do.
$fingerprint = sha1(json_encode(array_map(static fn (Project $project) => [
    $project->repo,
    $project->name,
    $project->problem,
    $project->pending,
    array_map(static fn (Snapshot $snapshot) => [$snapshot->id, $snapshot->kind, $snapshot->tree, $snapshot->playwright], $project->snapshots),
], $projects)));
$fingerprintFile = $siteDir.'/var/cache/fingerprint';
$changed = !is_file($fingerprintFile) || file_get_contents($fingerprintFile) !== $fingerprint;
@mkdir(dirname($fingerprintFile), recursive: true);
file_put_contents($fingerprintFile, $fingerprint);
if ($output = getenv('GITHUB_OUTPUT')) {
    file_put_contents($output, 'changed='.($changed ? 'true' : 'false')."\n", FILE_APPEND);
}
echo $changed ? "Snapshots changed since the last build\n" : "No snapshot changes since the last build\n";

(new Renderer($siteDir, $siteDir.'/build', getenv('GITHUB_REPOSITORY') ?: 'itk-dev/visual-regression'))->build($projects);
$fetcher->prune();

echo "Built {$siteDir}/build\n";
