<?php
if (!defined('DP_BASE_DIR')) {
	die('You should not access this file directly.');
}

// The project's Chat notifications tab: Slack and Discord webhooks (classes/webhook.class.php).
global $AppUI, $project_id, $obj;
require_once DP_BASE_DIR . '/classes/webhook.class.php';

if (!CWebhook::canManage($project_id)) {
	$AppUI->redirect('m=public&a=access_denied');
}

$events = CWebhook::events();
$action = '?m=projects&amp;a=view&amp;project_id=' . (int)$project_id;
$private = !empty($obj->project_private);
$df = $AppUI->getPref('SHDATEFORMAT') . ' ' . $AppUI->getPref('TIMEFORMAT');
?>
<table width="100%" border="0" cellpadding="4" cellspacing="0" class="tbl">
<tr>
	<td colspan="6">
		<p><?php echo $AppUI->_('Everyone in a channel reads what is posted there, including people without access to this project. Messages carry the project name, the event, the title, who made the change and a link.'); ?></p>
		<?php if ($private) { ?>
		<p><strong><?php echo $AppUI->_('Nothing is sent while this project is private.'); ?></strong></p>
		<?php } ?>
		<p><?php echo $AppUI->_('Messages are sent by the queue scanner (queuescanner.php), which the server must run regularly. Tasks that are not public are never sent.'); ?></p>
	</td>
</tr>
<tr>
	<th><?php echo $AppUI->_('Name'); ?></th>
	<th><?php echo $AppUI->_('Address'); ?></th>
	<th><?php echo $AppUI->_('Events'); ?></th>
	<th><?php echo $AppUI->_('Added by'); ?></th>
	<th><?php echo $AppUI->_('Last result'); ?></th>
	<th>&nbsp;</th>
</tr>
<?php
$hooks = CWebhook::listFor($project_id);
if (!$hooks) {
	echo '<tr><td colspan="6">' . $AppUI->_('No webhooks.') . '</td></tr>';
}
foreach ($hooks as $hook) {
	$labels = array();
	foreach (explode(',', $hook['hook_events']) as $event) {
		if (isset($events[$event])) {
			$labels[] = $AppUI->_($events[$event]);
		}
	}
	$q = new DBQuery;
	$q->addTable('users', 'u');
	$q->leftJoin('contacts', 'c', 'c.contact_id = u.user_contact');
	$q->addQuery("CONCAT_WS(' ', contact_first_name, contact_last_name)");
	$q->addWhere('u.user_id = ' . (int)$hook['hook_user']);
	$added_by = trim((string)$q->loadResult());
	if ($added_by === '') {
		$added_by = '-';
	}
	$last = '-';
	if ($hook['hook_last_date']) {
		$date = new CDate($hook['hook_last_date']);
		$status_text = (string)$hook['hook_last_status'];
		$exact_statuses = array(
			'Sent' => $AppUI->_('Sent', UI_OUTPUT_RAW),
			'Not sent: the user who added this webhook can no longer see the project' => $AppUI->_('Not sent: the user who added this webhook can no longer see the project', UI_OUTPUT_RAW),
			'Not sent: the user who added this webhook can no longer see the forum' => $AppUI->_('Not sent: the user who added this webhook can no longer see the forum', UI_OUTPUT_RAW),
			'Not sent: the user who added this webhook can no longer see the task' => $AppUI->_('Not sent: the user who added this webhook can no longer see the task', UI_OUTPUT_RAW),
		);
		if (isset($exact_statuses[$status_text])) {
			$status_text = $exact_statuses[$status_text];
		} else {
			foreach (array('Failed, will retry:' => 19, 'Failed:' => 7, 'Not sent:' => 9) as $prefix => $len) {
				if (strpos($status_text, $prefix) === 0) {
					$status_text = $AppUI->_($prefix, UI_OUTPUT_RAW) . substr($status_text, $len);
					break;
				}
			}
		}
		$last = $date->format($df) . ': ' . $status_text;
	}
	?>
<tr>
	<td><?php echo dPhtml($hook['hook_name']); ?></td>
	<td><?php echo dPhtml(ucfirst($hook['hook_service'])); ?><br /><code><?php echo dPhtml(CWebhook::maskUrl($hook['hook_url'])); ?></code></td>
	<td><?php echo implode(', ', $labels); ?></td>
	<td><?php echo dPhtml($added_by); ?></td>
	<td><?php echo dPhtml($last); ?></td>
	<td nowrap="nowrap">
		<?php foreach (array('test' => 'Send test message', 'remove' => 'Remove') as $do => $label) { ?>
		<form method="post" action="<?php echo $action; ?>" style="display:inline-block;margin:0 4px 2px 0;">
			<input type="hidden" name="dosql" value="do_webhook_aed" />
			<input type="hidden" name="project_id" value="<?php echo (int)$project_id; ?>" />
			<input type="hidden" name="hook_id" value="<?php echo (int)$hook['hook_id']; ?>" />
			<input type="hidden" name="hook_action" value="<?php echo $do; ?>" />
			<input type="submit" class="button" value="<?php echo $AppUI->_($label); ?>"
				<?php if ($do == 'remove') { ?>data-dp-confirm="<?php echo $AppUI->_('Remove this webhook?'); ?>"<?php } ?> />
		</form>
		<?php } ?>
	</td>
</tr>
<?php } ?>
</table>

<form method="post" action="<?php echo $action; ?>">
<input type="hidden" name="dosql" value="do_webhook_aed" />
<input type="hidden" name="project_id" value="<?php echo (int)$project_id; ?>" />
<input type="hidden" name="hook_action" value="add" />
<table border="0" cellpadding="4" cellspacing="0" class="std" width="100%">
<tr>
	<th colspan="2"><?php echo $AppUI->_('Add a webhook'); ?></th>
</tr>
<tr>
	<td align="right" nowrap="nowrap"><label for="hook_name"><?php echo $AppUI->_('Name'); ?>:</label></td>
	<td width="100%"><input type="text" class="text" name="hook_name" id="hook_name" size="40" maxlength="100" /></td>
</tr>
<tr>
	<td align="right" nowrap="nowrap"><label for="hook_url"><?php echo $AppUI->_('Webhook address'); ?>:</label></td>
	<td>
		<input type="password" class="text" name="hook_url" id="hook_url" size="80" maxlength="500" autocomplete="new-password" required="required" />
		<br /><?php echo $AppUI->_('A Slack or Discord incoming webhook address. Anyone who has it can post to the channel.'); ?>
	</td>
</tr>
<tr>
	<td align="right" valign="top" nowrap="nowrap"><?php echo $AppUI->_('Events'); ?>:</td>
	<td>
		<?php foreach ($events as $event => $label) { ?>
		<label><input type="checkbox" name="hook_events[]" value="<?php echo $event; ?>" checked="checked" /> <?php echo $AppUI->_($label); ?></label><br />
		<?php } ?>
	</td>
</tr>
<tr>
	<td>&nbsp;</td>
	<td><input type="submit" class="button" value="<?php echo $AppUI->_('add'); ?>" /></td>
</tr>
</table>
</form>
