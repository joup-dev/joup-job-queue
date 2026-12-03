<?php

/**
 * Joup Queue
 *
 * Verify queue behavior using isolated test fixtures.
 *
 * File: installer-routing.php
 * Copyright John Upchurch
 * Licensed under MIT. Retain copyright and license notices.
 *
 * @license MIT See LICENSE.
 */

declare(strict_types=1);

require dirname(__DIR__) . '/plugin/vendor/autoload.php';
use JOUP\Queue\Server\Infrastructure\Persistence\Wp\Install\JobQueueInstaller;

define('JOUP_QUEUE_PLUGIN_VERSION', '27.0.0-beta.8');
$GLOBALS['stored'] = null;
$GLOBALS['events'] = [];
$GLOBALS['fail'] = false;
function get_option(string $key, mixed $default = null): mixed { return $GLOBALS['stored'] ?? $default; }
function update_option(string $key, mixed $value, mixed $autoload = null): bool {
    $GLOBALS['events'][] = 'version'; $GLOBALS['stored'] = $value; return true;
}
function wp_cache_delete(string $key, string $group): bool { return true; }
function check(bool $ok, string $message): void {
    if (!$ok) { throw new RuntimeException($message . ': ' . json_encode($GLOBALS['events'])); }
    echo 'PASS: ' . $message . PHP_EOL;
}
$wpdb = new class {
    public string $last_error = '';
    public bool $held = false;
    public function prepare(string $sql, mixed ...$args): string {
        if ($args !== ['JOUP_QUEUE_INSTALL']) { throw new RuntimeException('Unexpected lock name'); }
        return str_replace('%s', "'" . $args[0] . "'", $sql);
    }
    public function get_var(string $sql): int {
        $this->held = str_contains($sql, 'GET_LOCK');
        $GLOBALS['events'][] = $this->held ? 'lock' : 'unlock';
        return 1;
    }
};
// Observe routing while running the actual installer with an observed baseline.
$source = dirname(__DIR__) . '/plugin/src/Server/Infrastructure/Persistence/Wp/Install/';
$directory = sys_get_temp_dir() . '/jobqueue-installer-' . bin2hex(random_bytes(8));
mkdir($directory . '/CurrentSchema', 0700, true);
copy($source . 'JobQueueInstaller.php', $directory . '/JobQueueInstaller.php');
file_put_contents($directory . '/CurrentSchema/install.php', '<?php
namespace JOUP\\Queue\\Server\\Infrastructure\\Persistence\\Wp\\Install\\CurrentSchema;
function install(): void {
 if (!$GLOBALS["wpdb"]->held) throw new \\RuntimeException("Unlocked baseline");
 $GLOBALS["events"][]="baseline";
 if ($GLOBALS["fail"]) throw new \\RuntimeException("Injected baseline failure");
}');
require $directory . '/JobQueueInstaller.php';
try {
    JobQueueInstaller::install();
    check($GLOBALS['events'] === ['lock', 'baseline', 'version', 'unlock'], 'Fresh installation uses CurrentSchema only');
    $GLOBALS['events'] = []; $GLOBALS['stored'] = '1.12.22';
    JobQueueInstaller::install();
    check($GLOBALS['events'] === ['lock', 'baseline', 'version', 'unlock'] && $GLOBALS['stored'] === JOUP_QUEUE_PLUGIN_VERSION, 'Older installations apply CurrentSchema before saving the current version');
    foreach ([JOUP_QUEUE_PLUGIN_VERSION] as $version) {
        $GLOBALS['events'] = []; $GLOBALS['stored'] = $version;
        JobQueueInstaller::install();
        check($GLOBALS['events'] === [], 'Matching installation does nothing');
    }
    $GLOBALS['events'] = []; $GLOBALS['stored'] = '27.0.0';
    JobQueueInstaller::install();
    check($GLOBALS['events'] === ['lock', 'baseline', 'version', 'unlock'] && $GLOBALS['stored'] === JOUP_QUEUE_PLUGIN_VERSION, 'Newer installed schema applies the running plugin baseline');
    $GLOBALS['events'] = []; $GLOBALS['stored'] = JOUP_QUEUE_PLUGIN_VERSION;
    JobQueueInstaller::install(true);
    check($GLOBALS['events'] === ['lock', 'baseline', 'version', 'unlock'], 'Explicit force retains the baseline override');
    foreach ([null, '27.0.0-beta.7'] as $version) {
        $GLOBALS['events'] = []; $GLOBALS['stored'] = $version; $GLOBALS['fail'] = true;
        try { JobQueueInstaller::install(); throw new LogicException('Failure hidden'); }
        catch (RuntimeException $error) { check(str_starts_with($error->getMessage(), 'Injected'), 'Installation failure propagates'); }
        check(!$wpdb->held && $GLOBALS['stored'] === $version && !in_array('version', $GLOBALS['events'], true), 'Failed work releases lock without saving a new version');
    }
} finally {
    foreach (glob($directory . '/CurrentSchema/*') as $file) { unlink($file); }
    unlink($directory . '/JobQueueInstaller.php');
    rmdir($directory . '/CurrentSchema'); rmdir($directory);
}
