<?php
namespace WeDevs\ORM\Eloquent;

use Closure;
use Illuminate\Database\MySqlConnection;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use LogicException;
use PDO;
use PDOException;
use RuntimeException;
use Throwable;

class Database extends MySqlConnection
{
    public $db;

    /**
     * Count of active transactions
     *
     * Legacy alias for Illuminate's $transactions counter.
     *
     * @var int
     */
    public $transactionCount = 0;

    private ?string $transactionConnectionId = null;
    private bool $fullRollbackOnTimeout = true;
    private ?Throwable $transactionFailure = null;

    /**
     * Initializes the Database class
     *
     * @return \WeDevs\ORM\Eloquent\Database
     */
    public static function instance()
    {
        static $instance = null;

        return $instance ??= new self();
    }

    /**
     * [__construct description]
     */
    public function __construct()
    {
        global $wpdb;

        $this->db = $wpdb;

        // Models and table() already apply the WordPress prefix.
        parent::__construct(null, $wpdb->dbname, '', [
            'name' => 'wp-eloquent-mysql2',
            'driver' => 'mysql',
        ]);

        $this->transactionCount =& $this->transactions;
    }

    /**
     * Begin a fluent query against a database table.
     *
     * @param  string $table
     * @param  string|null $as
     *
     * @return \Illuminate\Database\Query\Builder
     */
    public function table($table, $as = null)
    {
        return $this->query()->from($this->db->prefix . $table, $as);
    }

	/**
	 * Get a new query builder instance.
	 *
	 * @return \Illuminate\Database\Query\Builder
	 */
    public function query()
    {
        return new Builder($this, $this->getQueryGrammar(), $this->getPostProcessor());
    }

    /**
     * Run a select statement and return a single result.
     *
     * @param  string $query
     * @param  array $bindings
     * @param  bool $useReadPdo
     * @throws QueryException
     *
     * @return mixed
     */
    public function selectOne($query, $bindings = [], $useReadPdo = true)
    {
        return $this->executeSql($query, $bindings, 'selectOne')['result'];
    }

    /**
     * Run a select statement against the database.
     *
     * @param  string $query
     * @param  array $bindings
     * @param  bool $useReadPdo
     * @param  array $fetchUsing
     * @throws QueryException
     * @throws LogicException
     *
     * @return array
     */
    public function select($query, $bindings = [], $useReadPdo = true, array $fetchUsing = [])
    {
        $mode = $fetchUsing ? reset($fetchUsing) : PDO::FETCH_OBJ;

        $key = array_key_first($fetchUsing);
        if ((is_string($key) && $key !== 'mode') || count($fetchUsing) > 1 || !in_array($mode, [PDO::FETCH_OBJ, PDO::FETCH_ASSOC, PDO::FETCH_NUM], true)) {
            throw new LogicException('The WordPress connection supports object, associative and numeric fetch modes only.');
        }

        $execution = $this->executeSql($query, $bindings, 'select', $mode === PDO::FETCH_NUM);
        $rows = $execution['result'];
        if ($mode === PDO::FETCH_NUM && $rows && $execution['column_count'] !== count((array) $rows[0])) {
            throw new LogicException('Numeric fetches require distinct column names. Give each selected column a unique alias.');
        }

        if ($mode !== PDO::FETCH_OBJ && $rows !== null) {
            foreach ($rows as &$row) {
                $row = $mode === PDO::FETCH_ASSOC ? (array) $row : array_values((array) $row);
            }
        }

        return $rows;
    }

    /**
     * Run a select statement against the database and returns a generator.
     * TODO: Implement cursor and all the related sub-methods.
     *
     * @param  string  $query
     * @param  array  $bindings
     * @param  bool  $useReadPdo
     * @return \Generator
     */
    public function cursor($query, $bindings = [], $useReadPdo = true, array $fetchUsing = [])
    {
        return null;
    }

    /**
     * Run an insert statement against the database.
     *
     * @param  string $query
     * @param  array $bindings
     * @param  string|null $sequence
     *
     * @return bool
     */
    public function insert($query, $bindings = [], $sequence = null)
    {
        $result = $this->statement($query, $bindings);
        if ($result) {
            $this->lastInsertId = $this->lastInsertId($sequence);
        }
        return $result;
    }

    /**
     * Execute an SQL statement and return the boolean result.
     *
     * @param  string $query
     * @param  array $bindings
     *
     * @return bool
     */
    public function statement($query, $bindings = [])
    {
        if (static::class !== self::class && (new \ReflectionMethod($this, 'unprepared'))->getDeclaringClass()->getName() !== self::class) {
            $this->ensureTransactionIsUsable();
            $bindings = $this->prepareBindings(array_values($bindings));
            $sql = $this->bindSql($query, $bindings);
            $this->checkTransactionConnection('beforeQuery');
            try {
                return $this->unprepared($sql);
            } finally {
                $this->checkTransactionConnection('afterQuery');
            }
        }

        $this->executeSql($query, $bindings, 'statement');

        return true;
    }

    /**
     * Run an SQL statement and get the number of rows affected.
     *
     * @param  string $query
     * @param  array $bindings
     *
     * @return int
     */
    public function affectingStatement($query, $bindings = [])
    {
        return (int) $this->executeSql($query, $bindings, 'affecting')['result'];
    }

    /**
     * Run a raw, unprepared query and return true on success.
     *
     * @param  string $query
     * @throws QueryException
     *
     * @return bool
     */
    public function unprepared($query)
    {
        $this->executeSql($query, [], 'statement');
        return true;
    }

    /**
     * Bind and run the query
     *
     * @param  string $query
     * @param  array $bindings
     * @throws QueryException
     *
     * @return array
     */
    public function bind_and_run($query, $bindings = [])
    {
        return (array) $this->executeSql($query, $bindings, 'raw')['result'];
    }

    /**
     * Return the last insert id
     *
     * @param  string $args
     *
     * @return int
     */
    public function lastInsertId($args)
    {
        return $this->db->insert_id;
    }

    public function getDatabaseName(): string
    {
        $name = $this->db->get_var('SELECT DATABASE()');
        if (!is_string($name) || $name === '') {
            throw new RuntimeException('Could not determine the database selected by WordPress.');
        }
        return $name;
    }

    public function escape($value, $binary = false): string
    {
        if ($value instanceof \Stringable) {
            $value = (string) $value;
        }
        if (is_string($value) && (str_contains($value, "\0") || preg_match('//u', $value) === false)) {
            $binary = true;
        }

        return parent::escape($value, $binary);
    }

    protected function escapeString($value): string
    {
        return $this->db->remove_placeholder_escape($this->db->prepare('%s', $value));
    }

    public function getServerVersion(): string
    {
        return $this->db->db_version();
    }

    public function isMaria(): bool
    {
        return str_contains($this->db->db_server_info(), 'MariaDB');
    }

    /**
     * The WordPress connection does not expose a PDO instance.
     *
     * @throws LogicException
     * @return never
     */
    public function getPdo()
    {
        throw new LogicException('This connection uses WordPress wpdb and does not provide PDO access.');
    }

    public function getReadPdo()
    {
        return $this->getPdo();
    }

    public function setPdo($pdo): never
    {
        throw new LogicException('WordPress owns this connection. It cannot be replaced with PDO.');
    }

    public function disconnect(): void
    {
        // WordPress owns the session. Only the caller can decide the outcome of its open transaction.
        $this->ensureTransactionIsUsable();
        if ($this->transactions > 0) {
            throw new LogicException('Cannot disconnect an active WordPress transaction.');
        }
    }

    /**
     * Execute the given callback in "dry run" mode.
     *
     * @param  \Closure $callback
     *
     * @return array
     */
    public function pretend(Closure $callback)
    {
        // TODO: Implement pretend() method.
        return null;
    }

    public function setTransactionManager($manager)
    {
        throw new LogicException('Transaction callbacks are not supported on the WordPress connection.');
    }

    /**
     * Execute a Closure within a transaction.
     *
     * @param  \Closure $callback
     * @param  int  $attempts
     *
     * @return mixed
     *
     * @throws \Throwable
     */
    public function transaction(Closure $callback, $attempts = 1)
    {
        $level = $this->transactions;
        $this->beginTransaction();
        try {
            $result = $callback($this);
            $this->commit();
            return $result;
        } catch (Throwable $exception) {
            $this->rollBack($level);
            throw $exception;
        }
    }

    /**
     * Start a new database transaction.
     *
     * @return void
     */
    public function beginTransaction()
    {
        $this->ensureTransactionIsUsable();
        foreach ($this->beforeStartingTransaction as $callback) {
            $callback($this);
        }
        $level = $this->transactions;
        $sql = $level === 0 ? 'START TRANSACTION' : $this->queryGrammar->compileSavepoint('trans' . ($level + 1));
        $this->beforeWordPressQuery($sql, []);
        $this->ensureTransactionIsUsable();
        if ($level === 0) {
            $this->fullRollbackOnTimeout = $this->timeoutAbortsTransaction();
            $this->transactionConnectionId = $this->readConnectionId();
        } else {
            $this->checkTransactionConnection();
        }

        // A WordPress hook can throw after MySQL has already started the transaction.
        $this->transactions++;
        try {
            $this->runWordPressQuery($sql);
            if ($level === 0) {
                $startedOn = $this->readConnectionId();
                if ($startedOn !== $this->transactionConnectionId) {
                    // wpdb can reconnect and replay START on the new session.
                    $this->transactionConnectionId = $startedOn;
                    throw new RuntimeException('WordPress changed database connections while starting a transaction.');
                }
            } else {
                $this->checkTransactionConnection();
            }
        } catch (Throwable $exception) {
            $this->transactionFailure = $exception;
            $this->rollBack($level);
            throw $exception;
        }
    }

    /**
     * Commit the active database transaction.
     *
     * @return void
     */
    public function commit()
    {
        $this->ensureTransactionIsUsable();
        if ($this->transactions === 0) {
            return;
        }
        if ($this->transactions === 1) {
            try {
                $this->beforeWordPressQuery('COMMIT', []);
                $this->ensureTransactionIsUsable();
                $this->checkTransactionConnection();
                try {
                    $this->runWordPressQuery('COMMIT');
                } catch (Throwable $exception) {
                    // A WordPress hook can fail on either side of the actual commit.
                    throw new RuntimeException('The commit could not be confirmed. Some writes may have been saved. Check before retrying.', 0, $exception);
                }
                $this->checkTransactionConnection();
            } catch (Throwable $exception) {
                $this->rollBack(0);
                throw $exception;
            }
            $this->transactionConnectionId = null;
            $this->transactions = 0;
        } else {
            $this->checkTransactionConnection();
            $this->transactions--;
        }
    }

    /**
     * Rollback the active database transaction.
     *
     * @param  int|null $toLevel
     * @return void
     */
    public function rollBack($toLevel = null)
    {
        $toLevel ??= $this->transactions - 1;
        if ($toLevel < 0 || $toLevel >= $this->transactions) {
            return;
        }
        // A lost transaction has no savepoints. Keep it blocked until the outer rollback.
        if ($toLevel > 0 && $this->transactionFailure !== null) {
            $this->transactions = $toLevel;
            return;
        }
        $sql = $toLevel === 0 ? 'ROLLBACK' : $this->queryGrammar->compileSavepointRollBack('trans' . ($toLevel + 1));
        try {
            $this->beforeWordPressQuery($sql, []);
            $this->checkTransactionConnection();
        } finally {
            try {
                if ($this->transactionConnectionId !== null) {
                    $this->runWordPressQuery($sql);
                    if ($this->transactionFailure === null) {
                        $this->checkTransactionConnection();
                    }
                }
            } catch (Throwable $exception) {
                $this->transactionFailure ??= $exception;
                throw $exception;
            }
            $this->transactions = $toLevel;
            if ($toLevel === 0) {
                $this->transactionConnectionId = null;
                $this->transactionFailure = null;
            }
        }
    }

    private function ensureTransactionIsUsable(): void
    {
        if ($this->transactionFailure !== null) {
            throw $this->transactionFailure;
        }
    }

    private function readConnectionId(): string
    {
        $id = $this->db->get_var('SELECT CONNECTION_ID()');
        if (!ctype_digit((string) $id)) {
            throw new RuntimeException('Could not identify the WordPress database connection.');
        }
        return (string) $id;
    }

    private function checkTransactionConnection(string $phase = 'transaction'): void
    {
        if ($this->transactionConnectionId === null) {
            return;
        }

        $previous = null;
        try {
            $handle = $phase === 'transaction' ? null : ($this->db->dbh ?? null);
            if ($handle instanceof \mysqli) {
                // A protocol status check verifies liveness without resetting ROW_COUNT() or FOUND_ROWS().
                if ($phase === 'beforeQuery' && $handle->stat() === false) {
                    throw new RuntimeException('Could not reach the WordPress database connection.');
                }
                $id = (string) $handle->thread_id;
            } elseif ($phase !== 'transaction') {
                // An identity query would replace the previous statement's counts and warnings.
                // Check drop-ins that hide MySQLi at the next transaction boundary.
                return;
            } else {
                $id = $this->readConnectionId();
            }
            if ($id === $this->transactionConnectionId) {
                return;
            }
            // Never roll back a different session.
            $this->transactionConnectionId = null;
        } catch (Throwable $exception) {
            $previous = $exception;
        }

        $this->transactionFailure = new RuntimeException('The WordPress database connection could not be confirmed. Some writes may have been saved. Check before retrying.', 0, $previous);
        throw $this->transactionFailure;
    }

    /** @return array{result: array|object|int|bool|null, column_count: ?int} */
    private function executeSql(string $query, array $bindings, string $operation, bool $numericRows = false): array
    {
        $this->ensureTransactionIsUsable();
        $this->beforeWordPressQuery($query, $bindings);
        $bindings = $this->prepareBindings(array_values($bindings));
        $sql = $this->bindSql($query, $bindings);
        // A query hook can catch an error that invalidates the current transaction.
        $this->ensureTransactionIsUsable();
        $this->checkTransactionConnection('beforeQuery');
        try {
            $result = $this->runWordPressQuery($query, $bindings, $sql, $operation);
            $columns = $numericRows && $result ? $this->db->get_col_info('name') : null;
        } finally {
            $this->checkTransactionConnection('afterQuery');
        }
        if ($operation === 'statement' || $operation === 'affecting') {
            $this->recordsHaveBeenModified($operation !== 'affecting' || $result > 0);
        }
        return ['result' => $result, 'column_count' => is_array($columns) ? count($columns) : null];
    }

    private function beforeWordPressQuery(string $query, array $bindings): void
    {
        foreach ($this->beforeExecutingCallbacks as $callback) {
            $callback($query, $bindings, $this);
        }
    }

    /** Replace positional parameters outside MySQL strings, identifiers and comments. */
    private function bindSql(string $query, array &$bindings): string
    {
        if (!$bindings) {
            return $query;
        }

        $offsets = $this->placeholderOffsets($query, true, false);
        if (str_contains($query, "\\'") || str_contains($query, '\\"')) {
            // Looking up sql_mode here would overwrite the preceding statement's row count and warnings.
            if ($offsets !== $this->placeholderOffsets($query, false, false)
                || $offsets !== $this->placeholderOffsets($query, true, true)) {
                throw new LogicException('A backslash-quoted SQL string makes the placeholders ambiguous. Pass the string as a binding or double the quote.');
            }
        }

        $sql = '';
        $start = 0;
        $index = 0;
        foreach ($offsets as $i => $inExecutableComment) {
            if (!array_key_exists($index, $bindings)) {
                throw new LogicException('Too few bindings for the SQL placeholders.');
            }
            $value = $bindings[$index];
            $binary = is_resource($value);
            if ($binary && get_resource_type($value) === 'stream') {
                $bytes = stream_get_contents($value);
                if ($bytes === false) {
                    throw new RuntimeException('Could not read the database binding from the stream.');
                }
                $bindings[$index] = $value = $bytes;
            }
            $literal = $this->escape($value, $binary);
            if ($inExecutableComment) {
                // Keep comment delimiters in bound text from changing the surrounding comment.
                $literal = str_replace('/', "' '/' '", $literal);
            }
            $sql .= substr($query, $start, $i - $start) . $literal;
            $start = $i + 1;
            $index++;
        }

        if ($index !== count($bindings)) {
            throw new LogicException('Too many bindings for the SQL placeholders.');
        }
        return $sql . substr($query, $start);
    }

    /** @return array<int, bool> Placeholder byte offsets and whether each occurs in an executable comment. */
    private function placeholderOffsets(string $query, bool $backslashEscapes, bool $ansiQuotes): array
    {
        $offsets = [];
        $quote = null;
        $inExecutableComment = false;
        $length = strlen($query);
        for ($i = 0; $i < $length; $i++) {
            $char = $query[$i];
            $next = $query[$i + 1] ?? '';
            if ($quote !== null) {
                if ($char === $quote) {
                    if ($next === $quote) {
                        $i++;
                    } else {
                        $quote = null;
                    }
                } elseif ($char === '\\' && $backslashEscapes && $quote !== '`' && !($ansiQuotes && $quote === '"')) {
                    $i++;
                }
            } elseif ($char === "'" || $char === '"' || $char === '`') {
                $quote = $char;
            } elseif ($char === '#' || ($char === '-' && $next === '-' && ord($query[$i + 2] ?? ' ') <= 32)) {
                $end = strpos($query, "\n", $i);
                $i = $end === false ? $length : $end;
            } elseif ($char === '/' && $next === '*') {
                $mariaComment = substr($query, $i + 2, 2) === 'M!';
                if (($query[$i + 2] ?? '') === '!' || $mariaComment) {
                    $inExecutableComment = true;
                    $i += $mariaComment ? 3 : 2;
                } else {
                    $end = strpos($query, '*/', $i + 2);
                    $i = $end === false ? $length : $end + 1;
                }
            } elseif ($inExecutableComment && $char === '*' && $next === '/') {
                $inExecutableComment = false;
                $i++;
            } elseif ($char === '?') {
                $offsets[$i] = $inExecutableComment;
            }
        }
        return $offsets;
    }

    private function runWordPressQuery(string $query, array $bindings = [], ?string $sql = null, string $operation = 'statement'): array|object|int|bool|null
    {
        $sql ??= $query;
        $driverError = null;
        try {
            $result = match ($operation) {
                'select' => $this->db->get_results($sql),
                'selectOne' => $this->db->get_row($sql),
                default => $this->db->query($sql),
            };
        } catch (\mysqli_sql_exception $driverError) {
            $result = false;
        }

        if ($result === false || $this->db->last_error !== '') {
            $message = $driverError?->getMessage() ?? $this->db->last_error;
            $code = $driverError?->getCode() ?? 0;
            if ($driverError === null) {
                $code = $this->wordPressErrorCode($message);
            }
            if ($code === 1213) {
                // Preserve both the SQLSTATE and MySQL error number for a deadlock.
                $previous = new PDOException($message, 40001);
                $previous->errorInfo = ['40001', $code, $message];
            } else {
                $previous = new RuntimeException($message, $code ?? 0);
            }

            if ($code === 1062) {
                $exception = new UniqueConstraintViolationException($this->getName(), $query, $bindings, $previous);
                $violation = $this->parseUniqueConstraintViolation($previous);
                throw $exception->setIndex($violation['index'])->setColumns($violation['columns']);
            }

            $exception = new QueryException($this->getName(), $query, $bindings, $previous);
            if ($this->transactions > 0 && ($code === null || $code === 1213 || ($code === 1205 && $this->fullRollbackOnTimeout))) {
                $this->transactionFailure ??= $exception;
            }
            throw $exception;
        }
        return $result;
    }

    private function wordPressErrorCode(string $message): ?int
    {
        $handle = $this->db->dbh ?? null;
        if ($handle instanceof \mysqli) {
            // WordPress can reject a query before it reaches MySQL.
            try {
                return $handle->error === $message ? $handle->errno : 0;
            } catch (\Error) {
                // The handle may already have been closed when WordPress reports the failure.
            }
        }

        // Some drop-ins expose only WordPress's error text. Avoid replacing it with a diagnostic query.
        return match (true) {
            str_starts_with($message, 'Duplicate entry ') => 1062,
            str_starts_with($message, 'Deadlock found when trying to get lock') => 1213,
            str_starts_with($message, 'Lock wait timeout exceeded') => 1205,
            default => null,
        };
    }

    private function timeoutAbortsTransaction(): bool
    {
        // With statement-only timeouts, the outer transaction and its savepoints survive.
        try {
            return (string) $this->db->get_var('SELECT @@GLOBAL.innodb_rollback_on_timeout') !== '0';
        } catch (Throwable) {
            return true;
        }
    }
}
