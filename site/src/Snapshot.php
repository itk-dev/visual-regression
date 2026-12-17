<?php

declare(strict_types=1);

namespace ItkDev\VisualRegression;

/**
 * A project's screenshots (tests/visual/snapshots/) in one ref: a release
 * branch, a version tag or the default branch.
 */
final class Snapshot
{
    /**
     * @param string                                                        $id         the snapshot's directory on the site: the version, or the branch name
     * @param string                                                        $label      the name shown, e.g. "1.2.3" or "develop"
     * @param string|null                                                   $version    the release, e.g. "1.2.3"; null for the default branch
     * @param string                                                        $kind       "release" (an open release branch), "tag" or "branch" (the default branch)
     * @param string                                                        $sha        the commit
     * @param string                                                        $tree       the folder's tree id: changes only when its screenshots do
     * @param \DateTimeImmutable                                            $date       the commit's date
     * @param string|null                                                   $playwright the Playwright version in tests/visual/package.json
     * @param array<string, array{blob: string, user: string, name: string, viewport: string}> $shots file name => the shot
     */
    public function __construct(
        public readonly string $id,
        public readonly string $label,
        public readonly ?string $version,
        public readonly string $kind,
        public readonly string $sha,
        public readonly string $tree,
        public readonly \DateTimeImmutable $date,
        public readonly ?string $playwright,
        public readonly array $shots,
    ) {
    }

    /**
     * Whether it's read from a release branch, i.e. not released yet.
     *
     * @return bool true for an open release
     */
    public function isOpen(): bool
    {
        return 'release' === $this->kind;
    }
}
