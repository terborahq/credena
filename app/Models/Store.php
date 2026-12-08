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

namespace App\Models;

use PDO;
use PDOStatement;
use Throwable;

abstract class Store
{
    public function __construct(protected PDO $pdo)
    {
    }

    protected function query(string $sql, array $params = []): PDOStatement
    {
        $statement = $this->pdo->prepare($sql);
        $statement->execute($params);
        return $statement;
    }

    protected function row(string $sql, array $params = []): ?array
    {
        return $this->query($sql, $params)->fetch() ?: null;
    }

    protected function rows(string $sql, array $params = []): array
    {
        return $this->query($sql, $params)->fetchAll();
    }

    protected function insert(string $table, array $fields): int
    {
        $columns = implode(', ', array_keys($fields));
        $parameters = implode(', ', array_fill(0, count($fields), '?'));
        $sql = "INSERT INTO $table ($columns) VALUES ($parameters)";
        if ($this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'pgsql') {
            return (int) $this->query($sql . ' RETURNING id', array_values($fields))->fetchColumn();
        }
        $this->query($sql, array_values($fields));
        return (int) $this->pdo->lastInsertId();
    }

    protected function transaction(callable $callback): mixed
    {
        $this->pdo->beginTransaction();
        try {
            $result = $callback();
            $this->pdo->commit();
            return $result;
        } catch (Throwable $error) {
            $this->pdo->rollBack();
            throw $error;
        }
    }
}
