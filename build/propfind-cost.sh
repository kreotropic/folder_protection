#!/usr/bin/env bash
# SPDX-FileCopyrightText: 2026 Ricardo Ferreira <rsfneg@gmail.com>
# SPDX-License-Identifier: AGPL-3.0-or-later
#
# What does folder_protection add to a PROPFIND? Lists folders with Depth: 1 and the
# properties the desktop client asks for, and reports per listing and per node:
#   - wall time (median and p90 of FP_RUNS requests)
#   - Redis commands during one request, and how many of them are this app's keys
#   - SQL queries during one request (Nextcloud's query_log_file)
# With --compare it measures with the app enabled and then disabled, and prints the
# difference per node, which is the cost of the app.
#
# Usage:
#   FP_PASSWORD=... build/propfind-cost.sh [--compare] <dav path> [<dav path> ...]
#   e.g. build/propfind-cost.sh --compare /fp_bench_home /team/fp_bench
#
# Environment:
#   FP_BASE_URL          default http://localhost:8086
#   FP_USER              default ncadmin
#   FP_PASSWORD          required
#   FP_RUNS              default 20
#   FP_APP_CONTAINER     Nextcloud container, for occ and the query log (optional)
#   FP_REDIS_CONTAINER   Redis container, for MONITOR (optional)
set -euo pipefail

BASE_URL=${FP_BASE_URL:-http://localhost:8086}
USER_NAME=${FP_USER:-ncadmin}
PASSWORD=${FP_PASSWORD:?set FP_PASSWORD}
RUNS=${FP_RUNS:-20}
APP_CT=${FP_APP_CONTAINER:-}
REDIS_CT=${FP_REDIS_CONTAINER:-}
QUERY_LOG=/tmp/fp-propfind-queries.log

COMPARE=0
if [ "${1:-}" = "--compare" ]; then
	COMPARE=1
	shift
fi
[ $# -ge 1 ] || { echo "usage: $0 [--compare] <dav path>..." >&2; exit 2; }
if [ $COMPARE = 1 ] && [ -z "$APP_CT" ]; then
	echo "--compare needs FP_APP_CONTAINER (occ app:disable/enable)" >&2
	exit 2
fi

BODY='<?xml version="1.0"?>
<d:propfind xmlns:d="DAV:" xmlns:oc="http://owncloud.org/ns" xmlns:nc="http://nextcloud.org/ns">
<d:prop><d:resourcetype/><d:getlastmodified/><d:getcontentlength/><d:getetag/>
<oc:size/><oc:id/><oc:fileid/><oc:downloadURL/><oc:dDC/><oc:permissions/><oc:checksums/>
<oc:share-types/><oc:data-fingerprint/><nc:is-encrypted/><nc:lock/></d:prop></d:propfind>'

occ() { docker exec -u www-data "$APP_CT" php /var/www/html/occ "$@"; }

propfind() {
	curl -s -o "${2:-/dev/null}" -w '%{time_total}\n' -u "$USER_NAME:$PASSWORD" -X PROPFIND \
		-H 'Depth: 1' -H 'Content-Type: application/xml' --data "$BODY" \
		"$BASE_URL/remote.php/dav/files/$USER_NAME$1"
}

# Prints: nodes median_ms p90_ms redis_total redis_app queries
measure() {
	local path=$1 tmp nodes times median p90 redis_total=- redis_app=- queries=-
	tmp=$(mktemp)
	propfind "$path" "$tmp" >/dev/null # warm up caches
	nodes=$(grep -o '<d:response>' "$tmp" | wc -l)
	rm -f "$tmp"

	times=$(for _ in $(seq "$RUNS"); do propfind "$path"; done | sort -n)
	median=$(echo "$times" | awk '{a[NR]=$1} END {printf "%.1f", a[int((NR+1)/2)]*1000}')
	p90=$(echo "$times" | awk '{a[NR]=$1} END {i=int(NR*0.9); if (i<1) i=1; printf "%.1f", a[i]*1000}')

	if [ -n "$REDIS_CT" ]; then
		local mon
		mon=$(mktemp)
		docker exec "$REDIS_CT" redis-cli monitor >"$mon" &
		local pid=$!
		sleep 0.5
		propfind "$path" >/dev/null
		sleep 0.5
		kill "$pid" 2>/dev/null || true
		wait "$pid" 2>/dev/null || true
		redis_total=$(grep -c '^[0-9]' "$mon" || true)
		redis_app=$(grep -c 'folder_protection' "$mon" || true)
		rm -f "$mon"
	fi

	if [ -n "$APP_CT" ]; then
		docker exec -u www-data "$APP_CT" sh -c ": > $QUERY_LOG"
		occ config:system:set query_log_file --value="$QUERY_LOG" >/dev/null
		propfind "$path" >/dev/null
		occ config:system:delete query_log_file >/dev/null
		# occ itself runs queries too; it starts writing only after the set above and
		# stops at the delete, so subtract the lines of an empty run.
		queries=$(docker exec "$APP_CT" sh -c "wc -l < $QUERY_LOG")
	fi
	echo "$nodes $median $p90 $redis_total $redis_app $queries"
}

baseline_queries() {
	[ -n "$APP_CT" ] || { echo 0; return; }
	docker exec -u www-data "$APP_CT" sh -c ": > $QUERY_LOG"
	occ config:system:set query_log_file --value="$QUERY_LOG" >/dev/null
	occ config:system:delete query_log_file >/dev/null
	docker exec "$APP_CT" sh -c "wc -l < $QUERY_LOG"
}

report() {
	local label=$1 base_q
	shift
	base_q=$(baseline_queries)
	printf '%-10s %-28s %6s %9s %9s %8s %8s %8s\n' "$label" path nodes median_ms p90_ms redis redis_fp sql
	for path in "$@"; do
		read -r nodes median p90 rt ra q <<<"$(measure "$path")"
		[ "$q" != "-" ] && q=$((q - base_q))
		printf '%-10s %-28s %6s %9s %9s %8s %8s %8s\n' "$label" "$path" "$nodes" "$median" "$p90" "$rt" "$ra" "$q"
		echo "$label $path $nodes $median $rt $q" >>"$RESULTS"
	done
}

RESULTS=$(mktemp)
trap 'rm -f "$RESULTS"' EXIT

report enabled "$@"
if [ $COMPARE = 1 ]; then
	occ app:disable folder_protection >/dev/null
	trap 'occ app:enable folder_protection >/dev/null; rm -f "$RESULTS"' EXIT
	report disabled "$@"
	occ app:enable folder_protection >/dev/null
	trap 'rm -f "$RESULTS"' EXIT

	echo
	echo "Cost of the app per node (enabled minus disabled):"
	printf '%-28s %10s %12s %10s\n' path ms/node redis/node sql/node
	for path in "$@"; do
		awk -v p="$path" '
			$2 == p && $1 == "enabled"  { n = $3; me = $4; re = $5; qe = $6 }
			$2 == p && $1 == "disabled" { md = $4; rd = $5; qd = $6 }
			END {
				r = (re == "-" || rd == "-") ? "-" : sprintf("%.2f", (re - rd) / n)
				q = (qe == "-" || qd == "-") ? "-" : sprintf("%.3f", (qe - qd) / n)
				printf "%-28s %10.3f %12s %10s\n", p, (me - md) / n, r, q
			}' "$RESULTS"
	done
fi
