#!/usr/bin/env sh
# Reindexes every search_api index of the site.
#
#   reindex.sh            Rebuilds the trackers, reindexes every item in place, then deletes the
#                         Solr documents indexed before the reindex began: stale items, deleted
#                         content, and documents left under an old site hash. Search keeps
#                         answering throughout.
#   reindex.sh --wipe     Empties the site's Solr cores (and clears indexes on other backends)
#                         first. Search returns nothing until the reindex completes. Use it after
#                         a configset or schema change that existing documents do not fit.
#   reindex.sh --resume   Finishes a reindex that stopped part way, using the stopped run's start
#                         time: rebuilds the trackers again unless that run completed them,
#                         indexes what is left, then purges as above.
#
# A shadow build fills a second, empty Solr core per server while search keeps answering from the
# live one, for a configset change that existing documents do not fit:
#
#   reindex.sh --rebuild [--core-suffix S] [--host H] [--resume]
#                         Indexes every item into the core each Solr server uses plus S (default
#                         ".next"), on host H when set, then indexes again the items changed
#                         meanwhile. --resume continues a stopped build. The live cores and the
#                         live trackers are not written.
#   reindex.sh --finish   After the operator swaps the cores, or points the servers at the built
#                         ones: indexes again into the live cores the items changed since the build
#                         began, deletes the documents of items that no longer exist, has
#                         search_api_solr read each Solr server's version again, and forgets the
#                         build.
#   reindex.sh --forget   Forgets a stopped shadow build, so --rebuild can start a new one.
#
# REINDEX_BATCH_SIZE sets the items per batch; the default is each index's cron batch size.
#
# Progress is read from the trackers, never from drush's exit status: search_api skips a batch
# while cron holds the index's lock, so indexing is repeated until nothing is left, and the job
# fails after three runs in a row index nothing. The purge runs only once the trackers were
# rebuilt completely and every index is complete, and the PHP helper checks both again itself:
# a purge with an incomplete tracker would delete the documents of every item it misses.
set -eu

usage() {
  echo "Usage: $0 [--wipe | --resume]" >&2
  echo "       $0 --rebuild [--core-suffix S] [--host H] [--resume] | --finish | --forget" >&2
  exit 64
}

mode=refresh
resume=no
suffix=.next
host=
targeted=no
while [ $# -gt 0 ]; do
  case "$1" in
    --wipe) [ "$mode" = refresh ] || usage; mode=wipe ;;
    --resume) [ "$resume" = no ] || usage; resume=yes ;;
    --rebuild | --finish | --forget)
      [ "$mode" = refresh ] || usage
      mode=${1#--}
      ;;
    --core-suffix | --host)
      [ $# -ge 2 ] || usage
      if [ "$1" = --host ]; then host=$2; else suffix=$2; fi
      targeted=yes
      shift
      ;;
    *) usage ;;
  esac
  shift
done
case "$mode" in
  refresh) [ "$resume" = no ] || mode=resume ;;
  rebuild) ;;
  *) [ "$resume" = no ] || usage ;;
esac
[ "$targeted" = no ] || [ "$mode" = rebuild ] || usage

# DRUSH holds the command and its options, so it is split into words on purpose.
# shellcheck disable=SC2086
helper() {
  $DRUSH php:script /scripts/searchApiReindex.php -- "$@"
}

# shellcheck disable=SC2086
rebuild_helper() {
  $DRUSH php:script /scripts/searchApiRebuild.php -- "$@"
}

log() {
  echo "[reindex] $*"
}

# Logs each line of a helper's output. The output is captured first, so a failing helper ends
# the job instead of vanishing into a pipeline.
log_helper() {
  output=$(helper "$@")
  [ -z "$output" ] || printf '%s\n' "$output" | while IFS= read -r line; do log "$line"; done
}

enabled=$(helper enabled)
if [ "$enabled" != yes ]; then
  log "search_api is not enabled; nothing to reindex"
  exit 0
fi
indexes=$(helper indexes)
if [ -z "$indexes" ]; then
  log "No enabled, writable index on an enabled server; nothing to reindex"
  exit 0
fi
log "Indexes: $(echo "$indexes" | tr '\n' ' ')"

# Runs a resumable rebuild operation until it prints "done". Each run indexes a bounded share and
# exits, so the PHP process never grows past half of memory_limit. A failing run ends the job;
# --rebuild --resume continues from the last page or item it finished.
rebuild_loop() {
  label=$1
  shift
  total=0
  while :; do
    output=$(rebuild_helper "$@" ${REINDEX_BATCH_SIZE:+"$REINDEX_BATCH_SIZE"})
    state=${output%% *}
    rest=${output#* }
    total=$((total + ${rest%% *}))
    case "$state" in
      done) log "$label: $total items indexed"; return 0 ;;
      more) log "$label: $total items indexed so far" ;;
      *) echo "Unexpected output from the rebuild helper: $output" >&2; exit 1 ;;
    esac
  done
}

# Logs each line of a rebuild helper's output; a failing helper ends the job.
log_rebuild_helper() {
  output=$(rebuild_helper "$@")
  [ -z "$output" ] || printf '%s\n' "$output" | while IFS= read -r line; do log "$line"; done
}

build_started() {
  started=$(rebuild_helper started)
  if [ -z "$started" ]; then
    echo "No shadow build: run the reindex with --rebuild first" >&2
    exit 1
  fi
  date -u -d "@$started" '+%Y-%m-%d %H:%M:%S UTC'
}

case "$mode" in
  rebuild)
    if [ "$resume" = yes ]; then
      log "Resuming the shadow build that began at $(build_started)"
      built=$(rebuild_helper resume "suffix=$suffix" "host=$host")
    else
      built=$(rebuild_helper begin "suffix=$suffix" "host=$host")
    fi
    log "Building $(echo "$built" | tr '\n' ' ')into core suffix '$suffix'${host:+ on host $host}"
    rebuild_loop "Build" step
    rebuild_loop "Changed since the build began" catchup shadow
    log_rebuild_helper counts
    log "Built. Compare the counts, swap the cores, then run the reindex with --finish"
    exit 0
    ;;
  finish)
    log "Finishing the shadow build that began at $(build_started)"
    rebuild_loop "Changed since the build began" catchup live
    log_rebuild_helper purge
    rebuild_helper endpoints-reset
    rebuild_helper clear
    log "Done"
    exit 0
    ;;
  forget)
    rebuild_helper clear
    log "Forgot the shadow build"
    exit 0
    ;;
esac

if [ "$mode" = resume ]; then
  start=$(helper start-get)
  if [ -z "$start" ]; then
    echo "No stopped reindex to resume: run the reindex without --resume" >&2
    exit 1
  fi
  log "Resuming the reindex that began at $(date -u -d "@$start" '+%Y-%m-%d %H:%M:%S UTC')"
else
  start=$(date +%s)
  helper start-set "$start"
  log_helper counts
  if [ "$mode" = wipe ]; then
    log_helper wipe
  fi
fi

# A tracker rebuild that stopped part way leaves the trackers holding only some items, and
# search_api's cron goes on adding the rest a page at a time. Rebuilding again is the only way to
# know they are complete.
if [ "$(helper tracked)" = yes ]; then
  log "The trackers were rebuilt completely by the stopped run"
else
  log "Rebuilding the trackers"
  # shellcheck disable=SC2086
  $DRUSH search-api:rebuild-tracker
  tracking=$(helper tracking)
  if [ "$tracking" -gt 0 ]; then
    echo "The tracker rebuild left $tracking tracking tasks. Check the site's log, then run the" \
      "reindex again with --resume." >&2
    exit 1
  fi
  helper tracked-set
fi

for index in $indexes; do
  remaining=$(helper remaining "$index")
  log "$index: $remaining items to index"
  stalls=0
  while [ "$remaining" -gt 0 ]; do
    # shellcheck disable=SC2086
    $DRUSH search-api:index "$index" ${REINDEX_BATCH_SIZE:+--batch-size="$REINDEX_BATCH_SIZE"} || true
    now=$(helper remaining "$index")
    if [ "$now" -lt "$remaining" ]; then
      stalls=0
    else
      stalls=$((stalls + 1))
      if [ "$stalls" -ge 3 ]; then
        echo "$index: $now items left and three runs in a row indexed none. Check the site's log," \
          "then run the reindex again with --resume." >&2
        exit 1
      fi
      log "$index: no progress, retrying in 30 seconds"
      sleep 30
    fi
    remaining=$now
    log "$index: $remaining items left"
  done
done

# Ten minutes of margin keeps documents a web pod indexed during the run, should its clock be
# behind this pod's. Every document this run wrote is newer than its start.
log_helper purge "$((start - 600))"
helper start-clear
log "Done"
