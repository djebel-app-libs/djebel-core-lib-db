<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/Dj_App_Core_Lib_Db_Test_Support.php';

class Dj_App_Core_Lib_Db_Test extends TestCase {
    const PARAMS_FILTER = 'app.core.lib.db.filter.connection_params';
    const CONNECTION_FILTER = 'app.core.lib.db.filter.connection';
    const PRE_QUERY_FILTER = 'app.core.lib.db.filter.pre_query';

    // What the listeners below answer with, and what they were called with
    private $listener_answer = null;
    private $listener_calls = [];

    // filter => method, for tearDown() to take away
    private $listeners = [];

    private $backup_env = [];

    public static function setUpBeforeClass(): void {
        $created_count = Dj_App_Core_Lib_Db_Test_Support::createTables();
        Dj_App_Core_Lib_Db_Test::assertSame(2, $created_count, 'the test tables are made');
    }

    public static function tearDownAfterClass(): void {
        $dropped_count = Dj_App_Core_Lib_Db_Test_Support::runOnTables('DROP TABLE');
        Dj_App_Core_Lib_Db_Test::assertSame(2, $dropped_count, 'the test tables are dropped');
    }

    protected function setUp(): void {
        $emptied_count = Dj_App_Core_Lib_Db_Test_Support::runOnTables('DELETE FROM');
        $this->assertSame(2, $emptied_count, 'the test tables are emptied');

        // A setting comes from three names: the long one, the short one, and the key itself, under
        // which cfg() keeps what it read.
        foreach ([ 'driver', 'host', 'port', 'name', 'user', 'file', 'table_prefix', 'timeout', 'pass', ] as $setting) {
            $setting_upper = strtoupper($setting);
            $env_names = [
                'DJEBEL_APP_CORE_LIB_DB_' . $setting_upper,
                'DJEBEL_APP_DB_' . $setting_upper,
                'app.core.lib.db.' . $setting,
                'app.db.' . $setting,
            ];

            foreach ($env_names as $env_name) {
                $this->backup_env[$env_name] = getenv($env_name);
                putenv($env_name);
            }
        }
    }

    protected function tearDown(): void {
        foreach ($this->listeners as $filter => $method) {
            $is_removed = Dj_App_Hooks::removeFilter($filter, [$this, $method]);
            $this->assertTrue($is_removed, "the listener of $filter is taken away");
        }

        foreach ($this->backup_env as $env_name => $env_val) {
            $env_str = $env_val === false ? $env_name : $env_name . '=' . $env_val;
            putenv($env_str);
        }
    }

    /**
     * @param string $filter
     * @param string $method one of the answer methods below
     * @return bool
     */
    private function listenTo($filter, $method) {
        Dj_App_Hooks::addFilter($filter, [$this, $method]);
        $this->listeners[$filter] = $method;

        return true;
    }

    public function answerParams($conn_params, $ctx = []) {
        $this->listener_calls[] = $conn_params;

        if (is_array($this->listener_answer)) {
            $conn_params = array_merge($conn_params, $this->listener_answer);

            return $conn_params;
        }

        return $this->listener_answer;
    }

    public function answerCall($answer, $ctx = []) {
        $this->listener_calls[] = $ctx;

        return $this->listener_answer;
    }

    public function testGetConnParamsReadsTheSettings() {
        Dj_App_Env::set([
            'DJEBEL_APP_CORE_LIB_DB_DRIVER' => 'pgsql',
            'DJEBEL_APP_CORE_LIB_DB_HOST' => 'long.example.com',
            'DJEBEL_APP_DB_HOST' => 'short.example.com',
            'DJEBEL_APP_DB_NAME' => 'short_name',
            'DJEBEL_APP_CORE_LIB_DB_PASS' => 'my-secret-pass',
        ]);

        $db_obj = new Dj_App_Core_Lib_Db();
        $conn_params = $db_obj->getConnParams();

        $this->assertSame('pgsql', $conn_params['driver']);
        $this->assertSame('long.example.com', $conn_params['host'], 'the long name goes first');
        $this->assertSame('short_name', $conn_params['name'], 'the short name is read when there is no long one');
        $this->assertArrayNotHasKey('pass', $conn_params);

        $dump = print_r($db_obj, true);
        $this->assertStringContainsString('short_name', $dump);
        $this->assertStringNotContainsString('my-secret-pass', $dump);
    }

    public function testGetConnParamsHasDefaults() {
        $db_obj = new Dj_App_Core_Lib_Db();
        $conn_params = $db_obj->getConnParams();

        $this->assertSame('mysql', $conn_params['driver']);
        $this->assertSame('127.0.0.1', $conn_params['host']);
        $this->assertSame(Dj_App_Core_Lib_Db::DEFAULT_TIMEOUT, $conn_params['timeout']);
        $this->assertEmpty($conn_params['table_prefix']);
    }

    public function testSecondDatabaseIgnoresTheSettings() {
        Dj_App_Env::set([
            'DJEBEL_APP_CORE_LIB_DB_NAME' => 'site_db',
            'DJEBEL_APP_CORE_LIB_DB_TABLE_PREFIX' => 'site_',
        ]);

        $db_obj = new Dj_App_Core_Lib_Db([ 'driver' => 'sqlite', 'file' => ':memory:', 'pass' => 'my-secret-pass', ]);
        $conn_params = $db_obj->getConnParams();

        $this->assertEmpty($conn_params['name']);
        $this->assertEmpty($conn_params['table_prefix']);

        $dump = print_r($db_obj, true);
        $this->assertStringNotContainsString('my-secret-pass', $dump);

        // Beside the first one, not instead of it
        $first_db_obj = Dj_App_Core_Lib_Db_Test_Support::getDb();
        $first_pdo = $first_db_obj->ensureConnected();
        $second_pdo = $db_obj->ensureConnected();
        $this->assertNotSame($first_pdo, $second_pdo);
    }

    public function testConnectionParamsFilterChangesTheParams() {
        $this->listener_answer = [ 'table_prefix' => 'other_', ];
        $this->listenTo(self::PARAMS_FILTER, 'answerParams');

        $db_obj = new Dj_App_Core_Lib_Db([ 'driver' => 'sqlite', 'file' => ':memory:', 'pass' => 'my-secret-pass', ]);
        $table_name = $db_obj->getTableName('users');
        $db_obj->getTableName('logs');

        $this->assertSame('other_users', $table_name);
        $this->assertCount(1, $this->listener_calls, 'read once');
        $this->assertArrayNotHasKey('pass', $this->listener_calls[0], 'a listener never sees the password');
    }

    public function testConnectionParamsFilterValueIsChecked() {
        $this->listenTo(self::PARAMS_FILTER, 'answerParams');

        $bad_answers = [
            'not an array' => 'garbage',
            'nothing' => null,
            'a password' => [ 'pass' => 'other', ],
            'a typo' => [ 'table_prefx' => 'other_', ],
        ];

        foreach ($bad_answers as $label => $bad_answer) {
            $this->listener_answer = $bad_answer;
            $db_obj = new Dj_App_Core_Lib_Db([ 'driver' => 'sqlite', 'file' => ':memory:', ]);

            try {
                $db_obj->getConnParams();
                $this->fail("accepted: $label");
            } catch (Dj_App_Core_Lib_Db_Exception $e) {
                $this->assertSame('app.core.lib.db.invalid_filter_value', $e->getErrorCode(), $label);
            }
        }
    }

    public function testEnsureConnectedRefusesBadParams() {
        $cases = [
            'app.core.lib.db.unsupported_driver' => [
                [ 'driver' => 'oracle', ],
            ],
            'app.core.lib.db.invalid_port' => [
                [ 'driver' => 'mysql', 'port' => '0', ],
                [ 'driver' => 'mysql', 'port' => '65536', ],
                [ 'driver' => 'mysql', 'port' => '3306;dbname=other', ],
                [ 'driver' => 'mysql', 'port' => 'abc', ],
            ],
            'app.core.lib.db.invalid_file' => [
                [ 'driver' => 'sqlite', ],
                [ 'driver' => 'sqlite', 'file' => 'site.sqlite', ],
                [ 'driver' => 'sqlite', 'file' => './data/site.sqlite', ],
            ],
        ];

        foreach ($cases as $code => $params_list) {
            foreach ($params_list as $conn_params) {
                $label = json_encode($conn_params);
                $db_obj = new Dj_App_Core_Lib_Db($conn_params);

                try {
                    $db_obj->ensureConnected();
                    $this->fail("accepted: $label");
                } catch (Dj_App_Core_Lib_Db_Exception $e) {
                    $this->assertSame($code, $e->getErrorCode(), $label);
                }
            }
        }
    }

    public function testConnectsAtTheFirstQueryAndOnlyOnce() {
        $this->listenTo(self::CONNECTION_FILTER, 'answerCall');

        $db_obj = new Dj_App_Core_Lib_Db([ 'driver' => 'sqlite', 'file' => ':memory:', ]);
        $db_obj->getTableName('users');
        $db_obj->quoteName('users');
        $this->assertCount(0, $this->listener_calls, 'nothing connects before a query');

        $query_res_obj = $db_obj->query('SELECT 1 AS one');
        $this->assertTrue($query_res_obj->isSuccess());
        $this->assertCount(1, $this->listener_calls);

        $first_pdo = $db_obj->ensureConnected();
        $second_pdo = $db_obj->ensureConnected();
        $this->assertSame($first_pdo, $second_pdo);
        $this->assertCount(1, $this->listener_calls, 'the connection is kept');
    }

    public function testConnectionFilterHandsOverAConnection() {
        $pdo = new PDO('sqlite::memory:');
        $is_silent = $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_SILENT);
        $this->assertTrue($is_silent);
        $this->listener_answer = $pdo;
        $this->listenTo(self::CONNECTION_FILTER, 'answerCall');

        $db_obj = new Dj_App_Core_Lib_Db([ 'driver' => 'sqlite', 'file' => ':memory:', 'pass' => 'my-secret-pass', ]);
        $used_pdo = $db_obj->ensureConnected();
        $this->assertSame($pdo, $used_pdo);
        $this->assertArrayNotHasKey('pass', $this->listener_calls[0]['conn_params']);

        // A failure is thrown also when the owner of the connection had that switched off
        $this->expectException(Dj_App_Core_Lib_Db_Exception::class);
        $db_obj->query('SELECT nothing FROM nowhere');
    }

    public function testConnectionFilterValueIsChecked() {
        $this->listenTo(self::CONNECTION_FILTER, 'answerCall');

        $sqlite_pdo = new PDO('sqlite::memory:');
        $cases = [
            [ 'garbage', 'sqlite', 'app.core.lib.db.invalid_filter_value', ],
            [ false, 'sqlite', 'app.core.lib.db.invalid_filter_value', ],
            [ $sqlite_pdo, 'mysql', 'app.core.lib.db.driver_mismatch', ],
        ];

        foreach ($cases as $case) {
            list($answer, $driver, $code) = $case;
            $this->listener_answer = $answer;
            $db_obj = new Dj_App_Core_Lib_Db([ 'driver' => $driver, 'file' => ':memory:', ]);

            try {
                $db_obj->ensureConnected();
                $this->fail("accepted, instead of $code");
            } catch (Dj_App_Core_Lib_Db_Exception $e) {
                $this->assertSame($code, $e->getErrorCode());
            }
        }
    }

    /**
     * Port 1 answers nobody, so this needs no server.
     */
    public function testFailedConnectionNamesNoSettings() {
        $db_obj = new Dj_App_Core_Lib_Db([
            'driver' => 'mysql',
            'host' => '127.0.0.1',
            'port' => '1',
            'name' => 'my_db_name',
            'user' => 'my_db_user',
            'pass' => 'my-secret-pass',
        ]);

        try {
            $db_obj->query('SELECT 1');
            $this->fail('connected to a port that nobody listens on');
        } catch (Dj_App_Core_Lib_Db_Exception $e) {
            $this->assertSame('app.core.lib.db.connection_failed', $e->getErrorCode());

            $exc_data = $e->getData();
            $exc_data_str = json_encode($exc_data);
            $exc_str = $e->getMessage() . $exc_data_str . $e->getTraceAsString();

            foreach ([ '127.0.0.1', 'my_db_name', 'my_db_user', 'my-secret-pass', ] as $setting) {
                $this->assertStringNotContainsString($setting, $exc_str);
            }

            $prev_exc = $e->getPrevious();
            $this->assertNull($prev_exc, "PDO's own exception is not passed on");
        }
    }

    public function testPreQueryFilterAnswersWithoutConnecting() {
        $answer_res_obj = new Dj_App_Result();
        $answer_res_obj->status = true;
        $answer_res_obj->records = [ [ 'id' => 5, ], ];
        $this->listener_answer = $answer_res_obj;
        $this->listenTo(self::PRE_QUERY_FILTER, 'answerCall');

        // It could not connect if it tried
        $db_obj = new Dj_App_Core_Lib_Db([ 'driver' => 'mysql', 'port' => '1', 'pass' => 'my-secret-pass', ]);
        $query_res_obj = $db_obj->query('SELECT id FROM users WHERE name = ?', [ 'Maria', ]);

        $this->assertSame($answer_res_obj, $query_res_obj);

        $ctx = $this->listener_calls[0];
        $this->assertSame('SELECT id FROM users WHERE name = ?', $ctx['sql']);
        $this->assertSame([ 'Maria', ], $ctx['params']);
        $this->assertArrayNotHasKey('pass', $ctx['conn_params']);
    }

    public function testPreQueryFilterValueIsChecked() {
        $this->listenTo(self::PRE_QUERY_FILTER, 'answerCall');
        $db_obj = new Dj_App_Core_Lib_Db([ 'driver' => 'sqlite', 'file' => ':memory:', ]);

        foreach ([ 'garbage', false, [], ] as $bad_answer) {
            $this->listener_answer = $bad_answer;

            try {
                $db_obj->query('SELECT 1');
                $this->fail('accepted an answer that is no Result');
            } catch (Dj_App_Core_Lib_Db_Exception $e) {
                $this->assertSame('app.core.lib.db.invalid_filter_value', $e->getErrorCode());
            }
        }
    }

    public function testQueryGivesValuesBackAsTheyWere() {
        $user_obj = Dj_App_Core_Lib_Db_Test_User::getInstance();
        $db_obj = Dj_App_Core_Lib_Db_Test_Support::getDb();
        $table_name = $db_obj->getTableName('users');
        $table_sql = $db_obj->quoteName($table_name);

        $names = [
            'Мария Иванова',
            '👵🏻 emoji',
            "O'Brien; -- \" `",
            "x' OR '1'='1",
            '%_\\',
            '0',
            '',
        ];

        foreach ($names as $name) {
            $insert_res_obj = $user_obj->insertItem([ 'name' => $name, ]);
            $this->assertTrue($insert_res_obj->isSuccess());

            $query_res_obj = $db_obj->query("SELECT name FROM $table_sql WHERE name = ?", [ $name, ]);
            $this->assertSame([ [ 'name' => $name, ], ], $query_res_obj->records);
        }

        // The same with marks that have names
        $query_res_obj = $db_obj->query("SELECT name FROM $table_sql WHERE name = :name", [ 'name' => 'Мария Иванова', ]);
        $this->assertCount(1, $query_res_obj->records);
    }

    /**
     * MySQL compares a number with a text column as numbers, where every text that starts with no
     * digit is 0. A key or a hash looked up with a 0 would then match the first row there is.
     */
    public function testQueryNeverMatchesANumberWithAText() {
        $user_obj = Dj_App_Core_Lib_Db_Test_User::getInstance();
        $insert_res_obj = $user_obj->insertItem([ 'name' => 'Maria', ]);
        $this->assertTrue($insert_res_obj->isSuccess());

        $db_obj = Dj_App_Core_Lib_Db_Test_Support::getDb();
        $table_name = $db_obj->getTableName('users');
        $table_sql = $db_obj->quoteName($table_name);

        foreach ([ 0, false, 0.0, ] as $val) {
            $query_res_obj = $db_obj->query("SELECT id FROM $table_sql WHERE name = ?", [ $val, ]);
            $this->assertTrue($query_res_obj->isSuccess());
            $this->assertEmpty($query_res_obj->records);
        }
    }

    public function testQueryTakesNumbersForLimits() {
        $user_obj = Dj_App_Core_Lib_Db_Test_User::getInstance();

        foreach ([ 'a', 'b', 'c', ] as $name) {
            $insert_res_obj = $user_obj->insertItem([ 'name' => $name, ]);
            $this->assertTrue($insert_res_obj->isSuccess());
        }

        $db_obj = Dj_App_Core_Lib_Db_Test_Support::getDb();
        $table_name = $db_obj->getTableName('users');
        $table_sql = $db_obj->quoteName($table_name);
        $query_res_obj = $db_obj->query("SELECT name FROM $table_sql ORDER BY name LIMIT ? OFFSET ?", [ 1, 1, ]);

        $this->assertSame([ [ 'name' => 'b', ], ], $query_res_obj->records);
    }

    public function testQueryRefusesOtherTypes() {
        $db_obj = Dj_App_Core_Lib_Db_Test_Support::getDb();

        foreach ([ [ 'a', ], new stdClass(), NAN, INF, ] as $bad_val) {
            try {
                $db_obj->query('SELECT ?', [ $bad_val, ]);
                $this->fail('accepted a value it can not store');
            } catch (Dj_App_Core_Lib_Db_Exception $e) {
                $this->assertSame('app.core.lib.db.invalid_value', $e->getErrorCode());
            }
        }
    }

    public function testQuerySaysThatAValueIsTaken() {
        $db_obj = Dj_App_Core_Lib_Db_Test_Support::getDb();
        $table_name = $db_obj->getTableName('users');
        $table_sql = $db_obj->quoteName($table_name);
        $sql = "INSERT INTO $table_sql (id_hash, name) VALUES (?, ?)";

        $first_res_obj = $db_obj->query($sql, [ 'same', 'Maria', ]);
        $this->assertTrue($first_res_obj->isSuccess());
        $this->assertSame(1, $first_res_obj->rows_affected);

        $second_res_obj = $db_obj->query($sql, [ 'same', 'Ivan', ]);
        $this->assertTrue($second_res_obj->isError());
        $this->assertSame('app.core.lib.db.duplicate', $second_res_obj->code);
        $this->assertSame(0, $second_res_obj->rows_affected);

        // Another broken constraint is no duplicate: name can not be NULL
        try {
            $db_obj->query($sql, [ 'other', null, ]);
            $this->fail('stored a NULL where the column forbids it');
        } catch (Dj_App_Core_Lib_Db_Exception $e) {
            $this->assertSame('app.core.lib.db.query_failed', $e->getErrorCode());
        }
    }

    public function testQueryThrowsWithoutTheDriversWords() {
        $db_obj = Dj_App_Core_Lib_Db_Test_Support::getDb();

        try {
            $db_obj->query('SELECT nothing FROM nowhere WHERE a = ?', [ 'my-secret-value', ]);
            $this->fail('read a table that does not exist');
        } catch (Dj_App_Core_Lib_Db_Exception $e) {
            $exc_data = $e->getData();
            $exc_data_str = json_encode($exc_data);

            $this->assertSame('Database query error', $e->getMessage());
            $this->assertSame('app.core.lib.db.query_failed', $e->getErrorCode());
            $this->assertStringContainsString('nowhere', $exc_data['sql']);
            $this->assertStringNotContainsString('my-secret-value', $exc_data_str);
        }
    }

    /**
     * A row can hold a password's hash or a key, and more people read a log than a database.
     */
    public function testFailedQueryLogsNoRow() {
        $db_obj = Dj_App_Core_Lib_Db_Test_Support::getDb();
        $table_name = $db_obj->getTableName('users');
        $table_sql = $db_obj->quoteName($table_name);

        $log_file = Dj_App_Log::file();
        $log_size = is_file($log_file) ? filesize($log_file) : 0;

        try {
            $db_obj->query("INSERT INTO $table_sql (id_hash, name) VALUES (?, ?)", [ 'my-secret-hash', null, ]);
            $this->fail('stored a NULL where the column forbids it');
        } catch (Dj_App_Core_Lib_Db_Exception $e) {
            $this->assertSame('app.core.lib.db.query_failed', $e->getErrorCode());
        }

        $logged = file_get_contents($log_file, false, null, $log_size);

        if (empty($logged)) {
            $this->fail('the failure is not in the log');
        }

        $this->assertStringContainsString('app.core.lib.db.query_failed', $logged);
        $this->assertStringContainsString($table_name, $logged);
        $this->assertStringNotContainsString('my-secret-hash', $logged);
    }

    /**
     * MySQL cuts it to the column's size and only warns, when its server is not set to be strict.
     */
    public function testQueryNeverCutsAValueShort() {
        $db_obj = Dj_App_Core_Lib_Db_Test_Support::getDb();
        $conn_params = $db_obj->getConnParams();

        if ($conn_params['driver'] == 'sqlite') {
            $this->markTestSkipped('SQLite has no column sizes');
        }

        $long_name = str_repeat('a', 21);
        $user_obj = Dj_App_Core_Lib_Db_Test_User::getInstance();

        $this->expectException(Dj_App_Core_Lib_Db_Exception::class);
        $user_obj->insertItem([ 'name' => $long_name, ]);
    }

    public function testConnectionTimeIsUtc() {
        $db_obj = Dj_App_Core_Lib_Db_Test_Support::getDb();
        $query_res_obj = $db_obj->query('SELECT CURRENT_TIMESTAMP AS db_time');
        $records = $query_res_obj->records;
        $db_time_str = substr($records[0]['db_time'], 0, 19);
        $db_time = strtotime($db_time_str . ' UTC');
        $now = time();

        $this->assertEqualsWithDelta($now, $db_time, 5);
    }

    public function testQuoteNameRefusesWhatIsNoName() {
        $db_obj = Dj_App_Core_Lib_Db_Test_Support::getDb();
        $long_name = str_repeat('a', 65);

        foreach ([ '', 'a b', 'a`b', 'a"b', "a\n", 'users;', 'a.b', null, [ 'a', ], $long_name, ] as $bad_name) {
            $label = json_encode($bad_name);

            try {
                $db_obj->quoteName($bad_name);
                $this->fail("accepted: $label");
            } catch (Dj_App_Core_Lib_Db_Exception $e) {
                $this->assertSame('app.core.lib.db.invalid_name', $e->getErrorCode(), $label);
            }
        }
    }

    /**
     * How many rows the users table has, read past the model.
     * @return int
     */
    private function countUsers() {
        $db_obj = Dj_App_Core_Lib_Db_Test_Support::getDb();
        $table_name = $db_obj->getTableName('users');
        $table_sql = $db_obj->quoteName($table_name);
        $query_res_obj = $db_obj->query("SELECT COUNT(*) AS cnt FROM $table_sql");
        $records = $query_res_obj->records;
        $cnt = (int) $records[0]['cnt'];

        return $cnt;
    }

    public function testCommitTransactionKeepsTheWork() {
        $db_obj = Dj_App_Core_Lib_Db_Test_Support::getDb();
        $user_obj = Dj_App_Core_Lib_Db_Test_User::getInstance();

        $this->assertFalse($db_obj->isInTransaction());
        $this->assertSame(1, $db_obj->startTransaction());
        $this->assertTrue($db_obj->isInTransaction());

        $insert_res_obj = $user_obj->insertItem([ 'name' => 'outer', ]);
        $this->assertTrue($insert_res_obj->isSuccess());

        $this->assertSame(2, $db_obj->startTransaction(), 'one inside the other');
        $insert_res_obj = $user_obj->insertItem([ 'name' => 'inner', ]);
        $this->assertTrue($insert_res_obj->isSuccess());
        $this->assertSame(1, $db_obj->commitTransaction());

        $pdo = $db_obj->ensureConnected();
        $this->assertTrue($pdo->inTransaction(), 'the inner commit leaves it open');

        $this->assertSame(0, $db_obj->commitTransaction());
        $this->assertFalse($pdo->inTransaction());
        $this->assertSame(2, $this->countUsers());
    }

    public function testRollbackTransactionUndoesTheWork() {
        $db_obj = Dj_App_Core_Lib_Db_Test_Support::getDb();
        $user_obj = Dj_App_Core_Lib_Db_Test_User::getInstance();

        $this->assertSame(1, $db_obj->startTransaction());
        $insert_res_obj = $user_obj->insertItem([ 'name' => 'outer', ]);
        $this->assertTrue($insert_res_obj->isSuccess());

        $this->assertSame(2, $db_obj->startTransaction());
        $insert_res_obj = $user_obj->insertItem([ 'name' => 'inner', ]);
        $this->assertTrue($insert_res_obj->isSuccess());
        $this->assertSame(1, $db_obj->commitTransaction());

        $this->assertSame(0, $db_obj->rollbackTransaction());
        $this->assertSame(0, $this->countUsers(), 'the committed inner part goes too');
        $this->assertSame(0, $db_obj->rollbackTransaction(), 'with none open it does nothing');
    }

    /**
     * The outer method did not notice that the inner one gave up. Half of the work is never kept.
     */
    public function testCommitTransactionRefusesAfterAnInnerRollback() {
        $db_obj = Dj_App_Core_Lib_Db_Test_Support::getDb();
        $user_obj = Dj_App_Core_Lib_Db_Test_User::getInstance();

        $this->assertSame(1, $db_obj->startTransaction());
        $insert_res_obj = $user_obj->insertItem([ 'name' => 'outer', ]);
        $this->assertTrue($insert_res_obj->isSuccess());

        $this->assertSame(2, $db_obj->startTransaction());
        $this->assertSame(1, $db_obj->rollbackTransaction());

        try {
            $db_obj->commitTransaction();
            $this->fail('kept the outer half');
        } catch (Dj_App_Core_Lib_Db_Exception $e) {
            $this->assertSame('app.core.lib.db.transaction_rolled_back', $e->getErrorCode());
        }

        $this->assertFalse($db_obj->isInTransaction());
        $this->assertSame(0, $this->countUsers());

        // The next one starts clean
        $this->assertSame(1, $db_obj->startTransaction());
        $insert_res_obj = $user_obj->insertItem([ 'name' => 'next', ]);
        $this->assertTrue($insert_res_obj->isSuccess());
        $this->assertSame(0, $db_obj->commitTransaction());
        $this->assertSame(1, $this->countUsers());
    }

    public function testCommitTransactionNeedsAStart() {
        $db_obj = Dj_App_Core_Lib_Db_Test_Support::getDb();

        $this->expectException(Dj_App_Core_Lib_Db_Exception::class);
        $db_obj->commitTransaction();
    }
}
