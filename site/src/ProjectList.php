<?php

declare(strict_types=1);

namespace ItkDev\VisualRegression;

use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;

/**
 * The projects shown on the overview: exactly those in projects.json, in
 * that order.
 */
final class ProjectList
{
    /**
     * @param GitHub $github used to check whether a repo is public
     */
    public function __construct(private readonly GitHub $github)
    {
    }

    /**
     * Reads and validates projects.json.
     *
     * @param string $file path to projects.json
     *
     * @return list<Project> the projects, in the order listed
     *
     * @throws \JsonException    if the file isn't valid JSON
     * @throws \RuntimeException if a repo is invalid or two repos get the same directory
     */
    public function load(string $file): array
    {
        $data = json_decode(file_get_contents($file), true, flags: JSON_THROW_ON_ERROR);
        $projects = [];
        $slugs = [];
        foreach ($data['projects'] ?? [] as $entry) {
            $repo = $entry['repo'] ?? '';
            if (!preg_match('#^[A-Za-z0-9_.-]+/[A-Za-z0-9_.-]+$#', $repo)) {
                throw new \RuntimeException(sprintf('projects.json: invalid repo "%s"', $repo));
            }
            $project = new Project($repo, $entry['name'] ?? null);
            if (isset($slugs[$project->slug])) {
                throw new \RuntimeException(sprintf('projects.json: "%s" and "%s" have the same name', $slugs[$project->slug], $repo));
            }
            $slugs[$project->slug] = $repo;
            $projects[] = $project;
        }

        return $projects;
    }

    /**
     * Checks that a project's repo exists and is public. Only public repos
     * are shown, so nothing private is ever published.
     *
     * @param Project $project the project to check
     *
     * @return bool true if the repo exists and is public
     *
     * @throws ExceptionInterface if GitHub can't be reached
     */
    public function isPublic(Project $project): bool
    {
        $repo = $this->github->get('repos/'.$project->repo);

        return null !== $repo && false === $repo['private'] && 'public' === ($repo['visibility'] ?? 'public');
    }
}
