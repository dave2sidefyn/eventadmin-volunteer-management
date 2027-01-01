<?php
/** Standalone regression checks: php tests/volunteer-creation-diagnostics.php */
if ($argc === 1) {
    $scenarios = ['success', 'mail_failure', 'exception', 'duplicate', 'security', 'permissions', 'insert_error', 'retention', 'admin_access'];
    foreach ($scenarios as $scenario) {
        passthru(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__) . ' ' . escapeshellarg($scenario), $status);
        if ($status !== 0) exit($status);
    }
    exit;
}
$scenario = $argv[1];
define('ABSPATH', __DIR__);
define('DAY_IN_SECONDS', 86400);
define('EVENTADMIN_INVITE_LINK_LIFETIME', 7 * DAY_IN_SECONDS);
define('EVENTADMIN_VERSION', 'test');
$options = [];
$actions = [];
function add_action($hook, $callback, ...$unused) { global $actions; $actions[$hook][] = $callback; }
function get_option($key, $default = false) { global $options; return $options[$key] ?? $default; }
function update_option($key, $value, ...$unused) { global $options; $options[$key] = $value; }
function wp_generate_uuid4() { return '12345678-1234-1234-1234-123456789abc'; }
function wp_verify_nonce(...$unused) { global $scenario; return $scenario !== 'security'; }
function current_user_can($capability) { global $scenario; return !in_array($scenario, ['permissions', 'admin_access'], true); }
function sanitize_text_field($value) { return $value; }
function wp_unslash($value) { return $value; }
function sanitize_email($value) { return $value; }
function sanitize_user($value) { return $value; }
function esc_html__($value, ...$unused) { return $value; }
function get_user_by(...$unused) { global $scenario; return $scenario === 'duplicate'; }
function wp_generate_password(...$unused) { return 'secret-password'; }
function wp_insert_user($data) { global $scenario; return $scenario === 'insert_error' ? new WP_Error() : 42; }
function is_wp_error($value) { return $value instanceof WP_Error; }
class WP_Error { function get_error_code() { return 'db_insert_error'; } }
function update_user_meta(...$unused) {}
function eventadmin_send_login_link($id) {
    global $scenario, $actions;
    if ($scenario === 'exception') throw new RuntimeException('secret-token private@example.com');
    if ($scenario === 'mail_failure') {
        foreach ($actions['wp_mail_failed'] as $callback) $callback(new WP_Error());
        return false;
    }
    return true;
}
function check($condition, $message) { if (!$condition) { fwrite(STDERR, "FAIL: $message\n"); exit(1); } }
function wp_send_json($response) {
    global $scenario, $options;
    $expected = [
        'success' => ['completed', '', 'login_email', 42],
        'mail_failure' => ['warning', 'login_email_failed', 'login_email', 42],
        'exception' => ['failed', 'unexpected_exception', 'login_email', 42],
        'duplicate' => ['failed', 'existing_user_email', 'validation', 0],
        'security' => ['failed', 'security_check_failed', 'validation', 0],
        'permissions' => ['failed', 'insufficient_permissions', 'validation', 0],
        'insert_error' => ['failed', 'db_insert_error', 'account_creation', 0],
    ][$scenario];
    $detail = $response['data']['diagnostic'];
    check([$detail['status'], $detail['code'], $detail['stage'], $detail['user_id']] === $expected, "$scenario state");
    check($response['success'] === in_array($scenario, ['success', 'mail_failure'], true), "$scenario response");
    check(count($options['eventadmin_creation_diagnostics']) === 1, "$scenario single reference");
    $stored = json_encode([$response, $options]);
    foreach (['private@example.com', 'secret-token', 'secret-password', 'Private Name', '555123'] as $secret) check(!str_contains($stored, $secret), "$scenario privacy");
    echo "PASS: $scenario\n";
    exit;
}
require __DIR__ . '/../includes/diagnostics.php';
require __DIR__ . '/../includes/admin/volunteer-list.php';
if ($scenario === 'admin_access') {
    ob_start(); eventadmin_render_creation_diagnostics(); $output = ob_get_clean();
    check($output === '', 'non-admin cannot view diagnostics');
    echo "PASS: admin_access\n"; exit;
}
if ($scenario === 'retention') {
    for ($i = 0; $i < 110; $i++) $options['eventadmin_creation_diagnostics']['ref-' . $i] = ['time' => time()];
    $options['eventadmin_creation_diagnostics']['old'] = ['time' => time() - 31 * DAY_IN_SECONDS];
    $context = &eventadmin_creation_diagnostic_context();
    $context = ['reference' => 'latest', 'time' => time()];
    eventadmin_creation_diagnostic_update([]);
    check(count($options['eventadmin_creation_diagnostics']) === 100, 'bounded log');
    check(!isset($options['eventadmin_creation_diagnostics']['old']), 'expired entry pruned');
    check(eventadmin_creation_diagnostic_code('private@example.com') === 'account_creation_failed', 'unknown code redacted');
    echo "PASS: retention\n"; exit;
}
$_POST = ['eventadmin_create_volunteer_nonce' => 'nonce', 'first_name' => 'Private Name', 'user_identifier' => 'private@example.com', 'phone' => '555123', 'send_login_link' => '1'];
eventadmin_create_volunteer_handler();
