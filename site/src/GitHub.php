<?php

declare(strict_types=1);

namespace ItkDev\VisualRegression;

use Symfony\Component\HttpClient\HttpClient;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * The few GitHub REST calls the build needs. Everything read is public; the
 * token only raises the rate limit.
 */
final class GitHub
{
    private readonly HttpClientInterface $api;
    private readonly HttpClientInterface $downloads;

    /**
     * Creates the API and download clients.
     *
     * @param string|null $token a GitHub token for the API, or null to call it anonymously
     */
    public function __construct(?string $token)
    {
        $headers = [
            'Accept' => 'application/vnd.github+json',
            'User-Agent' => 'itk-dev-visual-regression',
            'X-GitHub-Api-Version' => '2022-11-28',
        ];
        if ($token) {
            $headers['Authorization'] = 'Bearer '.$token;
        }
        // Scoped, so the token is only ever sent to the API.
        $this->api = HttpClient::createForBaseUri('https://api.github.com/', ['headers' => $headers, 'timeout' => 60]);
        $this->downloads = HttpClient::create(['headers' => ['User-Agent' => $headers['User-Agent']], 'timeout' => 300]);
    }

    /**
     * Gets a REST API resource.
     *
     * @param string $path the API path, e.g. "repos/itk-dev/foo"
     *
     * @return array<string, mixed>|null the decoded response, or null when the resource doesn't exist
     *
     * @throws ExceptionInterface on network errors and error responses other than 404
     */
    public function get(string $path): ?array
    {
        $response = $this->api->request('GET', ltrim($path, '/'));
        if (404 === $response->getStatusCode()) {
            return null;
        }

        return $response->toArray();
    }

    /**
     * Downloads a file (e.g. a release asset), following redirects.
     *
     * @param string $url  the public download URL
     * @param string $file where to write the file
     *
     * @throws ExceptionInterface on network errors and error responses
     */
    public function download(string $url, string $file): void
    {
        $response = $this->downloads->request('GET', $url);
        $handle = fopen($file, 'w');
        foreach ($this->downloads->stream($response) as $chunk) {
            fwrite($handle, $chunk->getContent());
        }
        fclose($handle);
    }
}
