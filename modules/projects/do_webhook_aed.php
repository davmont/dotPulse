<?php
if (!defined('DP_BASE_DIR')) {
	die('You should not access this file directly.');
}

// Adds, tests and removes a project's chat webhooks (the Chat notifications tab).
require_once DP_BASE_DIR . '/classes/webhook.class.php';

$project_id = dPgetIntParam($_POST, 'project_id', 0);
if (!CWebhook::canManage($project_id)) {
	$AppUI->setMsg('Access denied.', UI_MSG_ERROR);
	$AppUI->redirect('m=public&a=access_denied');
}
$action = dPgetParam($_POST, 'hook_action', '');
$back = 'm=projects&a=view&project_id=' . $project_id;

if ($action === 'add') {
	$hook_name = trim((string)dPgetParam($_POST, 'hook_name', ''));
	$hook_url = trim((string)dPgetParam($_POST, 'hook_url', ''));
	$msg = CWebhook::add($project_id, $hook_name, $hook_url, dPgetParam($_POST, 'hook_events', array()));
	if ($msg) {
		$AppUI->setMsg($msg, UI_MSG_ERROR);
	} else {
		$service = (string)CWebhook::serviceOf($hook_url);
		$label = mb_substr($hook_name === '' ? ucfirst($service) : $hook_name, 0, 100);
		dPaudit('webhook.added', 'chat webhook added: ' . $label . ' (' . $service . ')', 'projects', $project_id);
		$AppUI->setMsg('Webhook added', UI_MSG_OK);
	}
	$AppUI->redirect($back);
}

// The webhook must be this project's: the permission was checked on the project.
$hook = CWebhook::load(dPgetIntParam($_POST, 'hook_id', 0));
if (!$hook || (int)$hook['hook_project'] !== $project_id) {
	$AppUI->setMsg('Access denied.', UI_MSG_ERROR);
	$AppUI->redirect('m=public&a=access_denied');
}

if ($action === 'remove') {
	CWebhook::remove($hook['hook_id']);
	dPaudit('webhook.removed', 'chat webhook removed: ' . $hook['hook_name'] . ' (' . $hook['hook_service'] . ')', 'projects', $project_id);
	$AppUI->setMsg('Webhook removed', UI_MSG_ALERT);
} else if ($action === 'test') {
	require_once $AppUI->getModuleClass('projects');
	$project = new CProject();
	$project->load($project_id);
	// A private project sends nothing, not even a test naming it.
	if ($project->project_private) {
		$AppUI->setMsg('Nothing is sent while this project is private.', UI_MSG_ERROR);
	} else {
		$sender = new CWebhook();
		$error = $sender->test($hook, $AppUI->_('Test message', UI_OUTPUT_RAW), $project->project_name);
		if ($error) {
			$AppUI->setMsg('The test message was not sent:', UI_MSG_ERROR);
			$AppUI->setMsg($error, UI_MSG_ERROR, true);
		} else {
			$AppUI->setMsg('Test message sent', UI_MSG_OK);
		}
	}
}
$AppUI->redirect($back);
