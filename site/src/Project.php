<?php

declare(strict_types=1);

namespace ItkDev\VisualRegression;

/**
 * A project from projects.json and the snapshots found for it.
 */
final class Project
{
    public readonly string $name;

    /** The project's directory on the site. */
    public readonly string $slug;

    /** Set when the project isn't shown: "skipped (not public)" or an error. */
    public ?string $problem = null;

    /** @var array<string, Snapshot> by id */
    public array $snapshots = [];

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
     * Release branch snapshots.
     *
     * @return list<Snapshot> newest version first
     */
    public function releases(): array
    {
        return $this->ofKind(Snapshot::RELEASE);
    }

    /**
     * Tag snapshots.
     *
     * @return list<Snapshot> newest version first
     */
    public function tags(): array
    {
        return $this->ofKind(Snapshot::TAG);
    }

    /**
     * The baseline a snapshot was compared with.
     *
     * @param Snapshot $snapshot the snapshot whose baseline to find
     *
     * @return Snapshot|null the baseline tag snapshot, or null if there was none or it has been pruned
     */
    public function baselineOf(Snapshot $snapshot): ?Snapshot
    {
        $ref = $snapshot->manifest->baselineRef();

        return null === $ref ? null : ($this->snapshots[Snapshot::versionOf($ref)] ?? null);
    }

    /**
     * The project's snapshots of one kind.
     *
     * @param string $kind Snapshot::RELEASE or Snapshot::TAG
     *
     * @return list<Snapshot> newest version first
     */
    private function ofKind(string $kind): array
    {
        $snapshots = array_values(array_filter($this->snapshots, static fn (Snapshot $s) => $s->kind === $kind));
        usort($snapshots, static fn (Snapshot $a, Snapshot $b) => version_compare($b->version, $a->version));

        return $snapshots;
    }
}
