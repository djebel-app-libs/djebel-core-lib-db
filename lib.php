<?php
/*
dj_lib_id: djebel-core-lib-db
dj_lib_name: Djebel Core DB
dj_version: 1.0.0
dj_description: Database access through PDO: a connection that opens at the first query, nested transactions, and a base class that gives a table search, fetch, insert, update and delete.
dj_requires_php: 7.4
*/

// A pre-defined / custom implementation wins: if the class already exists, don't redeclare.
if (class_exists('Dj_App_Core_Lib_Db')) {
    return;
}

/**
 * One database: its settings, its connection and its transactions.
 *
 * An answer comes back as a Dj_App_Result, and "this already exists" is an answer. What makes the
 * answer impossible (the database is down, the SQL is wrong) is thrown as a
 * Dj_App_Core_Lib_Db_Exception, so a caller that forgets to check never takes a failure for
 * "nothing found", and a transaction never commits half of its work.
 */
class Dj_App_Core_Lib_Db {
    // What is read for each connection. The password is not in the list, so it stays out of
    // everything that is built from it: the filters, the log and the exceptions.
    const SETTINGS = [ 'driver', 'host', 'port', 'name', 'user', 'file', 'table_prefix', 'timeout', ];

    const SUPPORTED_DRIVERS = [ 'mysql', 'pgsql', 'sqlite', ];

    const DEFAULT_TIMEOUT = 10;

    // The numbers each database gives to "this value is already there": a SQLSTATE for pgsql, its
    // own error number for the other two, whose SQLSTATE also covers other broken constraints.
    const DUPLICATE_CODES = [
        'mysql' => [ '1062', ],
        'pgsql' => [ '23505', ],
        'sqlite' => [ '1555', '2067', ],
    ];

    protected $given_params = [];
    protected $conn_params = null;
    protected $pdo = null;
    protected $transaction_depth = 0;
    protected $is_rollback_only = false;

    /**
     * The site's own database, the one its settings describe.
     * @return static
     */
    public static function getInstance() {
        static $instance = null;

        if (is_null($instance)) {
            $instance = new static();
        }

        return $instance;
    }

    /**
     * A second database beside the site's own is made with new and its own params. They describe it
     * alone: a param left out is never filled in from the site's settings.
     * @param array $conn_params the names of the settings, and pass for the password
     */
    public function __construct($conn_params = []) {
        $this->given_params = $conn_params;
    }

    /**
     * Keeps the password out of a dump of this object.
     * @return array
     */
    public function __debugInfo() {
        $is_connected = !is_null($this->pdo);

        $debug_info = [
            'conn_params' => $this->conn_params,
            'is_connected' => $is_connected,
            'transaction_depth' => $this->transaction_depth,
        ];

        return $debug_info;
    }

    /**
     * Reads app.core.lib.db.<setting>, which is DJEBEL_APP_CORE_LIB_DB_<SETTING> in the env, and
     * then the short DJEBEL_APP_DB_<SETTING>.
     * @param string $setting
     * @param array $attribs passed to Dj_App_Config::cfg(), secret: 1 for the password
     * @return string
     */
    protected function getSetting($setting, $attribs = []) {
        if (!empty($this->given_params)) {
            $val = isset($this->given_params[$setting]) ? $this->given_params[$setting] : '';

            return $val;
        }

        $val = Dj_App_Config::cfg('app.core.lib.db.' . $setting, '', $attribs);

        if (strlen($val) == 0) {
            $val = Dj_App_Config::cfg('app.db.' . $setting, '', $attribs);
        }

        return $val;
    }

    /**
     * What this database is reached with, without the password. Read once, and without connecting.
     * @return array
     * @throws Dj_App_Core_Lib_Db_Exception
     */
    public function getConnParams() {
        if (!is_null($this->conn_params)) {
            return $this->conn_params;
        }

        $conn_params = [];

        foreach (self::SETTINGS as $setting) {
            $conn_params[$setting] = $this->getSetting($setting);
        }

        // For another host, user or table prefix. The password is not here: a listener with a
        // password of its own hands over a connection, see ensureConnected().
        $filter = 'app.core.lib.db.filter.connection_params';
        $filtered_params = Dj_App_Hooks::applyFilter($filter, $conn_params);

        // An unknown key is a typo or a password, and neither would do what the listener wants
        $unknown_params = is_array($filtered_params) ? array_diff_key($filtered_params, $conn_params) : [];

        if (!is_array($filtered_params) || !empty($unknown_params)) {
            $value_type = gettype($filtered_params);
            $unknown_names = array_keys($unknown_params);

            throw new Dj_App_Core_Lib_Db_Exception('Database settings error', [
                'code' => 'app.core.lib.db.invalid_filter_value',
                'filter' => $filter,
                'type' => $value_type,
                'unknown_names' => $unknown_names,
            ]);
        }

        $conn_params = array_merge($conn_params, $filtered_params);

        if (empty($conn_params['driver'])) {
            $conn_params['driver'] = 'mysql';
        }

        if (empty($conn_params['host'])) {
            $conn_params['host'] = '127.0.0.1';
        }

        if (empty($conn_params['timeout'])) {
            $conn_params['timeout'] = self::DEFAULT_TIMEOUT;
        }

        if (!in_array($conn_params['driver'], self::SUPPORTED_DRIVERS)) {
            throw new Dj_App_Core_Lib_Db_Exception('Unsupported database driver', [
                'code' => 'app.core.lib.db.unsupported_driver',
                'driver' => $conn_params['driver'],
                'supported_drivers' => self::SUPPORTED_DRIVERS,
            ]);
        }

        $this->conn_params = $conn_params;

        return $conn_params;
    }

    /**
     * Connects unless that is already done. query() calls it by itself; other code needs it only for
     * what PDO alone can do.
     * @return PDO
     * @throws Dj_App_Core_Lib_Db_Exception
     */
    public function ensureConnected() {
        if (!is_null($this->pdo)) {
            return $this->pdo;
        }

        $conn_params = $this->getConnParams();
        $driver = $conn_params['driver'];

        // For a connection that other code already has. It is used as it is, only its errors are
        // turned into exceptions: its time zone and its options are its owner's.
        $filter = 'app.core.lib.db.filter.connection';
        $ctx = [ 'conn_params' => $conn_params, ];
        $pdo = Dj_App_Hooks::applyFilter($filter, null, $ctx);

        if (is_null($pdo)) {
            $pdo = $this->connect();
        } elseif ($pdo instanceof PDO) {
            $pdo_driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);

            // The SQL was already written for the driver of the settings
            if ($pdo_driver != $driver) {
                throw new Dj_App_Core_Lib_Db_Exception('Database connection error', [
                    'code' => 'app.core.lib.db.driver_mismatch',
                    'driver' => $driver,
                    'connection_driver' => $pdo_driver,
                ]);
            }

            $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        } else {
            $value_type = gettype($pdo);

            throw new Dj_App_Core_Lib_Db_Exception('Database connection error', [
                'code' => 'app.core.lib.db.invalid_filter_value',
                'filter' => $filter,
                'type' => $value_type,
            ]);
        }

        // Without them SQLite gives one number to every broken constraint, a duplicate or not
        if ($driver == 'sqlite') {
            $const = defined('Pdo\Sqlite::ATTR_EXTENDED_RESULT_CODES') ? 'Pdo\Sqlite::ATTR_EXTENDED_RESULT_CODES' : 'PDO::SQLITE_ATTR_EXTENDED_RESULT_CODES';
            $attr = constant($const);
            $pdo->setAttribute($attr, 1);
        }

        $this->pdo = $pdo;

        return $pdo;
    }

    /**
     * Opens a new connection with the settings. Times are UTC in it, whatever the server's zone is.
     * @return PDO
     * @throws Dj_App_Core_Lib_Db_Exception
     */
    protected function connect() {
        $conn_params = $this->getConnParams();
        $driver = $conn_params['driver'];
        $available_drivers = PDO::getAvailableDrivers();

        if (!in_array($driver, $available_drivers)) {
            throw new Dj_App_Core_Lib_Db_Exception('Database connection error', [
                'code' => 'app.core.lib.db.driver_missing',
                'php_extension' => 'pdo_' . $driver,
            ]);
        }

        $timeout = (int) $conn_params['timeout'];

        $pdo_options = [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_TIMEOUT => $timeout,
        ];

        $user = null;
        $pass = null;

        if ($driver == 'sqlite') {
            $file = $conn_params['file'];
            $first_char = substr($file, 0, 1);
            $is_windows_file = preg_match('#^[a-z]:[\\\\/]#i', $file);

            // SQLite makes a missing file. A name without its dir would make it in the current dir,
            // which for a web request is the one the web server serves files from.
            if (($file != ':memory:') && ($first_char != '/') && empty($is_windows_file)) {
                throw new Dj_App_Core_Lib_Db_Exception('Database settings error', [
                    'code' => 'app.core.lib.db.invalid_file',
                    'file' => $file,
                    'expected' => 'a full file name that starts at the root, or :memory:',
                ]);
            }

            $dsn = 'sqlite:' . $file;
            $session_sql = 'PRAGMA foreign_keys = ON';
        } else {
            $host = $conn_params['host'];
            $port = $conn_params['port'];
            $port_dsn = '';

            // Strict, so a port of 0 is refused here instead of passing for one that is not set
            if ($port !== '') {
                $port_filter_params = [
                    'options' => [ 'min_range' => 1, 'max_range' => 65535, ],
                ];

                $valid_port = filter_var($port, FILTER_VALIDATE_INT, $port_filter_params);

                if ($valid_port === false) {
                    throw new Dj_App_Core_Lib_Db_Exception('Database settings error', [
                        'code' => 'app.core.lib.db.invalid_port',
                        'port' => $port,
                    ]);
                }

                $port_dsn = ';port=' . $valid_port;

                // The mysql driver takes localhost for its local socket, which has no port, and
                // would reach whichever server owns that socket.
                if (($driver == 'mysql') && (strcasecmp($host, 'localhost') == 0)) {
                    $host = '127.0.0.1';
                }
            }

            $dsn = $driver . ':host=' . $host . $port_dsn . ';dbname=' . $conn_params['name'];

            // The database gets the SQL and the values apart, instead of PHP writing them together
            $pdo_options[PDO::ATTR_EMULATE_PREPARES] = false;

            if ($driver == 'mysql') {
                // utf8mb4 also holds emojis, which MySQL's own utf8 refuses
                $dsn .= ';charset=utf8mb4';

                // An update counts the rows it found. By default MySQL leaves out those that already
                // had the new values, and an update that changes nothing looks like a missing row.
                $const = defined('Pdo\Mysql::ATTR_FOUND_ROWS') ? 'Pdo\Mysql::ATTR_FOUND_ROWS' : 'PDO::MYSQL_ATTR_FOUND_ROWS';
                $attr = constant($const);
                $pdo_options[$attr] = true;

                // Strict refuses a value that is too long; a server without it cuts the value short
                $session_sql = "SET time_zone = '+00:00', SESSION sql_mode = CONCAT(@@SESSION.sql_mode, ',STRICT_TRANS_TABLES')";
            } else {
                $session_sql = "SET client_encoding = 'UTF8'; SET TIME ZONE 'UTC'";
            }

            $user = $conn_params['user'];
            $pass = $this->getSetting('pass', [ 'secret' => 1, ]);
        }

        try {
            $pdo = new PDO($dsn, $user, $pass, $pdo_options);
            $pdo->exec($session_sql);
        } catch (PDOException $e) {
            // Thrown anew and not passed on: before PHP 8.2 the trace of PDO's own holds the password
            $exc_params = [
                'exception' => $e,
                'msg' => 'Database connection error',
                'code' => 'app.core.lib.db.connection_failed',
            ];

            $exc = $this->createDriverException($exc_params);

            throw $exc;
        }

        return $pdo;
    }

    /**
     * Turns what PDO threw into this lib's exception. The driver's own words can name the host, the
     * user or a value, so they go to the log and never into the exception.
     * @param array $inp_params exception (PDOException), msg, code, sql
     * @return Dj_App_Core_Lib_Db_Exception
     */
    protected function createDriverException($inp_params) {
        $driver_exc = $inp_params['exception'];
        $driver_error = $driver_exc->getMessage();

        // Its first line says what is wrong. pgsql puts the whole row it refused into the next one,
        // and a row can hold a password's hash or a key.
        $error_lines = explode("\n", $driver_error, 2);
        $driver_error = $error_lines[0];

        $error_info = empty($driver_exc->errorInfo) ? [] : $driver_exc->errorInfo;
        $sqlstate = empty($error_info[0]) ? '' : $error_info[0];
        $sql = empty($inp_params['sql']) ? '' : $inp_params['sql'];

        $log_data = [
            'msg' => $inp_params['msg'],
            'code' => $inp_params['code'],
            'driver' => $this->conn_params['driver'],
            'driver_error' => $driver_error,
            'sql' => $sql,
        ];

        Dj_App_Log::error($log_data, __METHOD__);

        $exc = new Dj_App_Core_Lib_Db_Exception($inp_params['msg'], [
            'code' => $inp_params['code'],
            'sqlstate' => $sqlstate,
            'sql' => $sql,
        ]);

        return $exc;
    }

    /**
     * Runs one statement. Every value goes into $params, never into the SQL.
     * $db_obj->query('SELECT id FROM ' . $table_sql . ' WHERE email = ?', [ $email, ]);
     *
     * Values are sent as text, true and false as 1 and 0, null as NULL. As text a number is never
     * compared with a text column as a number, where MySQL finds that 0 equals every word: a 0 sent
     * in place of a key would match a row.
     *
     * @param string $sql
     * @param array $params a list for ? marks, or name => value for :name marks
     * @param array $extra_opts id_col: for an INSERT, the column whose new value comes back as insert_id
     * @return Dj_App_Result records (the rows a SELECT found, else empty), rows_affected (what a write
     *                       reached), insert_id. An error Result with the code
     *                       app.core.lib.db.duplicate says that a unique value is already taken.
     * @throws Dj_App_Core_Lib_Db_Exception
     */
    public function query($sql, $params = [], $extra_opts = []) {
        $conn_params = $this->getConnParams();

        // Before connecting: a listener can answer from a cache, and then nothing connects at all.
        $filter = 'app.core.lib.db.filter.pre_query';
        $ctx = [ 'sql' => $sql, 'params' => $params, 'conn_params' => $conn_params, ];
        $res_obj = Dj_App_Hooks::applyFilter($filter, null, $ctx);

        if ($res_obj instanceof Dj_App_Result) {
            return $res_obj;
        }

        if (!is_null($res_obj)) {
            $value_type = gettype($res_obj);

            throw new Dj_App_Core_Lib_Db_Exception('Database query error', [
                'code' => 'app.core.lib.db.invalid_filter_value',
                'filter' => $filter,
                'type' => $value_type,
            ]);
        }

        $res_obj = new Dj_App_Result();
        $res_obj->records = [];
        $res_obj->rows_affected = 0;

        $driver = $conn_params['driver'];
        $id_col = empty($extra_opts['id_col']) ? '' : $extra_opts['id_col'];

        // pgsql has no "last id" that is safe to ask for: it is an error for a table without a counter
        $is_id_in_records = !empty($id_col) && ($driver == 'pgsql');

        if ($is_id_in_records) {
            $id_col_sql = $this->quoteName($id_col);
            $sql .= ' RETURNING ' . $id_col_sql;
        }

        $pdo = $this->ensureConnected();

        try {
            $stmt = $pdo->prepare($sql);

            foreach ($params as $key => $val) {
                // A list starts at 0 in PHP, and the ? marks at 1
                $mark = is_int($key) ? $key + 1 : $key;
                $val_fmt = $this->formatValue($val);
                $val_type = is_null($val_fmt) ? PDO::PARAM_NULL : PDO::PARAM_STR;
                $stmt->bindValue($mark, $val_fmt, $val_type);
            }

            $stmt->execute();

            if ($stmt->columnCount() > 0) {
                $res_obj->records = $stmt->fetchAll(PDO::FETCH_ASSOC);
            } else {
                $res_obj->rows_affected = $stmt->rowCount();
            }

            if ($is_id_in_records) {
                $id_records = $res_obj->records;
                $res_obj->insert_id = (int) $id_records[0][$id_col];
                $res_obj->rows_affected = $stmt->rowCount();
                $res_obj->records = [];
            } elseif (!empty($id_col)) {
                $res_obj->insert_id = (int) $pdo->lastInsertId();
            }

            $res_obj->status = true;
        } catch (PDOException $e) {
            $error_info = empty($e->errorInfo) ? [] : $e->errorInfo;
            $found_codes = array_intersect($error_info, self::DUPLICATE_CODES[$driver]);

            if (empty($found_codes)) {
                $exc_params = [
                    'exception' => $e,
                    'msg' => 'Database query error',
                    'code' => 'app.core.lib.db.query_failed',
                    'sql' => $sql,
                ];

                $exc = $this->createDriverException($exc_params);

                throw $exc;
            }

            $res_obj->code = 'app.core.lib.db.duplicate';
            $res_obj->msg = 'This already exists.';
        }

        return $res_obj;
    }

    /**
     * @param mixed $val
     * @return string|null
     * @throws Dj_App_Core_Lib_Db_Exception
     */
    protected function formatValue($val) {
        if (is_null($val) || is_string($val)) {
            return $val;
        }

        if (is_bool($val)) {
            $val_fmt = $val ? '1' : '0';
        } elseif (is_int($val)) {
            $val_fmt = (string) $val;
        } elseif (is_float($val) && is_finite($val)) {
            // Not a cast: before PHP 8 that writes 1,5 under some locales
            $val_fmt = var_export($val, true);
        } else {
            $value_type = gettype($val);

            throw new Dj_App_Core_Lib_Db_Exception('Database query error', [
                'code' => 'app.core.lib.db.invalid_value',
                'type' => $value_type,
                'expected' => 'text, a number, true, false or null',
            ]);
        }

        return $val_fmt;
    }

    /**
     * A table's or a column's name, ready to stand in SQL.
     * @param string $name
     * @return string
     * @throws Dj_App_Core_Lib_Db_Exception
     */
    public function quoteName($name) {
        $is_valid = is_string($name) && preg_match('#^\w{1,64}$#D', $name);

        if (!$is_valid) {
            throw new Dj_App_Core_Lib_Db_Exception('Database query error', [
                'code' => 'app.core.lib.db.invalid_name',
                'name' => $name,
            ]);
        }

        // SQLite knows " as well, but takes an unknown column in it for a text, and the query then
        // finds nothing instead of failing.
        $conn_params = $this->getConnParams();
        $quote = $conn_params['driver'] == 'pgsql' ? '"' : '`';
        $name_sql = $quote . $name . $quote;

        return $name_sql;
    }

    /**
     * The table's full name: the site's table prefix and the name.
     * @param string $table
     * @return string
     */
    public function getTableName($table) {
        $conn_params = $this->getConnParams();
        $table_name = $conn_params['table_prefix'] . $table;

        return $table_name;
    }

    /**
     * Starts a transaction, or a part of the one that already runs. Only the outermost start and
     * commit reach the database, so a method can have its own transaction and be called from inside
     * another one.
     * @return int how many are open now
     * @throws Dj_App_Core_Lib_Db_Exception
     */
    public function startTransaction() {
        if ($this->transaction_depth == 0) {
            $pdo = $this->ensureConnected();

            try {
                $pdo->beginTransaction();
            } catch (PDOException $e) {
                $exc_params = [
                    'exception' => $e,
                    'msg' => 'Database transaction error',
                    'code' => 'app.core.lib.db.transaction_failed',
                ];

                $exc = $this->createDriverException($exc_params);

                throw $exc;
            }

            $this->is_rollback_only = false;
        }

        $this->transaction_depth++;

        return $this->transaction_depth;
    }

    /**
     * @return int how many are still open
     * @throws Dj_App_Core_Lib_Db_Exception also when a part inside was rolled back: the rest is not
     *                                      complete without it, so nothing was saved
     */
    public function commitTransaction() {
        if ($this->transaction_depth == 0) {
            throw new Dj_App_Core_Lib_Db_Exception('Database transaction error', [
                'code' => 'app.core.lib.db.no_transaction',
            ]);
        }

        if ($this->transaction_depth > 1) {
            $this->transaction_depth--;

            return $this->transaction_depth;
        }

        if ($this->is_rollback_only) {
            $this->rollbackTransaction();

            throw new Dj_App_Core_Lib_Db_Exception('Database transaction error', [
                'code' => 'app.core.lib.db.transaction_rolled_back',
            ]);
        }

        try {
            $this->pdo->commit();
            $this->transaction_depth = 0;
        } catch (PDOException $e) {
            $exc_params = [
                'exception' => $e,
                'msg' => 'Database transaction error',
                'code' => 'app.core.lib.db.transaction_failed',
            ];

            $exc = $this->createDriverException($exc_params);
            $this->rollbackTransaction();

            throw $exc;
        }

        return $this->transaction_depth;
    }

    /**
     * Undoes the transaction. Inside another one it is marked, and the outermost rollback or commit
     * undoes all of it. With none open it does nothing, so a catch block may always call it.
     * @return int how many are still open
     * @throws Dj_App_Core_Lib_Db_Exception
     */
    public function rollbackTransaction() {
        if ($this->transaction_depth == 0) {
            return 0;
        }

        $this->transaction_depth--;

        if ($this->transaction_depth > 0) {
            $this->is_rollback_only = true;

            return $this->transaction_depth;
        }

        $this->is_rollback_only = false;

        try {
            // The database ends a transaction by itself after some errors, such as a deadlock
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
        } catch (PDOException $e) {
            $exc_params = [
                'exception' => $e,
                'msg' => 'Database transaction error',
                'code' => 'app.core.lib.db.transaction_failed',
            ];

            $exc = $this->createDriverException($exc_params);

            throw $exc;
        }

        return 0;
    }

    /**
     * @return bool
     */
    public function isInTransaction() {
        $is_in_transaction = $this->transaction_depth > 0;

        return $is_in_transaction;
    }
}

/**
 * One table. A class of its own names the table and its columns, and gets the rest from here:
 *
 * class My_Project_Model_User extends Dj_App_Core_Lib_Db_Model {
 *     protected $table = 'users';
 *     protected $table_cols = [ 'email', 'created_at', 'app_deleted_data', ];
 *     protected $soft_delete_cols = [ 'email', ];
 * }
 *
 * Every table has id, a number the database counts up, and id_hash, a random text that is unique,
 * which is what the outside world sees. Both are there without being named. These columns do more
 * where a table names them:
 *
 * - created_at and updated_at are filled in, in UTC
 * - app_deleted_data makes a delete archive the row: it holds when that was and what the
 *   $soft_delete_cols had, which are emptied so that a unique value can be used again
 *
 * An archived row is left out of everything unless include_deleted is given.
 */
class Dj_App_Core_Lib_Db_Model {
    const DEFAULT_LIMIT = 20;
    const MAX_LIMIT = 100;

    // Long enough that two rows never get the same one, also among many millions
    const ID_HASH_LENGTH = 20;

    const OPERATORS = [ '=', '!=', '<', '<=', '>', '>=', ];

    protected $table = '';
    protected $table_cols = [];
    protected $soft_delete_cols = [];

    /**
     * Keyed by class: since PHP 8.1 all classes that inherit this method share its static, and the
     * second table to ask would get the first one's object.
     * @return static
     */
    public static function getInstance() {
        static $instances = [];

        $class = static::class;

        if (empty($instances[$class])) {
            $instances[$class] = new static();
        }

        return $instances[$class];
    }

    /**
     * The database this table is in. A table in a second database overrides this.
     * @return Dj_App_Core_Lib_Db
     */
    public function getDb() {
        $db_obj = Dj_App_Core_Lib_Db::getInstance();

        return $db_obj;
    }

    /**
     * The table's full name, with the site's table prefix.
     * @return string
     */
    public function getTableName() {
        $db_obj = $this->getDb();
        $table_name = $db_obj->getTableName($this->table);

        return $table_name;
    }

    /**
     * @return array
     */
    public function getTableCols() {
        $cols = array_merge([ 'id', 'id_hash', ], $this->table_cols);
        $cols = array_unique($cols);

        return $cols;
    }

    /**
     * Finds rows.
     *
     * $res_obj = $user_obj->search([
     *     'where' => [ 'status' => 'active', 'created_at >=' => '2026-01-01 00:00:00', ],
     *     'order_by' => 'created_at DESC',
     *     'limit' => 50,
     * ]);
     *
     * @param array $inp_params where: column => value, all of which must match. A list matches any of
     *                          its values, null matches an empty column, and != < <= > >= can follow
     *                          the column's name;
     *                          order_by, limit (20, at most 100), offset, include_deleted
     * @return Dj_App_Result records, has_next_page, limit (the one used), offset
     * @throws Dj_App_Core_Lib_Db_Exception
     */
    public function search($inp_params = []) {
        $res_obj = new Dj_App_Result();
        $limit = empty($inp_params['limit']) ? 0 : (int) $inp_params['limit'];
        $offset = empty($inp_params['offset']) ? 0 : (int) $inp_params['offset'];
        $offset = max($offset, 0);

        if ($limit <= 0) {
            $limit = self::DEFAULT_LIMIT;
        } elseif ($limit > self::MAX_LIMIT) {
            $limit = self::MAX_LIMIT;
        }

        $where_params = $inp_params;
        $where_params['is_where_optional'] = 1;
        $where_rec = $this->buildWhere($where_params);

        $order_by = empty($inp_params['order_by']) ? '' : $inp_params['order_by'];
        $order_by_sql = $this->buildOrderBy($order_by);

        $cols = $this->getTableCols();
        $select_sql = $this->buildSelect($cols);

        // One more row than asked for says whether another page follows, without counting them all
        $fetch_limit = $limit + 1;
        $sql = $select_sql . $where_rec['sql'] . $order_by_sql . " LIMIT $fetch_limit OFFSET $offset";

        $db_obj = $this->getDb();
        $query_res_obj = $db_obj->query($sql, $where_rec['params']);

        if ($query_res_obj->isError()) {
            return $query_res_obj;
        }

        $records = empty($query_res_obj->records) ? [] : $query_res_obj->records;
        $has_next_page = count($records) > $limit;

        if ($has_next_page) {
            $records = array_slice($records, 0, $limit);
        }

        $res_obj->records = $records;
        $res_obj->has_next_page = $has_next_page;
        $res_obj->limit = $limit;
        $res_obj->offset = $offset;
        $res_obj->status = true;

        return $res_obj;
    }

    /**
     * Finds one row: $user_obj->fetchItem([ 'where' => [ 'id_hash' => $id_hash, ], ]);
     * @param array $inp_params where (required), order_by, include_deleted, as in search()
     * @return Dj_App_Result item. An error Result with the code app.core.lib.db.not_found when there
     *                       is none.
     * @throws Dj_App_Core_Lib_Db_Exception
     */
    public function fetchItem($inp_params = []) {
        // search() goes without conditions, and would hand back whichever row comes first
        if (empty($inp_params['where'])) {
            throw new Dj_App_Core_Lib_Db_Exception('Database query error', [
                'code' => 'app.core.lib.db.no_conditions',
                'table' => $this->table,
            ]);
        }

        $search_params = $inp_params;
        $search_params['limit'] = 1;
        $search_res_obj = $this->search($search_params);

        if ($search_res_obj->isError()) {
            return $search_res_obj;
        }

        $res_obj = new Dj_App_Result();
        $records = $search_res_obj->records;

        if (empty($records)) {
            $res_obj->code = 'app.core.lib.db.not_found';
            $res_obj->msg = 'Not found.';

            return $res_obj;
        }

        $res_obj->item = $records[0];
        $res_obj->status = true;

        return $res_obj;
    }

    /**
     * Adds a row: $user_obj->insertItem([ 'email' => $email, ]);
     * @param array $data column => value
     * @return Dj_App_Result id, id_hash, rows_affected. An error Result with the code
     *                       app.core.lib.db.duplicate when a unique value is already taken.
     * @throws Dj_App_Core_Lib_Db_Exception
     */
    public function insertItem($data = []) {
        $this->checkCols($data);

        if (empty($data['id_hash'])) {
            $random_bytes = random_bytes(20);
            $random_str = bin2hex($random_bytes);
            $data['id_hash'] = Dj_App_Util::generateHash($random_str, self::ID_HASH_LENGTH);
        }

        $data = $this->addTimes($data, [ 'created_at', 'updated_at', ]);

        $db_obj = $this->getDb();
        $table_name = $this->getTableName();
        $table_sql = $db_obj->quoteName($table_name);

        $cols = array_keys($data);
        $cols_sql = array_map([$db_obj, 'quoteName'], $cols);
        $cols_sql = implode(', ', $cols_sql);

        $cols_count = count($cols);
        $marks = array_fill(0, $cols_count, '?');
        $marks_sql = implode(', ', $marks);

        $params = array_values($data);
        $sql = "INSERT INTO $table_sql ($cols_sql) VALUES ($marks_sql)";
        $query_res_obj = $db_obj->query($sql, $params, [ 'id_col' => 'id', ]);

        if ($query_res_obj->isError()) {
            return $query_res_obj;
        }

        $write_params = [
            'action' => 'insert',
            'cols' => $cols,
            'rows_affected' => $query_res_obj->rows_affected,
            'id' => $query_res_obj->insert_id,
            'id_hash' => $data['id_hash'],
        ];

        $res_obj = $this->finishWrite($write_params);

        return $res_obj;
    }

    /**
     * Changes the rows that match:
     * $user_obj->updateItem([ 'where' => [ 'id' => $id, ], 'data' => [ 'email' => $email, ], ]);
     * @param array $inp_params where (required, as in search()), data: column => value,
     *                          include_deleted
     * @return Dj_App_Result rows_affected, how many matched. An error Result with the code
     *                       app.core.lib.db.not_found when none did, or app.core.lib.db.duplicate when
     *                       a unique value is already taken.
     * @throws Dj_App_Core_Lib_Db_Exception
     */
    public function updateItem($inp_params = []) {
        $data = empty($inp_params['data']) ? [] : $inp_params['data'];
        $this->checkCols($data);

        $query_res_obj = $this->runUpdate($inp_params);

        if ($query_res_obj->isError()) {
            return $query_res_obj;
        }

        $cols = array_keys($data);

        $write_params = [
            'action' => 'update',
            'cols' => $cols,
            'rows_affected' => $query_res_obj->rows_affected,
            'where' => $inp_params['where'],
        ];

        $res_obj = $this->finishWrite($write_params);

        return $res_obj;
    }

    /**
     * Archives the rows that match: $user_obj->deleteItem([ 'where' => [ 'id' => $id, ], ]);
     * Deleting for good is asked for with is_permanent, also for a table that can't archive.
     * @param array $inp_params where (required, as in search()), is_permanent; include_deleted, which
     *                          reaches the archived rows too and needs is_permanent
     * @return Dj_App_Result rows_affected. An error Result with the code app.core.lib.db.not_found
     *                       when no row matched.
     * @throws Dj_App_Core_Lib_Db_Exception
     */
    public function deleteItem($inp_params = []) {
        if (empty($inp_params['is_permanent'])) {
            $rows_affected = $this->archiveItems($inp_params);
        } else {
            $where_rec = $this->buildWhere($inp_params);
            $db_obj = $this->getDb();
            $table_name = $this->getTableName();
            $table_sql = $db_obj->quoteName($table_name);
            $sql = "DELETE FROM $table_sql" . $where_rec['sql'];
            $query_res_obj = $db_obj->query($sql, $where_rec['params']);

            if ($query_res_obj->isError()) {
                return $query_res_obj;
            }

            $rows_affected = $query_res_obj->rows_affected;
        }

        $write_params = [
            'action' => 'delete',
            'rows_affected' => $rows_affected,
            'where' => $inp_params['where'],
        ];

        $res_obj = $this->finishWrite($write_params);

        return $res_obj;
    }

    /**
     * Archives each row by itself, since each one keeps its own old values.
     * @param array $inp_params as in deleteItem()
     * @return int how many were archived
     * @throws Dj_App_Core_Lib_Db_Exception
     */
    protected function archiveItems($inp_params) {
        if (!in_array('app_deleted_data', $this->table_cols)) {
            throw new Dj_App_Core_Lib_Db_Exception('Database query error', [
                'code' => 'app.core.lib.db.cannot_archive',
                'table' => $this->table,
                'expected' => 'an app_deleted_data column, or is_permanent to delete for good',
            ]);
        }

        // Archiving a row twice would lose the values that the first time kept
        unset($inp_params['include_deleted']);

        $where_rec = $this->buildWhere($inp_params);
        $cols = array_merge([ 'id', ], $this->soft_delete_cols);
        $select_sql = $this->buildSelect($cols);
        $sql = $select_sql . $where_rec['sql'];

        $db_obj = $this->getDb();
        $conn_params = $db_obj->getConnParams();

        // Nobody can change the rows until the commit: a value written after this read would be
        // emptied without being in the archive. SQLite has no such words and locks by itself.
        if ($conn_params['driver'] != 'sqlite') {
            $sql .= ' FOR UPDATE';
        }

        $rows_affected = 0;

        try {
            $db_obj->startTransaction();
            $select_res_obj = $db_obj->query($sql, $where_rec['params']);
            $records = empty($select_res_obj->records) ? [] : $select_res_obj->records;
            $deleted_at = gmdate('Y-m-d H:i:s');

            foreach ($records as $record) {
                $deleted_data = [ 'deleted_at' => $deleted_at, ];
                $data = [];

                foreach ($this->soft_delete_cols as $col) {
                    $deleted_data[$col] = $record[$col];
                    $data[$col] = null;
                }

                // flags=0 keeps the JSON compact
                $data['app_deleted_data'] = Dj_App_String_Util::jsonEncode($deleted_data, 0);

                $update_params = [
                    'where' => [ 'id' => $record['id'], ],
                    'data' => $data,
                ];

                $update_res_obj = $this->runUpdate($update_params);

                if ($update_res_obj->isError()) {
                    throw new Dj_App_Core_Lib_Db_Exception('Database query error', [
                        'code' => 'app.core.lib.db.archive_failed',
                        'table' => $this->table,
                        'id' => $record['id'],
                        'res_obj' => $update_res_obj,
                    ]);
                }

                $rows_affected += $update_res_obj->rows_affected;
            }

            $db_obj->commitTransaction();
        } catch (Throwable $e) {
            $db_obj->rollbackTransaction();

            throw $e;
        }

        return $rows_affected;
    }

    /**
     * @param array $inp_params where, data, include_deleted, as in updateItem()
     * @return Dj_App_Result of the query
     * @throws Dj_App_Core_Lib_Db_Exception
     */
    protected function runUpdate($inp_params) {
        $where_rec = $this->buildWhere($inp_params);
        $data = $this->addTimes($inp_params['data'], [ 'updated_at', ]);

        $db_obj = $this->getDb();
        $table_name = $this->getTableName();
        $table_sql = $db_obj->quoteName($table_name);
        $sets = [];

        foreach ($data as $col => $val) {
            $col_sql = $db_obj->quoteName($col);
            $sets[] = $col_sql . ' = ?';
        }

        $sets_sql = implode(', ', $sets);
        $vals = array_values($data);
        $params = array_merge($vals, $where_rec['params']);
        $sql = "UPDATE $table_sql SET $sets_sql" . $where_rec['sql'];
        $res_obj = $db_obj->query($sql, $params);

        return $res_obj;
    }

    /**
     * The end that every write shares: it says what was written, to the caller and to listeners.
     * @param array $inp_params action, rows_affected, cols, where, id, id_hash
     * @return Dj_App_Result
     */
    protected function finishWrite($inp_params) {
        $res_obj = new Dj_App_Result();
        $rows_affected = $inp_params['rows_affected'];
        $res_obj->rows_affected = $rows_affected;

        if (empty($rows_affected)) {
            $res_obj->code = 'app.core.lib.db.not_found';
            $res_obj->msg = 'Not found.';

            return $res_obj;
        }

        $db_obj = $this->getDb();
        $cols = empty($inp_params['cols']) ? [] : $inp_params['cols'];
        $is_in_transaction = $db_obj->isInTransaction();

        // The names of the columns and not their values, which can be a password's hash or a key's. A
        // listener that needs the row loads it. Inside a transaction the write can still be undone.
        $ctx = [
            'table' => $this->table,
            'action' => $inp_params['action'],
            'cols' => $cols,
            'rows_affected' => $rows_affected,
            'is_in_transaction' => $is_in_transaction,
        ];

        foreach ([ 'id', 'id_hash', ] as $col) {
            if (!empty($inp_params[$col])) {
                $ctx[$col] = $inp_params[$col];
                $res_obj->$col = $inp_params[$col];
            } elseif (!empty($inp_params['where'][$col])) {
                $ctx[$col] = $inp_params['where'][$col];
            }
        }

        $res_obj->status = true;
        Dj_App_Hooks::doAction('app.core.lib.db.action.saved', $ctx);

        return $res_obj;
    }

    /**
     * Refuses to write a column the table doesn't name. It is not dropped quietly: a typo would lose
     * the value and still say that all is saved.
     * @param array $data
     * @return bool
     * @throws Dj_App_Core_Lib_Db_Exception
     */
    protected function checkCols($data) {
        if (empty($data)) {
            throw new Dj_App_Core_Lib_Db_Exception('Database query error', [
                'code' => 'app.core.lib.db.no_data',
                'table' => $this->table,
            ]);
        }

        $cols = array_keys($data);
        $table_cols = $this->getTableCols();
        $unknown_cols = array_diff($cols, $table_cols);

        if (!empty($unknown_cols)) {
            throw new Dj_App_Core_Lib_Db_Exception('Database query error', [
                'code' => 'app.core.lib.db.unknown_column',
                'table' => $this->table,
                'cols' => $unknown_cols,
            ]);
        }

        return true;
    }

    /**
     * Puts the current time into those of the columns that the table names and $data lacks.
     * @param array $data
     * @param array $time_cols
     * @return array
     */
    protected function addTimes($data, $time_cols) {
        $now = gmdate('Y-m-d H:i:s');

        foreach ($time_cols as $col) {
            if (empty($data[$col]) && in_array($col, $this->table_cols)) {
                $data[$col] = $now;
            }
        }

        return $data;
    }

    /**
     * @param array $cols
     * @return string
     * @throws Dj_App_Core_Lib_Db_Exception
     */
    protected function buildSelect($cols) {
        $db_obj = $this->getDb();
        $table_name = $this->getTableName();
        $table_sql = $db_obj->quoteName($table_name);

        $cols_sql = array_map([$db_obj, 'quoteName'], $cols);
        $cols_sql = implode(', ', $cols_sql);
        $sql = "SELECT $cols_sql FROM $table_sql";

        return $sql;
    }

    /**
     * Refuses to go without conditions unless the caller says that this is fine, so an update or a
     * delete whose conditions got lost never reaches the whole table.
     * @param array $inp_params where, include_deleted, as in search(); is_where_optional
     * @return array sql, params
     * @throws Dj_App_Core_Lib_Db_Exception
     */
    protected function buildWhere($inp_params) {
        $where = empty($inp_params['where']) ? [] : $inp_params['where'];
        $is_missing = empty($where) && empty($inp_params['is_where_optional']);

        if ($is_missing || !is_array($where)) {
            throw new Dj_App_Core_Lib_Db_Exception('Database query error', [
                'code' => 'app.core.lib.db.no_conditions',
                'table' => $this->table,
            ]);
        }

        $db_obj = $this->getDb();
        $cols = $this->getTableCols();
        $conditions = [];
        $params = [];

        foreach ($where as $key => $val) {
            $key_parts = explode(' ', $key, 2);
            $col = $key_parts[0];
            $operator = empty($key_parts[1]) ? '=' : $key_parts[1];

            if (!in_array($col, $cols) || !in_array($operator, self::OPERATORS)) {
                throw new Dj_App_Core_Lib_Db_Exception('Database query error', [
                    'code' => 'app.core.lib.db.invalid_condition',
                    'table' => $this->table,
                    'condition' => $key,
                ]);
            }

            $col_sql = $db_obj->quoteName($col);

            if (is_scalar($val)) {
                $conditions[] = "$col_sql $operator ?";
                $params[] = $val;
            } elseif (is_null($val) && ($operator == '=')) {
                $conditions[] = "$col_sql IS NULL";
            } elseif (is_null($val) && ($operator == '!=')) {
                $conditions[] = "$col_sql IS NOT NULL";
            } elseif (is_array($val) && ($operator == '=')) {
                // No value to match means no row, which SQL has no empty list for
                if (empty($val)) {
                    $conditions[] = '1 = 0';
                    continue;
                }

                $vals = array_values($val);
                $vals_count = count($vals);
                $marks = array_fill(0, $vals_count, '?');
                $marks_sql = implode(', ', $marks);
                $conditions[] = "$col_sql IN ($marks_sql)";
                $params = array_merge($params, $vals);
            } else {
                $value_type = gettype($val);

                throw new Dj_App_Core_Lib_Db_Exception('Database query error', [
                    'code' => 'app.core.lib.db.invalid_condition',
                    'table' => $this->table,
                    'condition' => $key,
                    'type' => $value_type,
                ]);
            }
        }

        if (empty($inp_params['include_deleted']) && in_array('app_deleted_data', $cols)) {
            $col_sql = $db_obj->quoteName('app_deleted_data');
            $conditions[] = "$col_sql IS NULL";
        }

        $sql = '';

        if (!empty($conditions)) {
            $conditions_sql = implode(' AND ', $conditions);
            $sql = ' WHERE ' . $conditions_sql;
        }

        $where_rec = [ 'sql' => $sql, 'params' => $params, ];

        return $where_rec;
    }

    /**
     * Always ends with the id, so rows with the same value keep one order from page to page.
     * @param string $order_by such as 'created_at DESC, email'
     * @return string
     * @throws Dj_App_Core_Lib_Db_Exception
     */
    protected function buildOrderBy($order_by) {
        $db_obj = $this->getDb();
        $cols = $this->getTableCols();
        $order_parts = empty($order_by) ? [] : explode(',', $order_by);
        $order_sqls = [];

        foreach ($order_parts as $order_part) {
            $order_part = Dj_App_String_Util::trim($order_part);
            $words = explode(' ', $order_part, 2);
            $col = $words[0];
            $direction = empty($words[1]) ? 'ASC' : strtoupper($words[1]);

            if (!in_array($col, $cols) || !in_array($direction, [ 'ASC', 'DESC', ])) {
                throw new Dj_App_Core_Lib_Db_Exception('Database query error', [
                    'code' => 'app.core.lib.db.invalid_order',
                    'table' => $this->table,
                    'order_by' => $order_by,
                ]);
            }

            $col_sql = $db_obj->quoteName($col);
            $order_sqls[$col] = "$col_sql $direction";
        }

        if (empty($order_sqls['id'])) {
            $order_sqls['id'] = $db_obj->quoteName('id');
        }

        $order_sql = implode(', ', $order_sqls);
        $sql = ' ORDER BY ' . $order_sql;

        return $sql;
    }
}

/**
 * The database could not do what it was asked. The message gives nothing away; the reason is in the
 * log, and getErrorCode() says which kind of failure it is.
 */
class Dj_App_Core_Lib_Db_Exception extends Dj_App_Exception {}
