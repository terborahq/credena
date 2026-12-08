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

use App\Monitoring\UrlFeed;

$authKey = envi('URLHAUS_AUTH_KEY', '');

return new UrlFeed(
    label: 'URLhaus Active Malware',
    documentation: 'https://urlhaus.abuse.ch/api/',
    setup: 'Set a URLhaus Auth-Key to monitor the active malware URL export. The cache refreshes every 15 minutes.',
    endpoint: preg_match('/^[a-z0-9_-]{1,128}$/Di', $authKey) === 1
        ? 'https://urlhaus-api.abuse.ch/v2/files/exports/' . rawurlencode($authKey) . '/online.csv'
        : null,
    category: 'malware',
    refreshInterval: 15 * 60,
    csvFilters: ['url_status' => 'online'],
);
