#!/bin/bash
# The installer on a database server with strict defaults (MySQL's: no zero dates), and an
# upgrade run afterwards. It replaces the sandbox's database: run reset-db.sh after it.
#
#   tests/installer.sh && ./reset-db.sh
set -u
. "$(dirname "$0")/lib.sh"
fail=0
check() { if [ "$2" = "$3" ]; then echo "PASS  $1"; else echo "FAIL  $1 (got '$2', want '$3')"; fail=1; fi; }
root() { dc exec -T db mariadb -uroot -proot -N "$@"; }
# install <mode>: the lines of the installer's page that report the result
install() {
	curl -s -X POST "$BASE/install/do_install_db.php" -d "mode=$1&do_db=1&dbtype=mysqli&dbhost=db&dbname=dotproject&dbuser=dotproject&dbpass=dotproject&dbprefix=dotp_" \
		| sed 's/<[^>]*>//g' | grep -E 'errors in|Fatal|setup' | tr -s ' \t' ' '
}
MODE=$(root -e "SELECT @@GLOBAL.sql_mode")
trap 'root -e "SET GLOBAL sql_mode=\"$MODE\""' EXIT
root -e "DROP DATABASE IF EXISTS dotproject; CREATE DATABASE dotproject;
	SET GLOBAL sql_mode='ONLY_FULL_GROUP_BY,STRICT_TRANS_TABLES,STRICT_ALL_TABLES,NO_ZERO_IN_DATE,NO_ZERO_DATE,ERROR_FOR_DIVISION_BY_ZERO'"
log_mark
R=$(install install)
check "strict server: installs without SQL errors" "$(grep -c 'There were 0 errors' <<<"$R")" "1"
check "strict server: version recorded" "$(db -e "SELECT COUNT(*) FROM dotp_dpversion WHERE last_db_update > '2020-01-01'")" "1"
before=$(db -e "SELECT last_db_update, last_code_update, code_version FROM dotp_dpversion")
R=$(install upgrade)
check "upgrade of the new installation succeeds" "$(grep -c 'successfully setup' <<<"$R")" "1"
check "and records the same version" "$(db -e "SELECT last_db_update, last_code_update, code_version FROM dotp_dpversion")" "$before"
# From an older date, parts already applied are accepted ("duplicate column").
db -e "UPDATE dotp_dpversion SET last_db_update='2026-10-01'"
R=$(install upgrade)
check "applying changes again succeeds" "$(grep -c 'successfully setup' <<<"$R")" "1"
check "and ends at the newest date" "$(db -e "SELECT last_db_update, last_code_update, code_version FROM dotp_dpversion")" "$before"
log_check "installer" || fail=1
exit $fail
