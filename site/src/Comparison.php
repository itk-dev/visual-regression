<?php

declare(strict_types=1);

namespace ItkDev\VisualRegression;

/**
 * One snapshot compared with an earlier one. A screenshot whose file is the
 * same blob in both is unchanged: Playwright only rewrites a screenshot that
 * differs, so a different blob is a change.
 */
final class Comparison
{
    public const array STATUSES = ['changed', 'added', 'removed', 'unchanged'];

    /**
     * Every shot of either snapshot with its status, sorted by file name.
     *
     * @var list<array{file: string, status: string, user: string, name: string, viewport: string, old: ?string, new: ?string}>
     */
    public readonly array $shots;

    /**
     * @param Snapshot $head the newer snapshot
     * @param Snapshot $base the snapshot it's compared with
     */
    public function __construct(
        public readonly Snapshot $head,
        public readonly Snapshot $base,
    ) {
        $shots = [];
        foreach ($head->shots + $base->shots as $file => $shot) {
            $old = $base->shots[$file]['blob'] ?? null;
            $new = $head->shots[$file]['blob'] ?? null;
            $status = match (true) {
                null === $old => 'added',
                null === $new => 'removed',
                $old === $new => 'unchanged',
                default => 'changed',
            };
            $shots[] = [
                'file' => $file,
                'status' => $status,
                'user' => $shot['user'],
                'name' => $shot['name'],
                'viewport' => $shot['viewport'],
                'old' => $old,
                'new' => $new,
            ];
        }
        usort($shots, static fn (array $a, array $b) => $a['file'] <=> $b['file']);
        $this->shots = $shots;
    }

    /**
     * The number of shots per status.
     *
     * @return array{total: int, changed: int, added: int, removed: int, unchanged: int} total counts the head's shots
     */
    public function summary(): array
    {
        $summary = array_fill_keys(self::STATUSES, 0);
        foreach ($this->shots as $shot) {
            ++$summary[$shot['status']];
        }

        return ['total' => count($this->head->shots)] + $summary;
    }

    /**
     * The changed shots' blob pairs, for their diff images.
     *
     * @return list<array{0: string, 1: string}> [old blob, new blob]
     */
    public function changedPairs(): array
    {
        $pairs = [];
        foreach ($this->shots as $shot) {
            if ('changed' === $shot['status']) {
                $pairs[] = [$shot['old'], $shot['new']];
            }
        }

        return $pairs;
    }

    /**
     * Whether the two snapshots were taken with different Playwright
     * versions, so changes may come from the browser rather than the site.
     *
     * @return bool true if both versions are known and differ
     */
    public function playwrightDiffers(): bool
    {
        return null !== $this->head->playwright && null !== $this->base->playwright
            && $this->head->playwright !== $this->base->playwright;
    }
}
