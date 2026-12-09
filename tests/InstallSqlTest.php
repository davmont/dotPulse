<?php
if (!defined('DP_BASE_DIR')) {
    die('DP_BASE_DIR not defined');
}
require_once DP_BASE_DIR . '/install/install.inc.php';

/** A database that fails the statements naming an error: "... FAIL1060". */
class InstallSqlTestDb {
    var $ran = array();
    var $error = 0;

    function Execute($sql) {
        $this->ran[] = $sql;
        $this->error = preg_match('/FAIL(\d+)/', $sql, $m) ? (int)$m[1] : 0;
        return !$this->error;
    }

    function ErrorNo() {
        return $this->error;
    }

    function ErrorMsg() {
        return 'error ' . $this->error;
    }
}

/**
 * The installer's SQL files: splitting, the dated parts of an upgrade, and what is recorded
 * as applied when a statement fails.
 */
class InstallSqlTest extends TestCase {
    var $file;

    function tearDown() {
        if ($this->file) {
            unlink($this->file);
            $this->file = null;
        }
    }

    /** Runs the SQL through InstallLoadSql(); returns array(database, error flag, date). */
    private function load($sql, $last_update) {
        global $db, $dbErr, $dbMsg, $dbprefix, $lastDBUpdate;
        $db = new InstallSqlTestDb();
        $dbErr = false;
        $dbMsg = '';
        $dbprefix = 'dp_';
        $lastDBUpdate = '';
        $this->file = tempnam(sys_get_temp_dir(), 'dpsql');
        file_put_contents($this->file, $sql);
        ob_start();
        InstallLoadSql($this->file, $last_update);
        ob_end_clean();
        unlink($this->file);
        $this->file = null;
        return array($db, $dbErr, $lastDBUpdate);
    }

    private function upgrade($second) {
        return "# header\nCREATE old;\n\n# 20260101\nCREATE %dbprefix%a;\n\n# 20260102\n# why\n$second;\nCREATE b;\n\n# 20260103\nCREATE c;\n";
    }

    function testSplitKeepsQuotedSemicolonsAndNonAsciiText() {
        $out = InstallSplitSql("# comment; with 'quote\nINSERT 'ñññ;ñ';\nSELECT 'it\\'s; ok';\nSELECT 2;");
        $this->assertEquals(array("INSERT 'ñññ;ñ'", "SELECT 'it\\'s; ok'", 'SELECT 2'),
            array_map('trim', $out));
        $this->assertEquals(array("SELECT 'a\\\\'", 'SELECT 2'),
            InstallSplitSql("SELECT 'a\\\\'; SELECT 2;"));
        $this->assertEquals(array('SELECT 1', 'SELECT 2'),
            InstallSplitSql("SELECT 1;;SELECT 2;"));
    }

    function testOnlyNewerPartsRun() {
        list($db, $err, $date) = $this->load($this->upgrade('CREATE x'), '20260101');
        $this->assertEquals(array('CREATE x', 'CREATE b', 'CREATE c'), $db->ran);
        $this->assertEquals(false, $err);
        $this->assertEquals('20260103', $date);
    }

    function testNothingNewKeepsTheDate() {
        list($db, $err, $date) = $this->load($this->upgrade('CREATE x'), '20260103');
        $this->assertEquals(array(), $db->ran);
        $this->assertEquals('20260103', $date);
    }

    function testFailureStopsAndIsNotRecorded() {
        list($db, $err, $date) = $this->load($this->upgrade('ALTER FAIL1146'), '00000000');
        // The rest of the failed part runs, later parts don't.
        $this->assertEquals(array('CREATE old', 'CREATE dp_a', 'ALTER FAIL1146', 'CREATE b'), $db->ran);
        $this->assertEquals(true, $err);
        $this->assertEquals('20260101', $date);
    }

    function testChangesAlreadyThereAreAcceptedInAnUpgrade() {
        foreach (array('ADD FAIL1060', 'CREATE FAIL1050', 'ADD KEY FAIL1061', 'DROP FAIL1091', 'INSERT FAIL1062') as $statement) {
            list($db, $err, $date) = $this->load($this->upgrade($statement), '20260101');
            $this->assertEquals(false, $err);
            $this->assertEquals('20260103', $date);
        }
        // A key that the data doesn't fit is a real failure.
        list($db, $err, $date) = $this->load($this->upgrade('ALTER ADD UNIQUE FAIL1062'), '20260101');
        $this->assertEquals(true, $err);
        $this->assertEquals('20260101', $date);
    }

    function testNewInstallationAcceptsNoError() {
        list($db, $err) = $this->load('CREATE FAIL1050;', null);
        $this->assertEquals(true, $err);
    }

    /** Parts are chosen by date: a new one must be dated after all the others. */
    function testUpgradeDatesAscend() {
        $last = '';
        foreach (InstallSqlParts(file_get_contents(DP_BASE_DIR . '/db/upgrade_latest.sql')) as $part) {
            if ($part[0] !== '') {
                $this->assertEquals(true, $part[0] > $last);
                $last = $part[0];
            }
        }
        $this->assertEquals(true, $last > '20260000');
    }

    function testDataUpgradeStartsAtTheFirstNewerStep() {
        $this->assertEquals('20260531', dPupgradeStep('20120906'));
        $this->assertEquals('00000000', dPupgradeStep('00000000'));
        $this->assertEquals('20050314', dPupgradeStep('20050314'));
        $this->assertEquals('', dPupgradeStep('20261207'));
        // The list names every case of dPupgrade(), in order.
        $code = file_get_contents(DP_BASE_DIR . '/db/upgrade_latest.php');
        preg_match_all("/^\s*case '(\d{8})'/m", $code, $cases);
        preg_match('/\$steps = array\(([^)]*)\)/', file_get_contents(DP_BASE_DIR . '/install/install.inc.php'), $list);
        preg_match_all('/\d{8}/', $list[1], $steps);
        $this->assertEquals($cases[1], $steps[0]);
        preg_match('/\$latest_update\s*=\s*\'(\d{8})\'/', $code, $latest);
        $this->assertEquals(end($steps[0]), $latest[1]);
        $this->assertEquals(true, strpos($code, 'strcmp((string)$last_updated, $latest_update) >= 0') !== false);
        $this->assertEquals(true, strpos($code, "!defined('DP_INSTALLER')") !== false);
    }

    /** Tables are created as InnoDB: MyISAM has no transactions and loses data in a crash. */
    function testNoMyISAMTables() {
        $files = array_merge(array(DP_BASE_DIR . '/db/dotproject.sql', DP_BASE_DIR . '/db/upgrade_latest.sql',
                DP_BASE_DIR . '/db/sample/dotpulse-sample-data.sql'),
            glob(DP_BASE_DIR . '/modules/*/setup.php'), glob(DP_BASE_DIR . '/modules/*/sql/*.sql'));
        $found = array();
        foreach ($files as $file) {
            if (preg_match('/\b(ENGINE|TYPE)\s*=\s*MyISAM\b/i', (string)file_get_contents($file))) {
                $found[] = substr($file, strlen(DP_BASE_DIR) + 1);
            }
        }
        $this->assertEquals(array(), $found);
    }

    /**
     * No foreign keys in module tables: InnoDB enforces them, so a key to another add-on's
     * table needs that add-on installed first, a key naming dotp_ breaks other prefixes, and
     * the core deletes projects and users without knowing the add-ons' rows.
     */
    function testNoForeignKeysInModuleTables() {
        $found = array();
        foreach (glob(DP_BASE_DIR . '/modules/*/setup.php') as $file) {
            $code = '';
            foreach (token_get_all((string)file_get_contents($file)) as $t) {
                if (!is_array($t) || !in_array($t[0], array(T_COMMENT, T_DOC_COMMENT))) {
                    $code .= is_array($t) ? $t[1] : $t;
                }
            }
            if (preg_match('/\bFOREIGN\s+KEY\b[^;]*\bREFERENCES\b/i', $code)) {
                $found[] = substr($file, strlen(DP_BASE_DIR) + 1);
            }
        }
        $this->assertEquals(array(), $found);
    }
}
