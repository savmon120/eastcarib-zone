# Audit Cron

Analyzes the cron execution status, the queue workers and their backlog, and
the modules that implement `hook_cron()`.

## Why This Matters

If cron stops running, queues grow, caches and logs are not cleaned up and
scheduled tasks never happen. A stale cron is one of the most common silent
failures on a Drupal site.

## What It Checks

- **Cron Execution Status** (weight 50): time since the last run. Cron that
  has never run (`CRON_NEVER_RUN`, error) scores 0; cron older than the
  configured hours (`CRON_STALE`, error) scores 30. Otherwise `CRON_STATUS`
  (info). The cron key is reported as informational (`CRON_KEY`).
- **Queue Workers** (weight 50): every queue worker plugin with its pending
  items. A queue above the threshold is a `QUEUE_BACKLOG` warning and costs 15
  points; others are `QUEUE_WORKER` info.
- **Hook Cron Implementations** (informational): modules implementing
  `hook_cron()`, classified as core, contrib or custom (`HOOK_CRON`).

## Configuration

- Maximum hours without cron execution (`cron_stale_hours`, default 24): cron
  older than this is an error. 0 disables the check.
- Queue items warning threshold (`queue_warning_threshold`, default 100): a
  queue with more pending items is a warning. 0 disables the check.
