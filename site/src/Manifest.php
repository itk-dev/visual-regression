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
     * @param array<string, mixed> $data the validated manifest
     */
    private function __construct(public readonly array $data)
    {
    }

    /**
     * Reads and validates a manifest.json.
     *
     * @param string $file path to manifest.json
     *
     * @return self the manifest
     *
     * @throws \JsonException    if the file isn't valid JSON
     * @throws \RuntimeException if the manifest has an unknown schema, misses
     *                           required parts or has an invalid shot
     */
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

    /**
     * The ref the snapshot was compared with.
     *
     * @return string|null e.g. "1.2.2" or "v1.2.2", or null when there was no baseline
     */
    public function baselineRef(): ?string
    {
        return $this->data['baseline']['ref'] ?? null;
    }

    /**
     * Whether the baseline was taken with another Playwright version or
     * threshold, so changes may come from the tooling rather than the site.
     *
     * @return bool true if the baseline's tooling is known and differs
     */
    public function baselineToolingDiffers(): bool
    {
        $baseline = $this->data['baseline'] ?? null;
        if (!isset($baseline['playwright'])) {
            return false;
        }

        return $baseline['playwright'] !== ($this->data['playwright'] ?? null)
            || ($baseline['threshold'] ?? null) !== ($this->data['threshold'] ?? null);
    }

    /**
     * When the screenshots were taken.
     *
     * @return \DateTimeImmutable the capture time
     */
    public function capturedAt(): \DateTimeImmutable
    {
        return new \DateTimeImmutable($this->data['head']['capturedAt'] ?? 'now');
    }

    /**
     * The number of shots per status.
     *
     * @return array{total: int, changed: int, added: int, removed: int, unchanged: int} the counts
     */
    public function summary(): array
    {
        return $this->data['summary'];
    }

    /**
     * Every shot with its status.
     *
     * @return list<array<string, mixed>> the shots, as in manifest.json
     */
    public function shots(): array
    {
        return $this->data['shots'];
    }
}
