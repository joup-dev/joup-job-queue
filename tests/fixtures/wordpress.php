<?php

/**
 * Joup Queue
 *
 * Verify queue behavior using isolated test fixtures.
 *
 * File: wordpress.php
 * Copyright John Upchurch
 * Licensed under MIT. Retain copyright and license notices.
 *
 * @license MIT See LICENSE.
 */

declare(strict_types=1);

// Minimal WordPress hook dispatch, preserving priority, argument counts and exceptions.
$GLOBALS['client_hooks'] = [];
function add_filter($name, $callback, $priority = 10, $accepted = 1) { $GLOBALS['client_hooks'][$name][$priority][] = [$callback, $accepted]; }
function did_action(string $hook): int { return 0; }
function add_action($name, $callback, $priority = 10, $accepted = 1) { add_filter($name, $callback, $priority, $accepted); }
function apply_filters($name, $value, ...$args) {
    $hooks = $GLOBALS['client_hooks'][$name] ?? []; ksort($hooks);
    foreach ($hooks as $callbacks) { foreach ($callbacks as [$callback, $accepted]) { $value = $callback(...array_slice([$value, ...$args], 0, $accepted)); } }
    return $value;
}
function do_action($name, ...$args) {
    $hooks = $GLOBALS['client_hooks'][$name] ?? []; ksort($hooks);
    foreach ($hooks as $callbacks) { foreach ($callbacks as [$callback, $accepted]) { $callback(...array_slice($args, 0, $accepted)); } }
}
function register_activation_hook($file, $callback) { $GLOBALS['client_activation'][basename($file)] = $callback; }
function register_deactivation_hook($file, $callback) { $GLOBALS['client_deactivation'][basename($file)] = $callback; }
function get_option($key, $default = null) {
    return $key === 'amsas_job_queue_schema_version' && defined('JOUP_QUEUE_PLUGIN_VERSION')
        ? JOUP_QUEUE_PLUGIN_VERSION
        : $default;
}
function get_current_user_id() { return 7; }
function get_userdata($id) { return new WP_User(7, 'fixture@example.invalid'); }
function get_users($args) { return []; }
function esc_html($value) { return htmlspecialchars($value, ENT_QUOTES, 'UTF-8'); }
function is_email($value) { return filter_var($value, FILTER_VALIDATE_EMAIL) !== false; }
class WP_User { public function __construct(public int $ID, public string $user_email) {} }
define('ABSPATH', '/fixture/');

