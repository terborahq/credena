<?php

try {
    require dirname(__DIR__) . '/bootstrap/database.php';
    $schema = match ($driver) {
        'sqlite' => ['SQLite', 'INTEGER PRIMARY KEY AUTOINCREMENT', 'INTEGER', 'INTEGER'],
        'mysql' => ['MySQL', 'BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY', 'BIGINT UNSIGNED', 'INT UNSIGNED'],
        'pgsql' => ['PostgreSQL', 'BIGSERIAL PRIMARY KEY', 'BIGINT', 'INTEGER'],
    };
    [$file, $id, $foreignId, $userId] = $schema;
    $sql = file_get_contents(dirname(__DIR__) . "/database/$file.sql")
        . "\n" . strtr(file_get_contents(dirname(__DIR__) . '/database/cases.sql'), [
            '{{id}}' => $id, '{{user_id}}' => $userId, '{{foreign_id}}' => $foreignId,
            '{{evidence_text}}' => $driver === 'mysql' ? 'MEDIUMTEXT' : 'TEXT',
        ]);
    if ($driver === 'mysql') {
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
    } else {
        $pdo->beginTransaction();
        $pdo->exec($sql);
        $pdo->commit();
    }
    fwrite(STDOUT, "Credena schema installed.\n");
} catch (Throwable $error) {
    if (isset($pdo) && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    fwrite(STDERR, $error->getMessage() . PHP_EOL);
    exit(1);
}
