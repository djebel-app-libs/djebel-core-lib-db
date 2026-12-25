<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/Dj_App_Core_Lib_Db_Test_Support.php';

class Dj_App_Core_Lib_Db_Model_Test extends TestCase {
    const SAVED_ACTION = 'app.core.lib.db.action.saved';
    const PRE_QUERY_FILTER = 'app.core.lib.db.filter.pre_query';

    // What onSaved() was called with
    private $saved_calls = [];

    private $is_listening = false;

    // What came of the change that changeBeforeAnUpdate() tried
    private $change_outcome = '';

    public static function setUpBeforeClass(): void {
        $created_count = Dj_App_Core_Lib_Db_Test_Support::createTables();
        Dj_App_Core_Lib_Db_Model_Test::assertSame(2, $created_count, 'the test tables are made');
    }

    public static function tearDownAfterClass(): void {
        $dropped_count = Dj_App_Core_Lib_Db_Test_Support::runOnTables('DROP TABLE');
        Dj_App_Core_Lib_Db_Model_Test::assertSame(2, $dropped_count, 'the test tables are dropped');
    }

    protected function setUp(): void {
        $emptied_count = Dj_App_Core_Lib_Db_Test_Support::runOnTables('DELETE FROM');
        $this->assertSame(2, $emptied_count, 'the test tables are emptied');
    }

    protected function tearDown(): void {
        if ($this->is_listening) {
            $is_removed = Dj_App_Hooks::removeAction(self::SAVED_ACTION, [$this, 'onSaved']);
            $this->assertTrue($is_removed, 'the listener is taken away');
        }
    }

    public function onSaved($ctx = []) {
        $this->saved_calls[] = $ctx;
    }

    /**
     * @return bool
     */
    private function listenToSaved() {
        Dj_App_Hooks::addAction(self::SAVED_ACTION, [$this, 'onSaved']);
        $this->is_listening = true;

        return true;
    }

    /**
     * @param array $names one user for each
     * @return array name => id
     */
    private function insertUsers($names) {
        $user_obj = Dj_App_Core_Lib_Db_Test_User::getInstance();
        $ids = [];

        foreach ($names as $name) {
            $insert_res_obj = $user_obj->insertItem([ 'name' => $name, 'email' => $name . '@example.com', ]);
            $this->assertTrue($insert_res_obj->isSuccess(), 'the user is added');
            $ids[$name] = $insert_res_obj->id;
        }

        return $ids;
    }

    /**
     * @param array $inp_params as in search()
     * @return string the names found, such as 'a,b'
     */
    private function searchNames($inp_params) {
        $user_obj = Dj_App_Core_Lib_Db_Test_User::getInstance();
        $search_res_obj = $user_obj->search($inp_params);
        $this->assertTrue($search_res_obj->isSuccess());
        $names = array_column($search_res_obj->records, 'name');
        $names_str = implode(',', $names);

        return $names_str;
    }

    public function testGetInstanceIsOnePerTable() {
        $user_obj = Dj_App_Core_Lib_Db_Test_User::getInstance();
        $log_obj = Dj_App_Core_Lib_Db_Test_Log::getInstance();
        $second_user_obj = Dj_App_Core_Lib_Db_Test_User::getInstance();

        $this->assertInstanceOf('Dj_App_Core_Lib_Db_Test_User', $user_obj);
        $this->assertInstanceOf('Dj_App_Core_Lib_Db_Test_Log', $log_obj);
        $this->assertSame($user_obj, $second_user_obj);
    }

    public function testGetTableColsAlwaysHasTheIds() {
        $log_obj = Dj_App_Core_Lib_Db_Test_Log::getInstance();
        $cols = $log_obj->getTableCols();

        $this->assertSame([ 'id', 'id_hash', 'msg', ], $cols);
    }

    public function testInsertItemReturnsTheIds() {
        $user_obj = Dj_App_Core_Lib_Db_Test_User::getInstance();
        $insert_res_obj = $user_obj->insertItem([ 'name' => 'Maria', 'is_active' => false, 'score' => 1.5, ]);

        $this->assertTrue($insert_res_obj->isSuccess());
        $this->assertSame(1, $insert_res_obj->rows_affected);
        $this->assertGreaterThan(0, $insert_res_obj->id);
        $this->assertMatchesRegularExpression('#^[a-f\d]{20}$#', $insert_res_obj->id_hash);

        $fetch_res_obj = $user_obj->fetchItem([ 'where' => [ 'id_hash' => $insert_res_obj->id_hash, ], ]);
        $user = $fetch_res_obj->item;

        $this->assertEquals($insert_res_obj->id, $user['id']);
        $this->assertSame('Maria', $user['name']);
        $this->assertEquals(0, $user['is_active'], 'false is stored as 0');
        $this->assertEquals(1.5, $user['score']);
        $this->assertNull($user['email']);

        $second_res_obj = $user_obj->insertItem([ 'name' => 'Maria', ]);
        $this->assertNotSame($insert_res_obj->id_hash, $second_res_obj->id_hash);
        $this->assertGreaterThan($insert_res_obj->id, $second_res_obj->id);

        // Ids that are given are kept and reported, such as when rows are copied over
        $given_id = $second_res_obj->id + 1000;
        $third_res_obj = $user_obj->insertItem([ 'id' => $given_id, 'id_hash' => 'given', 'name' => 'Maria', ]);
        $this->assertSame($given_id, $third_res_obj->id);
        $this->assertSame('given', $third_res_obj->id_hash);
    }

    public function testInsertItemFillsInTheTimes() {
        $user_obj = Dj_App_Core_Lib_Db_Test_User::getInstance();
        $insert_res_obj = $user_obj->insertItem([ 'name' => 'now', ]);
        $fetch_res_obj = $user_obj->fetchItem([ 'where' => [ 'id' => $insert_res_obj->id, ], ]);
        $user = $fetch_res_obj->item;
        $now = time();

        foreach ([ 'created_at', 'updated_at', ] as $col) {
            $col_time = strtotime($user[$col] . ' UTC');
            $this->assertEqualsWithDelta($now, $col_time, 5, $col);
        }

        // One that is given is kept
        $insert_res_obj = $user_obj->insertItem([ 'name' => 'old', 'created_at' => '2020-01-02 03:04:05', ]);
        $fetch_res_obj = $user_obj->fetchItem([ 'where' => [ 'id' => $insert_res_obj->id, ], ]);
        $this->assertSame('2020-01-02 03:04:05', $fetch_res_obj->item['created_at']);

        // A table without them is left alone
        $log_obj = Dj_App_Core_Lib_Db_Test_Log::getInstance();
        $insert_res_obj = $log_obj->insertItem([ 'msg' => 'hello', ]);
        $this->assertTrue($insert_res_obj->isSuccess());
    }

    public function testInsertItemSaysThatAValueIsTaken() {
        $this->insertUsers([ 'maria', ]);
        $user_obj = Dj_App_Core_Lib_Db_Test_User::getInstance();
        $insert_res_obj = $user_obj->insertItem([ 'name' => 'other', 'email' => 'maria@example.com', ]);

        $this->assertTrue($insert_res_obj->isError());
        $this->assertSame('app.core.lib.db.duplicate', $insert_res_obj->code);
        $this->assertNotEmpty($insert_res_obj->msg);
    }

    public function testWritesRefuseUnknownColumns() {
        $ids = $this->insertUsers([ 'maria', ]);
        $user_obj = Dj_App_Core_Lib_Db_Test_User::getInstance();
        $where = [ 'id' => $ids['maria'], ];

        $cases = [
            'app.core.lib.db.unknown_column' => [ 'name' => 'x', 'is_admin' => 1, ],
            'app.core.lib.db.no_data' => [],
        ];

        foreach ($cases as $code => $data) {
            try {
                $user_obj->insertItem($data);
                $this->fail("insertItem() accepted: $code");
            } catch (Dj_App_Core_Lib_Db_Exception $e) {
                $this->assertSame($code, $e->getErrorCode());
            }

            try {
                $user_obj->updateItem([ 'where' => $where, 'data' => $data, ]);
                $this->fail("updateItem() accepted: $code");
            } catch (Dj_App_Core_Lib_Db_Exception $e) {
                $this->assertSame($code, $e->getErrorCode());
            }
        }

        $names = $this->searchNames([]);
        $this->assertSame('maria', $names, 'nothing was written');
    }

    public function testSearchConditions() {
        $user_obj = Dj_App_Core_Lib_Db_Test_User::getInstance();
        $scores = [ 'a' => 1, 'b' => 2, 'c' => 3, 'd' => null, ];

        foreach ($scores as $name => $score) {
            $is_active = $name != 'b';
            $insert_res_obj = $user_obj->insertItem([ 'name' => $name, 'score' => $score, 'is_active' => $is_active, ]);
            $this->assertTrue($insert_res_obj->isSuccess());
        }

        $cases = [
            [ [ 'name' => 'b', ], 'b', ],
            [ [ 'name =' => 'b', ], 'b', ],
            [ [ 'name !=' => 'b', ], 'a,c,d', ],
            [ [ 'score >' => 1, ], 'b,c', ],
            [ [ 'score >=' => 1, 'score <' => 3, ], 'a,b', ],
            [ [ 'score <=' => 2, ], 'a,b', ],
            [ [ 'name' => [ 'a', 'c', 'x', ], ], 'a,c', ],
            [ [ 'name' => [], ], '', ],
            [ [ 'score' => null, ], 'd', ],
            [ [ 'score !=' => null, ], 'a,b,c', ],
            [ [ 'is_active' => true, 'score >' => 1, ], 'c', ],
            [ [ 'is_active' => false, ], 'b', ],
            [ [ 'name' => '', ], '', ],
            [ [ 'name' => "x' OR '1'='1", ], '', ],
            [ [], 'a,b,c,d', ],
        ];

        foreach ($cases as $case) {
            list($where, $expected_names) = $case;
            $names = $this->searchNames([ 'where' => $where, ]);
            $label = json_encode($where);
            $this->assertSame($expected_names, $names, $label);
        }
    }

    public function testSearchRefusesWhatItDoesNotKnow() {
        $user_obj = Dj_App_Core_Lib_Db_Test_User::getInstance();

        $cases = [
            'an unknown column' => [ 'where' => [ 'is_admin' => 1, ], ],
            'a column with SQL behind it' => [ 'where' => [ 'name = 1 OR 1' => 1, ], ],
            'an unknown operator' => [ 'where' => [ 'name LIKE' => '%', ], ],
            'a list of values without columns' => [ 'where' => [ 'maria', ], ],
            'a text instead of conditions' => [ 'where' => 'name = 1', ],
            'an object as a value' => [ 'where' => [ 'name' => new stdClass(), ], ],
            'nothing to be above of' => [ 'where' => [ 'score >' => null, ], ],
            'a list to be other than' => [ 'where' => [ 'name !=' => [ 'a', ], ], ],
            'an unknown column to sort by' => [ 'order_by' => 'is_admin', ],
            'SQL to sort by' => [ 'order_by' => 'name; DROP TABLE users', ],
        ];

        $known_codes = [ 'app.core.lib.db.invalid_condition', 'app.core.lib.db.no_conditions', 'app.core.lib.db.invalid_order', ];

        foreach ($cases as $label => $inp_params) {
            try {
                $user_obj->search($inp_params);
                $this->fail("accepted: $label");
            } catch (Dj_App_Core_Lib_Db_Exception $e) {
                $error_code = $e->getErrorCode();
                $this->assertContains($error_code, $known_codes, $label);
            }
        }
    }

    public function testSearchPages() {
        $this->insertUsers([ 'a', 'b', 'c', 'd', 'e', ]);
        $user_obj = Dj_App_Core_Lib_Db_Test_User::getInstance();

        $cases = [
            [ [ 'limit' => 2, ], 'a,b', true, ],
            [ [ 'limit' => 2, 'offset' => 2, ], 'c,d', true, ],
            [ [ 'limit' => 2, 'offset' => 4, ], 'e', false, ],
            [ [ 'limit' => 5, ], 'a,b,c,d,e', false, ],
            [ [ 'limit' => 2, 'offset' => -1, ], 'a,b', true, ],
            [ [ 'limit' => 2, 'offset' => 10, ], '', false, ],
        ];

        foreach ($cases as $case) {
            list($inp_params, $expected_names, $has_next_page) = $case;
            $label = json_encode($inp_params);
            $search_res_obj = $user_obj->search($inp_params);
            $names = array_column($search_res_obj->records, 'name');
            $names_str = implode(',', $names);

            $this->assertSame($expected_names, $names_str, $label);
            $this->assertSame($has_next_page, $search_res_obj->has_next_page, $label);
        }
    }

    public function testSearchNeverReturnsTheWholeTable() {
        $user_obj = Dj_App_Core_Lib_Db_Test_User::getInstance();
        $db_obj = Dj_App_Core_Lib_Db_Test_Support::getDb();
        $this->assertSame(1, $db_obj->startTransaction());

        for ($i = 0; $i < 101; $i++) {
            $insert_res_obj = $user_obj->insertItem([ 'name' => 'user', ]);
            $this->assertTrue($insert_res_obj->isSuccess());
        }

        $this->assertSame(0, $db_obj->commitTransaction());

        $cases = [
            [ [], 20, ],
            [ [ 'limit' => 0, ], 20, ],
            [ [ 'limit' => -5, ], 20, ],
            [ [ 'limit' => 'all', ], 20, ],
            [ [ 'limit' => 100, ], 100, ],
            [ [ 'limit' => 1000000, ], 100, ],
        ];

        foreach ($cases as $case) {
            list($inp_params, $expected_limit) = $case;
            $label = json_encode($inp_params);
            $search_res_obj = $user_obj->search($inp_params);

            $this->assertCount($expected_limit, $search_res_obj->records, $label);
            $this->assertSame($expected_limit, $search_res_obj->limit, $label);
            $this->assertTrue($search_res_obj->has_next_page, $label);
        }
    }

    public function testSearchOrder() {
        $user_obj = Dj_App_Core_Lib_Db_Test_User::getInstance();
        $scores = [ 'b' => 1, 'a' => 1, 'c' => 2, ];

        foreach ($scores as $name => $score) {
            $insert_res_obj = $user_obj->insertItem([ 'name' => $name, 'score' => $score, ]);
            $this->assertTrue($insert_res_obj->isSuccess());
        }

        $cases = [
            '' => 'b,a,c',
            'name' => 'a,b,c',
            'name desc' => 'c,b,a',
            'score DESC, name ASC' => 'c,a,b',
            'score' => 'b,a,c',
            'id DESC' => 'c,a,b',
        ];

        foreach ($cases as $order_by => $expected_names) {
            $names = $this->searchNames([ 'order_by' => $order_by, ]);
            $this->assertSame($expected_names, $names, "order_by: $order_by");
        }
    }

    public function testFetchItem() {
        $this->insertUsers([ 'maria', 'ivan', ]);
        $user_obj = Dj_App_Core_Lib_Db_Test_User::getInstance();

        $fetch_res_obj = $user_obj->fetchItem([ 'where' => [ 'email' => 'ivan@example.com', ], ]);
        $this->assertTrue($fetch_res_obj->isSuccess());
        $this->assertSame('ivan', $fetch_res_obj->item['name']);

        // An empty value is looked for as it is. Left out, it would find the first row there is.
        foreach ([ 'nobody@example.com', '', 0, false, ] as $email) {
            $fetch_res_obj = $user_obj->fetchItem([ 'where' => [ 'email' => $email, ], ]);
            $this->assertTrue($fetch_res_obj->isError());
            $this->assertSame('app.core.lib.db.not_found', $fetch_res_obj->code);
            $this->assertEmpty($fetch_res_obj->item);
        }
    }

    public function testUpdateItemChangesOnlyWhatMatches() {
        $ids = $this->insertUsers([ 'maria', 'ivan', ]);
        $user_obj = Dj_App_Core_Lib_Db_Test_User::getInstance();

        $update_params = [
            'where' => [ 'id' => $ids['maria'], ],
            'data' => [ 'name' => 'Мария', 'updated_at' => '2020-01-02 03:04:05', ],
        ];

        $update_res_obj = $user_obj->updateItem($update_params);
        $this->assertTrue($update_res_obj->isSuccess());
        $this->assertSame(1, $update_res_obj->rows_affected);
        $names = $this->searchNames([]);
        $this->assertSame('Мария,ivan', $names);

        // The same values again: the row is there, so this is no "not found"
        $update_res_obj = $user_obj->updateItem($update_params);
        $this->assertTrue($update_res_obj->isSuccess());
        $this->assertSame(1, $update_res_obj->rows_affected);

        // updated_at moves on by itself
        $update_params['data'] = [ 'name' => 'Maria', ];
        $update_res_obj = $user_obj->updateItem($update_params);
        $this->assertTrue($update_res_obj->isSuccess());
        $fetch_res_obj = $user_obj->fetchItem([ 'where' => [ 'id' => $ids['maria'], ], ]);
        $this->assertNotSame('2020-01-02 03:04:05', $fetch_res_obj->item['updated_at']);
    }

    public function testUpdateItemSaysWhyItDidNot() {
        $ids = $this->insertUsers([ 'maria', 'ivan', ]);
        $user_obj = Dj_App_Core_Lib_Db_Test_User::getInstance();

        $update_res_obj = $user_obj->updateItem([ 'where' => [ 'id' => 0, ], 'data' => [ 'name' => 'x', ], ]);
        $this->assertTrue($update_res_obj->isError());
        $this->assertSame('app.core.lib.db.not_found', $update_res_obj->code);

        $update_params = [
            'where' => [ 'id' => $ids['ivan'], ],
            'data' => [ 'email' => 'maria@example.com', ],
        ];

        $update_res_obj = $user_obj->updateItem($update_params);
        $this->assertTrue($update_res_obj->isError());
        $this->assertSame('app.core.lib.db.duplicate', $update_res_obj->code);
    }

    /**
     * A caller whose condition got lost must not change or empty the whole table.
     */
    public function testNothingRunsWithoutConditions() {
        $this->insertUsers([ 'maria', 'ivan', ]);
        $user_obj = Dj_App_Core_Lib_Db_Test_User::getInstance();
        $data = [ 'name' => 'x', ];

        $bad_params = [
            'none' => [ 'data' => $data, ],
            'an empty list' => [ 'where' => [], 'data' => $data, ],
            'null' => [ 'where' => null, 'data' => $data, ],
            'a text' => [ 'where' => '1 = 1', 'data' => $data, ],
            'a condition beside where' => [ 'id' => 5, 'data' => $data, ],
        ];

        foreach ($bad_params as $label => $inp_params) {
            foreach ([ 'fetchItem', 'updateItem', 'deleteItem', ] as $method) {
                foreach ([ 0, 1, ] as $is_permanent) {
                    $inp_params['is_permanent'] = $is_permanent;

                    try {
                        $user_obj->$method($inp_params);
                        $this->fail("$method() went on with: $label");
                    } catch (Dj_App_Core_Lib_Db_Exception $e) {
                        $this->assertSame('app.core.lib.db.no_conditions', $e->getErrorCode(), "$method, $label");
                    }
                }
            }
        }

        $names = $this->searchNames([]);
        $this->assertSame('maria,ivan', $names);
    }

    public function testDeleteItemArchives() {
        $ids = $this->insertUsers([ 'maria', 'ivan', 'petar', ]);
        $user_obj = Dj_App_Core_Lib_Db_Test_User::getInstance();

        $where = [ 'name' => [ 'maria', 'ivan', ], ];
        $delete_res_obj = $user_obj->deleteItem([ 'where' => $where, ]);
        $this->assertTrue($delete_res_obj->isSuccess());
        $this->assertSame(2, $delete_res_obj->rows_affected);

        $names = $this->searchNames([]);
        $this->assertSame('petar', $names, 'archived rows are left out');
        $names = $this->searchNames([ 'include_deleted' => 1, ]);
        $this->assertSame('maria,ivan,petar', $names, 'and are still there');

        $fetch_params = [ 'where' => [ 'id' => $ids['ivan'], ], ];
        $fetch_res_obj = $user_obj->fetchItem($fetch_params);
        $this->assertSame('app.core.lib.db.not_found', $fetch_res_obj->code);

        $fetch_params['include_deleted'] = 1;
        $fetch_res_obj = $user_obj->fetchItem($fetch_params);
        $user = $fetch_res_obj->item;
        $deleted_data = json_decode($user['app_deleted_data'], true);
        $this->assertNull($user['email']);
        $this->assertSame('ivan@example.com', $deleted_data['email'], 'each row keeps its own values');

        $now = time();
        $deleted_at = strtotime($deleted_data['deleted_at'] . ' UTC');
        $this->assertEqualsWithDelta($now, $deleted_at, 5);

        // The address is free again
        $this->insertUsers([ 'ivan', ]);

        // An archived row is neither archived again nor changed
        $again_params = [ 'where' => [ 'id' => $ids['ivan'], ], 'include_deleted' => 1, ];
        $delete_res_obj = $user_obj->deleteItem($again_params);
        $this->assertSame('app.core.lib.db.not_found', $delete_res_obj->code);

        $update_params = [ 'where' => [ 'id' => $ids['ivan'], ], 'data' => [ 'name' => 'x', ], ];
        $update_res_obj = $user_obj->updateItem($update_params);
        $this->assertSame('app.core.lib.db.not_found', $update_res_obj->code);
    }

    /**
     * The listener stands between the archive's read and its write, and tries to change the row there.
     * That value would be emptied without being in the archive.
     */
    public function testDeleteItemLocksWhatItArchives() {
        $db_obj = Dj_App_Core_Lib_Db_Test_Support::getDb();
        $conn_params = $db_obj->getConnParams();

        if ($conn_params['driver'] == 'sqlite') {
            $this->markTestSkipped('SQLite in memory has one connection only');
        }

        $this->insertUsers([ 'maria', ]);
        $user_obj = Dj_App_Core_Lib_Db_Test_User::getInstance();
        Dj_App_Hooks::addFilter(self::PRE_QUERY_FILTER, [$this, 'changeBeforeAnUpdate']);

        try {
            $delete_res_obj = $user_obj->deleteItem([ 'where' => [ 'name' => 'maria', ], ]);
        } finally {
            $is_removed = Dj_App_Hooks::removeFilter(self::PRE_QUERY_FILTER, [$this, 'changeBeforeAnUpdate']);
        }

        $this->assertTrue($is_removed, 'the listener is taken away');
        $this->assertTrue($delete_res_obj->isSuccess());
        $this->assertSame('refused', $this->change_outcome);

        $fetch_res_obj = $user_obj->fetchItem([ 'where' => [ 'name' => 'maria', ], 'include_deleted' => 1, ]);
        $this->assertStringContainsString('maria@example.com', $fetch_res_obj->item['app_deleted_data']);
    }

    public function changeBeforeAnUpdate($answer, $ctx = []) {
        $is_update = strpos($ctx['sql'], 'UPDATE') === 0;

        // The change below is a query too, and comes by here
        if (!$is_update || !empty($this->change_outcome)) {
            return $answer;
        }

        $this->change_outcome = 'started';
        $db_obj = Dj_App_Core_Lib_Db_Test_Support::getDb();
        $table_name = $db_obj->getTableName('users');
        $table_sql = $db_obj->quoteName($table_name);
        $wait_sql = $ctx['conn_params']['driver'] == 'pgsql' ? "SET lock_timeout = '1s'" : 'SET SESSION innodb_lock_wait_timeout = 1';

        // Somebody else, so on a connection of their own
        $conn_params = Dj_App_Core_Lib_Db_Test_Support::getConnParams();
        $other_db_obj = new Dj_App_Core_Lib_Db($conn_params);
        $wait_res_obj = $other_db_obj->query($wait_sql);
        $this->assertTrue($wait_res_obj->isSuccess());

        try {
            $change_res_obj = $other_db_obj->query("UPDATE $table_sql SET email = ?", [ 'new@example.com', ]);
            $this->assertTrue($change_res_obj->isSuccess());
            $this->change_outcome = 'went through';
        } catch (Dj_App_Core_Lib_Db_Exception $e) {
            $this->change_outcome = 'refused';
        }

        return $answer;
    }

    public function testDeleteItemForGoodIsAskedForByName() {
        $log_obj = Dj_App_Core_Lib_Db_Test_Log::getInstance();
        $insert_res_obj = $log_obj->insertItem([ 'msg' => 'hello', ]);
        $delete_params = [ 'where' => [ 'id' => $insert_res_obj->id, ], ];

        // This table has nowhere to archive
        try {
            $log_obj->deleteItem($delete_params);
            $this->fail('deleted a row for good without being told to');
        } catch (Dj_App_Core_Lib_Db_Exception $e) {
            $this->assertSame('app.core.lib.db.cannot_archive', $e->getErrorCode());
        }

        $fetch_res_obj = $log_obj->fetchItem($delete_params);
        $this->assertTrue($fetch_res_obj->isSuccess());

        $delete_params['is_permanent'] = 1;
        $delete_res_obj = $log_obj->deleteItem($delete_params);
        $this->assertTrue($delete_res_obj->isSuccess());
        $this->assertSame(1, $delete_res_obj->rows_affected);

        $delete_res_obj = $log_obj->deleteItem($delete_params);
        $this->assertSame('app.core.lib.db.not_found', $delete_res_obj->code);
    }

    public function testDeleteItemForGoodSparesArchivedRows() {
        $ids = $this->insertUsers([ 'maria', ]);
        $user_obj = Dj_App_Core_Lib_Db_Test_User::getInstance();
        $delete_params = [ 'where' => [ 'id' => $ids['maria'], ], ];
        $delete_res_obj = $user_obj->deleteItem($delete_params);
        $this->assertTrue($delete_res_obj->isSuccess());

        $delete_params['is_permanent'] = 1;
        $delete_res_obj = $user_obj->deleteItem($delete_params);
        $this->assertSame('app.core.lib.db.not_found', $delete_res_obj->code);

        $delete_params['include_deleted'] = 1;
        $delete_res_obj = $user_obj->deleteItem($delete_params);
        $this->assertTrue($delete_res_obj->isSuccess());
        $names = $this->searchNames([ 'include_deleted' => 1, ]);
        $this->assertEmpty($names);
    }

    public function testSavedActionTellsWhatWasWritten() {
        $this->listenToSaved();

        $user_obj = Dj_App_Core_Lib_Db_Test_User::getInstance();
        $db_obj = Dj_App_Core_Lib_Db_Test_Support::getDb();
        $insert_res_obj = $user_obj->insertItem([ 'name' => 'my-secret', ]);
        $where = [ 'id' => $insert_res_obj->id, ];
        $update_res_obj = $user_obj->updateItem([ 'where' => $where, 'data' => [ 'name' => 'my-secret-2', ], ]);
        $this->assertTrue($update_res_obj->isSuccess());

        $this->assertSame(1, $db_obj->startTransaction());
        $delete_res_obj = $user_obj->deleteItem([ 'where' => $where, ]);
        $this->assertTrue($delete_res_obj->isSuccess());
        $this->assertSame(0, $db_obj->commitTransaction());

        $this->assertCount(3, $this->saved_calls, 'one for each write, an archived row included');

        $actions = array_column($this->saved_calls, 'action');
        $this->assertSame([ 'insert', 'update', 'delete', ], $actions);
        $ids = array_column($this->saved_calls, 'id');
        $this->assertSame([ $insert_res_obj->id, $insert_res_obj->id, $insert_res_obj->id, ], $ids);
        $in_transaction = array_column($this->saved_calls, 'is_in_transaction');
        $this->assertSame([ false, false, true, ], $in_transaction);

        $this->assertSame('users', $this->saved_calls[0]['table']);
        $this->assertSame($insert_res_obj->id_hash, $this->saved_calls[0]['id_hash']);
        $this->assertContains('name', $this->saved_calls[0]['cols']);
        $this->assertSame([ 'name', ], $this->saved_calls[1]['cols']);

        $calls_str = json_encode($this->saved_calls);
        $this->assertStringNotContainsString('my-secret', $calls_str, 'a listener gets no values');
    }

    public function testSavedActionIsSilentWhenNothingWasWritten() {
        $this->insertUsers([ 'maria', ]);
        $this->listenToSaved();

        $user_obj = Dj_App_Core_Lib_Db_Test_User::getInstance();
        $insert_res_obj = $user_obj->insertItem([ 'name' => 'x', 'email' => 'maria@example.com', ]);
        $update_res_obj = $user_obj->updateItem([ 'where' => [ 'id' => 0, ], 'data' => [ 'name' => 'x', ], ]);
        $delete_res_obj = $user_obj->deleteItem([ 'where' => [ 'id' => 0, ], ]);

        $this->assertTrue($insert_res_obj->isError());
        $this->assertTrue($update_res_obj->isError());
        $this->assertTrue($delete_res_obj->isError());
        $this->assertCount(0, $this->saved_calls);
    }
}
