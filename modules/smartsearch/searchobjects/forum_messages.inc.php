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

	// The module's item rules are about forums, not messages: filtered per result.
	function limitToAllowed(&$q) {
	}

	function canViewRecord($id) {
		return CForum::canView(CForumMessage::forumOf($id));
	}

	function cforum_messages () {
		return new forum_messages();
	}
}
?>
