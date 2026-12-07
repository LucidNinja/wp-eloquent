<?php
namespace WeDevs\ORM\Eloquent\Facades;

use Illuminate\Support\Facades\Facade;
use WeDevs\ORM\Eloquent\Database;

/**
 * @see Database
 * @see \Illuminate\Database\Connection
 */
class DB extends Facade
{
    /**
     * Get the registered name of the component.
     *
     * @return string
     */
    protected static function getFacadeAccessor()
    {
        return Database::class;
    }

    public static function getFacadeRoot()
    {
        if (static::getFacadeAccessor() !== Database::class) {
            return parent::getFacadeRoot();
        }

        // An unrelated Laravel container could otherwise construct a second adapter.
        $app = static::getFacadeApplication();
        if ($app && !$app->bound(Database::class)) {
            return Database::instance();
        }

        return parent::getFacadeRoot() ?? Database::instance();
    }
}
