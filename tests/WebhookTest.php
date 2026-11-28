<?php
if (!defined('DP_BASE_DIR')) {
    die('DP_BASE_DIR not defined');
}
require_once DP_BASE_DIR . '/classes/webhook.class.php';

/**
 * CWebhook (classes/webhook.class.php): which addresses are accepted, and that text from
 * the database cannot mention people or disguise links in Slack or Discord.
 */
class WebhookTest extends TestCase {
    function text($title) {
        return array('project' => 'P', 'label' => 'New task', 'title' => $title, 'actor' => 'Ann',
            'url' => 'https://pm.example/index.php?m=tasks&a=view&task_id=1');
    }

    function testServiceAddresses() {
        $this->assertEquals('slack', CWebhook::serviceOf('https://hooks.slack.com/services/T0/B0/abcDEF123'));
        $this->assertEquals('discord', CWebhook::serviceOf('https://discord.com/api/webhooks/123/ab-C_9'));
        $this->assertEquals('discord', CWebhook::serviceOf('https://discordapp.com/api/webhooks/123/abc'));
    }

    function testOtherAddressesRefused() {
        $refused = array(
            'http://hooks.slack.com/services/T/B/x',
            'https://hooks.slack.com.evil.example/services/T/B/x',
            'https://evil.example/https://hooks.slack.com/services/T/B/x',
            'https://hooks.slack.com@evil.example/services/T/B/x',
            'https://user@hooks.slack.com/services/T/B/x',
            'https://hooks.slack.com:8443/services/T/B/x',
            'https://hooks.slack.com/services/T/B/x?redirect=1',
            'https://hooks.slack.com/services/T/B/../../x',
            "https://hooks.slack.com/services/T/B/x\n",
            'https://discord.com/api/users/123/abc',
            'https://127.0.0.1/services/T/B/x',
            'file:///etc/passwd',
            '', null, array('x'),
        );
        foreach ($refused as $url) {
            $this->assertEquals(false, CWebhook::serviceOf($url), var_export($url, true));
        }
    }

    function testMaskHidesSecret() {
        $masked = CWebhook::maskUrl('https://hooks.slack.com/services/T0/B0/SECRETTOKEN1234');
        $this->assertEquals('https://hooks.slack.com/…1234', $masked);
    }

    function testSlackCannotBeMentionedOrLinked() {
        $p = CWebhook::payload('slack', $this->text('<!channel> &lt;@U1&gt; <https://evil.example|bank> a&b'));
        $this->assertEquals("[P] New task: &lt;!channel&gt; &lt;@U1&gt; &lt;https://evil.example|bank&gt; a&amp;b (Ann)\n"
            . '<https://pm.example/index.php?m=tasks&amp;a=view&amp;task_id=1>', $p['text']);
    }

    function testDiscordCannotMentionOrDisguiseLinks() {
        $p = CWebhook::payload('discord', $this->text('@everyone [bank](https://evil.example) **x**'));
        $this->assertEquals(array(), $p['allowed_mentions']['parse']);
        $this->assertEquals(false, strpos($p['content'], '@everyone') !== false && strpos($p['content'], '\\@everyone') === false);
        $this->assertEquals(true, strpos($p['content'], '\\[bank\\]\\(https\\://evil\\.example\\)') !== false);
        $this->assertEquals(true, strpos($p['content'], '\\*\\*x\\*\\*') !== false);
    }

    function testTextIsShortAndOnOneLine() {
        $p = CWebhook::payload('discord', $this->text(str_repeat('*', 5000) . "\nsecond"));
        $this->assertEquals(true, mb_strlen($p['content']) <= 2000);
        $p = CWebhook::payload('slack', $this->text("a\r\n\tb"));
        $this->assertEquals(true, strpos($p['text'], 'New task: a b (Ann)') !== false);
    }
}
