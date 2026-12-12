<?php

declare(strict_types=1);

namespace ItkDev\VisualRegression;

use Symfony\Component\HttpClient\HttpClient;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * The few GitHub REST calls the build needs. Everything read is public; the
 * token only raises the rate limit.
 */
final class GitHub
{
    private readonly HttpClientInterface $api;
    private readonly HttpClientInterface $downloads;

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
     * @return array<string, mixed>|null null when the resource doesn't exist
     */
    public function get(string $path): ?array
    {
        $response = $this->api->request('GET', ltrim($path, '/'));
        if (404 === $response->getStatusCode()) {
            return null;
        }

        return $response->toArray();
    }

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
