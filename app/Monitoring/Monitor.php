<?php

/*
 * Credena
 *
 * Copyright (c) 2026 Association NAMINGO
 * Copyright (c) 2026 Credena contributors
 *
 * Licensed under the GNU Affero General Public License v3.0.
 * See the LICENSE file distributed with this software for the full license text.
 *
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Monitoring;

use App\Models\CaseStore;
use App\Models\Monitoring;
use Swoole\Coroutine;
use Swoole\Coroutine\Channel;
use Throwable;

final class Monitor
{
    public function __construct(private Monitoring $inventory, private CaseStore $cases, private int $concurrency)
    {
    }

    public function run(string $key, Feed|CachedFeed $feed, int $revision, string $scope = 'workspace', ?RunCoverage $coverage = null): bool
    {
        $name = $feed->name();
        $runKey = 'worker:' . $key . ':' . bin2hex(random_bytes(12));
        $runId = $this->inventory->startRun($runKey, $name, $scope);
        $reviewed = $failed = 0;
        $reason = null;
        try {
            if ($feed instanceof CachedFeed) {
                [$reviewed, $reason] = $this->scanCached($key, $feed, $revision, $runId);
                if ($reason === null) {
                    $coverage?->markAllReviewed();
                }
            } else {
                $this->scanDomains($key, $feed, $revision, $runId, $runKey, $reviewed, $failed, $reason, $coverage);
            }
        } catch (FeedRefreshFailed $error) {
            $reason = $error->getMessage();
        } catch (Throwable $error) {
            $this->inventory->finishRun($runId, $reviewed, $failed, $reviewed ? 'partial' : 'failed', 'The worker stopped unexpectedly.', $coverage);
            throw $error;
        }

        $status = $reason === null && $failed === 0 ? 'completed' : ($reviewed > 0 ? 'partial' : 'failed');
        $this->inventory->finishRun($runId, $reviewed, $failed, $status, $reason, $coverage);
        fwrite(STDOUT, "$name: $status, $reviewed checked, $failed failed.\n");
        return $status === 'completed';
    }

    private function scanCached(string $key, CachedFeed $feed, int $revision, int $runId): array
    {
        [$path, $seenAt] = $feed->snapshot($key);
        $name = $feed->name();
        $reference = $feed->reference();
        foreach ($feed->matches($path, $this->inventory, $revision) as [$domain, $sighting]) {
            if (!$this->cases->recordMonitoring($runId, $revision, $key, $name, $reference, $domain, $sighting, $seenAt)) {
                return [0, 'The domain source changed during this run.'];
            }
        }
        $reviewed = $this->inventory->inventoryCount($revision);
        if ((int) ($this->inventory->settings()['revision'] ?? -1) !== $revision) {
            return [0, 'The domain source changed during this run.'];
        }
        return [$reviewed, null];
    }

    private function scanDomains(string $key, Feed $feed, int $revision, int $runId, string $runKey,
        int &$reviewed, int &$failed, ?string &$reason, ?RunCoverage $coverage): void
    {
        $name = $feed->name();
        $reference = $feed->reference();
        $limit = $this->concurrency * 2;
        Coroutine\run(function () use ($feed, $key, $name, $reference, $revision, $runId, $runKey, $limit, $coverage, &$reviewed, &$failed, &$reason) {
            $jobs = new Channel($limit);
            $results = new Channel($limit);
            for ($index = 0; $index < $this->concurrency; $index++) {
                Coroutine::create($this->worker(...), clone $feed, $jobs, $results);
            }

            try {
                $after = '';
                $failedBatches = 0;
                while ($domains = $this->inventory->inventoryBatch($revision, $after, $limit)) {
                    foreach ($domains as $domain) {
                        $jobs->push($domain);
                    }
                    $blocked = false;
                    $batchReviewed = 0;
                    foreach ($domains as $_) {
                        [$domain, $seenAt, $sightings, $error] = $results->pop();
                        $coverage?->record($domain, $error === null);
                        if ($error !== null) {
                            $blocked = $blocked || $error instanceof FeedAccessDenied;
                            $failed++;
                            continue;
                        }
                        $reviewed++;
                        $batchReviewed++;
                        if ($reason !== null) {
                            continue;
                        }
                        foreach ($sightings as $sighting) {
                            if (!$this->cases->recordMonitoring($runId, $revision, $key, $name, $reference, $domain, $sighting, $seenAt)) {
                                $reason = 'The domain source changed during this run.';
                                continue 2;
                            }
                        }
                        if ($feed instanceof CompleteDomainFeed
                            && !$this->cases->clearAbsentMonitoringSightings($revision, $key, $runKey, $domain, $seenAt)) {
                            $reason = 'The domain source changed during this run.';
                        }
                    }
                    $this->inventory->updateRun($runId, $reviewed, $failed);
                    if ($reason !== null) {
                        break;
                    }
                    $failedBatches = $batchReviewed > 0 ? 0 : $failedBatches + 1;
                    if ($blocked || $failedBatches >= 2) {
                        $reason = $blocked ? 'The feed denied access.' : 'The feed failed all lookups in two consecutive batches.';
                        break;
                    }
                    $after = end($domains);
                }
                if ((int) ($this->inventory->settings()['revision'] ?? -1) !== $revision) {
                    $reason = 'The domain source changed during this run.';
                }
            } finally {
                $jobs->close();
            }
        });
    }

    private function worker(Feed $feed, Channel $jobs, Channel $results): void
    {
        while (($domain = $jobs->pop()) !== false) {
            try {
                $sightings = $feed->check($domain);
                $results->push([$domain, time(), $sightings, null]);
            } catch (Throwable $error) {
                $results->push([$domain, time(), [], $error]);
            }
        }
    }
}
