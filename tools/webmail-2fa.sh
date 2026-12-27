#!/bin/bash
# Two-step login of webmail: see who uses it, and help someone who is locked out.
#
#   sudo tools/webmail-2fa.sh list
#   sudo tools/webmail-2fa.sh unlock me@example.com   # after too many wrong codes
#   sudo tools/webmail-2fa.sh off me@example.com      # login with the password alone
#
# The user can turn it on again in webmail under Settings.
set -euo pipefail

source /etc/mailinabox.conf # load global vars
DB=$STORAGE_ROOT/mail/roundcube-2fa/two_factor.sqlite

usage() {
	echo "Usage: $0 list | unlock EMAIL | off EMAIL" >&2
	exit 1
}

# As www-data, so that webmail can still open every file that SQLite creates.
db() {
	sudo -u www-data sqlite3 -bail -cmd ".timeout 10000" "$DB" "$@"
}

case "${1:-}" in
	list) [ $# -eq 1 ] || usage ;;
	unlock|off) [ $# -eq 2 ] || usage ;;
	*) usage ;;
esac

if [ "$(id -u)" -ne 0 ]; then
	echo "Please run this with sudo." >&2
	exit 1
fi

if [ ! -s "$DB" ]; then
	echo "Nobody uses two-step login."
	exit 0
fi

if [ "$1" == "list" ]; then
	db "SELECT email || CASE WHEN locked_until > unixepoch() THEN ' (locked for ' || (locked_until - unixepoch()) || ' seconds)' ELSE '' END FROM accounts WHERE enrollment IS NOT NULL ORDER BY email;"
	exit 0
fi

EMAIL=${2,,}
QUOTED="'${EMAIL//\'/\'\'}'"

if [ "$(db "SELECT COUNT(*) FROM accounts WHERE email = $QUOTED AND enrollment IS NOT NULL;")" != "1" ]; then
	echo "$EMAIL doesn't use two-step login." >&2
	exit 1
fi

if [ "$1" == "unlock" ]; then
	db "UPDATE accounts SET failures = 0, locked_until = 0 WHERE email = $QUOTED;"
	echo "$EMAIL can enter a code again."
else
	db "BEGIN IMMEDIATE; DELETE FROM devices WHERE email = $QUOTED; DELETE FROM recovery_codes WHERE email = $QUOTED; DELETE FROM accounts WHERE email = $QUOTED; COMMIT;"
	echo "Two-step login is off for $EMAIL."
fi
