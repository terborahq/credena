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

final class RunCoverage
{
    private readonly array $positions;
    private array $checked = [];
    private array $reviewed = [];
    private array $failed = [];
    private bool $allReviewed = false;

    /** @param array<string, list<string>> $inventories */
    public function __construct(public readonly int $revision, array $inventories)
    {
        $this->positions = array_map(array_flip(...), $inventories);
    }

    public function scope(): string
    {
        return count($this->positions) === 1 ? (string) array_key_first($this->positions) : 'workspace';
    }

    public function record(string $domain, bool $success): void
    {
        $tld = substr($domain, strrpos($domain, '.') + 1);
        if (!$success) {
            $this->failed[$tld] = ($this->failed[$tld] ?? 0) + 1;
            return;
        }

        $position = $this->positions[$tld][$domain];
        $byte = intdiv($position, 8);
        $mask = 1 << ($position % 8);
        $this->checked[$tld] ??= str_repeat("\0", intdiv(count($this->positions[$tld]) + 7, 8));
        $this->checked[$tld][$byte] = chr(ord($this->checked[$tld][$byte]) | $mask);
        $this->reviewed[$tld] = ($this->reviewed[$tld] ?? 0) + 1;
    }

    public function markAllReviewed(): void
    {
        $this->allReviewed = true;
    }

    public function rows(): iterable
    {
        foreach ($this->positions as $tld => $domains) {
            $size = count($domains);
            $reviewed = $this->allReviewed ? $size : ($this->reviewed[$tld] ?? 0);
            // Complete runs use the inventory directly. Store a bitmap only for partial coverage.
            yield [
                'tld' => $tld, 'revision' => $this->revision, 'inventory_size' => $size, 'reviewed' => $reviewed,
                'failed' => $this->failed[$tld] ?? 0,
                'partial_checks' => $reviewed > 0 && $reviewed < $size
                    ? base64_encode(gzencode($this->checked[$tld])) : null,
            ];
        }
    }
}
