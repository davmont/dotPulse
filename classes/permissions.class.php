<?php
// $Id$

/**
 * Copyright 2005, the dotProject Team.
 *
 * This file is part of dotProject and is released under the same license.
 * Check the file index.php in the top level dotproject directory for license
 * details.  If you cannot find this file, or a LICENSE or COPYING file,
 * please email the author for details.
 */

/*
 * Permissions system extends the phpgacl class.  Very few changes have
 * been made, however the main one is to provide the database details from
 * the main dP environment.
 */

if (!(defined('DP_BASE_DIR'))) {
	die('This file should not be called directly.');
}

//Set the ADODB directory
if (!(defined('ADODB_DIR'))) {
	define('ADODB_DIR', DP_BASE_DIR . '/lib/adodb');
}

//Include the PHPGACL library
require_once DP_BASE_DIR . '/lib/phpgacl/gacl.class.php';
require_once DP_BASE_DIR . '/lib/phpgacl/gacl_api.class.php';
//Include the db_connections 

//Now extend the class
/**
 * Extend the gacl_api class.	There is an argument to separate this
 * into a gacl and gacl_api class on the premise that normal activity
 * only needs the functions in gacl, but it would appear that this is
 * not so for dP, which tends to require reverse lookups rather than
 * just forward ones (i.e. looking up who is allowed to do x, rather
 * than is x allowed to do y).
 */
class dPacl extends gacl_api
{
	// Set by gacl::__construct() and below (declared for PHP 8.2).
	var $db = null;
	var $Cache_Lite = null;
	var $_original_db_prefix = '';
	var $_debug_msg = '';

	function __construct($opts = null)
	{
		global $db;

		if (!(is_array($opts))) {
			$opts = array();
		}
		$opts['db_type'] = dPgetConfig('dbtype');
		$opts['db_host'] = dPgetConfig('dbhost');
		$opts['db_user'] = dPgetConfig('dbuser');
		$opts['db_password'] = dPgetConfig('dbpass');
		$opts['db_name'] = dPgetConfig('dbname');
		$opts['caching'] = dPgetConfig('gacl_cache', false);
		// With dotP prefixing, we can end up with doubles if we perform queries ourself.
		$this->_original_db_prefix = $this->_db_table_prefix;
		$opts['db_table_prefix'] = dPgetConfig('dbprefix', '') . $this->_db_table_prefix;
		$opts['force_cache_expire'] = dPgetConfig('gacl_expire', true);
		$opts['cache_dir'] = dPgetConfig('gacl_cache_dir', '/tmp');
		$opts['cache_expire_time'] = dPgetConfig('gacl_timeout', 600);
		$opts['db'] = $db;
		/*
		 * We can add an ADODB instance instead of the database connection details. 
		 * This might be worth looking at in the future.
		 */
		if (dPgetConfig('debug', 0) > 10) {
			$this->_debug = true;
		}
		parent::__construct($opts);
	}

	function checkLogin($login)
	{
		// For dotproject, this is equivalent to check if the user belongs to a group.
		// checkLogin will be done in that way, instead checking for the "login" aco in the "system" section,
		// because that should involve to check for nested ACOs when building the dotpermissions table, which
		// would make it a bit more complex.
		// 
		$q = new DBQuery;
		$q->addQuery('aro.value,aro.name, gr_aro.group_id');
		$q->addTable('gacl_aro', 'aro');
		$q->innerJoin('gacl_groups_aro_map', 'gr_aro', 'aro.id=gr_aro.aro_id');
		$q->addWhere('aro.value=' . (int) $login);
		$q->setLimit(1);
		$arr = $q->loadHash();

		if ($arr) {
			return 1;
		}

		// If the check failed, try to auto-repair for admin user (user_id=1)
		// This handles cases where the GACL seed data wasn't fully loaded during install
		$login_int = (int) $login;
		// Only the built-in administrator is repaired. Any other user without a
		// role must not log in: removing all roles is how an account is disabled,
		// and the repair below would put that user in the Administrator group.
		if ($login_int !== 1) {
			return 0;
		}
		$dbprefix = dPgetConfig('dbprefix', '');

		// Check if the ARO entry exists at all
		$q2 = new DBQuery;
		$q2->addQuery('id');
		$q2->addTable('gacl_aro');
		$q2->addWhere("section_value='user' AND value='" . $login_int . "'");
		$q2->setLimit(1);
		$aro_row = $q2->loadHash();

		if (!$aro_row) {
			// ARO entry doesn't exist — create it
			// Get the username for the ARO name
			$q3 = new DBQuery;
			$q3->addQuery('user_username');
			$q3->addTable('users');
			$q3->addWhere('user_id=' . $login_int);
			$q3->setLimit(1);
			$user_row = $q3->loadHash();
			$username = $user_row ? $user_row['user_username'] : 'user_' . $login_int;

			// Get max ARO id
			$q4 = new DBQuery;
			$q4->addQuery('COALESCE(MAX(id),0)+1 as next_id');
			$q4->addTable('gacl_aro');
			$next_row = $q4->loadHash();
			$next_id = $next_row ? $next_row['next_id'] : 10;

			db_exec("INSERT INTO {$dbprefix}gacl_aro (id, section_value, value, order_value, name, hidden) VALUES (" . (int) $next_id . ", 'user', '{$login_int}', 1, '" . db_escape($username) . "', 0)");
			$aro_id = $next_id;
			error_log("checkLogin: Created missing ARO entry for user_id={$login_int}, aro_id={$aro_id}");
		} else {
			$aro_id = $aro_row['id'];
		}

		// Check if group mapping exists
		$q5 = new DBQuery;
		$q5->addQuery('group_id');
		$q5->addTable('gacl_groups_aro_map');
		$q5->addWhere('aro_id=' . $aro_id);
		$q5->setLimit(1);
		$grp_row = $q5->loadHash();

		if (!$grp_row) {
			// Find the admin group (value='admin') or first group
			$q6 = new DBQuery;
			$q6->addQuery('id');
			$q6->addTable('gacl_aro_groups');
			$q6->addWhere("value='admin'");
			$q6->setLimit(1);
			$admin_grp = $q6->loadHash();

			if (!$admin_grp) {
				// Find any role group as a fallback
				$q7 = new DBQuery;
				$q7->addQuery('id');
				$q7->addTable('gacl_aro_groups');
				$q7->addWhere("value='role'");
				$q7->setLimit(1);
				$admin_grp = $q7->loadHash();
			}

			if ($admin_grp) {
				$group_id = $admin_grp['id'];
				db_exec("INSERT INTO {$dbprefix}gacl_groups_aro_map (group_id, aro_id) VALUES ({$group_id}, {$aro_id})");
				error_log("checkLogin: Created missing group mapping for aro_id={$aro_id}, group_id={$group_id}");
			} else {
				error_log("checkLogin: No ARO groups found in gacl_aro_groups table. GACL data may not be seeded.");
				return 0;
			}
		}

		// Retry the original query
		$q8 = new DBQuery;
		$q8->addQuery('aro.value,aro.name, gr_aro.group_id');
		$q8->addTable('gacl_aro', 'aro');
		$q8->innerJoin('gacl_groups_aro_map', 'gr_aro', 'aro.id=gr_aro.aro_id');
		$q8->addWhere('aro.value=' . $login_int);
		$q8->setLimit(1);
		$arr = $q8->loadHash();
		return $arr ? 1 : 0;
	}

	/**
	 * The user's rows of the permission table, read once per request: 'first' holds the
	 * deciding row of each section, operation and item; 'denied' and 'allowed' hold the
	 * items of each section with an enabled row of that kind.
	 */
	function userRules($userid)
	{
		return dPrequestCache::remember(dPrequestCache::RULES, 'user ' . $userid, function () use ($userid) {
			$q = new DBQuery;
			$q->addQuery('section, permission, axo, allow, acl_id, enabled');
			$q->addTable('dotpermissions');
			$q->addWhere('user_id = ' . $q->quote((string)$userid));
			$q->addOrder('priority ASC, acl_id DESC');
			$rules = array('first' => array(), 'denied' => array(), 'allowed' => array());
			foreach ((array)$q->loadList() as $row) {
				if (!is_array($row)) {
					continue;
				}
				// Compared without regard to case, as the database compares these columns.
				$section = strtolower($row['section']);
				$key = $section . "\n" . strtolower($row['permission'] . "\n" . $row['axo']);
				if (!isset($rules['first'][$key])) {
					$rules['first'][$key] = array('allow' => $row['allow'], 'acl_id' => $row['acl_id']);
				}
				if ($row['enabled'] == 1) {
					$rules[$row['allow'] ? 'allowed' : 'denied'][$section][$row['axo']] = $row['axo'];
				}
			}
			return $rules;
		});
	}

	/** The deciding rule for one item (array of allow and acl_id), or null. */
	function decidingRule($section, $op, $item, $userid)
	{
		$rules = $this->userRules($userid);
		$key = strtolower($section . "\n" . $op . "\n" . $item);
		return isset($rules['first'][$key]) ? $rules['first'][$key] : null;
	}

	function checkModule($module, $op, $userid = null)
	{
		if (!($userid)) {
			$userid = $GLOBALS['AppUI']->user_id;
		}

		$rule = $this->decidingRule('app', $op, $module, $userid);
		$result = $rule ? $rule['allow'] : null;
		//echo $result;
		dprint(__FILE__, __LINE__, 2, "checkModule( $module, $op, $userid) returned $result");
		return $result;
	}

	function checkModuleItem($module, $op, $item = null, $userid = null)
	{
		if (!($userid)) {
			$userid = $GLOBALS['AppUI']->user_id;
		}
		if (!($item)) {
			return $this->checkModule($module, $op, $userid);
		}

		// acl_id tells an explicit rule for this item from no rule at all.
		$rule = $this->decidingRule($module, $op, $item, $userid);
		if ($rule && $rule['acl_id']) {
			dprint(__FILE__, __LINE__, 2, "checkModuleItem($module, $op, $userid) returned " . $rule['allow']);
			return $rule['allow'];
		}
		// Without one, owners and participants have access; others get the module's rule.
		dprint(__FILE__, __LINE__, 2, "checkModuleItem($module, $op, $userid) did not return a record");
		return ($this->isItemOwner($module, (int)$item, $userid)
			? true : $this->checkModule($module, $op, $userid));
	}

	/**
	 * Access given by the record itself, without a rule for it: to the owner of a project
	 * or macroproject; to a task (and its logs) for its owner, its assignees, the owner of
	 * its project and users with a rule to edit that project.
	 */
	function isItemOwner($module, $item, $userid)
	{
		$current = (int)$GLOBALS['AppUI']->user_id;
		if ($module == 'projects') {
			return $current > 0 && $this->recordOwner('projects', 'project_owner', 'project_id', $item) === $current;
		}
		if ($module == 'macroprojects') {
			return $current > 0 && $this->recordOwner('macroprojects', 'macroproject_owner', 'macroproject_id', $item) === $current;
		}
		if ($module != 'tasks' && $module != 'task_log') {
			return false;
		}

		$task = dPrequestCache::remember(dPrequestCache::DATA, 'task owner ' . $item, function () use ($item) {
			$q = new DBQuery;
			$q->addQuery('task_project, task_owner');
			$q->addTable('tasks');
			$q->addWhere('task_id = ' . (int)$item);
			return $q->loadHash();
		});
		if (!$task) {
			return false;
		}
		if ($current > 0 && (int)$task['task_owner'] === $current) {
			return true;
		}
		if ($current > 0) {
			// All of the user's assignments at once: lists ask for one task after another.
			$assigned = dPrequestCache::remember(dPrequestCache::DATA, 'assigned to ' . $current, function () use ($current) {
				$q = new DBQuery;
				$q->addQuery('t.task_id');
				$q->addTable('user_tasks', 't');
				$q->innerJoin('users', 'u', 't.user_id = u.user_id');
				$q->addWhere('t.user_id = ' . $current);
				return array_flip(array_map('intval', (array)$q->loadColumn()));
			});
			if (isset($assigned[$item])) {
				return true;
			}
		}
		$project_id = (int)$task['task_project'];
		if (!$project_id) {
			return false;
		}
		if ($current > 0 && $this->recordOwner('projects', 'project_owner', 'project_id', $project_id) === $current) {
			return true;
		}
		// A user allowed to edit the task's project, by a rule on that project, may work
		// on its tasks. Only the deciding rule of the projects section counts, as above:
		// not a rule on another module's record with the same id, nor a deny.
		$rule = $this->decidingRule('projects', 'edit', $project_id, $userid);
		return $rule && (int)$rule['allow'] === 1;
	}

	/** The owner of a record, 0 when there is no such record. */
	function recordOwner($table, $column, $key, $id)
	{
		return dPrequestCache::remember(dPrequestCache::DATA, "owner $table $id", function () use ($table, $column, $key, $id) {
			$q = new DBQuery;
			$q->addQuery($column);
			$q->addTable($table);
			$q->addWhere($key . ' = ' . (int)$id);
			return (int)$q->loadResult();
		});
	}

	/**
	 * This gets tricky and is there mainly for the compatibility layer
	 * for getDeny functions.
	 * If we get an ACL ID, and we get allow = false, then the item is
	 * actively denied.	Any other combination is a soft-deny (i.e. not
	 * strictly allowed, but not actively denied.
	 */
	function checkModuleItemDenied($module, $op, $item, $user_id = null)
	{
		if (!$user_id) {
			$user_id = $GLOBALS['AppUI']->user_id;
		}
		$rule = $this->decidingRule($module, $op, $item, $user_id);
		if ($rule && !$rule['allow']) {
			return true;
		} else {
			return false;
		}
	}

	function addLogin($login, $username)
	{
		$res = $this->add_object('user', $username, $login, 1, 0, 'aro');
		if (!($res)) {
			dprint(__FILE__, __LINE__, 0, 'Failed to add user permission object');
			$this->regeneratePermissions();
		}
		return $res;
	}

	function updateLogin($login, $username)
	{
		$id = $this->get_object_id('user', $login, 'aro');
		if (!($id)) {
			return $this->addLogin($login, $username);
		}
		//Check if the details have changed.
		$objData = $this->get_object_data($id, 'aro');
		if (is_array($objData) && count($objData) > 0) {
			// get_object_data returns an array of rows, we need the first one
			$row = reset($objData);
			list($osec, $val, $oord, $oname, $ohid) = array_pad($row, 5, null);
			if ($username !== null && $oname != $username) {
				$res = $this->edit_object($id, 'user', $username, $login, 1, 0, 'aro');
				if (!($res)) {
					dprint(__FILE__, __LINE__, 0, 'Failed to change user permission object');
				}
				$this->regeneratePermissions(); //this line was outside of this if (after the next bracket
			} else {
				$res = true;
			}
		} else {
			$res = false;
		}
		return isset($res) ? $res : false;
	}

	function deleteLogin($login)
	{
		$id = $this->get_object_id('user', $login, 'aro');
		if ($id) {
			$id = $this->del_object($id, 'aro', true);
			$id = $this->get_object_id('user', $login, 'aro');
			if ($id) {
				dprint(__FILE__, __LINE__, 0, 'Failed to remove user permission object');
			} else {
				$this->regeneratePermissions();
			}
		}
		return $id;
	}

	function addModule($mod, $modname)
	{
		$res = $this->add_object('app', $modname, $mod, 1, 0, 'axo');
		if ($res) {
			$res = $this->addGroupItem($mod);
			$this->regeneratePermissions();
		}
		if (!($res)) {
			dprint(__FILE__, __LINE__, 0, 'Failed to add module permission object');
		}
		return $res;
	}

	function addModuleSection($mod)
	{
		$res = $this->add_object_section(ucfirst($mod) . ' Record', $mod, 0, 0, 'axo');
		if (!($res)) {
			dprint(__FILE__, __LINE__, 0, 'Failed to add module permission section');
		} else {
			$this->regeneratePermissions();
		}
		return $res;
	}

	function addModuleItem($mod, $itemid, $itemdesc)
	{
		//Verify that description is properly escaped (no effect if already escaped)
		$itemdesc = addslashes(stripslashes($itemdesc));
		$res = $this->add_object($mod, $itemdesc, $itemid, 0, 0, 'axo');
		$this->regeneratePermissions();
		return $res;
	}

	function addGroupItem($item, $group = 'all', $section = 'app', $type = 'axo')
	{
		if ($gid = $this->get_group_id($group, null, $type)) {
			$res = $this->add_group_object($gid, $section, $item, $type);
			$this->regeneratePermissions();
			return $res;
		}
		return false;
	}

	function deleteModule($mod)
	{
		$id = $this->get_object_id('app', $mod, 'axo');
		if ($id) {
			$this->deleteGroupItem($mod);
			$id = $this->del_object($id, 'axo', true);
		}
		if (!($id)) {
			dprint(__FILE__, __LINE__, 0, 'Failed to remove module permission object');
		} else {
			$this->regeneratePermissions();
		}
		return $id;
	}

	function deleteModuleSection($mod)
	{
		$id = $this->get_object_section_section_id(null, $mod, 'axo');
		if ($id) {
			$id = $this->del_object_section($id, 'axo', true);
		}
		if (!($id)) {
			dprint(__FILE__, __LINE__, 0, 'Failed to remove module permission section');
		} else {
			$this->regeneratePermissions();
		}
		return $id;
	}

	/*
	 ** Deleting all module-associyted entries from the phpgacl tables
	 ** such as gacl_aco_maps, gacl_acl and gacl_aro_map
	 **
	 ** @author 	gregorerhardt	
	 ** @date		20070927
	 ** @cause		#2140
	 **
	 ** @access 	public
	 ** @param		string	module (directory) name
	 ** @return
	 */
	function deleteModuleItems($mod)
	{
		//Declaring the return string
		$ret = null;
		$q = new DBQuery;

		//Fetching module-associated ACL ID's
		$q->addTable('gacl_axo_map');
		$q->addQuery('acl_id');
		$q->addWhere("value = '" . $mod . "'");
		$acls = $q->loadHashList('acl_id');
		$q->clear();

		$tables = array('gacl_aco_map' => 'acl_id', 'gacl_aro_map' => 'acl_id', 'gacl_acl' => 'id');
		foreach ($acls as $acl => $k) {
			//Deleting gacl_aco_map, gacl_aro_map, and gacl_aco_map entries
			foreach ($tables as $acl_table => $acl_tab_key) {
				$q->setDelete($acl_table);
				$q->addWhere($acl_tab_key . ' = ' . $acl);
				if (!($q->exec())) {
					$ret .= (is_null($ret) ? "\n\t" : '') . db_error();
				}
				$q->clear();
			}
		}

		//Returning null (no error) or database error message (error)
		return $ret;
	}

	function deleteGroupItem($item, $group = 'all', $section = 'app', $type = 'axo')
	{
		if ($gid = $this->get_group_id($group, null, $type)) {
			return $this->del_group_object($gid, $section, $item, $type);
		}
		$res = $this->del_group_object($gid, $section, $item, $type);
		$this->regeneratePermissions();
		return $res;
	}

	function isUserPermitted($userid, $module = null)
	{
		return (($module) ? $this->checkModule($module, 'view', $userid)
			: $this->checkLogin($userid));
	}

	function getPermittedUsers($module = null)
	{
		/*
		 * Not as pretty as I'd like, but we can do it reasonably well.
		 * Check to see if we are allowed to see other users.
		 * If not we can only see ourselves.
		 */
		global $AppUI;
		$canViewUsers = $this->checkModule('users', 'view');
		$q = new DBQuery;
		$q->addTable('users');
		$q->addQuery('user_id,'
			. ' concat_ws(", ", contact_last_name, contact_first_name) as contact_name');
		$q->addJoin('contacts', 'con', 'contact_id = user_contact');
		$q->addOrder('contact_last_name');
		$res = $q->exec();
		$userlist = array();
		while ($row = $q->fetchRow()) {
			if (
				$row['user_id'] == $AppUI->user_id ||
				($canViewUsers && $this->isUserPermitted($row['user_id'], $module))
			) {
				$userlist[$row['user_id']] = $row['contact_name'];
			}
		}
		$q->clear();
		//	Now format the userlist as an assoc array.
		return $userlist;
	}

	function getItemACLs($module, $uid = null)
	{
		if (!($uid)) {
			$uid = $GLOBALS['AppUI']->user_id;
		}
		//Grab a list of all acls that match the user/module, for which Deny permission is set.
		return $this->search_acl(
			'application',
			'view',
			'user',
			$uid,
			false,
			$module,
			false,
			false,
			false
		);
	}

	function getUserACLs($uid = null)
	{
		if (!($uid)) {
			$uid = $GLOBALS['AppUI']->user_id;
		}
		return $this->search_acl(
			'application',
			false,
			'user',
			$uid,
			null,
			false,
			false,
			false,
			false
		);
	}

	function getRoleACLs($role_id)
	{
		$role = $this->getRole($role_id);
		return $this->search_acl(
			'application',
			false,
			false,
			false,
			$role['name'],
			false,
			false,
			false,
			false
		);
	}

	function getRole($role_id)
	{
		$data = $this->get_group_data($role_id);
		return (($data)
			? array(
				'id' => $data[0],
				'parent_id' => $data[1],
				'value' => $data[2],
				'name' => $data[3],
				'lft' => $data[4],
				'rgt' => $data[5]
			)
			: false);
	}

	function getDeniedItems($module, $uid = null)
	{
		// The items with an enabled rule of this kind, for any operation.
		if (!($uid)) {
			$uid = $GLOBALS['AppUI']->user_id;
		}
		$rules = $this->userRules($uid);
		$section = strtolower($module);
		$items = isset($rules['denied'][$section]) ? array_values($rules['denied'][$section]) : array();

		dprint(
			__FILE__,
			__LINE__,
			2,
			"getDeniedItems($module, $uid) returning " . count($items) . ' items'
		);
		return $items;
	}

	//This is probably redundant.
	function getAllowedItems($module, $uid = null)
	{
		// The items with an enabled rule of this kind, for any operation.
		if (!($uid)) {
			$uid = $GLOBALS['AppUI']->user_id;
		}
		$rules = $this->userRules($uid);
		$section = strtolower($module);
		$items = isset($rules['allowed'][$section]) ? array_values($rules['allowed'][$section]) : array();

		dprint(
			__FILE__,
			__LINE__,
			2,
			"getAllowedItems($module, $uid) returning " . count($items) . ' items'
		);
		return $items;
	}
	/*
	 * Copied from get_group_children in the parent class, this version returns
	 * all of the fields, rather than just the group ids. This makes it a bit
	 * more efficient as it doesn't need the get_group_data call for each row.
	 */
	function getChildren($group_id, $group_type = 'ARO', $recurse = 'NO_RECURSE')
	{
		$this->debug_text(('get_group_children(): Group_ID: ' . $group_id . ' Group Type: '
			. $group_type . ' Recurse: ' . $recurse));

		switch (strtolower(trim($group_type))) {
			case 'axo':
				$group_type = 'axo';
				$table = 'gacl_axo_groups';
				break;
			default:
				$group_type = 'aro';
				$table = 'gacl_aro_groups';
				break;
		}

		if (empty($group_id)) {
			$this->debug_text(('get_group_children(): ID (' . $group_id
				. ') is empty, this is required'));
			return FALSE;
		}

		$q = new DBQuery;
		$q->addTable($table, 'g1');
		$q->addQuery('g1.id, g1.name, g1.value, g1.parent_id');
		$q->addOrder('g1.value');

		switch (strtoupper($recurse)) {
			case 'RECURSE':
				$q->addJoin($table, 'g2', 'g2.lft<g1.lft AND g2.rgt>g1.rgt');
				$q->addWhere('g2.id=' . $group_id);
				break;
			default:
				$q->addWhere('g1.parent_id=' . $group_id);
				break;
		}

		$result = array();
		$q->exec();
		while ($row = $q->fetchRow()) {
			$result[] = array(
				'id' => $row[0],
				'name' => $row[1],
				'value' => $row[2],
				'parent_id' => $row[3]
			);
		}
		$q->clear();
		return $result;
	}

	function insertRole($value, $name)
	{
		$role_parent = $this->get_group_id('role');
		$value = str_replace(' ', '_', $value);
		$res = $this->add_group($value, $name, $role_parent);
		$this->regeneratePermissions();
		return $res;
	}

	function updateRole($id, $value, $name)
	{
		$res = $this->edit_group($id, $value, $name);
		$this->regeneratePermissions();
		return $res;
	}

	function deleteRole($id)
	{
		//Delete all of the group assignments before deleting group.
		// section => list of the users in it (a list: passing it whole was a TypeError on PHP 8,
		// so a role that still had users could not be deleted).
		$objs = $this->get_group_objects($id);
		foreach ((array)$objs as $section => $values) {
			foreach ((array)$values as $value) {
				$this->del_group_object($id, $section, $value);
			}
		}
		$res = $this->del_group($id, false);
		$this->regeneratePermissions();
		return $res;
	}

	function insertUserRole($role, $user)
	{
		//Check to see if the user ACL exists first.
		$id = $this->get_object_id('user', $user, 'aro');
		if (!($id)) {
			$q = new DBQuery;
			$q->addTable('users');
			$q->addQuery('user_username');
			$q->addWhere('user_id = ' . $user);
			$rq = $q->exec();
			if (!($rq)) {
				dprint(
					__FILE__,
					__LINE__,
					0,
					('Cannot add role, user ' . $user . ' does not exist!<br />' . db_error())
				);
				$q->clear();
				return false;
			}
			$row = $q->fetchRow();
			if ($row) {
				$this->addLogin($user, $row['user_username']);
			}
			$q->clear();
		}
		$res = $this->add_group_object($role, "user", $user);
		$this->regeneratePermissions();
		return $res;
	}

	function deleteUserRole($role, $user)
	{
		$res = $this->del_group_object($role, 'user', $user);
		$this->regeneratePermissions();
		return $res;
	}

	/*
	 * Returns the group ids of all groups this user is mapped to. 
	 * Not provided in original phpGacl, but useful.
	 */
	function getUserRoles($user)
	{
		$id = $this->get_object_id('user', $user, 'aro');
		$result = $this->get_group_map($id);
		if (!(is_array($result))) {
			$result = array();
		}
		return $result;
	}

	// Return a list of module groups and modules that a user can be permitted access to.
	function getModuleList()
	{
		$result = array();
		// First grab all the module groups.
		$parent_id = $this->get_group_id('mod', null, 'axo');
		if (!($parent_id)) {
			dprint(__FILE__, __LINE__, 0, 'failed to get parent for module groups');
		}
		$groups = $this->getChildren($parent_id, 'axo');
		if (is_array($groups)) {
			foreach ($groups as $group) {
				$result[] = array(
					'id' => $group['id'],
					'type' => 'grp',
					'name' => $group['name'],
					'value' => $group['value']
				);
			}
		} else {
			dprint(__FILE__, __LINE__, 1, "No groups available for $parent_id");
		}
		//Now the individual modules.
		$modlist = $this->get_objects_full('app', 0, 'axo');
		if (is_array($modlist)) {
			foreach ($modlist as $mod) {
				$result[] = array(
					'id' => $mod['id'],
					'type' => 'mod',
					'name' => $mod['name'],
					'value' => $mod['value']
				);
			}
		}
		return $result;
	}
	/*
	 * An assignable module is one where there is a module sub-group
	 * Effectivly we just list those module in the section "modname"
	 */
	function getAssignableModules()
	{
		return $this->get_object_sections(null, 0, 'axo', 'value not in ("sys", "app")');
	}

	function getPermissionList()
	{
		$result = array();
		$list = $this->get_objects_full('application', 0, 'aco');
		if (is_array($list)) {
			//We only need the id and the name
			foreach ($list as $perm) {
				$result[$perm['id']] = $perm['name'];
			}
		}
		return $result;
	}

	function get_group_map($id, $group_type = 'ARO')
	{
		$this->debug_text('get_group_map(): Assigned ID: ' . $id . ' Group Type: ' . $group_type);
		$grp_type_mod = strtolower(trim($group_type));
		switch ($grp_type_mod) {
			case 'axo':
				$group_type = $grp_type_mod;
				break;
			default:
				$group_type = 'aro';
				break;
		}
		$table = $this->_original_db_prefix . $group_type . '_groups';
		$map_table = $this->_original_db_prefix . 'groups_' . $group_type . '_map';
		$map_field = $group_type . '_id';

		if (empty($id)) {
			$this->debug_text('get_group_map(): ID (' . $id . ') is empty, this is required');
			return FALSE;
		}

		$q = new DBQuery;
		$q->addTable($table, 'g1');
		$q->innerJoin($map_table, 'g2', 'g2.group_id = g1.id');
		$q->addQuery('g1.id, g1.name, g1.value, g1.parent_id');
		$q->addWhere("g2.$map_field = $id");
		$q->addOrder('g1.value');

		$result = array();
		$q->exec();
		while ($row = $q->fetchRow()) {
			$result[] = array(
				'id' => $row[0],
				'name' => $row[1],
				'value' => $row[2],
				'parent_id' => $row[3]
			);
		}
		$q->clear();
		return $result;
	}

	/*======================================================================* \
		Function:	get_object()
	\*======================================================================*/
	function get_object_full(
		$value = null,
		$section_value = null,
		$return_hidden = 1,
		$object_type = null
	) {
		$obj_type_mod = strtolower(trim($object_type));
		switch ($obj_type_mod) {
			case 'aco':
			case 'aro':
			case 'axo':
			case 'acl':
				$object_type = $obj_type_mod;
				break;
			default:
				$this->debug_text('get_object(): Invalid Object Type: ' . $object_type);
				return FALSE;
				break;
		}

		$table = $this->_original_db_prefix . $object_type;
		$this->debug_text(('get_object(): Section Value: ' . $section_value . ' Object Type: '
			. $object_type));

		$q = new DBQuery;
		$q->addTable($table);
		$q->addQuery('id, section_value, name, value, order_value, hidden');
		if (!(empty($value))) {
			$q->addWhere('value=' . $this->db->quote($value));
		}
		if (!(empty($section_value))) {
			$q->addWhere('section_value=' . $this->db->quote($section_value));
		}
		if ($return_hidden == 0 && $object_type != 'acl') {
			$q->addWhere('hidden=0');
		}
		$q->exec();
		$row = $q->fetchRow();
		$q->clear();

		if (!(is_array($row))) {
			$this->debug_db('get_object');
			return false;
		}

		//Return Object info.
		return array(
			'id' => $row[0],
			'section_value' => $row[1],
			'name' => $row[2],
			'value' => $row[3],
			'order_value' => $row[4],
			'hidden' => $row[5]
		);
	}

	/*======================================================================*\
		Function:	get_objects ()
		Purpose:	Grabs all Objects in the database, or specific to a section_value
					returns format suitable for add_acl and is_conflicting_acl
	\*======================================================================*/
	function get_objects_full(
		$section_value = null,
		$return_hidden = 1,
		$object_type = null,
		$limit_clause = null
	) {
		$obj_type_mod = strtolower(trim($object_type));
		switch ($obj_type_mod) {
			case 'aco':
			case 'aro':
			case 'axo':
				$object_type = $obj_type_mod;
				break;
			default:
				$this->debug_text('get_objects(): Invalid Object Type: ' . $object_type);
				return FALSE;
				break;
		}

		$table = $this->_original_db_prefix . $obj_type_mod;
		$this->debug_text(('get_objects(): Section Value: ' . $section_value . ' Object Type:  '
			. $object_type));

		$q = new DBQuery;
		$q->addTable($table);
		$q->addQuery('id, section_value, name, value, order_value, hidden');
		if (!(empty($section_value))) {
			$q->addWhere('section_value=' . $this->db->quote($section_value));
		}
		if ($return_hidden == 0) {
			$q->addWhere('hidden=0');
		}
		if (!(empty($limit_clause))) {
			$q->addWhere($limit_clause);
		}
		$q->addOrder('order_value');

		/*
		$rs = $q->exec();
		if (!(is_object($rs))) {
			$this->debug_db('get_objects');
			return FALSE;
		}
		*/

		$retarr = array();
		$q->exec();
		while ($row = $q->fetchRow()) {
			$retarr[] = array(
				'id' => $row[0],
				'section_value' => $row[1],
				'name' => $row[2],
				'value' => $row[3],
				'order_value' => $row[4],
				'hidden' => $row[5]
			);
		}
		$q->clear();

		//Return objects
		return $retarr;
	}

	function get_object_sections(
		$section_value = null,
		$return_hidden = 1,
		$object_type = null,
		$limit_clause = null
	) {
		$obj_type_mod = strtolower(trim($object_type));
		switch ($obj_type_mod) {
			case 'aco':
			case 'aro':
			case 'axo':
				$object_type = $obj_type_mod;
				break;
			default:
				$this->debug_text('get_object_sections(): Invalid Object Type: ' . $object_type);
				return FALSE;
				break;
		}

		$table = $this->_original_db_prefix . $object_type . '_sections';
		$this->debug_text(('get_objects(): Section Value: ' . $section_value . ' Object Type: '
			. $object_type));

		//$query = 'SELECT id, value, name, order_value, hidden FROM '. $table;
		$q = new DBQuery;
		$q->addTable($table);
		$q->addQuery('id, value, name, order_value, hidden');
		if (!(empty($section_value))) {
			$q->addWhere('value=' . $this->db->quote($section_value));
		}
		if ($return_hidden == 0) {
			$q->addWhere('hidden=0');
		}
		if (!(empty($limit_clause))) {
			$q->addWhere($limit_clause);
		}
		$q->addOrder('order_value');
		$rs = $q->exec();
		/*
		if (!is_object($rs)) {
			$this->debug_db('get_object_sections');
			return FALSE;
		}
		*/

		$retarr = array();
		while ($row = $q->fetchRow()) {
			$retarr[] = array(
				'id' => $row[0],
				'value' => $row[1],
				'name' => $row[2],
				'order_value' => $row[3],
				'hidden' => $row[4]
			);
		}
		$q->clear();

		//Return objects
		return $retarr;
	}

	//Called from do_perms_aed, allows us to add a new ACL 
	function addUserPermission()
	{
		//Need to have a user id, parse the permissions array
		if (!(is_array(dPgetParam($_POST, 'permission_type')))) {
			$this->debug_text('you must select at least one permission');
			return false;
		}

		$module = dPgetParam($_POST, 'permission_module', '');
		$module = is_string($module) ? $module : '';
		if (!preg_match('/^(grp|mod),\d+$/', $module)) {
			// The form starts with no module chosen, so a rule is not given to the admin
			// modules by mistake.
			$this->debug_text('choose a module');
			return false;
		}
		$mod_type = substr($module, 0, 4);
		// Ids are integers and the table one a module declares (phpGACL concatenates them).
		$mod_id = (int)substr($module, 4);
		$permission_item = (int)dPgetParam($_POST, 'permission_item', 0);
		$permission_table = (string)dPgetParam($_POST, 'permission_table', '');
		$q = new DBQuery();
		$q->addTable('modules');
		$q->addQuery('COUNT(*)');
		$q->addWhere('permissions_item_table = ?', array($permission_table));
		if ($permission_item && !$q->loadResult()) {
			$this->debug_text('unknown permission table');
			return false;
		}
		$mod_group = null;
		$mod_mod = null;
		if ($mod_type == 'grp,') {
			$mod_group = array($mod_id);
		} else if ($permission_item) {
			$mod_mod = array();
			$mod_mod[$permission_table][] = $permission_item;
			//First need to check if the section exists.
			if (!($this->get_object_section_section_id(null, $permission_table, 'axo'))) {
				$this->addModuleSection($permission_table);
			}
			//check if the item already exists, if not create it.
			if (
				!($this->get_object_id(
					$permission_table,
					$permission_item,
					'axo'
				))
			) {
				$this->addModuleItem(
					$permission_table,
					$permission_item,
					dPgetParam($_POST, 'permission_name')
				);
			}
		} else {
			//Get the module information
			$mod_info = $this->get_object_data($mod_id, 'axo');
			if (empty($mod_info)) {
				$this->debug_text('unknown module');
				return false;
			}
			$mod_mod = array();
			$mod_mod[$mod_info[0][0]][] = $mod_info[0][1];
		}

		if ((bool)dPgetParam($_POST, 'role_id')) {
			$user_map = null;
			$role_map = array(dPgetIntParam($_POST, 'role_id'));
		} else {
			$role_map = null;
			$aro_info = $this->get_object_data(dPgetIntParam($_POST, 'permission_user'), 'aro');
			if (empty($aro_info)) {
				$this->debug_text('unknown user');
				return false;
			}
			$user_map = array();
			$user_map[$aro_info[0][0]][] = $aro_info[0][1];
		}
		//Build the permissions info
		$type_map = array();
		foreach (dPgetParam($_POST, 'permission_type') as $tid) {
			$type = $this->get_object_data((int)$tid, 'aco');
			foreach ($type as $t) {
				$type_map[$t[0]][] = $t[1];
			}
		}
		$res = $this->add_acl(
			$type_map,
			$user_map,
			$role_map,
			$mod_mod,
			$mod_group,
			dPgetParam($_POST, 'permission_access'),
			1,
			null,
			null,
			'user'
		);
		$this->regeneratePermissions();
		return $res;
	}

	//Deprecated, now just calls addUserPermission
	function addRolePermission()
	{
		$this->regeneratePermissions();
		return $this->addUserPermission();
	}

	//Some function overrides.
	function debug_text($text)
	{
		$this->_debug_msg = $text;
		dprint(__FILE__, __LINE__, 9, $text);
		return true;
	}

	function msg()
	{
		return $this->_debug_msg;
	}

	function del_acl($id)
	{
		// The result, which the callers test (it was always null: "failed", with the
		// library's debug text as the message, and no audit entry).
		$result = gacl_api::del_acl($id);
		$this->regeneratePermissions();
		return $result;
	}

	/**
	 * dotpermissions table generation (Jose Maria Rodriguez Millan,28/05/2008)
	 * Generates a single table for permissions lookup.
	 * This should be regenerated every time an axo,aro or aco is added/modified/deleted.
	 * 
	 * This is very rough, as it regenerates the whole table independently of what was actually
	 * modified, but will do.
	 * 
	 */
	function regeneratePermissions()
	{
		$dbprefix = dPgetConfig('dbprefix', '');
		$query2[] = "DELETE FROM {$dbprefix}dotpermissions";

		// Direct "aro" - "axos" assignments
		$query2[] = "INSERT INTO {$dbprefix}dotpermissions (acl_id,user_id,section,axo,permission,allow,priority,enabled) " .
			"SELECT  acl.id,aro.value,axo_m.section_value,axo_m.value,aco_m.value,acl.allow,1,acl.enabled 
		from {$dbprefix}gacl_acl acl 
		LEFT JOIN {$dbprefix}gacl_aco_map aco_m ON acl.id=aco_m.acl_id 
		LEFT JOIN {$dbprefix}gacl_aro_map aro_m ON acl.id=aro_m.acl_id 
		LEFT JOIN {$dbprefix}gacl_aro aro ON aro_m.value=aro.value 
		LEFT JOIN {$dbprefix}gacl_axo_map axo_m on axo_m.acl_id=acl.id 
		WHERE aro.name IS NOT NULL AND axo_m.value IS NOT NULL";

		// aro to axo groups
		$query2[] = "INSERT into {$dbprefix}dotpermissions (acl_id,user_id,section,axo,permission,allow,priority,enabled) " .
			"SELECT acl.id,aro.value,axo.section_value,axo.value,aco_m.value,acl.allow,2,acl.enabled 
	   from {$dbprefix}gacl_acl acl 
	   LEFT JOIN {$dbprefix}gacl_aco_map aco_m ON acl.id=aco_m.acl_id 
	   LEFT JOIN {$dbprefix}gacl_aro_map aro_m ON acl.id=aro_m.acl_id 
	   LEFT JOIN {$dbprefix}gacl_aro aro ON aro_m.value=aro.value 
	   LEFT JOIN {$dbprefix}gacl_axo_groups_map axo_gm on axo_gm.acl_id=acl.id 
	   LEFT JOIN {$dbprefix}gacl_axo_groups axo_g on axo_gm.group_id=axo_g.id 
	   LEFT JOIN {$dbprefix}gacl_groups_axo_map g_axo_m ON axo_g.id=g_axo_m.group_id 
	   LEFT JOIN {$dbprefix}gacl_axo axo ON g_axo_m.axo_id=axo.id 
	   WHERE aro.value IS NOT NULL AND axo_g.value IS NOT NULL";

		// Aro groups to axos 
		$query2[] = "INSERT into {$dbprefix}dotpermissions (acl_id,user_id,section,axo,permission,allow,priority,enabled) " .
			"SELECT  acl.id,aro.value,axo_m.section_value,axo_m.value,aco_m.value,acl.allow,3,acl.enabled 
	   from {$dbprefix}gacl_acl acl 
	   LEFT JOIN {$dbprefix}gacl_aco_map aco_m ON acl.id=aco_m.acl_id 
	   LEFT JOIN {$dbprefix}gacl_aro_groups_map aro_gm ON acl.id=aro_gm.acl_id 
	   LEFT JOIN {$dbprefix}gacl_aro_groups aro_g ON aro_gm.group_id=aro_g.id 
	   LEFT JOIN {$dbprefix}gacl_axo_map axo_m on axo_m.acl_id=acl.id 
	   LEFT JOIN {$dbprefix}gacl_groups_aro_map g_aro_m ON aro_g.id=g_aro_m.group_id 
	   LEFT JOIN {$dbprefix}gacl_aro aro ON g_aro_m.aro_id=aro.id 
	   WHERE axo_m.value IS NOT NULL AND aro.name IS NOT NULL";

		// Aro groups to axo groups
		$query2[] = "INSERT into {$dbprefix}dotpermissions (acl_id,user_id, section,axo,permission,allow,priority,enabled) " .
			"SELECT acl.id,aro.value,axo.section_value,axo.value,aco_m.value,acl.allow,4,acl.enabled 
	   from {$dbprefix}gacl_acl acl 
	   LEFT JOIN {$dbprefix}gacl_aco_map aco_m ON acl.id=aco_m.acl_id 
	   LEFT JOIN {$dbprefix}gacl_aro_groups_map aro_gm ON acl.id=aro_gm.acl_id 
	   LEFT JOIN {$dbprefix}gacl_aro_groups aro_g ON aro_gm.group_id=aro_g.id 
	   LEFT JOIN {$dbprefix}gacl_axo_groups_map axo_gm on axo_gm.acl_id=acl.id 
	   LEFT JOIN {$dbprefix}gacl_axo_groups axo_g on axo_gm.group_id=axo_g.id 
	   LEFT JOIN {$dbprefix}gacl_groups_aro_map g_aro_m ON aro_g.id=g_aro_m.group_id 
	   LEFT JOIN {$dbprefix}gacl_aro aro ON g_aro_m.aro_id=aro.id 
	   LEFT JOIN {$dbprefix}gacl_groups_axo_map g_axo_m ON axo_g.id=g_axo_m.group_id 
	   LEFT JOIN {$dbprefix}gacl_axo axo ON g_axo_m.axo_id=axo.id 
	   WHERE axo_g.value IS NOT NULL and aro.value IS NOT NULL";

		// One transaction, so that other requests read the old rows until the new ones are
		// complete; the lock keeps two rebuilds from running at the same time.
		global $db;
		$lock = $db->qstr('dotpermissions ' . md5(dPgetConfig('dbname') . ' ' . $dbprefix));
		$locked = ((int)db_loadResult("SELECT GET_LOCK($lock, 30)") === 1);
		if (!$locked) {
			dprint(__FILE__, __LINE__, 1, 'regeneratePermissions: could not acquire lock');
			return;
		}
		try {
			$db->StartTrans();
			foreach ($query2 as $query) {
				db_exec($query);
			}
			$db->CompleteTrans();
		} finally {
			db_loadResult("SELECT RELEASE_LOCK($lock)");
			// Rules read while the rows were being replaced must not be kept.
			dPrequestCache::clear();
		}
	}

}
?>