#!/usr/bin/env bash
# Build and validate a private generation, then use searchd seamless rotation.
set -euo pipefail
shopt -s nullglob
umask 077

mode=${1:-}
config=${2:-}
directory=${3:-}
pidfile=${4:-}
php_bin=${PHP_BIN:-php}
root=$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")/.." && pwd)
index_name=candidate_discovery
index_path="$directory/$index_name"
feed="$directory/candidate-discovery.xml"
state="$directory/.candidate-discovery"
pending="$state.pending"
work=''
published=0
installed=()
fail() { printf 'Candidate Discovery: %s\n' "$*" >&2; exit 1; }
cleanup() {
    if [[ -n $work ]]; then
        rm -f -- "$feed"
        rm -rf -- "$work"
    fi
    if [[ $published == 0 && ${#installed[@]} -gt 0 ]]; then
        rm -f -- "${installed[@]}" "$pending"
    fi
}
trap cleanup EXIT
trap 'exit 130' INT
trap 'exit 143' TERM

[[ $mode == initial || $mode == rotate || $mode == health ]] ||
    fail 'Usage: candidate-match-maintain.sh initial|rotate|health /path/sphinx.conf /path/index-directory /path/searchd.pid'
[[ -r $config && -d $directory && $directory =~ ^/[a-zA-Z0-9_./-]+$ && $pidfile = /* ]] ||
    fail 'Use a readable Sphinx config, an existing absolute index directory and an absolute PID file.'

exec 9>"$state.lock"
flock -n 9 || fail 'Another Candidate Discovery maintenance command is running.'

health() {
    local record=$1 count generation
    [[ -r $record ]] || return 1
    read -r count generation < "$record"
    timeout -k 1s 12s "$php_bin" "$root/scripts/candidate_match_index.php" health "$count" "$generation"
}

if [[ $mode == health ]]; then
    if [[ -f $pending ]] && health "$pending"; then
        mv -f -- "$pending" "$state"
        exit
    fi
    [[ ! -e $pending ]] || fail 'The pending generation is not yet serving. Check searchd and its rotation log.'
    health "$state" || fail 'Candidate index health check failed. Check the daemon and generation record.'
    exit
fi

daemon_pid() {
    local pid
    [[ -r $pidfile ]] || return 1
    read -r pid < "$pidfile"
    [[ $pid =~ ^[1-9][0-9]+$ ]] && [[ $(cat "/proc/$pid/comm" 2>/dev/null) == searchd ]] && printf '%s' "$pid"
}

pid=$(daemon_pid || :)
if [[ $mode == initial ]]; then
    [[ -z $pid && ! -e "$index_path.sph" ]] || fail 'Initial build requires a stopped daemon and an empty candidate index path.'
else
    [[ -n $pid && -e "$index_path.sph" ]] || fail 'Rotation requires a running searchd and a built candidate index.'
fi
if [[ -e $pending ]]; then
    if health "$pending"; then
        mv -f -- "$pending" "$state"
    else
        fail 'A previous rotation is unresolved. Check the Sphinx log and recovery instructions.'
    fi
fi
leftovers=("$index_path".new.*)
[[ ${#leftovers[@]} == 0 && ! -e $feed ]] || fail 'An earlier build left staged files. Follow the recovery instructions.'

work=$(mktemp -d -- "$directory/.discovery-build.XXXXXXXX")
generation=$(date +%s%N | cut -c1-16)
timeout -k 10s 60m "$php_bin" "$root/scripts/candidate_match_index.php" enrich
timeout -k 10s 45m "$php_bin" "$root/scripts/candidate_match_index.php" xml "$generation" > "$work/feed.xml" 2> "$work/export.log" ||
    { cat "$work/export.log" >&2; fail 'XML export failed. The previous index was kept.'; }
cat "$work/export.log"
count=$(sed -n 's/^Candidate XML documents: \([0-9][0-9]*\)$/\1/p' "$work/export.log")
[[ $count =~ ^[0-9]+$ ]] || fail 'The XML export did not report a document count.'
mv -- "$work/feed.xml" "$feed"

# Use the same config and candidate index settings, changing only its staged path.
awk -v old="$index_path" -v new="$work/$index_name" '
    $1 == "path" && $2 == "=" && $3 == old { $0 = "    path = " new; paths++ }
    { print }
    END { if (paths != 1) exit 1 }
' "$config" > "$work/sphinx.conf" || fail 'The configured Candidate Discovery index path does not match the index directory.'
if ! timeout -k 10s 45m indexer --config "$work/sphinx.conf" "$index_name" > "$work/indexer.log" 2>&1; then
    mv -f -- "$work/indexer.log" "$state.last-error.log"
    fail 'Sphinx could not build the staged index. Check the private last-error log.'
fi
if ! timeout -k 5s 10m indextool --config "$work/sphinx.conf" --check "$index_name" > "$work/check.log" 2>&1; then
    mv -f -- "$work/check.log" "$state.last-error.log"
    fail 'Sphinx rejected the staged index. The previous index was kept. Check the private last-error log.'
fi
rm -f -- "$state.last-error.log"
header=$(timeout -k 5s 30s indextool --config "$work/sphinx.conf" --dumpheader "$work/$index_name.sph")
[[ $(sed -n 's/^total-documents: *//p' <<< "$header") == "$count" && $header == *index_generation* ]] ||
    fail 'The staged index header does not match the expected count or attributes.'

suffix=''
[[ $mode == initial ]] || suffix=.new
# Place the header last so an unrelated rotation cannot load an incomplete generation.
files=()
for file in "$work/$index_name".*; do
    case $file in *.sph|*.spl) ;; *) files+=("$file");; esac
done
for file in "${files[@]}" "$work/$index_name.sph"; do
    destination="$index_path$suffix.${file##*.}"
    [[ ! -e $destination ]] || fail 'An index destination already exists.'
    mv -- "$file" "$destination"
    installed+=("$destination")
done
printf '%s %s\n' "$count" "$generation" > "$work/generation"

if [[ $mode == initial ]]; then
    mv -f -- "$work/generation" "$state"
    published=1
    printf 'Initial generation %s built. Start searchd, then run health.\n' "$generation"
    exit
fi

mv -f -- "$work/generation" "$pending"
[[ $(daemon_pid || :) == "$pid" ]] || fail 'The Sphinx daemon changed during maintenance.'
published=1
if ! kill -HUP "$pid"; then
    published=0
    fail 'Could not signal Sphinx. Check service ownership.'
fi
for ((attempt=0; attempt<20; attempt++)); do
    if health "$pending" > "$work/health.log" 2>&1; then
        mv -f -- "$pending" "$state"
        cat "$work/health.log"
        exit
    fi
    sleep 1
done
fail 'Rotation could not be verified. Check the Sphinx log and run health before retrying.'
