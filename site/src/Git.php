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
     * The repo's default branch, release branches and tags, as they are on
     * GitHub.
     *
     * @return array{default: string, refs: list<string>} the default branch's name and the full names of the release branches and tags
     *
     * @throws \RuntimeException if the repo doesn't exist or isn't public
     */
    public function remoteRefs(): array
    {
        try {
            $output = $this->run('ls-remote', '--symref', 'origin', 'HEAD', 'refs/heads/release/*', 'refs/tags/*');
        } catch (\RuntimeException) {
            throw new \RuntimeException('the repo can\'t be read (not found or not public)');
        }
        if (!preg_match('#^ref: refs/heads/(\S+)\tHEAD$#m', $output, $matches)) {
            throw new \RuntimeException('the repo has no default branch');
        }
        preg_match_all('#^[0-9a-f]+\t(refs/(?:heads/release|tags)/[^\s^]+)$#m', $output, $refs);

        return ['default' => $matches[1], 'refs' => $refs[1]];
    }

    /**
     * Fetches the latest commit of the default branch and of some branches
     * and tags, without file contents. Earlier fetched refs that aren't
     * asked for any more are dropped.
     *
     * @param array<string, string> $refs local name => remote ref, e.g. "tags/1.2.3" => "refs/tags/v1.2.3"
     *
     * @return array<string, string> local name => local ref, with "default" for the default branch
     *
     * @throws \RuntimeException if the fetch fails
     */
    public function fetch(array $refs): array
    {
        $local = ['default' => 'refs/vr/default'];
        $refspecs = ['+HEAD:refs/vr/default'];
        foreach ($refs as $name => $remote) {
            $local[$name] = 'refs/vr/'.$name;
            $refspecs[] = sprintf('+%s:refs/vr/%s', $remote, $name);
        }
        $this->run('fetch', '--quiet', '--depth=1', '--filter=blob:none', '--no-tags', 'origin', ...$refspecs);

        foreach (array_filter(explode("\n", $this->run('for-each-ref', '--format=%(refname)', 'refs/vr/'))) as $ref) {
            if (!in_array($ref, $local, true)) {
                $this->run('update-ref', '-d', $ref);
            }
        }

        return $local;
    }

    /**
     * The id of a directory in a commit.
     *
     * @param string $ref  the commit, e.g. "refs/vr/default"
     * @param string $path the directory, e.g. "tests/visual/snapshots"
     *
     * @return string|null the tree's id, or null if the commit has no such directory
     */
    public function treeId(string $ref, string $path): ?string
    {
        try {
            $object = trim($this->run('rev-parse', '--verify', '--quiet', $ref.':'.$path));

            return 'tree' === trim($this->run('cat-file', '-t', $object)) ? $object : null;
        } catch (\RuntimeException) {
            return null;
        }
    }

    /**
     * The contents of a file.
     *
     * @param string $object the blob's id, or "<commit>:<path>"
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
     * The files directly in a tree (not in its subdirectories), with their
     * blob ids. Needs no file contents.
     *
     * @param string $tree the tree's id
     *
     * @return array<string, string> file name => blob id
     *
     * @throws \RuntimeException if git fails
     */
    public function blobs(string $tree): array
    {
        $blobs = [];
        foreach (array_filter(explode("\0", $this->run('ls-tree', '-z', $tree))) as $entry) {
            // "<mode> <type> <id>\t<name>"
            [$meta, $name] = explode("\t", $entry, 2);
            [, $type, $id] = explode(' ', $meta);
            if ('blob' === $type) {
                $blobs[$name] = $id;
            }
        }

        return $blobs;
    }

    /**
     * A commit's id and date.
     *
     * @param string $ref the commit, e.g. "refs/vr/default"
     *
     * @return array{sha: string, date: \DateTimeImmutable} the commit
     *
     * @throws \RuntimeException if git fails
     */
    public function commit(string $ref): array
    {
        [$sha, $date] = explode("\0", trim($this->run('log', '-1', '--format=%H%x00%cI', $ref)));

        return ['sha' => $sha, 'date' => new \DateTimeImmutable($date)];
    }

    /**
     * Writes some of a tree's files to a directory. Only their contents are
     * fetched, in one go.
     *
     * @param string       $tree  the tree's id
     * @param list<string> $paths the files to write, relative to the tree
     * @param string       $dir   the directory to write into
     *
     * @throws \RuntimeException if git or tar fails
     */
    public function extract(string $tree, array $paths, string $dir): void
    {
        $tar = $dir.'.tar';
        @mkdir($dir, recursive: true);
        $this->run('archive', '--format=tar', '-o', $tar, $tree, '--', ...$paths);
        self::exec(['tar', '-x', '-f', $tar, '-C', $dir]);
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
        return self::exec(['git', '-c', 'credential.helper=', '-c', 'maintenance.auto=false', '-c', 'gc.auto=0', '--git-dir='.$this->dir, ...$args]);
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
