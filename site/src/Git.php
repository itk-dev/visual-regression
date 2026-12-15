<?php

declare(strict_types=1);

namespace ItkDev\VisualRegression;

/**
 * A bare, partial clone of a project's repo in the cache. Only commits and
 * trees are fetched; file contents are fetched when a snapshot folder is
 * extracted. Git runs without credentials, so only public repos can be read.
 */
final class Git
{
    /**
     * @param string $dir the bare repository
     */
    private function __construct(private readonly string $dir)
    {
    }

    /**
     * Opens the cached clone of a repo, creating it if needed.
     *
     * @param string $dir the bare repository to use
     * @param string $url the repo's URL (or path, for a local preview)
     *
     * @return self the clone
     *
     * @throws \RuntimeException if git fails
     */
    public static function open(string $dir, string $url): self
    {
        $git = new self($dir);
        if (!is_dir($dir)) {
            @mkdir(dirname($dir), recursive: true);
            self::exec(['git', 'init', '--quiet', '--bare', $dir]);
            $git->run('remote', 'add', 'origin', $url);
        }
        $git->run('remote', 'set-url', 'origin', $url);

        return $git;
    }

    /**
     * The name of the repo's default branch.
     *
     * @return string e.g. "develop"
     *
     * @throws \RuntimeException if the repo doesn't exist or isn't public
     */
    public function defaultBranch(): string
    {
        try {
            $output = $this->run('ls-remote', '--symref', 'origin', 'HEAD');
        } catch (\RuntimeException) {
            throw new \RuntimeException('the repo can\'t be read (not found or not public)');
        }
        if (!preg_match('#^ref: refs/heads/(\S+)\tHEAD$#m', $output, $matches)) {
            throw new \RuntimeException('the repo has no default branch');
        }

        return $matches[1];
    }

    /**
     * Fetches the latest commit of the default branch and of every release
     * branch, without file contents. Release branches that are gone are
     * dropped.
     *
     * @param string $defaultBranch the default branch's name, from defaultBranch()
     *
     * @return array<string, string> branch name => local ref, the default branch first
     *
     * @throws \RuntimeException if the fetch fails
     */
    public function fetchBranches(string $defaultBranch): array
    {
        $this->run('fetch', '--quiet', '--depth=1', '--filter=blob:none', '--prune', '--no-tags', 'origin',
            '+HEAD:refs/vr/default', '+refs/heads/release/*:refs/vr/release/*');

        $branches = [$defaultBranch => 'refs/vr/default'];
        foreach (array_filter(explode("\n", $this->run('for-each-ref', '--format=%(refname)', 'refs/vr/release/'))) as $ref) {
            $branches[substr($ref, strlen('refs/vr/'))] = $ref;
        }

        return $branches;
    }

    /**
     * Lists a directory in a commit.
     *
     * @param string $ref  the commit, e.g. "refs/vr/default"
     * @param string $path the directory, e.g. "tests/visual/snapshots"
     *
     * @return array<string, array{type: string, mode: string, object: string}> entry name => its type, mode and object id; empty if the directory doesn't exist
     *
     * @throws \RuntimeException if git fails
     */
    public function listDir(string $ref, string $path): array
    {
        $entries = [];
        foreach (array_filter(explode("\0", $this->run('ls-tree', '-z', $ref, '--', $path.'/'))) as $line) {
            [$info, $entryPath] = explode("\t", $line, 2);
            [$mode, $type, $object] = explode(' ', $info);
            $entries[basename($entryPath)] = ['type' => $type, 'mode' => $mode, 'object' => $object];
        }

        return $entries;
    }

    /**
     * The contents of a file (or a symlink's target).
     *
     * @param string $object the blob's id
     *
     * @return string the contents
     *
     * @throws \RuntimeException if git fails
     */
    public function blob(string $object): string
    {
        return $this->run('cat-file', 'blob', $object);
    }

    /**
     * The paths of every file in a tree.
     *
     * @param string $tree the tree's id
     *
     * @return list<string> paths relative to the tree
     *
     * @throws \RuntimeException if git fails
     */
    public function files(string $tree): array
    {
        return array_values(array_filter(explode("\0", $this->run('ls-tree', '-r', '-z', '--name-only', $tree))));
    }

    /**
     * Writes some of a tree's files to a directory. The contents are fetched
     * in one go.
     *
     * @param string       $tree  the tree's id
     * @param list<string> $paths the files to write, from files()
     * @param string       $dir   the directory to write into
     *
     * @throws \RuntimeException if git or tar fails
     */
    public function extract(string $tree, array $paths, string $dir): void
    {
        $tar = $dir.'.tar';
        @mkdir($dir, recursive: true);
        $this->run('archive', '--format=tar', '-o', $tar, $tree);
        self::exec(['tar', '-x', '-f', $tar, '-C', $dir, '--', ...$paths]);
        unlink($tar);
    }

    /**
     * Runs a git command in the repository.
     *
     * @param string ...$args the arguments after "git"
     *
     * @return string the command's output
     *
     * @throws \RuntimeException if the command fails
     */
    private function run(string ...$args): string
    {
        // No credentials of any kind, and no background maintenance.
        return self::exec(['git', '-c', 'credential.helper=', '-c', 'maintenance.auto=false', '--git-dir='.$this->dir, ...$args]);
    }

    /**
     * Runs a command without a shell.
     *
     * @param list<string> $command the command and its arguments
     *
     * @return string the command's output
     *
     * @throws \RuntimeException if the command fails
     */
    private static function exec(array $command): string
    {
        // Errors go to a file, so a full error pipe can't block the output pipe.
        $errors = tmpfile();
        $process = proc_open($command, [1 => ['pipe', 'w'], 2 => $errors], $pipes, env_vars: getenv() + ['GIT_TERMINAL_PROMPT' => '0']);
        $output = stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        if (0 !== proc_close($process)) {
            rewind($errors);
            throw new \RuntimeException(sprintf('%s failed: %s', implode(' ', array_slice($command, 0, 6)), trim(stream_get_contents($errors))));
        }

        return $output;
    }
}
