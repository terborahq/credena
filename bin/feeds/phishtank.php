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

$appKey = envi('PHISHTANK_APP_KEY', '');
$username = envi('PHISHTANK_USERNAME', '');

return new UrlFeed(
    label: 'PhishTank Online Verified',
    documentation: 'https://phishtank.org/developer_info.php',
    setup: 'Set a PhishTank application key to monitor the hourly list of online, verified phishing URLs.',
    endpoint: preg_match('/^[a-z0-9_-]{1,128}$/Di', $appKey) === 1
        ? 'https://data.phishtank.com/data/' . rawurlencode($appKey) . '/online-valid.csv'
        : null,
    category: 'phishing',
    refreshInterval: 3600,
    csvFilters: ['online' => 'yes', 'verified' => 'yes'],
    userAgent: 'phishtank/' . (preg_match('/^[a-z0-9_.-]{1,64}$/Di', $username) === 1 ? $username : 'credena') . ' (Credena DNS abuse monitoring)',
    redirectPrefix: 'https://cdn.phishtank.com/datadumps/verified_online.csv?',
);
