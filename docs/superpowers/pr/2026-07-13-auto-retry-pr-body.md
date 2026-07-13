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
  exact code path behind the manual Retry button — so log-status semantics
  match the manual Retry button exactly. Like the manual Retry button, a
  retry attempt is routed via the sender's primary connection — the fallback
  connection is not re-invoked mid-retry (a row only enters the retry cycle
  after primary and fallback have both failed).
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

## Known limitations

- Retry attempts reuse the existing resend path, which defines the
  `FLUENTMAIL_LOG_OFF` constant for the remainder of the PHP process — exactly
  as the manual Retry button does in its admin-ajax request. In a WP-Cron
  spawn this means an unrelated email sent later in that same spawn is not
  logged. Threading this through `resendEmailFromLog()` as a parameter instead
  of a constant would remove the limitation; I kept this PR surgical, but I'm
  happy to include that change here or as a follow-up.
- Disabling the toggle mid-cycle stops pending retries; since the
  first-failure notification was held back, that email's failure is then
  visible only in the email log. Re-enabling within 7 days lets the daily
  sweep resume stranded cycles.
- With the feature enabled, `fluentmail_email_sending_failed_no_fallback`
  fires both at the original failure (as today) and once more when the retry
  cycle exhausts, so third-party listeners of that action see a second
  invocation per exhausted email.

## Relationship to PR #311

#311 pioneered auto-retry (thanks @kennydude!) but has a few structural
issues this PR avoids: an hourly cron that retries at most one email per run,
an unauthenticated `wp_ajax_nopriv` trigger endpoint, a new `autoresend` log
status that leaks into stats/filters, no backoff, and cron/notification
callbacks that error in cron context. This implementation needs no new
endpoints or statuses and retries each email on its own schedule.

## Testing

Verified end-to-end against a real WordPress install (wp-env), driving an
actual failing SMTP connection through the full retry cycle:

- **Failed send schedules the first retry, no notification yet.** A send
  against a broken connection lands in the log as `failed`, stamps
  `auto_retry` attempt 1 into the row's `extra` data, and schedules exactly
  one `fluentsmtp_auto_retry_email` cron event ~2 minutes out. No failure
  notification is recorded at this point.
- **Escalation across attempts 1 → 2 → 3.** Driving the pending cron event
  three times in a row against the still-broken connection increments
  `retries` 1 → 2 → 3, with each subsequent event scheduled further out
  (~2 min → ~15 min → ~60 min, matching the configured backoff). After the
  third attempt, no further retry event is scheduled and the failure
  notification is released — visible as the `_fsmtp_last_notification_sent`
  option being set for the first time.
- **Recovery mid-cycle.** With a fresh failing send scheduled for retry,
  fixing the underlying connection and letting the pending cron event fire
  flips the log row straight to `sent` (`retries=1`) with zero pending
  `fluentsmtp_auto_retry_email` events left — the cycle stops cleanly on
  success and no notification ever fires.
- **UI toggle.** The "Auto-Retry Failed Emails" checkbox renders under
  Settings → General Settings, toggles in both directions, and both states
  persist to the `fluentmail-settings` option across a page reload.

Additionally, a standalone 22-scenario test suite covering scheduling,
notification gating, retry execution (success/failure/exhaustion/race),
address extraction, and the sweep logic passes against the exact code in this
PR. The suite is not part of this PR's diff (this repo has no test
infrastructure to hook into); it lives on our fork if you want to run it
against this branch locally:
https://github.com/RhinoBag/fluent-smtp/tree/feature/auto-retry-failed-emails/tests/retry
— checkout, then `php tests/retry/run_tests.php` (plain PHP CLI, no
WordPress or database needed).

<details>
<summary>Trimmed evidence from the end-to-end run</summary>

Failed send → log row + scheduled retry, no notification yet:

```
$ wp db query 'SELECT id, status, retries, extra FROM wp_fsmpt_email_logs ORDER BY id DESC LIMIT 1'
1  failed  0  a:2:{s:8:"provider";s:4:"smtp";s:10:"auto_retry";a:2:{s:7:"attempt";i:1;s:7:"next_at";i:1783971021;}}

$ wp cron event list --fields=hook,next_run_relative | grep fluentsmtp_auto_retry_email
fluentsmtp_auto_retry_email  1 minute 52 seconds

$ wp option get _fsmtp_last_notification_sent
Error: Could not get '_fsmtp_last_notification_sent' option. Does it exist?
```

Attempts 1 → 2 → 3, backoff escalating, notification released only at the end:

```
# attempt 1
$ wp cron event run fluentsmtp_auto_retry_email
$ wp db query 'SELECT id, status, retries FROM wp_fsmpt_email_logs ORDER BY id DESC LIMIT 1'
1  failed  1
$ wp cron event list --fields=hook,next_run_relative
fluentsmtp_auto_retry_email  14 minutes 57 seconds

# attempt 2
$ wp cron event run fluentsmtp_auto_retry_email
$ wp db query 'SELECT id, status, retries FROM wp_fsmpt_email_logs ORDER BY id DESC LIMIT 1'
1  failed  2
$ wp cron event list --fields=hook,next_run_relative
fluentsmtp_auto_retry_email  59 minutes 57 seconds

# attempt 3
$ wp cron event run fluentsmtp_auto_retry_email
$ wp db query 'SELECT id, status, retries FROM wp_fsmpt_email_logs ORDER BY id DESC LIMIT 1'
1  failed  3
$ wp cron event list --fields=hook,next_run_relative
(no fluentsmtp_auto_retry_email row present)
$ wp option get _fsmtp_last_notification_sent
1783970953
```

Recovery mid-cycle — connection fixed before the pending retry fires:

```
$ wp cron event run fluentsmtp_auto_retry_email
$ wp db query 'SELECT id, status, retries FROM wp_fsmpt_email_logs ORDER BY id DESC LIMIT 1'
3  sent  1
$ wp cron event list --fields=hook | grep -c fluentsmtp_auto_retry_email || echo "0 pending"
0
0 pending
```

Test suite run against this PR's code:

```
$ php tests/retry/run_tests.php
...
All scenarios passed.
```

</details>

Happy to adjust delays/attempts, naming, or UI copy to your preferences.
