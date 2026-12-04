<?php

use App\Models\Accounts;

try {
    require dirname(__DIR__) . '/bootstrap/database.php';
    if ($argc !== 3) {
        throw new InvalidArgumentException('Usage: php bin/create-admin-user.php EMAIL USERNAME');
    }
    if (stream_isatty(STDIN)) {
        fwrite(STDERR, 'Password: ');
        system('stty -echo');
    }
    try {
        $password = rtrim((string) fgets(STDIN), "\r\n");
    } finally {
        if (stream_isatty(STDIN)) {
            system('stty echo');
            fwrite(STDERR, PHP_EOL);
        }
    }
    (new Accounts($pdo))->create($argv[1], $argv[2], $password, 0, 1, 0, 1);
    fwrite(STDOUT, "Administrator created.\n");
} catch (Throwable $error) {
    fwrite(STDERR, $error->getMessage() . PHP_EOL);
    exit(1);
}
