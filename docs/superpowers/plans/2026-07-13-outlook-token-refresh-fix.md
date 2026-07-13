# Outlook Token-Refresh Fix Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Stop the Outlook provider from sending Microsoft Graph requests with an empty Bearer token when the OAuth token refresh fails, and surface the real refresh error instead of the misleading "Unauthorized" (upstream issue #265).

**Architecture:** Three surgical changes along the confirmed defect chain: real response validation in `OAuth2Provider::getAccessToken()`, error propagation (instead of `return false`) in `Outlook\Handler::getAccessToken()` + a check in `sendViaApi()`, and an empty-token guard + better error extraction in `Outlook\API::sendMime()`. Verified by an executable harness (`tests/verify_outlook_bug.php` documents the defect; a new `tests/verify_outlook_fix.php` asserts the fixed behavior).

**Tech Stack:** WordPress plugin PHP, stubbed-WP standalone test scripts, PHPStan level 0.

**Spec:** `docs/superpowers/specs/2026-07-13-email-auto-retry-and-outlook-token-fix-design.md` (on branch `feature/auto-retry-failed-emails`), section "PR 2".

## Global Constraints

- Work on branch `fix/outlook-token-refresh` (branched from `master` = upstream master; already contains `tests/verify_outlook_bug.php`).
- NO behavior change for the success path: a healthy refresh must return the same token array shape as before.
- `OAuth2Provider` is used only by the Outlook provider (`app/Services/Mailer/Providers/Outlook/API.php` — both `generateToken` and `sendTokenRequest` funnel through `getAccessToken`); no other callers exist. Verify with `grep -rn "OAuth2Provider" app/ includes/` before starting — if new callers appeared upstream, STOP and reassess.
- NO commit message footers mentioning Claude/AI.
- **This PR is NOT pushed or filed publicly until Jörn has reviewed the walkthrough (Task 4).**
- `vendor/bin/phpstan analyse --no-progress` must stay green after every task.
- PHP 7.1+ compatible code, WordPress style, match surrounding conventions.

---

### Task 1: Failing verification harness for the FIXED behavior

**Files:**
- Create: `tests/verify_outlook_fix.php`

**Interfaces:**
- Consumes: real plugin classes `FluentMail\App\Services\Mailer\Providers\Outlook\API`, `...\Outlook\Handler`, `FluentMail\Includes\OAuth2Provider`; stub pattern from `tests/verify_outlook_bug.php`.
- Produces: executable spec of the fix — exits 0 only when all fixed-behavior assertions hold. Tasks 2-3 make it pass.

- [ ] **Step 1: Write the failing verification script**

Create `tests/verify_outlook_fix.php`:

```php
<?php
/**
 * Executable spec for the Outlook token-refresh fix (upstream issue #265).
 * Runs the REAL plugin classes with stubbed WordPress functions and asserts
 * the FIXED behavior. Counterpart to verify_outlook_bug.php, which documents
 * the original defect.
 *
 *   A: refresh request fails (WP_Error/timeout)
 *      -> Handler::getAccessToken() returns the WP_Error (not false)
 *   B: token endpoint answers HTTP 400 invalid_grant
 *      -> OAuth2Provider::getAccessToken() throws with Microsoft's
 *         error + error_description
 *   C: API::sendMime() with an empty/invalid token
 *      -> returns WP_Error immediately, NO request reaches Graph
 *   D: Graph error responses surface the response-body message,
 *      not the bare HTTP reason phrase
 */

error_reporting(E_ALL & ~E_DEPRECATED);

$PLUGIN = dirname(__DIR__);

// ---- Minimal WP stubs -------------------------------------------------------

$GLOBALS['__http_log'] = [];
$GLOBALS['__http_mock'] = null;

class WP_Error {
    private $code; private $message; private $data;
    public function __construct($code = '', $message = '', $data = '') {
        $this->code = $code; $this->message = $message; $this->data = $data;
    }
    public function get_error_code() { return $this->code; }
    public function get_error_message() { return $this->message; }
    public function get_error_data() { return $this->data; }
}
function is_wp_error($t) { return $t instanceof WP_Error; }
function wp_remote_request($url, $args = []) {
    $GLOBALS['__http_log'][] = ['url' => $url, 'args' => $args];
    return call_user_func($GLOBALS['__http_mock'], $url, $args);
}
function wp_remote_retrieve_response_code($r) { return $r['response']['code'] ?? 0; }
function wp_remote_retrieve_body($r) { return $r['body'] ?? ''; }
function wp_kses_post($s) { return $s; }
function __($s, $d = null) { return $s; }
function rest_url($p = '') { return 'https://example.test/wp-json/' . $p; }
function update_option($k, $v) { return true; }

spl_autoload_register(function ($class) use ($PLUGIN) {
    $map = ['FluentMail\\App\\' => '/app/', 'FluentMail\\Includes\\' => '/includes/'];
    foreach ($map as $prefix => $dir) {
        if (strpos($class, $prefix) === 0) {
            $path = $PLUGIN . $dir . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
            if (file_exists($path)) { require $path; return; }
        }
    }
});

use FluentMail\App\Services\Mailer\Providers\Outlook\API;
use FluentMail\App\Services\Mailer\Providers\Outlook\Handler;
use FluentMail\Includes\OAuth2Provider;

$pass = function ($label, $cond) { printf("[%s] %s\n", $cond ? 'PASS' : 'FAIL', $label); return $cond; };
$allOk = true;

// ---- A: transient refresh failure propagates the real error -----------------

$GLOBALS['__http_mock'] = function ($url, $args) {
    return new WP_Error('http_request_failed', 'cURL error 28: Operation timed out after 5001 milliseconds');
};

$handler = (new ReflectionClass(Handler::class))->newInstanceWithoutConstructor();
$m = new ReflectionMethod(Handler::class, 'getAccessToken');
$m->setAccessible(true);
$token = $m->invoke($handler, [
    'access_token'  => 'EXPIRED_TOKEN',
    'expire_stamp'  => time() - 100,
    'refresh_token' => 'SOME_REFRESH_TOKEN',
    'client_id'     => 'cid',
    'client_secret' => 'csecret',
]);
$allOk &= $pass('A: refresh failure returns WP_Error (not false)', is_wp_error($token));
$allOk &= $pass('A: real cURL error is preserved',
    is_wp_error($token) && strpos($token->get_error_message(), 'cURL error 28') !== false);

// ---- B: invalid_grant becomes a descriptive exception ------------------------

$GLOBALS['__http_mock'] = function ($url, $args) {
    return [
        'response' => ['code' => 400, 'message' => 'Bad Request'],
        'body'     => json_encode([
            'error'             => 'invalid_grant',
            'error_description' => 'AADSTS700082: The refresh token has expired.',
        ]),
    ];
};

$provider = new OAuth2Provider([
    'clientId' => 'cid', 'clientSecret' => 'csecret', 'redirectUri' => 'https://example.test',
    'urlAuthorize' => 'https://login.microsoftonline.com/common/oauth2/v2.0/authorize',
    'urlAccessToken' => 'https://login.microsoftonline.com/common/oauth2/v2.0/token',
    'urlResourceOwnerDetails' => '', 'scopes' => 'x',
]);

$threw = false; $message = '';
try { $provider->getAccessToken('refresh_token', ['refresh_token' => 'r']); }
catch (Exception $e) { $threw = true; $message = $e->getMessage(); }
$allOk &= $pass('B: HTTP 400 invalid_grant throws', $threw);
$allOk &= $pass('B: exception carries error code and description',
    strpos($message, 'invalid_grant') !== false && strpos($message, 'AADSTS700082') !== false);

// Handler on the same mock: WP_Error with the descriptive message
$token = $m->invoke($handler, [
    'access_token'  => 'EXPIRED_TOKEN',
    'expire_stamp'  => time() - 100,
    'refresh_token' => 'EXPIRED_REFRESH_TOKEN',
    'client_id'     => 'cid',
    'client_secret' => 'csecret',
]);
$allOk &= $pass('B: Handler returns WP_Error with descriptive message',
    is_wp_error($token) && strpos($token->get_error_message(), 'AADSTS700082') !== false);

// ---- B2: healthy refresh still returns the token array (regression) ----------

$GLOBALS['__http_mock'] = function ($url, $args) {
    return [
        'response' => ['code' => 200, 'message' => 'OK'],
        'body'     => json_encode([
            'access_token'  => 'NEW_ACCESS',
            'refresh_token' => 'NEW_REFRESH',
            'expires_in'    => 3600,
        ]),
    ];
};
$tokens = $provider->getAccessToken('refresh_token', ['refresh_token' => 'r']);
$allOk &= $pass('B2: healthy refresh unchanged',
    is_array($tokens) && $tokens['access_token'] === 'NEW_ACCESS' && $tokens['expires_in'] === 3600);

// ---- C: sendMime refuses empty/invalid tokens, no Graph call ------------------

$before = count($GLOBALS['__http_log']);
$api = new API('cid', 'csecret');

foreach ([false, '', null, new WP_Error(422, 'refresh failed')] as $badToken) {
    $result = $api->sendMime('FAKE-MIME', $badToken);
    $allOk &= $pass('C: sendMime(' . gettype($badToken) . ') returns WP_Error', is_wp_error($result));
}
$allOk &= $pass('C: no HTTP request left the process', count($GLOBALS['__http_log']) === $before);

// ---- D: Graph error bodies beat the HTTP reason phrase -----------------------

$GLOBALS['__http_mock'] = function ($url, $args) {
    return [
        'response' => ['code' => 401, 'message' => 'Unauthorized'],
        'body'     => json_encode(['error' => [
            'code' => 'InvalidAuthenticationToken', 'message' => 'Access token has expired.',
        ]]),
    ];
};
$result = $api->sendMime('FAKE-MIME', 'SOME_EXPIRED_BUT_NONEMPTY_TOKEN');
$allOk &= $pass('D: body message surfaces instead of reason phrase',
    is_wp_error($result) && $result->get_error_message() === 'Access token has expired.');

echo $allOk ? "\nAll fixed-behavior checks passed.\n" : "\nSome checks FAILED.\n";
exit($allOk ? 0 : 1);
```

- [ ] **Step 2: Run to verify it fails against current code**

Run: `php tests/verify_outlook_fix.php`
Expected: FAILs on A (returns `false`, not WP_Error), B (no exception), C (WP_Error only sometimes, and an HTTP request DOES leave for `false`/`''`/`null`), D (reason phrase wins). Exit code 1.

Also confirm the defect script still documents the bug: `php tests/verify_outlook_bug.php` → `All scenarios reproduced the defect.`

- [ ] **Step 3: Commit the failing spec**

```bash
git add tests/verify_outlook_fix.php
git commit -m "Add executable spec for Outlook token-refresh fix (currently failing)"
```

---

### Task 2: Fix OAuth2Provider response validation

**Files:**
- Modify: `includes/OAuth2Provider.php:186-203` (`getAccessToken` tail)

**Interfaces:**
- Consumes: nothing new.
- Produces: `OAuth2Provider::getAccessToken()` now throws `\Exception` with `"<error>: <error_description>"` on OAuth error responses and on responses lacking `access_token`; unchanged array return on success. Consumed by `Outlook\API::sendTokenRequest()` (existing try/catch converts to `WP_Error`).

- [ ] **Step 1: Apply the fix**

In `includes/OAuth2Provider.php`, the method currently ends (lines 186-203):

```php
        $responseBody = wp_remote_retrieve_body($response);

        if (false === is_array($response)) {
            throw new \Exception(
                'Invalid response received from Authorization Server. Expected JSON.'
            );
        }

        if(empty(['access_token'])) {
            throw new \Exception(
                'Invalid response received from Authorization Server.'
            );
        }

        return \json_decode($responseBody, true);
    }
```

Replace with:

```php
        $responseBody = wp_remote_retrieve_body($response);
        $responseCode = wp_remote_retrieve_response_code($response);

        $tokens = \json_decode($responseBody, true);

        if (!is_array($tokens)) {
            throw new \Exception(
                'Invalid response received from Authorization Server. Expected JSON.'
            );
        }

        if (!empty($tokens['error'])) {
            $errorMessage = $tokens['error'];
            if (!empty($tokens['error_description'])) {
                $errorMessage .= ': ' . $tokens['error_description'];
            }
            throw new \Exception(wp_kses_post($errorMessage)); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
        }

        if ($responseCode >= 300 || empty($tokens['access_token'])) {
            throw new \Exception(
                'Authorization Server returned HTTP ' . intval($responseCode) . ' without an access token.'
            );
        }

        return $tokens;
    }
```

- [ ] **Step 2: Run the harnesses**

Run: `php tests/verify_outlook_fix.php`
Expected: B and B2 checks PASS now; A, C, D still FAIL. Exit 1.

Run: `php tests/verify_outlook_bug.php`
Expected: scenario B lines flip (the bug script asserts the DEFECT, so its B expectations now fail) — this is correct and gets resolved in Task 3 Step 3 by retiring the bug script.

- [ ] **Step 3: PHPStan**

Run: `vendor/bin/phpstan analyse --no-progress`
Expected: no new errors.

- [ ] **Step 4: Commit**

```bash
git add includes/OAuth2Provider.php
git commit -m "Validate OAuth token responses instead of dead empty() check

The empty(['access_token']) condition tested a non-empty array literal
and could never trigger, so OAuth error responses (invalid_grant,
throttling, server errors) passed through as if they were token sets.
Decode the body once, surface Microsoft's error and error_description
in the exception, and require an access_token on success."
```

---

### Task 3: Propagate refresh errors in Outlook Handler and guard sendMime

**Files:**
- Modify: `app/Services/Mailer/Providers/Outlook/Handler.php:48-69` (`sendViaApi`) and `:157-178` (`getAccessToken`)
- Modify: `app/Services/Mailer/Providers/Outlook/API.php:51-86` (`sendMime`)
- Delete: `tests/verify_outlook_bug.php` (superseded by the fix spec; the defect remains documented in git history and the PR body)

**Interfaces:**
- Consumes: Task 2's throwing `OAuth2Provider` (already wrapped into `WP_Error` by `API::sendTokenRequest`).
- Produces: `Handler::getAccessToken()` returns `string|WP_Error`; `API::sendMime($mime, $accessToken)` returns `WP_Error` for any empty/`WP_Error` token without performing an HTTP request.

- [ ] **Step 1: Apply the Handler fix**

In `app/Services/Mailer/Providers/Outlook/Handler.php`, `getAccessToken()` currently reads (lines 157-178):

```php
    private function getAccessToken($config)
    {
        $accessToken = $config['access_token'];
        // check if expired or will be expired in 300 seconds
        if ( ($config['expire_stamp'] - 300) < time()) {
            $fluentAPi = (new API($config['client_id'], $config['client_secret']));

            $tokens = $fluentAPi->sendTokenRequest('refresh_token', [
                'refresh_token' => $config['refresh_token']
            ]);

            if(is_wp_error($tokens)) {
                return false;
            }

            $this->saveNewTokens($config, $tokens);

            $accessToken =  $tokens['access_token'];
        }

        return $accessToken;
    }
```

Replace with:

```php
    private function getAccessToken($config)
    {
        $accessToken = $config['access_token'];
        // check if expired or will be expired in 300 seconds
        if ( ($config['expire_stamp'] - 300) < time()) {
            $fluentAPi = (new API($config['client_id'], $config['client_secret']));

            $tokens = $fluentAPi->sendTokenRequest('refresh_token', [
                'refresh_token' => $config['refresh_token']
            ]);

            if (is_wp_error($tokens)) {
                return $tokens;
            }

            $this->saveNewTokens($config, $tokens);

            $accessToken = $tokens['access_token'];
        }

        return $accessToken;
    }
```

And in `sendViaApi()` (lines 48-58), which currently reads:

```php
    private function sendViaApi()
    {
        $mime = chunk_split(base64_encode($this->phpMailer->getSentMIMEMessage()), 76, "\n");

        $data = $this->getSetting();

        $accessToken = $this->getAccessToken($data);

        $api = (new API($data['client_id'], $data['client_secret']));

        $result = $api->sendMime($mime, $accessToken);
```

insert a check after fetching the token:

```php
    private function sendViaApi()
    {
        $mime = chunk_split(base64_encode($this->phpMailer->getSentMIMEMessage()), 76, "\n");

        $data = $this->getSetting();

        $accessToken = $this->getAccessToken($data);

        if (is_wp_error($accessToken)) {
            return new \WP_Error(422, __('Failed to refresh the Outlook access token: ', 'fluent-smtp') . $accessToken->get_error_message(), []);
        }

        $api = (new API($data['client_id'], $data['client_secret']));

        $result = $api->sendMime($mime, $accessToken);
```

Note: `getConnectionInfo()` (line 187) also calls `getAccessToken()` and discards the result — a `WP_Error` return is harmless there; the subsequent `expire_stamp` check already renders "Invalid. Please re-authenticate".

- [ ] **Step 2: Apply the API::sendMime fix**

In `app/Services/Mailer/Providers/Outlook/API.php`, `sendMime()` currently begins (line 51) and handles errors (lines 66-81) as:

```php
    public function sendMime($mime, $accessToken)
    {
        $response = wp_remote_request('https://graph.microsoft.com/v1.0/me/sendMail', [
```

and

```php
        if ($responseCode >= 300) {
            $error = Arr::get($response, 'response.message');

            if (!$error) {
                $responseBody = json_decode(wp_remote_retrieve_body($response), true);

                $error = Arr::get($responseBody, 'error.message');
                if (!$error) {
                    $error = __('Something with wrong with Outlook API. Please check your API Settings', 'fluent-smtp');
                }
            }

            return new \WP_Error($responseCode, $error);
        }
```

Replace with:

```php
    public function sendMime($mime, $accessToken)
    {
        if (empty($accessToken) || is_wp_error($accessToken) || !is_string($accessToken)) {
            return new \WP_Error(401, __('Outlook API Error: No valid access token available. Please re-authenticate the connection.', 'fluent-smtp'));
        }

        $response = wp_remote_request('https://graph.microsoft.com/v1.0/me/sendMail', [
```

and

```php
        if ($responseCode >= 300) {
            $responseBody = json_decode(wp_remote_retrieve_body($response), true);

            $error = Arr::get($responseBody, 'error.message');

            if (!$error) {
                $error = Arr::get($response, 'response.message');
            }

            if (!$error) {
                $error = __('Something went wrong with the Outlook API. Please check your API Settings', 'fluent-smtp');
            }

            return new \WP_Error($responseCode, $error);
        }
```

- [ ] **Step 3: Retire the defect-documentation script**

```bash
git rm tests/verify_outlook_bug.php
```

(Its purpose — proving the defect exists — is fulfilled; the passing `verify_outlook_fix.php` now guards the fixed behavior, and the defect demonstration remains available in git history for the PR walkthrough.)

- [ ] **Step 4: Run the fix spec to verify it passes**

Run: `php tests/verify_outlook_fix.php`
Expected: every line `[PASS]`, final line `All fixed-behavior checks passed.`, exit 0.

- [ ] **Step 5: PHPStan**

Run: `vendor/bin/phpstan analyse --no-progress`
Expected: no new errors.

- [ ] **Step 6: Commit**

```bash
git add app/Services/Mailer/Providers/Outlook/Handler.php app/Services/Mailer/Providers/Outlook/API.php
git commit -m "Don't send Outlook mail with an empty Bearer token on refresh failure

Previously a failed token refresh returned false, which was concatenated
into 'Authorization: Bearer ' and sent to Microsoft Graph anyway. Graph
answers 401, and the HTTP reason phrase 'Unauthorized' became the logged
error, hiding the real cause (timeout, invalid_grant, throttling). Now
the refresh error is propagated to the send result, sendMime() refuses
empty tokens outright, and Graph error bodies take precedence over the
bare reason phrase in logged errors.

Fixes the failure mode reported in #265."
git rm --cached tests/verify_outlook_bug.php 2>/dev/null; git commit -m "Retire defect-demonstration script superseded by fix spec" tests/ 2>/dev/null || true
```

(If Step 3's `git rm` already staged the deletion, fold it into the first commit instead — the tree must end with only `tests/verify_outlook_fix.php` present.)

---

### Task 4: Walkthrough document for Jörn + draft PR body (publication gate)

**Files:**
- Create: `docs/superpowers/pr/2026-07-13-outlook-fix-walkthrough.md`

**Interfaces:**
- Consumes: Tasks 1-3 results (diff + harness outputs).
- Produces: the document Jörn reviews before anything is pushed. DO NOT push the branch or open a PR in this task.

- [ ] **Step 1: Write the walkthrough**

Create `docs/superpowers/pr/2026-07-13-outlook-fix-walkthrough.md` containing, in this order:

1. **The symptom** (from #265): intermittent failures, log shows `{"code": 422, "message": "Unauthorized"}`, manual retry always works, mostly Microsoft 365, mostly low-traffic sites.
2. **The defect chain**, quoting the three original code fragments (`OAuth2Provider.php:196` dead `empty(['access_token'])`; `Handler.php:169` `return false`; `API.php:56` `'Bearer ' . $accessToken`) with a plain-language explanation of each and why together they produce exactly the reported log line (HTTP reason phrase "Unauthorized" chosen at `API.php:69` before the body message).
3. **Why retry works** for affected users: the next send re-attempts the refresh, which usually succeeds; hence "intermittent".
4. **The fix**, as three before/after diffs (copy from `git diff master -- includes/OAuth2Provider.php app/Services/Mailer/Providers/Outlook/`), each with one sentence on the behavior change.
5. **Evidence**: full output of `php tests/verify_outlook_fix.php` (all PASS) and a pointer to the retired `tests/verify_outlook_bug.php` in git history (`git show <commit>:tests/verify_outlook_bug.php`) demonstrating the original defect.
6. **Risk assessment**: success path unchanged (B2 regression check); `getConnectionInfo` tolerant of the new `WP_Error` return; only Outlook uses `OAuth2Provider`.
7. **Draft PR body** (title: "Fix Outlook sending with empty Bearer token after failed refresh (#265)") — condensed from points 1-6, ending with a note that delays in surfacing this are user-visible improvements only, no behavior change for healthy connections.

- [ ] **Step 2: Commit**

```bash
git add docs/superpowers/pr/2026-07-13-outlook-fix-walkthrough.md
git commit -m "Add reviewer walkthrough for Outlook token-refresh fix"
```

- [ ] **Step 3: STOP — publication gate**

Present the walkthrough to Jörn in the session. Only after his explicit approval: prepare a clean `pr/outlook-token-refresh` branch off `master` containing ONLY the two implementation commits' file changes (`includes/OAuth2Provider.php`, `app/Services/Mailer/Providers/Outlook/Handler.php`, `app/Services/Mailer/Providers/Outlook/API.php` — no `tests/`, no `docs/`), push to `origin`, and open the upstream PR with the drafted body.

---

## Self-Review (completed at plan-writing time)

- **Spec coverage:** spec PR-2 items 1/2/3 → Tasks 2/3; verification-inversion requirement → Task 1; publication gate → Task 4 Step 3.
- **Placeholder scan:** all code complete; Task 4's walkthrough content is enumerated point-by-point rather than templated — each point names its exact source (diffs, harness output, issue text).
- **Type consistency:** `Handler::getAccessToken()` returns `string|WP_Error` — both consumers handled (`sendViaApi` checks `is_wp_error`; `getConnectionInfo` discards). `sendMime` accepts the widened input domain and guards it. Harness expectations in Task 1 match the exact messages/behavior implemented in Tasks 2-3 (e.g. body-message precedence asserted in D and implemented in Task 3 Step 2).
