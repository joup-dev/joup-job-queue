<!-- Joup JobQueue. Copyright John Upchurch. MIT; retain copyright and license notices. -->

# Joup JobQueue WordPress hooks

Joup JobQueue operations and worker registration use the [public PHP API](API.md).
There is no separate Queue request protocol using filters or actions. Joup JobQueue
creation, submission, inspection, registration, and progress reporting call
`Client\Api\JobQueueFactory` and `Client\Api\JobQueue` directly.

Consumers use WordPress lifecycle hooks only to choose when to initialize.
Register on `plugins_loaded` at priority 10 or later in every process, as shown
in the [complete integration example](API.md#integrate-with-the-installed-jobqueue-plugin).

## `amsas_jobqueue_run`

This action is registered at priority 10, takes no arguments, and returns no value. When WP-Cron is
enabled, it runs Jobs sequentially inside the request. WP-Cron intentionally has
no Multi-Process mode; use System Cron Multi-Process (Pro) instead. Activation and settings changes
reconcile the recurring event; deactivation removes it.

## WordPress lifecycle hooks

These standard WordPress hooks support initialization/admin UI; they add no
additional Joup JobQueue request/response protocol:

| WordPress hook | Registration | Purpose |
|---|---|---|
| `plugins_loaded` | Consumer action, normally priority 10 | Consumers register workers after all plugin files have loaded. Joup JobQueue initializes schema and adapters from its main file for every process; installation uses the global JOUP_QUEUE_INSTALL advisory lock. |
| `cron_schedules` | Filter, priority 10 | Add the `amsas_jobqueue_minute` schedule with the saved interval; preserves other schedules. |
| `init` | Action, priority 10 | Reconcile the recurring event with current settings and repair a missing schedule. |
| `admin_menu` | Action, priority 10 | Register Settings > Joup JobQueue for users with `manage_options`. |
| `admin_notices` | Action, priority 10, conditional | Display a diagnostic when the PHP version requirement is unmet; bootstrap dependency failures are logged and rethrown. |
| Plugin activation/deactivation hooks | WordPress lifecycle callbacks | Install schema/schedule on activation; remove the recurring Joup JobQueue event on deactivation. |

## Consumer responsibilities

These hooks execute inside WordPress/PHP. Consumer plugins remain responsible for
authorization and request validation before creating Jobs or exposing Job details.
The public PHP Queue API scopes Job lookups to their owning Queue and propagates
persistence errors to callers. Check provider availability before loading classes
that implement its interfaces.


The Configuration flow submits to WordPress `options.php` through the Settings API.
WordPress verifies the option-group capability and nonce before invoking validation.
Option-added and option-updated hooks refresh runtime configuration and reconcile
WP-Cron only after persistence. The configuration UI adds no public Queue API hook. Worker execution has no public heartbeat/progress subscription
hook; workers report activity through Queue methods. The former versioned Queue
request actions/filters are not part of the current API.
