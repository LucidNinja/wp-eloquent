<?php
namespace WeDevs\ORM\Tests;

use Carbon\CarbonImmutable;
use PDO;
use WeDevs\ORM\Eloquent\Database;
use WeDevs\ORM\Eloquent\Resolver;
use WeDevs\ORM\Tests\Fixtures\TestLabel;
use WeDevs\ORM\Tests\Fixtures\TestRecord;
use WeDevs\ORM\WP\Post;

class ModelTest extends IntegrationTestCase
{
    public function testUntypedModelOverridesStillWork(): void
    {
        $model = new class extends TestRecord {
            public function getConnection() {
                return parent::getConnection();
            }

            protected function newBaseQueryBuilder() {
                return parent::newBaseQueryBuilder();
            }
        };

        self::assertSame($this->db, $model->newQuery()->getQuery()->getConnection());
    }

    public function testUntypedDatabaseOverridesStillWork(): void
    {
        $connection = new class extends Database {
            public $transactionCount = 0;
            public $sequence;

            public function table($table, $as = null) {
                return parent::table($table, $as);
            }

            public function select($query, $bindings = [], $useReadPdo = true, array $fetchUsing = []) {
                return parent::select($query, $bindings, $useReadPdo, $fetchUsing);
            }

            public function statement($query, $bindings = []) {
                return parent::statement($query, $bindings);
            }

            public function lastInsertId($args) {
                $this->sequence = $args;
                return parent::lastInsertId($args);
            }
        };

        self::assertSame('wpet_test_labels', $connection->table('test_labels')->from);
        self::assertSame([['name' => 'Example']], $connection->select('SELECT ? AS name', ['Example'], true, [PDO::FETCH_ASSOC]));
        $id = $connection->table('test_labels')->insertGetId(['name' => 'Example'], 'id');
        self::assertSame('id', $connection->sequence);
        self::assertSame($id, $connection->lastInsertId(args: null));
    }

    public function testModelSaveReloadCastsAndDelete(): void
    {
        $record = TestRecord::create([
            'name' => 'Model', 'enabled' => true,
            'last_seen' => '2026-10-13 10:30:00', 'metadata' => ['source' => 'test'],
        ]);
        self::assertGreaterThan(0, $record->id);
        $record->refresh();
        self::assertTrue($record->enabled);
        self::assertInstanceOf(CarbonImmutable::class, $record->last_seen);
        self::assertSame(['source' => 'test'], $record->metadata);
        $record->name = 'Updated';
        self::assertTrue($record->save());
        self::assertSame('Updated', $record->fresh()->name);
        self::assertTrue($record->delete());
        self::assertNull(TestRecord::find($record->id));
    }

    public function testInsertUsesTheSubclassStatementAndRawExecutionMethods(): void
    {
        $connection = new class extends Database {
            public $calls = [];

            public function statement($query, $bindings = []) {
                $this->calls[] = $query;
                return parent::statement($query, $bindings);
            }

            public function unprepared($sql) {
                $this->calls[] = $sql;
                return false;
            }
        };
        $sql = 'INSERT INTO wpet_test_labels (name) VALUES (?)';
        self::assertFalse($connection->insert($sql, ['example']));
        self::assertSame([$sql, "INSERT INTO wpet_test_labels (name) VALUES ('example')"], $connection->calls);
        self::assertSame(0, $connection->table('test_labels')->count());
    }

    public function testFirstOrCreateUpdateOrCreateAndDuplicateRecovery(): void
    {
        $record = TestRecord::firstOrCreate(['name' => 'Existing']);
        self::assertSame($record->id, TestRecord::firstOrCreate(['name' => 'Existing'])->id);
        // createOrFirst deliberately attempts the duplicate insert and then recovers.
        self::assertSame($record->id, TestRecord::createOrFirst(['name' => 'Existing'])->id);
        $updated = TestRecord::updateOrCreate(['name' => 'Existing'], ['enabled' => true]);
        self::assertTrue($updated->enabled);
        self::assertSame(1, TestRecord::count());
    }

    public function testDefaultCustomAndWordPressTableNames(): void
    {
        self::assertSame('wpet_test_labels', (new TestLabel())->getTable());
        self::assertSame('wpet_eloquent_test_records', (new TestRecord())->getTable());
        self::assertSame('wpet_posts', (new Post())->getTable());
        self::assertGreaterThan(0, Post::type('post')->status('publish')->count());
    }

    public function testCustomTableNamesSurviveHydrationAndExplicitOverrides(): void
    {
        $model = new class extends TestRecord {
            protected $table = 'wpet_records';
        };

        self::assertSame('wpet_records', $model->getTable());
        self::assertSame('wpet_records', $model->newFromBuilder([])->getTable());

        TestLabel::create(['name' => 'Override']);
        $model->setTable('wpet_test_labels');
        $loaded = $model->newQuery()->firstOrFail();
        self::assertSame('Override', $loaded->name);
        self::assertSame('wpet_test_labels', $loaded->getTable());

        $model->setTable('archive_records');
        self::assertSame('wpet_archive_records', $model->newFromBuilder([])->getTable());
    }

    public function testRelationshipsEagerLoadingPivotAndExistsQueries(): void
    {
        $record = TestRecord::create(['name' => 'Related']);
        $label = TestLabel::create(['name' => 'Label']);
        $record->labels()->attach($label->id);
        $beforeCount = $this->db->db->num_queries;
        $counted = TestRecord::withCount('labels')->findOrFail($record->id);
        self::assertSame($beforeCount + 1, $this->db->db->num_queries);
        self::assertSame(1, (int) $counted->labels_count);
        $loaded = TestRecord::with('labels')->findOrFail($record->id);
        self::assertSame('Label', $loaded->labels->first()->name);
        self::assertSame($record->id, (int) $loaded->labels->first()->pivot->record_id);
        self::assertSame(1, TestRecord::has('labels')->count());
        self::assertSame(0, TestRecord::doesntHave('labels')->count());
        $record->labels()->detach($label->id);
        self::assertSame(0, $record->labels()->count());
    }

    public function testPaginationAndUpsert(): void
    {
        TestRecord::insert([['name' => 'A'], ['name' => 'B'], ['name' => 'C']]);
        TestRecord::upsert([['name' => 'A', 'enabled' => true]], ['name'], ['enabled']);
        self::assertTrue(TestRecord::where('name', 'A')->firstOrFail()->enabled);
        $page = TestRecord::orderBy('id')->paginate(2, ['*'], 'page', 2);
        self::assertSame(3, $page->total());
        self::assertSame(2, $page->lastPage());
        self::assertSame('C', $page->items()[0]->name);
    }

    public function testResolverKeepsNamedModelsOnWordPress(): void
    {
        $resolver = new class extends Resolver {
            public function connection($name = null) {
                return parent::connection($name);
            }

            public function getDefaultConnection() {
                return parent::getDefaultConnection();
            }

            public function setDefaultConnection($name) {
                parent::setDefaultConnection($name);
            }
        };
        self::assertSame($this->db->getName(), $resolver->getDefaultConnection());
        $resolver->setDefaultConnection('wordpress');
        self::assertSame('wordpress', $resolver->getDefaultConnection());
        self::assertSame($this->db, $resolver->connection('wordpress'));
        self::assertSame($this->db, (new TestRecord())->setConnection('wordpress')->getConnection());
    }

    public function testCreatingAModelQueryPreservesTheConfiguredResolver(): void
    {
        $resolver = (new TestRecord())->getConnectionResolver();
        $originalName = $resolver->getDefaultConnection();
        try {
            $resolver->setDefaultConnection('wordpress');
            $query = Post::query();
            self::assertSame('wordpress', Post::getConnectionResolver()->getDefaultConnection());
            self::assertSame($resolver, Post::getConnectionResolver());
            self::assertSame($this->db, $query->getQuery()->getConnection());
        } finally {
            $resolver->setDefaultConnection($originalName);
        }
    }
}
