<?php

namespace Reckless\SiteHealth\Support;

use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Events\QueryExecuted;
use PDO;
use Throwable;

/**
 * Runs a check with every connection it may use inside a transaction that is
 * always rolled back, read-only where the database can enforce it, and says
 * afterwards whether the check stayed inside it.
 */
final class ReadOnlyGuard
{
    public const TAMPERED = 'TransactionTampered';

    public const UNDECLARED = 'UndeclaredConnection';

    /** @var array<int, string>|null connection names queries may run on, while a check runs */
    private ?array $allowed = null;

    private bool $strayed = false;

    public function __construct(
        private DatabaseManager $db,
        ?Dispatcher $events,
        private int $timeoutSeconds,
    ) {
        $events?->listen(QueryExecuted::class, function (QueryExecuted $query) {
            if ($this->allowed !== null && ! in_array($query->connectionName, $this->allowed, true)) {
                $this->strayed = true;
            }
        });
    }

    /**
     * @param  array<int, string>  $names  connections to wrap
     * @return array{0: mixed, 1: string|null} the callback's value and TAMPERED, UNDECLARED or null
     */
    public function run(array $names, callable $callback): array
    {
        $wrapped = [];
        $value = null;
        $violation = null;

        try {
            foreach ($names as $name) {
                $wrapped[] = $this->open($this->db->connection($name));
            }

            $this->strayed = false;
            $this->allowed = $names;

            $value = $callback();
        } finally {
            $this->allowed = null;

            foreach (array_reverse($wrapped) as $state) {
                if ($this->close($state)) {
                    $violation = self::TAMPERED;
                }
            }
        }

        if ($violation === null && $this->strayed) {
            $violation = self::UNDECLARED;
        }

        return [$value, $violation];
    }

    /**
     * @return array{connection: Connection, level: int, restore: array<int, string>}
     */
    private function open(Connection $connection): array
    {
        $level = $connection->transactionLevel();
        $restore = [];

        try {
            switch ($connection->getDriverName()) {
                case 'mysql':
                case 'mariadb':
                    $restore = $this->limitMySqlStatements($connection);

                    // Only allowed outside a transaction. Inside one (for example a
                    // test wrapped in a transaction) the rolled-back savepoint still applies.
                    if ($level === 0) {
                        $connection->statement('SET TRANSACTION READ ONLY');
                    }

                    $connection->beginTransaction();
                    break;

                case 'pgsql':
                    $connection->beginTransaction();
                    // Allowed after BEGIN and inside a savepoint; it ends with the rollback.
                    $connection->statement('SET TRANSACTION READ ONLY');

                    if ($this->timeoutSeconds > 0) {
                        $connection->statement('SET LOCAL statement_timeout = '.($this->timeoutSeconds * 1000));
                    }
                    break;

                case 'sqlite':
                    $before = (int) (array_values((array) $connection->selectOne('PRAGMA query_only'))[0] ?? 0);
                    $connection->statement('PRAGMA query_only = ON');
                    $restore[] = 'PRAGMA query_only = '.($before === 1 ? 'ON' : 'OFF');

                    $connection->beginTransaction();
                    break;

                default:
                    // No read-only mode we know of: the rollback is the only protection.
                    $connection->beginTransaction();
            }
        } catch (Throwable $e) {
            $this->close(['connection' => $connection, 'level' => $level, 'restore' => $restore, 'opened' => false]);

            throw $e;
        }

        return ['connection' => $connection, 'level' => $level, 'restore' => $restore, 'opened' => true];
    }

    /**
     * Undo the wrapper. True when the check ended or left the wrapper's transaction.
     */
    private function close(array $state): bool
    {
        /** @var Connection $connection */
        $connection = $state['connection'];
        $tampered = false;

        try {
            if ($state['opened']) {
                $tampered = $connection->transactionLevel() !== $state['level'] + 1
                    // PDO knows when the server ended the transaction behind Laravel's back.
                    || ! $connection->getPdo()->inTransaction();
            }

            if ($connection->transactionLevel() > $state['level']) {
                $connection->rollBack($state['level']);
            }
        } catch (Throwable) {
            $tampered = $state['opened'];
        }

        foreach ($state['restore'] as $sql) {
            try {
                $connection->statement($sql);
            } catch (Throwable) {
                // The session ends with the command anyway.
            }
        }

        return $tampered;
    }

    /**
     * Cap how long one statement may run, where the server has such a setting.
     *
     * @return array<int, string> statements that put the session back
     */
    private function limitMySqlStatements(Connection $connection): array
    {
        if ($this->timeoutSeconds <= 0) {
            return [];
        }

        try {
            if (self::isMariaDb($connection)) {
                $before = (float) $connection->selectOne('SELECT @@SESSION.max_statement_time AS v')->v;
                $connection->statement('SET SESSION max_statement_time = '.$this->timeoutSeconds);

                return ['SET SESSION max_statement_time = '.$before];
            }

            $before = (int) $connection->selectOne('SELECT @@SESSION.max_execution_time AS v')->v;
            $connection->statement('SET SESSION MAX_EXECUTION_TIME = '.($this->timeoutSeconds * 1000));

            return ['SET SESSION MAX_EXECUTION_TIME = '.$before];
        } catch (Throwable) {
            // Older servers have no such setting. The check still runs read-only.
            return [];
        }
    }

    public static function isMariaDb(Connection $connection): bool
    {
        if ($connection->getDriverName() === 'mariadb') {
            return true;
        }

        return stripos((string) $connection->getPdo()->getAttribute(PDO::ATTR_SERVER_VERSION), 'mariadb') !== false;
    }
}
