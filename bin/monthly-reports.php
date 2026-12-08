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

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit(1);
}

use App\Models\MonthlyReports;

if ($argc > 2 || in_array($argv[1] ?? null, ['-h', '--help'], true)) {
    fwrite($argc > 2 ? STDERR : STDOUT, "Usage: php bin/monthly-reports.php [YYYY-MM]\n");
    exit($argc > 2 ? 1 : 0);
}

$root = dirname(__DIR__);
try {
    $utc = new DateTimeZone('UTC');
    $current = new DateTimeImmutable('first day of this month midnight', $utc);
    $month = $argv[1] ?? $current->modify('-1 month')->format('Y-m');
    $start = DateTimeImmutable::createFromFormat('!Y-m', $month, $utc);
    if (!$start || $start->format('Y-m') !== $month || $start >= $current) {
        throw new InvalidArgumentException('Choose a completed UTC calendar month in YYYY-MM format.');
    }
    $lock = fopen($root . '/var/monthly-reports.lock', 'c');
    if ($lock === false) {
        throw new RuntimeException('Could not open the monthly report lock file.');
    }
    if (!flock($lock, LOCK_EX)) {
        throw new RuntimeException('Could not lock the monthly report job.');
    }

    require $root . '/bootstrap/database.php';
    $result = (new MonthlyReports($pdo))->run($start->getTimestamp(), $start->modify('+1 month')->getTimestamp());
    printf("Credena reports for %s. Archived scopes available: %d. Emails sent: %d. Failed: %d.\n",
        $month, $result['archived'], $result['sent'], $result['failed']);
    if (!$result['emailEnabled']) {
        fwrite(STDOUT, "Set MAIL_DRIVER=smtp to enable monthly report email delivery.\n");
    }
    exit($result['failed'] === 0 ? 0 : 1);
} catch (Throwable $error) {
    fwrite(STDERR, 'Credena monthly reports stopped. ' . $error->getMessage() . "\n");
    exit(1);
}
