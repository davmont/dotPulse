<?php /* FORUMS $Id: do_watch_forum.php 4779 2007-02-21 14:53:28Z cyberhorse $ */
if (!defined('DP_BASE_DIR')){
	die('You should not access this file directly');
}

/** 
 * Change forum watches
 */
// What is watched names a column (watch_forum, watch_topic): only those two.
$watch = dPgetParam($_POST, 'watch', '');
if (!in_array($watch, array('forum', 'topic'), true)) {
	$watch = '';
}

if ($watch) {
	// clear existing watches
	$q  = new DBQuery;
	$q->setDelete('forum_watch');
	$q->addWhere('watch_user = ' . (int)$AppUI->user_id);
	$q->addWhere("watch_$watch IS NOT NULL");
	if (!$q->exec()) {
		$AppUI->setMsg( db_error(), UI_MSG_ERROR );
		$q->clear();
	} else {
		$sql = '';
		$q->clear();
		foreach ($_POST as $k => $v) {
			if (strpos($k, 'forum_') !== FALSE) {
				$id = (int)substr($k, 6);
				// Only a forum, or a topic of a forum, that the user may see.
				if (!CForum::canView(($watch == 'topic') ? CForumMessage::forumOf($id) : $id)) {
					continue;
				}
				$q->addTable('forum_watch');
				$q->addInsert('watch_user', $AppUI->user_id);
				$q->addInsert('watch_'.$watch, $id);
				if (!$q->exec()) {
					$AppUI->setMsg( db_error(), UI_MSG_ERROR );
				} else {
					$AppUI->setMsg( 'Watch updated', UI_MSG_OK );
				}
				$q->clear();
			}
		}
	}
} else {
	$AppUI->setMsg( 'Incorrect watch type passed to sql handler.', UI_MSG_ERROR );
}
?>