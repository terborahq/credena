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

use App\Lib\DomainEvidence;
use App\Models\CaseStore;
use App\Models\Coverage;
use App\Models\Monitoring;
use App\Monitoring\FeedRegistry;
use App\Monitoring\Monitor;
use App\Monitoring\ZoneInventory;
use Swoole\Coroutine;

$root = dirname(__DIR__);
try {
    require $root . '/bootstrap/database.php';
    $lock = fopen($root . '/var/monitor.lock', 'c');
    if ($lock === false) {
        throw new RuntimeException('Could not open the monitor lock file.');
    }
    if (!flock($lock, LOCK_EX | LOCK_NB)) {
        fwrite(STDOUT, "Credena monitoring is already running.\n");
        exit(0);
    }

    $inventory = new Monitoring($pdo);
    $settings = $inventory->settings();
    if ($settings === null) {
        throw new RuntimeException('Apply the Credena database upgrade before running the monitor.');
    }
    $pdo->query('SELECT detection_id FROM monitoring_evidence WHERE 1 = 0');
    $success = true;
    try {
        $count = (new ZoneInventory($inventory))->refresh($settings);
        if ($count !== null) {
            $source = Monitoring::SOURCES[$settings['source']];
            fwrite(STDOUT, "$source inventory refreshed. $count delegated domains.\n");
        }
    } catch (RuntimeException | InvalidArgumentException $error) {
        fwrite(STDERR, $error->getMessage() . " Continuing with the available inventory.\n");
        $success = false;
    }
    $settings = $inventory->settings();
    $feeds = FeedRegistry::discover();
    $ready = array_filter($feeds, static fn($feed) => $feed->ready());
    if ($settings['source'] === null || !$ready) {
        fwrite(STDOUT, "Configure a domain source and at least one feed before running the monitor.\n");
        exit($success ? 0 : 1);
    }
    $revision = (int) $settings['revision'];
    $inventoryCoverage = (new Coverage($pdo))->inventory($revision);
    if ($inventoryCoverage === null) {
        fwrite(STDOUT, "No active domains are available to check.\n");
        exit($success ? 0 : 1);
    }

    $version = phpversion('swoole');
    if ($version === false || version_compare($version, '6.3.0', '<')) {
        throw new RuntimeException('The monitoring CLI requires Swoole 6.3.0 or newer.');
    }
    $concurrency = filter_var(envi('MONITOR_CONCURRENCY', '16'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 128]]);
    if ($concurrency === false) {
        throw new RuntimeException('MONITOR_CONCURRENCY must be between 1 and 128.');
    }

    // Only feed I/O uses coroutines. PDO stays with the single writer.
    Coroutine::set(['hook_flags' => 0]);
    $monitor = new Monitor($inventory, new CaseStore($pdo, new DomainEvidence()), $concurrency);
    foreach ($ready as $key => $feed) {
        $success = $monitor->run($key, $feed, $revision, $inventoryCoverage->scope(), clone $inventoryCoverage) && $success;
    }
    exit($success ? 0 : 1);
} catch (Throwable $error) {
    fwrite(STDERR, "Credena monitoring stopped. " . $error->getMessage() . "\n");
    exit(1);
}
