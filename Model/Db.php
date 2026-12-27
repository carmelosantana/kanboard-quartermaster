<?php

namespace Kanboard\Plugin\Quartermaster\Model;

use PDO;
use PDOStatement;
use Throwable;

/** Prepared statements on Kanboard's connection, and short write transactions that queue instead of failing on SQLite. */
final class Db
{
    private int $depth = 0;

    public function __construct(private readonly PDO $pdo)
    {
    }

    public function driver(): string
    {
        return (string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
    }

    public function run(string $sql, array $values = []): PDOStatement
    {
        $statement = $this->pdo->prepare($sql);
        foreach (array_values($values) as $i => $value) {
            $statement->bindValue($i + 1, is_bool($value) ? (int) $value : $value, is_int($value) || is_bool($value) ? PDO::PARAM_INT : PDO::PARAM_STR);
        }
        $statement->execute();
        return $statement;
    }

    public function change(string $sql, array $values = []): int
    {
        return $this->run($sql, $values)->rowCount();
    }

    public function one(string $sql, array $values = []): ?array
    {
        $row = $this->run($sql, $values)->fetch(PDO::FETCH_ASSOC);
        return $row === false ? null : $row;
    }

    /** @return list<array> */
    public function all(string $sql, array $values = []): array
    {
        return $this->run($sql, $values)->fetchAll(PDO::FETCH_ASSOC);
    }

    public function value(string $sql, array $values = []): mixed
    {
        $value = $this->run($sql, $values)->fetchColumn();
        return $value === false ? null : $value;
    }

    /** @param array<string, mixed> $row */
    public function insert(string $table, array $row, bool $returnId = true): int
    {
        $sql = 'INSERT INTO '.$table.' ('.implode(', ', array_keys($row)).') VALUES ('.implode(', ', array_fill(0, count($row), '?')).')';
        if ($returnId && $this->driver() === 'pgsql') {
            return (int) $this->value($sql.' RETURNING id', $row);
        }
        $this->run($sql, $row);
        return $returnId ? (int) $this->pdo->lastInsertId() : 0;
    }

    /** Leaves an existing row with the same key as it is. @param array<string, mixed> $row */
    public function insertOnce(string $table, array $row, string $key): void
    {
        $this->run('INSERT INTO '.$table.' ('.implode(', ', array_keys($row)).') VALUES ('.implode(', ', array_fill(0, count($row), '?')).')'
            .($this->driver() === 'mysql' ? " ON DUPLICATE KEY UPDATE $key = $key" : ' ON CONFLICT DO NOTHING'), $row);
    }

    /** Holds a row until the transaction ends, so that others who hold it first wait. SQLite writers wait anyway. */
    public function hold(string $table, string $where, array $values): ?array
    {
        return $this->one("SELECT * FROM $table WHERE $where".($this->driver() === 'sqlite' ? '' : ' FOR UPDATE'), $values);
    }

    /** @param array<string, mixed> $row */
    public function update(string $table, array $row, int $id): void
    {
        $this->run('UPDATE '.$table.' SET '.implode(', ', array_map(static fn (string $c): string => $c.' = ?', array_keys($row))).' WHERE id = ?', [...array_values($row), $id]);
    }

    /**
     * Runs $work in one transaction. SQLite takes its write lock first, so a reader never has to upgrade and fail.
     * A transaction that Kanboard already opened is joined, not nested.
     */
    public function write(callable $work): mixed
    {
        if ($this->depth > 0 || $this->pdo->inTransaction()) {
            return $work();
        }
        $sqlite = $this->driver() === 'sqlite';
        $sqlite ? $this->pdo->exec('BEGIN IMMEDIATE') : $this->pdo->beginTransaction();
        $this->depth = 1;
        try {
            $result = $work();
            $sqlite ? $this->pdo->exec('COMMIT') : $this->pdo->commit();
            return $result;
        } catch (Throwable $e) {
            $sqlite ? $this->pdo->exec('ROLLBACK') : $this->pdo->rollBack();
            throw $e;
        } finally {
            $this->depth = 0;
        }
    }
}
