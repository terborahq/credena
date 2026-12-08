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

use RuntimeException;

final class SurblFeed implements CompleteDomainFeed
{
    private ?DnsResolver $dns = null;

    public function __construct(private string $list, private string $label, private int $bit, private string $category,
        private string $section, private string $guidance)
    {
    }

    public function name(): string
    {
        return $this->label;
    }

    public function reference(): string
    {
        return 'https://www.surbl.org/lists#' . $this->section;
    }

    public function configuration(): string
    {
        return 'Use a SURBL-authorized Multi zone and DNS resolver, or a licensed local mirror. ' . $this->guidance;
    }

    public function ready(): bool
    {
        $zone = $this->zone();
        return str_contains($zone, '.') && filter_var($zone, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME)
            && !filter_var($zone, FILTER_VALIDATE_IP) && filter_var(envi('SURBL_' . $this->list . '_RESOLVER', ''), FILTER_VALIDATE_IP)
            && filter_var(envi('SURBL_' . $this->list . '_PORT', '53'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 65535]]);
    }

    public function check(string $domain): array
    {
        $query = $domain . '.' . $this->zone();
        if (strlen($query) > 253) {
            throw new RuntimeException('Domain is too long for the configured lookup zone.');
        }
        $this->dns ??= new DnsResolver(envi('SURBL_' . $this->list . '_RESOLVER'), (int) envi('SURBL_' . $this->list . '_PORT', '53'));
        $match = null;
        foreach ($this->dns->addresses($query) as $address) {
            if ($address === '127.0.0.1') {
                throw new FeedAccessDenied('SURBL rejected access. Check the service agreement and resolver configuration.');
            }
            [$network, , , $flags] = array_map('intval', explode('.', $address));
            if ($network !== 127 || ($flags & 0b11) !== 0 || $flags === 0) {
                throw new RuntimeException('Unexpected SURBL response.');
            }
            if (($flags & $this->bit) !== 0) {
                $match ??= $address;
            }
        }
        if ($match === null) {
            return [];
        }
        $note = "SURBL {$this->list} matched $domain. DNS A response: $match.";
        if ($this->category === 'other') {
            $note .= ' Correlate this lead with DNS abuse indicators and corroborate it with delivery evidence.';
        }
        return [new Sighting($this->category, note: $note, commentOnCase: $this->category === 'other')];
    }

    private function zone(): string
    {
        return strtolower(rtrim(envi('SURBL_' . $this->list . '_ZONE', ''), '.'));
    }
}
