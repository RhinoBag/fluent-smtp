# Auto-Retry Failed Emails Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** When an email send fails (primary + fallback), automatically retry it up to 3 times with exponential backoff (2/15/60 min), notifying failure channels only after the final attempt fails.

**Architecture:** One new class `AutoRetryHandler` hooks the existing `fluentmail_email_sending_failed_no_fallback` action at priority 5 to schedule per-email `wp_schedule_single_event` retries (reusing `Logger::resendEmailFromLog()`, the manual-Retry code path), stamps retry state into the log row's `extra` blob, and suppresses notifications via a `willRetry()` predicate consulted by `SchedulerHandler::maybeSendNotification`. A sweep on the existing daily cron rescues stranded cycles.

**Tech Stack:** WordPress plugin PHP (no framework), WP-Cron, custom DB query builder (`fluentMailDb()`), Vue 2 + Element UI admin, PHPStan level 0. No PHPUnit — tests are standalone PHP harness scripts with stubbed WP functions (pattern already used in this fork: see `tests/verify_outlook_bug.php` on branch `fix/outlook-token-refresh`).

**Spec:** `docs/superpowers/specs/2026-07-13-email-auto-retry-and-outlook-token-fix-design.md`

## Global Constraints

- Work on branch `feature/auto-retry-failed-emails` (branched from `master` = upstream master).
- Misc setting key: `auto_retry_failed_emails`, values `'yes'`/`'no'`, default `'no'`.
- Cron hook name: `fluentsmtp_auto_retry_email`. Delay filter: `fluentmail_auto_retry_delays`, default `[120, 900, 3600]` (seconds, each measured from the previous failed attempt). Max attempts = count of that array.
- Hard cap: never schedule if the log row's `retries` column ≥ 5.
- Notifications fire only after the final attempt fails (or via the sweep's 24 h staleness cutoff).
- NO commit message footers mentioning Claude/AI. NO new AJAX/REST endpoints. NO DB schema changes. Do NOT commit rebuilt files under `assets/` (used for local testing only).
- PHP compatibility: match surrounding code style (WordPress, PHP 7.1+ compatible: no typed properties, no arrow functions).
- `vendor/bin/phpstan analyse` must stay green after every task (run `composer install` once if `vendor/` is missing).

---

### Task 1: Test harness bootstrap + AutoRetryHandler scheduling logic

**Files:**
- Create: `tests/retry/bootstrap.php`
- Create: `tests/retry/run_tests.php`
- Create: `app/Hooks/Handlers/AutoRetryHandler.php`

**Interfaces:**
- Produces: `FluentMail\App\Hooks\Handlers\AutoRetryHandler` with public `register()`, `maybeScheduleRetry($logId, $handler = null, $data = [])`, static `isEnabled()`; protected seams `getLogRow($logId)`, `stampLog(array $row, array $stamp)`, `getRetryDelays()`, `scheduleAttempt($logId, $attempt, array $row)`. Class constants `HOOK = 'fluentsmtp_auto_retry_email'`, `MAX_TOTAL_RETRIES = 5`, `STALE_AFTER = 86400`, `SWEEP_OVERDUE = 3600`.
- Produces (tests): `tests/retry/bootstrap.php` defining WP stubs + `TestableAutoRetryHandler` (in-memory rows, records scheduled events). Later tasks add scenarios to `tests/retry/run_tests.php`.

- [ ] **Step 1: Write the failing tests**

Create `tests/retry/bootstrap.php`:

```php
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
```

Create `tests/retry/run_tests.php`:

```php
<?php
/**
 * Standalone test runner. Each scenario executes in a fresh PHP process so
 * define()d constants cannot leak between scenarios.
 *
 * Usage: php tests/retry/run_tests.php            # run all scenarios
 *        php tests/retry/run_tests.php <scenario>  # run one (internal)
 */

$scenarios = [
    'schedules_first_attempt',
    'toggle_off_schedules_nothing',
    'testing_constant_schedules_nothing',
    'existing_stamp_schedules_nothing',
    'hard_cap_schedules_nothing',
];

if (empty($argv[1])) {
    $failed = 0;
    foreach ($scenarios as $s) {
        passthru(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__) . ' ' . escapeshellarg($s), $code);
        if ($code !== 0) { $failed++; }
    }
    echo $failed ? "\n{$failed} scenario(s) FAILED\n" : "\nAll scenarios passed.\n";
    exit($failed ? 1 : 0);
}

require __DIR__ . '/bootstrap.php';
$scenario = $argv[1];
echo "--- {$scenario} ---\n";

switch ($scenario) {

    case 'schedules_first_attempt':
        $GLOBALS['__rows'] = [7 => make_row(7)];
        $h = new TestableAutoRetryHandler();
        $h->maybeScheduleRetry(7);
        expect('one event scheduled', count($GLOBALS['__scheduled']) === 1);
        $ev = $GLOBALS['__scheduled'][0];
        expect('hook name', $ev['hook'] === 'fluentsmtp_auto_retry_email');
        expect('args are [7, 1]', $ev['args'] === [7, 1]);
        expect('fires ~120s from now', abs($ev['ts'] - (time() + 120)) <= 2);
        $stamp = $GLOBALS['__rows'][7]['extra']['auto_retry'];
        expect('stamp attempt=1', $stamp['attempt'] === 1);
        expect('stamp next_at ~ event ts', abs($stamp['next_at'] - $ev['ts']) <= 2);
        finish();

    case 'toggle_off_schedules_nothing':
        $GLOBALS['__fm_settings']['misc']['auto_retry_failed_emails'] = 'no';
        $GLOBALS['__rows'] = [7 => make_row(7)];
        (new TestableAutoRetryHandler())->maybeScheduleRetry(7);
        expect('nothing scheduled', count($GLOBALS['__scheduled']) === 0);
        expect('row not stamped', !isset($GLOBALS['__rows'][7]['extra']['auto_retry']));
        finish();

    case 'testing_constant_schedules_nothing':
        define('FLUENTMAIL_EMAIL_TESTING', true);
        $GLOBALS['__rows'] = [7 => make_row(7)];
        (new TestableAutoRetryHandler())->maybeScheduleRetry(7);
        expect('nothing scheduled', count($GLOBALS['__scheduled']) === 0);
        finish();

    case 'existing_stamp_schedules_nothing':
        $GLOBALS['__rows'] = [7 => make_row(7, [
            'extra' => ['provider' => 'smtp', 'auto_retry' => ['attempt' => 1, 'next_at' => time() + 60]],
        ])];
        (new TestableAutoRetryHandler())->maybeScheduleRetry(7);
        expect('nothing scheduled', count($GLOBALS['__scheduled']) === 0);
        finish();

    case 'hard_cap_schedules_nothing':
        $GLOBALS['__rows'] = [7 => make_row(7, ['retries' => 5])];
        (new TestableAutoRetryHandler())->maybeScheduleRetry(7);
        expect('nothing scheduled', count($GLOBALS['__scheduled']) === 0);
        finish();

    default:
        fwrite(STDERR, "Unknown scenario: {$scenario}\n");
        exit(1);
}
```

- [ ] **Step 2: Run tests to verify they fail**

Run: `php tests/retry/run_tests.php`
Expected: every scenario FAILS with `Class "FluentMail\App\Hooks\Handlers\AutoRetryHandler" not found` (fatal, non-zero exit per scenario).

- [ ] **Step 3: Write the implementation**

Create `app/Hooks/Handlers/AutoRetryHandler.php`:

```php
<?php

namespace FluentMail\App\Hooks\Handlers;

use FluentMail\App\Models\Logger;
use FluentMail\Includes\Support\Arr;

/**
 * Automatically retries failed email sends with exponential backoff.
 *
 * A failed send (primary + fallback) is retried via WP-Cron single events,
 * reusing the same code path as the manual "Retry" button. Failure
 * notifications are held back until the final attempt has failed.
 */
class AutoRetryHandler
{
    const HOOK = 'fluentsmtp_auto_retry_email';

    /* Never schedule when the log row already accumulated this many retries
       (fallback attempts also increment the counter). */
    const MAX_TOTAL_RETRIES = 5;

    /* Rows older than this are notified instead of retried (seconds). */
    const STALE_AFTER = 86400;

    /* Sweep picks up cycles whose next attempt is overdue by this (seconds). */
    const SWEEP_OVERDUE = 3600;

    public function register()
    {
        add_action('fluentmail_email_sending_failed_no_fallback', array($this, 'maybeScheduleRetry'), 5, 3);
        add_action(self::HOOK, array($this, 'executeRetry'), 10, 2);
    }

    public static function isEnabled()
    {
        $settings = fluentMailGetSettings();
        return Arr::get($settings, 'misc.auto_retry_failed_emails') == 'yes';
    }

    public function maybeScheduleRetry($logId, $handler = null, $data = [])
    {
        if (!$logId || !self::isEnabled() || defined('FLUENTMAIL_EMAIL_TESTING')) {
            return;
        }

        $row = $this->getLogRow($logId);

        if (!$row || $row['status'] !== Logger::STATUS_FAILED) {
            return;
        }

        if (Arr::get($row, 'extra.auto_retry')) {
            // Already part of a retry cycle (including an exhausted one,
            // when this action is re-fired for the final notification).
            return;
        }

        if (intval($row['retries']) >= self::MAX_TOTAL_RETRIES) {
            return;
        }

        $this->scheduleAttempt($logId, 1, $row);
    }

    protected function scheduleAttempt($logId, $attempt, array $row)
    {
        $delays = $this->getRetryDelays();
        $delay = intval($delays[$attempt - 1]);
        $timestamp = time() + $delay;

        // Stamp before scheduling so a lost/failed schedule is sweep-visible.
        $this->stampLog($row, array('attempt' => $attempt, 'next_at' => $timestamp));

        wp_schedule_single_event($timestamp, self::HOOK, array(intval($logId), $attempt));
    }

    protected function getRetryDelays()
    {
        $delays = apply_filters('fluentmail_auto_retry_delays', array(120, 900, 3600));

        if (!is_array($delays) || !$delays) {
            $delays = array(120, 900, 3600);
        }

        return array_values($delays);
    }

    protected function getLogRow($logId)
    {
        $row = fluentMailDb()->table(FLUENT_MAIL_DB_PREFIX . 'email_logs')
            ->where('id', intval($logId))
            ->first();

        if (!$row) {
            return null;
        }

        $row = (array)$row;

        if (!empty($row['extra']) && is_string($row['extra']) && is_serialized($row['extra'])) {
            $row['extra'] = unserialize(trim($row['extra']), array('allowed_classes' => false));
        }

        return $row;
    }

    protected function stampLog(array $row, array $stamp)
    {
        $extra = isset($row['extra']) && is_array($row['extra']) ? $row['extra'] : array();
        $existing = isset($extra['auto_retry']) && is_array($extra['auto_retry']) ? $extra['auto_retry'] : array();
        $extra['auto_retry'] = array_merge($existing, $stamp);

        (new Logger())->updateLog(array(
            'extra'      => serialize($extra),
            'updated_at' => current_time('mysql'),
        ), array('id' => $row['id']));
    }
}
```

Note: `executeRetry`, `willRetry`, and the sweep come in Tasks 2-4. `register()` referencing `executeRetry` is fine — PHP resolves callables at call time, and Task 3 adds the method before the class is ever registered in production code (registration wiring happens in Task 4).

- [ ] **Step 4: Run tests to verify they pass**

Run: `php tests/retry/run_tests.php`
Expected output ends with `All scenarios passed.` — but `executeRetry` doesn't exist yet, so `register()` would fail if called; the tests don't call it. To keep the class loadable everywhere, add a temporary stub NOW as the last method of the class (Task 3 replaces it):

```php
    public function executeRetry($logId, $attempt = 1)
    {
        // Implemented in a later commit.
    }
```

Re-run: `php tests/retry/run_tests.php` → `All scenarios passed.`

- [ ] **Step 5: PHPStan**

Run: `composer install 2>/dev/null; vendor/bin/phpstan analyse --no-progress`
Expected: `[OK] No errors` (same as baseline before your change — if baseline already has errors, ensure YOUR files add none).

- [ ] **Step 6: Commit**

```bash
git add app/Hooks/Handlers/AutoRetryHandler.php tests/retry/
git commit -m "Add AutoRetryHandler scheduling logic with test harness"
```

---

### Task 2: willRetry predicate + notification suppression in SchedulerHandler

**Files:**
- Modify: `app/Hooks/Handlers/AutoRetryHandler.php` (add `willRetry`/`checkWillRetry`)
- Modify: `app/Hooks/Handlers/SchedulerHandler.php:259-264` (`maybeSendNotification` early return)
- Modify: `tests/retry/run_tests.php` (new scenarios)

**Interfaces:**
- Consumes: `AutoRetryHandler` seams from Task 1 (`getLogRow`, `getRetryDelays`, constants).
- Produces: `public static function willRetry($logId)` on `AutoRetryHandler` — returns true iff notifications must stay silent because a retry is (or is about to be) scheduled. Uses late static binding (`new static()`) so `TestableAutoRetryHandler::willRetry()` exercises the real logic against fake rows.

- [ ] **Step 1: Add failing test scenarios**

In `tests/retry/run_tests.php`, append to the `$scenarios` array:

```php
    'will_retry_true_when_cycle_pending',
    'will_retry_false_when_exhausted',
    'will_retry_false_when_sent',
    'will_retry_false_when_toggle_off',
    'will_retry_false_without_stamp',
```

And add the cases before `default:`:

```php
    case 'will_retry_true_when_cycle_pending':
        $GLOBALS['__rows'] = [7 => make_row(7, [
            'extra' => ['auto_retry' => ['attempt' => 1, 'next_at' => time() + 60]],
        ])];
        expect('willRetry true', TestableAutoRetryHandler::willRetry(7) === true);
        finish();

    case 'will_retry_false_when_exhausted':
        $GLOBALS['__rows'] = [7 => make_row(7, [
            'extra' => ['auto_retry' => ['attempt' => 3, 'next_at' => time() - 60, 'exhausted' => true]],
        ])];
        expect('willRetry false', TestableAutoRetryHandler::willRetry(7) === false);
        finish();

    case 'will_retry_false_when_sent':
        $GLOBALS['__rows'] = [7 => make_row(7, [
            'status' => 'sent',
            'extra'  => ['auto_retry' => ['attempt' => 1, 'next_at' => time() + 60]],
        ])];
        expect('willRetry false', TestableAutoRetryHandler::willRetry(7) === false);
        finish();

    case 'will_retry_false_when_toggle_off':
        $GLOBALS['__fm_settings']['misc']['auto_retry_failed_emails'] = 'no';
        $GLOBALS['__rows'] = [7 => make_row(7, [
            'extra' => ['auto_retry' => ['attempt' => 1, 'next_at' => time() + 60]],
        ])];
        expect('willRetry false', TestableAutoRetryHandler::willRetry(7) === false);
        finish();

    case 'will_retry_false_without_stamp':
        $GLOBALS['__rows'] = [7 => make_row(7)];
        expect('willRetry false', TestableAutoRetryHandler::willRetry(7) === false);
        finish();
```

- [ ] **Step 2: Run tests to verify the new ones fail**

Run: `php tests/retry/run_tests.php`
Expected: the five new scenarios FAIL (`Call to undefined method ... willRetry()`); the Task 1 scenarios still pass.

- [ ] **Step 3: Implement willRetry**

Add to `AutoRetryHandler` (after `maybeScheduleRetry`):

```php
    /**
     * Whether failure notifications should stay silent for this log row
     * because an auto-retry attempt is still pending.
     *
     * Called from SchedulerHandler::maybeSendNotification at hook priority 10;
     * maybeScheduleRetry (priority 5) has already stamped the row by then.
     */
    public static function willRetry($logId)
    {
        return (new static())->checkWillRetry($logId);
    }

    protected function checkWillRetry($logId)
    {
        if (!$logId || !self::isEnabled()) {
            return false;
        }

        $row = $this->getLogRow($logId);

        if (!$row || $row['status'] !== Logger::STATUS_FAILED) {
            return false;
        }

        $stamp = Arr::get($row, 'extra.auto_retry');

        if (!$stamp || !empty($stamp['exhausted'])) {
            return false;
        }

        if (intval($row['retries']) >= self::MAX_TOTAL_RETRIES) {
            return false;
        }

        return intval(Arr::get($stamp, 'attempt', 0)) <= count($this->getRetryDelays());
    }
```

In `app/Hooks/Handlers/SchedulerHandler.php`, `maybeSendNotification()` currently starts (line 259):

```php
    public function maybeSendNotification($rowId, $handler, $logData = [])
    {
        $lastNotificationSent = get_option('_fsmtp_last_notification_sent');
```

Change to:

```php
    public function maybeSendNotification($rowId, $handler, $logData = [])
    {
        if (AutoRetryHandler::willRetry($rowId)) {
            // An auto-retry attempt is pending; notify only if the final
            // attempt also fails (AutoRetryHandler re-fires this action then).
            return false;
        }

        $lastNotificationSent = get_option('_fsmtp_last_notification_sent');
```

(No `use` statement needed — same namespace.)

- [ ] **Step 4: Run tests to verify they pass**

Run: `php tests/retry/run_tests.php`
Expected: `All scenarios passed.`

- [ ] **Step 5: PHPStan**

Run: `vendor/bin/phpstan analyse --no-progress`
Expected: no new errors.

- [ ] **Step 6: Commit**

```bash
git add app/Hooks/Handlers/AutoRetryHandler.php app/Hooks/Handlers/SchedulerHandler.php tests/retry/run_tests.php
git commit -m "Suppress failure notifications while auto-retry attempts are pending"
```

---

### Task 3: executeRetry — run attempts, schedule next, final notification

**Files:**
- Modify: `app/Hooks/Handlers/AutoRetryHandler.php` (replace the `executeRetry` stub; add `runResendAttempt`, `finishRetryCycle`, `resolveHandler`, `extractEmailAddress`)
- Modify: `tests/retry/run_tests.php` (new scenarios)

**Interfaces:**
- Consumes: Task 1 seams; `Logger::resendEmailFromLog($id, 'check_realtime')` (existing: rebuilds email from log, re-runs `wp_mail()`, keeps `failed` status on failure, sets `sent` on success, increments `retries`, defines `FLUENTMAIL_LOG_OFF`).
- Produces: `public function executeRetry($logId, $attempt = 1)` (cron callback for `AutoRetryHandler::HOOK`); `protected function finishRetryCycle(array $row)` (also used by the Task 4 sweep); `protected function runResendAttempt($logId)` (seam overridden in tests).

- [ ] **Step 1: Add failing test scenarios**

Append to `$scenarios` in `tests/retry/run_tests.php`:

```php
    'execute_retry_success_stops_cycle',
    'execute_retry_failure_schedules_next',
    'execute_retry_final_failure_notifies',
    'execute_retry_skips_resolved_row',
    'extract_email_address_variants',
```

Add the cases:

```php
    case 'execute_retry_success_stops_cycle':
        $GLOBALS['__rows'] = [7 => make_row(7, [
            'extra' => ['auto_retry' => ['attempt' => 1, 'next_at' => time()]],
        ])];
        $h = new TestableAutoRetryHandler();
        $h->resendOutcome = 'sent';
        $h->executeRetry(7, 1);
        expect('no further event', count($GLOBALS['__scheduled']) === 0);
        expect('no action fired', count($GLOBALS['__actions']) === 0);
        expect('row is sent', $GLOBALS['__rows'][7]['status'] === 'sent');
        finish();

    case 'execute_retry_failure_schedules_next':
        $GLOBALS['__rows'] = [7 => make_row(7, [
            'retries' => 1,
            'extra'   => ['auto_retry' => ['attempt' => 1, 'next_at' => time()]],
        ])];
        $h = new TestableAutoRetryHandler();
        $h->resendOutcome = 'fail';
        $h->executeRetry(7, 1);
        expect('one event scheduled', count($GLOBALS['__scheduled']) === 1);
        $ev = $GLOBALS['__scheduled'][0];
        expect('args are [7, 2]', $ev['args'] === [7, 2]);
        expect('fires ~900s from now', abs($ev['ts'] - (time() + 900)) <= 2);
        expect('stamp attempt=2', $GLOBALS['__rows'][7]['extra']['auto_retry']['attempt'] === 2);
        expect('no notification action', count($GLOBALS['__actions']) === 0);
        finish();

    case 'execute_retry_final_failure_notifies':
        $GLOBALS['__provider'] = new stdClass(); // resolvable handler
        $GLOBALS['__rows'] = [7 => make_row(7, [
            'retries' => 3,
            'extra'   => ['auto_retry' => ['attempt' => 3, 'next_at' => time()]],
        ])];
        $h = new TestableAutoRetryHandler();
        $h->resendOutcome = 'fail';
        $h->executeRetry(7, 3);
        expect('no further event', count($GLOBALS['__scheduled']) === 0);
        expect('stamp exhausted', !empty($GLOBALS['__rows'][7]['extra']['auto_retry']['exhausted']));
        expect('notification action fired once', count($GLOBALS['__actions']) === 1
            && $GLOBALS['__actions'][0]['hook'] === 'fluentmail_email_sending_failed_no_fallback'
            && $GLOBALS['__actions'][0]['args'][0] === 7);
        expect('willRetry now false', TestableAutoRetryHandler::willRetry(7) === false);
        finish();

    case 'execute_retry_skips_resolved_row':
        $GLOBALS['__rows'] = [7 => make_row(7, [
            'status' => 'sent',
            'extra'  => ['auto_retry' => ['attempt' => 1, 'next_at' => time()]],
        ])];
        $h = new TestableAutoRetryHandler();
        $h->executeRetry(7, 1);
        expect('nothing scheduled', count($GLOBALS['__scheduled']) === 0);
        expect('no action fired', count($GLOBALS['__actions']) === 0);
        finish();

    case 'extract_email_address_variants':
        $h = new TestableAutoRetryHandler();
        $m = new ReflectionMethod(get_class($h), 'extractEmailAddress');
        $m->setAccessible(true);
        expect('name-addr form', $m->invoke($h, 'Site <a@b.co>') === 'a@b.co');
        expect('entity-encoded form', $m->invoke($h, 'Site &lt;a@b.co&gt;') === 'a@b.co');
        expect('bare address', $m->invoke($h, 'a@b.co') === 'a@b.co');
        finish();
```

- [ ] **Step 2: Run tests to verify the new ones fail**

Run: `php tests/retry/run_tests.php`
Expected: new scenarios FAIL (stub `executeRetry` does nothing → assertions fail; `extractEmailAddress` undefined). Previous scenarios still pass.

- [ ] **Step 3: Implement**

Replace the `executeRetry` stub in `AutoRetryHandler` with:

```php
    /**
     * Cron callback: run one retry attempt for a failed email log row.
     */
    public function executeRetry($logId, $attempt = 1)
    {
        $row = $this->getLogRow($logId);

        if (!$row || $row['status'] !== Logger::STATUS_FAILED) {
            return; // Sent meanwhile or handled manually.
        }

        if (!self::isEnabled()) {
            return; // Feature switched off mid-cycle: leave the row as-is.
        }

        $this->runResendAttempt($logId);

        $row = $this->getLogRow($logId);

        if (!$row || $row['status'] !== Logger::STATUS_FAILED) {
            return; // Retry succeeded.
        }

        $delays = $this->getRetryDelays();

        if ($attempt < count($delays) && intval($row['retries']) < self::MAX_TOTAL_RETRIES) {
            $this->scheduleAttempt($logId, $attempt + 1, $row);
            return;
        }

        $this->finishRetryCycle($row);
    }

    protected function runResendAttempt($logId)
    {
        try {
            (new Logger())->resendEmailFromLog($logId, 'check_realtime');
        } catch (\Exception $e) {
            // A throwing attempt counts as a failed attempt; the row keeps
            // its 'failed' status and the cycle continues.
        }
    }

    /**
     * Mark the retry cycle exhausted and release the held-back notification.
     */
    protected function finishRetryCycle(array $row)
    {
        $this->stampLog($row, array('exhausted' => true));

        $handler = $this->resolveHandler($row);

        if (!$handler) {
            error_log('FluentSMTP auto-retry: no provider resolvable for final failure notification of log #' . $row['id']); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
            return;
        }

        do_action('fluentmail_email_sending_failed_no_fallback', $row['id'], $handler, $row);
    }

    /**
     * The original in-memory handler object is gone in the cron process;
     * resolve one from the log row's from address for notification formatting.
     */
    protected function resolveHandler(array $row)
    {
        $email = $this->extractEmailAddress(Arr::get($row, 'from', ''));

        $handler = $email ? fluentMailGetProvider($email) : false;

        if (!$handler) {
            $default = fluentMailDefaultConnection();
            if ($default && !empty($default['sender_email'])) {
                $handler = fluentMailGetProvider($default['sender_email']);
            }
        }

        return $handler;
    }

    protected function extractEmailAddress($from)
    {
        $from = html_entity_decode((string)$from, ENT_QUOTES);

        if (preg_match('/<([^>]+)>/', $from, $matches)) {
            return trim($matches[1]);
        }

        return trim($from);
    }
```

- [ ] **Step 4: Run tests to verify they pass**

Run: `php tests/retry/run_tests.php`
Expected: `All scenarios passed.`

- [ ] **Step 5: PHPStan**

Run: `vendor/bin/phpstan analyse --no-progress`
Expected: no new errors.

- [ ] **Step 6: Commit**

```bash
git add app/Hooks/Handlers/AutoRetryHandler.php tests/retry/run_tests.php
git commit -m "Execute auto-retry attempts with backoff and final-failure notification"
```

---

### Task 4: Daily sweep + production wiring (registration)

**Files:**
- Modify: `app/Hooks/Handlers/AutoRetryHandler.php` (add `sweepStrandedRetries`, `querySweepCandidates`)
- Modify: `app/Hooks/Handlers/SchedulerHandler.php:25-29` (`handleScheduledJobs`)
- Modify: `app/Hooks/Handlers/ActionsRegistrar.php:75-78` (`registerScheduler`)
- Modify: `tests/retry/run_tests.php` (new scenarios)

**Interfaces:**
- Consumes: `executeRetry`, `finishRetryCycle`, `getLogRow`, constants from Tasks 1-3.
- Produces: `public function sweepStrandedRetries()`; `protected function querySweepCandidates()` (seam; returns array of raw row objects). Production registration: `(new AutoRetryHandler)->register()` inside `ActionsRegistrar::registerScheduler()`.

- [ ] **Step 1: Add failing test scenarios**

Append to `$scenarios`:

```php
    'sweep_retries_overdue_young_row',
    'sweep_notifies_stale_row',
    'sweep_ignores_not_overdue_and_exhausted',
```

Add the cases:

```php
    case 'sweep_retries_overdue_young_row':
        // Cycle stamped for attempt 2, event lost 2h ago; row is 3h old.
        $row = make_row(7, [
            'retries'    => 1,
            'created_at' => gmdate('Y-m-d H:i:s', time() - 3 * 3600),
            'extra'      => ['auto_retry' => ['attempt' => 2, 'next_at' => time() - 2 * 3600]],
        ]);
        $GLOBALS['__rows'] = [7 => $row];
        $GLOBALS['__sweep_rows'] = [$row];
        $h = new TestableAutoRetryHandler();
        $h->resendOutcome = 'fail';
        $h->sweepStrandedRetries();
        // executeRetry(7, 2) ran: failed again -> attempt 3 scheduled
        expect('next attempt scheduled', count($GLOBALS['__scheduled']) === 1
            && $GLOBALS['__scheduled'][0]['args'] === [7, 3]);
        finish();

    case 'sweep_notifies_stale_row':
        $GLOBALS['__provider'] = new stdClass();
        $row = make_row(7, [
            'retries'    => 1,
            'created_at' => gmdate('Y-m-d H:i:s', time() - 30 * 3600), // > 24h old
            'extra'      => ['auto_retry' => ['attempt' => 2, 'next_at' => time() - 20 * 3600]],
        ]);
        $GLOBALS['__rows'] = [7 => $row];
        $GLOBALS['__sweep_rows'] = [$row];
        (new TestableAutoRetryHandler())->sweepStrandedRetries();
        expect('no retry scheduled', count($GLOBALS['__scheduled']) === 0);
        expect('stamp exhausted', !empty($GLOBALS['__rows'][7]['extra']['auto_retry']['exhausted']));
        expect('notification fired', count($GLOBALS['__actions']) === 1
            && $GLOBALS['__actions'][0]['hook'] === 'fluentmail_email_sending_failed_no_fallback');
        finish();

    case 'sweep_ignores_not_overdue_and_exhausted':
        $rowPending = make_row(7, [
            'extra' => ['auto_retry' => ['attempt' => 1, 'next_at' => time() + 300]], // not yet due
        ]);
        $rowExhausted = make_row(8, [
            'extra' => ['auto_retry' => ['attempt' => 3, 'next_at' => time() - 7200, 'exhausted' => true]],
        ]);
        $GLOBALS['__rows'] = [7 => $rowPending, 8 => $rowExhausted];
        $GLOBALS['__sweep_rows'] = [$rowPending, $rowExhausted];
        (new TestableAutoRetryHandler())->sweepStrandedRetries();
        expect('nothing scheduled', count($GLOBALS['__scheduled']) === 0);
        expect('nothing fired', count($GLOBALS['__actions']) === 0);
        finish();
```

- [ ] **Step 2: Run tests to verify the new ones fail**

Run: `php tests/retry/run_tests.php`
Expected: the three new scenarios FAIL (`Call to undefined method ... sweepStrandedRetries()`).

- [ ] **Step 3: Implement**

Add to `AutoRetryHandler`:

```php
    /**
     * Safety net, run from the existing daily scheduled task: rescue retry
     * cycles whose WP-Cron single event was lost, so no email ends up
     * neither retried nor notified.
     */
    public function sweepStrandedRetries()
    {
        if (!self::isEnabled()) {
            return;
        }

        $rows = $this->querySweepCandidates();

        foreach ($rows as $rowObj) {
            $row = $this->getLogRow(is_object($rowObj) ? $rowObj->id : $rowObj['id']);

            if (!$row || $row['status'] !== Logger::STATUS_FAILED) {
                continue;
            }

            $stamp = Arr::get($row, 'extra.auto_retry');

            if (!$stamp || !empty($stamp['exhausted'])) {
                continue;
            }

            $nextAt = intval(Arr::get($stamp, 'next_at', 0));

            if (!$nextAt || (time() - $nextAt) < self::SWEEP_OVERDUE) {
                continue; // Not overdue (or malformed): leave to the scheduled event.
            }

            $createdAt = strtotime($row['created_at'] . ' UTC');

            if ($createdAt && (time() - $createdAt) > self::STALE_AFTER) {
                // Too old to be worth resending; release the notification.
                $this->finishRetryCycle($row);
                continue;
            }

            $this->executeRetry($row['id'], intval(Arr::get($stamp, 'attempt', 1)));
        }
    }

    protected function querySweepCandidates()
    {
        return fluentMailDb()->table(FLUENT_MAIL_DB_PREFIX . 'email_logs')
            ->where('status', Logger::STATUS_FAILED)
            ->where('extra', 'LIKE', '%auto_retry%')
            ->where('updated_at', '>', gmdate('Y-m-d H:i:s', time() - 7 * 86400))
            ->orderBy('id', 'ASC')
            ->limit(20)
            ->get();
    }
```

Note on `created_at`: log rows are written with `current_time('mysql')` (site-local time). `strtotime($row['created_at'] . ' UTC')` treats it as UTC, which can be off by the site's UTC offset (≤ ±14 h) — acceptable slack against a 24 h cutoff and consistent with how `deleteLogsOlderThan` compares dates. Do not over-engineer timezone handling here.

In `app/Hooks/Handlers/SchedulerHandler.php`, change `handleScheduledJobs()` (line 25):

```php
    public function handleScheduledJobs()
    {
        $this->deleteOldEmails();
        $this->sendDailyDigest();

        // Runs last: retry attempts define FLUENTMAIL_LOG_OFF, which would
        // otherwise suppress logging of the digest email above.
        (new AutoRetryHandler())->sweepStrandedRetries();
    }
```

In `app/Hooks/Handlers/ActionsRegistrar.php`, change `registerScheduler()` (line 75):

```php
    protected function registerScheduler()
    {
        (new SchedulerHandler)->register();
        (new AutoRetryHandler)->register();
    }
```

And add the import at the top of `ActionsRegistrar.php` next to the existing ones (line 7):

```php
use FluentMail\App\Hooks\Handlers\AutoRetryHandler;
```

- [ ] **Step 4: Run tests to verify they pass**

Run: `php tests/retry/run_tests.php`
Expected: `All scenarios passed.` (Now 16 scenarios.)

- [ ] **Step 5: PHPStan**

Run: `vendor/bin/phpstan analyse --no-progress`
Expected: no new errors.

- [ ] **Step 6: Commit**

```bash
git add app/Hooks/Handlers/AutoRetryHandler.php app/Hooks/Handlers/SchedulerHandler.php app/Hooks/Handlers/ActionsRegistrar.php tests/retry/run_tests.php
git commit -m "Add daily sweep for stranded retries and wire up AutoRetryHandler"
```

---

### Task 5: Settings default, admin UI toggle, translation strings

**Files:**
- Modify: `app/Services/Mailer/Providers/config.php:277-284` (misc defaults)
- Modify: `resources/admin/Modules/Settings/_GeneralSettings.vue:89-95` (new form item)
- Modify: `app/Services/TransStrings.php` (two new strings)

**Interfaces:**
- Consumes: setting key `auto_retry_failed_emails` read by `AutoRetryHandler::isEnabled()` (Task 1).
- Produces: default `'auto_retry_failed_emails' => 'no'`; UI strings `'Auto-Retry Failed Emails'` and `'__auto_retry_label'`.

- [ ] **Step 1: Add the misc default**

In `app/Services/Mailer/Providers/config.php` the misc block currently reads (line 277):

```php
    'misc'        => [
        'log_emails'              => 'yes',
        'log_saved_interval_days' => '14',
        'disable_fluentcrm_logs'  => 'no',
        'default_connection'      => '',
        'fallback_connection'     => ''
    ]
```

Change to:

```php
    'misc'        => [
        'log_emails'              => 'yes',
        'log_saved_interval_days' => '14',
        'disable_fluentcrm_logs'  => 'no',
        'default_connection'      => '',
        'fallback_connection'     => '',
        'auto_retry_failed_emails' => 'no'
    ]
```

- [ ] **Step 2: Add the checkbox to the settings UI**

In `resources/admin/Modules/Settings/_GeneralSettings.vue`, directly after the "Add Multi-Part Plain Text for HTML Emails (beta)" `</el-form-item>` (line 95), insert:

```html
            <el-form-item :label="$t('Auto-Retry Failed Emails')">
                <el-checkbox
                    v-model="settings.misc.auto_retry_failed_emails"
                    true-label="yes"
                    false-label="no"
                >{{$t('__auto_retry_label')}}</el-checkbox>
            </el-form-item>
```

- [ ] **Step 3: Add translation strings**

In `app/Services/TransStrings.php`, next to the existing `'Fallback Connection' => ...` entry (line 137), add in the same array:

```php
            'Auto-Retry Failed Emails' => __('Auto-Retry Failed Emails', 'fluent-smtp'),
            '__auto_retry_label' => __('Automatically retry failed emails (up to 3 attempts with increasing delays)', 'fluent-smtp'),
```

- [ ] **Step 4: Verify the frontend builds**

Run: `npm install && npx mix --production`
Expected: webpack build succeeds (exit 0). This regenerates files under `assets/` for local testing only.

Then discard the built assets so they are NOT committed:

```bash
git checkout -- assets/ 2>/dev/null; git status --short
```

Expected `git status`: only `config.php`, `_GeneralSettings.vue`, `TransStrings.php` modified.

- [ ] **Step 5: PHPStan + harness regression**

Run: `vendor/bin/phpstan analyse --no-progress && php tests/retry/run_tests.php`
Expected: no new errors; `All scenarios passed.`

- [ ] **Step 6: Commit**

```bash
git add app/Services/Mailer/Providers/config.php resources/admin/Modules/Settings/_GeneralSettings.vue app/Services/TransStrings.php
git commit -m "Add auto-retry settings toggle to general settings"
```

---

### Task 6: End-to-end verification on a real WordPress

**Files:**
- Create: `.wp-env.json` (repo root; local-only, removed before PR prep)

**Interfaces:**
- Consumes: everything from Tasks 1-5.
- Produces: verified behavior evidence for the PR description. Nothing consumed by later tasks.

Requires Docker. If Docker is unavailable in this environment, STOP and report — do not fake this verification.

- [ ] **Step 1: Boot a WP instance with the plugin**

Create `.wp-env.json`:

```json
{
    "plugins": ["."],
    "config": {
        "DISABLE_WP_CRON": true
    }
}
```

Run:

```bash
npx --yes @wordpress/env start
npx wp-env run cli wp plugin activate fluent-smtp
```

Expected: WordPress at `http://localhost:8888`, plugin active.

- [ ] **Step 2: Configure a deliberately failing connection + enable the toggle**

```bash
npx wp-env run cli wp option set fluentmail-settings --format=json '{
  "mappings": {"test@example.com": "conn1"},
  "connections": {"conn1": {"title": "Broken SMTP", "provider_settings": {
      "provider": "smtp", "sender_name": "Test", "sender_email": "test@example.com",
      "force_from_name": "no", "force_from_email": "yes", "return_path": "no",
      "host": "127.0.0.1", "port": "2599", "auth": "no", "auto_tls": "no",
      "autotls": "no", "username": "", "password": "", "key_store": "db",
      "is_active": "yes", "encryption": "none"
  }}},
  "misc": {"is_inactive": "no", "log_emails": "yes", "log_saved_interval_days": "14",
    "disable_fluentcrm_logs": "no", "default_connection": "conn1",
    "fallback_connection": "", "auto_retry_failed_emails": "yes",
    "simulate_emails": "no"}
}'
```

(Port 2599 has no listener → every SMTP send fails fast.)

- [ ] **Step 3: Send an email and verify failure + scheduled retry**

```bash
npx wp-env run cli wp eval 'wp_mail("rcpt@example.com", "retry-e2e", "body");'
npx wp-env run cli wp db query 'SELECT id, status, retries, extra FROM wp_fsmpt_email_logs ORDER BY id DESC LIMIT 1' --skip-column-names
npx wp-env run cli wp cron event list --fields=hook,next_run_relative | grep fluentsmtp_auto_retry_email
npx wp-env run cli wp option get _fsmtp_last_notification_sent
```

Expected: log row with `status=failed`, `extra` containing `auto_retry` stamp with `attempt";i:1`; one `fluentsmtp_auto_retry_email` event ~2 minutes out; the option query errors with "Could not get ... option" (= notification suppressed).

- [ ] **Step 4: Drive attempts 1-3 via cron and verify escalation**

WP-Cron only runs events whose timestamp is due; fast-forward each event instead of waiting, then run it:

```bash
# Repeat this block three times (attempts 1, 2, 3):
npx wp-env run cli wp db query "UPDATE wp_options SET option_value = '' WHERE option_name='_transient_doing_cron'"
npx wp-env run cli wp eval '
  $cron = _get_cron_array();
  foreach ($cron as $ts => $hooks) {
    if (isset($hooks["fluentsmtp_auto_retry_email"])) {
      foreach ($hooks["fluentsmtp_auto_retry_email"] as $key => $ev) {
        wp_unschedule_event($ts, "fluentsmtp_auto_retry_email", $ev["args"]);
        wp_schedule_single_event(time() - 1, "fluentsmtp_auto_retry_email", $ev["args"]);
      }
    }
  }
  echo "rescheduled";'
npx wp-env run cli wp cron event run fluentsmtp_auto_retry_email
npx wp-env run cli wp db query 'SELECT id, status, retries FROM wp_fsmpt_email_logs ORDER BY id DESC LIMIT 1' --skip-column-names
```

Expected after run 1: `retries=1`, still `failed`, a NEW event scheduled (~15 min out). After run 2: `retries=2`, event ~60 min out. After run 3: `retries=3`, NO further event, and:

```bash
npx wp-env run cli wp option get _fsmtp_last_notification_sent
```

Expected: a unix timestamp (the final-failure notification path ran — `maybeSendNotification` sets this option even with no channels configured).

- [ ] **Step 5: Verify recovery path (retry succeeds mid-cycle)**

```bash
npx wp-env run cli wp eval 'wp_mail("rcpt2@example.com", "retry-e2e-2", "body");'   # fails, schedules attempt 1
# Fix the connection: switch provider to the simulator-equivalent "DefaultMail" (PHP mail(), succeeds in wp-env)
npx wp-env run cli wp eval '
  $s = get_option("fluentmail-settings");
  $s["connections"]["conn1"]["provider_settings"]["provider"] = "default";
  update_option("fluentmail-settings", $s);
  echo "switched";'
# Fast-forward + run the pending event (same reschedule block as Step 4)
npx wp-env run cli wp cron event run fluentsmtp_auto_retry_email
npx wp-env run cli wp db query 'SELECT id, status, retries FROM wp_fsmpt_email_logs ORDER BY id DESC LIMIT 1' --skip-column-names
npx wp-env run cli wp cron event list --fields=hook | grep -c fluentsmtp_auto_retry_email || echo "0 pending"
```

Expected: newest row `status=sent`, `retries=1`, `0 pending` retry events.

- [ ] **Step 6: Verify the UI toggle**

```bash
npm install && npx mix --production   # rebuild assets so the checkbox exists locally
```

Open `http://localhost:8888/wp-admin/options-general.php?page=fluent-mail#/settings/general` (admin/password from `npx wp-env` output; default `admin`/`password`). Confirm the "Auto-Retry Failed Emails" checkbox renders, toggles, and persists after save.

- [ ] **Step 7: Teardown and cleanup**

```bash
npx wp-env stop
git checkout -- assets/ 2>/dev/null
rm .wp-env.json
git status --short   # expect: clean (plans/spec already committed)
```

Record the observed outputs of Steps 3-5 in the eventual PR body (Task 7). Nothing to commit in this task.

---

### Task 7: Prepare the clean upstream PR branch + PR body

**Files:**
- Create: branch `pr/auto-retry-failed-emails` (from `master`)
- Create: `docs/superpowers/pr/2026-07-13-auto-retry-pr-body.md` (committed on `feature/auto-retry-failed-emails` only)

**Interfaces:**
- Consumes: implementation commits from Tasks 1-5 (their `app/`, `resources/` file changes only — NOT `tests/`, `docs/`).
- Produces: a pushable branch whose diff vs upstream/master contains exactly the implementation files; a ready PR body. DO NOT push or open the PR in this task — that happens after Jörn's go-ahead.

- [ ] **Step 1: Create the clean branch**

```bash
git checkout master
git pull upstream master --ff-only
git checkout -b pr/auto-retry-failed-emails
git checkout feature/auto-retry-failed-emails -- \
    app/Hooks/Handlers/AutoRetryHandler.php \
    app/Hooks/Handlers/SchedulerHandler.php \
    app/Hooks/Handlers/ActionsRegistrar.php \
    app/Services/Mailer/Providers/config.php \
    app/Services/TransStrings.php \
    resources/admin/Modules/Settings/_GeneralSettings.vue
git commit -m "Add auto-retry for failed emails with exponential backoff

When an email fails to send (including via the fallback connection),
schedule up to 3 automatic retries at increasing delays (2, 15, 60
minutes, filterable via fluentmail_auto_retry_delays) using per-email
WP-Cron single events. Retries reuse the same code path as the manual
Retry button. Failure notifications are held back until the final
attempt has failed, and a sweep on the existing daily task rescues
retry cycles whose cron event was lost. Off by default; enabled via a
single toggle under Settings -> General Settings.

Resolves the recurring pattern behind #265 and #156 where transient
provider errors permanently fail emails that a manual retry delivers."
```

- [ ] **Step 2: Verify the branch diff is exactly the six files**

```bash
git diff master --stat
```

Expected: exactly the 6 files above, nothing from `tests/` or `docs/`.

- [ ] **Step 3: Run the harness against the PR branch code**

```bash
git checkout feature/auto-retry-failed-emails -- tests/retry/   # temporary, for verification only
php tests/retry/run_tests.php
git rm -r --cached tests/ -q 2>/dev/null; rm -rf tests/retry; git checkout -- . 2>/dev/null; git status --short
```

Expected: `All scenarios passed.`, then a clean tree.

- [ ] **Step 4: Write the PR body**

Switch back to the feature branch and create `docs/superpowers/pr/2026-07-13-auto-retry-pr-body.md`:

```bash
git checkout feature/auto-retry-failed-emails
```

Contents (verbatim start; append E2E evidence from Task 6 where marked):

```markdown
## What

Adds an opt-in **auto-retry for failed emails**: when a send fails (including
after the fallback connection was tried), FluentSMTP schedules up to 3
automatic retries at increasing delays (2 min / 15 min / 60 min) using
per-email WP-Cron single events. Failure-channel notifications
(Slack/Telegram/Discord/Pushover) are held back until the final attempt has
failed, so transient blips that self-heal never alert anyone — while the email
log still records every attempt.

Off by default. One checkbox under **Settings → General Settings**:
"Auto-Retry Failed Emails". Developers can tune the schedule via the
`fluentmail_auto_retry_delays` filter.

## Why

Transient failures are a fact of life for every provider: rate limits, brief
outages, network blips, expired OAuth tokens. Today a single failed attempt
fails the email permanently — even though, as #265 and #156 document, clicking
**Retry** moments later almost always delivers. This PR automates exactly that
manual retry.

## How

- New `AutoRetryHandler` hooks the existing
  `fluentmail_email_sending_failed_no_fallback` action (priority 5) and
  schedules `fluentsmtp_auto_retry_email` single events per log row.
- Retries reuse `Logger::resendEmailFromLog($id, 'check_realtime')` — the
  exact code path behind the manual Retry button — so routing, fallback and
  log-status semantics are unchanged.
- Retry state (attempt number, next-due timestamp) is stamped into the log
  row's existing `extra` blob; the existing `retries` column keeps counting
  attempts. **No schema changes, no new endpoints, no new log status.**
- `SchedulerHandler::maybeSendNotification` gets a one-line gate:
  `AutoRetryHandler::willRetry($rowId)` — notifications fire immediately when
  auto-retry is off (unchanged behavior) or once the last attempt failed.
- A sweep on the existing daily task rescues cycles whose single event was
  lost (or, for emails older than 24 h, releases the notification), so no
  email can end up neither retried nor notified.
- Guards: manual-retry races (row re-checked before each attempt), test
  emails excluded, hard cap of 5 total recorded retries, exhausted cycles
  can't be re-entered.

## Relationship to PR #311

#311 pioneered auto-retry (thanks @kennydude!) but has a few structural
issues this PR avoids: an hourly cron that retries at most one email per run,
an unauthenticated `wp_ajax_nopriv` trigger endpoint, a new `autoresend` log
status that leaks into stats/filters, no backoff, and cron/notification
callbacks that error in cron context. This implementation needs no new
endpoints or statuses and retries each email on its own schedule.

## Testing

<!-- Task 6 evidence goes here: failing-connection cycle with retries=1..3,
     notification released only after attempt 3, recovery mid-cycle, UI toggle. -->

Happy to adjust delays/attempts, naming, or UI copy to your preferences.
```

- [ ] **Step 5: Commit the PR body on the feature branch**

```bash
git add docs/superpowers/pr/2026-07-13-auto-retry-pr-body.md
git commit -m "Draft upstream PR body for auto-retry feature"
```

STOP HERE. Pushing `pr/auto-retry-failed-emails` to `origin` and opening the upstream PR happens only after Jörn reviews the branch and the body.

---

## Self-Review (completed at plan-writing time)

- **Spec coverage:** requirements → Tasks 1-5; sweep → Task 4; notification gating → Task 2; settings/UI/strings → Task 5; testing strategy → harness in Tasks 1-4 + E2E Task 6; PR strategy → Task 7. The Outlook fix is a separate plan (`2026-07-13-outlook-token-refresh-fix.md`).
- **Placeholder scan:** all code complete; the single intentional gap is the E2E evidence block in the PR body, marked with an explicit HTML comment and filled by Task 7 Step 4 from Task 6 output.
- **Type consistency:** `willRetry`/`checkWillRetry` static-instance bridge consistent across Tasks 2-3; seams (`getLogRow`, `stampLog`, `runResendAttempt`, `querySweepCandidates`) match `TestableAutoRetryHandler` overrides; hook args `[logId, attempt]` consistent between scheduler, executor, and tests.
