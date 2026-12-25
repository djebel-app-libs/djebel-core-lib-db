# djebel-core-lib-db

A database for a djebel project: one connection that opens at the first query, transactions that can
be nested, and a base class that gives a table search, fetch, insert, update and delete.

Classes: `Dj_App_Core_Lib_Db` (the connection), `Dj_App_Core_Lib_Db_Model` (a table),
`Dj_App_Core_Lib_Db_Exception` · min PHP: 7.4 with the PDO driver of your database

Databases: MySQL and MariaDB, PostgreSQL, SQLite. It uses PDO alone, no other package.

It has no query builder, no relations between tables and no migrations. SQL is there for the first
two, and a project keeps its own schema.

## Install

From the site's root, as a submodule in its private lib dir:

```bash
git submodule add https://github.com/djebel-app-libs/djebel-core-lib-db.git \
    .ht_djebel/app/lib/djebel-core-lib-db
```

A plugin that needs it says so in its header with `dj_requires_lib: djebel-core-lib-db`, and loads it
where it uses it:

```php
$lib_res_obj = Dj_App_Lib::loadLib('djebel-core-lib-db');
```

Code that is no plugin, such as a command line tool, first turns djebel's lib loader on with
`DJEBEL_APP_CORE_LOAD_LIB_LOADER=1`.

## Settings

| Env variable | What it is |
|---|---|
| `DJEBEL_APP_CORE_LIB_DB_DRIVER` | `mysql` (default, MariaDB too), `pgsql` or `sqlite` |
| `DJEBEL_APP_CORE_LIB_DB_HOST` | `127.0.0.1` by default |
| `DJEBEL_APP_CORE_LIB_DB_PORT` | the database's own port by default |
| `DJEBEL_APP_CORE_LIB_DB_NAME` | the database |
| `DJEBEL_APP_CORE_LIB_DB_USER` | |
| `DJEBEL_APP_CORE_LIB_DB_PASS` | |
| `DJEBEL_APP_CORE_LIB_DB_TABLE_PREFIX` | goes in front of every table's name, such as `my_` |
| `DJEBEL_APP_CORE_LIB_DB_TIMEOUT` | seconds to wait for a connection, 10 by default |
| `DJEBEL_APP_CORE_LIB_DB_FILE` | SQLite only: the full file name, or `:memory:` |

The short names, `DJEBEL_APP_DB_HOST` and so on, are read where the long one is not set.

Keep an SQLite file where the web server serves nothing from, such as a dir inside `.ht_djebel`.

## A table

```php
class My_Project_Model_User extends Dj_App_Core_Lib_Db_Model {
    protected $table = 'users';
    protected $table_cols = [ 'email', 'name', 'created_at', 'updated_at', 'app_deleted_data', ];
    protected $soft_delete_cols = [ 'email', ];
}
```

Every table has `id`, a number the database counts up, and `id_hash`, a unique text that the lib makes
up for each row. Show `id_hash` to the outside world. Both are there without being named.

```sql
CREATE TABLE my_users (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    id_hash VARCHAR(40) NOT NULL,
    email VARCHAR(100) NULL,
    name VARCHAR(100) NOT NULL DEFAULT '',
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL,
    app_deleted_data TEXT NULL,
    UNIQUE KEY id_hash_idx (id_hash),
    UNIQUE KEY email_idx (email)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
```

Three columns do more where a table names them:

- `created_at` and `updated_at` are filled in, in UTC.
- `app_deleted_data` makes a delete archive the row. It gets the time and what the
  `$soft_delete_cols` had, and those are emptied so that a unique value can be used again. They must
  allow `NULL`.

## Read and write

```php
$user_obj = My_Project_Model_User::getInstance();

$insert_res_obj = $user_obj->insertItem([ 'email' => $email, 'name' => $name, ]);

if ($insert_res_obj->code == 'app.core.lib.db.duplicate') {
    // this email is already there
}

$fetch_res_obj = $user_obj->fetchItem([ 'where' => [ 'id_hash' => $id_hash, ], ]);
$user = $fetch_res_obj->item;

$search_res_obj = $user_obj->search([
    'where' => [ 'name' => [ 'Maria', 'Ivan', ], 'created_at >=' => '2026-01-01 00:00:00', ],
    'order_by' => 'created_at DESC',
    'limit' => 50,
    'offset' => 0,
]);

$users = $search_res_obj->records;
$has_next_page = $search_res_obj->has_next_page;

$user_obj->updateItem([ 'where' => [ 'id' => $id, ], 'data' => [ 'name' => $name, ], ]);
$user_obj->deleteItem([ 'where' => [ 'id' => $id, ], ]);
```

**Conditions.** All of them must match. A list matches any of its values, an empty list matches
nothing, and `null` matches an empty column. `!=`, `<`, `<=`, `>` and `>=` go behind the column's name.
An empty value is looked for as it is and never left out.

**What it refuses**, with an exception:

- a fetch, an update or a delete without conditions, so a lost one never reaches the whole table
- a column the table doesn't name, in the data, the conditions or the order
- a delete on a table without `app_deleted_data`, unless `is_permanent` says that it is for good

**Limits.** A list has 20 rows when nothing is said and never more than 100.

**Archived rows** are left out of everything. `include_deleted` brings them back into a search, a fetch
or an update. To remove them for good: `is_permanent` together with `include_deleted`.

## Results and exceptions

An answer is a `Dj_App_Result`. These codes come with an error Result:

| Code | When |
|---|---|
| `app.core.lib.db.not_found` | no row matched |
| `app.core.lib.db.duplicate` | a unique value is already taken |

What makes an answer impossible is thrown as a `Dj_App_Core_Lib_Db_Exception`: the database is down,
the SQL is wrong, the lib was called wrongly. So a failure never looks like "not found". Its message
gives nothing away, and `getErrorCode()` says what kind it is. The database's own words are in the log
only. They can name a value that it couldn't read, such as a text for a number.

## SQL of your own

```php
$db_obj = Dj_App_Core_Lib_Db::getInstance();
$table_name = $db_obj->getTableName('users');
$table_sql = $db_obj->quoteName($table_name);

$query_res_obj = $db_obj->query("SELECT COUNT(*) AS cnt FROM $table_sql WHERE name = ?", [ $name, ]);
$records = $query_res_obj->records;
```

Values go into the second argument, never into the SQL. For an insert, `[ 'id_col' => 'id', ]` as the
third one gives the new id back in `insert_id`.

## Transactions

```php
try {
    $db_obj->startTransaction();
    // the work
    $db_obj->commitTransaction();
} catch (Throwable $e) {
    $db_obj->rollbackTransaction();

    throw $e;
}
```

A method with its own transaction can be called inside another one: only the outermost start and
commit reach the database. When an inner part was rolled back, the outer commit throws and nothing is
saved.

An error Result, such as a duplicate, throws nothing: check it, and throw when the rest makes no sense
without it.

## A second database

```php
$stats_db_obj = new Dj_App_Core_Lib_Db([ 'driver' => 'sqlite', 'file' => $stats_file, ]);
```

It is described by what it was given and by nothing else. A table in it overrides `getDb()`.

## Hooks

| Hook | What it can do |
|---|---|
| `app.core.lib.db.filter.connection_params` | change the settings before they are used. The password is not among them. |
| `app.core.lib.db.filter.connection` | hand over a `PDO` that is already open. `null` lets the lib connect. |
| `app.core.lib.db.filter.pre_query` | answer a query with a `Dj_App_Result`. The query then does not run, and nothing connects for it. |
| `app.core.lib.db.action.saved` | hear of each insert, update and delete |

A filter that returns something else than this gets an exception, not a guess.

- `connection`: it must be of the database the `driver` setting names. The lib changes only how it
  reports errors. Open a MySQL one with `ATTR_FOUND_ROWS`, or an update that changes nothing says "not
  found".
- `pre_query` gets `sql`, `params` and `conn_params`. The params are what is looked for or written:
  don't log them.
- `saved` gets `table`, `action` (`insert`, `update` or `delete`), `rows_affected`, the names of the
  `cols` but no values, `is_in_transaction`, and `id` or `id_hash` where the write named one, a list
  where it named several. Inside a transaction the write can still be undone.

## Tests

From the djebel-app checkout:

```bash
php tools/testing/run.php /full/dir/of/djebel-core-lib-db
```

They run on SQLite in memory and need no server. To run them on another database, name an empty one of
your own:

```bash
DJEBEL_APP_CORE_LIB_DB_TEST_DRIVER=mysql \
DJEBEL_APP_CORE_LIB_DB_TEST_HOST=127.0.0.1 \
DJEBEL_APP_CORE_LIB_DB_TEST_PORT=3306 \
DJEBEL_APP_CORE_LIB_DB_TEST_NAME=my_test_db \
DJEBEL_APP_CORE_LIB_DB_TEST_USER=my_test_user \
DJEBEL_APP_CORE_LIB_DB_TEST_PASS=... \
php tools/testing/run.php /full/dir/of/djebel-core-lib-db
```

The user needs the rights to create and drop tables there. Each run makes two tables with a prefix of
its own and drops them. Run them on MySQL or MariaDB before a release: SQLite forgives what those
refuse.
