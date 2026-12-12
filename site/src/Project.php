<?php

declare(strict_types=1);

namespace ItkDev\VisualRegression;

final class Project
{
    public readonly string $name;

    /** The project's directory on the site. */
    public readonly string $slug;

    /** Set when the project isn't shown: "skipped (not public)" or an error. */
    public ?string $problem = null;

    /** @var array<string, Snapshot> by id */
    public array $snapshots = [];

    public function __construct(
        public readonly string $repo,
        ?string $name = null,
    ) {
        $repoName = explode('/', $repo)[1];
        $this->name = $name ?: $repoName;
        $this->slug = strtolower($repoName);
    }

    /**
     * Release branch snapshots, newest version first.
     *
     * @return list<Snapshot>
     */
    public function releases(): array
    {
        return $this->ofKind(Snapshot::RELEASE);
    }

    /**
     * Tag snapshots, newest version first.
     *
     * @return list<Snapshot>
     */
    public function tags(): array
    {
        return $this->ofKind(Snapshot::TAG);
    }

    /**
     * The baseline a snapshot was compared with, if that snapshot is still kept.
     */
    public function baselineOf(Snapshot $snapshot): ?Snapshot
    {
        $ref = $snapshot->manifest->baselineRef();

        return null === $ref ? null : ($this->snapshots[Snapshot::versionOf($ref)] ?? null);
    }

    /**
     * @return list<Snapshot>
     */
    private function ofKind(string $kind): array
    {
        $snapshots = array_values(array_filter($this->snapshots, static fn (Snapshot $s) => $s->kind === $kind));
        usort($snapshots, static fn (Snapshot $a, Snapshot $b) => version_compare($b->version, $a->version));

        return $snapshots;
    }
}
