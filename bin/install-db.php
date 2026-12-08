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

$upgrade = ($argv[1] ?? '') === '--upgrade';
$socket = $upgrade && ($argv[2] ?? '') === '--mysql-local-admin' ? ($argv[3] ?? null) : null;
if ($argc !== ($socket !== null ? 4 : ($upgrade ? 2 : 1))) {
    fwrite(STDERR, "Usage: php bin/install-db.php [--upgrade [--mysql-local-admin SOCKET]]\n");
    exit(1);
}

function executeSchema(PDO $pdo, string $driver, string $sql): void
{
    if ($driver !== 'mysql') {
        $pdo->exec($sql);
        return;
    }

    // Explicit foreign keys keep older MySQL and MariaDB versions consistent.
    $sql = preg_replace(
        '/^(\s+)(\w+) ((?:BIG)?INT UNSIGNED)(.*) REFERENCES (\w+)\((\w+)\)(,?)$/m',
        '$1$2 $3$4,$1FOREIGN KEY ($2) REFERENCES $5($6)$7',
        $sql
    );
    $sql = preg_replace('/^\);$/m', ') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;', $sql);
    foreach (explode(';', $sql) as $statement) {
        if (trim($statement) !== '') {
            $pdo->exec($statement);
        }
    }
}

try {
    $directory = dirname(__DIR__) . '/database';
    if ($socket === null) {
        require dirname(__DIR__) . '/bootstrap/database.php';
    } else {
        // The installer revokes DDL privileges from its runtime account. This
        // path uses the same local root socket access as the installer.
        if (!str_starts_with($socket, '/') || str_contains($socket, ';') || @filetype($socket) !== 'socket') {
            throw new RuntimeException('Could not locate the local MariaDB/MySQL socket.');
        }
        $driver = 'mysql';
        $pdo = new PDO("mysql:unix_socket=$socket;dbname=credena;charset=utf8mb4", 'root', '', [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        ]);
    }

    if ($driver !== 'mysql') {
        $pdo->beginTransaction();
    }
    if ($upgrade) {
        $pdo->query('SELECT id FROM users WHERE 1 = 0');
        $pdo->query('SELECT id FROM domain_detections WHERE 1 = 0');
    } else {
        [$file, $id, $foreignId, $userId] = match ($driver) {
            'sqlite' => ['SQLite', 'INTEGER PRIMARY KEY AUTOINCREMENT', 'INTEGER', 'INTEGER'],
            'mysql' => ['MySQL', 'BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY', 'BIGINT UNSIGNED', 'INT UNSIGNED'],
            'pgsql' => ['PostgreSQL', 'BIGSERIAL PRIMARY KEY', 'BIGINT', 'INTEGER'],
        };
        $sql = file_get_contents("$directory/$file.sql") . "\n" . strtr(file_get_contents("$directory/cases.sql"), [
            '{{id}}' => $id, '{{user_id}}' => $userId, '{{foreign_id}}' => $foreignId,
            '{{evidence_text}}' => $driver === 'mysql' ? 'MEDIUMTEXT' : 'TEXT',
        ]);
        executeSchema($pdo, $driver, $sql);
    }

    $migrations = glob("$directory/migrations/*.sql");
    if (!$migrations) {
        throw new RuntimeException('Credena migration files are missing.');
    }
    $engine = $driver === 'mysql' ? ' ENGINE=InnoDB' : '';
    $pdo->exec('CREATE TABLE IF NOT EXISTS schema_migrations (
        version VARCHAR(190) PRIMARY KEY, applied_at BIGINT NOT NULL
    )' . $engine);
    $applied = array_fill_keys($pdo->query('SELECT version FROM schema_migrations')->fetchAll(PDO::FETCH_COLUMN), true);
    $record = $pdo->prepare('INSERT INTO schema_migrations (version, applied_at) VALUES (?, ?)');
    $count = 0;
    foreach ($migrations as $path) {
        $version = basename($path, '.sql');
        if (isset($applied[$version])) {
            continue;
        }
        $sql = file_get_contents($path);
        if ($sql === false || trim($sql) === '') {
            throw new RuntimeException("Could not read migration $version.");
        }
        try {
            executeSchema($pdo, $driver, str_replace('{{evidence_text}}', $driver === 'mysql' ? 'MEDIUMTEXT' : 'TEXT', $sql));
            $record->execute([$version, time()]);
        } catch (Throwable $error) {
            throw new RuntimeException("Migration $version failed. " . $error->getMessage(), previous: $error);
        }
        $count++;
    }
    if ($pdo->inTransaction()) {
        $pdo->commit();
    }
    fwrite(STDOUT, $upgrade ? "Credena schema upgraded ($count migrations applied).\n" : "Credena schema installed.\n");
} catch (Throwable $error) {
    if (isset($pdo) && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    fwrite(STDERR, $error->getMessage() . PHP_EOL);
    exit(1);
}
