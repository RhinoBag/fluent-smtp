<?php
/**
 * Executes the REAL plugin classes (Outlook Handler/API, OAuth2Provider) with
 * stubbed WordPress functions to verify the empty-Bearer failure path:
 *
 *   Scenario A: token refresh request fails (WP_Error, e.g. cURL timeout)
 *               -> Handler::getAccessToken() returns false
 *   Scenario B: token endpoint returns HTTP 400 invalid_grant JSON body
 *               -> OAuth2Provider::getAccessToken() throws no exception,
 *                  returns error array without 'access_token'
 *   Scenario C: API::sendMime() called with false/null token
 *               -> sends "Authorization: Bearer " (empty) to Graph,
 *                  and a 401 response surfaces as HTTP reason phrase "Unauthorized"
 */

error_reporting(E_ALL & ~E_DEPRECATED);

$PLUGIN = '/home/joern/rhinobag/fluent-smtp';

// ---- Minimal WP stubs -------------------------------------------------------

$GLOBALS['__http_log'] = [];          // records outgoing requests
$GLOBALS['__http_mock'] = null;       // callable deciding the response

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

// PSR-4 autoload for the plugin namespaces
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

// ---- Scenario A: refresh request itself fails (timeout) ---------------------

$GLOBALS['__http_mock'] = function ($url, $args) {
    return new WP_Error('http_request_failed', 'cURL error 28: Operation timed out after 5001 milliseconds');
};

$handler = (new ReflectionClass(Handler::class))->newInstanceWithoutConstructor();
$m = new ReflectionMethod(Handler::class, 'getAccessToken');
$m->setAccessible(true);
$token = $m->invoke($handler, [
    'access_token'  => 'EXPIRED_TOKEN',
    'expire_stamp'  => time() - 100,   // expired -> refresh is attempted at send time
    'refresh_token' => 'SOME_REFRESH_TOKEN',
    'client_id'     => 'cid',
    'client_secret' => 'csecret',
]);
$allOk &= $pass('A: refresh WP_Error  => getAccessToken() returns false (real error swallowed)', $token === false);

// ---- Scenario B: token endpoint returns 400 invalid_grant --------------------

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

$threw = false; $result = null;
try { $result = $provider->getAccessToken('refresh_token', ['refresh_token' => 'r']); }
catch (Exception $e) { $threw = true; }
$allOk &= $pass('B: HTTP 400 invalid_grant => NO exception thrown (dead empty([...]) check)', !$threw);
$allOk &= $pass('B: returned array has no access_token key', is_array($result) && !isset($result['access_token']));

// Handler::getAccessToken on the same mock: $tokens['access_token'] is a null deref
$token = @$m->invoke($handler, [
    'access_token'  => 'EXPIRED_TOKEN',
    'expire_stamp'  => time() - 100,
    'refresh_token' => 'EXPIRED_REFRESH_TOKEN',
    'client_id'     => 'cid',
    'client_secret' => 'csecret',
]);
$allOk &= $pass('B: Handler::getAccessToken() returns null/empty token instead of an error', empty($token));

// ---- Scenario C: sendMime with the bogus token ------------------------------

$GLOBALS['__http_mock'] = function ($url, $args) {
    // What Graph actually does on a missing/invalid bearer token
    return [
        'response' => ['code' => 401, 'message' => 'Unauthorized'],
        'body'     => json_encode(['error' => [
            'code' => 'InvalidAuthenticationToken', 'message' => 'Access token is empty.',
        ]]),
    ];
};

$api = new API('cid', 'csecret');
$sendResult = $api->sendMime('FAKE-MIME', $token /* null/false from scenario A/B */);

$lastReq = end($GLOBALS['__http_log']);
$authHeader = $lastReq['args']['headers']['Authorization'];
$allOk &= $pass('C: request went to Graph sendMail with header "Bearer " + EMPTY token',
    $lastReq['url'] === 'https://graph.microsoft.com/v1.0/me/sendMail' && $authHeader === 'Bearer ');
$allOk &= $pass('C: user-facing error is the HTTP reason phrase "Unauthorized" (matches issue #265)',
    is_wp_error($sendResult) && $sendResult->get_error_message() === 'Unauthorized');

echo $allOk ? "\nAll scenarios reproduced the defect.\n" : "\nSome scenarios did NOT reproduce.\n";
exit($allOk ? 0 : 1);
