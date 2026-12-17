<?php

declare(strict_types=1);

namespace ItkDev\VisualRegression;

/**
 * A project from projects.json and the screenshots found for it.
 */
final class Project
{
    public readonly string $name;

    /** The project's directory on the site. */
    public readonly string $slug;

    /** Set when the project isn't shown: an error reading it. */
    public ?string $problem = null;

    /** @var array<string, Snapshot> by id */
    public array $snapshots = [];

    /** @var array<string, Comparison> by the head snapshot's id */
    public array $comparisons = [];

    /** @var list<string> open releases whose branch has no screenshots */
    public array $pending = [];

    /** @var array<string, string> blob id => its converted image in the cache */
    public array $images = [];

    /** @var array<string, array{file: string, percent: float}> "old-new" blob ids => the diff image in the cache */
    public array $diffs = [];

    /**
     * @param string      $repo the GitHub repo, "owner/repo"
     * @param string|null $name the display name; the repo name when empty
     */
    public function __construct(
        public readonly string $repo,
        ?string $name = null,
    ) {
        $repoName = explode('/', $repo)[1];
        $this->name = $name ?: $repoName;
        $this->slug = strtolower($repoName);
    }

    /**
     * The releases with screenshots: open release branches and tags.
     *
     * @return list<Snapshot> newest version first
     */
    public function releases(): array
    {
        $releases = array_values(array_filter($this->snapshots, static fn (Snapshot $s) => null !== $s->version));
        usort($releases, static fn (Snapshot $a, Snapshot $b) => version_compare($b->version, $a->version));

        return $releases;
    }

    /**
     * The releases whose release branch still exists.
     *
     * @return list<Snapshot> newest version first
     */
    public function openReleases(): array
    {
        return array_values(array_filter($this->releases(), static fn (Snapshot $s) => $s->isOpen()));
    }

    /**
     * The default branch's screenshots.
     *
     * @return Snapshot|null null if the default branch has none
     */
    public function defaultBranch(): ?Snapshot
    {
        foreach ($this->snapshots as $snapshot) {
            if ('branch' === $snapshot->kind) {
                return $snapshot;
            }
        }

        return null;
    }

    /**
     * A snapshot's comparison with the release before it.
     *
     * @param Snapshot $snapshot the newer snapshot
     *
     * @return Comparison|null null if there's no earlier release to compare with
     */
    public function comparisonOf(Snapshot $snapshot): ?Comparison
    {
        return $this->comparisons[$snapshot->id] ?? null;
    }
}
