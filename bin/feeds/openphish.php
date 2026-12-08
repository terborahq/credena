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

return new UrlFeed(
    label: 'OpenPhish Community',
    documentation: 'https://openphish.com/phishing_feeds.html',
    setup: 'The community list refreshes every 12 hours. Enable it for permitted use under the OpenPhish terms.',
    endpoint: envi('OPENPHISH_COMMUNITY_ENABLED') === 'true'
        ? 'https://raw.githubusercontent.com/openphish/public_feed/refs/heads/main/feed.txt'
        : null,
    category: 'phishing',
    refreshInterval: 12 * 3600,
);
