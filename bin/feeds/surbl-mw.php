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

use App\Monitoring\SurblFeed;

return new SurblFeed('MW', 'SURBL Malware (MW)', 16, 'malware', 'mw', 'MW provides domain-level evidence.');
