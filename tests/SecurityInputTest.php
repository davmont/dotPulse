<?php
if (!defined('DP_BASE_DIR')) {
    die('DP_BASE_DIR not defined');
}
if (!defined('DP_BASE_URL')) {
    define('DP_BASE_URL', 'http://evil.example');
}
require_once DP_BASE_DIR . '/includes/main_functions.php';

/**
 * Input cleaning of the security fixes: id lists that go into SQL, file names and the
 * headers of downloads, and the site address of e-mailed links.
 */
class SecurityInputTest extends TestCase {
    function testIdListKeepsOnlyPositiveIntegers() {
        $this->assertEquals('2,3', dPidList('2,3,2,'));
        $this->assertEquals('2', dPidList('2,(SELECT SLEEP(1))'));
        $this->assertEquals('2,5', dPidList('2) OR (1=1,5 UNION SELECT 1,-4,x'));
        $this->assertEquals('7,8', dPidList(array('7', '8', array(9), 0)));
        $this->assertEquals('', dPidList(null));
        $this->assertEquals('', dPidList(''));
    }

}
