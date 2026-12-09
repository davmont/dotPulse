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
# latin1, as an empty database made in a hosting panel often is: the installer changes it.
root -e "DROP DATABASE IF EXISTS dotproject; CREATE DATABASE dotproject CHARACTER SET latin1;
	SET GLOBAL sql_mode='ONLY_FULL_GROUP_BY,STRICT_TRANS_TABLES,STRICT_ALL_TABLES,NO_ZERO_IN_DATE,NO_ZERO_DATE,ERROR_FOR_DIVISION_BY_ZERO'"
log_mark
R=$(install install)
check "strict server: installs without SQL errors" "$(grep -c 'There were 0 errors' <<<"$R")" "1"
check "strict server: version recorded" "$(db -e "SELECT COUNT(*) FROM dotp_dpversion WHERE last_db_update > '2020-01-01'")" "1"
check "a latin1 database is changed to utf8mb4" "$(root -e "SELECT DEFAULT_CHARACTER_SET_NAME FROM information_schema.SCHEMATA WHERE SCHEMA_NAME='dotproject'")" "utf8mb4"
check "every table is InnoDB and utf8mb4" "$(db -e "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA='dotproject' AND (ENGINE<>'InnoDB' OR TABLE_COLLATION NOT LIKE 'utf8mb4%')")" "0"
before=$(db -e "SELECT last_db_update, last_code_update, code_version FROM dotp_dpversion")
R=$(install upgrade)
check "upgrade of the new installation succeeds" "$(grep -c 'successfully setup' <<<"$R")" "1"
check "and records the same version" "$(db -e "SELECT last_db_update, last_code_update, code_version FROM dotp_dpversion")" "$before"
# From an older date, parts already applied are accepted ("duplicate column").
db -e "UPDATE dotp_dpversion SET last_db_update='2026-10-01'"
R=$(install upgrade)
check "applying changes again succeeds" "$(grep -c 'successfully setup' <<<"$R")" "1"
check "and ends at the newest date" "$(db -e "SELECT last_db_update, last_code_update, code_version FROM dotp_dpversion")" "$before"
# The 20261206 step converts MyISAM tables to InnoDB.
db -e "ALTER TABLE dotp_budget ENGINE=MyISAM; ALTER TABLE dotp_tasks_ical ENGINE=MyISAM; UPDATE dotp_dpversion SET last_code_update='20260615'"
R=$(install upgrade)
check "an upgrade from before 20261206 succeeds" "$(grep -c 'successfully setup' <<<"$R")" "1"
check "and converts MyISAM tables to InnoDB" "$(db -e "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA='dotproject' AND ENGINE='MyISAM'")" "0"
check "and records the same version again" "$(db -e "SELECT last_db_update, last_code_update, code_version FROM dotp_dpversion")" "$before"
log_check "installer" || fail=1
exit $fail
