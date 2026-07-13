# Outlook token-refresh fix — reviewer walkthrough

**Branch:** `fix/outlook-token-refresh` (implementation HEAD `0a0f8be7`)
**Upstream issue:** [WPManageNinja/fluent-smtp#265](https://github.com/WPManageNinja/fluent-smtp/issues/265)

This document walks through the bug end-to-end: the symptom users report, the
exact three lines of code that produce it, why "just click Retry" makes it
look intermittent, the fix, and the evidence that the fix closes the gap
without changing behavior for anyone whose connection is healthy.

---

## 1. The symptom (issue #265)

Reporters connect FluentSMTP to Microsoft 365 / Azure. The connection tests
fine at setup. Then, after the site sits idle for a while, an outbound email
fails. The email log shows:

```json
{
  "code": 422,
  "message": "Unauthorized",
  "errors": [
    "Unauthorized"
  ]
}
```

Clicking **Retry** on the failed email always delivers it, no configuration
changes needed. Several independent reporters (`jkarelbroer`, `alexfernandez05`,
`Nathan-ISA-Solutions`, `thunzone`, opened 2024-12-25, still active as of
2026-01) confirm the same pattern, and one reporter notes it happens across
*different tenants* and that it's *"very intermittent, most of the time it
works."* One report adds a second detail that turns out to matter: **the
"failed send" Slack/email alert sometimes didn't fire either**, even though a
send had in fact failed.

Nothing in `"Unauthorized"` explains *why* — it reads like a credentials
problem, but reconnecting doesn't help, and the same credentials work fine
seconds later on retry. That mismatch is the thread worth pulling.

---

## 2. The defect chain

The root cause is not one bug but three, each individually silent, that only
add up to a failure when they fire in sequence. All three live in the Outlook
token-refresh path, which every send depends on (see §3 for why refresh
happens on nearly every send).

### Defect 1 — a dead validation check (`includes/OAuth2Provider.php:196`)

```php
if(empty(['access_token'])) {
    throw new \Exception(
        'Invalid response received from Authorization Server.'
    );
}

return \json_decode($responseBody, true);
```

`empty(['access_token'])` checks whether the **literal array `['access_token']`**
is empty — it is a one-element array, so `empty()` on it is always `false`.
This line does not look at the actual token response at all. It's a
copy-paste-shaped bug: someone meant to check
`empty($tokens['access_token'])` and instead wrote a tautology.

Effect: when Microsoft's token endpoint returns an error body — for example
HTTP 400 with `{"error":"invalid_grant","error_description":"..."}` — this
function does **not** throw. It falls through and returns
`json_decode($responseBody, true)`, i.e. an array that has no `access_token`
key, as if it were a normal, successful response.

### Defect 2 — a refresh failure silently becomes "no token" (`app/Services/Mailer/Providers/Outlook/Handler.php:169`)

```php
$tokens = $fluentAPi->sendTokenRequest('refresh_token', [
    'refresh_token' => $config['refresh_token']
]);

if(is_wp_error($tokens)) {
    return false;
}

$this->saveNewTokens($config, $tokens);

$accessToken =  $tokens['access_token'];
```

This is `Handler::getAccessToken()`, called at send time whenever the cached
token is expired or about to expire. Two ways this returns nothing usable:

- If the refresh HTTP call itself fails (network hiccup, timeout — a genuine
  `WP_Error`), the branch above discards the *real* error entirely and
  returns `false`.
- If Defect 1 already let a malformed Azure response through as a plain
  array, `$tokens['access_token']` doesn't exist, so `$accessToken` ends up
  `null` (with a PHP warning), silently.

Either way, the caller (`sendViaApi()`) gets a token value that isn't a real
access token, and has no way to tell that a refresh failure happened — the
distinguishing error information is already gone.

### Defect 3 — the empty token is sent anyway, and the wrong error string wins (`app/Services/Mailer/Providers/Outlook/API.php:56` and `:69`)

```php
$response = wp_remote_request('https://graph.microsoft.com/v1.0/me/sendMail', [
    'method'  => 'POST',
    'headers' => [
        'Authorization' => 'Bearer ' . $accessToken,   // line 56
        'Content-Type'  => 'text/plain'
    ],
    'body'    => $mime
]);
```

There is no guard before this call. Whatever `$accessToken` is — `false`,
`null`, empty string — PHP string-concatenates it into `'Bearer '` (an empty
bearer token, trailing space) and the request goes out to Microsoft Graph
regardless. Microsoft correctly rejects an empty bearer token with HTTP 401.

Then the error-message extraction compounds it:

```php
if ($responseCode >= 300) {
    $error = Arr::get($response, 'response.message');   // line 69 — HTTP reason phrase, checked FIRST

    if (!$error) {
        $responseBody = json_decode(wp_remote_retrieve_body($response), true);

        $error = Arr::get($responseBody, 'error.message');   // Graph's actual message — checked SECOND
        ...
    }

    return new \WP_Error($responseCode, $error);
}
```

`response.message` is the **generic HTTP reason phrase** (`"Unauthorized"`
for any 401), and it is always populated by WordPress's HTTP layer whenever
the request completes — so this branch always wins over Microsoft Graph's
actual, more informative error body (e.g. `"Access token is empty."` or
similar). The specific reason gets thrown away in favor of a generic string
that gives no hint the problem was an empty token.

### How this becomes exactly `{"code": 422, "message": "Unauthorized"}`

One more hop closes the loop. `Handler::sendViaApi()` (unfixed) does:

```php
$result = $api->sendMime($mime, $accessToken);

if(is_wp_error($result)) {
    $errorMessage = $result->get_error_message();
    return new \WP_Error(422, $errorMessage, []);
}
```

It takes whatever `WP_Error` `sendMime()` returned (real HTTP code 401,
message `"Unauthorized"` from Defect 3) and **re-wraps it with a hardcoded
code `422`**, keeping only the message string. That `WP_Error(422, "Unauthorized")`
is exactly what gets logged and is exactly what issue #265 shows. The code
and message of the reported log line are each accounted for by a specific
line of code.

---

## 3. Why Retry always works

Each send that needs a refresh calls `Handler::getAccessToken()` fresh — it
doesn't cache or remember the previous failure. If the first refresh attempt
hit a transient network hiccup (Defect 2's `WP_Error` branch), or Azure had a
momentary hiccup on the token endpoint, the very next attempt (clicking
Retry) runs the *entire* refresh round-trip again from a clean state, and
under normal conditions it just succeeds. Nothing about the retry is special
— it's simply a second independent roll of the dice against a synchronous
network call, and the odds favor success. That's what makes the failures
look "intermittent" rather than "broken": the underlying defect is
deterministic (a bad state always produces a bad send), but *entering* that
bad state depends on a transient hiccup in the refresh call, which is rare
per-attempt but not rare over the lifetime of a site.

This is also where the low-traffic detail from the issue matters. Outlook
access tokens last about an hour and are refreshed **lazily, only at send
time** — there is no proactive renewal for Outlook, unlike Gmail, which has
a dedicated cron (`fluentsmtp_renew_gmail_token`, scheduled in
`app/Services/Mailer/Providers/Gmail/Handler.php` and handled in
`app/Hooks/Handlers/SchedulerHandler.php`) that renews the token ahead of
expiry in the background. For Outlook, on a low-traffic site that sends an
email every few hours, the cached token has *almost always* expired by the
time the next email goes out, so nearly every send depends on a synchronous
refresh round-trip completing cleanly. Any transient hiccup in that
round-trip — a slow DNS lookup, a dropped connection, a momentary 5xx from
Azure — becomes a failed send with a misleading "Unauthorized," on a
connection that is otherwise completely valid. High-traffic sites are less
exposed only because their tokens are more often still fresh from a *very*
recent send.

(The "failure alerts didn't fire" report is consistent with this too — a
failure with an uninformative synthetic error code can slip past code paths
that key off of specific error shapes, though this walkthrough does not
trace that separately; it's not part of the fix below.)

---

## 4. The fix

Three small, independent guards, one per defect. Full diff:
`git diff master -- includes/OAuth2Provider.php app/Services/Mailer/Providers/Outlook/`

### 4a. `includes/OAuth2Provider.php` — make the validation check real

```diff
         $responseBody = wp_remote_retrieve_body($response);
+        $responseCode = wp_remote_retrieve_response_code($response);

-        if (false === is_array($response)) {
+        $tokens = \json_decode($responseBody, true);
+
+        if (!is_array($tokens)) {
             throw new \Exception(
                 'Invalid response received from Authorization Server. Expected JSON.'
             );
         }

-        if(empty(['access_token'])) {
+        if (!empty($tokens['error'])) {
+            $errorMessage = $tokens['error'];
+            if (!empty($tokens['error_description'])) {
+                $errorMessage .= ': ' . $tokens['error_description'];
+            }
+            throw new \Exception(wp_kses_post($errorMessage)); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
+        }
+
+        if ($responseCode >= 300 || empty($tokens['access_token'])) {
             throw new \Exception(
-                'Invalid response received from Authorization Server.'
+                'Authorization Server returned HTTP ' . intval($responseCode) . ' without an access token.'
             );
         }

-        return \json_decode($responseBody, true);
+        return $tokens;
     }
```

**Behavior change:** a token-endpoint error response (e.g. Azure's
`invalid_grant`) now throws a real exception carrying Azure's own
`error`/`error_description`, instead of silently passing through as a fake
"successful" response with no access token.

### 4b. `app/Services/Mailer/Providers/Outlook/Handler.php` — propagate refresh failures instead of swallowing them

```diff
         $accessToken = $this->getAccessToken($data);

+        if (is_wp_error($accessToken)) {
+            return new \WP_Error(422, __('Failed to refresh the Outlook access token: ', 'fluent-smtp') . $accessToken->get_error_message(), []);
+        }
+
         $api = (new API($data['client_id'], $data['client_secret']));

         $result = $api->sendMime($mime, $accessToken);
```
```diff
-            if(is_wp_error($tokens)) {
-                return false;
+            if (is_wp_error($tokens)) {
+                return $tokens;
             }
```

**Behavior change:** `getAccessToken()` now returns the real `WP_Error` from
a failed refresh (instead of `false`), and the caller checks for that error
before attempting to send — so a refresh failure now produces a log entry
that says *"Failed to refresh the Outlook access token: <real reason>"*
instead of an empty token silently reaching the send call.

### 4c. `app/Services/Mailer/Providers/Outlook/API.php` — refuse to send with no token, and prefer the real error body

```diff
     public function sendMime($mime, $accessToken)
     {
+        if (empty($accessToken) || is_wp_error($accessToken) || !is_string($accessToken)) {
+            return new \WP_Error(401, __('Outlook API Error: No valid access token available. Please re-authenticate the connection.', 'fluent-smtp'));
+        }
+
         $response = wp_remote_request('https://graph.microsoft.com/v1.0/me/sendMail', [
```
```diff
         if ($responseCode >= 300) {
-            $error = Arr::get($response, 'response.message');
+            $responseBody = json_decode(wp_remote_retrieve_body($response), true);
+
+            $error = Arr::get($responseBody, 'error.message');

             if (!$error) {
-                $responseBody = json_decode(wp_remote_retrieve_body($response), true);
-
-                $error = Arr::get($responseBody, 'error.message');
-                if (!$error) {
-                    $error = __('Something with wrong with Outlook API. Please check your API Settings', 'fluent-smtp');
-                }
+                $error = Arr::get($response, 'response.message');
+            }
+
+            if (!$error) {
+                $error = __('Something went wrong with the Outlook API. Please check your API Settings', 'fluent-smtp');
             }

             return new \WP_Error($responseCode, $error);
```

**Behavior change:** an empty/invalid token is now rejected before any HTTP
request is made (no more "Bearer " requests reaching Microsoft), and when
Graph does return an error, its own `error.message` body is now preferred
over the generic HTTP reason phrase — so a real 401 from Graph will surface
Microsoft's actual explanation instead of the word "Unauthorized" with no
further context.

---

## 5. Evidence

### 5a. Fixed-behavior verification (current branch, current code)

```
$ php tests/verify_outlook_fix.php
[PASS] A: refresh failure returns WP_Error (not false)
[PASS] A: real cURL error is preserved
[PASS] B: HTTP 400 invalid_grant throws
[PASS] B: exception carries error code and description
[PASS] B: Handler returns WP_Error with descriptive message
[PASS] B2: healthy refresh unchanged
[PASS] C: sendMime(boolean) refuses without crashing
[PASS] C: sendMime(string) refuses without crashing
[PASS] C: sendMime(NULL) refuses without crashing
[PASS] C: sendMime(object) refuses without crashing
[PASS] C: no HTTP request left the process
[PASS] D: body message surfaces instead of reason phrase

All fixed-behavior checks passed.
$ echo $?
0
```

12/12 checks pass. Each check maps directly to a defect above: A/B exercise
Defects 1–2 (refresh failure and malformed-response handling), C exercises
Defect 3's missing guard (four different "empty token" shapes, all now
refused before any HTTP request leaves the process), D exercises the
reason-phrase-vs-body-message ordering, and **B2 is a regression check**
confirming a healthy refresh (HTTP 200, well-formed token) is completely
unaffected by any of these changes.

### 5b. Defect-demonstration script (retired, kept in git history)

Before the fix, a companion script proved the bug was real by running the
*actual* plugin classes (not a rewritten simulation) against stubbed
WordPress functions and observing the defect fire. It's no longer in the
working tree (superseded by `tests/verify_outlook_fix.php` once the fix
landed) but is retrievable from history:

```
git show 2a6a397d:tests/verify_outlook_bug.php
```

Its final summary, against the pre-fix code, read:

```
[PASS] A: refresh WP_Error  => getAccessToken() returns false (real error swallowed)
[PASS] B: HTTP 400 invalid_grant => NO exception thrown (dead empty([...]) check)
[PASS] B: returned array has no access_token key
[PASS] B: Handler::getAccessToken() returns null/empty token instead of an error
[PASS] C: request went to Graph sendMail with header "Bearer " + EMPTY token
[PASS] C: user-facing error is the HTTP reason phrase "Unauthorized" (matches issue #265)

All scenarios reproduced the defect.
```

In other words: before the fix, every one of the mechanisms described in §2
was independently demonstrated against the real code, including the
"Bearer " + empty-token request actually reaching the mocked Graph endpoint,
and the resulting user-facing message matching the issue's `"Unauthorized"`
verbatim.

---

## 6. Risk assessment

- **Success path is unchanged.** `verify_outlook_fix.php` check **B2**
  specifically asserts that a healthy token refresh (HTTP 200, well-formed
  `access_token`) produces the identical result before and after the fix —
  none of the three changes alter behavior when Microsoft's token endpoint
  and Graph API behave normally. All of the new logic in each diff only
  activates on paths that previously produced silent or misleading failures.

- **`getConnectionInfo()` is tolerant of the widened `WP_Error` return.**
  `Handler::getAccessToken()` now returns a `WP_Error` in more cases (fix
  4b). `getConnectionInfo()` (in the same `Handler` class) calls
  `$this->getAccessToken($connection);` purely for its side effect — to
  trigger a refresh-and-save if the cached token is stale — and never reads
  or type-checks the return value. Widening that return type from
  `string|false` to `string|WP_Error` is therefore a no-op for this caller;
  it doesn't crash, misbehave, or need a matching change.

- **`OAuth2Provider` has exactly one consumer.** Confirmed with
  `grep -rn "OAuth2Provider" app/ includes/ --include="*.php" | grep -v "^includes/OAuth2Provider.php"`,
  which returns only the two call sites in
  `app/Services/Mailer/Providers/Outlook/API.php` (`getAuthUrl()` and
  `sendTokenRequest()`). The tightened validation in fix 4a — now throwing on
  error responses and non-2xx/missing-token responses — cannot affect Gmail,
  SES, SendGrid, or any other provider; none of them touch this class.

- **Connect-time errors now surface instead of silently corrupting saved
  state.** `API::generateToken()` (called from `Handler::setSettings()`'s
  validation path, around the initial "paste your auth code" connect flow)
  routes through the same `OAuth2Provider::getAccessToken()` that fix 4a
  repairs. Previously, if a user pasted an invalid/expired auth code, the
  dead check meant no exception was thrown — the connect flow would proceed
  to save `$tokens['access_token']` (undefined/null) into the connection
  record, i.e. it would silently accept a broken connection with a
  confusing failure deferred to the first real send. Now, an invalid
  auth-code exchange throws immediately with Azure's real `error`/
  `error_description`, and the existing UI wiring
  (`$errors['auth_token']['required'] = $tokens->get_error_message();`)
  surfaces it as a form validation error at connect time — before any bad
  state is ever saved. This is a strict improvement in error visibility, not
  a new failure mode: it converts "silently save broken credentials, fail
  later with 'Unauthorized'" into "reject bad credentials immediately with
  a real reason."

No behavior change was found for any currently-working configuration. All
three fixes are additive guards or corrected validation logic on paths that
were previously either dead (4a) or under-guarded (4b, 4c).

---

## 7. Draft PR body

Title: **Fix Outlook sending with empty Bearer token after failed refresh (#265)**

> Fixes #265.
>
> ## The bug
>
> Outlook/Microsoft 365 connections intermittently fail to send with a
> logged error of `{"code": 422, "message": "Unauthorized"}`, and a manual
> Retry always succeeds. This is caused by three separate issues in the
> token-refresh path that only produce a visible failure when they line up:
>
> 1. `OAuth2Provider::getAccessToken()` has a dead validation check —
>    `empty(['access_token'])` checks a literal array, not the actual
>    response, so it's always `false` and never throws. An error response
>    from Microsoft's token endpoint (e.g. `invalid_grant`) is silently
>    treated as a successful response with no `access_token` key.
> 2. `Outlook\Handler::getAccessToken()` discards the real error when a
>    refresh HTTP call itself fails, returning bare `false` instead of the
>    underlying `WP_Error`.
> 3. `Outlook\API::sendMime()` has no guard against an empty/invalid token —
>    it sends `Authorization: Bearer ` (empty) to Microsoft Graph regardless,
>    and its error-message extraction checks the generic HTTP reason phrase
>    (`"Unauthorized"`) before Microsoft's actual error body, so the real
>    reason is always discarded in favor of a generic one.
>
> Because Outlook tokens are refreshed lazily at send time (there's no
> proactive renewal cron, unlike the Gmail provider), low-traffic sites hit
> the refresh path on nearly every send — so any transient hiccup in that
> refresh round-trip becomes a failed send with a misleading
> "Unauthorized." Retrying always works because the next send just runs the
> refresh again from a clean state.
>
> ## The fix
>
> - Make the token-response validation real: throw with Microsoft's actual
>   `error`/`error_description` on a bad token response, instead of a dead
>   check that never fires.
> - Propagate refresh failures as `WP_Error` instead of swallowing them into
>   `false`, and check for that error before attempting to send.
> - Refuse to send with an empty/invalid access token (before any HTTP
>   request goes out), and prefer Microsoft Graph's own error body over the
>   generic HTTP reason phrase when reporting a send failure.
>
> ## Verification
>
> A small standalone script exercises the real `OAuth2Provider`, `Handler`,
> and `API` classes against stubbed WordPress functions, covering: a failed
> refresh request, a malformed/error token response, an empty/invalid token
> reaching `sendMime()`, a regression check that a healthy refresh is
> unaffected, and the error-message precedence. The script lives on our
> fork (it is not part of this PR's diff, since this repo has no test
> infrastructure to hook into):
> https://github.com/RhinoBag/fluent-smtp/blob/fix/outlook-token-refresh/tests/verify_outlook_fix.php
> — checkout that branch, then `php tests/verify_outlook_fix.php` (plain
> PHP CLI, no WordPress or database needed).
>
> <details>
> <summary>php tests/verify_outlook_fix.php — 12/12 PASS</summary>
>
> ```
> [PASS] A: refresh failure returns WP_Error (not false)
> [PASS] A: real cURL error is preserved
> [PASS] B: HTTP 400 invalid_grant throws
> [PASS] B: exception carries error code and description
> [PASS] B: Handler returns WP_Error with descriptive message
> [PASS] B2: healthy refresh unchanged
> [PASS] C: sendMime(boolean) refuses without crashing
> [PASS] C: sendMime(string) refuses without crashing
> [PASS] C: sendMime(NULL) refuses without crashing
> [PASS] C: sendMime(object) refuses without crashing
> [PASS] C: no HTTP request left the process
> [PASS] D: body message surfaces instead of reason phrase
>
> All fixed-behavior checks passed.
> ```
> </details>
>
> `OAuth2Provider` is only used by the Outlook provider (verified by grep),
> so this doesn't touch Gmail, SES, SendGrid, or any other integration.
>
> For any connection that's currently healthy, nothing changes — the fix
> only changes what happens on paths that were previously silent or
> misleading failures: refresh errors now log the real reason, invalid
> auth codes are rejected at connect time instead of being saved and
> failing later, and send failures report Microsoft's actual error message
> instead of a generic "Unauthorized."
>
> Deliberately out of scope (possible follow-up if you're interested):
> proactive Outlook token renewal on a cron, mirroring the existing
> `fluentsmtp_renew_gmail_token` pattern, so the refresh happens off the
> send path in the first place.
