<?php
if (!defined('DP_BASE_DIR')) {
	die('You should not access this file directly.');
}

require_once DP_BASE_DIR . '/classes/apitoken.class.php';

/**
 * The REST API behind api.php (docs/api.md).
 *
 * Every request is authenticated with a personal access token (CApiToken) and runs as
 * that token's user: module and record permissions are the ones the web pages check
 * (getPermission, CProject/CTask allowed SQL, CTask::canAccess). Read tokens can only
 * use GET. Lists take limit (1-200, default 50) and offset and return
 * {"data": [...], "meta": {"limit", "offset", "next_offset"}}; next_offset is null on the
 * last page. Errors are {"error": {"code", "message"}} with the matching HTTP status.
 */
class CApi
{
	const MAX_LIMIT = 200;
	const BODY_LIMIT = 65536;

	var $AppUI;
	var $user_id = 0;
	var $username = '';
	var $scope = 'read';
	var $token_name = '';

	function __construct(&$AppUI)
	{
		$this->AppUI =& $AppUI;
	}

	/**
	 * The bearer token from the Authorization header. Apache with mod_php only shows the
	 * header through getallheaders(); with CGI/FPM the .htaccess rule copies it to
	 * HTTP_AUTHORIZATION (REDIRECT_HTTP_AUTHORIZATION after a rewrite).
	 */
	static function bearerToken($server, $headers = null)
	{
		$values = array($server['HTTP_AUTHORIZATION'] ?? '', $server['REDIRECT_HTTP_AUTHORIZATION'] ?? '');
		if ($headers === null && function_exists('getallheaders')) {
			$headers = getallheaders();
		}
		foreach ((array)$headers as $name => $value) {
			if (strcasecmp($name, 'Authorization') == 0) {
				$values[] = $value;
			}
		}
		foreach ($values as $value) {
			if (is_string($value) && preg_match('/^Bearer\s+(\S+)$/i', trim($value), $m)) {
				return $m[1];
			}
		}
		return '';
	}

	function run($method, $route, $token)
	{
		try {
			if (!dPgetConfig('api_enabled', false)) {
				$this->fail(404, 'api_disabled', 'The API is turned off.');
			}
			$this->authenticate($token);
			$this->dispatch(strtoupper($method), trim($route, '/'));
		} catch (CApiError $e) {
			http_response_code($e->status);
			if ($e->status == 401) {
				header('WWW-Authenticate: Bearer realm="dotPulse"');
			}
			if ($e->allow) {
				header('Allow: ' . $e->allow);
			}
			echo $this->json(array('error' => array('code' => $e->code_name, 'message' => $e->getMessage())));
		} catch (Throwable $e) {
			error_log('dotPulse API: ' . get_class($e) . ': ' . $e->getMessage() . ' in '
				. $e->getFile() . ':' . $e->getLine());
			http_response_code(500);
			echo $this->json(array('error' => array('code' => 'server_error', 'message' => 'Internal error.')));
		}
	}

	function authenticate($token)
	{
		require_once DP_BASE_DIR . '/classes/ratelimiter.class.php';
		$limiter = new RateLimiter('api', 20, 600);
		if (!$limiter->isAllowed()) {
			$this->fail(429, 'too_many_attempts', 'Too many failed attempts. Try again later.');
		}
		$row = $token === '' ? false : CApiToken::find($token);
		if (!$row) {
			if ($token !== '') {
				$limiter->recordAttempt();
				if (!$limiter->isAllowed()) {
					dPaudit('api.blocked', 'this address must wait before using the API again', '', 0, 0, '');
				}
			}
			$this->fail(401, 'unauthorized', 'A valid API token is required.');
		}
		$acl =& $this->AppUI->acl();
		if (!$acl->checkLogin($row['token_user'])) {
			$this->fail(401, 'unauthorized', 'This user may not log in.');
		}
		$q = new DBQuery;
		$q->addTable('users');
		$q->addQuery('user_id, user_username, contact_first_name as user_first_name, '
			. 'contact_last_name as user_last_name, contact_company as user_company, '
			. 'contact_department as user_department, contact_email as user_email, user_type');
		$q->addJoin('contacts', 'con', 'contact_id = user_contact');
		$q->addWhere('user_id = ' . (int)$row['token_user']);
		$user = $q->loadHash();
		if (!$user) {
			$this->fail(401, 'unauthorized', 'A valid API token is required.');
		}
		foreach ($user as $k => $v) {
			if ($k != 'user_username') {
				$this->AppUI->$k = $v;
			}
		}
		$this->AppUI->loadPrefs($this->AppUI->user_id);
		$this->AppUI->setUserLocale();
		$AppUI =& $this->AppUI;
		$m = '';
		$dPconfig = $GLOBALS['dPconfig'] ?? array();
		@include_once DP_BASE_DIR . '/locales/' . $this->AppUI->user_locale . '/locales.php';
		@include DP_BASE_DIR . '/locales/core.php';
		$this->user_id = (int)$this->AppUI->user_id;
		$this->username = $user['user_username'];
		$this->scope = $row['token_scope'];
		$this->token_name = (string)($row['token_name'] ?? '');
	}

	function dispatch($method, $route)
	{
		$routes = array(
			'#^v1/me$#' => array('GET' => 'getMe'),
			'#^v1/projects$#' => array('GET' => 'listProjects', 'POST' => 'createProject'),
			'#^v1/projects/(\d+)$#' => array('GET' => 'getProject'),
			'#^v1/projects/(\d+)/tasks$#' => array('GET' => 'listProjectTasks', 'POST' => 'createTask'),
			'#^v1/tasks$#' => array('GET' => 'listTasks'),
			'#^v1/users$#' => array('GET' => 'listUsers'),
			'#^v1/tasks/(\d+)$#' => array('GET' => 'getTask', 'PATCH' => 'updateTask', 'DELETE' => 'deleteTask'),
			'#^v1/tasks/(\d+)/logs$#' => array('GET' => 'listTaskLogs', 'POST' => 'addTaskLog'),
			'#^v1/tasks/(\d+)/claim$#' => array('POST' => 'claimTask', 'DELETE' => 'releaseTask'),
		);
		foreach ($routes as $pattern => $methods) {
			if (preg_match($pattern, $route, $m)) {
				if (!isset($methods[$method])) {
					$this->fail(405, 'method_not_allowed', 'Method not allowed.', implode(', ', array_keys($methods)));
				}
				if ($method != 'GET' && $this->scope != 'write') {
					$this->fail(403, 'read_only_token', 'This token can only read.');
				}
				$handler = $methods[$method];
				$result = call_user_func_array(array($this, $handler), array_map('intval', array_slice($m, 1)));
				if ($method == 'POST') {
					http_response_code(201);
				}
				if ($method != 'GET') {
					$this->auditWrite($method, $route, $result);
				}
				echo $this->json($result);
				return;
			}
		}
		$this->fail(404, 'not_found', 'No such endpoint.');
	}

	// ---- endpoints

	function getMe()
	{
		return array('data' => array(
			'id' => $this->user_id,
			'username' => $this->username,
			'first_name' => $this->AppUI->user_first_name,
			'last_name' => $this->AppUI->user_last_name,
			'email' => $this->AppUI->user_email,
			'company_id' => (int)$this->AppUI->user_company,
			'locale' => $this->AppUI->user_locale,
			'token_scope' => $this->scope,
			'server_time' => date('Y-m-d\TH:i:s'),
		));
	}

	function requireModule($mod, $write = false)
	{
		if (!$this->AppUI->isActiveModule($mod) || !getPermission($mod, 'access')) {
			$this->fail(403, 'forbidden', 'You may not access ' . $mod . '.');
		}
		if ($write && !getPermission($mod, 'edit') && !getPermission($mod, 'add')) {
			$this->fail(403, 'forbidden', 'You may not change ' . $mod . '.');
		}
	}

	function listProjects()
	{
		$this->requireModule('projects');
		list($limit, $offset) = $this->paging();
		$q = $this->projectQuery();
		$status = $this->intParam('status');
		if ($status !== null) {
			$q->addWhere('p.project_status = ' . $status);
		}
		$company = $this->intParam('company');
		if ($company !== null) {
			$q->addWhere('p.project_company = ' . $company);
		}
		$like = $this->searchParam();
		if ($like !== null) {
			$q->addWhere('(p.project_name LIKE ' . $like . ' OR p.project_short_name LIKE ' . $like . ')');
		}
		$q->addOrder('p.project_name, p.project_id');
		$q->setLimit($limit + 1, $offset);
		$rows = $this->withProgress($q->loadList());
		return $this->page(array_map(array($this, 'project'), $rows), $limit, $offset);
	}

	function getProject($id)
	{
		$this->requireModule('projects');
		if (!getPermission('projects', 'view', $id)) {
			$this->fail(404, 'not_found', 'No such project.');
		}
		$q = $this->projectQuery();
		$q->addWhere('p.project_id = ' . (int)$id);
		$row = $q->loadHash();
		if (!$row) {
			$this->fail(404, 'not_found', 'No such project.');
		}
		list($row) = $this->withProgress(array($row));
		return array('data' => $this->project($row));
	}

	/**
	 * POST /v1/projects: a new project, as the project form makes it (creator: the token's
	 * user; owner: them unless owner_id says otherwise; company: theirs unless company_id
	 * names another company they can see).
	 */
	function createProject()
	{
		$this->requireModule('projects', true);
		if (!getPermission('projects', 'add')) {
			$this->fail(403, 'forbidden', 'You may not add projects.');
		}
		$body = $this->body(array('name', 'short_name', 'company_id', 'description', 'start_date', 'end_date',
			'owner_id', 'status', 'priority'));
		if (!isset($body['name'])) {
			$this->fail(400, 'invalid_parameter', 'name is required.');
		}
		$project = new CProject;
		$project->project_id = 0;
		$project->project_name = $this->nameValue($body['name']);
		$short = isset($body['short_name']) ? $this->nameValue($body['short_name']) : $project->project_name;
		$project->project_short_name = mb_substr($short, 0, 10);
		$company = isset($body['company_id'])
			? $this->intValue($body['company_id'], 1, PHP_INT_MAX, 'company_id') : (int)$this->AppUI->user_company;
		if (!$company) {
			$this->fail(400, 'invalid_parameter', 'company_id is required: your user belongs to no company.');
		}
		$q = new DBQuery;
		$q->addTable('companies');
		$q->addQuery('company_id');
		$q->addWhere('company_id = ' . $company);
		if (!$q->loadResult() || !getPermission('companies', 'view', $company)) {
			$this->fail(400, 'invalid_parameter', 'company_id must be a company you can see.');
		}
		$project->project_company = $company;
		$project->project_company_internal = 0;
		$project->project_description = $this->text($body, 'description');
		$owner = isset($body['owner_id']) ? $this->intValue($body['owner_id'], 1, PHP_INT_MAX, 'owner_id') : $this->user_id;
		$q = new DBQuery;
		$q->addTable('users');
		$q->addQuery('user_id');
		$q->addWhere('user_id = ' . $owner);
		if (!$q->loadResult()) {
			$this->fail(400, 'invalid_parameter', 'owner_id must be a user (see GET /v1/users).');
		}
		$project->project_owner = $owner;
		$project->project_creator = $this->user_id;
		$start = $this->dateValue($body['start_date'] ?? date('Y-m-d'), 'start_date', 0);
		$end = isset($body['end_date']) ? $this->dateValue($body['end_date'], 'end_date', 23) : null;
		if ($end !== null && strlen($body['end_date']) == 10) {
			$end = substr($end, 0, 10) . ' 23:59:59';
		}
		$this->checkDates($start, $end);
		$project->project_start_date = $start;
		$project->project_end_date = $end;
		$statuses = dPgetSysVal('ProjectStatus');
		$status = isset($body['status']) ? $this->intValue($body['status'], 0, 99, 'status') : 0;
		if (!isset($statuses[$status])) {
			$this->fail(400, 'invalid_parameter', 'status must be one of: ' . implode(', ', array_map(
				function ($k, $v) { return $k . ' (' . $v . ')'; }, array_keys($statuses), $statuses)) . '.');
		}
		$project->project_status = $status;
		$project->project_priority = isset($body['priority']) ? $this->intValue($body['priority'], -1, 1, 'priority') : 0;
		$project->project_type = 0;
		$project->project_private = 0;
		$project->project_color_identifier = 'FFFFFF';
		$project->project_percent_complete = 0;
		if (($msg = $project->store())) {
			$this->fail(422, 'not_saved', is_array($msg) ? implode(' ', $msg) : (string)$msg);
		}
		return $this->getProject((int)$project->project_id);
	}

	function listProjectTasks($id)
	{
		$this->requireModule('tasks');
		$this->getProject($id);
		return $this->taskList(array('t.task_project = ' . (int)$id));
	}

	function listTasks()
	{
		$this->requireModule('tasks');
		$where = array();
		$joins = array();
		$project = $this->intParam('project');
		if ($project !== null) {
			$where[] = 't.task_project = ' . $project;
		}
		$assigned = dPgetParam($_GET, 'assigned');
		if ($assigned !== null) {
			$uid = $assigned === 'me' ? $this->user_id : ((is_string($assigned) && ctype_digit($assigned)) ? (int)$assigned : -1);
			if ($uid < 0) {
				$this->fail(400, 'invalid_parameter', 'assigned must be "me" or a user id.');
			}
			$joins[] = array('user_tasks', 'ut', 'ut.task_id = t.task_id AND ut.user_id = ' . $uid);
		}
		$open = dPgetParam($_GET, 'open');
		if ($open !== null) {
			$where[] = $open ? 't.task_percent_complete < 100' : 't.task_percent_complete >= 100';
		}
		if (dPgetParam($_GET, 'overdue')) {
			$where[] = "t.task_percent_complete < 100 AND t.task_end_date < " . $this->quote(date('Y-m-d H:i:s'))
				. " AND t.task_end_date > '0000-00-00 00:00:00'";
		}
		$like = $this->searchParam();
		if ($like !== null) {
			$where[] = 't.task_name LIKE ' . $like;
		}
		return $this->taskList($where, $joins);
	}

	function getTask($id)
	{
		$this->requireModule('tasks');
		$task = $this->loadTask($id);
		$data = $this->task($this->taskRow($id));
		$data['description'] = $task->task_description;
		return array('data' => $data);
	}

	function updateTask($id)
	{
		$this->requireModule('tasks', true);
		$task = $this->loadTask($id);
		if (!getPermission('tasks', 'edit', $id)) {
			$this->fail(403, 'forbidden', 'You may not edit this task.');
		}
		$body = $this->body(array('percent_complete', 'priority', 'name', 'description', 'start_date', 'end_date', 'assignees',
			'depends_on', 'parent_id'));
		if (!$body) {
			$this->fail(400, 'invalid_body', 'Send at least one of percent_complete, priority, name, description, '
				. 'start_date, end_date, assignees, depends_on, parent_id.');
		}
		$dependsOn = array_key_exists('depends_on', $body)
			? $this->dependsOnValue($body['depends_on'], (int)$task->task_project, (int)$id) : null;
		$oldParent = (int)$task->task_parent;
		if (array_key_exists('parent_id', $body)) {
			$task->task_parent = $this->newParentValue($body['parent_id'], $task, $dependsOn);
		} elseif ($dependsOn && $oldParent > 0 && $oldParent != (int)$id) {
			$this->checkParentChain($oldParent, (int)$id, $dependsOn);
		}
		if (isset($body['name'])) {
			$task->task_name = $this->nameValue($body['name']);
		}
		if (isset($body['description'])) {
			$task->task_description = $this->text($body, 'description');
		}
		if (isset($body['start_date']) || isset($body['end_date'])) {
			if ((int)$task->task_dynamic == 1) {
				$this->fail(422, 'dynamic_task', 'The dates of this task come from its subtasks.');
			}
			if (!$task->canUserEditTimeInformation()) {
				$this->fail(403, 'forbidden', 'You may not edit the dates of this task.');
			}
			if (isset($body['start_date'])) {
				$task->task_start_date = $this->dateValue($body['start_date'], 'start_date', $this->dayStart());
			}
			if (isset($body['end_date'])) {
				$task->task_end_date = $this->dateValue($body['end_date'], 'end_date', $this->dayEnd());
			}
			$this->checkDates($task->task_start_date, $task->task_end_date);
		}
		$assignees = isset($body['assignees']) ? $this->assigneesValue($body['assignees']) : null;
		if (isset($body['percent_complete'])) {
			if ((int)$task->task_dynamic == 1) {
				$this->fail(422, 'dynamic_task', 'The progress of this task comes from its subtasks.');
			}
			$pc = $this->intValue($body['percent_complete'], 0, 100, 'percent_complete');
			$task->task_percent_complete = $pc;
			if ($pc >= 100 && (!$task->task_end_date || $task->task_end_date == '0000-00-00 00:00:00')) {
				$task->task_end_date = date('Y-m-d H:i:s');
			}
		}
		if (isset($body['priority'])) {
			$task->task_priority = $this->intValue($body['priority'], -1, 1, 'priority');
		}
		$prevDeps = null;
		if ($dependsOn !== null) {
			// Apply before store() so CTask::check() validates the new dependencies (e.g. removing a
			// dependency while moving under that task), and roll back if store() refuses the change.
			$prevDeps = (string)$task->getDependencies();
			$this->setDependencies($task, $dependsOn);
		}
		if (($msg = $task->store())) {
			if ($prevDeps !== null) {
				$task->updateDependencies($prevDeps);
			}
			$this->fail(422, 'not_saved', is_array($msg) ? implode(' ', $msg) : (string)$msg);
		}
		if ($oldParent > 0 && $oldParent != (int)$task->task_parent && $oldParent != (int)$id) {
			// store() leaves the old parent alone when the task moves to the top level.
			$old = new CTask;
			$old->load($oldParent); // recalculates a dynamic task from its subtasks
			if ((int)$old->task_parent > 0 && (int)$old->task_parent != $oldParent) {
				$old->updateDynamics();
			}
		}
		if ($assignees !== null) {
			$this->assign($task, $assignees);
		}
		if (isset($body['end_date']) || isset($body['percent_complete'])) {
			$task->addReminder();
		}
		return $this->withWarnings($this->savedTask($id));
	}

	/**
	 * DELETE /v1/tasks/{id}: removes a planning mistake. A task with subtasks or with work
	 * logged on it is refused (409): those keep history, and stay for the web pages to delete.
	 * Tasks that depended on it lose that dependency.
	 */
	function deleteTask($id)
	{
		$this->requireModule('tasks', true);
		$task = $this->loadTask($id);
		if (!getPermission('tasks', 'delete', $id)) {
			$this->fail(403, 'forbidden', 'You may not delete this task.');
		}
		$q = new DBQuery;
		$q->addTable('tasks');
		$q->addQuery('COUNT(*)');
		$q->addWhere('task_parent = ' . (int)$id . ' AND task_id <> ' . (int)$id);
		if ((int)$q->loadResult() > 0) {
			$this->fail(409, 'has_subtasks', 'This task has subtasks: delete them first, or delete it in dotPulse.');
		}
		$q = new DBQuery;
		$q->addTable('task_log');
		$q->addQuery('COUNT(*)');
		$q->addWhere('task_log_task = ' . (int)$id);
		if ((int)$q->loadResult() > 0 || (float)$task->task_hours_worked > 0) {
			$this->fail(409, 'has_work', 'Work is logged on this task: it can only be deleted in dotPulse.');
		}
		$q = new DBQuery;
		$q->addTable('task_dependencies');
		$q->addQuery('dependencies_task_id');
		$q->addWhere('dependencies_req_task_id = ' . (int)$id);
		$dependents = array_map('intval', $q->loadColumn());
		$name = $task->task_name;
		$project = (int)$task->task_project;
		if (($msg = $task->delete())) {
			$this->fail(422, 'not_deleted', is_array($msg) ? implode(' ', $msg) : $this->AppUI->_((string)$msg));
		}
		$q = new DBQuery;
		$q->setDelete('task_dependencies');
		$q->addWhere('dependencies_req_task_id = ' . (int)$id);
		$q->exec();
		$q = new DBQuery;
		$q->setDelete('task_claims');
		$q->addWhere('task_id = ' . (int)$id);
		$q->exec();
		return array('data' => array('id' => (int)$id, 'name' => $name, 'project_id' => $project, 'deleted' => true,
			'dependents_updated' => $dependents));
	}

	/**
	 * POST /v1/tasks/{id}/claim {"agent": "..."}: marks the task as being worked on by one
	 * agent (a session, a worktree), so agents working in parallel do not pick the same task.
	 * The first claim wins: another agent gets 409 until it is released. Claiming again with
	 * the same agent name renews it. Assignees do not change.
	 */
	function claimTask($id)
	{
		$this->requireModule('tasks', true);
		$this->loadTask($id);
		if (!getPermission('tasks', 'edit', $id)) {
			$this->fail(403, 'forbidden', 'You may not edit this task.');
		}
		$body = $this->body(array('agent'));
		$agent = $this->agentValue($body['agent'] ?? null);
		// One row per task (primary key): of two agents claiming at once, one insert is ignored.
		// Who holds the claim is read back rather than taken from the affected row count,
		// which some servers report as 1 for an ignored insert.
		db_exec('INSERT IGNORE INTO ' . dPgetConfig('dbprefix', '') . 'task_claims'
			. ' (task_id, claim_agent, claim_user, claim_token, claim_date) VALUES ('
			. (int)$id . ', ' . $this->quote($agent) . ', ' . $this->user_id . ', '
			. $this->quote(mb_substr($this->token_name, 0, 100)) . ', ' . $this->quote(date('Y-m-d H:i:s')) . ')');
		$claim = $this->claimOf($id);
		if (!$claim || $claim['agent'] !== $agent || $claim['user_id'] != $this->user_id) {
			$this->fail(409, 'claimed', $claim
				? 'Task ' . $id . ' is claimed by "' . $claim['agent'] . '" since ' . $claim['since'] . '.'
				: 'Task ' . $id . ' could not be claimed: try again.');
		}
		// The holder claiming again renews the claim.
		$q = new DBQuery;
		$q->addTable('task_claims');
		$q->addUpdate('claim_date', date('Y-m-d H:i:s'));
		$q->addWhere('task_id = ' . (int)$id . ' AND claim_user = ' . $this->user_id . ' AND claim_agent = ' . $this->quote($agent));
		$q->exec();
		return $this->savedTask($id);
	}

	/**
	 * DELETE /v1/tasks/{id}/claim?agent=...: ends the agent's claim. With force=1 it ends
	 * whoever's claim it is (a session that stopped without releasing its task).
	 */
	function releaseTask($id)
	{
		$this->requireModule('tasks', true);
		$this->loadTask($id);
		if (!getPermission('tasks', 'edit', $id)) {
			$this->fail(403, 'forbidden', 'You may not edit this task.');
		}
		$force = dPgetParam($_GET, 'force') === '1';
		$claim = $this->claimOf($id);
		if ($claim && !$force) {
			$agent = $this->agentValue(dPgetParam($_GET, 'agent'));
			if ($claim['agent'] !== $agent || $claim['user_id'] != $this->user_id) {
				$this->fail(409, 'claimed', 'Task ' . $id . ' is claimed by "' . $claim['agent'] . '", not by "' . $agent
					. '": add force=1 to release it anyway.');
			}
		}
		if ($claim) {
			$q = new DBQuery;
			$q->setDelete('task_claims');
			$q->addWhere('task_id = ' . (int)$id);
			$q->exec();
		}
		return $this->savedTask($id);
	}

	function agentValue($value)
	{
		if (!is_string($value) || trim($value) === '' || mb_strlen($value) > 100) {
			$this->fail(400, 'invalid_parameter', 'agent must be a name of 1 to 100 characters for the session or worktree.');
		}
		return trim((string)preg_replace('/[\x00-\x1F\x7F]+/', ' ', $value));
	}

	/** The task's claim as the API shows it, null when nobody has claimed it. */
	function claimOf($id)
	{
		$claims = $this->claims(array((int)$id));
		return $claims[(int)$id] ?? null;
	}

	function claims($ids)
	{
		$q = new DBQuery;
		$q->addTable('task_claims');
		$q->addQuery('task_id, claim_agent, claim_user, claim_date');
		$q->addWhere('task_id IN (' . implode(',', array_map('intval', $ids)) . ')');
		$out = array();
		foreach ($q->loadList() as $c) {
			$out[(int)$c['task_id']] = array(
				'agent' => $c['claim_agent'],
				'user_id' => (int)$c['claim_user'],
				'since' => $this->date($c['claim_date']),
			);
		}
		return $out;
	}

	/**
	 * POST /v1/projects/{id}/tasks: a new task in the project, as the task form makes it
	 * (owner and creator: the token's user; assigned to them unless assignees says otherwise).
	 */
	function createTask($project_id)
	{
		$this->getProject($project_id);
		$this->requireModule('tasks', true);
		if (!getPermission('tasks', 'add')) {
			$this->fail(403, 'forbidden', 'You may not add tasks.');
		}
		$body = $this->body(array('name', 'description', 'start_date', 'end_date', 'duration', 'duration_unit',
			'priority', 'milestone', 'parent_id', 'assignees', 'depends_on', 'percent_complete'));
		if (!isset($body['name'])) {
			$this->fail(400, 'invalid_parameter', 'name is required.');
		}
		$task = new CTask;
		$task->task_id = 0;
		$task->task_name = $this->nameValue($body['name']);
		$task->task_project = (int)$project_id;
		$task->task_description = $this->text($body, 'description');
		$task->task_owner = $this->user_id;
		$task->task_creator = $this->user_id;
		$task->task_access = 0;
		$task->task_dynamic = 0;
		$task->task_status = 0;
		$task->task_percent_complete = isset($body['percent_complete'])
			? $this->intValue($body['percent_complete'], 0, 100, 'percent_complete') : 0;
		$task->task_priority = isset($body['priority']) ? $this->intValue($body['priority'], -1, 1, 'priority') : 0;
		$task->task_milestone = empty($body['milestone']) ? 0 : 1;
		$start = $this->dateValue($body['start_date'] ?? date('Y-m-d'), 'start_date', $this->dayStart());
		if (isset($body['end_date'])) {
			$end = $this->dateValue($body['end_date'], 'end_date', $this->dayEnd());
		} else {
			$defaultEnd = substr($start, 0, 10) . sprintf(' %02d:00:00', $this->dayEnd());
			$end = $defaultEnd < $start ? $start : $defaultEnd;
		}
		$this->checkDates($start, $end);
		$task->task_start_date = $start;
		$task->task_end_date = $end;
		if (isset($body['duration'])) {
			if (!is_numeric($body['duration']) || $body['duration'] < 0 || $body['duration'] > 99999) {
				$this->fail(400, 'invalid_parameter', 'duration must be a number between 0 and 99999.');
			}
			$task->task_duration = (float)$body['duration'];
		}
		$unit = isset($body['duration_unit']) ? $body['duration_unit'] : 'hours';
		if ($unit !== 'hours' && $unit !== 'days') {
			$this->fail(400, 'invalid_parameter', 'duration_unit must be "hours" or "days".');
		}
		$task->task_duration_type = $unit == 'days' ? 24 : 1;
		$task->task_parent = 0;
		if (isset($body['parent_id']) && $body['parent_id'] !== null && $body['parent_id'] !== '') {
			$task->task_parent = $this->parentValue($body['parent_id'], $project_id);
		}
		$assignees = isset($body['assignees']) ? $this->assigneesValue($body['assignees']) : array($this->user_id);
		$dependsOn = isset($body['depends_on']) ? $this->dependsOnValue($body['depends_on'], (int)$project_id, 0) : array();
		if ($task->task_parent && $dependsOn) {
			$this->checkParentChain($task->task_parent, 0, $dependsOn);
		}
		if (($msg = $task->store())) {
			$this->fail(422, 'not_saved', is_array($msg) ? implode(' ', $msg) : (string)$msg);
		}
		$this->assign($task, $assignees);
		if ($dependsOn) {
			$this->setDependencies($task, $dependsOn);
		}
		$task->addReminder();
		return $this->withWarnings($this->savedTask((int)$task->task_id));
	}

	/** GET /v1/users: the users the token's user may assign tasks to, as the task form lists them. */
	function listUsers()
	{
		$this->requireModule('tasks');
		$perms =& $this->AppUI->acl();
		$data = array();
		foreach ($perms->getPermittedUsers('tasks') as $id => $name) {
			$data[] = array('id' => (int)$id, 'name' => $name);
		}
		return array('data' => $data);
	}

	function listTaskLogs($id)
	{
		$this->requireModule('tasks');
		$this->loadTask($id);
		if (!getPermission('task_log', 'access') || !getPermission('task_log', 'view', $id)) {
			$this->fail(403, 'forbidden', 'You may not read the logs of this task.');
		}
		list($limit, $offset) = $this->paging();
		$q = new DBQuery;
		$q->addTable('task_log');
		$q->addQuery('task_log_id, task_log_task, task_log_creator, task_log_name, task_log_description, '
			. 'task_log_hours, task_log_date, task_log_costcode, task_log_problem');
		$q->addWhere('task_log_task = ' . (int)$id);
		$q->addOrder('task_log_date DESC, task_log_id DESC');
		$q->setLimit($limit + 1, $offset);
		return $this->page(array_map(array($this, 'taskLog'), $q->loadList()), $limit, $offset);
	}

	function addTaskLog($id)
	{
		$this->requireModule('tasks', true);
		$task = $this->loadTask($id);
		if (!getPermission('task_log', 'access') || (!getPermission('task_log', 'add') && !getPermission('task_log', 'edit'))
				|| !getPermission('tasks', 'edit', $id) || !getPermission('task_log', 'add', $id)) {
			$this->fail(403, 'forbidden', 'You may not log work on this task.');
		}
		$body = $this->body(array('hours', 'date', 'summary', 'description', 'costcode', 'problem', 'percent_complete'));
		if (!isset($body['hours']) || !is_numeric($body['hours']) || $body['hours'] < 0 || $body['hours'] > 999) {
			$this->fail(400, 'invalid_parameter', 'hours must be a number between 0 and 999.');
		}
		$date = isset($body['date']) ? $this->dateValue($body['date'], 'date') : date('Y-m-d H:i:s');
		// Checked before anything is saved: an invalid value used to answer 400 after the log
		// had been written.
		$percent = null;
		if (isset($body['percent_complete'])) {
			if ((int)$task->task_dynamic == 1) {
				$this->fail(422, 'dynamic_task', 'The progress of this task comes from its subtasks.');
			}
			$percent = $this->intValue($body['percent_complete'], 0, 100, 'percent_complete');
		}
		$log = new CTaskLog;
		$log->task_log_task = (int)$id;
		$log->task_log_creator = $this->user_id;
		$log->task_log_hours = round((float)$body['hours'], 3);
		$log->task_log_date = $date;
		$log->task_log_name = mb_substr($this->text($body, 'summary'), 0, 255);
		$log->task_log_description = $this->text($body, 'description');
		$log->task_log_costcode = mb_substr($this->text($body, 'costcode'), 0, 8);
		$log->task_log_problem = empty($body['problem']) ? 0 : 1;
		if (($msg = $log->store())) {
			$this->fail(422, 'not_saved', is_array($msg) ? implode(' ', $msg) : (string)$msg);
		}
		if ($percent !== null) {
			$task->task_percent_complete = $percent;
			if ($task->task_percent_complete >= 100
				&& (!$task->task_end_date || $task->task_end_date == '0000-00-00 00:00:00')) {
				$task->task_end_date = $date;
			}
			$task->store();
			$task->addReminder();
		} elseif ($task->task_parent && (int)$task->task_parent != (int)$task->task_id) {
			$parent = new CTask;
			$parent->load((int)$task->task_parent);
			$parent->updateDynamics();
		}
		$q = new DBQuery;
		$q->addTable('task_log');
		$q->addQuery('*');
		$q->addWhere('task_log_id = ' . (int)$log->task_log_id);
		return array('data' => $this->taskLog($q->loadHash()));
	}

	// ---- queries and permissions

	function projectQuery()
	{
		$q = new DBQuery;
		$q->addTable('projects', 'p');
		$q->addJoin('companies', 'c', 'c.company_id = p.project_company');
		$q->addQuery('p.project_id, p.project_name, p.project_short_name, p.project_company, c.company_name, '
			. 'p.project_status, p.project_priority, p.project_owner, p.project_start_date, p.project_end_date, '
			. 'p.project_percent_complete, p.project_color_identifier, p.project_description');
		$proj = new CProject;
		$proj->setAllowedSQL($this->user_id, $q, null, 'p');
		return $q;
	}

	/** Sets project_percent_complete from the tasks (the stored column is not kept up to date). */
	function withProgress($rows)
	{
		$pc = CProject::percentComplete(array_column($rows, 'project_id'));
		foreach ($rows as $i => $row) {
			$rows[$i]['project_percent_complete'] = $pc[(int)$row['project_id']] ?? 0;
		}
		return $rows;
	}

	/** Tasks of allowed projects that the user may view, in pages (see the class comment). */
	function taskList($where, $joins = array())
	{
		list($limit, $offset) = $this->paging();
		$q = $this->taskQuery();
		foreach ($joins as $j) {
			$q->innerJoin($j[0], $j[1], $j[2]);
		}
		foreach ($where as $w) {
			$q->addWhere($w);
		}
		$q->addOrder('t.task_project, t.task_start_date, t.task_id');
		// Rows the user may not access are skipped, so read in batches until the page is full.
		$kept = array();
		$pos = $offset;
		$next = null;
		while (true) {
			$batch = clone $q;
			$batch->setLimit(self::MAX_LIMIT, $pos);
			$rows = $batch->loadList();
			foreach ($rows as $row) {
				$pos++;
				if (!$this->canAccessTask($row)) {
					continue;
				}
				if (count($kept) == $limit) {
					$next = $pos - 1;
					break 2;
				}
				$kept[] = $row;
			}
			if (count($rows) < self::MAX_LIMIT) {
				break;
			}
		}
		return array('data' => $this->tasks($kept), 'meta' => array('limit' => $limit, 'offset' => $offset, 'next_offset' => $next));
	}

	function taskQuery()
	{
		$q = new DBQuery;
		$q->addTable('tasks', 't');
		$q->addJoin('projects', 'p', 'p.project_id = t.task_project');
		$q->addQuery('t.task_id, t.task_name, t.task_project, t.task_parent, t.task_milestone, t.task_owner, '
			. 't.task_start_date, t.task_end_date, t.task_duration, t.task_duration_type, t.task_status, '
			. 't.task_priority, t.task_percent_complete, t.task_dynamic, t.task_access, t.task_hours_worked');
		$proj = new CProject;
		$proj->setAllowedSQL($this->user_id, $q, null, 'p');
		$task = new CTask;
		foreach ($task->getAllowedSQL($this->user_id, 't.task_id') as $w) {
			$q->addWhere($w);
		}
		return $q;
	}

	function canAccessTask($row)
	{
		$task = new CTask;
		$task->task_id = $row['task_id'];
		$task->task_access = $row['task_access'];
		$task->task_project = $row['task_project'];
		$task->task_owner = $row['task_owner'];
		return getPermission('tasks', 'view', $row['task_id']) && $task->canAccess($this->user_id);
	}

	function taskRow($id)
	{
		$q = $this->taskQuery();
		$q->addWhere('t.task_id = ' . (int)$id);
		return $q->loadHash();
	}

	/** Reads a task directly by id after an already-authorized write (so self-unassignment still returns 200 and audits). */
	function savedTask($id)
	{
		$q = new DBQuery;
		$q->addTable('tasks', 't');
		$q->addQuery('t.task_id, t.task_name, t.task_project, t.task_parent, t.task_milestone, t.task_owner, '
			. 't.task_start_date, t.task_end_date, t.task_duration, t.task_duration_type, t.task_status, '
			. 't.task_priority, t.task_percent_complete, t.task_dynamic, t.task_access, t.task_hours_worked, '
			. 't.task_description');
		$q->addWhere('t.task_id = ' . (int)$id);
		$row = $q->loadHash();
		if (!$row) {
			$this->fail(404, 'not_found', 'No such task.');
		}
		$data = $this->task($row);
		$data['description'] = $row['task_description'];
		return array('data' => $data);
	}

	/** The task when the user may view it (404 otherwise, so ids do not leak). */
	function loadTask($id)
	{
		$row = $this->taskRow($id);
		if (!$row || !$this->canAccessTask($row)) {
			$this->fail(404, 'not_found', 'No such task.');
		}
		$task = new CTask;
		$task->load((int)$id);
		return $task;
	}

	// ---- representations

	function project($r)
	{
		static $statuses = null;
		if ($statuses === null) {
			$statuses = dPgetSysVal('ProjectStatus');
		}
		return array(
			'id' => (int)$r['project_id'],
			'name' => $r['project_name'],
			'short_name' => $r['project_short_name'],
			'company' => array('id' => (int)$r['project_company'], 'name' => $r['company_name']),
			'status' => (int)$r['project_status'],
			'status_name' => $statuses[$r['project_status']] ?? null,
			'priority' => (int)$r['project_priority'],
			'owner_id' => (int)$r['project_owner'],
			'start_date' => $this->date($r['project_start_date']),
			'end_date' => $this->date($r['project_end_date']),
			'percent_complete' => (float)$r['project_percent_complete'],
			'color' => '#' . $r['project_color_identifier'],
			'description' => $r['project_description'],
		);
	}

	function task($r)
	{
		$list = $this->tasks(array($r));
		return $list[0];
	}

	function tasks($rows)
	{
		if (!$rows) {
			return array();
		}
		$ids = array_values(array_unique(array_map('intval', array_column($rows, 'task_id'))));
		$in = implode(',', $ids);

		$q = new DBQuery;
		$q->addTable('user_tasks', 'ut');
		$q->leftJoin('users', 'u', 'u.user_id = ut.user_id');
		$q->leftJoin('contacts', 'con', 'con.contact_id = u.user_contact');
		$q->addQuery('ut.task_id, ut.user_id, ut.perc_assignment, con.contact_first_name, con.contact_last_name');
		$q->addWhere('ut.task_id IN (' . $in . ')');
		$q->addOrder('ut.task_id, ut.user_id');
		$assigneesByTask = array();
		foreach ($q->loadList() as $a) {
			$assigneesByTask[(int)$a['task_id']][] = array(
				'user_id' => (int)$a['user_id'],
				'name' => trim($a['contact_first_name'] . ' ' . $a['contact_last_name']),
				'percent' => (int)$a['perc_assignment'],
			);
		}

		$q = new DBQuery;
		$q->addTable('task_log');
		$q->addQuery('task_log_task, SUM(task_log_hours) AS hours');
		$q->addWhere('task_log_task IN (' . $in . ')');
		$q->addGroup('task_log_task');
		$loggedByTask = array();
		foreach ($q->loadList() as $l) {
			$loggedByTask[(int)$l['task_log_task']] = (float)$l['hours'];
		}

		$q = new DBQuery;
		$q->addTable('task_dependencies');
		$q->addQuery('dependencies_task_id, dependencies_req_task_id');
		$q->addWhere('dependencies_task_id IN (' . $in . ')');
		$q->addOrder('dependencies_task_id, dependencies_req_task_id');
		$dependsOn = array();
		foreach ($q->loadList() as $d) {
			$dependsOn[(int)$d['dependencies_task_id']][] = (int)$d['dependencies_req_task_id'];
		}

		$claims = $this->claims($ids);

		$out = array();
		foreach ($rows as $r) {
			$tid = (int)$r['task_id'];
			$dynamic = (int)$r['task_dynamic'] == 1;
			$hours = $dynamic
				? (float)$r['task_hours_worked']
				: ((float)$r['task_hours_worked'] + ($loggedByTask[$tid] ?? 0.0));
			$out[] = array(
				'id' => $tid,
				'name' => $r['task_name'],
				'project_id' => (int)$r['task_project'],
				'parent_id' => (int)$r['task_parent'] == $tid ? null : (int)$r['task_parent'],
				'milestone' => (bool)$r['task_milestone'],
				'dynamic' => $dynamic,
				'owner_id' => (int)$r['task_owner'],
				'start_date' => $this->date($r['task_start_date']),
				'end_date' => $this->date($r['task_end_date']),
				'duration' => (float)$r['task_duration'],
				'duration_unit' => (int)$r['task_duration_type'] == 24 ? 'days' : 'hours',
				'status' => (int)$r['task_status'],
				'priority' => (int)$r['task_priority'],
				'percent_complete' => (int)$r['task_percent_complete'],
				'hours_worked' => round($hours, 3),
				'assignees' => $assigneesByTask[$tid] ?? array(),
				'depends_on' => $dependsOn[$tid] ?? array(),
				'claimed_by' => $claims[$tid] ?? null,
			);
		}
		return $out;
	}

	function taskLog($r)
	{
		return array(
			'id' => (int)$r['task_log_id'],
			'task_id' => (int)$r['task_log_task'],
			'creator_id' => (int)$r['task_log_creator'],
			'date' => $this->date($r['task_log_date']),
			'hours' => (float)$r['task_log_hours'],
			'summary' => $r['task_log_name'],
			'description' => $r['task_log_description'],
			'costcode' => $r['task_log_costcode'],
			'problem' => (bool)$r['task_log_problem'],
		);
	}

	/** Server local time as YYYY-MM-DDTHH:MM:SS; null for empty dates. */
	function date($value)
	{
		if (!$value || strpos($value, '0000-00-00') === 0) {
			return null;
		}
		return str_replace(' ', 'T', $value);
	}

	// ---- input

	function paging()
	{
		$limit = $this->intParam('limit');
		$offset = $this->intParam('offset');
		$limit = $limit === null ? 50 : $limit;
		if ($limit < 1 || $limit > self::MAX_LIMIT) {
			$this->fail(400, 'invalid_parameter', 'limit must be between 1 and ' . self::MAX_LIMIT . '.');
		}
		return array($limit, $offset === null ? 0 : $offset);
	}

	/** A list page fetched with limit + 1 rows: the extra row only tells there is more. */
	function page($items, $limit, $offset)
	{
		$more = count($items) > $limit;
		return array(
			'data' => array_slice($items, 0, $limit),
			'meta' => array('limit' => $limit, 'offset' => $offset, 'next_offset' => $more ? $offset + $limit : null),
		);
	}

	/** A non-negative integer query parameter, null when absent. */
	function intParam($name)
	{
		$value = dPgetParam($_GET, $name);
		if ($value === null || $value === '') {
			return null;
		}
		if (!is_string($value) || !ctype_digit($value) || strlen($value) > 9) {
			$this->fail(400, 'invalid_parameter', $name . ' must be a non-negative integer.');
		}
		return (int)$value;
	}

	function intValue($value, $min, $max, $name)
	{
		if (!is_int($value) && !(is_string($value) && preg_match('/^-?\d+$/', $value))) {
			$this->fail(400, 'invalid_parameter', $name . ' must be an integer.');
		}
		$value = (int)$value;
		if ($value < $min || $value > $max) {
			$this->fail(400, 'invalid_parameter', $name . " must be between $min and $max.");
		}
		return $value;
	}

	/** A LIKE pattern (quoted) for the q parameter, null when absent. */
	function searchParam()
	{
		$q = dPgetParam($_GET, 'q');
		if ($q === null || $q === '') {
			return null;
		}
		if (!is_string($q) || mb_strlen($q) > 100) {
			$this->fail(400, 'invalid_parameter', 'q must be a string of at most 100 characters.');
		}
		return $this->quote('%' . addcslashes($q, '\\%_') . '%');
	}

	function quote($value)
	{
		$q = new DBQuery;
		return $q->quote($value);
	}

	function nameValue($value)
	{
		if (!is_string($value)) {
			$this->fail(400, 'invalid_parameter', 'name must be a non-empty string.');
		}
		$clean = trim((string)preg_replace('/[\r\n]+/', ' ', $value));
		if ($clean === '') {
			$this->fail(400, 'invalid_parameter', 'name must be a non-empty string.');
		}
		return mb_substr($clean, 0, 255);
	}

	/**
	 * YYYY-MM-DD or YYYY-MM-DDTHH:MM[:SS] as a MySQL datetime (400 otherwise). A date
	 * without a time gets $hour o'clock when given (task dates: the working day's start
	 * or end, as the task form sets them).
	 */
	function dateValue($value, $name, $hour = null)
	{
		$m = array();
		$valid = is_string($value)
			&& preg_match('/^(\d{4})-(\d{2})-(\d{2})(?:[T ](\d{2}):(\d{2})(?::(\d{2}))?)?$/', $value, $m)
			&& checkdate((int)$m[2], (int)$m[3], (int)$m[1])
			&& (!isset($m[4]) || ((int)$m[4] <= 23 && (int)$m[5] <= 59 && (!isset($m[6]) || $m[6] === '' || (int)$m[6] <= 59)));
		$ts = $valid ? strtotime($value) : false;
		if ($ts === false || date('Y-m-d', $ts) !== ($m[1] . '-' . $m[2] . '-' . $m[3])) {
			$this->fail(400, 'invalid_parameter', $name . ' must be YYYY-MM-DD or YYYY-MM-DDTHH:MM:SS.');
		}
		if ($hour !== null && strlen($value) == 10) {
			return date('Y-m-d', $ts) . sprintf(' %02d:00:00', $hour);
		}
		return date('Y-m-d H:i:s', $ts);
	}

	function dayStart()
	{
		return min(23, max(0, (int)dPgetConfig('cal_day_start', 8)));
	}

	function dayEnd()
	{
		return min(23, max(0, (int)dPgetConfig('cal_day_end', 17)));
	}

	function checkDates($start, $end)
	{
		if ($start && $end && strpos($start, '0000') !== 0 && strpos($end, '0000') !== 0
				&& strtotime($end) < strtotime($start)) {
			$this->fail(400, 'invalid_parameter', 'end_date must not be before start_date.');
		}
	}

	/** A list of user ids the token's user may assign tasks to (400 otherwise). */
	function assigneesValue($value)
	{
		if (!is_array($value) || count($value) > 50) {
			$this->fail(400, 'invalid_parameter', 'assignees must be a list of at most 50 user ids.');
		}
		$perms =& $this->AppUI->acl();
		$allowed = $perms->getPermittedUsers('tasks');
		$ids = array();
		foreach ($value as $id) {
			$id = $this->intValue($id, 1, PHP_INT_MAX, 'assignees');
			if (!isset($allowed[$id])) {
				$this->fail(400, 'invalid_parameter', 'User ' . $id . ' cannot be assigned (see GET /v1/users).');
			}
			$ids[$id] = $id;
		}
		return array_values($ids);
	}

	/** Replaces the task's assignees, each at 100%. */
	function assign($task, $ids)
	{
		$task->updateAssigned(implode(',', $ids), array_fill_keys($ids, 100));
	}

	/**
	 * The tasks a task depends on: at most 50 ids of tasks of the same project that the
	 * user can see, not the task itself, and none that already depends on the task
	 * (directly or through others), which would make a cycle. $task_id is 0 for a new task.
	 */
	function dependsOnValue($value, $project_id, $task_id)
	{
		if (!is_array($value) || count($value) > 50) {
			$this->fail(400, 'invalid_parameter', 'depends_on must be a list of at most 50 task ids.');
		}
		$ids = array();
		foreach ($value as $dep) {
			$dep = $this->intValue($dep, 1, PHP_INT_MAX, 'depends_on');
			if ($dep == $task_id) {
				$this->fail(400, 'invalid_parameter', 'A task cannot depend on itself.');
			}
			$row = $this->taskRow($dep);
			if (!$row || !$this->canAccessTask($row) || (int)$row['task_project'] != (int)$project_id) {
				$this->fail(400, 'invalid_parameter', 'depends_on must list tasks of the same project (task ' . $dep . ' is not one).');
			}
			$ids[$dep] = $dep;
		}
		if ($task_id && $ids) {
			// Walk what the new prerequisites depend on: reaching the task means a cycle.
			$seen = array();
			$todo = array_values($ids);
			while ($todo) {
				$q = new DBQuery;
				$q->addTable('task_dependencies');
				$q->addQuery('DISTINCT dependencies_req_task_id');
				$q->addWhere('dependencies_task_id IN (' . implode(',', array_map('intval', $todo)) . ')');
				$todo = array();
				foreach ($q->loadColumn() as $req) {
					$req = (int)$req;
					if ($req == $task_id) {
						$this->fail(400, 'invalid_parameter', 'These dependencies would make a cycle: a task in depends_on already depends on this task.');
					}
					if (!isset($seen[$req])) {
						$seen[$req] = true;
						$todo[] = $req;
					}
				}
			}
		}
		return array_values($ids);
	}

	/** The id of a task of the project that the user can see, to put another task under (400 otherwise). */
	function parentValue($value, $project_id)
	{
		$parent_id = $this->intValue($value, 1, PHP_INT_MAX, 'parent_id');
		$parent = $this->taskRow($parent_id);
		if (!$parent || !$this->canAccessTask($parent) || (int)$parent['task_project'] != (int)$project_id) {
			$this->fail(400, 'invalid_parameter', 'parent_id must be a task of this project.');
		}
		return $parent_id;
	}

	/** Walks $parent_id's parent chain and refuses cycles or ancestors that are dependencies (400). */
	function checkParentChain($parent_id, $task_id, $dependsOn)
	{
		$seen = array();
		$up = (int)$parent_id;
		while ($up && !isset($seen[$up])) {
			if ($task_id && $up == $task_id) {
				$this->fail(400, 'invalid_parameter', 'A task cannot be moved under one of its own subtasks.');
			}
			if ($dependsOn && in_array($up, $dependsOn)) {
				$this->fail(400, 'invalid_parameter', 'A task cannot be under a task it depends on (task ' . $up
					. '): remove that dependency first.');
			}
			$seen[$up] = true;
			$q = new DBQuery;
			$q->addTable('tasks');
			$q->addQuery('task_parent');
			$q->addWhere('task_id = ' . $up);
			$up = (int)$q->loadResult();
		}
	}

	/**
	 * The task_parent that moves an existing task under $value, or to the top level for
	 * null (stored as the task's own id). The new parent cannot be the task or one of its
	 * subtasks, nor (at any level) a task that this one depends on.
	 */
	function newParentValue($value, $task, $dependsOn)
	{
		$id = (int)$task->task_id;
		$parent_id = $value === null ? $id : $this->parentValue($value, (int)$task->task_project);
		if ($value !== null && $parent_id == $id) {
			$this->fail(400, 'invalid_parameter', 'A task cannot be its own parent.');
		}
		if ($parent_id != $id) {
			$deps = $dependsOn !== null
				? $dependsOn
				: array_values(array_filter(array_map('intval', explode(',', (string)$task->getDependencies()))));
			$this->checkParentChain($parent_id, $id, $deps);
		}
		$old_id = (int)$task->task_parent;
		if ($parent_id == $old_id) {
			return $parent_id;
		}
		// As when deleting: a parent whose dates and progress come from its subtasks keeps one.
		if ($old_id > 0 && $old_id != $id && dPgetConfig('check_task_empty_dynamic')) {
			$old = new CTask;
			$old->peek($old_id);
			if ((int)$old->task_dynamic == 1 && count($old->getChildren()) <= 1) {
				$this->fail(422, 'dynamic_task', 'This is the only subtask of task ' . $old_id
					. ', whose dates and progress come from its subtasks.');
			}
		}
		return $parent_id;
	}

	/** Replaces the task's dependencies (CTask::store() keeps no delays either). */
	function setDependencies($task, $ids)
	{
		$task->updateDependencies(implode(',', array_map('intval', $ids)));
	}

	/**
	 * Whether a task starting at $start clashes with a prerequisite ending at $end. A
	 * milestone has no duration: one dated without a time (stored with the working day's
	 * start and end) is reached at some point of its day, so nothing clashes on that day.
	 */
	function datesClash($start, $startMilestone, $end, $endMilestone)
	{
		if (!$start || !$end || $start >= $end) {
			return false;
		}
		if (substr($start, 0, 10) != substr($end, 0, 10)) {
			return true;
		}
		return !($startMilestone && substr($start, 11) == sprintf('%02d:00:00', $this->dayStart()))
			&& !($endMilestone && substr($end, 11) == sprintf('%02d:00:00', $this->dayEnd()));
	}

	/**
	 * Adds "warnings" to a saved task's answer when its dates clash with its dependencies:
	 * it starts before a task it depends on ends, or a task that depends on it starts
	 * before it ends. Dates are never moved for the caller.
	 */
	function withWarnings($result)
	{
		$t = $result['data'];
		$warnings = array();
		$q = new DBQuery;
		$q->addTable('task_dependencies', 'td');
		$q->innerJoin('tasks', 't', 't.task_id = td.dependencies_req_task_id');
		$q->addQuery('t.task_id, t.task_name, t.task_end_date, t.task_milestone');
		$q->addWhere('td.dependencies_task_id = ' . (int)$t['id']);
		$q->addOrder('t.task_id');
		foreach ($q->loadList() as $r) {
			$end = $this->date($r['task_end_date']);
			if ($this->datesClash($t['start_date'], $t['milestone'], $end, (int)$r['task_milestone'])) {
				$warnings[] = 'It starts before task ' . $r['task_id'] . ' ("' . $r['task_name'] . '"), which it depends on, ends at ' . $end . '.';
			}
		}
		$q = new DBQuery;
		$q->addTable('task_dependencies', 'td');
		$q->innerJoin('tasks', 't', 't.task_id = td.dependencies_task_id');
		$q->addQuery('t.task_id, t.task_name, t.task_start_date, t.task_milestone');
		$q->addWhere('td.dependencies_req_task_id = ' . (int)$t['id']);
		$q->addOrder('t.task_id');
		foreach ($q->loadList() as $r) {
			$start = $this->date($r['task_start_date']);
			if ($this->datesClash($start, (int)$r['task_milestone'], $t['end_date'], $t['milestone'])) {
				$warnings[] = 'Task ' . $r['task_id'] . ' ("' . $r['task_name'] . '") depends on it but starts at ' . $start . ', before it ends.';
			}
		}
		if ($warnings) {
			$result['warnings'] = $warnings;
		}
		return $result;
	}

	/** Every change made through the API goes to the audit log, with the token's name. */
	function auditWrite($method, $route, $result)
	{
		$details = $method . ' /' . $route;
		$id = $result['data']['id'] ?? null;
		if ($method == 'POST' && $id) {
			$details .= ' -> ' . $id;
		}
		$details .= ' (token "' . $this->token_name . '")';
		$object = $route == 'v1/projects' ? 'projects' : (strpos($route, 'v1/tasks/') === 0 || $method == 'POST' ? 'tasks' : '');
		$object_id = 0;
		if (preg_match('#^v1/tasks/(\d+)#', $route, $m)) {
			$object_id = (int)$m[1];
		} elseif ($method == 'POST' && $id) {
			$object_id = (int)$id;
		}
		dPaudit('api.write', $details, $object, $object_id, $this->user_id, $this->username);
	}

	function text($body, $key)
	{
		if (!isset($body[$key])) {
			return '';
		}
		if (!is_string($body[$key])) {
			$this->fail(400, 'invalid_parameter', $key . ' must be a string.');
		}
		return $body[$key];
	}

	/** The JSON request body, keeping only the allowed keys. */
	function body($allowed)
	{
		$type = $_SERVER['CONTENT_TYPE'] ?? '';
		if (stripos($type, 'application/json') !== 0) {
			$this->fail(415, 'unsupported_media_type', 'Send the body as application/json.');
		}
		$raw = $this->rawBody();
		if (strlen($raw) > self::BODY_LIMIT) {
			$this->fail(413, 'body_too_large', 'The body is too large.');
		}
		$data = json_decode($raw, true);
		if (!is_array($data)) {
			$this->fail(400, 'invalid_body', 'The body must be a JSON object.');
		}
		return array_intersect_key($data, array_flip($allowed));
	}

	function rawBody()
	{
		return (string)file_get_contents('php://input', false, null, 0, self::BODY_LIMIT + 1);
	}

	function json($value)
	{
		return json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
	}

	function fail($status, $code, $message, $allow = '')
	{
		throw new CApiError($status, $code, $message, $allow);
	}
}

class CApiError extends Exception
{
	var $status;
	var $code_name;
	var $allow;

	function __construct($status, $code, $message, $allow = '')
	{
		parent::__construct($message);
		$this->status = $status;
		$this->code_name = $code;
		$this->allow = $allow;
	}
}
