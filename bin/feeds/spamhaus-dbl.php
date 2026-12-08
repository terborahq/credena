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

use App\Monitoring\CompleteDomainFeed;
use App\Monitoring\DnsResolver;
use App\Monitoring\FeedAccessDenied;
use App\Monitoring\Sighting;

return new class implements CompleteDomainFeed {
    private const THREATS = [
        '127.0.1.4' => 'phishing',
        '127.0.1.5' => 'malware',
        '127.0.1.6' => 'botnet',
        '127.0.1.104' => 'phishing',
        '127.0.1.105' => 'malware',
        '127.0.1.106' => 'botnet',
    ];
    private const SPAM_SIGNALS = ['127.0.1.2', '127.0.1.102', '127.0.1.103'];

    private ?DnsResolver $dns = null;

    public function name(): string
    {
        return 'Spamhaus Domain Blocklist (DBL)';
    }

    public function reference(): string
    {
        return 'https://www.spamhaus.org/blocklists/domain-blocklist/';
    }

    public function configuration(): string
    {
        return 'Requires a Spamhaus DQS key with DBL access and a private DNS resolver. Checks phishing, malware, and botnets. Set SPAMHAUS_DBL_SPAM_SIGNALS=true to record spam leads.';
    }

    public function ready(): bool
    {
        return preg_match('/^[a-z0-9]{26}$/Di', envi('SPAMHAUS_DQS_KEY', '')) === 1
            && filter_var(envi('SPAMHAUS_DBL_RESOLVER', ''), FILTER_VALIDATE_IP)
            && filter_var(envi('SPAMHAUS_DBL_PORT', '53'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 65535]]);
    }

    public function check(string $domain): array
    {
        $query = $domain . '.' . strtolower(envi('SPAMHAUS_DQS_KEY')) . '.dbl.dq.spamhaus.net';
        if (strlen($query) > 253) {
            throw new RuntimeException('Domain is too long for a Spamhaus DBL lookup.');
        }

        $this->dns ??= new DnsResolver(envi('SPAMHAUS_DBL_RESOLVER'), (int) envi('SPAMHAUS_DBL_PORT', '53'));
        $matches = [];
        foreach ($this->dns->addresses($query) as $address) {
            if (str_starts_with($address, '127.255.255.')) {
                throw new FeedAccessDenied('Spamhaus DBL returned a DQS error.');
            }
            if (isset(self::THREATS[$address])) {
                $matches[self::THREATS[$address]][$address] = true;
            } elseif (in_array($address, self::SPAM_SIGNALS, true)) {
                if (envi('SPAMHAUS_DBL_SPAM_SIGNALS') === 'true') {
                    $matches['other'][$address] = true;
                }
            } else {
                throw new RuntimeException('Unexpected Spamhaus DBL response.');
            }
        }

        $sightings = [];
        foreach ($matches as $category => $codes) {
            $responses = implode(', ', array_keys($codes));
            $note = "Spamhaus DBL matched $domain. DNS A responses: $responses.";
            if ($category === 'other') {
                $note .= ' Correlate this lead with DNS abuse indicators and corroborate it with delivery evidence.';
            }
            $sightings[] = new Sighting($category, note: $note, commentOnCase: $category === 'other');
        }
        return $sightings;
    }
};
