<?php

namespace App\Monitoring;

use App\Models\Domains;
use App\Models\Monitoring;
use Generator;
use InvalidArgumentException;

final readonly class UrlFeed implements FeedSource
{
    private const BATCH_SIZE = 200;

    public function __construct(
        private string $label,
        private string $documentation,
        private string $setup,
        private ?string $endpoint,
        private string $category,
        private int $refreshInterval,
        private ?array $csvFilters = null,
        private string $userAgent = 'Credena DNS abuse monitoring',
        private ?string $redirectPrefix = null,
    ) {
    }

    public function name(): string
    {
        return $this->label;
    }

    public function reference(): string
    {
        return $this->documentation;
    }

    public function configuration(): string
    {
        return $this->setup;
    }

    public function ready(): bool
    {
        return $this->endpoint !== null;
    }

    public function snapshot(string $key): array
    {
        $cache = new UrlFeedCache();
        return $cache->snapshot($key, $this->endpoint, $this->refreshInterval, $this->userAgent, $this->readDownload(...), $this->redirectPrefix);
    }

    /** @param resource $stream */
    private function readDownload($stream): Generator
    {
        $columns = null;
        $valid = 0;
        foreach ($this->lines($stream) as $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }
            if ($this->csvFilters === null) {
                if (Sighting::validUrl($line)) {
                    $valid++;
                    yield $line;
                }
                continue;
            }
            if ($columns === null) {
                $fields = str_getcsv(ltrim($line, "# \t"), escape: '');
                $expected = ['url' => true] + $this->csvFilters;
                $indexes = array_intersect_key(array_flip(array_filter($fields, 'is_string')), $expected);
                if (count($indexes) === count($expected)) {
                    $columns = $indexes;
                    $width = count($fields);
                    continue;
                }
                if (!str_starts_with($line, '#')) {
                    throw new FeedRefreshFailed('The feed CSV header is invalid.');
                }
                continue;
            }
            if (str_starts_with($line, '#')) {
                continue;
            }
            $row = str_getcsv($line, escape: '');
            if (count($row) !== $width) {
                throw new FeedRefreshFailed('The feed CSV contains an invalid row.');
            }
            foreach ($this->csvFilters as $field => $value) {
                if (strtolower($row[$columns[$field]]) !== $value) {
                    continue 2;
                }
            }
            if (Sighting::validUrl($row[$columns['url']])) {
                yield $row[$columns['url']];
            }
        }
        if ($this->csvFilters === null ? $valid === 0 : $columns === null) {
            throw new FeedRefreshFailed('The download did not contain the expected feed format.');
        }
    }

    /** @return Generator<array{string, Sighting}> */
    public function matches(string $path, Monitoring $inventory, int $revision): Generator
    {
        $stream = @fopen($path, 'rb');
        if ($stream === false) {
            throw new FeedRefreshFailed('The cached feed could not be opened.');
        }
        try {
            $batch = [];
            foreach ($this->lines($stream) as $url) {
                $batch[] = $url;
                if (count($batch) === self::BATCH_SIZE) {
                    yield from $this->matchBatch($batch, $inventory, $revision);
                    $batch = [];
                }
            }
            if ($batch) {
                yield from $this->matchBatch($batch, $inventory, $revision);
            }
        } finally {
            fclose($stream);
        }
    }

    private function matchBatch(array $urls, Monitoring $inventory, int $revision): Generator
    {
        $hosts = $candidates = [];
        foreach ($urls as $url) {
            try {
                $host = Domains::normalize(parse_url($url, PHP_URL_HOST) ?? '');
            } catch (InvalidArgumentException) {
                // The inventory contains domains, so IP and local host entries are inapplicable.
                continue;
            }
            $hosts[$host][$url] = true;
            $candidates[$host] ??= $this->domainCandidates($host);
        }

        $domains = $inventory->matchingDomains($revision, array_unique(array_merge([], ...array_values($candidates))));
        foreach ($hosts as $host => $hostUrls) {
            foreach ($candidates[$host] as $domain) {
                if (isset($domains[$domain])) {
                    foreach (array_keys($hostUrls) as $url) {
                        yield [$domain, new Sighting($this->category, $url)];
                    }
                    break;
                }
            }
        }
    }

    private function domainCandidates(string $host): array
    {
        $domains = [];
        while (($dot = strpos($host, '.')) !== false) {
            $domains[] = $host;
            $host = substr($host, $dot + 1);
        }
        return $domains;
    }

    /** @param resource $stream */
    private function lines($stream): Generator
    {
        $first = true;
        while (($line = fgets($stream, 65538)) !== false) {
            if (strlen($line) > 65536 || str_contains($line, "\0") || !mb_check_encoding($line, 'UTF-8')) {
                throw new FeedRefreshFailed('The feed contains an invalid or oversized line.');
            }
            if ($first && str_starts_with($line, "\xEF\xBB\xBF")) {
                $line = substr($line, 3);
            }
            $first = false;
            yield rtrim($line, "\r\n");
        }
        if (!feof($stream)) {
            throw new FeedRefreshFailed('The feed file could not be read.');
        }
    }
}
