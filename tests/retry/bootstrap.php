<?php
/**
 * Test bootstrap: WP function stubs + plugin autoloader + testable handler.
 * Each scenario runs in a FRESH php process (see run_tests.php) so
 * constant-dependent branches (FLUENTMAIL_EMAIL_TESTING) are isolatable.
 */

error_reporting(E_ALL & ~E_DEPRECATED);

define('FLUENT_MAIL_DB_PREFIX', 'fsmpt_');

$GLOBALS['__scheduled'] = [];   // recorded wp_schedule_single_event calls
$GLOBALS['__actions']   = [];   // recorded do_action calls
$GLOBALS['__options']   = [];   // get_option/update_option store
$GLOBALS['__fm_settings'] = ['misc' => ['auto_retry_failed_emails' => 'yes']];

function add_action($hook, $cb = null, $prio = 10, $args = 1) { return true; }
function do_action($hook, ...$args) { $GLOBALS['__actions'][] = ['hook' => $hook, 'args' => $args]; }
function apply_filters($hook, $value, ...$args) { return $value; }
function wp_schedule_single_event($timestamp, $hook, $args = []) {
    $GLOBALS['__scheduled'][] = ['ts' => $timestamp, 'hook' => $hook, 'args' => $args];
    return true;
}
function wp_next_scheduled($hook, $args = array()) {
    foreach ($GLOBALS['__scheduled'] as $ev) {
        if ($ev['hook'] === $hook && $ev['args'] === $args) {
            return $ev['ts'];
        }
    }
    return false;
}
function get_option($k, $d = false) { return isset($GLOBALS['__options'][$k]) ? $GLOBALS['__options'][$k] : $d; }
function update_option($k, $v) { $GLOBALS['__options'][$k] = $v; return true; }
function current_time($type) { return $type === 'timestamp' ? time() : gmdate('Y-m-d H:i:s'); }
function __($s, $d = null) { return $s; }
function fluentMailGetSettings($defaults = [], $cached = true) { return $GLOBALS['__fm_settings']; }
function fluentMailGetProvider($email, $clear = false) {
    return isset($GLOBALS['__provider']) ? $GLOBALS['__provider'] : false;
}
function fluentMailDefaultConnection() {
    return isset($GLOBALS['__default_connection']) ? $GLOBALS['__default_connection'] : [];
}

spl_autoload_register(function ($class) {
    $plugin = dirname(dirname(__DIR__));
    $map = ['FluentMail\\App\\' => '/app/', 'FluentMail\\Includes\\' => '/includes/'];
    foreach ($map as $prefix => $dir) {
        if (strpos($class, $prefix) === 0) {
            $path = $plugin . $dir . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
            if (file_exists($path)) { require $path; return; }
        }
    }
});

/**
 * Overrides all DB/side-effect seams with an in-memory row store.
 * $GLOBALS['__rows'] is keyed by log id; each row is the array shape of a
 * fsmpt_email_logs row with 'extra' already unserialized.
 */
class TestableAutoRetryHandler extends \FluentMail\App\Hooks\Handlers\AutoRetryHandler
{
    public $resendOutcome = 'fail';   // 'fail' | 'sent' | 'throw'

    protected function getLogRow($logId)
    {
        return isset($GLOBALS['__rows'][$logId]) ? $GLOBALS['__rows'][$logId] : null;
    }

    protected function stampLog(array $row, array $stamp)
    {
        $extra = isset($row['extra']) && is_array($row['extra']) ? $row['extra'] : [];
        $existing = isset($extra['auto_retry']) && is_array($extra['auto_retry']) ? $extra['auto_retry'] : [];
        $extra['auto_retry'] = array_merge($existing, $stamp);
        $GLOBALS['__rows'][$row['id']]['extra'] = $extra;
    }

    protected function runResendAttempt($logId)
    {
        if ($this->resendOutcome === 'throw') {
            return; // parent swallows exceptions; emulate "attempt failed, row untouched"
        }
        if ($this->resendOutcome === 'sent') {
            $GLOBALS['__rows'][$logId]['status'] = 'sent';
        }
        $GLOBALS['__rows'][$logId]['retries'] = intval($GLOBALS['__rows'][$logId]['retries']) + 1;
    }

    protected function querySweepCandidates()
    {
        return isset($GLOBALS['__sweep_rows']) ? $GLOBALS['__sweep_rows'] : [];
    }
}

function make_row($id, $overrides = [])
{
    return array_merge([
        'id'         => $id,
        'status'     => 'failed',
        'retries'    => 0,
        'from'       => 'Site Name <sender@example.com>',
        'to'         => serialize([['email' => 'rcpt@example.com']]),
        'response'   => ['code' => 422, 'message' => 'boom'],
        'extra'      => ['provider' => 'smtp'],
        'created_at' => gmdate('Y-m-d H:i:s'),
        'updated_at' => gmdate('Y-m-d H:i:s'),
    ], $overrides);
}

function expect($label, $cond)
{
    printf("[%s] %s\n", $cond ? 'PASS' : 'FAIL', $label);
    if (!$cond) { $GLOBALS['__failed'] = true; }
}

function finish()
{
    exit(empty($GLOBALS['__failed']) ? 0 : 1);
}

function is_serialized($data)
{
    return is_string($data) && @unserialize(trim($data)) !== false;
}

function fluentMailDb()
{
    return new FakeDb();
}

/**
 * Minimal stand-in for the plugin query builder, backed by $GLOBALS['__rows'].
 * Supports exactly the chains AutoRetryHandler uses.
 */
class FakeDb
{
    private $id = null;

    public function table($table) { return $this; }

    public function where($key, $operator = null, $value = null)
    {
        if ($key === 'id') {
            $this->id = ($value === null) ? $operator : $value;
        }
        return $this;
    }

    public function orderBy($field, $direction = 'ASC') { return $this; }
    public function limit($limit) { return $this; }
    public function get() { return array(); }

    public function first()
    {
        $id = $this->id;
        return isset($GLOBALS['__rows'][$id]) ? (object)$GLOBALS['__rows'][$id] : null;
    }
}
