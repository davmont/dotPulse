#!/bin/bash
# REST API checks (api.php, docs/api.md): the on/off setting, token handling (created
# through the user's API tokens tab, shown once, read and write scopes, expiry,
# revocation, failed-attempt limit), every endpoint as admin, and the permission
# rules as worker and guest (private tasks, read-only roles, other users' tokens).
#
#   ./reset-db.sh && tests/seed.sh && tests/api.sh
set -u
. "$(dirname "$0")/lib.sh"
B=${DP_URL:-http://127.0.0.1:8089}
API=$B/api.php
fail=0
log_mark
clear_limits() { dc exec -T web sh -c 'rm -f /var/www/html/files/temp/ratelimit_*'; }
clear_limits

# call <token> <method> <path> [json body]: sets STATUS and BODY
call() {
	local args=(-s -o "$OUT/api-body" -w '%{http_code}' -X "$2")
	[ -n "$1" ] && args+=(-H "Authorization: Bearer $1")
	[ -n "${4:-}" ] && args+=(-H 'Content-Type: application/json' --data "$4")
	STATUS=$(curl "${args[@]}" "$API/$3")
	BODY=$(cat "$OUT/api-body")
}
# check <name> <expected status> [python expression on the decoded body "j"]
check() {
	local ok=1
	[ "$STATUS" = "$2" ] || ok=0
	if [ $ok = 1 ] && [ -n "${3:-}" ]; then
		python3 -c "import json,sys; j=json.loads(sys.argv[1]); sys.exit(0 if ($3) else 1)" "$BODY" 2>/dev/null || ok=0
	fi
	if [ $ok = 1 ]; then echo "PASS  $1"; else echo "FAIL  $1: HTTP $STATUS $(echo "$BODY" | cut -c1-300)"; fail=1; fi
}
# own_csrf <cookie jar> <user id>: the CSRF token from the user's own page (any role can open it)
own_csrf() {
	curl -s -b "$1" "$U?m=admin&a=viewuser&user_id=$2" | grep -o 'name="csrf_token" value="[0-9a-f]*"' | head -1 | sed 's/.*value="//;s/"//'
}
# new_token <user> <password> <scope> [expires days]: creates a token through the tab, prints it
new_token() {
	local jar=$OUT/api-$1.jar uid tab
	login "$1" "$2" "$jar"
	uid=$(db -e "SELECT user_id FROM dotp_users WHERE user_username = '$1'")
	curl -s -b "$jar" -o /dev/null "$U?m=admin&a=viewuser&user_id=$uid" --data \
		"dosql=do_api_token_aed&csrf_token=$(own_csrf "$jar" "$uid")&token_user=$uid&token_name=test+$3&token_scope=$3&token_expires=${4:-90}"
	tab=$(curl -s -b "$jar" "$U?m=admin&a=viewuser&user_id=$uid" | grep -o 'tab=[0-9]*">API tokens' | grep -o '[0-9]*' | head -1)
	curl -s -b "$jar" "$U?m=admin&a=viewuser&user_id=$uid&tab=$tab" | grep -o 'dpp_[0-9a-f]\{40\}' | head -1
}

API_WAS=$(db -e "SELECT config_value FROM dotp_config WHERE config_name = 'api_enabled'")
db -e "UPDATE dotp_config SET config_value = 'false' WHERE config_name = 'api_enabled'; DELETE FROM dotp_api_tokens"
call "" GET v1/me
check "API off: 404" 404 "j['error']['code'] == 'api_disabled'"
db -e "UPDATE dotp_config SET config_value = 'true' WHERE config_name = 'api_enabled'"

call "" GET v1/me
check "no token: 401" 401
call "dpp_0000000000000000000000000000000000000000" GET v1/me
check "unknown token: 401" 401

ADMIN_W=$(new_token admin passwd write)
ADMIN_R=$(new_token admin passwd read)
[ -n "$ADMIN_W" ] && [ -n "$ADMIN_R" ] && echo "PASS  tokens created in the API tokens tab" || { echo "FAIL  token creation"; fail=1; }
tab=$(curl -s -b "$OUT/api-admin.jar" "$U?m=admin&a=viewuser&user_id=1" | grep -o 'tab=[0-9]*">API tokens' | grep -o '[0-9]*' | head -1)
n=$(curl -s -b "$OUT/api-admin.jar" "$U?m=admin&a=viewuser&user_id=1&tab=$tab" | grep -c 'dpp_[0-9a-f]\{40\}')
[ "$n" = 0 ] && echo "PASS  token shown only once" || { echo "FAIL  token shown again ($n)"; fail=1; }
n=$(db -e "SELECT COUNT(*) FROM dotp_api_tokens WHERE token_hash = SHA2('$ADMIN_W', 256) AND token_hash <> '$ADMIN_W'")
[ "$n" = 1 ] && echo "PASS  only the SHA-256 is stored" || { echo "FAIL  token storage"; fail=1; }

P=$(db -e "SELECT MAX(project_id) FROM dotp_projects WHERE project_name = 'Seed Project'")
T=$(db -e "SELECT MIN(task_id) FROM dotp_tasks WHERE task_project = $P")
# Re-runnable: the seeded task as tests/seed.sh leaves it.
db -e "DELETE FROM dotp_task_log WHERE task_log_task = $T; UPDATE dotp_tasks SET task_percent_complete = 20 WHERE task_id = $T; DELETE FROM dotp_tasks WHERE task_name = 'Private admin task'"
call "$ADMIN_W" GET v1/me
check "me" 200 "j['data']['username'] == 'admin' and j['data']['token_scope'] == 'write'"
call "$ADMIN_W" GET v1/projects
check "projects" 200 "any(p['id'] == $P for p in j['data']) and j['meta']['next_offset'] is None"
call "$ADMIN_W" GET "v1/projects/$P"
check "project" 200 "j['data']['name'] == 'Seed Project' and j['data']['status_name'] == 'In Progress'"
call "$ADMIN_W" GET "v1/projects/$P/tasks?limit=1"
check "project tasks, paged" 200 "len(j['data']) == 1 and j['meta']['next_offset'] == 1"
call "$ADMIN_W" GET "v1/projects/$P/tasks?limit=1&offset=1"
check "project tasks, second page" 200 "len(j['data']) == 1 and j['meta']['next_offset'] is None"
call "$ADMIN_W" GET "v1/tasks?assigned=me&open=1"
check "my open tasks" 200 "len(j['data']) == 2 and j['data'][0]['assignees'][0]['user_id'] == 1"
call "$ADMIN_W" GET "v1/tasks/$T"
check "task" 200 "j['data']['id'] == $T and 'description' in j['data']"
call "$ADMIN_W" GET "v1/tasks?limit=500"
check "limit above 200: 400" 400
call "$ADMIN_W" GET "v1/nothing"
check "unknown endpoint: 404" 404
call "$ADMIN_W" PUT "v1/tasks/$T"
check "wrong method: 405" 405
STATUS=$(curl -s -o "$OUT/api-body" -w '%{http_code}' -H "Authorization: Bearer $ADMIN_W" "$API?route=/v1/me"); BODY=$(cat "$OUT/api-body")
check "route parameter instead of PATH_INFO" 200 "j['data']['id'] == 1"

call "$ADMIN_W" POST "v1/tasks/$T/logs" '{"hours": 1.5, "date": "2026-10-30", "summary": "API <b>log</b>", "description": "Done via the API", "percent_complete": 60}'
check "log work" 201 "j['data']['hours'] == 1.5 and j['data']['summary'] == 'API <b>log</b>' and j['data']['date'].startswith('2026-10-30')"
call "$ADMIN_W" GET "v1/tasks/$T/logs"
check "task logs" 200 "len(j['data']) == 1 and j['data'][0]['creator_id'] == 1"
call "$ADMIN_W" GET "v1/tasks/$T"
check "logging work set the progress and hours worked" 200 "j['data']['percent_complete'] == 60 and j['data']['hours_worked'] == 1.5"
call "$ADMIN_W" PATCH "v1/tasks/$T" '{"percent_complete": 100}'
check "update progress" 200 "j['data']['percent_complete'] == 100"
call "$ADMIN_W" PATCH "v1/tasks/$T" '{"percent_complete": 101}'
check "progress above 100: 400" 400
call "$ADMIN_W" PATCH "v1/tasks/$T" '{"task_name": "x"}'
check "unknown fields only: 400" 400
STATUS=$(curl -s -o "$OUT/api-body" -w '%{http_code}' -X PATCH -H "Authorization: Bearer $ADMIN_W" -H 'Content-Type: text/plain' --data '{"percent_complete": 5}' "$API/v1/tasks/$T")
check "body not JSON: 415" 415
call "$ADMIN_W" POST "v1/tasks/$T/logs" '{"hours": "lots"}'
check "invalid hours: 400" 400
call "$ADMIN_R" PATCH "v1/tasks/$T" '{"percent_complete": 10}'
check "read token cannot write: 403" 403 "j['error']['code'] == 'read_only_token'"
n=$(db -e "SELECT task_name FROM dotp_tasks WHERE task_id = $T")
[ "$n" = "Seed task A" ] && echo "PASS  task name untouched" || { echo "FAIL  task name changed: $n"; fail=1; }

# Search, overdue, users, creating tasks, editing and assigning them (for AI agents, see tools/mcp).
call "$ADMIN_W" GET "v1/projects?q=seed"
check "projects: search by name" 200 "any(p['id'] == $P for p in j['data'])"
call "$ADMIN_W" GET "v1/projects?q=%25"
check "projects: % is literal" 200 "not any(p['id'] == $P for p in j['data'])"
call "$ADMIN_W" GET "v1/tasks?q=task%20A"
check "tasks: search by name" 200 "[t['id'] for t in j['data']] == [$T]"
call "$ADMIN_W" GET "v1/users"
check "users" 200 "{1, 2} <= {u['id'] for u in j['data']} and all(u['name'] for u in j['data'])"
call "$ADMIN_W" POST "v1/projects/$P/tasks" '{"name": "API task <b>x</b>", "description": "From an agent", "start_date": "2030-01-02", "end_date": "2030-01-04T17:00", "priority": 1, "assignees": [2]}'
check "create a task" 201 "j['data']['name'] == 'API task <b>x</b>' and j['data']['project_id'] == $P and j['data']['owner_id'] == 1 and [a['user_id'] for a in j['data']['assignees']] == [2] and j['data']['assignees'][0]['name'] and j['data']['end_date'] == '2030-01-04T17:00:00' and j['data']['priority'] == 1"
NT=$(python3 -c "import json,sys; print(json.loads(sys.argv[1])['data']['id'])" "$BODY" 2>/dev/null || echo 0)
call "$ADMIN_W" POST "v1/projects/$P/tasks" '{"name": "API subtask", "parent_id": '"$NT"'}'
check "create a subtask, assigned to the token's user" 201 "j['data']['parent_id'] == $NT and [a['user_id'] for a in j['data']['assignees']] == [1] and j['data']['end_date'].endswith('T17:00:00')"
call "$ADMIN_W" POST "v1/projects/$P/tasks" '{"description": "no name"}'
check "create: name required" 400
call "$ADMIN_W" POST "v1/projects/$P/tasks" '{"name": "x", "start_date": "2030-01-05", "end_date": "2030-01-04"}'
check "create: end before start: 400" 400
call "$ADMIN_W" POST "v1/projects/$P/tasks" '{"name": "x", "assignees": [999999]}'
check "create: unknown assignee: 400" 400
call "$ADMIN_W" POST "v1/projects/$P/tasks" '{"name": "x", "parent_id": 999999}'
check "create: parent not in the project: 400" 400
call "$ADMIN_W" POST "v1/projects/999999/tasks" '{"name": "x"}'
check "create: unknown project: 404" 404
call "$ADMIN_R" POST "v1/projects/$P/tasks" '{"name": "x"}'
check "create: read token: 403" 403
n=$(db -e "SELECT COUNT(*) FROM dotp_tasks WHERE task_name = 'x'")
[ "$n" = 0 ] && echo "PASS  refused creations saved nothing" || { echo "FAIL  refused creations saved $n tasks"; fail=1; }
call "$ADMIN_W" PATCH "v1/tasks/$NT" '{"name": "API task &amp; renamed", "description": "Changed", "end_date": "2020-01-03", "start_date": "2020-01-01", "assignees": [1, 2]}'
check "edit name, dates and assignees" 200 "j['data']['name'] == 'API task &amp; renamed' and j['data']['description'] == 'Changed' and j['data']['end_date'] == '2020-01-03T17:00:00' and j['data']['start_date'] == '2020-01-01T08:00:00' and [a['user_id'] for a in j['data']['assignees']] == [1, 2]"
call "$ADMIN_W" PATCH "v1/tasks/$NT" '{"priority": 0}'
check "partial edit keeps HTML entities" 200 "j['data']['name'] == 'API task &amp; renamed'"
call "$ADMIN_W" GET "v1/tasks?assigned[]=1"
check "assigned array rejected without PHP warning" 400
call "$ADMIN_W" POST "v1/projects/$P/tasks" '{"name": "x", "start_date": "2026-02-31"}'
check "create: impossible calendar date: 400" 400
call "$ADMIN_W" POST "v1/projects/$P/tasks" '{"name": "x", "parent_id": 0}'
check "create: parent_id 0: 400" 400
call "$ADMIN_W" POST "v1/projects/$P/tasks" '{"name": "API late start", "start_date": "2030-01-02T19:30"}'
check "create: start past day end clamps default end" 201 "j['data']['start_date'] == '2030-01-02T19:30:00' and j['data']['end_date'] == '2030-01-02T19:30:00'"
call "$ADMIN_W" PATCH "v1/tasks/$NT" '{"name": "  "}'
check "edit: empty name: 400" 400
call "$ADMIN_W" GET "v1/tasks?overdue=1&project=$P"
check "overdue tasks" 200 "$NT in [t['id'] for t in j['data']] and $T not in [t['id'] for t in j['data']]"
# Dependency-tracking leaf (31) is not dynamic; umbrella task (1) refuses percent_complete.
db -e "UPDATE dotp_tasks SET task_dynamic = 31 WHERE task_id = $NT"
call "$ADMIN_W" GET "v1/tasks/$NT"
check "dependency-tracking task is not dynamic" 200 "j['data']['dynamic'] is False"
db -e "UPDATE dotp_tasks SET task_dynamic = 1 WHERE task_id = $NT"
call "$ADMIN_W" GET "v1/tasks/$NT"
check "umbrella task is dynamic" 200 "j['data']['dynamic'] is True"
call "$ADMIN_W" PATCH "v1/tasks/$NT" '{"percent_complete": 50}'
check "dynamic task refuses progress patch: 422" 422 "j['error']['code'] == 'dynamic_task'"
call "$ADMIN_W" POST "v1/tasks/$NT/logs" '{"hours": 1, "percent_complete": 50}'
check "dynamic task refuses progress on log: 422" 422 "j['error']['code'] == 'dynamic_task'"
db -e "UPDATE dotp_tasks SET task_dynamic = 0 WHERE task_id = $NT"
n=$(db -e "SELECT COUNT(*) FROM dotp_audit_log WHERE audit_event = 'api.write' AND audit_details LIKE '%token \"test write\"%'")
[ "$n" -ge 3 ] && echo "PASS  API changes in the audit log ($n)" || { echo "FAIL  API changes in the audit log: $n"; fail=1; }
n=$(db -e "SELECT COUNT(*) FROM dotp_audit_log WHERE audit_event = 'api.write' AND audit_details LIKE 'POST /v1/projects/$P/tasks -> $NT %'")
[ "$n" = 1 ] && echo "PASS  audit entry names the new task" || { echo "FAIL  audit entry for the new task: $n"; fail=1; }

# Dependencies: set on create and edit, shown on every task, no cycles, date clashes warned.
call "$ADMIN_W" POST "v1/projects/$P/tasks" '{"name": "API dep A", "start_date": "2030-02-01", "end_date": "2030-02-05"}'
DA=$(python3 -c "import json,sys; print(json.loads(sys.argv[1])['data']['id'])" "$BODY" 2>/dev/null || echo 0)
call "$ADMIN_W" POST "v1/projects/$P/tasks" '{"name": "API dep B", "start_date": "2030-02-03", "end_date": "2030-02-06", "depends_on": ['"$DA"']}'
check "create with depends_on, start clash warned" 201 "j['data']['depends_on'] == [$DA] and len(j['warnings']) == 1 and 'task $DA' in j['warnings'][0]"
DB_=$(python3 -c "import json,sys; print(json.loads(sys.argv[1])['data']['id'])" "$BODY" 2>/dev/null || echo 0)
call "$ADMIN_W" GET "v1/projects/$P/tasks?limit=200"
check "task lists show depends_on" 200 "[t['depends_on'] for t in j['data'] if t['id'] == $DB_] == [[$DA]] and all('claimed_by' in t for t in j['data'])"
call "$ADMIN_W" PATCH "v1/tasks/$DA" '{"depends_on": ['"$DB_"']}'
check "dependency cycle: 400" 400 "'cycle' in j['error']['message']"
call "$ADMIN_W" PATCH "v1/tasks/$DB_" '{"depends_on": ['"$DB_"']}'
check "depends on itself: 400" 400
call "$ADMIN_W" PATCH "v1/tasks/$DB_" '{"depends_on": [999999]}'
check "depends on an unknown task: 400" 400
call "$ADMIN_W" PATCH "v1/tasks/$DB_" '{"depends_on": "x"}'
check "depends_on not a list: 400" 400
call "$ADMIN_W" PATCH "v1/tasks/$DB_" '{"depends_on": []}'
check "depends_on [] removes them" 200 "j['data']['depends_on'] == [] and 'warnings' not in j"
call "$ADMIN_W" PATCH "v1/tasks/$DB_" '{"depends_on": ['"$DA"'], "start_date": "2030-02-10", "end_date": "2030-02-12"}'
check "dependency without clash: no warning" 200 "j['data']['depends_on'] == [$DA] and 'warnings' not in j"
call "$ADMIN_W" PATCH "v1/tasks/$DA" '{"end_date": "2030-02-11"}'
check "a prerequisite ending late warns about its dependents" 200 "len(j['warnings']) == 1 and 'task $DB_' in j['warnings'][0].lower()"

# A milestone dated without a time does not clash with work on its own day, either way round.
new_id() { python3 -c "import json,sys; print(json.loads(sys.argv[1])['data']['id'])" "$BODY" 2>/dev/null || echo 0; }
call "$ADMIN_W" POST "v1/projects/$P/tasks" '{"name": "API ms work", "start_date": "2030-04-01", "end_date": "2030-04-05", "percent_complete": 100}'
check "create with progress" 201 "j['data']['percent_complete'] == 100"
MA=$(new_id)
call "$ADMIN_W" POST "v1/projects/$P/tasks" '{"name": "x", "percent_complete": 101}'
check "create: progress above 100: 400" 400
call "$ADMIN_W" POST "v1/projects/$P/tasks" '{"name": "API ms", "milestone": true, "start_date": "2030-04-05", "depends_on": ['"$MA"']}'
check "milestone on the day its last task ends: no warning" 201 "'warnings' not in j"
MS=$(new_id)
call "$ADMIN_W" POST "v1/projects/$P/tasks" '{"name": "API ms next", "start_date": "2030-04-05", "end_date": "2030-04-08", "depends_on": ['"$MS"']}'
check "task starting on its milestone's day: no warning" 201 "'warnings' not in j"
MN=$(new_id)
call "$ADMIN_W" PATCH "v1/tasks/$MA" '{"priority": 1}'
check "the last task does not warn about the milestone" 200 "'warnings' not in j"
call "$ADMIN_W" PATCH "v1/tasks/$MS" '{"start_date": "2030-04-05T12:00"}'
check "milestone with a time before the task ends: warned" 200 "len(j['warnings']) == 1"
call "$ADMIN_W" PATCH "v1/tasks/$MS" '{"start_date": "2030-04-04"}'
check "milestone the day before: warned" 200 "len(j['warnings']) == 1"
call "$ADMIN_W" PATCH "v1/tasks/$MN" '{"depends_on": ['"$MA"']}'
check "a task (not a milestone) starting that day: warned" 200 "len(j['warnings']) == 1"

# Moving tasks: under another task, back to the top level, never in a circle.
call "$ADMIN_W" POST "v1/projects/$P/tasks" '{"name": "API phase"}'
PH=$(new_id)
call "$ADMIN_W" PATCH "v1/tasks/$MA" '{"parent_id": '"$PH"'}'
check "move a task under another" 200 "j['data']['parent_id'] == $PH and j['data']['percent_complete'] == 100"
call "$ADMIN_W" PATCH "v1/tasks/$PH" '{"parent_id": '"$MA"'}'
check "move under its own subtask: 400" 400 "'subtasks' in j['error']['message']"
call "$ADMIN_W" PATCH "v1/tasks/$PH" '{"parent_id": '"$PH"'}'
check "move under itself: 400" 400
call "$ADMIN_W" PATCH "v1/tasks/$MN" '{"parent_id": '"$MA"'}'
check "move under a task it depends on: 400" 400 "'depends on' in j['error']['message']"
call "$ADMIN_W" POST "v1/projects/$P/tasks" '{"name": "API bad child", "parent_id": '"$PH"', "depends_on": ['"$PH"']}'
check "create under a task it also depends on: 400" 400 "'depends on' in j['error']['message']"
call "$ADMIN_W" PATCH "v1/tasks/$MA" '{"depends_on": ['"$PH"']}'
check "depend on its own parent: 400" 400 "'depends on' in j['error']['message']"
call "$ADMIN_W" PATCH "v1/tasks/$MN" '{"depends_on": [], "parent_id": '"$MA"'}'
check "clear dependency and move under that task in one PATCH" 200 "j['data']['parent_id'] == $MA and j['data']['depends_on'] == []"
call "$ADMIN_W" PATCH "v1/tasks/$MA" '{"parent_id": 999999}'
check "move under an unknown task: 400" 400
call "$ADMIN_W" PATCH "v1/tasks/$MA" '{"priority": 0}'
check "other edits keep the parent" 200 "j['data']['parent_id'] == $PH"
db -e "UPDATE dotp_tasks SET task_dynamic = 1 WHERE task_id = $PH"
call "$ADMIN_W" GET "v1/tasks/$PH"
call "$ADMIN_W" PATCH "v1/tasks/$MN" '{"depends_on": [], "percent_complete": 0}'
call "$ADMIN_W" PATCH "v1/tasks/$MN" '{"parent_id": '"$PH"'}'
check "move under a dynamic task" 200 "j['data']['parent_id'] == $PH"
n=$(db -e "SELECT DATE(task_end_date) FROM dotp_tasks WHERE task_id = $PH")
[ "$n" = 2030-04-08 ] && echo "PASS  the new parent's dates follow the moved task" || { echo "FAIL  new parent's end date: $n"; fail=1; }
call "$ADMIN_W" PATCH "v1/tasks/$MN" '{"parent_id": null}'
check "move to the top level" 200 "j['data']['parent_id'] is None"
n=$(db -e "SELECT DATE(task_end_date) FROM dotp_tasks WHERE task_id = $PH")
[ "$n" = 2030-04-05 ] && echo "PASS  the old parent's dates are updated" || { echo "FAIL  old parent's end date: $n"; fail=1; }
EDYN_WAS=$(db -e "SELECT config_value FROM dotp_config WHERE config_name = 'check_task_empty_dynamic'")
db -e "UPDATE dotp_config SET config_value = 'true' WHERE config_name = 'check_task_empty_dynamic'"
call "$ADMIN_W" PATCH "v1/tasks/$MA" '{"parent_id": null}'
check "moving the only subtask of a dynamic task: 422" 422 "j['error']['code'] == 'dynamic_task'"
db -e "UPDATE dotp_config SET config_value = '$EDYN_WAS' WHERE config_name = 'check_task_empty_dynamic'"
db -e "UPDATE dotp_tasks SET task_dynamic = 0 WHERE task_id = $PH"
for id in $MN $MS $MA $PH; do call "$ADMIN_W" DELETE "v1/tasks/$id"; check "delete task $id again" 200; done

# Claims: one agent per task; the same agent renews; release by the agent or with force.
call "$ADMIN_W" POST "v1/tasks/$DB_/claim" '{"agent": "wt-1"}'
check "claim a task" 201 "j['data']['claimed_by']['agent'] == 'wt-1' and j['data']['claimed_by']['user_id'] == 1"
call "$ADMIN_W" POST "v1/tasks/$DB_/claim" '{"agent": "wt-2"}'
check "claimed by another agent: 409" 409 "'wt-1' in j['error']['message']"
call "$ADMIN_W" POST "v1/tasks/$DB_/claim" '{"agent": "wt-1"}'
check "the same agent renews its claim" 201 "j['data']['claimed_by']['agent'] == 'wt-1'"
call "$ADMIN_W" POST "v1/tasks/$DB_/claim" '{}'
check "claim without agent: 400" 400
call "$ADMIN_W" DELETE "v1/tasks/$DB_/claim?agent=wt-2"
check "release by another agent: 409" 409
call "$ADMIN_W" DELETE "v1/tasks/$DB_/claim?agent=wt-2&force=1"
check "forced release" 200 "j['data']['claimed_by'] is None"
call "$ADMIN_R" POST "v1/tasks/$DB_/claim" '{"agent": "wt-1"}'
check "claim: read token: 403" 403
call "$ADMIN_W" POST "v1/tasks/$DB_/claim" '{"agent": "wt-3"}'

# Delete: planning mistakes only; dependents lose the dependency, the claim goes too.
call "$ADMIN_W" DELETE "v1/tasks/$NT"
check "delete a task with subtasks: 409" 409 "j['error']['code'] == 'has_subtasks'"
call "$ADMIN_W" DELETE "v1/tasks/$T"
check "delete a task with work logged: 409" 409 "j['error']['code'] == 'has_work'"
call "$ADMIN_R" DELETE "v1/tasks/$DA"
check "delete: read token: 403" 403
call "$ADMIN_W" DELETE "v1/tasks/$DA"
check "delete a task" 200 "j['data']['deleted'] is True and j['data']['dependents_updated'] == [$DB_]"
call "$ADMIN_W" GET "v1/tasks/$DA"
check "deleted task is gone" 404
call "$ADMIN_W" GET "v1/tasks/$DB_"
check "its dependent lost the dependency" 200 "j['data']['depends_on'] == [] and j['data']['claimed_by']['agent'] == 'wt-3'"
call "$ADMIN_W" DELETE "v1/tasks/$DB_"
check "delete a claimed task" 200
n=$(db -e "SELECT COUNT(*) FROM dotp_task_claims WHERE task_id = $DB_")
[ "$n" = 0 ] && echo "PASS  deleting a task removes its claim" || { echo "FAIL  claim left after delete"; fail=1; }
n=$(db -e "SELECT COUNT(*) FROM dotp_audit_log WHERE audit_event = 'api.write' AND audit_object = 'tasks' AND audit_object_id = $DA AND audit_details LIKE 'DELETE /v1/tasks/$DA %'")
[ "$n" = 1 ] && echo "PASS  delete in the audit log" || { echo "FAIL  delete audit entries: $n"; fail=1; }

# Projects.
C=$(db -e "SELECT MIN(company_id) FROM dotp_companies")
call "$ADMIN_W" POST "v1/projects" '{"name": "API project <b>one</b>", "company_id": '"$C"', "start_date": "2030-01-01", "end_date": "2030-03-31", "status": 2, "description": "Planned by an agent"}'
check "create a project" 201 "j['data']['name'] == 'API project <b>one</b>' and j['data']['short_name'] == 'API projec' and j['data']['company']['id'] == $C and j['data']['status_name'] == 'In Planning' and j['data']['owner_id'] == 1 and j['data']['end_date'] == '2030-03-31T23:59:59'"
NP=$(python3 -c "import json,sys; print(json.loads(sys.argv[1])['data']['id'])" "$BODY" 2>/dev/null || echo 0)
call "$ADMIN_W" POST "v1/projects/$NP/tasks" '{"name": "API task in the new project"}'
check "tasks can be added to the new project" 201
call "$ADMIN_W" POST "v1/projects" '{"name": "API project two"}'
check "create a project: a user of no company must give company_id: 400" 400 "'company_id' in j['error']['message']"
call "$ADMIN_W" POST "v1/projects" '{"name": "API project two", "company_id": 999999}'
check "create a project: unknown company: 400" 400
call "$ADMIN_W" POST "v1/projects" '{"name": "API project two", "company_id": '"$C"', "status": 42}'
check "create a project: unknown status: 400" 400
call "$ADMIN_W" POST "v1/projects" '{"name": "API project two", "company_id": '"$C"', "owner_id": 999999}'
check "create a project: unknown owner: 400" 400
call "$ADMIN_W" POST "v1/projects" '{"company_id": '"$C"'}'
check "create a project: name required: 400" 400
call "$ADMIN_R" POST "v1/projects" '{"name": "API project two", "company_id": '"$C"'}'
check "create a project: read token: 403" 403
n=$(db -e "SELECT COUNT(*) FROM dotp_projects WHERE project_name LIKE 'API project%'")
[ "$n" = 1 ] && echo "PASS  refused projects saved nothing" || { echo "FAIL  projects saved: $n"; fail=1; }
n=$(db -e "SELECT COUNT(*) FROM dotp_audit_log WHERE audit_event = 'api.write' AND audit_object = 'projects' AND audit_object_id = $NP")
[ "$n" = 1 ] && echo "PASS  new project in the audit log" || { echo "FAIL  project audit entries: $n"; fail=1; }
db -e "DELETE FROM dotp_user_tasks WHERE task_id IN (SELECT task_id FROM dotp_tasks WHERE task_project = $NP); DELETE FROM dotp_tasks WHERE task_project = $NP; DELETE FROM dotp_projects WHERE project_id = $NP"
db -e "DELETE FROM dotp_user_tasks WHERE task_id IN (SELECT task_id FROM dotp_tasks WHERE task_name LIKE 'API %'); DELETE FROM dotp_tasks WHERE task_name LIKE 'API %'"

# A private task of the admin's: the worker neither sees nor reaches it.
db -e "INSERT INTO dotp_tasks (task_name, task_project, task_owner, task_start_date, task_end_date, task_access, task_parent) VALUES ('Private admin task', $P, 1, NOW(), NOW() + INTERVAL 1 DAY, 3, 0); UPDATE dotp_tasks SET task_parent = task_id WHERE task_name = 'Private admin task'"
PT=$(db -e "SELECT task_id FROM dotp_tasks WHERE task_name = 'Private admin task'")
WORKER=$(new_token worker worker write)
[ -n "$WORKER" ] && echo "PASS  worker creates their own token" || { echo "FAIL  worker token"; fail=1; }
call "$WORKER" GET "v1/projects/$P/tasks"
check "worker: private task not listed" 200 "not any(t['id'] == $PT for t in j['data']) and len(j['data']) >= 2"
call "$WORKER" GET "v1/tasks/$PT"
check "worker: private task is 404" 404
call "$WORKER" POST "v1/tasks/$PT/logs" '{"hours": 1}'
check "worker: cannot log on a private task" 404
call "$ADMIN_W" GET "v1/tasks/$PT"
check "admin: own private task" 200

# Another user's token: the worker cannot create or revoke it.
WJ=$OUT/api-worker.jar
AID=$(db -e "SELECT MIN(token_id) FROM dotp_api_tokens WHERE token_user = 1")
curl -s -b "$WJ" -o /dev/null "$U?m=admin&a=viewuser&user_id=1" --data "dosql=do_api_token_aed&csrf_token=$(own_csrf "$WJ" 2)&token_user=1&token_id=$AID&del=1"
n=$(db -e "SELECT COUNT(*) FROM dotp_api_tokens WHERE token_id = $AID")
[ "$n" = 1 ] && echo "PASS  worker cannot revoke the admin's token" || { echo "FAIL  worker revoked the admin's token"; fail=1; }
curl -s -b "$WJ" -o /dev/null "$U?m=admin&a=viewuser&user_id=1" --data "dosql=do_api_token_aed&csrf_token=$(own_csrf "$WJ" 2)&token_user=1&token_name=sneaky&token_scope=write&token_expires=0"
n=$(db -e "SELECT COUNT(*) FROM dotp_api_tokens WHERE token_name = 'sneaky'")
[ "$n" = 0 ] && echo "PASS  worker cannot create a token for the admin" || { echo "FAIL  worker created a token for the admin"; fail=1; }

# The guest role reads only: a write token does not change that, even when assigned.
GUEST=$(new_token guest guest write)
GID=$(db -e "SELECT user_id FROM dotp_users WHERE user_username = 'guest'")
db -e "INSERT IGNORE INTO dotp_user_tasks (user_id, task_id, perc_assignment) VALUES ($GID, $T, 100)"
call "$GUEST" PATCH "v1/tasks/$T" '{"percent_complete": 5}'
check "guest: assigned cannot edit, 403" 403
call "$GUEST" POST "v1/tasks/$T/logs" '{"hours": 1}'
check "guest: assigned cannot log work, 403" 403
db -e "DELETE FROM dotp_user_tasks WHERE user_id = $GID AND task_id = $T"
n=$(db -e "SELECT ROUND(task_percent_complete) FROM dotp_tasks WHERE task_id = $T")
[ "$n" = 100 ] && echo "PASS  guest did not change the task" || { echo "FAIL  guest changed the task ($n)"; fail=1; }
call "$GUEST" POST "v1/projects/$P/tasks" '{"name": "Guest task"}'
check "guest: cannot add tasks, 403 or 404" "$( [ "$STATUS" = 404 ] && echo 404 || echo 403)"
n=$(db -e "SELECT COUNT(*) FROM dotp_tasks WHERE task_name = 'Guest task'")
[ "$n" = 0 ] && echo "PASS  guest added no task" || { echo "FAIL  guest added a task"; fail=1; }
call "$GUEST" POST "v1/projects" '{"name": "Guest project", "company_id": 1}'
check "guest: cannot add projects, 403" 403
call "$GUEST" POST "v1/tasks/$T/claim" '{"agent": "guest"}'
check "guest: cannot claim, 403" 403
call "$GUEST" DELETE "v1/tasks/$T"
check "guest: cannot delete, 403" 403

# Disabled module is closed via the API.
db -e "UPDATE dotp_modules SET mod_active = 0 WHERE mod_directory = 'tasks'"
call "$ADMIN_W" GET "v1/tasks"
check "disabled tasks module: 403" 403
db -e "UPDATE dotp_modules SET mod_active = 1 WHERE mod_directory = 'tasks'"

# Self-unassignment on a Participant task returns 200 and still writes the audit entry.
db -e "INSERT INTO dotp_tasks (task_name, task_project, task_owner, task_start_date, task_end_date, task_access, task_parent) VALUES ('Participant API task', $P, 1, NOW(), NOW() + INTERVAL 2 DAY, 2, 0); UPDATE dotp_tasks SET task_parent = task_id WHERE task_name = 'Participant API task'"
PART=$(db -e "SELECT task_id FROM dotp_tasks WHERE task_name = 'Participant API task'")
db -e "INSERT INTO dotp_user_tasks (user_id, task_id, perc_assignment) VALUES (2, $PART, 100)"
call "$WORKER" PATCH "v1/tasks/$PART" '{"assignees": [1]}'
check "worker self-unassignment on participant task returns 200" 200 "j['data']['id'] == $PART and [a['user_id'] for a in j['data']['assignees']] == [1]"
n=$(db -e "SELECT COUNT(*) FROM dotp_audit_log WHERE audit_event = 'api.write' AND audit_details LIKE 'PATCH /v1/tasks/$PART %'")
[ "$n" = 1 ] && echo "PASS  self-unassignment recorded in audit log" || { echo "FAIL  self-unassignment audit count: $n"; fail=1; }
call "$WORKER" GET "v1/tasks/$PART"
check "worker can no longer view unassigned participant task" 404

# restrict_task_time_editing blocks date edits by non-owner assignees.
db -e "INSERT INTO dotp_user_tasks (user_id, task_id, perc_assignment) VALUES (2, $PART, 100)"
RTTE_WAS=$(db -e "SELECT config_value FROM dotp_config WHERE config_name = 'restrict_task_time_editing'")
db -e "UPDATE dotp_config SET config_value = 'true' WHERE config_name = 'restrict_task_time_editing'"
call "$WORKER" PATCH "v1/tasks/$PART" '{"end_date": "2030-03-01"}'
check "restrict_task_time_editing blocks worker date edit: 403" 403
call "$WORKER" PATCH "v1/tasks/$PART" '{"percent_complete": 50}'
check "restrict_task_time_editing allows worker progress edit: 200" 200 "j['data']['percent_complete'] == 50"
call "$ADMIN_W" PATCH "v1/tasks/$PART" '{"end_date": "2030-03-01"}'
check "restrict_task_time_editing allows admin date edit: 200" 200 "j['data']['end_date'] == '2030-03-01T17:00:00'"
db -e "UPDATE dotp_config SET config_value = '$RTTE_WAS' WHERE config_name = 'restrict_task_time_editing'"
db -e "DELETE FROM dotp_user_tasks WHERE task_id = $PART; DELETE FROM dotp_tasks WHERE task_id = $PART"

# Expiry and revocation.
db -e "UPDATE dotp_api_tokens SET token_expires = NOW() - INTERVAL 1 MINUTE WHERE token_hash = SHA2('$GUEST', 256)"
call "$GUEST" GET v1/me
check "expired token: 401" 401
WID=$(db -e "SELECT token_id FROM dotp_api_tokens WHERE token_hash = SHA2('$WORKER', 256)")
curl -s -b "$WJ" -o /dev/null "$U?m=admin&a=viewuser&user_id=2" --data "dosql=do_api_token_aed&csrf_token=$(own_csrf "$WJ" 2)&token_user=2&token_id=$WID&del=1"
call "$WORKER" GET v1/me
check "revoked token: 401" 401
n=$(db -e "SELECT COUNT(*) FROM dotp_api_tokens WHERE token_last_used IS NOT NULL AND token_hash = SHA2('$ADMIN_W', 256)")
[ "$n" = 1 ] && echo "PASS  last use recorded" || { echo "FAIL  last use not recorded"; fail=1; }

# Failed attempts are limited per address (20 in 10 minutes), valid tokens included after that.
for i in $(seq 1 20); do call "dpp_$(printf '%040d' "$i")" GET v1/me; done
call "$ADMIN_W" GET v1/me
check "too many failed attempts: 429" 429
clear_limits

# The MCP server (mcp/dotpulse-mcp.mjs) against this API, when Node is installed.
# mcp <token> <JSON-RPC lines...>: prints the replies, one per line, by id.
mcp() {
	local tok=$1; shift
	printf '%s\n' '{"jsonrpc":"2.0","id":0,"method":"initialize","params":{"protocolVersion":"2025-06-18","capabilities":{},"clientInfo":{"name":"api.sh","version":"1"}}}' \
		'{"jsonrpc":"2.0","method":"notifications/initialized"}' "$@" \
		| DOTPULSE_URL=$B DOTPULSE_ALLOW_HTTP=1 DOTPULSE_TOKEN=$tok timeout 60 node "$REPO_DIR/mcp/dotpulse-mcp.mjs" \
		| python3 -c "import json,sys; [print(json.dumps(m)) for m in sorted((json.loads(l) for l in sys.stdin), key=lambda m: m.get('id') or 0)]"
}
if command -v node >/dev/null; then
	R=$(mcp "$ADMIN_W" '{"jsonrpc":"2.0","id":1,"method":"tools/list"}' \
		'{"jsonrpc":"2.0","id":2,"method":"tools/call","params":{"name":"create_task","arguments":{"project_id":'"$P"',"name":"API MCP task","end_date":"2030-02-01"}}}' \
		'{"jsonrpc":"2.0","id":3,"method":"tools/call","params":{"name":"project_status","arguments":{"project_id":'"$P"'}}}' \
		'{"jsonrpc":"2.0","id":4,"method":"tools/call","params":{"name":"update_task","arguments":{"task_id":999999,"priority":1}}}')
	echo "$R" | python3 -c "
import json,sys
m={r['id']: r for r in map(json.loads, sys.stdin)}
ok=lambda c, n: print(('PASS  ' if c else 'FAIL  ') + 'MCP: ' + n) or c
t=lambda i: m[i]['result']['content'][0]['text']
r=[ok(m[0]['result']['serverInfo']['name'] == 'dotpulse', 'initialize'),
   ok('create_task' in [x['name'] for x in m[1]['result']['tools']], 'write token lists the write tools'),
   ok(not m[2]['result'].get('isError') and json.loads(t(2))['name'] == 'API MCP task', 'create_task'),
   ok(not m[3]['result'].get('isError') and json.loads(t(3))['tasks']['total'] >= 3, 'project_status'),
   ok(m[4]['result'].get('isError') is True, 'a failed call is a tool error')]
sys.exit(0 if all(r) else 1)" || fail=1
	R=$(mcp "$ADMIN_R" '{"jsonrpc":"2.0","id":1,"method":"tools/list"}' \
		'{"jsonrpc":"2.0","id":2,"method":"tools/call","params":{"name":"log_time","arguments":{"task_id":'"$T"',"hours":1}}}' \
		'{"jsonrpc":"2.0","id":3,"method":"tools/call","params":{"name":"my_tasks","arguments":{}}}')
	echo "$R" | python3 -c "
import json,sys
m={r['id']: r for r in map(json.loads, sys.stdin)}
ok=lambda c, n: print(('PASS  ' if c else 'FAIL  ') + 'MCP: ' + n) or c
r=[ok('log_time' not in [x['name'] for x in m[1]['result']['tools']], 'read token lists no write tools'),
   ok(m[2].get('error', {}).get('code') == -32602, 'read token cannot call log_time'),
   ok(not m[3]['result'].get('isError'), 'my_tasks')]
sys.exit(0 if all(r) else 1)" || fail=1
	db -e "DELETE FROM dotp_user_tasks WHERE task_id IN (SELECT task_id FROM dotp_tasks WHERE task_name = 'API MCP task'); DELETE FROM dotp_tasks WHERE task_name = 'API MCP task'"

	# The GitHub Action (integrations/github/dotpulse-github.mjs) with a merged pull request
	# that mentions the task and one that does not exist.
	cat > "$OUT/gh-event.json" <<-EOF
	{"action": "closed", "number": 45, "repository": {"full_name": "acme/web"}, "sender": {"login": "octocat"},
	 "pull_request": {"number": 45, "title": "Fix login DP-$T", "body": "See DP-999999", "merged": true,
	  "html_url": "https://github.com/acme/web/pull/45", "head": {"ref": "fix", "repo": {"full_name": "acme/web"}},
	  "base": {"ref": "main", "repo": {"full_name": "acme/web"}}}}
	EOF
	ghaction() {
		DOTPULSE_URL=$B DOTPULSE_TOKEN=$1 GITHUB_EVENT_NAME=pull_request GITHUB_EVENT_PATH=$OUT/gh-event.json \
			timeout 60 node "$REPO_DIR/integrations/github/dotpulse-github.mjs"
	}
	ghlogs() { db -e "SELECT COUNT(*) FROM dotp_task_log WHERE task_log_task = $T AND task_log_name = 'PR acme/web#45 merged: Fix login DP-$T' AND task_log_hours = 0"; }
	R=$(ghaction "$ADMIN_W"); rc=$?
	[ $rc = 0 ] && [ "$(ghlogs)" = 1 ] && echo "$R" | grep -q '^::warning::dotPulse: DP-999999' \
		&& echo "PASS  GitHub Action: logs the merged PR, warns about the unknown task" \
		|| { echo "FAIL  GitHub Action: exit $rc, $(ghlogs) logs: $R"; fail=1; }
	R=$(ghaction "$ADMIN_W"); rc=$?
	[ $rc = 0 ] && [ "$(ghlogs)" = 1 ] && echo "PASS  GitHub Action: a re-run logs nothing twice" \
		|| { echo "FAIL  GitHub Action re-run: exit $rc, $(ghlogs) logs: $R"; fail=1; }
	db -e "DELETE FROM dotp_task_log WHERE task_log_name LIKE 'PR acme/web#45 %'"
	R=$(ghaction "$ADMIN_R"); rc=$?
	[ $rc = 1 ] && [ "$(ghlogs)" = 0 ] && echo "PASS  GitHub Action: a read-only token fails the step" \
		|| { echo "FAIL  GitHub Action, read-only token: exit $rc: $R"; fail=1; }
else
	echo "SKIP  MCP server and GitHub Action: no node"
fi

db -e "UPDATE dotp_config SET config_value = '$API_WAS' WHERE config_name = 'api_enabled'; DELETE FROM dotp_api_tokens; DELETE FROM dotp_tasks WHERE task_id = $PT"
if log_since | grep -q 'dotPulse API:'; then echo "FAIL  API errors logged:"; log_since | grep 'dotPulse API:' | sed 's/^/      /' | head; fail=1; fi
log_check "api" || fail=1
exit $fail
