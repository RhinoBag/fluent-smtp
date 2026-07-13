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
    'will_retry_true_when_cycle_pending',
    'will_retry_false_when_exhausted',
    'will_retry_false_when_sent',
    'will_retry_false_when_toggle_off',
    'will_retry_false_without_stamp',
    'will_retry_false_at_hard_cap',
    'will_retry_boundary_on_attempt_count',
    'scheduler_gate_suppresses_notification',
    'execute_retry_success_stops_cycle',
    'execute_retry_failure_schedules_next',
    'execute_retry_final_failure_notifies',
    'execute_retry_skips_resolved_row',
    'extract_email_address_variants',
    'sweep_retries_overdue_young_row',
    'sweep_notifies_stale_row',
    'sweep_ignores_not_overdue_and_exhausted',
    'sweep_skips_row_with_pending_event',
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

    case 'will_retry_false_at_hard_cap':
        $GLOBALS['__rows'] = [7 => make_row(7, [
            'retries' => 5,
            'extra'   => ['auto_retry' => ['attempt' => 1, 'next_at' => time() + 60]],
        ])];
        expect('willRetry false at retries hard cap', TestableAutoRetryHandler::willRetry(7) === false);
        finish();

    case 'will_retry_boundary_on_attempt_count':
        $GLOBALS['__rows'] = [7 => make_row(7, [
            'extra' => ['auto_retry' => ['attempt' => 3, 'next_at' => time() + 60]],
        ])];
        expect('willRetry true at last attempt (3 of 3)', TestableAutoRetryHandler::willRetry(7) === true);
        $GLOBALS['__rows'][7]['extra']['auto_retry']['attempt'] = 4;
        expect('willRetry false beyond attempt budget', TestableAutoRetryHandler::willRetry(7) === false);
        finish();

    case 'scheduler_gate_suppresses_notification':
        // Integration: the REAL AutoRetryHandler::willRetry chain (via FakeDb)
        // must make SchedulerHandler::maybeSendNotification bail silently.
        $GLOBALS['__rows'] = [7 => make_row(7, [
            'extra' => ['auto_retry' => ['attempt' => 1, 'next_at' => time() + 60]],
        ])];
        $scheduler = new \FluentMail\App\Hooks\Handlers\SchedulerHandler();
        $result = $scheduler->maybeSendNotification(7, null, []);
        expect('gate returns false', $result === false);
        expect('notification timestamp not recorded', !isset($GLOBALS['__options']['_fsmtp_last_notification_sent']));
        finish();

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

    case 'sweep_skips_row_with_pending_event':
        $row = make_row(7, [
            'retries'    => 1,
            'created_at' => gmdate('Y-m-d H:i:s', time() - 3 * 3600),
            'extra'      => ['auto_retry' => ['attempt' => 2, 'next_at' => time() - 2 * 3600]],
        ]);
        $GLOBALS['__rows'] = [7 => $row];
        $GLOBALS['__sweep_rows'] = [$row];
        // The original event still sits in the cron queue; WP-Cron is merely behind.
        $GLOBALS['__scheduled'][] = ['ts' => time() - 2 * 3600, 'hook' => 'fluentsmtp_auto_retry_email', 'args' => [7, 2]];
        $h = new TestableAutoRetryHandler();
        $h->resendOutcome = 'fail';
        $h->sweepStrandedRetries();
        expect('no additional event scheduled', count($GLOBALS['__scheduled']) === 1);
        expect('no action fired', count($GLOBALS['__actions']) === 0);
        finish();

    default:
        fwrite(STDERR, "Unknown scenario: {$scenario}\n");
        exit(1);
}
