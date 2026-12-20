#!/bin/bash
# Say on the Work board when a Drive soak line has stopped telling us anything.
#
# A soak line that stops (its loop died, its account pool ran dry, it is still
# running a client the line was moved off) writes nothing, so nobody hears of
# it. Run once a day from the dev box, this reads all three lines:
#
#   rig      /soak/ledger.txt on the soak rig
#   mac      ~/soak-mac on the Mac mini (ledger, accounts.txt, next_account)
#   win      C:\soak-win on the Windows test box
#
# and finds, for each line:
#
#   stopped  its last ledger entry is older than STALE_HOURS (default 6)
#   red      a run that ended in the last WINDOW_HOURS (default 26: the day
#            between two daily checks and a margin) is not green: each is named,
#            not only the last
#   dry      its pool holds fewer than POOL_DAYS (default 2) days of accounts
#   stale    its last run's client is not the one in EXPECTED for that line
#   silent   the box could not be read at all
#
# Each finding goes on one open card per line titled 'Soak line NAME needs
# attention': made if there is none, noted again if there is, so a line that
# stays down says so each day on the same card. A line with nothing wrong
# writes nothing.
#
# EXPECTED (default ~/.config/joinery-soak/expected_clients.txt) holds a line
# per soak line, 'rig 1d0d5fbb': the first eight hex of the client's md5 that
# the line should be running, as its ledger prints it. A line not in it is not
# checked for staleness. The deploy that moves a line writes it.
#
# usage: soak_watch.sh [--dry-run]    (--dry-run prints findings, writes no card)

set -uo pipefail

# Run from cron, whose PATH leaves out ~/.local/bin, where card lives.
export PATH="$HOME/.local/bin:$PATH"
command -v card > /dev/null || { echo "soak_watch.sh: no card command on PATH" >&2; exit 2; }

STALE_HOURS=${STALE_HOURS:-6}
WINDOW_HOURS=${WINDOW_HOURS:-26}
POOL_DAYS=${POOL_DAYS:-2}
EXPECTED=${EXPECTED:-$HOME/.config/joinery-soak/expected_clients.txt}
RIG=(ssh -o ConnectTimeout=15 -o BatchMode=yes -i "$HOME/.ssh/id_ed25519_claude" root@45.33.72.32)
MINI=(ssh -o ConnectTimeout=15 -o BatchMode=yes macmini)
WIN=(ssh -o ConnectTimeout=15 -o BatchMode=yes winbox)
DRY=0
[ "${1:-}" = "--dry-run" ] && DRY=1

now=$(date -u +%s)

# The line's last N ledger entries (default 1), one per line, or nothing.
last_entries() {
	local n=${2:-1}
	case "$1" in
	rig) "${RIG[@]}" "tail -$n /soak/ledger.txt" 2>/dev/null ;;
	mac) "${MINI[@]}" "tail -$n ~/soak-mac/ledger.txt" 2>/dev/null ;;
	# The box's ssh shell is PowerShell itself.
	win) "${WIN[@]}" "Get-Content C:\soak-win\ledger.txt -Tail $n" 2>/dev/null | tr -d '\r\0' | grep -av '^\*\*' ;;
	esac
}

# When an entry's run ended, as epoch seconds, or nothing. Rig entries end with
# 'ended 2026-12-18T10:20Z'; the others start with the time.
entry_epoch() {
	local when
	when=$(echo "$1" | grep -oE 'ended [0-9T:-]+Z' | cut -d' ' -f2)
	[ -z "$when" ] && when=$(echo "$1" | grep -oE '^[0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9:]+Z')
	[ -n "$when" ] && date -u -d "$when" +%s 2>/dev/null
}

# Accounts left in the pool, or nothing for a line that makes its own.
pool_left() {
	case "$1" in
	mac) "${MINI[@]}" "echo \$(( \$(grep -c . ~/soak-$1/accounts.txt) - \$(cat ~/soak-$1/next_account) + 1 ))" 2>/dev/null ;;
	# The box's ssh shell is PowerShell itself: a powershell -c wrapper would
	# hand $_ to cmd's quoting and lose it.
	win) "${WIN[@]}" '((Get-Content C:\soak-win\accounts.txt | Where-Object { $_.Trim() }).Count) - [int](Get-Content C:\soak-win\next_account) + 1' 2>/dev/null | tr -d '\r\0' | grep -E '^-?[0-9]+$' ;;
	esac
}

# Runs a day, from the line's last ten ledger entries.
runs_per_day() {
	local times
	case "$1" in
	mac) times=$("${MINI[@]}" "tail -10 ~/soak-$1/ledger.txt" 2>/dev/null) ;;
	win) times=$("${WIN[@]}" 'powershell -NoProfile -c "Get-Content C:\soak-win\ledger.txt -Tail 10"' 2>/dev/null | tr -d '\r\0') ;;
	esac
	echo "$times" | grep -oE '^[0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9:]+Z' | while read -r t; do date -u -d "$t" +%s; done |
		awk 'NR==1{f=$1} {l=$1; n=NR} END { if (n>1 && l>f) printf "%d\n", (n-1)*86400/(l-f); else print 12 }'
}

findings_for() {
	local line=$1 entry when epoch age client want left rate
	entry=$(last_entries "$line")
	if [ -z "$entry" ]; then
		echo "silent: the box did not answer, or its ledger is empty"
		return
	fi
	# rig entries end with 'ended 2026-12-18T10:20Z'; the others start with the time.
	when=$(echo "$entry" | grep -oE 'ended [0-9T:-]+Z' | cut -d' ' -f2)
	[ -z "$when" ] && when=$(echo "$entry" | grep -oE '^[0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9:]+Z')
	# A time that cannot be read is a finding, never a pass: this check exists
	# to catch silence.
	epoch=$( [ -n "$when" ] && date -u -d "$when" +%s 2>/dev/null )
	if [[ "$epoch" =~ ^[0-9]+$ ]]; then
		age=$(( (now - epoch) / 3600 ))
		[ "$age" -ge "$STALE_HOURS" ] && echo "stopped: last run ended $when, $age h ago"
	else
		echo "stopped: the last ledger entry's time is not readable: $entry"
	fi
	# Every run in the window that is not green, so a red run followed by a
	# green one is still said (rig runs about 60 a day, the others about 12).
	local e at
	while IFS= read -r e; do
		[ -z "$e" ] && continue
		echo "$e" | grep -qE 'green$' && continue
		at=$(entry_epoch "$e")
		[[ "$at" =~ ^[0-9]+$ ]] && [ $(( now - at )) -gt $(( WINDOW_HOURS * 3600 )) ] && continue
		echo "red: ${e:0:400}"
	done <<< "$(last_entries "$line" 150)"
	client=$(echo "$entry" | grep -oE 'client [0-9a-f]{8}' | cut -d' ' -f2)
	want=$(awk -v l="$line" '$1==l {print $2}' "$EXPECTED" 2>/dev/null)
	if [ -n "$want" ] && [ "$client" != "$want" ]; then
		echo "stale: last run used client ${client:-unknown}, the line should be on $want"
	fi
	if [ "$line" != rig ]; then
		left=$(pool_left "$line")
		rate=$(runs_per_day "$line")
		if [ -z "$left" ]; then
			echo "dry: could not read the pool"
		elif [ "$left" -lt $(( rate * POOL_DAYS )) ]; then
			echo "dry: $left account(s) left at $rate runs a day; refill with soak_mac_pool.sh / windows/soak_win_pool.sh"
		fi
	fi
}

status=0
for line in rig mac win; do
	found=$(findings_for "$line")
	[ -z "$found" ] && continue
	status=1
	body="$(date -u +%Y-%m-%dT%H:%MZ) soak_watch.sh found:
$found"
	echo "== $line"; echo "$found"
	[ "$DRY" = 1 ] && continue
	title="Soak line $line needs attention"
	n=$(card find Soak line "$line" needs attention --json 2>/dev/null |
		python3 -c "import sys,json
t=sys.argv[1]
try: d=json.load(sys.stdin)
except Exception: sys.exit()
cards=d if isinstance(d,list) else d.get('cards') or d.get('data') or []
for c in cards:
  if (c.get('title') or c.get('crd_title'))==t: print(c.get('id') or c.get('crd_card_id')); break" "$title")
	if [ -n "$n" ]; then
		echo "$body" | card note "$n" - > /dev/null
	else
		card new "$title" --body "$body" --label bug --top > /dev/null
	fi
done
exit $status
