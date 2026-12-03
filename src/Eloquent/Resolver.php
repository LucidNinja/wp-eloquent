<?php
namespace WeDevs\ORM\Eloquent;

use Illuminate\Database\ConnectionResolverInterface;

class Resolver implements ConnectionResolverInterface
{
    private string $defaultConnection = 'wp-eloquent-mysql2';

    /**
     * Every model uses the existing WordPress connection, including named models.
     *
     * @return Database
     */
    public function connection($name = null)
    {
        return Database::instance();
    }

    /** @return string */
    public function getDefaultConnection()
    {
        return $this->defaultConnection;
    }

    /** @return void */
    public function setDefaultConnection($name)
    {
        $this->defaultConnection = $name;
    }
}
