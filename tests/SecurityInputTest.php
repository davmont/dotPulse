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

    function testFileNameHasNoControlCharacters() {
        $this->assertEquals('ab.html', dPsafeFileName("a\r\nb\0.ht\tml\x7f"));
        $this->assertEquals("Informe año.pdf", dPsafeFileName("Informe año.pdf"));
    }

    function testAttachmentHeader() {
        $this->assertEquals('Content-Disposition: attachment; filename="ab.html"; filename*=UTF-8\'\'ab.html',
            dPattachmentHeader("a\nb.html"));
        $this->assertEquals('Content-Disposition: attachment; filename="a_b_ _.txt"; filename*=UTF-8\'\'a%22b%5C%20%C3%B1.txt',
            dPattachmentHeader("a\"b\\ ñ.txt"));
        // A name stored in Latin-1.
        $this->assertEquals('Content-Disposition: attachment; filename="_.txt"; filename*=UTF-8\'\'%C3%B1.txt',
            dPattachmentHeader("\xf1.txt"));
        $this->assertEquals('Content-Disposition: attachment; filename="file"; filename*=UTF-8\'\'file',
            dPattachmentHeader("\r\n"));
    }

    function testDownloadTypes() {
        $this->assertEquals('application/pdf', dPdownloadType('application/pdf'));
        $this->assertEquals('text/plain', dPdownloadType('Text/Plain; charset=utf-8'));
        foreach (array('text/html', 'TEXT/HTML; charset=x', 'application/xhtml+xml', 'image/svg+xml', 'text/xml',
                'text/xsl', 'text/javascript', ';text/plain', "text/plain\r\nX: y", '', 'nonsense', null) as $type) {
            $this->assertEquals('application/octet-stream', dPdownloadType($type), var_export($type, true));
        }
    }

    function testSiteUrl() {
        global $dPconfig;
        foreach (array('https://pm.example', 'http://localhost/~ann/pm', 'http://127.0.0.1:8089', 'http://[::1]:80/x',
                'https://pm.example/') as $url) {
            $dPconfig['site_url'] = $url;
            $this->assertEquals(rtrim($url, '/'), dPsiteUrl(), $url);
            $this->assertEquals(rtrim($url, '/'), dPlinkBase(), $url);
        }
        foreach (array('', 'pm.example', 'javascript:alert(1)', 'https://pm.example/?x=1', 'https://pm.example#x',
                'https://user@pm.example', "https://pm.example\nBcc: x", 'https://pm.example/a b', 'https://') as $url) {
            $dPconfig['site_url'] = $url;
            // Surrounding space is trimmed; a line break inside is refused.
            $this->assertEquals('', dPsiteUrl(), var_export($url, true));
            $this->assertEquals(DP_BASE_URL, dPlinkBase(), var_export($url, true));
        }
        unset($dPconfig['site_url']);
    }
}
