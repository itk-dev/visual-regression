<?php

declare(strict_types=1);

namespace ItkDev\VisualRegression;

use Twig\Environment;
use Twig\Extension\CoreExtension;
use Twig\Loader\FilesystemLoader;
use Twig\TwigFunction;

/**
 * Renders the static site: Twig pages, the converted images and the assets
 * (including the copied design system). All links are relative, so the site
 * works under any path.
 */
final class Renderer
{
    private const array STATUS_ORDER = ['changed' => 0, 'added' => 1, 'removed' => 2, 'unchanged' => 3];

    private readonly Environment $twig;

    /**
     * @param string $siteDir   the site/ directory (templates, public assets)
     * @param string $outputDir where to write the site; emptied by build()
     * @param string $siteRepo  this repo, "owner/repo", for the refresh links
     */
    public function __construct(
        private readonly string $siteDir,
        private readonly string $outputDir,
        private readonly string $siteRepo,
    ) {
        $this->twig = new Environment(new FilesystemLoader($siteDir.'/templates'), ['strict_variables' => true]);
        $this->twig->getExtension(CoreExtension::class)->setTimezone('Europe/Copenhagen');
        $this->twig->addFunction(new TwigFunction('comparison_path', self::comparisonPath(...)));
    }

    /**
     * Writes the whole site: index, project, gallery and comparison pages,
     * the images and diffs, and the assets.
     *
     * @param list<Project> $projects every project from projects.json, with its snapshots
     *
     * @throws \Twig\Error\Error if a template fails to render
     */
    public function build(array $projects): void
    {
        Files::remove($this->outputDir);
        mkdir($this->outputDir, recursive: true);
        $this->copyAssets();

        $refreshUrl = sprintf('https://github.com/%s/actions/workflows/site.yml', $this->siteRepo);
        $this->page('index.html.twig', '', ['projects' => $projects, 'refresh_url' => $refreshUrl]);

        foreach ($projects as $project) {
            if (null !== $project->problem) {
                continue;
            }

            $this->publishImages($project);
            foreach ($project->snapshots as $snapshot) {
                $this->page('gallery.html.twig', $project->slug.'/'.$snapshot->id, [
                    'project' => $project,
                    'snapshot' => $snapshot,
                    'groups' => $this->gallery($project, $snapshot),
                ]);
                $comparison = $project->comparisonOf($snapshot);
                if (null !== $comparison) {
                    $this->page('comparison.html.twig', self::comparisonPath($project, $snapshot), [
                        'project' => $project,
                        'comparison' => $comparison,
                        'groups' => $this->comparison($project, $comparison),
                    ]);
                }
            }

            $this->page('project.html.twig', $project->slug, ['project' => $project]);
        }
    }

    /**
     * The path of a snapshot's comparison page. Also available in templates
     * as comparison_path().
     *
     * @param Project  $project  the project
     * @param Snapshot $snapshot a snapshot that has a comparison
     *
     * @return string e.g. "foo/1.2.3...1.2.2"
     */
    public static function comparisonPath(Project $project, Snapshot $snapshot): string
    {
        return sprintf('%s/%s...%s', $project->slug, $snapshot->id, $project->comparisonOf($snapshot)?->base->id);
    }

    /**
     * Builds the view model for a comparison page: the shots that aren't
     * unchanged, grouped by user, with their old, new and diff images.
     *
     * @param Project    $project    the project
     * @param Comparison $comparison the comparison to show
     *
     * @return array<string, list<array<string, mixed>>> user => shots
     */
    private function comparison(Project $project, Comparison $comparison): array
    {
        $groups = [];
        foreach ($comparison->shots as $shot) {
            if ('unchanged' === $shot['status']) {
                continue;
            }
            $diff = 'changed' === $shot['status'] ? ($project->diffs[$shot['old'].'-'.$shot['new']] ?? null) : null;
            $groups[$shot['user']][] = $shot + [
                'new' => $this->imageUrl($project, $shot['new']),
                'old' => $this->imageUrl($project, $shot['old']),
                'diff_image' => null === $diff ? null : $project->slug.'/diffs/'.basename($diff['file']),
                'diff_percent' => $diff['percent'] ?? null,
            ];
        }
        foreach ($groups as &$shots) {
            usort($shots, static fn (array $a, array $b) => self::STATUS_ORDER[$a['status']] <=> self::STATUS_ORDER[$b['status']]
                ?: ($b['diff_percent'] ?? 0) <=> ($a['diff_percent'] ?? 0)
                ?: [$a['name'], $a['viewport']] <=> [$b['name'], $b['viewport']]);
        }
        unset($shots);

        return $this->anonymousFirst($groups);
    }

    /**
     * Builds the view model for a gallery page: every screenshot of a
     * snapshot, grouped by user and name.
     *
     * @param Project  $project  the project
     * @param Snapshot $snapshot the snapshot to show
     *
     * @return array<string, array<string, list<array{viewport: string, url: ?string}>>> user => name => viewports
     */
    private function gallery(Project $project, Snapshot $snapshot): array
    {
        $groups = [];
        foreach ($snapshot->shots as $shot) {
            $groups[$shot['user']][$shot['name']][] = [
                'viewport' => $shot['viewport'],
                'url' => $this->imageUrl($project, $shot['blob']),
            ];
        }
        foreach ($groups as &$names) {
            ksort($names);
        }
        unset($names);

        return $this->anonymousFirst($groups);
    }

    /**
     * Sorts groups by user name, with anonymous first.
     *
     * @template T
     *
     * @param array<string, T> $groups groups keyed by user
     *
     * @return array<string, T> the sorted groups
     */
    private function anonymousFirst(array $groups): array
    {
        uksort($groups, static fn (string $a, string $b) => ['anonymous' !== $a, $a] <=> ['anonymous' !== $b, $b]);

        return $groups;
    }

    /**
     * The URL of a screenshot's image, relative to the site root.
     *
     * @param Project     $project the project
     * @param string|null $blob    the screenshot's blob id
     *
     * @return string|null e.g. "foo/images/3f2a….webp", or null without a blob or image
     */
    private function imageUrl(Project $project, ?string $blob): ?string
    {
        $image = null === $blob ? null : ($project->images[$blob] ?? null);

        return null === $image ? null : $project->slug.'/images/'.basename($image);
    }

    /**
     * Copies a project's converted images and diffs to the site. Images are
     * named by blob id, so a screenshot held by several refs is published
     * once.
     *
     * @param Project $project the project to publish
     */
    private function publishImages(Project $project): void
    {
        $target = $this->outputDir.'/'.$project->slug;
        @mkdir($target.'/images', recursive: true);
        @mkdir($target.'/diffs', recursive: true);
        foreach ($project->images as $image) {
            copy($image, $target.'/images/'.basename($image));
        }
        foreach ($project->diffs as $diff) {
            copy($diff['file'], $target.'/diffs/'.basename($diff['file']));
        }
    }

    /**
     * Renders a template to <path>/index.html, with "root" set to the
     * relative path back to the site root.
     *
     * @param string               $template the Twig template
     * @param string               $path     the page's directory, relative to the site root ("" for the index)
     * @param array<string, mixed> $context  the template variables
     *
     * @throws \Twig\Error\Error if the template fails to render
     */
    private function page(string $template, string $path, array $context): void
    {
        $dir = rtrim($this->outputDir.'/'.$path, '/');
        @mkdir($dir, recursive: true);
        $root = '' === $path ? '' : str_repeat('../', substr_count($path, '/') + 1);
        file_put_contents($dir.'/index.html', $this->twig->render($template, $context + ['root' => $root]));
    }

    /**
     * Copies public-assets/ (the site's own CSS and JS and the design
     * system's CSS and emblems) to assets/.
     */
    private function copyAssets(): void
    {
        Files::copyDir($this->siteDir.'/public-assets', $this->outputDir.'/assets');
    }
}
