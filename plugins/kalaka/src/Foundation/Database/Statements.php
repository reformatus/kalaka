<?php

declare(strict_types=1);

namespace Kalaka\Foundation\Database;

use Kalaka\Foundation\Api\Database\DatabaseError;
use Kalaka\Foundation\Api\Error\SystemFailure;

/**
 * The only class that runs statements on `$wpdb`: the runner's transactions, the repository and
 * query bases, the audit writer and the development drop go through it. Every statement runs with
 * wpdb's error output suppressed, which would show the statement's values, and is followed by
 * `DatabaseError::check()`. `$table` arguments are full, prefixed table names.
 * engineering.md, "Static checks".
 */
final class Statements
{
    /** The savepoints the runner uses. */
    private const SAVEPOINTS = ['kalaka_run', 'kalaka_audit'];

    private readonly \wpdb $wpdb;

    public function __construct()
    {
        global $wpdb;
        $this->wpdb = $wpdb;
    }

    /**
     * Only the runner begins, commits and rolls back.
     *
     * @param bool $readCommitted the transaction runs at READ COMMITTED, set for it alone; false: the
     *                            session's own level
     */
    public function begin(bool $readCommitted): void
    {
        if ($readCommitted && !self::onSqlite()) {
            $this->run('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
        }
        $this->run('START TRANSACTION');
    }

    public function commit(): void
    {
        $this->run('COMMIT');
    }

    public function rollback(): void
    {
        $this->run('ROLLBACK');
    }

    public function savepoint(string $name): void
    {
        $this->run('SAVEPOINT ' . self::savepointName($name));
    }

    public function releaseSavepoint(string $name): void
    {
        $this->run('RELEASE SAVEPOINT ' . self::savepointName($name));
    }

    public function rollbackToSavepoint(string $name): void
    {
        $this->run('ROLLBACK TO SAVEPOINT ' . self::savepointName($name));
    }

    /** The session's `innodb_lock_wait_timeout`, in seconds. */
    public function lockWaitTimeout(): int
    {
        if (self::onSqlite()) {
            return 0;
        }
        $seconds = $this->select('SELECT @@SESSION.innodb_lock_wait_timeout AS seconds')[0]['seconds'] ?? null;
        if ($seconds === null) {
            throw self::failure('The lock-wait timeout could not be read.');
        }

        return (int) $seconds;
    }

    /** Only the runner sets it, around each outermost attempt. */
    public function setLockWaitTimeout(int $seconds): void
    {
        if (self::onSqlite()) {
            return;
        }
        $this->run($this->prepare('SET SESSION innodb_lock_wait_timeout = %d', [$seconds]));
    }

    /**
     * Only the runner reconnects, after a failed rollback: closing the connection makes the server discard
     * its transaction. No statement, so no check.
     *
     * @return bool whether the new connection is up
     */
    public function reconnect(): bool
    {
        $this->wpdb->close();

        // Without bailing: a failed connect answers false instead of ending the request.
        return $this->quietly(fn (): bool => $this->wpdb->db_connect(false));
    }

    /**
     * @param literal-string $sql
     * @param list<int|string|null> $args none: `$sql` as it is
     * @throws SystemFailure when wpdb cannot prepare it
     */
    public function prepare(string $sql, array $args): string
    {
        if ($args === []) {
            return $sql;
        }
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $sql is a literal string by its type
        $prepared = $this->wpdb->prepare($sql, ...$args);
        // wpdb answers a mismatch between placeholders and arguments with ''.
        if (!is_string($prepared) || $prepared === '') {
            throw self::failure('A statement could not be prepared.');
        }

        return $prepared;
    }

    /**
     * @param string $prepared a statement from prepare()
     * @return list<array<string, ?string>> every value as a string, or null
     */
    public function select(string $prepared): array
    {
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- prepared by the caller
        $rows = $this->quietly(fn (): mixed => $this->wpdb->get_results($prepared, ARRAY_A));
        DatabaseError::check($this->wpdb);

        $result = [];
        foreach (is_array($rows) ? $rows : [] as $row) {
            $result[] = array_map(self::text(...), (array) $row);
        }

        return $result;
    }

    /**
     * @param array<string, mixed> $row
     * @param ?list<string> $formats wpdb's formats; null: wpdb's own
     * @param bool $referenceCode a duplicate key is a reference-code collision, which the runner retries
     * @return int the insert id
     */
    public function insert(string $table, array $row, ?array $formats = null, bool $referenceCode = false): int
    {
        $written = $this->quietly(fn (): int|false => $this->wpdb->insert($table, $row, $formats));
        $insertId = $this->wpdb->insert_id;
        DatabaseError::check($this->wpdb, $referenceCode);
        if ($written !== 1) {
            throw self::failure('The insert wrote no row.');
        }

        return $insertId;
    }

    /**
     * `INSERT IGNORE`: a row that a unique key already holds is not written, and that is no error.
     * Values are ints, strings or null; the statement is built with `%i`, `%d` and `%s` placeholders and
     * `NULL` literals. Note that `IGNORE` also turns other refusals MariaDB downgrades to warnings (a
     * missing NOT NULL value) into a written row: values are validated in PHP before they get here.
     *
     * @param array<string, int|string|null> $row
     * @return ?int the insert id, or null when a unique key already held the row
     */
    public function insertIgnore(string $table, array $row): ?int
    {
        if ($row === []) {
            throw self::failure('An insert needs at least one column.');
        }
        $columns = [];
        $values = [];
        $args = [$table];
        foreach (array_keys($row) as $column) {
            $columns[] = '%i';
            $args[] = $column;
        }
        foreach ($row as $value) {
            if ($value === null) {
                $values[] = 'NULL';
                continue;
            }
            $values[] = is_int($value) ? '%d' : '%s';
            $args[] = $value;
        }
        $sql = $this->prepare(
            'INSERT IGNORE INTO %i (' . implode(', ', $columns) . ') VALUES (' . implode(', ', $values) . ')',
            $args
        );
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- prepared above
        $this->quietly(fn (): mixed => $this->wpdb->query($sql));
        $insertId = $this->wpdb->insert_id;
        $written = $this->wpdb->rows_affected;
        DatabaseError::check($this->wpdb);

        return $written === 1 ? $insertId : null;
    }

    /**
     * Takes a MariaDB named lock (`GET_LOCK(name, $waitSeconds)`; 0 waits not at all, the default, so other
     * callers are unchanged). [UNAPPROVED N2010] The lock belongs to the connection,
     * not to a transaction: it outlives commits and rollbacks and is freed when the connection closes.
     * WordPress Playground's SQLite has no named locks; there every call gets it.
     *
     * @return bool whether this connection holds the lock now
     */
    public function getLock(string $name, int $waitSeconds = 0): bool
    {
        if (self::onSqlite()) {
            return true;
        }
        $rows = $this->select($this->prepare('SELECT GET_LOCK(%s, %d) AS got', [$name, max(0, $waitSeconds)]));

        return ($rows[0]['got'] ?? null) === '1';
    }

    /** Frees a named lock this connection holds; a lock it does not hold is left alone. */
    public function releaseLock(string $name): void
    {
        if (self::onSqlite()) {
            return;
        }
        $this->select($this->prepare('SELECT RELEASE_LOCK(%s) AS released', [$name]));
    }

    /**
     * @param array<string, mixed> $values
     * @param array<string, mixed> $where
     * @return int the rows affected
     */
    public function update(string $table, array $values, array $where): int
    {
        $written = $this->quietly(fn (): int|false => $this->wpdb->update($table, $values, $where));
        DatabaseError::check($this->wpdb);
        if ($written === false) {
            throw self::failure('The update wrote no row.');
        }

        return $written;
    }

    /**
     * @param array<string, mixed> $where
     * @return int the rows affected
     */
    public function delete(string $table, array $where): int
    {
        $written = $this->quietly(fn (): int|false => $this->wpdb->delete($table, $where));
        DatabaseError::check($this->wpdb);
        if ($written === false) {
            throw self::failure('The delete wrote no row.');
        }

        return $written;
    }

    /** Only the development drop drops tables. */
    public function dropTableIfExists(string $table): void
    {
        $this->run($this->prepare('DROP TABLE IF EXISTS %i', [$table]));
    }

    /**
     * A schema step's drop of a column dbDelta cannot drop; a column the table does not have is left alone, so
     * the step is safe to run again.
     */
    public function dropColumnIfExists(string $table, string $column): void
    {
        if ($this->select($this->prepare('SHOW COLUMNS FROM %i LIKE %s', [$table, $column])) === []) {
            return;
        }
        $this->run($this->prepare('ALTER TABLE %i DROP COLUMN %i', [$table, $column]));
    }

    /** A table name with the WordPress prefix. */
    public function prefixed(string $name): string
    {
        return $this->wpdb->prefix . $name;
    }

    /**
     * A WordPress users table (`users` or `usermeta`) by its site-wide name, which on multisite has no
     * blog prefix.
     *
     * @throws \LogicException for any other table
     */
    public function usersTable(string $name): string
    {
        if ($name === 'users') {
            return $this->wpdb->users;
        }
        if ($name === 'usermeta') {
            return $this->wpdb->usermeta;
        }
        $error = new \LogicException('Not a WordPress users table.');
        throw $error;
    }

    /** The `usermeta` key that holds a user's roles and per-user capabilities on this site. */
    public function capabilitiesMetaKey(): string
    {
        return $this->wpdb->get_blog_prefix() . 'capabilities';
    }

    /** The connection's thread id, read without a statement; null when there is no connection. */
    public function threadId(): ?int
    {
        // `dbh` is protected, but wpdb exposes it through __get().
        $connection = $this->wpdb->__get('dbh');

        return $connection instanceof \mysqli ? $connection->thread_id : null;
    }

    private function run(string $sql): void
    {
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- constants, listed savepoint names, or prepared
        $this->quietly(fn (): mixed => $this->wpdb->query($sql));
        DatabaseError::check($this->wpdb);
    }

    /**
     * @template T
     * @param \Closure(): T $statement
     * @return T
     */
    private function quietly(\Closure $statement): mixed
    {
        $suppressed = $this->wpdb->suppress_errors(true);
        try {
            return $statement();
        } finally {
            $this->wpdb->suppress_errors($suppressed);
        }
    }

    private static function savepointName(string $name): string
    {
        if (!in_array($name, self::SAVEPOINTS, true)) {
            $error = self::failure('Unknown savepoint "' . $name . '".');
            throw $error;
        }

        return $name;
    }

    private static function failure(string $message): SystemFailure
    {
        return new SystemFailure(null, new \LogicException($message));
    }

    private static function text(mixed $value): ?string
    {
        return is_scalar($value) ? (string) $value : null;
    }

    /**
     * WordPress Playground's SQLite driver, which has no isolation levels or lock waits: the runner sends no
     * isolation or lock-wait statement there, and the lock-wait timeout reads as 0 (engineering.md, "Platform").
     */
    private static function onSqlite(): bool
    {
        return defined('DB_ENGINE') && DB_ENGINE === 'sqlite';
    }
}
