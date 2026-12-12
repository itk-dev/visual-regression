<?php

declare(strict_types=1);

namespace ItkDev\VisualRegression;

/**
 * A snapshot's manifest.json, as written by snapshot/results.mjs.
 */
final class Manifest
{
    public const array STATUSES = ['changed', 'added', 'removed', 'unchanged'];

    // File names come from a project's zip; only these ever reach the site.
    public const string FILE_PATTERN = '/^[A-Za-z0-9_-]+\.png$/';

    /**
     * @param array<string, mixed> $data
     */
    private function __construct(public readonly array $data)
    {
    }

    public static function fromFile(string $file): self
    {
        $data = json_decode(file_get_contents($file), true, flags: JSON_THROW_ON_ERROR);

        if (1 !== ($data['schema'] ?? null)) {
            throw new \RuntimeException('manifest.json: unsupported schema');
        }
        if (!is_array($data['head'] ?? null) || !is_array($data['shots'] ?? null) || !is_array($data['summary'] ?? null)) {
            throw new \RuntimeException('manifest.json: head, summary and shots are required');
        }
        foreach ($data['shots'] as $shot) {
            if (!in_array($shot['status'] ?? null, self::STATUSES, true)
                || !preg_match(self::FILE_PATTERN, $shot['file'] ?? '')
                || (isset($shot['diff']) && 'diffs/'.$shot['file'] !== $shot['diff'])) {
                throw new \RuntimeException('manifest.json: invalid shot '.json_encode($shot));
            }
        }

        return new self($data);
    }

    public function baselineRef(): ?string
    {
        return $this->data['baseline']['ref'] ?? null;
    }

    public function capturedAt(): \DateTimeImmutable
    {
        return new \DateTimeImmutable($this->data['head']['capturedAt'] ?? 'now');
    }

    /**
     * @return array{total: int, changed: int, added: int, removed: int, unchanged: int}
     */
    public function summary(): array
    {
        return $this->data['summary'];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function shots(): array
    {
        return $this->data['shots'];
    }
}
