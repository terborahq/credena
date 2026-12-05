<?php

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit(1);
}

use App\Models\ReportArchive;

if ($argc !== 4) {
    fwrite(STDERR, "Usage: php bin/archive-report.php TLD FROM_UTC THROUGH_UTC\n");
    exit(1);
}

try {
    require dirname(__DIR__) . '/bootstrap/database.php';
    [$from, $until] = ReportArchive::period($argv[2], $argv[3]);
    $issue = (new ReportArchive($pdo))->issue($argv[1], $from, $until, 'Credena CLI');
    fwrite(STDOUT, 'Archived report ' . $issue['id'] . ', version ' . $issue['version'] . ".\n");
} catch (Throwable $error) {
    fwrite(STDERR, 'Report archive failed. ' . $error->getMessage() . "\n");
    exit(1);
}
