=== Joup JobQueue ===
Contributors: joup
Tags: background jobs, queue, cron, wp-cli, developers
Requires at least: 6.2
Requires PHP: 8.1
Tested up to: 7.1
Stable tag: 27.0.1
License: MIT
License URI: https://opensource.org/license/mit

Database-backed background jobs for WordPress developers, with scheduled execution, progress reporting, and configurable execution modes.

== Description ==

Joup JobQueue lets WordPress plugins submit background jobs and process them through registered workers. Applications own their work and business rules; Joup JobQueue handles queue persistence, job claiming, progress, results, and Runner supervision.

This is a developer tool. Installing it does not create application jobs. A consuming plugin must register workers and submit work through the public PHP API.

Features:

* Named logical queues with transactional job claiming for concurrent Runners.
* Immediate jobs or jobs scheduled for a future date and time.
* Individual job tokens, input payloads, progress reports, and final results.
* Configurable Runners per Queue and concurrent Manager limits.
* Heartbeats, interrupted-job recovery, and configurable timeout retry limits.
* Shared History Retention (hours) for Jobs, Managers and Runners.
* Job Expiry in hours, with a one-hour default after creation or a future scheduled start.
* System-cron execution through WP-CLI or optional WP-Cron triggering.
* Settings for polling, runtime, process supervision, executable paths, and logging.

System Cron defaults to a 10-minute Runtime, a five-second Runtime Buffer, a five-second Polling Interval, and a 60-second Heartbeat Interval. Runners stop taking new Jobs at Runtime minus Runtime Buffer and finish any active Job.

= Requirements =

* WordPress 6.2 or newer.
* PHP 8.1 or newer.
* MySQL 8.0 or newer with InnoDB and support for FOR UPDATE SKIP LOCKED.
* System cron requires PHP CLI and WP-CLI. System Cron Multi-Process execution is a Pro feature and requires permission to launch child processes through proc_open(). WP-Cron intentionally supports only Single-Process execution.
* A recurring trigger, preferably a system cron job.

The installation ZIP includes the Composer autoloader. Composer is not required on the production server.

= Scheduling =

System cron running WP-CLI is recommended. For example, run this command from the WordPress installation directory:

    wp joup queue run

A system cron command can specify the WordPress installation explicitly:

    /absolute/path/to/php /absolute/path/to/wp --path=/absolute/path/to/wordpress joup queue run

Use executable paths and a schedule permitted by your hosting provider.

WP-Cron is disabled by default and offers Disabled or Single-Process execution only. This is intentional: use System Cron for Multi-Process execution. System Cron defaults to Single-Process; Multi-Process is a Pro feature requiring a valid signed license and child-process support. Enter your license on the License tab. Licenses are verified offline using an embedded public key and their signed UTC expiry date. Pro verification requires PHP OpenSSL support. Each trigger has separate runtime, health and Manager admission settings.

WP-Cron depends on site traffic unless an external scheduler regularly requests wp-cron.php. Single-Process Runtime initially uses PHP's positive execution limit, or 20 seconds if unavailable or unlimited. Runners stop taking new Jobs at Runtime minus Runtime Buffer. An active Job may still be stopped by hosting limits. The Status tab provides manual and visible-tab triggers. Use system cron for long-running jobs.

= Developer integration =

Register application workers on plugins_loaded at priority 10 or later, including CLI startup. Use JOUP\Queue\Client\Api\JobQueueFactory to obtain a named queue and register an implementation of JOUP\Queue\Client\Application\JobWorker.

The queue's createJob() method accepts input data, an initial item count, an optional expiration, and an optional scheduled execution time. Workers report progress and return a JobResult. Consumers can inspect jobs using their tokens.

The bundled docs/API.md contains complete integration examples. Additional documentation covers settings, deployment, architecture, and WordPress lifecycle hooks.

== Installation ==

1. Upload the plugin ZIP through Plugins > Add New, or place the joup-queue folder in wp-content/plugins.
2. Activate Joup JobQueue. Activation installs its database tables.
3. Install or implement a consuming plugin that registers workers and submits jobs.
4. Open Settings > Joup JobQueue and configure runtime, concurrency, polling, and other settings as needed.
5. Configure system cron to run WP-CLI, or enable WP-Cron for sequential in-request processing.

== Frequently Asked Questions ==

= Does it require AMSAS or Joup Queue Keepalive? =

No. Joup JobQueue is a standalone plugin. Joup Queue Keepalive is an optional diagnostic and integration example.

= Does activating the plugin start processing jobs automatically? =

No. Workers and a recurring trigger must be configured. WP-Cron is disabled by default.

= Can jobs be scheduled for later? =

Yes. Supply the optional scheduled execution time when creating a job. Workers claim the job only after that time arrives and processing is triggered.

= Can several Runners process the same Queue? =

Yes. Transactional row locking prevents simultaneous claims of the same job. In System Cron Multi-Process mode (Pro), configure Runners per Queue in Settings > Joup JobQueue or through CLI options.

= Can interrupted work be retried? =

Timed-out jobs can be retried up to their stored retry limit. A retry starts the whole job again. Workers must handle repeated execution safely; Joup JobQueue cannot undo external effects such as email delivery or remote API calls. Set the retry limit to zero when automatic retries are inappropriate.

= Does a future schedule guarantee execution at that exact time? =

No. It defines the earliest execution time. Actual execution depends on the next trigger, Runner capacity, and earlier work in the queue.

= Will it work on shared hosting? =

The host must support the database requirements and allow enough time to process your Jobs. Single-Process WP-Cron needs no WP-CLI or child-process support. System Cron requires WP-CLI; Multi-Process also requires process-launching support.

= Where can administrators configure it? =

Open Settings > Joup JobQueue. Configuration requires administrator permissions. Application-specific interfaces for submitting and displaying jobs belong to the consuming plugin.

== Changelog ==

= 27.0.1 =

* Use Joup branding, JOUP PHP namespaces, and the joup-queue plugin slug.
* Keep startup diagnostics self-contained so Composer loads shared escaping helpers only once.
* Escape dynamic output in configuration views and exception messages.
* Update publication metadata and integration examples.

= 27.0.0-rc.1 =

* Move PHP classes and integration examples to the JOUP namespace.
* Use the configured log and Debug-owned fallback for native process startup output.
* Stop monitoring and automatic browser cron requests after logout.
* Keep heartbeat timestamps and indexes only in shared heartbeat storage.

* Add a Logging tab with a dedicated log destination, access checks and automatic log refresh.
* Expand Information logging for Managers, Runners, Jobs, heartbeats and cleanup.
* Handle restricted log paths without displaying PHP warnings; show default-log fallback notices.
* Use best-effort Manager and Runner reporting and a fresh CurrentSchema baseline without historical migrations.

= 27.0.0-beta.8 =

* Use one Manager-owned claiming cutoff for all Runners, including replacements.
* Count registration and process startup against the shared Runtime budget.
* Persist only the shared cutoff in Runner assignments; remove redundant Runtime and Runtime Buffer fields.
* Write routine Runner heartbeats without component state updates or fallback lookups.

= 27.0.0-beta.7 =

* Add Disabled and Single-Process execution for WP-Cron, with Pro Multi-Process execution available through System Cron.
* Retain manager/runner diagnostics, status, execution mode, completion time and errors for 24 hours by default.
* Exclude retained diagnostics from admission and orphan termination; completed runner IDs cannot restart execution.
* Add shared hierarchical heartbeat storage and one Manager registration per invocation.
* Define Manager and Runner history in CurrentSchema.

= 27.0.0-beta.6 =

* Process WP-Cron jobs sequentially inside the request without launching child processes.
* Separate WP-Cron and System Cron settings with context-selected managers and shared job execution.
* Add browser-based manual and 60-second WP-Cron triggers to Status.
* Display retained job runner IDs and identify inline WP-Cron registrations.

= 27.0.0-beta.5 =

* Added a live Status tab showing jobs, progress, errors, managers, and runners.
* Displayed monitoring timestamps in the configured site timezone.

= 27.0.0-beta.4 =

* Separated manager and runner registrations into Up-branded tables with matching schema filenames.
* Preserved scheduled timestamps in finished job snapshots.
* Development baseline change: reset the old JobQueue tables and reactivate the plugin; no data migration is included.

= 27.0.0-beta.3 =

* Updated release version metadata.

= 27.0.0-beta.2 =

* Added result-only job retrieval without loading input payloads.
* Simplified prepared SQL and schema queries; requires WordPress 6.2 or newer.
* Centralized fatal logging and made startup diagnostics independent of Composer.
* Improved product branding, documentation, and settings-output escaping.

= 27.0.0-beta.1 =

* Initial beta release.
* Includes scheduled jobs, progress and results, supervised WP-CLI Runners, timeout recovery, and configurable processing settings.

== Copyright and Attribution ==

Copyright John Upchurch

Licensed under the MIT License. Retain copyright and license notices when reusing the code. See the bundled LICENSE file for the full terms. Third-party files retain their own copyright notices and license terms.

== Disclaimer ==

This plugin is provided "as is". No warranty, express or implied, is provided, including any implied warranty of merchantability, fitness for a particular purpose, or non-infringement. The plugin is not guaranteed to meet your requirements or be suitable for your intended use.

To the fullest extent permitted by applicable law, the copyright holder and contributors are not liable for any damages arising from the use of, inability to use, or distribution of this plugin, including direct, indirect, incidental, special, consequential, or punitive damages, loss of data, or lost profits, even if advised of the possibility of such damages.
