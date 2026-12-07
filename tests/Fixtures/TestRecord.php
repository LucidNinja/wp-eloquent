<?php
namespace WeDevs\ORM\Tests\Fixtures;

use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use WeDevs\ORM\Eloquent\Model;

class TestRecord extends Model
{
    protected $table = 'eloquent_test_records';
    protected $guarded = [];
    protected $casts = ['enabled' => 'boolean', 'last_seen' => 'immutable_datetime', 'metadata' => 'array'];
    public $timestamps = false;

    // Use the README's custom table example.
    public function getTable(): string
    {
        if (isset($this->table)) {
            $prefix = $this->getConnection()->db->prefix;
            return substr($this->table, 0, strlen($prefix)) === $prefix ? $this->table : $prefix . $this->table;
        }

        return parent::getTable();
    }

    public function labels(): BelongsToMany
    {
        return $this->belongsToMany(TestLabel::class, $this->getConnection()->db->prefix . 'eloquent_record_label', 'record_id', 'label_id');
    }
}
