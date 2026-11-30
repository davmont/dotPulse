<?php
if (!defined('DP_BASE_DIR')) {
	die('You should not access this file directly.');
}

/**
 * Chat notifications: a project posts its events to Slack or Discord channels through
 * incoming webhooks (the project's Chat notifications tab, modules/projects/vw_webhooks.php).
 *
 * Saving a task, a task log or a forum message queues one event per subscribed webhook;
 * queuescanner.php sends them. Everyone in a channel reads what is posted there, whatever
 * their dotPulse permissions, so a message carries only the project name, the event, the
 * title, who did it and a link; nothing is sent for private projects or tasks that are not
 * public; and at send time the user who added the webhook must still be able to see the item.
 */
class CWebhook
{
	const MAX_PER_PROJECT = 10;
	const TITLE_MAX = 200;
	/** Seconds to wait before the 2nd, 3rd, ... attempt; after the last one, give up. */
	const RETRY_DELAYS = array(60, 300, 1800, 7200);
	static $suspended = false;

	/** Event keys and their labels. */
	static function events()
	{
		return array(
			'task_new' => 'New task',
			'task_done' => 'Task completed',
			'task_log' => 'New task log',
			'forum_post' => 'New forum message',
		);
	}

	/**
	 * 'slack' or 'discord' for an incoming webhook address of that service, otherwise false.
	 * Only these exact HTTPS addresses are accepted: the server posts to what is stored.
	 */
	static function serviceOf($url)
	{
		if (!is_string($url) || strlen($url) > 500) {
			return false;
		}
		if (preg_match('#^https://hooks\.slack\.com/services/[A-Za-z0-9_-]+/[A-Za-z0-9_-]+/[A-Za-z0-9_-]+\z#', $url)) {
			return 'slack';
		}
		if (preg_match('#^https://(?:discord|discordapp)\.com/api/webhooks/[0-9]+/[A-Za-z0-9_-]+\z#', $url)) {
			return 'discord';
		}
		return false;
	}

	/** The address without its secret part, for pages and records. */
	static function maskUrl($url)
	{
		$host = (string)parse_url((string)$url, PHP_URL_HOST);
		return 'https://' . $host . '/…' . substr((string)$url, -4);
	}

	/** Whether the logged-in user may add and remove a project's webhooks. */
	static function canManage($project_id)
	{
		global $AppUI;
		return (int)$project_id > 0 && getPermission('projects', 'edit', (int)$project_id)
			&& self::canSeeProject((int)$project_id, (int)$AppUI->user_id);
	}

	/** Whether a user (who may not be logged in) has the project among the allowed ones. */
	static function canSeeProject($project_id, $user_id)
	{
		global $AppUI;
		require_once $AppUI->getModuleClass('projects');
		return CProject::canView($project_id, $user_id);
	}

	static function listFor($project_id)
	{
		$q = new DBQuery;
		$q->addTable('project_webhooks');
		$q->addQuery('*');
		$q->addWhere('hook_project = ' . (int)$project_id);
		$q->addOrder('hook_id');
		return $q->loadList() ?: array();
	}

	static function load($hook_id)
	{
		$q = new DBQuery;
		$q->addTable('project_webhooks');
		$q->addQuery('*');
		$q->addWhere('hook_id = ' . (int)$hook_id);
		return $q->loadHash() ?: false;
	}

	/** Stores a webhook for the logged-in user. Returns an error message, or null. */
	static function add($project_id, $name, $url, $events)
	{
		global $AppUI;
		$url = trim((string)$url);
		$service = self::serviceOf($url);
		if (!$service) {
			return 'Enter a Slack or Discord incoming webhook address.';
		}
		$events = array_values(array_intersect(array_keys(self::events()), (array)$events));
		if (!$events) {
			return 'Choose at least one event.';
		}
		if (count(self::listFor($project_id)) >= self::MAX_PER_PROJECT) {
			return 'This project has too many webhooks. Remove one first.';
		}
		$name = trim((string)$name);
		$q = new DBQuery;
		$q->addTable('project_webhooks');
		$q->addInsert('hook_project', (int)$project_id);
		$q->addInsert('hook_name', mb_substr($name === '' ? ucfirst($service) : $name, 0, 100));
		$q->addInsert('hook_service', $service);
		$q->addInsert('hook_url', $url);
		$q->addInsert('hook_events', implode(',', $events));
		$q->addInsert('hook_user', (int)$AppUI->user_id);
		$q->addInsert('hook_created', date('Y-m-d H:i:s'));
		return $q->exec() ? null : db_error();
	}

	static function remove($hook_id)
	{
		$q = new DBQuery;
		$q->setDelete('project_webhooks');
		$q->addWhere('hook_id = ' . (int)$hook_id);
		return (bool)$q->exec();
	}

	static function removeForProject($project_id)
	{
		$q = new DBQuery;
		$q->setDelete('project_webhooks');
		$q->addWhere('hook_project = ' . (int)$project_id);
		return (bool)$q->exec();
	}

	/**
	 * Queues an event for the project's webhooks that want it. Called after the item was
	 * saved, so it never fails the save: problems are only logged.
	 *
	 * @param string $event a key of events()
	 * @param int $project_id the item's project
	 * @param int $object_id task id, task log id or forum message id
	 */
	static function notify($event, $project_id, $object_id)
	{
		global $AppUI;
		try {
			$project_id = (int)$project_id;
			if (self::$suspended || $project_id <= 0) {
				return;
			}
			$hooks = array();
			foreach (self::listFor($project_id) as $hook) {
				if (in_array($event, explode(',', $hook['hook_events']), true)) {
					$hooks[] = $hook;
				}
			}
			if (!$hooks) {
				return;
			}
			$q = new DBQuery;
			$q->addTable('projects');
			$q->addQuery('project_private');
			$q->addWhere('project_id = ' . $project_id);
			$private = $q->loadResult();
			if ($private === false || (int)$private !== 0) {
				return;
			}
			if ($event !== 'forum_post') {
				$q = new DBQuery;
				if ($event === 'task_log') {
					$q->addTable('task_log', 'l');
					$q->innerJoin('tasks', 't', 't.task_id = l.task_log_task');
					$q->addQuery('t.task_access');
					$q->addWhere('l.task_log_id = ' . (int)$object_id);
				} else {
					$q->addTable('tasks');
					$q->addQuery('task_access');
					$q->addWhere('task_id = ' . (int)$object_id);
				}
				$access = $q->loadResult();
				if ($access === null || $access === false || (int)$access !== 0) {
					return;
				}
			}
			require_once DP_BASE_DIR . '/classes/event_queue.class.php';
			$queue = new EventQueue;
			// The words are chosen now, in the language of whoever made the change:
			// the command-line sender has no user language.
			$args = array(
				'object' => (int)$object_id,
				'attempt' => 1,
				'label' => $AppUI->_(self::events()[$event], UI_OUTPUT_RAW),
				'actor' => trim($AppUI->user_first_name . ' ' . $AppUI->user_last_name),
			);
			foreach ($hooks as $hook) {
				$queue->add(array('CWebhook', 'deliver'), $args, 'webhook', true, (int)$hook['hook_id'], $event);
			}
		} catch (Throwable $e) {
			error_log('dotPulse webhooks: ' . $e->getMessage());
		}
	}

	/** Seconds to wait before retrying a failed send, or null to give up. */
	static function retryDelay($status, $attempt, $retry_after = 0)
	{
		$status = (int)$status;
		$attempt = max(1, (int)$attempt);
		// 4xx answers other than "too many requests" mean the address or the message is
		// refused: sending it again cannot help.
		if ($status >= 400 && $status < 500 && $status != 429) {
			return null;
		}
		if (!isset(self::RETRY_DELAYS[$attempt - 1])) {
			return null;
		}
		return max(self::RETRY_DELAYS[$attempt - 1], min(86400, max(0, (int)$retry_after)));
	}

	/**
	 * Event queue callback. Always returns true (the event is done with); a failed send
	 * that may work later is queued again with a delay.
	 */
	function deliver($module, $event, $hook_id, $owner, $args)
	{
		$hook = self::load($hook_id);
		if (!$hook || !in_array($event, explode(',', $hook['hook_events']), true)) {
			return true;
		}
		$item = self::item($event, (int)$args['object'], $hook);
		if ($item === null) {
			return true;
		}
		if (is_string($item)) {
			self::record($hook['hook_id'], 'Not sent: ' . $item);
			return true;
		}
		$text = array(
			'project' => $item['project'],
			'label' => (string)$args['label'],
			'title' => $item['title'],
			'actor' => (string)$args['actor'],
			'url' => $item['url'],
		);
		$result = $this->post($hook['hook_url'], self::payload($hook['hook_service'], $text));
		if ($result['ok']) {
			self::record($hook['hook_id'], 'Sent');
			return true;
		}

		$attempt = max(1, (int)$args['attempt']);
		$delay = self::retryDelay($result['status'], $attempt, $result['retry_after']);
		if ($delay !== null) {
			$args['attempt'] = $attempt + 1;
			require_once DP_BASE_DIR . '/classes/event_queue.class.php';
			$queue = new EventQueue;
			$queue->add(array('CWebhook', 'deliver'), $args, 'webhook', true, (int)$hook['hook_id'], $event, time() + $delay);
			self::record($hook['hook_id'], 'Failed, will retry: ' . $result['error']);
		} else {
			self::record($hook['hook_id'], 'Failed: ' . $result['error']);
		}
		return true;
	}

	/** Sends a test message now. Returns an error message, or null. */
	function test($hook, $label, $project_name)
	{
		global $AppUI;
		$result = $this->post($hook['hook_url'], self::payload($hook['hook_service'], array(
			'project' => $project_name,
			'label' => $label,
			'title' => $hook['hook_name'],
			'actor' => trim($AppUI->user_first_name . ' ' . $AppUI->user_last_name),
			'url' => dPlinkBase() . '/index.php?m=projects&a=view&project_id=' . (int)$hook['hook_project'],
		)));
		self::record($hook['hook_id'], $result['ok'] ? 'Sent' : 'Failed: ' . $result['error']);
		return $result['ok'] ? null : $result['error'];
	}

	/**
	 * What an event is about, as it is now: array(project, title, url), null when
	 * skipped silently (private project, non-public task, removed or moved item), or
	 * a string reason when the webhook's creator can no longer see it.
	 */
	static function item($event, $object_id, $hook)
	{
		global $AppUI;
		$user_id = (int)$hook['hook_user'];
		$project_id = (int)$hook['hook_project'];

		$q = new DBQuery;
		$q->addTable('projects');
		$q->addQuery('project_name, project_private');
		$q->addWhere('project_id = ' . $project_id);
		$project = $q->loadHash();
		if (!$project || $project['project_private']) {
			return null;
		}
		if (!self::canSeeProject($project_id, $user_id)) {
			return 'the user who added this webhook can no longer see the project';
		}

		$q = new DBQuery;
		if ($event == 'forum_post') {
			$q->addTable('forum_messages', 'fm');
			$q->innerJoin('forums', 'f', 'f.forum_id = fm.message_forum');
			$q->addQuery('fm.message_title AS title, fm.message_parent, f.forum_id, f.forum_project AS project_id');
			$q->addWhere('fm.message_id = ' . (int)$object_id);
		} else {
			if ($event == 'task_log') {
				$q->addTable('task_log', 'l');
				$q->innerJoin('tasks', 't', 't.task_id = l.task_log_task');
				$q->addWhere('l.task_log_id = ' . (int)$object_id);
			} else {
				$q->addTable('tasks', 't');
				$q->addWhere('t.task_id = ' . (int)$object_id);
			}
			$q->addQuery('t.task_name AS title, t.task_id, t.task_access, t.task_project AS project_id');
		}
		$row = $q->loadHash();
		// Moved to another project since: that project's channels are not these.
		if (!$row || (int)$row['project_id'] != $project_id) {
			return null;
		}

		if ($event == 'forum_post') {
			require_once $AppUI->getModuleClass('forums');
			if (!CForum::canView($row['forum_id'], $user_id)) {
				return 'the user who added this webhook can no longer see the forum';
			}
			$topic = ($row['message_parent'] > 0) ? (int)$row['message_parent'] : (int)$object_id;
			$link = 'm=forums&a=viewer&forum_id=' . (int)$row['forum_id'] . '&message_id=' . $topic;
		} else {
			if ($row['task_access'] != 0) {
				return null;
			}
			$perms =& $AppUI->acl();
			$modules = ($event == 'task_log') ? array('tasks', 'task_log') : array('tasks');
			foreach ($modules as $module) {
				// Task log rules are kept by task.
				if (!$perms->checkModule($module, 'access', $user_id)
						|| !$perms->checkModule($module, 'view', $user_id)
						|| $perms->checkModuleItemDenied($module, 'view', (int)$row['task_id'], $user_id)) {
					return 'the user who added this webhook can no longer see the task';
				}
			}
			$link = 'm=tasks&a=view&task_id=' . (int)$row['task_id'];
		}

		return array(
			'project' => $project['project_name'],
			'title' => $row['title'],
			'url' => dPlinkBase() . '/index.php?' . $link,
		);
	}

	/**
	 * The service's message body for array(project, label, title, actor, url). Text from
	 * the database must not mention people, format the message or disguise links.
	 */
	static function payload($service, $text)
	{
		$plain = array();
		foreach (array('project', 'label', 'title', 'actor') as $key) {
			$value = html_entity_decode((string)$text[$key], ENT_QUOTES | ENT_HTML5, 'UTF-8');
			$value = trim(preg_replace('/[\x00-\x20\x7F]+/', ' ', mb_scrub($value, 'UTF-8')));
			if (mb_strlen($value) > self::TITLE_MAX) {
				$value = mb_substr($value, 0, self::TITLE_MAX - 1) . '…';
			}
			if ($service == 'slack') {
				// <...> is how Slack writes links and mentions such as <!channel>.
				$value = str_replace(array('&', '<', '>'), array('&amp;', '&lt;', '&gt;'), $value);
			} else {
				$value = preg_replace('/[\\\\`*_~|<>\[\]()#:@.\-]/', '\\\\$0', $value);
			}
			$plain[$key] = $value;
		}
		$message = '[' . $plain['project'] . '] ' . $plain['label'] . ': ' . $plain['title']
			. ($plain['actor'] === '' ? '' : ' (' . $plain['actor'] . ')');

		if ($service == 'slack') {
			$url = str_replace(array('&', '<', '>'), array('&amp;', '&lt;', '&gt;'), (string)$text['url']);
			return array('text' => $message . "\n<" . $url . '>', 'unfurl_links' => false);
		}
		$url = (string)$text['url'];
		$budget = max(0, 1999 - mb_strlen($url));
		return array(
			'content' => mb_substr($message, 0, $budget) . "\n" . $url,
			'allowed_mentions' => array('parse' => array()),
			'flags' => 4,
		);
	}

	/**
	 * Posts JSON to a webhook. Returns array(ok, status, error, retry_after); the error
	 * never contains the address.
	 */
	protected function post($url, $payload)
	{
		$result = array('ok' => false, 'status' => 0, 'error' => '', 'retry_after' => 0);
		// Checked again here: only the two services, whatever the table holds.
		if (!self::serviceOf($url)) {
			$result['status'] = 400;
			$result['error'] = 'not a Slack or Discord webhook address';
			return $result;
		}
		if (!function_exists('curl_init')) {
			$result['error'] = 'the PHP curl extension is missing';
			return $result;
		}
		$retry_after = 0;
		$ch = curl_init($url);
		curl_setopt_array($ch, array(
			CURLOPT_POST => true,
			CURLOPT_HTTPHEADER => array('Content-Type: application/json'),
			CURLOPT_POSTFIELDS => json_encode($payload, JSON_INVALID_UTF8_SUBSTITUTE),
			CURLOPT_RETURNTRANSFER => true,
			CURLOPT_FOLLOWLOCATION => false,
			CURLOPT_CONNECTTIMEOUT => 5,
			CURLOPT_TIMEOUT => 10,
			CURLOPT_SSL_VERIFYPEER => true,
			CURLOPT_SSL_VERIFYHOST => 2,
			CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
			CURLOPT_HEADERFUNCTION => function ($handle, $line) use (&$retry_after) {
				if (stripos($line, 'Retry-After:') === 0) {
					$retry_after = (int)ceil((float)trim(substr($line, 12)));
				}
				return strlen($line);
			},
		));
		$response = curl_exec($ch);
		$status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
		$errno = curl_errno($ch);
		$result['status'] = $status;
		$result['retry_after'] = $retry_after;
		if ($response === false) {
			$result['error'] = 'connection failed (' . curl_strerror($errno) . ')';
		} else if ($status < 200 || $status >= 300) {
			$result['error'] = 'HTTP ' . $status;
		} else {
			$result['ok'] = true;
		}
		return $result;
	}

	/** Keeps the outcome of the last send, shown on the project's tab. */
	static function record($hook_id, $status)
	{
		$q = new DBQuery;
		$q->addTable('project_webhooks');
		$q->addUpdate('hook_last_status', mb_substr((string)$status, 0, 255));
		$q->addUpdate('hook_last_date', date('Y-m-d H:i:s'));
		$q->addWhere('hook_id = ' . (int)$hook_id);
		$q->exec();
	}
}
