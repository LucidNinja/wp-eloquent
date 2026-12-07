<?php
namespace WeDevs\ORM\Tests;

use PHPUnit\Framework\TestCase;
use WeDevs\ORM\Eloquent\Database;

abstract class IntegrationTestCase extends TestCase
{
    protected Database $db;

    protected function setUp(): void
    {
        $this->db = Database::instance();
        $prefix = $this->db->db->prefix;
        $this->db->unprepared("CREATE TABLE {$prefix}eloquent_test_records (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            name VARCHAR(200) NOT NULL UNIQUE,
            enabled TINYINT NOT NULL DEFAULT 0,
            last_seen DATETIME NULL,
            metadata JSON NULL,
            binary_value VARBINARY(64) NULL
        ) ENGINE=InnoDB");
        $this->db->unprepared("CREATE TABLE {$prefix}test_labels (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            name VARCHAR(200) NOT NULL
        ) ENGINE=InnoDB");
        $this->db->unprepared("CREATE TABLE {$prefix}eloquent_record_label (
            record_id BIGINT UNSIGNED NOT NULL,
            label_id BIGINT UNSIGNED NOT NULL,
            PRIMARY KEY (record_id, label_id)
        ) ENGINE=InnoDB");
    }

    protected function tearDown(): void
    {
        $this->db->rollBack(0);
        $prefix = $this->db->db->prefix;
        $this->db->unprepared("DROP TABLE {$prefix}eloquent_record_label, {$prefix}test_labels, {$prefix}eloquent_test_records");
    }
}
