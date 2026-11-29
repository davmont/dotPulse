<?php /* SMARTSEARCH$Id: forum_messages.inc.php 6038 2010-10-03 05:49:01Z ajdonnison $ */
if (!defined('DP_BASE_DIR')) {
  die('You should not access this file directly.');
}

require_once $AppUI->getModuleClass('forums');

/**
* forum_messages Class
*/
class forum_messages extends smartsearch 
{
	var $table = 'forum_messages';
	var $table_module = 'forums';
	var $table_key = 'message_id';			// primary key
	var $table_link = '?m=forums&amp;a=viewer&amp;message_id=';
	var $table_title = 'Forum Messages';
	var $table_orderby = 'message_title';
	var $search_fields = array ('message_title', 'message_body');
	var $display_fields = array ('message_title', 'message_body');
	var $_allowed_forums = array ();

	// The module's item rules are about forums, not messages: filter by forum in SQL.
	function limitToAllowed(&$q) {
		global $AppUI;
		$q->addQuery('message_forum');
		$forum = new CForum();
		$forum->setAllowedSQL($AppUI->user_id, $q, 'message_forum', 'f');
	}

	function canViewRecord($id, $record = array()) {
		$forum_id = isset($record['message_forum']) ? (int)$record['message_forum'] : CForumMessage::forumOf($id);
		if (!array_key_exists($forum_id, $this->_allowed_forums)) {
			$this->_allowed_forums[$forum_id] = CForum::canView($forum_id);
		}
		return $this->_allowed_forums[$forum_id];
	}

	function cforum_messages () {
		return new forum_messages();
	}
}
?>
