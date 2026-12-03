<?php
namespace WeDevs\ORM\Tests;

use Closure;
use DateTimeImmutable;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Str;
use PDO;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use TypeError;
use WeDevs\ORM\Eloquent\Database;
use WeDevs\ORM\Eloquent\Facades\DB;
use WeDevs\ORM\Tests\Fixtures\TestRecord;

class DatabaseTest extends IntegrationTestCase
{
    public function testWordPressAndEloquentUseTheSameConnection(): void
    {
        global $wpdb;

        self::assertSame($wpdb, $this->db->db);
        self::assertSame((int) $wpdb->get_var('SELECT CONNECTION_ID()'), (int) $this->db->scalar('SELECT CONNECTION_ID()'));
        self::assertSame((int) $wpdb->get_var('SELECT CONNECTION_ID()'), (int) DB::scalar('SELECT CONNECTION_ID()'));
        self::assertSame(DB_NAME, $this->db->getDatabaseName());
    }

    public function testFacadeKeepsTheWordPressConnectionAndSupportsExplicitReplacements(): void
    {
        $facade = new class extends DB {
            protected static function getFacadeAccessor() {
                return 'custom-wordpress-connection';
            }
        };
        $originalApp = DB::getFacadeApplication();
        $replacement = new \stdClass();
        try {
            DB::setFacadeApplication(new \Illuminate\Container\Container());
            self::assertSame($this->db, DB::getFacadeRoot());
            $facade::swap($replacement);
            self::assertSame($replacement, $facade::getFacadeRoot());
            self::assertSame($this->db, DB::getFacadeRoot());
            DB::swap($replacement);
            self::assertSame($replacement, DB::getFacadeRoot());
        } finally {
            DB::clearResolvedInstance('custom-wordpress-connection');
            DB::clearResolvedInstance(Database::class);
            DB::setFacadeApplication($originalApp);
        }
    }

    public function testSchemaListingUsesTheDatabaseSelectedByWordPress(): void
    {
        $wpdb = $this->db->db;
        $schema = $this->db->getSchemaBuilder();
        try {
            $wpdb->select('information_schema');
            self::assertSame('information_schema', $this->db->getDatabaseName());
            self::assertSame(['information_schema'], $schema->getCurrentSchemaListing());
            self::assertFalse($schema->hasTable('wpet_options'));
        } finally {
            $wpdb->select(DB_NAME);
        }
        self::assertSame([DB_NAME], $schema->getCurrentSchemaListing());
        self::assertTrue($schema->hasTable('wpet_options'));
    }

    public function testUnsignedInsertIdsKeepTheirExactValues(): void
    {
        $this->db->statement('ALTER TABLE wpet_test_labels AUTO_INCREMENT = 9223372036854775808');
        foreach (['9223372036854775808', '9223372036854775809'] as $expected) {
            $this->db->insert('INSERT INTO wpet_test_labels (name) VALUES (?)', [$expected]);
            self::assertSame($expected, $this->db->lastInsertId(null));
            self::assertSame($expected, $this->db->getLastInsertId());
        }
        self::assertSame(['9223372036854775808', '9223372036854775809'],
            $this->db->db->get_col('SELECT CAST(id AS CHAR) FROM wpet_test_labels ORDER BY id'));
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testTransactionChecksPreserveMySqlRowCounts(bool $hideHandle): void
    {
        $connection = new Database();
        if ($hideHandle) {
            $connection->db = $this->withoutMySqliHandle($connection->db);
        }
        $connection->transaction(static function (Database $db) {
            $db->table('test_labels')->insert([['name' => 'A'], ['name' => 'B']]);
            self::assertSame(2, (int) $db->scalar('SELECT ROW_COUNT()'));
            $db->select('SELECT SQL_CALC_FOUND_ROWS name FROM wpet_test_labels LIMIT 1');
            self::assertSame(2, (int) $db->scalar('SELECT FOUND_ROWS()'));
            $db->select('SELECT SQL_CALC_FOUND_ROWS name FROM wpet_test_labels LIMIT 1');
            self::assertSame(2, (int) $db->query()->rawValue('FOUND_ROWS()'));
            $db->select('SELECT 1 / 0');
            self::assertSame(1365, (int) $db->selectOne('SHOW WARNINGS')->Code);
            $db->db->query("UPDATE wpet_test_labels SET name = 'C' WHERE id = 0");
            $queries = $db->db->num_queries;
            $row = $db->selectOne('select row_count() AS affected;');
            self::assertSame($queries + 1, $db->db->num_queries);
            self::assertSame(['affected'], array_keys((array) $row));
            self::assertSame('0', (string) $row->affected);
            $db->select('SELECT SQL_CALC_FOUND_ROWS name FROM wpet_test_labels WHERE id = 0');
            self::assertSame('0', (string) $db->scalar('SELECT FOUND_ROWS()'));
        });
    }

    #[TestWith(['commit'])]
    #[TestWith(['rollBack'])]
    public function testWrapperDetectsAReplacementConnectionAtTheTransactionBoundary(string $boundary): void
    {
        $wpdb = $this->db->db;
        $connection = new Database();
        $connection->db = $this->withoutMySqliHandle($wpdb);
        $connection->beginTransaction();
        try {
            $connection->table('test_labels')->insert(['name' => 'Original session']);
            self::assertTrue($wpdb->close());
            self::assertTrue($wpdb->db_connect(false));
            $connection->table('test_labels')->insert(['name' => 'Replacement session']);

            try {
                $connection->$boundary();
                self::fail('Expected the transaction boundary to report the replacement connection.');
            } catch (RuntimeException $failure) {
                self::assertStringContainsString('Some writes may have been saved', $failure->getMessage());
            }
        } finally {
            $connection->rollBack();
        }

        self::assertSame(0, $connection->transactionLevel());
        self::assertSame(['Replacement session'], $connection->table('test_labels')->pluck('name')->all());
    }

    public function testWrapperPreservesRowCountsWithQuotedAliasesAndComments(): void
    {
        $connection = new Database();
        $connection->db = $this->withoutMySqliHandle($connection->db);
        $connection->transaction(static function (Database $db) {
            $db->table('test_labels')->insert([['name' => 'A'], ['name' => 'B']]);
            $row = $db->selectOne("SELECT /* trace */ ROW_COUNT() AS 'rows written' -- insert");
            self::assertSame('2', (string) $row->{'rows written'});

            $db->select('SELECT SQL_CALC_FOUND_ROWS name FROM wpet_test_labels LIMIT 1');
            $row = $db->selectOne("/* trace */ SELECT FOUND_ROWS(/* page */) # result\n AS \"total rows\"; /* end */");
            self::assertSame('2', (string) $row->{'total rows'});
        });
    }

    public function testStringableBindingsWorkForWritesAndLookups(): void
    {
        $name = Str::of("Reader's choice");
        $this->db->table('test_labels')->insert(['id' => 42, 'name' => $name]);
        self::assertSame((string) $name, $this->db->table('test_labels')->where('id', Str::of('42'))->value('name'));
    }

    public function testDisconnectedTransactionRejectsTheNextWrite(): void
    {
        $peer = $this->secondMySqlConnection();
        try {
            $this->db->transaction(static function (Database $db) use ($peer) {
                $peer->query('KILL CONNECTION ' . $db->db->dbh->thread_id);
                $db->table('test_labels')->insert(['name' => 'Must not be saved']);
            });
            self::fail('Expected the adapter to stop before the write.');
        } catch (RuntimeException $exception) {
            self::assertStringContainsString('could not be confirmed', $exception->getMessage());
            self::assertSame('0', (string) $peer->query('SELECT COUNT(*) FROM wpet_test_labels')->fetch_row()[0]);
        } finally {
            $peer->close();
        }
    }

    public function testNamedAndNonZeroKeyFetchModesWorkForSelects(): void
    {
        foreach ([['mode' => PDO::FETCH_NUM], [1 => PDO::FETCH_NUM]] as $mode) {
            self::assertSame([['value']], $this->db->select("SELECT 'value' AS label", [], true, $mode));
        }
        self::assertSame([['value']], $this->db->query()->selectRaw("'value' AS label")->fetchUsing(mode: PDO::FETCH_NUM)->get()->all());
    }

    public function testWritesTrackWhetherRecordsWereModified(): void
    {
        $db = $this->db;
        $db->forgetRecordModificationState();
        $db->table('test_labels')->insert(['name' => 'Saved']);
        self::assertTrue($db->hasModifiedRecords());
        self::assertSame(['Saved'], $db->db->get_col('SELECT name FROM wpet_test_labels'));
        $db->forgetRecordModificationState();
        self::assertSame(0, $db->table('test_labels')->where('name', 'Absent')->delete());
        self::assertFalse($db->hasModifiedRecords());
    }

    public function testFailurePreservesWordPressErrorAndOriginalQuery(): void
    {
        $wpdb = $this->db->db;
        $this->db->table('eloquent_test_records')->insert(['name' => 'duplicate']);
        $this->db->beginTransaction();
        try {
            foreach ([
                'SELECT * FROM wpet_table_that_is_missing' => 1146,
                "INSERT INTO wpet_eloquent_test_records (name) VALUES ('duplicate')" => 1062,
            ] as $sql => $code) {
                try {
                    $this->db->statement($sql);
                    self::fail('Expected the query to fail.');
                } catch (QueryException $exception) {
                    self::assertSame($code, $exception->getPrevious()->getCode());
                    self::assertSame($wpdb->last_error, $exception->getPrevious()->getMessage());
                    self::assertSame($sql, $wpdb->last_query);
                    self::assertSame([], $wpdb->last_result);
                    self::assertSame(0, $wpdb->num_rows);
                }
            }
        } finally {
            $this->db->rollBack();
        }
    }

    public function testConnectionChangesCannotDiscardAnOpenWordPressTransaction(): void
    {
        DB::beginTransaction();
        DB::table('test_labels')->insert(['name' => 'Pending']);
        foreach ([static fn () => DB::disconnect(), static fn () => DB::setPdo(null)] as $changeConnection) {
            try {
                $changeConnection();
                self::fail('Changing the connection during a transaction should fail.');
            } catch (\LogicException) {
                self::assertSame(1, DB::transactionLevel());
            }
        }
        DB::rollBack();
        DB::disconnect();
        DB::transaction(static fn () => DB::table('test_labels')->insert(['name' => 'Next']));
        self::assertSame(['Next'], DB::table('test_labels')->pluck('name')->all());
    }

    public function testInsertIdsAliasesUpdatesAndDeletes(): void
    {
        $id = $this->db->table('eloquent_test_records')->insertGetId(['name' => 'First']);
        self::assertGreaterThan(0, $id);
        self::assertSame($id, $this->db->lastInsertId(null));
        self::assertSame('First', $this->db->table('eloquent_test_records', 'r')->where('r.id', $id)->value('r.name'));
        self::assertSame(1, $this->db->table('eloquent_test_records')->where('id', $id)->update(['name' => 'Changed']));
        self::assertSame(0, $this->db->table('eloquent_test_records')->where('id', -1)->update(['name' => 'Missing']));
        self::assertSame(1, $this->db->table('eloquent_test_records')->where('id', $id)->delete());
        self::assertNull($this->db->table('eloquent_test_records')->find($id));
    }

    public function testWordPressDatabaseWrapperCanRunQueries(): void
    {
        global $wpdb;
        $original = $wpdb;
        try {
            $wpdb = $this->withoutMySqliHandle($original);

            $connection = new Database();
            self::assertSame($wpdb, $connection->db);
            self::assertSame('wrapper', $connection->scalar('SELECT ?', ['wrapper']));
            $connection->beginTransaction();
            try {
                $connection->select("SELECT 'wrapper row' AS value");
                self::assertSame('wrapper row', $original->get_var());
                $sql = 'SELECT * FROM wpet_table_that_is_missing';
                try {
                    $connection->select($sql);
                    self::fail('Expected the missing table error.');
                } catch (QueryException $failure) {
                    self::assertSame($sql, $original->last_query);
                    self::assertSame($failure->getPrevious()->getMessage(), $original->last_error);
                }
                try {
                    $connection->commit();
                    self::fail('Expected the unclassified database error to prevent a commit.');
                } catch (QueryException $error) {
                    self::assertSame($failure, $error);
                }
            } finally {
                $connection->rollBack();
            }
        } finally {
            $wpdb = $original;
        }
    }

    private function withoutMySqliHandle(\wpdb $wpdb): object
    {
        return new class($wpdb) {
            public function __construct(private \wpdb $wrapped) {}

            public function __get(string $property) {
                return $property === 'dbh' ? null : $this->wrapped->$property;
            }

            public function __call(string $method, array $arguments) {
                return $this->wrapped->$method(...$arguments);
            }
        };
    }

    public function testSparsePositionalBindingsAndBinaryStringsRoundTrip(): void
    {
        $bytes = "\x00\xFF'\\%?";
        $bindings = array_filter([null, 'Binary row', $bytes]);
        $this->db->insert('INSERT INTO wpet_eloquent_test_records (name, binary_value) VALUES (?, ?)', $bindings);
        self::assertSame($bytes, $this->db->scalar('SELECT binary_value FROM wpet_eloquent_test_records WHERE binary_value = ?', [4 => $bytes]));
    }

    public function testBindingsPreserveQuotesPercentQuestionMarksNullsAndDates(): void
    {
        $text = "O'Reilly 50% \\ path ? 雪";
        $date = new DateTimeImmutable('2026-10-13 10:30:00');
        $id = $this->db->table('eloquent_test_records')->insertGetId([
            'name' => $text, 'enabled' => true, 'last_seen' => $date, 'metadata' => null,
        ]);
        $row = $this->db->table('eloquent_test_records')->find($id);
        self::assertSame($text, $row->name);
        self::assertSame(1, (int) $row->enabled);
        self::assertSame('2026-10-13 10:30:00', $row->last_seen);
        self::assertNull($row->metadata);
        self::assertSame($text, $this->db->scalar("SELECT ? AS value WHERE '?' = '?'", [$text]));
        self::assertSame('2026', $this->db->scalar("SELECT DATE_FORMAT(?, '%Y')", [$date]));
        self::assertSame(1, $this->db->table('eloquent_test_records')->where('name', 'like', '%50%')->count());
        self::assertStringContainsString('50%', $this->db->table('eloquent_test_records')->where('name', $text)->toRawSql());
    }

    public function testBinaryStreamBindingUsesTheRemainingBytes(): void
    {
        $bytes = "\0\xFFpayload";
        $stream = fopen('php://memory', 'w+b');
        try {
            fwrite($stream, 'skip' . $bytes);
            fseek($stream, 4);
            $this->db->table('eloquent_test_records')->insert(['name' => 'Stream', 'binary_value' => $stream]);
            self::assertSame($bytes, $this->db->table('eloquent_test_records')->value('binary_value'));
        } finally {
            fclose($stream);
        }
    }

    public function testCursorReturnsNullWithoutRunningTheQuery(): void
    {
        $queries = $this->db->db->num_queries;
        self::assertNull(DB::cursor('SELECT 1'));
        self::assertSame($queries, $this->db->db->num_queries);
    }

    public function testScalarAndFetchModes(): void
    {
        $this->db->table('eloquent_test_records')->insert([['name' => 'A'], ['name' => 'B']]);
        self::assertSame(2, (int) $this->db->scalar('SELECT COUNT(*) FROM wpet_eloquent_test_records'));
        self::assertSame([['value' => 'A']], $this->db->select('SELECT ? AS value', ['A'], true, [PDO::FETCH_ASSOC]));
        self::assertSame([['A']], $this->db->select('SELECT ? AS value', ['A'], true, [PDO::FETCH_NUM]));
    }

    public function testEmojiReadsUseWordPressCollationChecksForLegacyTablesAndJoins(): void
    {
        $db = $this->db;
        $emoji = '🌱';
        try {
            $db->statement('CREATE TEMPORARY TABLE wpet_read_legacy (id INT, name VARCHAR(30)) CHARACTER SET utf8mb3 COLLATE utf8mb3_general_ci');
            $db->statement('CREATE TEMPORARY TABLE wpet_read_modern (id INT, name VARCHAR(30)) CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci');
            $db->table('read_legacy')->insert(['id' => 1, 'name' => 'Seed']);
            $db->table('read_modern')->insert(['id' => 1, 'name' => $emoji]);

            $row = $db->selectOne('SELECT ? AS marker FROM wpet_read_legacy WHERE id = 1', [$emoji]);
            self::assertSame($emoji, $row->marker);
            $names = $db->table('read_legacy', 'legacy')
                ->join('wpet_read_modern AS modern', 'modern.id', '=', 'legacy.id')
                ->where('modern.name', $emoji)
                ->pluck('legacy.name');
            self::assertSame(['Seed'], $names->all());
        } finally {
            $db->statement('DROP TEMPORARY TABLE IF EXISTS wpet_read_legacy, wpet_read_modern');
        }
    }

    public function testEmptyReadsAndRawQueryCountsMatchWordPress(): void
    {
        self::assertNull($this->db->select(''));
        self::assertNull($this->db->selectOne('SELECT 1 WHERE 0'));
        self::assertSame([], $this->db->select('SELECT 1 WHERE 0'));
        self::assertSame([2], $this->db->bind_and_run('SELECT ? UNION ALL SELECT ?', [1, 2]));
    }

    public function testBindingsSkipQuotedNamesStringsAndComments(): void
    {
        $query = "/* customer's report ? */ SELECT ? AS `first?value`, \"?\" AS literal, -- '?'\n"
            . "? AS second # customer's last ?\n";
        $row = $this->db->selectOne($query, ['first', 'second']);
        self::assertSame('first', $row->{'first?value'});
        self::assertSame('?', $row->literal);
        self::assertSame('second', $row->second);
    }

    public function testBindingsInsideMySqlExecutableComments(): void
    {
        self::assertSame(3, (int) $this->db->scalar('SELECT 1 /*!80000 + ? */ /* ? */', [2]));
        $sql = "SELECT CONCAT('?', /*! ?, */ ?) /*!99999 + ? */";
        self::assertSame('?a*/b/*c!', $this->db->scalar($sql, ['a*/b/*c', '!', '*/']));
        self::assertSame('x*/y!', $this->db->scalar("SELECT CONCAT(/*!80000 'x*/y', */ ?)", ['!']));
    }

    public function testRawBindingsPreserveThePreviousCountAndRejectAmbiguousQuoting(): void
    {
        $db = $this->db;
        $db->table('test_labels')->insert([['name' => 'A'], ['name' => 'B']]);
        $db->select('SELECT SQL_CALC_FOUND_ROWS name FROM wpet_test_labels LIMIT 1');
        $queries = $db->db->num_queries;
        try {
            $db->selectOne("SELECT 'can\\'t', ? AS marker", ['page']);
            self::fail('Expected an error about the ambiguous placeholder.');
        } catch (\LogicException $exception) {
            self::assertStringContainsString('as a binding', $exception->getMessage());
        }
        self::assertSame($queries, $db->db->num_queries);
        $row = $db->selectOne("SELECT FOUND_ROWS() AS total, ? AS marker /* customer's C:\\'report */", ["can't"]);
        self::assertSame(2, (int) $row->total);
        self::assertSame("can't", $row->marker);
        self::assertSame($queries + 1, $db->db->num_queries);
    }

    public function testBindingsInsideMariaDbExecutableComments(): void
    {
        $sql = 'SELECT CONCAT(?, /*M! ?, */ ?) /* ordinary ? */';
        $expected = $this->db->isMaria() ? 'a/b*/c!' : 'a!';
        self::assertSame($expected, $this->db->scalar($sql, ['a', '/b*/c', '!']));
    }

    public function testNumericFetchRequiresAliasesForDuplicateColumnNames(): void
    {
        self::assertSame([['A', 'B']], $this->db->select(
            'SELECT ? AS left_id, ? AS right_id', ['A', 'B'], true, [PDO::FETCH_NUM]
        ));
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('unique alias');
        $this->db->select('SELECT ? AS id, ? AS id', ['A', 'B'], true, [PDO::FETCH_NUM]);
    }

    public function testQueryExceptionsKeepTheOriginalSqlAndBindings(): void
    {
        $sql = 'SELECT * FROM wpet_missing_table WHERE id = ?';

        try {
            $this->db->select($sql, [7]);
            self::fail('Expected a query exception.');
        } catch (QueryException $exception) {
            self::assertSame($sql, $exception->getSql());
            self::assertSame([7], $exception->getBindings());
            self::assertSame($this->db->getName(), $exception->getConnectionName());
        }
    }

    public function testDuplicateKeysUseIlluminateUniqueConstraintExceptions(): void
    {
        $this->db->table('eloquent_test_records')->insert(['name' => 'Duplicate']);
        $this->expectException(UniqueConstraintViolationException::class);
        $this->db->table('eloquent_test_records')->insert(['name' => 'Duplicate']);
    }

    public function testSuccessfulStatementsAndTransactionsReturnSuccess(): void
    {
        self::assertTrue($this->db->statement('INSERT INTO wpet_eloquent_test_records (name) VALUES (?)', ['Statement']));
        self::assertSame('saved', $this->db->transaction(Closure::fromCallable([$this, 'insertInTransaction'])));
        self::assertSame(0, $this->db->transactionLevel());
        self::assertSame(0, $this->db->transactionCount);
        self::assertSame(2, $this->db->table('eloquent_test_records')->count());
    }

    public function testDuplicateRecoveryWithTranslatedMySqlErrors(): void
    {
        $original = $this->db->scalar('SELECT @@SESSION.lc_messages');
        $this->db->statement("SET SESSION lc_messages = 'fr_FR'");
        try {
            $record = TestRecord::create(['name' => 'Unique']);
            $existing = TestRecord::query()->createOrFirst(['name' => 'Unique']);
            self::assertSame($record->getKey(), $existing->getKey());
        } finally {
            $this->db->statement('SET SESSION lc_messages = ?', [$original]);
        }
    }

    #[TestWith(['query'])]
    #[TestWith(['log_query_custom_data'])]
    public function testInterruptedWordPressStartLeavesSubsequentWritesInAutocommit(string $hook): void
    {
        $interrupt = static function ($value, ?string $loggedSql = null) {
            if (($loggedSql ?? $value) === 'START TRANSACTION') {
                throw new RuntimeException('Interrupted START');
            }
            return $value;
        };
        add_filter($hook, $interrupt, 10, 2);
        try {
            $this->db->transaction(static fn () => self::fail('The interrupted transaction must not start its work.'));
            self::fail('Expected the WordPress hook to interrupt START.');
        } catch (RuntimeException $exception) {
            self::assertSame('Interrupted START', $exception->getMessage());
        } finally {
            remove_filter($hook, $interrupt);
        }
        self::assertSame(0, $this->db->transactionLevel());
        $this->db->table('test_labels')->insert(['name' => 'Outside']);
        $peer = $this->secondMySqlConnection();
        try {
            self::assertSame(['Outside'], $peer->query('SELECT name FROM wpet_test_labels')->fetch_row());
        } finally {
            $peer->close();
        }
    }

    #[TestWith(['query', false])]
    #[TestWith(['log_query_custom_data', true])]
    public function testInterruptedWordPressCommitNeverRepeatsTheWrite(string $hook, bool $saved): void
    {
        $interrupt = static function ($value, ?string $loggedSql = null) {
            if (($loggedSql ?? $value) === 'COMMIT') {
                throw new RuntimeException('Deadlock found when trying to get lock');
            }
            return $value;
        };
        $attempts = 0;
        add_filter($hook, $interrupt, 10, 2);
        try {
            $this->db->transaction(static function (Database $db) use (&$attempts) {
                $attempts++;
                $db->table('test_labels')->insert(['name' => 'First']);
            }, 2);
            self::fail('Expected the WordPress hook to interrupt COMMIT.');
        } catch (RuntimeException $exception) {
            self::assertStringContainsString('Some writes may have been saved', $exception->getMessage());
            self::assertSame('Deadlock found when trying to get lock', $exception->getPrevious()?->getMessage());
        } finally {
            remove_filter($hook, $interrupt);
        }
        self::assertSame(1, $attempts);
        self::assertSame(0, $this->db->transactionLevel());
        $peer = $this->secondMySqlConnection();
        try {
            self::assertSame($saved ? ['First'] : null, $peer->query('SELECT name FROM wpet_test_labels')->fetch_row());
        } finally {
            $peer->close();
        }
    }

    #[TestWith(['SELECT name FROM wpet_test_labels', 'Original'])]
    #[TestWith(["UPDATE wpet_test_labels SET name = 'Replayed' WHERE id = 1", 'Replayed'])]
    public function testReconnectDuringAnOrdinaryQueryBlocksLaterWork(string $sql, string $visibleName): void
    {
        $this->db->table('test_labels')->insert(['name' => 'Original']);
        $peer = $this->secondMySqlConnection();
        $id = (int) $this->db->scalar('SELECT CONNECTION_ID()');
        self::assertNotSame($peer->thread_id, $id);
        $interrupt = static function (string $query) use ($sql, $peer, $id): string {
            if ($query === $sql) {
                $peer->query("KILL CONNECTION $id");
            }
            return $query;
        };
        $attempts = 0;
        add_filter('query', $interrupt);
        try {
            try {
                $this->db->transaction(static function (Database $db) use ($sql, &$attempts) {
                    $attempts++;
                    $db->table('test_labels')->insert(['name' => 'Pending']);
                    try {
                        $db->transaction(static fn (Database $inner) => $inner->statement($sql));
                        self::fail('Expected the reconnected query to interrupt the nested transaction.');
                    } catch (RuntimeException $failure) {
                        self::assertStringContainsString('Some writes may have been saved', $failure->getMessage());
                    }
                    try {
                        $db->table('test_labels')->insert(['name' => 'Fallback']);
                        self::fail('Expected the failed outer transaction to reject the fallback write.');
                    } catch (RuntimeException $exception) {
                        self::assertSame($failure, $exception);
                    }
                }, 2);
                self::fail('Expected the failed outer transaction to throw.');
            } catch (RuntimeException $exception) {
                self::assertStringContainsString('Some writes may have been saved', $exception->getMessage());
            }
            self::assertSame([[$visibleName]], $peer->query('SELECT name FROM wpet_test_labels ORDER BY id')->fetch_all());
        } finally {
            remove_filter('query', $interrupt);
            $peer->close();
        }
        self::assertSame(1, $attempts);
        self::assertSame(0, $this->db->transactionLevel());
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testManualTransactionRejectsWritesAfterAnOrdinaryQueryLosesItsConnection(bool $nested): void
    {
        $this->db->beginTransaction();
        $write = static function (Database $db) {
            $db->table('test_labels')->insert(['name' => 'Pending']);
            self::assertTrue($db->db->close());
            self::assertTrue($db->db->db_connect(false));
            $db->table('test_labels')->insert(['name' => 'Replacement']);
        };
        try {
            $nested ? $this->db->transaction($write) : $write($this->db);
            self::fail('Expected the query on a replacement connection to fail.');
        } catch (RuntimeException $failure) {
            self::assertStringContainsString('Some writes may have been saved', $failure->getMessage());
        }
        try {
            $this->db->table('test_labels')->insert(['name' => 'Fallback']);
            self::fail('A failed manual transaction must reject later writes.');
        } catch (RuntimeException $exception) {
            self::assertSame($failure, $exception);
        }
        $this->db->rollBack();
        $this->db->table('test_labels')->insert(['name' => 'Next']);
        self::assertSame(['Next'], $this->db->table('test_labels')->pluck('name')->all());
    }

    public function testReconnectedTransactionReportsUncertainWritesWithoutRetry(): void
    {
        $attempts = 0;
        try {
            $this->db->transaction(function (Database $connection) use (&$attempts) {
                $attempts++;
                $connection->table('eloquent_test_records')->insert(['name' => 'Original session']);

                // Replace only this disposable site's session, then write on the new one.
                self::assertTrue($connection->db->close());
                self::assertTrue($connection->db->db_connect(false));
                $connection->db->insert('wpet_eloquent_test_records', ['name' => 'Replacement session']);
            }, 2);
            self::fail('Expected a transaction with an uncertain outcome.');
        } catch (RuntimeException $exception) {
            self::assertStringContainsString('Some writes may have been saved', $exception->getMessage());
        }
        self::assertSame(1, $attempts);
        self::assertSame(0, $this->db->transactionLevel());
        self::assertSame(['Replacement session'], $this->db->table('eloquent_test_records')->pluck('name')->all());
        self::assertSame('saved', $this->db->transaction(Closure::fromCallable([$this, 'insertInTransaction'])));
    }

    public function testReconnectDuringStartRollsBackBeforeTheCallback(): void
    {
        $wpdb = $this->db->db;
        $callbackRan = false;
        $reconnect = static function (string $sql) use ($wpdb): string {
            if ($sql === 'START TRANSACTION') {
                self::assertTrue($wpdb->close());
                self::assertTrue($wpdb->db_connect(false));
            }
            return $sql;
        };
        add_filter('query', $reconnect);
        try {
            $this->db->transaction(static function () use (&$callbackRan) {
                $callbackRan = true;
            });
            self::fail('Expected the interrupted transaction start to throw.');
        } catch (RuntimeException $exception) {
            self::assertStringContainsString('starting a transaction', $exception->getMessage());
        } finally {
            remove_filter('query', $reconnect);
        }
        self::assertFalse($callbackRan);
        self::assertSame(0, $this->db->transactionLevel());
        // An ordinary insert must already be committed when this ROLLBACK arrives.
        $this->db->table('test_labels')->insert(['name' => 'Autocommit']);
        $wpdb->query('ROLLBACK');
        self::assertSame('Autocommit', $this->db->table('test_labels')->value('name'));
    }

    public function testReconnectAfterCommitReportsUncertainOutcome(): void
    {
        $wpdb = $this->db->db;
        $commitSent = false;
        $reconnect = static function (string $sql) use ($wpdb, &$commitSent): string {
            if ($sql === 'COMMIT') {
                $commitSent = true;
            } elseif ($commitSent && $sql === 'SELECT CONNECTION_ID()') {
                $commitSent = false;
                self::assertTrue($wpdb->close());
                self::assertTrue($wpdb->db_connect(false));
            }
            return $sql;
        };
        add_filter('query', $reconnect);
        try {
            $this->db->beginTransaction();
            $this->db->table('test_labels')->insert(['name' => 'Saved']);
            try {
                $this->db->commit();
                self::fail('Expected the unconfirmed commit to throw.');
            } catch (RuntimeException $exception) {
                self::assertStringContainsString('Some writes may have been saved', $exception->getMessage());
            }
            self::assertSame(0, $this->db->transactionLevel());
            self::assertSame('Saved', $this->db->table('test_labels')->value('name'));

            $this->db->beginTransaction();
            $this->db->rollBack();
        } finally {
            remove_filter('query', $reconnect);
        }
    }

    public function testQueryBudgetCannotPreventRollback(): void
    {
        $connection = new Database();
        $exhausted = false;
        $connection->beforeExecuting(static function () use (&$exhausted) {
            if ($exhausted) {
                throw new RuntimeException('Query budget exhausted');
            }
        });
        try {
            $connection->transaction(static function (Database $db) use (&$exhausted) {
                $db->table('test_labels')->insert(['name' => 'Pending']);
                $exhausted = true;
                $db->select('SELECT 1');
            });
            self::fail('Expected the query budget error.');
        } catch (RuntimeException $exception) {
            self::assertSame('Query budget exhausted', $exception->getMessage());
            self::assertSame(0, $connection->transactionLevel());
            self::assertSame('0', (string) $connection->db->get_var('SELECT COUNT(*) FROM wpet_test_labels'));
        } finally {
            $exhausted = false;
            $connection->rollBack(0);
        }
    }

    public function testInterruptedConnectionCheckDoesNotLeavePendingWrites(): void
    {
        $this->db->beginTransaction();
        $this->db->table('test_labels')->insert(['name' => 'Pending']);
        $interrupt = static fn (string $sql): string => $sql === 'SELECT CONNECTION_ID()'
            ? "SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Lookup interrupted'"
            : $sql;
        add_filter('query', $interrupt);
        try {
            $this->db->commit();
            self::fail('Expected the interrupted lookup to fail.');
        } catch (RuntimeException $exception) {
            self::assertStringContainsString('could not be confirmed', $exception->getMessage());
        } finally {
            remove_filter('query', $interrupt);
        }
        $this->db->transaction(fn (Database $db) => $db->table('test_labels')->insert(['name' => 'Next']));
        self::assertSame(['Next'], $this->db->table('test_labels')->pluck('name')->all());
    }

    public function testUnconfirmedRollbackBlocksReuseUntilCleanupSucceeds(): void
    {
        $this->db->beginTransaction();
        $this->db->table('test_labels')->insert(['name' => 'Pending']);
        $interrupt = static fn (string $sql): string => in_array($sql, ['SELECT CONNECTION_ID()', 'ROLLBACK'], true)
            ? "SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Interrupted'"
            : $sql;
        add_filter('query', $interrupt);
        try {
            $this->db->commit();
            self::fail('Expected rollback to report the interruption.');
        } catch (QueryException $exception) {
            self::assertSame('ROLLBACK', $exception->getSql());
        } finally {
            remove_filter('query', $interrupt);
        }
        try {
            $this->db->table('test_labels')->insert(['name' => 'Too early']);
            self::fail('An unconfirmed rollback must block the next write.');
        } catch (RuntimeException $exception) {
            self::assertStringContainsString('could not be confirmed', $exception->getMessage());
        }
        $this->db->rollBack();
        self::assertSame(0, $this->db->transactionLevel());
        self::assertSame(0, $this->db->table('test_labels')->count());
    }

    private function secondMySqlConnection(): \mysqli
    {
        [$host, $port, $socket, $ipv6] = $this->db->db->parse_db_host(DB_HOST);
        return new \mysqli($ipv6 ? "[$host]" : $host, DB_USER, DB_PASSWORD, DB_NAME, $port, $socket);
    }

    public function testCaughtNestedConnectionFailureCannotTurnIntoASuccessfulSave(): void
    {
        $interrupt = static fn (string $sql): string => $sql === 'SELECT CONNECTION_ID()'
            ? "SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Lookup interrupted'"
            : $sql;
        $writeError = null;
        $saveError = null;
        try {
            $this->db->transaction(static function (Database $db) use ($interrupt, &$writeError) {
                $db->table('test_labels')->insert(['name' => 'Original']);
                add_filter('query', $interrupt);
                try {
                    $db->transaction(static fn () => self::fail('Nested work should not start.'));
                } catch (RuntimeException $exception) {
                    self::assertStringContainsString('could not be confirmed', $exception->getMessage());
                } finally {
                    remove_filter('query', $interrupt);
                }
                try {
                    $db->table('test_labels')->insert(['name' => 'Fallback']);
                } catch (RuntimeException $exception) {
                    $writeError = $exception;
                }
                return 'saved';
            });
        } catch (RuntimeException $exception) {
            $saveError = $exception;
        }
        self::assertInstanceOf(RuntimeException::class, $saveError);
        self::assertSame($saveError, $writeError);
        $this->db->transaction(fn (Database $db) => $db->table('test_labels')->insert(['name' => 'Next']));
        self::assertSame(['Next'], $this->db->table('test_labels')->pluck('name')->all());
    }

    public function testRejectedRollbackBlocksTheNextSaveUntilCleanup(): void
    {
        $this->db->beginTransaction();
        $this->db->table('test_labels')->insert(['name' => 'Pending']);
        $reject = static fn (string $sql): string => $sql === 'ROLLBACK' ? '' : $sql;
        add_filter('query', $reject);
        try {
            $this->db->rollBack();
            self::fail('Expected WordPress to reject ROLLBACK.');
        } catch (QueryException $exception) {
            self::assertSame('ROLLBACK', $exception->getSql());
        } finally {
            remove_filter('query', $reject);
        }
        try {
            $this->db->transaction(fn (Database $db) => $db->table('test_labels')->insert(['name' => 'Too early']));
            self::fail('A new save succeeded while rollback was outstanding.');
        } catch (QueryException $exception) {
            self::assertSame('ROLLBACK', $exception->getSql());
        } finally {
            $this->db->rollBack(0);
        }
        $this->db->transaction(fn (Database $db) => $db->table('test_labels')->insert(['name' => 'Next']));
        self::assertSame(['Next'], $this->db->table('test_labels')->pluck('name')->all());
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testCaughtNestedLockTimeoutPreservesOnlyWorkThatCanCommit(bool $strict): void
    {
        $db = $this->db;
        $db->table('test_labels')->insert(['name' => 'Locked']);
        $settings = $db->selectOne('SELECT @@GLOBAL.innodb_rollback_on_timeout AS full_rollback, @@SESSION.innodb_lock_wait_timeout AS wait_time');
        $fullRollback = (bool) $settings->full_rollback;
        $peer = $this->secondMySqlConnection();
        $saveError = null;
        $previousReporting = (new \mysqli_driver())->report_mode;
        try {
            mysqli_report($strict ? MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT : MYSQLI_REPORT_OFF);
            $db->statement('SET SESSION innodb_lock_wait_timeout = 1');
            $peer->begin_transaction();
            $peer->query("UPDATE wpet_test_labels SET name = 'Peer' WHERE id = 1");
            try {
                $db->transaction(static function (Database $outer) use ($fullRollback) {
                    $outer->table('test_labels')->insert(['name' => 'Outer']);
                    try {
                        $outer->transaction(static function (Database $inner) use ($fullRollback) {
                            $inner->table('test_labels')->insert(['name' => 'Partial inner']);
                            try {
                                $inner->table('test_labels')->where('id', 1)->update(['name' => 'Timed out']);
                            } catch (QueryException $exception) {
                                if (!$fullRollback) {
                                    throw $exception;
                                }
                                // A plugin may catch the timeout and return normally.
                                self::assertSame(1205, (int) $exception->getCode());
                            }
                        });
                        self::fail('Expected a lock timeout.');
                    } catch (\PDOException $exception) {
                        self::assertSame(1205, (int) $exception->getCode());
                    }
                    $outer->table('test_labels')->insert(['name' => 'Fallback']);
                });
            } catch (\PDOException $exception) {
                $saveError = $exception;
            }
        } finally {
            mysqli_report($previousReporting);
            $peer->close();
            $db->statement('SET SESSION innodb_lock_wait_timeout = ?', [(int) $settings->wait_time]);
        }
        if ($fullRollback) {
            self::assertInstanceOf(QueryException::class, $saveError);
            $expected = ['Locked'];
        } else {
            self::assertNull($saveError);
            $expected = ['Locked', 'Outer', 'Fallback'];
        }
        self::assertSame(0, $db->transactionLevel());
        self::assertSame($expected, $db->table('test_labels')->orderBy('id')->pluck('name')->all());
    }

    public function testCaughtServerDeadlockCannotSaveMoreWrites(): void
    {
        $this->db->table('test_labels')->insert([['name' => 'A'], ['name' => 'B']]);
        $peer = $this->secondMySqlConnection();
        $writeError = null;
        $commitError = null;
        try {
            $peer->begin_transaction();
            // Give this transaction more changes so InnoDB selects the adapter as the victim.
            $peer->query("INSERT INTO wpet_test_labels (name) VALUES ('C'), ('D'), ('E'), ('F')");
            $peer->query("UPDATE wpet_test_labels SET name = 'Peer' WHERE id = 2");
            try {
                $this->db->transaction(static function (Database $db) use ($peer, &$writeError) {
                    $db->table('test_labels')->where('id', 1)->update(['name' => 'Adapter']);
                    $db->beginTransaction();
                    $peer->query("UPDATE wpet_test_labels SET name = 'Peer' WHERE id = 1", MYSQLI_ASYNC);
                    try {
                        $db->table('test_labels')->where('id', 2)->update(['name' => 'Blocked']);
                        self::fail('Expected InnoDB to abort the adapter transaction.');
                    } catch (QueryException $exception) {
                        self::assertSame(1213, $exception->errorInfo[1]);
                        $db->rollBack();
                    }
                    try {
                        $db->table('test_labels')->insert(['name' => 'After deadlock']);
                    } catch (QueryException $exception) {
                        $writeError = $exception;
                    }
                });
            } catch (QueryException $exception) {
                $commitError = $exception;
            }
            self::assertTrue($peer->reap_async_query());
        } finally {
            $peer->close();
        }
        self::assertInstanceOf(QueryException::class, $writeError);
        self::assertSame($writeError, $commitError);
        self::assertSame(0, $this->db->transactionLevel());
        self::assertSame(['A', 'B'], $this->db->table('test_labels')->orderBy('id')->pluck('name')->all());
    }

    #[TestWith(['COMMIT'])]
    #[TestWith(['SAVEPOINT trans2'])]
    public function testTransactionStopsAfterADeadlockCaughtByItsCallback(string $command): void
    {
        $db = new Database();
        $db->table('test_labels')->insert([['name' => 'A'], ['name' => 'B']]);
        $peer = $this->secondMySqlConnection();
        $deadlock = null;
        try {
            $peer->begin_transaction();
            // Give the peer more changed rows so InnoDB rolls back the adapter.
            $peer->query("INSERT INTO wpet_test_labels (name) VALUES ('C'), ('D'), ('E'), ('F')");
            $peer->query("UPDATE wpet_test_labels SET name = 'Peer' WHERE id = 2");
            $db->beforeExecuting(static function (string $sql) use ($db, $peer, $command, &$deadlock) {
                if ($sql === $command && $deadlock === null) {
                    $peer->query("UPDATE wpet_test_labels SET name = 'Peer' WHERE id = 1", MYSQLI_ASYNC);
                    try {
                        $db->table('test_labels')->where('id', 2)->update(['name' => 'Blocked']);
                    } catch (QueryException $error) {
                        $deadlock = $error;
                    }
                }
            });
            try {
                $db->transaction(static function (Database $db) use ($command) {
                    $db->table('test_labels')->where('id', 1)->update(['name' => 'Pending']);
                    if ($command === 'SAVEPOINT trans2') {
                        $db->transaction(static function (Database $db) {
                            $db->db->insert('wpet_test_labels', ['name' => 'Unexpected nested write']);
                        });
                    }
                });
                self::fail('The transaction reported success after InnoDB rolled it back.');
            } catch (QueryException $error) {
                self::assertSame(1213, $error->errorInfo[1]);
                self::assertSame($deadlock, $error);
            }
            self::assertTrue($peer->reap_async_query());
        } finally {
            $peer->close();
        }
        self::assertSame(0, $db->transactionLevel());
        $db->transaction(static fn (Database $db) => $db->table('test_labels')->insert(['name' => 'Next']));
        self::assertSame(['A', 'B', 'Next'], $db->table('test_labels')->orderBy('id')->pluck('name')->all());
    }

    public function insertInTransaction(Database $connection): string
    {
        self::assertSame($this->db, $connection);
        self::assertSame(1, $connection->transactionLevel());
        $connection->table('eloquent_test_records')->insert(['name' => 'Transaction']);

        return 'saved';
    }

    public function testTypeErrorsRollBackWordPressAndEloquentWrites(): void
    {
        try {
            $this->db->transaction(Closure::fromCallable([$this, 'writeThenFail']));
            self::fail('Expected a type error.');
        } catch (TypeError $exception) {
            self::assertSame('Test rollback', $exception->getMessage());
        }

        self::assertSame(0, $this->db->transactionLevel());
        self::assertSame(0, $this->db->table('eloquent_test_records')->count());
    }

    public function writeThenFail(Database $connection): never
    {
        $connection->table('eloquent_test_records')->insert(['name' => 'Eloquent']);
        $connection->db->insert('wpet_eloquent_test_records', ['name' => 'WordPress']);
        throw new TypeError('Test rollback');
    }

    public function testNestedRollbackPreservesTheOuterTransaction(): void
    {
        $this->db->beginTransaction();
        $this->db->table('eloquent_test_records')->insert(['name' => 'Outer']);
        $this->db->beginTransaction();
        $this->db->table('eloquent_test_records')->insert(['name' => 'Inner']);
        self::assertSame(2, $this->db->transactionLevel());
        $this->db->rollBack();
        self::assertSame(1, $this->db->transactionLevel());
        self::assertSame(['Outer'], $this->db->table('eloquent_test_records')->pluck('name')->all());
        $this->db->commit();
        self::assertSame(0, $this->db->transactionLevel());
        self::assertSame(1, $this->db->table('eloquent_test_records')->count());
    }

    public function testOuterRollbackAlsoUndoesCommittedNestedWork(): void
    {
        $this->db->beginTransaction();
        $this->db->transaction(Closure::fromCallable([$this, 'insertNestedRecord']));
        self::assertSame(1, $this->db->transactionLevel());
        $this->db->rollBack();
        self::assertSame(0, $this->db->table('eloquent_test_records')->count());
    }

    public function insertNestedRecord(Database $connection): void
    {
        $connection->table('eloquent_test_records')->insert(['name' => 'Nested']);
    }

    public function testPretendLeavesTheCallbackUnexecutedAsInVersionThree(): void
    {
        self::assertNull(DB::pretend(static fn () => self::fail('The dry run executed its callback.')));
    }

    public function testWordPressLogsTheQueryAndIlluminateDoesNot(): void
    {
        $connection = new Database();
        $events = $this->createMock(Dispatcher::class);
        $events->expects(self::never())->method('dispatch');
        $connection->setEventDispatcher($events);
        $connection->enableQueryLog();

        $sql = 'SELECT 123 AS wp_eloquent_log_test';
        self::assertSame(123, (int) $connection->scalar($sql));
        self::assertSame($sql, end($connection->db->queries)[0]);
        self::assertSame([], $connection->getQueryLog());
    }

    public function testDirectWordPressInsertPreservesTheEloquentInsertId(): void
    {
        $id = $this->db->table('eloquent_test_records')->insertGetId(['name' => 'Original']);
        self::assertSame(1, $id);
        $this->db->db->insert('wpet_test_labels', ['id' => 11, 'name' => 'WordPress']);
        self::assertSame($id, $this->db->getLastInsertId());
        self::assertSame(11, $this->db->lastInsertId(null));
    }
}
