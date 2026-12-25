<?php

/**
 * What the lib's test files share: the database they run on and its two tables.
 *
 * It is SQLite in memory unless the DJEBEL_APP_CORE_LIB_DB_TEST_* variables name another one, see the
 * readme. Those names are not the lib's own settings, so a run never lands in the database of a site
 * whose settings happen to be in the env. Every run has a table prefix of its own and drops only the
 * tables it made.
 */
class Dj_App_Core_Lib_Db_Test_Support {
    /**
     * @return array
     */
    public static function getConnParams() {
        $conn_params = [];

        foreach ([ 'driver', 'host', 'port', 'name', 'user', 'pass', ] as $setting) {
            $conn_params[$setting] = Dj_App_Env::getEnv('DJEBEL_APP_CORE_LIB_DB_TEST_' . $setting);
        }

        if (empty($conn_params['driver'])) {
            $conn_params['driver'] = 'sqlite';
        }

        if ($conn_params['driver'] == 'sqlite') {
            $conn_params['file'] = ':memory:';
        }

        return $conn_params;
    }

    /**
     * One connection for the whole run: SQLite's database in memory goes away with it.
     * @return Dj_App_Core_Lib_Db
     */
    public static function getDb() {
        static $db_obj = null;

        if (is_null($db_obj)) {
            $random_bytes = random_bytes(4);
            $run_id = bin2hex($random_bytes);
            $conn_params = Dj_App_Core_Lib_Db_Test_Support::getConnParams();
            $conn_params['table_prefix'] = 'dj_test_' . $run_id . '_';
            $db_obj = new Dj_App_Core_Lib_Db($conn_params);
        }

        return $db_obj;
    }

    /**
     * Makes the users table, which can archive, and the logs table, which has nothing but the text.
     * @return int how many were made
     */
    public static function createTables() {
        $db_obj = Dj_App_Core_Lib_Db_Test_Support::getDb();
        $conn_params = $db_obj->getConnParams();
        $driver = $conn_params['driver'];

        $id_sqls = [
            'mysql' => 'BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY',
            'pgsql' => 'BIGSERIAL PRIMARY KEY',
            'sqlite' => 'INTEGER PRIMARY KEY AUTOINCREMENT',
        ];

        $id_sql = $id_sqls[$driver];
        $engine_sql = $driver == 'mysql' ? 'ENGINE=InnoDB DEFAULT CHARSET=utf8mb4' : '';

        $users_sql = "id $id_sql,
            id_hash VARCHAR(40) NOT NULL UNIQUE,
            email VARCHAR(100) NULL UNIQUE,
            name VARCHAR(20) NOT NULL DEFAULT '',
            is_active SMALLINT NOT NULL DEFAULT 1,
            score DOUBLE PRECISION NULL,
            created_at TIMESTAMP NULL,
            updated_at TIMESTAMP NULL,
            app_deleted_data TEXT NULL";

        $logs_sql = "id $id_sql, id_hash VARCHAR(40) NOT NULL UNIQUE, msg VARCHAR(100) NULL";
        $created_count = 0;

        foreach ([ 'users' => $users_sql, 'logs' => $logs_sql, ] as $table => $cols_sql) {
            $table_name = $db_obj->getTableName($table);
            $table_sql = $db_obj->quoteName($table_name);
            $create_res_obj = $db_obj->query("CREATE TABLE $table_sql ($cols_sql) $engine_sql");

            if ($create_res_obj->isSuccess()) {
                $created_count++;
            }
        }

        return $created_count;
    }

    /**
     * Runs one statement on both tables.
     * @param string $statement such as DROP TABLE or DELETE FROM
     * @return int on how many it worked
     */
    public static function runOnTables($statement) {
        $db_obj = Dj_App_Core_Lib_Db_Test_Support::getDb();
        $done_count = 0;

        foreach ([ 'users', 'logs', ] as $table) {
            $table_name = $db_obj->getTableName($table);
            $table_sql = $db_obj->quoteName($table_name);
            $query_res_obj = $db_obj->query("$statement $table_sql");

            if ($query_res_obj->isSuccess()) {
                $done_count++;
            }
        }

        return $done_count;
    }
}

class Dj_App_Core_Lib_Db_Test_User extends Dj_App_Core_Lib_Db_Model {
    protected $table = 'users';
    protected $table_cols = [ 'email', 'name', 'is_active', 'score', 'created_at', 'updated_at', 'app_deleted_data', ];
    protected $soft_delete_cols = [ 'email', ];

    public function getDb() {
        $db_obj = Dj_App_Core_Lib_Db_Test_Support::getDb();

        return $db_obj;
    }
}

class Dj_App_Core_Lib_Db_Test_Log extends Dj_App_Core_Lib_Db_Model {
    protected $table = 'logs';
    protected $table_cols = [ 'msg', ];

    public function getDb() {
        $db_obj = Dj_App_Core_Lib_Db_Test_Support::getDb();

        return $db_obj;
    }
}
