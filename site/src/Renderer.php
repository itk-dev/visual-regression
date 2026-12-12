<?php

declare(strict_types=1);

namespace ItkDev\VisualRegression;

use Twig\Environment;
use Twig\Extension\CoreExtension;
use Twig\Loader\FilesystemLoader;
use Twig\TwigFunction;

/**
 * Renders the static site: Twig pages, the converted images and the design
 * system assets. All links are relative, so the site works under any path.
 */
final class Renderer
{
    private const array DESIGN_SYSTEM_ASSETS = [
        'tokens.css',
        'components.css',
        'lucide-sprite.svg',
        'logos/aak-emblem.svg',
        'logos/aak-emblem-hvid.svg',
    ];

    private const array STATUS_ORDER = ['changed' => 0, 'added' => 1, 'removed' => 2, 'unchanged' => 3];

    private readonly Environment $twig;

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
     * @param list<Project> $projects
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

            $comparisons = [];
            foreach ($project->snapshots as $snapshot) {
                $this->publishSnapshot($project, $snapshot);
                $this->page('gallery.html.twig', $project->slug.'/'.$snapshot->id(), [
                    'project' => $project,
                    'snapshot' => $snapshot,
                    'groups' => $this->gallery($project, $snapshot),
                ]);
                if (Snapshot::RELEASE === $snapshot->kind && null !== $snapshot->manifest->baselineRef()) {
                    $comparison = $this->comparison($project, $snapshot);
                    $comparisons[$snapshot->id()] = $comparison;
                    $this->page('comparison.html.twig', $comparison['path'], ['project' => $project, 'comparison' => $comparison]);
                }
            }

            $this->page('project.html.twig', $project->slug, ['project' => $project, 'comparisons' => $comparisons]);
        }
    }

    /**
     * The path of a snapshot's comparison page, e.g. "foo/release-1.2.3...1.2.2".
     */
    public static function comparisonPath(Project $project, Snapshot $snapshot): string
    {
        return sprintf('%s/%s...%s', $project->slug, $snapshot->id(), Snapshot::versionOf($snapshot->manifest->baselineRef()));
    }

    /**
     * @return array<string, mixed>
     */
    private function comparison(Project $project, Snapshot $head): array
    {
        $baseline = $project->baselineOf($head);
        $groups = [];
        foreach ($head->manifest->shots() as $shot) {
            if ('unchanged' === $shot['status']) {
                continue;
            }
            $groups[$shot['user']][] = $shot + [
                'new' => $this->imageUrl($project, $head, 'screenshots/'.$shot['file']),
                'old' => null === $baseline ? null : $this->imageUrl($project, $baseline, 'screenshots/'.$shot['file']),
                'diff_image' => isset($shot['diff']) ? $this->imageUrl($project, $head, $shot['diff']) : null,
            ];
        }
        foreach ($groups as &$shots) {
            usort($shots, static fn (array $a, array $b) => self::STATUS_ORDER[$a['status']] <=> self::STATUS_ORDER[$b['status']]
                ?: ($b['diffPercent'] ?? 0) <=> ($a['diffPercent'] ?? 0)
                ?: [$a['name'], $a['viewport']] <=> [$b['name'], $b['viewport']]);
        }
        unset($shots);

        return [
            'path' => self::comparisonPath($project, $head),
            'head' => $head,
            'baseline' => $baseline,
            'baseline_label' => Snapshot::versionOf($head->manifest->baselineRef()),
            'groups' => $this->anonymousFirst($groups),
        ];
    }

    /**
     * @return array<string, array<string, list<array{viewport: string, url: ?string}>>> user => name => viewports
     */
    private function gallery(Project $project, Snapshot $snapshot): array
    {
        $groups = [];
        foreach ($snapshot->manifest->shots() as $shot) {
            if ('removed' !== $shot['status']) {
                $groups[$shot['user']][$shot['name']][] = [
                    'viewport' => $shot['viewport'],
                    'url' => $this->imageUrl($project, $snapshot, 'screenshots/'.$shot['file']),
                ];
            }
        }
        foreach ($groups as &$names) {
            ksort($names);
        }
        unset($names);

        return $this->anonymousFirst($groups);
    }

    /**
     * @template T
     *
     * @param array<string, T> $groups
     *
     * @return array<string, T>
     */
    private function anonymousFirst(array $groups): array
    {
        uksort($groups, static fn (string $a, string $b) => [$a !== 'anonymous', $a] <=> [$b !== 'anonymous', $b]);

        return $groups;
    }

    private function imageUrl(Project $project, Snapshot $snapshot, string $path): ?string
    {
        $image = $snapshot->image($path);

        return null === $image ? null : sprintf('%s/%s/%s', $project->slug, $snapshot->id(), $image);
    }

    private function publishSnapshot(Project $project, Snapshot $snapshot): void
    {
        $target = sprintf('%s/%s/%s', $this->outputDir, $project->slug, $snapshot->id());
        foreach (['screenshots', 'diffs'] as $dir) {
            Files::copyDir($snapshot->dir.'/'.$dir, $target.'/'.$dir);
        }
        copy($snapshot->dir.'/manifest.json', $target.'/manifest.json');
    }

    /**
     * @param array<string, mixed> $context
     */
    private function page(string $template, string $path, array $context): void
    {
        $dir = rtrim($this->outputDir.'/'.$path, '/');
        @mkdir($dir, recursive: true);
        $root = '' === $path ? '' : str_repeat('../', substr_count($path, '/') + 1);
        file_put_contents($dir.'/index.html', $this->twig->render($template, $context + ['root' => $root]));
    }

    private function copyAssets(): void
    {
        $designSystem = $this->siteDir.'/vendor/itk-dev/itkaarhus-design-system/assets';
        foreach (self::DESIGN_SYSTEM_ASSETS as $file) {
            @mkdir(dirname($this->outputDir.'/assets/'.$file), recursive: true);
            copy($designSystem.'/'.$file, $this->outputDir.'/assets/'.$file);
        }
        Files::copyDir($this->siteDir.'/public-assets', $this->outputDir.'/assets');
    }
}
