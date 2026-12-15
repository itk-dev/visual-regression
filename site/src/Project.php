<?php

declare(strict_types=1);

namespace ItkDev\VisualRegression;

/**
 * A project from projects.json and the releases' screenshots found for it.
 */
final class Project
{
    public readonly string $name;

    /** The project's directory on the site. */
    public readonly string $slug;

    /** Set when the project isn't shown: an error reading it. */
    public ?string $problem = null;

    /** @var array<string, Snapshot> by version */
    public array $snapshots = [];

    /** @var list<string> open releases whose screenshots haven't been taken yet */
    public array $pending = [];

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
     * Every release with screenshots.
     *
     * @return list<Snapshot> newest version first
     */
    public function releases(): array
    {
        $snapshots = array_values($this->snapshots);
        usort($snapshots, static fn (Snapshot $a, Snapshot $b) => version_compare($b->version, $a->version));

        return $snapshots;
    }

    /**
     * The releases whose release branch still exists.
     *
     * @return list<Snapshot> newest version first
     */
    public function openReleases(): array
    {
        return array_values(array_filter($this->releases(), static fn (Snapshot $s) => $s->open));
    }

    /**
     * The release a snapshot was compared with.
     *
     * @param Snapshot $snapshot the snapshot whose previous release to find
     *
     * @return Snapshot|null the previous release's snapshot, or null if there was none or it's not among those read
     */
    public function previousOf(Snapshot $snapshot): ?Snapshot
    {
        $version = $snapshot->manifest->previousVersion();

        return null === $version ? null : ($this->snapshots[$version] ?? null);
    }
}
