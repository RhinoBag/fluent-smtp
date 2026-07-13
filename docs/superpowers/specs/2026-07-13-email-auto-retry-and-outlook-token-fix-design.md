# Design: Auto-Retry Failed Emails + Outlook Token-Refresh Fix

**Date:** 2026-07-13
**Status:** Approved by Jörn (design review in session); spec pending review
**Upstream context:** [WPManageNinja/fluent-smtp#265](https://github.com/WPManageNinja/fluent-smtp/issues/265) (intermittent "Unauthorized" failures, manual retry always works), superseding the approach of [PR #311](https://github.com/WPManageNinja/fluent-smtp/pull/311).

## Goal

Two independent upstream PRs from the RhinoBag fork:

1. **PR 1 — Feature: Auto-retry failed emails.** Transient failures (provider outages, rate limits, network blips, expired tokens) are inevitable; FluentSMTP should retry failed sends automatically with backoff instead of failing permanently on the first attempt.
2. **PR 2 — Bugfix: Outlook empty-Bearer token handling.** Confirmed defect chain that turns any token-refresh problem into a misleading "Unauthorized" failure. *Gated: Jörn must review and approve a full walkthrough of the bug and the diff before this PR is filed publicly.*

## Requirements (agreed)

- Applies to **all providers** (implemented at the logging/scheduling layer, not per-provider).
- **3 retry attempts** with exponential backoff: **2 min, 15 min, 60 min**, each delay measured from the previous failed attempt (total horizon ≈ 77 min). Delays (and thereby attempt count) are filterable via `fluentmail_auto_retry_delays`; not UI-exposed.
- **UI: single toggle** "Auto-retry failed emails", **off by default**, in Settings → General → Miscellaneous next to the fallback-connection setting.
- **Failure notifications (Slack/Telegram/Discord/Pushover) fire only after the final retry fails.** Retries themselves are silent. The email log still records every attempt.

## PR 1 — Auto-retry feature

### Architecture

One new class `app/Hooks/Handlers/AutoRetryHandler.php`, registered alongside `SchedulerHandler`. It owns the retry decision, scheduling, execution, and the hand-off to notifications. No changes to `BaseHandler`, no new HTTP/AJAX endpoints, no DB schema changes (reuses the existing `retries` column and `extra` blob on `fsmpt_email_logs`).

**Entry point:** the existing `fluentmail_email_sending_failed_no_fallback` action, which already fires in exactly the right two cases: (a) send failed and no fallback connection configured (`SchedulerHandler::maybeHandleFallbackConnection`), (b) send failed and the fallback also failed (`BaseHandler::processResponse`). A fallback success never reaches it.

### Data flow

```
send fails (primary + fallback)
  └─ fluentmail_email_sending_failed_no_fallback ($logId, $handler, $data)
       ├─ AutoRetryHandler::maybeScheduleRetry (priority 5)
       │     if eligible → wp_schedule_single_event(now + 120s,
       │         'fluentsmtp_auto_retry_email', [$logId, 1])
       │     and stamp log row extra['auto_retry'] = {attempt: 1, next_at: ts}
       └─ SchedulerHandler::maybeSendNotification (priority 10)
             first line: if AutoRetryHandler::willRetry($logId) → return (silent)

cron fires fluentsmtp_auto_retry_email ($logId, $attempt)
  └─ AutoRetryHandler::executeRetry
       ├─ row missing / status ≠ 'failed' → stop (sent or manually handled meanwhile)
       ├─ Logger::resendEmailFromLog($logId, 'check_realtime')   ← same code path
       │                                                            as manual Retry
       ├─ now 'sent' → done
       └─ still 'failed':
            ├─ attempt < maxAttempts → stamp {attempt+1, next_at} and schedule next
            └─ attempt = maxAttempts → mark stamp exhausted, then re-fire
                 fluentmail_email_sending_failed_no_fallback; willRetry() is now
                 false ⇒ notification goes out
```

### Eligibility / guards

`maybeScheduleRetry` schedules only when ALL hold:

- misc setting `auto_retry_failed_emails == 'yes'`
- `$logId` is non-empty
- `FLUENTMAIL_EMAIL_TESTING` is not defined (same guard the fallback logic uses)
- the row's `extra['auto_retry']` stamp is absent (prevents re-scheduling when `executeRetry` re-fires the action after the final attempt) and not `exhausted`
- hard cap: the row's `retries` column < 5 (fallback attempts also increment `retries`; this bounds every possible path)

`willRetry($logId)` — the single predicate consulted by the notification suppressor — is deterministic from the row + settings: toggle on AND row exists AND status `failed` AND stamp present AND not exhausted AND attempt ≤ maxAttempts AND `retries` < 5. Both `maybeScheduleRetry` (priority 5, stamps the row) and `maybeSendNotification` (priority 10, reads the stamp) run in the same action invocation; ordering via hook priority makes the suppression reliable without shared in-memory state.

### Retry execution details

- `Logger::resendEmailFromLog($id, 'check_realtime')` is reused verbatim: it rebuilds the email from the log, calls `wp_mail()` (routed via the sender's primary connection, matching manual-Retry semantics), keeps status `failed` on failure / sets `sent` on success, and increments `retries`. It defines `FLUENTMAIL_LOG_OFF` for the request, so a failed retry attempt cannot recursively fire the failure action — no retry loops by construction.
- For the final notification, the original in-memory handler object does not exist in the cron process. `executeRetry` resolves it via `fluentMailGetProvider()` from the log row's `from` address (decode HTML entities first — see PR #311's bug of passing `$this`, a `SchedulerHandler` with no `getSetting()`, causing a fatal in cron). If no provider resolves (connection deleted), fall back to the default connection's handler so notification formatting still works.
- Delays: `apply_filters('fluentmail_auto_retry_delays', [120, 900, 3600])`; `maxAttempts = count($delays)`.

### Daily sweep (safety net)

Rationale: with first-failure notifications suppressed, a lost WP-Cron single event would leave an email neither retried nor ever notified. The existing daily task `SchedulerHandler::handleScheduledJobs()` gets a final step `AutoRetryHandler::sweepStrandedRetries()` — running **after** `sendDailyDigest()` so `FLUENTMAIL_LOG_OFF` (defined during retries) cannot suppress digest logging:

- Query: status `failed`, `updated_at` within the last 7 days (bounds the scan), `extra` containing the `auto_retry` stamp (SQL `LIKE '%auto_retry%'` pre-filter, then parse), stamp not exhausted, `next_at` more than 1 hour overdue. Batch limit 20 per run.
- Row **older than 24 h** (by `created_at`): mark exhausted and fire the notification — retrying a day-old email is pointless.
- Younger rows: run `executeRetry($logId, $attempt)` directly, which continues or finishes the cycle normally.
- Rows without the stamp are invisible to the sweep: enabling the toggle cannot cause notifications/retries for pre-feature failures.

### Edge cases

| Case | Behavior |
|---|---|
| Manual retry/resend while auto-retry pending | `executeRetry` re-checks status; no longer `failed` → stop silently. |
| Duplicate cron events | Args `(logId, attempt)` let WP dedupe identical events; status re-check makes execution idempotent regardless. |
| Test emails | Excluded via `FLUENTMAIL_EMAIL_TESTING`. |
| Email logging disabled by user | Irrelevant — failures are always logged (`shouldBeLogged` returns true on failure), so the pipeline always has its row. |
| Retry succeeds | Row flips to `sent`; stats/digest count it as sent; no notification; `retries` column preserves attempt history. |
| Provider/connection deleted mid-cycle | Retry routes through `wp_mail()` (default connection); notification falls back to default handler. |

### Settings & UI

- `app/Services/Mailer/Providers/config.php`: add `'auto_retry_failed_emails' => 'no'` to the `misc` defaults.
- `resources/admin/Modules/Settings/_GeneralSettings.vue`: checkbox "Auto-retry failed emails (up to 3 attempts with increasing delays)" next to the fallback-connection field.
- `app/Services/TransStrings.php`: add the new string(s).
- Saved via the existing settings endpoint; no new routes.

### Testing & verification

Upstream has no automated test suite; PHPStan is configured at level 0.

1. **Harness tests** (stubbed-WP technique, like `verify_outlook_bug.php`): schedule-on-failure; suppression while budget remains; notification after final attempt; no re-schedule on the re-fired action; sweep selection incl. 24 h cutoff and stamp-absent invisibility. Kept in the fork under `tests/`; **not** part of the upstream PR (results quoted in the PR body instead).
2. **End-to-end** on a local WordPress (wp-env or Docker) with a deliberately failing connection: verify event scheduling, drive attempts via WP-CLI cron, flip the connection to working mid-cycle (expect recovery, no notification), and a full 3-failure cycle (expect one notification at the end).
3. `vendor/bin/phpstan analyse` green; `npm run prod` builds the Vue change.

## PR 2 — Outlook token-refresh fix (gated on Jörn's review)

**Confirmed defect chain** (executed against real plugin classes with stubbed WP HTTP layer; script: `tests/verify_outlook_bug.php` on branch `fix/outlook-token-refresh`):

1. `includes/OAuth2Provider.php:196` — `if(empty(['access_token']))` tests a non-empty array literal: dead validation. Microsoft error responses (400 `invalid_grant`, 429, 5xx) pass through as if they were tokens.
2. `app/Services/Mailer/Providers/Outlook/Handler.php:168-170` — a `WP_Error` from the refresh makes `getAccessToken()` return `false`, swallowing the real error; `sendViaApi()` proceeds anyway.
3. `app/Services/Mailer/Providers/Outlook/API.php:56` — `'Bearer ' . false` sends an empty Bearer to Graph; the 401's HTTP reason phrase "Unauthorized" becomes the logged error — the exact `{"code": 422, "message": "Unauthorized"}` from #265.

Contributing design factor: Outlook tokens (~1 h lifetime) are refreshed only lazily at send time (Gmail has a proactive renewal cron; Outlook does not), so on low-traffic sites nearly every send depends on a synchronous refresh round-trip succeeding.

**Fix (three surgical changes):**

1. `OAuth2Provider::getAccessToken()`: real validation — non-2xx response, `error` key present, or missing `access_token` in the decoded body → throw with Microsoft's `error` + `error_description`. (Also improves connect-time errors via `generateToken`, which shares this path.)
2. `Outlook/Handler.php::getAccessToken()`: return the `WP_Error` instead of `false`; `sendViaApi()` checks and aborts with the real reason ("Token refresh failed: …").
3. `Outlook/API.php::sendMime()`: refuse to send with an empty token; prefer the response-body error message over the HTTP reason phrase when reporting Graph errors.

Explicit non-goal (possible follow-up, noted in PR body): proactive Outlook token renewal cron mirroring `fluentsmtp_renew_gmail_token`.

**Verification:** re-run `tests/verify_outlook_bug.php` scenarios against the fixed code with inverted expectations (A/B: real error surfaced, no Graph call with empty Bearer; C: guard refuses empty token). Plus PHPStan.

## PR strategy

- Dev happens on two fork branches matching the two PRs: `feature/auto-retry-failed-emails` (this spec + retry harness tests) and `fix/outlook-token-refresh` (Outlook fix + its verification script `tests/verify_outlook_bug.php`).
- Each upstream PR is filed from a **clean branch off `upstream/master`** containing only the implementation commits for that PR (cherry-picked; no spec, no tests dir).
- PR 1 references #265 and #156 as motivation and explains the deltas vs PR #311 (backoff, no polling, no `nopriv` endpoint, no new log status, notification semantics preserved-then-improved, fatal bugs avoided).
- PR 2 is drafted and walked through with Jörn **before** anything is pushed publicly.
- No Claude/AI footers in commits or PR bodies.
