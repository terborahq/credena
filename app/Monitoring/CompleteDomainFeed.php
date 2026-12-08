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

/**
 * A successful check returns every current sighting for the domain in the
 * categories this module tracks. Transport and access failures must throw.
 */
interface CompleteDomainFeed extends Feed
{
}
