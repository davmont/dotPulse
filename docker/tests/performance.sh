#!/bin/bash
# Task lists for a user with rules on single tasks (the lists used to fail with an
# ambiguous column), and the answers that must not change with per-request caching.
#
#   ./reset-db.sh && tests/seed.sh && tests/performance.sh
set -u
. "$(dirname "$0")/lib.sh"
fail=0
log_mark
pass() { echo "PASS  $1"; }
nope() { echo "FAIL  $1"; fail=1; }

W=$(db -e "SELECT user_id FROM dotp_users WHERE user_username = 'worker'")
P=$(db -e "SELECT MAX(project_id) FROM dotp_projects WHERE project_name = 'Seed Project'")
# Two tasks of the worker's own, one with a rule that denies it.
add_task() {
	db -e "INSERT INTO dotp_tasks (task_name, task_project, task_owner, task_start_date, task_end_date, task_duration, task_duration_type, task_percent_complete, task_status)
		VALUES ('$1', $P, 1, NOW(), NOW() + INTERVAL 2 DAY, 2, 24, 0, 0); SET @t = LAST_INSERT_ID();
		UPDATE dotp_tasks SET task_parent = @t WHERE task_id = @t;
		INSERT INTO dotp_user_tasks (user_id, task_id, perc_assignment) VALUES ($W, @t, 100); SELECT @t"
}
T=$(add_task 'Perf allowed task')
D=$(add_task 'Perf denied task')
db -e "INSERT INTO dotp_dotpermissions (acl_id, user_id, section, axo, permission, allow, priority, enabled) VALUES (999999, '$W', 'tasks', '$D', 'view', 0, 1, 1)"
cleanup() { db -e "DELETE FROM dotp_dotpermissions WHERE acl_id = 999999; DELETE FROM dotp_user_tasks WHERE task_id IN ($T, $D); DELETE FROM dotp_tasks WHERE task_id IN ($T, $D); DELETE FROM dotp_gacl_aro_groups WHERE value = 'PerfTempRole'"; }
trap cleanup EXIT

login worker worker "$OUT/perf-worker.jar"
for page in "m=tasks" "m=tasks&a=todo" "m=projects&a=view&project_id=$P&tab=0"; do
	code=$(curl -s -b "$OUT/perf-worker.jar" -o "$OUT/perf.html" -w '%{http_code}' "$U?$page")
	if [ "$code" = 200 ] && grep -q 'Perf allowed task' "$OUT/perf.html" && ! grep -q 'Error executing' "$OUT/perf.html"; then
		pass "$page lists the allowed task"
	else
		nope "$page lists the allowed task (HTTP $code)"
	fi
	grep -q 'Perf denied task' "$OUT/perf.html" && nope "$page hides the denied task" || pass "$page hides the denied task"
done

# The permission table is filled again completely after a change to it (here: a role).
before=$(db -e "SELECT COUNT(*) FROM dotp_dotpermissions WHERE acl_id <> 999999")
login admin passwd "$OUT/perf-admin.jar"
AT=$(csrf_token "$OUT/perf-admin.jar")
curl -s -b "$OUT/perf-admin.jar" -o /dev/null "$U?m=system&u=roles" --data "csrf_token=$AT&dosql=do_role_aed&role_id=0&role_name=PerfTempRole&role_description=Temp"
RID=$(db -e "SELECT id FROM dotp_gacl_aro_groups WHERE value = 'PerfTempRole'")
[ -n "$RID" ] && pass "temporary role created ($RID)" || nope "temporary role created"
s=$(db -e "SELECT COUNT(*) FROM dotp_dotpermissions WHERE acl_id = 999999")
[ "$s" = 0 ] && pass "rebuild cleared synthetic permission row" || nope "rebuild cleared synthetic permission row ($s)"
n=$(db -e "SELECT COUNT(*) FROM dotp_dotpermissions")
[ "$n" -gt 0 ] && [ "$n" = "$before" ] && pass "permission rows rebuilt ($n)" || nope "permission rows rebuilt (got $n, want $before)"
if [ -n "$RID" ]; then
	curl -s -b "$OUT/perf-admin.jar" -o /dev/null "$U?m=system&u=roles" --data "csrf_token=$AT&dosql=do_role_aed&del=1&role_id=$RID"
fi
rem=$(db -e "SELECT COUNT(*) FROM dotp_gacl_aro_groups WHERE value = 'PerfTempRole'")
[ "$rem" = 0 ] && pass "temporary role deleted" || nope "temporary role deleted ($rem)"
for k in idx_pc_project:project_contacts idx_pd_project:project_departments idx_cfv_object:custom_fields_values idx_log_creator:task_log; do
	n=$(db -e "SELECT COUNT(*) FROM information_schema.statistics WHERE table_schema = DATABASE() AND index_name = '${k%:*}' AND table_name = 'dotp_${k#*:}'")
	[ "$n" -gt 0 ] && pass "index ${k%:*}" || nope "index ${k%:*}"
done
log_check "task lists" || fail=1
exit $fail
