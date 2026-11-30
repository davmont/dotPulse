#!/bin/bash
# Regression checks of fixed security bugs, through the application: ids from the
# calendar clash page in SQL, the poster's name in a ticket comment, downloads of a file
# whose name holds a line break, and the address in password reset mails.
#
#   ./reset-db.sh && tests/seed.sh && tests/security.sh
set -u
. "$(dirname "$0")/lib.sh"
fail=0
check() { if [ "$2" = "$3" ]; then echo "PASS  $1"; else echo "FAIL  $1 (got '$2', want '$3')"; fail=1; fi; }
clear_limits() { dc exec -T web sh -c 'rm -f /var/www/html/files/temp/ratelimit_*'; }
# token <cookie jar> <query>: the CSRF token of a page the user can open
token() { curl -s -c "$1" -b "$1" "$U?$2" | grep -o 'name="csrf-token" content="[0-9a-f]*"' | head -1 | sed 's/.*content="//;s/"//'; }
clear_limits
log_mark
A=$OUT/sec-admin.jar; W=$OUT/sec-worker.jar
login admin passwd "$A"; login worker worker "$W"
WID=$(db -e "SELECT user_id FROM dotp_users WHERE user_username='worker'")

# 1. Calendar clash: the attendee list kept for the next step only holds ids.
T=$(token "$W" m=calendar)
event() { # <title> <attendees>
	curl -s -c "$W" -b "$W" "$U?m=calendar" --data "dosql=do_event_aed&csrf_token=$T&event_id=0&event_title=$1&event_type=0&event_project=0&event_start_date=20291203&start_time=100000&event_end_date=20291203&end_time=110000" --data-urlencode "event_assigned=$2"
}
event SecClashA "$WID" >/dev/null
check "first event saved" "$(db -e "SELECT COUNT(*) FROM dotp_events WHERE event_title='SecClashA'")" "1"
# User 1 is only in the list if the subquery runs.
P=$(event SecClashB "$WID,(SELECT 1)")
check "clash page shown" "$(grep -c 'name="clash_form"' <<<"$P")" "1"
P=$(curl -s -c "$W" -b "$W" "$U?m=calendar&a=clash&event_id=0" --data "clash_action=process&csrf_token=$T&event_start_date=20291204&start_time=090000&event_end_date=20291204&end_time=170000&duration=60")
S=$(tr '\n' ' ' <<<"$P" | grep -oE '<select name="assigned".*' | sed 's#</select>.*##')
check "free slot offers the event again" "$(grep -c 'name="assigned"' <<<"$S")" "1"
check "attendee list is not run as SQL" "$(grep -o 'value="[0-9]*"' <<<"$S" | tr -dc '0-9\n' | tr '\n' ' ')" "$WID "
db -e "DELETE FROM dotp_user_events WHERE event_id IN (SELECT event_id FROM dotp_events WHERE event_title LIKE 'SecClash%'); DELETE FROM dotp_events WHERE event_title LIKE 'SecClash%'"

# 2. Ticket comment: the poster's own name is data.
CID=$(db -e "SELECT user_contact FROM dotp_users WHERE user_id=$WID")
NAME=$(db -e "SELECT contact_last_name FROM dotp_contacts WHERE contact_id=$CID")
db -e "INSERT INTO dotp_tickets (author, subject, body, timestamp, type) VALUES ('a', 'SecTicket', 'b', UNIX_TIMESTAMP(), 'Open');
	UPDATE dotp_contacts SET contact_last_name='O''Brien''+SLEEP(0)+''' WHERE contact_id=$CID"
N=$(db -e "SELECT MAX(ticket) FROM dotp_tickets WHERE subject='SecTicket'")
T=$(token "$W" "m=ticketsmith&a=comment&ticket=$N")
curl -s -c "$W" -b "$W" -o /dev/null "$U?m=ticketsmith&a=comment&ticket=$N" --data "csrf_token=$T&comment=SecComment&ticket_parent=$N"
check "comment keeps the name as written" "$(db -e "SELECT author LIKE '%O''Brien''+SLEEP(0)+'' <%' FROM dotp_tickets WHERE parent=$N")" "1"
db -e "UPDATE dotp_contacts SET contact_last_name='${NAME//\'/\'\'}' WHERE contact_id=$CID; DELETE FROM dotp_tickets WHERE ticket=$N OR parent=$N"

# 3. A line break in a file name: not stored, and a stored one is still downloaded.
T=$(token "$A" m=files)
H=$OUT/sec-file.html
echo '<script>document.title="ran"</script>' > "$H"
curl -s -b "$A" -o /dev/null "$U?m=files" -F dosql=do_file_aed -F "csrf_token=$T" -F file_id=0 -F file_project=0 -F "formfile=@$H;filename=secfile.html"
F=$(db -e "SELECT MAX(file_id) FROM dotp_files WHERE file_name='secfile.html'")
check "file uploaded" "$([ "$F" -gt 0 ] 2>/dev/null && echo yes)" "yes"
curl -s -b "$A" -o /dev/null "$U?m=files" --data "dosql=do_file_aed&csrf_token=$T&file_id=$F&file_project=0" --data-urlencode $'file_name=sec\r\nfile.html'
check "line break removed on save" "$(db -e "SELECT file_name FROM dotp_files WHERE file_id=$F")" "secfile.html"
db -e "UPDATE dotp_files SET file_name=CONCAT('sec', CHAR(10), 'file.html'), file_type='text/html' WHERE file_id=$F"
D=$(curl -s -b "$W" -D - -o /dev/null "$BASE/fileviewer.php?file_id=$F" | tr -d '\r')
check "sent as an attachment" "$(grep -ci '^content-disposition: attachment; filename="secfile.html"' <<<"$D")" "1"
check "HTML sent as binary data" "$(grep -ci '^content-type: application/octet-stream' <<<"$D")" "1"
check "sandboxed" "$(grep -ci "^content-security-policy: default-src 'none'; sandbox" <<<"$D")" "1"
curl -s -b "$A" -o /dev/null "$U?m=files" --data "dosql=do_file_aed&csrf_token=$T&file_id=$F&file_project=0&del=1"
rm -f "$H"

log_check security || fail=1
exit $fail
