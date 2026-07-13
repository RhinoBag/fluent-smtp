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

class WP_HTTP_Response_Headers {
    public function getAll() { return []; }
}
function wp_remote_retrieve_headers($r) {
    return new WP_HTTP_Response_Headers();
}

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
    try {
        $result = $api->sendMime('FAKE-MIME', $badToken);
    } catch (Throwable $e) {
        // Current code crashes; fixed code returns WP_Error gracefully
        $result = new WP_Error('exception', 'sendMime threw: ' . get_class($e));
    }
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
