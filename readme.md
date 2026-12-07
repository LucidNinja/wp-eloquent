# Eloquent Wrapper for WordPress

This is a library package to use Laravel's [Eloquent ORM](https://laravel.com/docs/13.x/eloquent) with WordPress.


## Breaking Changes in 4.0

- 4.0 upgrades to Illuminate 13 and Carbon 3.
- If you override `Database` methods, add the new optional parameters: `array $fetchUsing = []` on `select()` and `cursor()`, `$sequence = null` on `insert()`, and `$toLevel = null` on `rollBack()`.
- Transaction commands now go directly to WordPress. An `unprepared()` override still handles ordinary statements and inserts.
- `insert()`, `statement()` and `unprepared()` now return `true` on success and throw `QueryException` on database errors.
- `getPdo()` and `getReadPdo()` throw `LogicException`. Use `insertGetId()` for your insert or `$db->lastInsertId(null)` for the connection’s latest ID.
- In raw SQL, replace double-quoted column names such as `SELECT "ID"` with `SELECT ID`. Use backticks when quoting is necessary.
- In raw SQL with bindings, pass text containing quotes as a binding or double the quote, as in `'can''t'`. The adapter rejects backslash-quoted SQL if MySQL settings would change which question marks are placeholders.
- For a `DB::raw()` expression, replace `(string) $expression` with `$expression->getValue($db->getQueryGrammar())`.
- For model date fields, replace `$dates` with a `datetime` cast in `$casts`.

## Package Installation

```sh
composer require 'lucidninja/wp-eloquent:^4.0'
```

# Usage Example

## Basic Usage

```php

$db = \WeDevs\ORM\Eloquent\Database::instance();

var_dump( $db->table('users')->find(1) );
var_dump( $db->select('SELECT * FROM wp_users WHERE id = ?', [1]) );
var_dump( $db->table('users')->where('user_login', 'john')->first() );

// OR with DB facade
use \WeDevs\ORM\Eloquent\Facades\DB;

var_dump( DB::table('users')->find(1) );
var_dump( DB::select('SELECT * FROM wp_users WHERE id = ?', [1]) );
var_dump( DB::table('users')->where('user_login', 'john')->first() );
```

## Creating Models For Custom Tables
You can use custom tables of the WordPress databases to create models:

```php
<?php
namespace Whatever;

use WeDevs\ORM\Eloquent\Model;

class CustomTableModel extends Model {

    /**
     * Name for table without prefix
     *
     * @var string
     */
    protected $table = 'table_name';

    /**
     * Columns that can be edited - IE not primary key or timestamps if being used
     */
    protected $fillable = [
        'city',
        'state',
        'country'
    ];

    /**
     * Disable created_at and update_at columns, unless you have those.
     */
    public $timestamps = false;

    /** Everything below this is best done in an abstract class that custom tables extend */

    /**
     * Set primary key as ID, because WordPress
     *
     * @var string
     */
    protected $primaryKey = 'ID';

    /**
     * Make ID guarded -- without this ID doesn't save.
     *
     * @var string
     */
    protected $guarded = [ 'ID' ];

    /**
     * Override parent method to make sure prefixing is correct.
     *
     * @return string
     */
    public function getTable()
    {
        // In this example, it's set, but this is better in an abstract class
        if ( isset( $this->table ) ){
            $prefix =  $this->getConnection()->db->prefix;
            
            return substr($this->table, 0, strlen($prefix)) === $prefix ? $this->table : $prefix . $this->table;
        }

        return parent::getTable();
    }

}
```

### Retrieving All Rows From A Table

```php
$users = $db->table('users')->get();

foreach ($users as $user) {
    var_dump($user->display_name);
}
```

Here `users` is the table name **without prefix**. The prefix will be applied automatically.


### Other Examples

 - [Queries](https://laravel.com/docs/13.x/queries)
 - [Eloquent ORM](https://laravel.com/docs/13.x/eloquent)

## Writing a Model

```php
use \WeDevs\ORM\Eloquent\Model as Model;

class Employee extends Model {

}

var_dump( Employee::all()->toArray() ); // gets all employees
var_dump( Employee::find(1) ); // find employee with ID 1
```
The class name `Employee` will be translated into `PREFIX_employees` table to run queries. But as usual, you can override the table name.

### In-built Models for WordPress

- Post
- Comment
- Post Meta
- User
- User Meta


```php
use WeDevs\ORM\WP\Post as Post;

var_dump( Post::all() ); //returns only posts with WordPress post_type "post"
```

#### Filter `Post` by `post_status` and `post_type`
```php
use WeDevs\ORM\WP\Post as Post;
var_dump(Post::type('page')->get()->toArray()); // get pages
var_dump(Post::status('publish')->get()->toArray()); // get posts with publish status
var_dump(Post::type('page')->status('publish')->get()->toArray()); // get pages with publish status
```

## How it Works

 - Eloquent is mainly used here as the query builder
 - [WPDB](http://codex.wordpress.org/Class_Reference/wpdb) is used to run queries built by Eloquent
 - Hence, we have the benfit to use plugins like `debug-bar` or `query-monitor` to get SQL query reporting.
 - It doesn't create any extra MySQL connection
 - If a custom WordPress database wrapper hides its MySQLi connection, the adapter checks for a disconnect when starting, committing or rolling back a transaction. Writes on a replacement connection may already have been saved.


## Local Tests

1. Set environment variables.

   ```sh
   export WP_ELOQUENT_WORDPRESS_PATH="$HOME/wp-eloquent-tests/wordpress"
   export WP_ELOQUENT_DB_NAME="wp_eloquent_test_local"
   ```

2. Install Composer packages, WordPress and run the tests.

   ```sh
   composer install
   wp core download --version=7.1.5 --skip-content --path="$WP_ELOQUENT_WORDPRESS_PATH"
   wp config create --path="$WP_ELOQUENT_WORDPRESS_PATH" \
     --dbname="$WP_ELOQUENT_DB_NAME" --dbuser=root --dbhost=127.0.0.1 \
     --dbprefix=wpet_ --skip-check --skip-salts
   wp db create --path="$WP_ELOQUENT_WORDPRESS_PATH"
   wp core install --path="$WP_ELOQUENT_WORDPRESS_PATH" \
     --url=http://wp-eloquent.test --title="Local tests" \
     --admin_user=test --admin_password=local-tests-only --admin_email=test@example.test --skip-email
   composer test
   ```

## Minimum Requirement
 - PHP 8.3+
 - PDO PHP extension
 - WordPress 6.4+

## Author
[Tareq Hasan](https://tareq.co)
