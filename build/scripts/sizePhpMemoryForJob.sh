#!/usr/bin/env sh
# Sets PHP's memory_limit for a job to half of the container's memory limit.
#
# drush runs a long batch in worker processes and starts a fresh worker once one reaches 60% of
# memory_limit. That only protects the pod when memory_limit sits well below the pod's own
# limit: at half of it, a worker is replaced at 30% of the pod's memory, which leaves room for
# drush's parent process and for memory PHP does not count. With the image's 1024M default and a
# smaller pod, the kernel kills the pod before drush ever starts a new worker.
#
# PHP_MEMORY_LIMIT, when set (for example 768M), is used as it is. Without a container limit
# (local docker), memory_limit is left as it is.
#
# The setting goes in a file in PHP's scan directory, where every PHP process reads it: drush,
# its batch workers, and the processes doas starts as the web user.
set -eu

if [ -n "${PHP_MEMORY_LIMIT:-}" ]; then
  case "$PHP_MEMORY_LIMIT" in
    *[!0-9KMG]* | [!0-9]*)
      echo "PHP_MEMORY_LIMIT must be a number of bytes with an optional K, M or G, such as 768M" >&2
      exit 64
      ;;
  esac
  limit=$PHP_MEMORY_LIMIT
else
  bytes=
  if [ -r /sys/fs/cgroup/memory.max ]; then
    bytes=$(cat /sys/fs/cgroup/memory.max)
  elif [ -r /sys/fs/cgroup/memory/memory.limit_in_bytes ]; then
    bytes=$(cat /sys/fs/cgroup/memory/memory.limit_in_bytes)
  fi
  # "max" (cgroup v2) and a 19-digit value (cgroup v1) both mean the container has no limit.
  case "$bytes" in
    '' | max | *[!0-9]* | ??????????????????*)
      echo "[job] The container has no memory limit; PHP's memory_limit stays as configured"
      exit 0
      ;;
  esac
  limit="$((bytes / 2 / 1048576))M"
fi

scan_dir=$(php -r 'echo PHP_CONFIG_FILE_SCAN_DIR;')
printf 'memory_limit = %s\n' "$limit" > "$scan_dir/zz_job_memory.ini"
echo "[job] PHP memory_limit is $limit"
