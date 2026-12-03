# Joup JobQueue configuration

Copyright John Upchurch. Licensed under MIT. Retain copyright and license notices.

The Settings API owns authorization, nonce checks and saving. Application settings
validate input without WordPress calls. Configuration tabs are Status, WP-Cron,
System Cron, Settings, Logging and License. Hidden execution controls are disabled and
omitted from submission; other tabs and inactive System Cron mode values are preserved.

## Supported execution modes

| Trigger | Choices | Default |
| --- | --- | --- |
| WP-Cron | Disabled, Single-Process | Disabled |
| System Cron | Disabled, Single-Process, Multi-Process (Pro) | Single-Process |

WP-Cron intentionally has no Multi-Process mode. Jobs run inside the WordPress
cron request to keep this path simple and compatible with shared hosting. No
PHP CLI path, WP-CLI script path, native Runner count or termination settings are
needed. For Multi-Process execution, use System Cron with a Pro license and a
host that permits child processes. System Cron starts the Manager in WP-CLI;
it reuses its executable and site context when launching native Runners.

Most hosting providers support system cron jobs, even on shared hosting plans.
Single-Process system cron is recommended for most users. Multi-Process is an
advanced Pro feature and may require a dedicated hosting plan.

Both triggers can run together. Transactional Job claims prevent duplicate
ownership. WP-Cron becomes due on its schedule but needs a site visit or an
external request to execute; it does not create its own recurring web traffic.
System Cron's switch does not create or remove an operating-system cron entry.

## License tab

The License tab has License Key, Save License and Remove License controls. It
shows Free, Valid, Expired or Invalid and the verified expiry date. The separate
`joup_queue_license` option uses its own Settings API group. Invalid replacements
preserve the current license. Valid, unexpired RSA/SHA-256 licenses enable System
Cron Multi-Process; free execution remains Single-Process. UTC expiry is checked
offline through the end of the signed day. WP-Cron never gains Multi-Process.

The pre-release constant no longer enables Pro. See [Licensing](Licensing.md) for
the signed format, verification boundaries and the publisher-only issuer tool.

## Runtime and execution

Manager Settings owns Runtime and Runtime Buffer. System Cron keeps a separate
pair for each supported execution mode. Every Manager establishes one absolute
claiming cutoff at execution start plus Runtime minus Runtime Buffer. Startup
and maintenance consume that budget. All Runners, including replacements, use
that same cutoff. They stop starting new Jobs at the cutoff and finish an active
Job. No Runner receives a new Runtime budget when it starts.

WP-Cron's initial Runtime uses the positive PHP execution limit, or 20 seconds
when unavailable or unlimited. The detected limit is shown as a reference; saved
Runtime is not capped to it. Hosting limits can terminate execution independently.
WP-Cron rejects an enabled configuration whose buffer leaves no claiming time.

WP-Cron registers and instantiates one Runner per registered Queue and processes
whole Jobs round-robin. It exits after an empty round. System Cron Single-Process
uses the same Runner behavior but waits for Polling Interval after empty rounds.
System Cron Multi-Process starts Runners per Queue and supervises native children.
Managers never inspect Queue contents directly.

## Setting-to-code reference

`JobQueueSettings::get()` loads cached request settings through Options, ignores
retired stored keys and applies signed license entitlement. `sanitize()` maps
mode radios to persisted switches, validates values and converts displayed
polling seconds to stored milliseconds. Execution-only values are not saved.
`JobQueueServerSettings::forContext()` maps WP-Cron's inline settings or selects
System Cron's mode-specific Runtime and Runtime Buffer.

### WP-Cron

| Control / stored key | Default | Use |
| --- | --- | --- |
| Execution Mode / `wp_cron_enabled` | Disabled | `JobQueueWpCronAdapter` reconciles only its own scheduled event; the callback uses the inline Manager. Multi-Process is intentionally absent and rejected. |
| Runtime / `wp_cron_runtime_seconds` | PHP limit, or 20 seconds | Total Manager invocation budget before the buffer is subtracted. |
| Runtime Buffer / `wp_cron_runtime_buffer_seconds` | 5 seconds | Subtracted once from Runtime to establish the claiming cutoff. |
| Maximum Concurrent Managers / `wp_cron_max_parents` | 1 | Admission limit for active WP-Cron Managers. |
| Schedule Interval / `wp_cron_interval` | 60 seconds | WordPress recurring event interval; it does not generate requests. |
| Heartbeat Interval / `wp_cron_heartbeat_interval_seconds` | 5 seconds | Shared Manager, Runner and Job reporting cadence. |
| Inactivity Timeout / `wp_cron_job_timeout` | 120 seconds | Startup cleanup uses hierarchical activity to identify stale inline Managers and their Runners and recover Jobs. |

### System Cron

| Control / stored key | Default | Use |
| --- | --- | --- |
| Execution Mode / `system_cron_enabled`, `system_cron_multi_process` | Enabled, Single-Process | `JobQueueManager::create()` selects inline execution or the licensed native Manager. Disabled prevents new Manager admission. |
| Single-Process Runtime / `runtime_seconds` | 600 seconds | Invocation-wide budget for inline execution. |
| Single-Process Runtime Buffer / `runtime_buffer_seconds` | 5 seconds | Subtracted once to establish the inline cutoff. |
| Multi-Process Runtime / `system_cron_multi_process_runtime_seconds` | 600 seconds | Invocation-wide native execution budget shared by original and replacement Runners. |
| Multi-Process Runtime Buffer / `system_cron_multi_process_runtime_buffer_seconds` | 5 seconds | Subtracted once to establish the native cutoff. |
| Maximum Concurrent Managers / `max_parents` | 1 | System Cron admission limit, independent of WP-Cron. |
| Runners per Queue / `processes` | 1 | Uniform native Runner count per registered Queue; ignored in Single-Process mode. |
| Polling Interval / `poll_interval_ms` | 5 seconds; stored as 5000 ms | Native Runners or the inline Manager wait only when no Jobs are ready. |
| Termination Grace Period / `termination_grace_seconds` | 2 seconds | Native Manager waits between a stop request and forced termination of an unresponsive Runner. |
| Heartbeat Interval / `heartbeat_interval_seconds` | 60 seconds | Shared reporting cadence and native health-check cadence. |
| Inactivity Timeout / `job_timeout` | 900 seconds | Cleanup and native supervision detect stale executions and recover timed-out Jobs. |

### Shared Settings

| Control / stored key | Default | Use |
| --- | --- | --- |
| History Retention / `history_retention_hours` | 24 hours | Manager startup cleanup removes old terminal Manager, Runner, Job and related heartbeat records. Active records are retained. |
| Job Expiry / `default_job_expiration_hours` | 1 hour; maximum 24 | Jobs waiting too long after their scheduled start date become Expired and cannot run. Explicit Job expiry can override the default. |
| Timeout Retry Limit / `retry_limit` | 3; maximum 10 | New Jobs snapshot their limit. Timeout recovery retries within that limit; worker-reported failures are not automatically retried. |

### Logging

| Control / stored key | Default | Use |
| --- | --- | --- |
| Log Level / `log_level` | 0 | Startup configures Debug for web and CLI. WP_DEBUG gates nonfatal logging; fatal diagnostics always report. |
| Log File / `log_file` | Blank | Startup configures the dedicated destination; blank uses PHP's default error log. Relative input resolves under the detected home on save. |

Logging contains Log Settings and the automatically refreshed bounded log viewer.
Custom paths should be outside the public web directory and writable by both web
and CLI users. The home prefix and access icon show path resolution and errors.
If a custom path cannot be used, diagnostics fall back through Debug and the
viewer reports the problem and its fallback. Blank selects `ini_get('error_log')`.
The reader does not load an entire large log; it returns a bounded tail and
incremental updates and resets after rotation. AJAX requires administrator access
and a nonce; polling stops after logout or authentication failure.

## Invocation-only values

`mode` selects Manager or a previously registered native Runner. `runner_id` is
required for Runner mode. `queue_name` optionally restricts a System Cron Manager.
`trigger` selects the configuration context; WP-Cron cannot start native Runners.
A native child loads its saved assignment by Runner ID and cannot substitute
Queue or timing settings. CLI options override saved defaults for that invocation
only. Unknown options and removed settings are rejected.
