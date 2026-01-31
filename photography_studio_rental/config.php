<?php
if (defined('CONFIG_LOADED')) return;
define('CONFIG_LOADED', true);

// === Database ===
if (!defined('DB_HOST')) define('DB_HOST', 'localhost');
if (!defined('DB_USER')) define('DB_USER', 'root');
if (!defined('DB_PASS')) define('DB_PASS', '');
if (!defined('DB_NAME')) define('DB_NAME', 'photography_rental');

// === eSewa Config (Test Mode) ===
if (!defined('ESEWA_MERCHANT_CODE')) define('ESEWA_MERCHANT_CODE', 'EPAYTEST');
if (!defined('ESEWA_TEST_MODE'))    define('ESEWA_TEST_MODE', true);
if (!defined('ESEWA_SECRET_KEY'))   define('ESEWA_SECRET_KEY', '8gBm/:&EnhH.1/q');

if (ESEWA_TEST_MODE) {
    if (!defined('ESEWA_API_URL'))      define('ESEWA_API_URL', 'https://rc-epay.esewa.com.np/api/epay/main/v2/form');
    if (!defined('ESEWA_VERIFY_URL'))  define('ESEWA_VERIFY_URL', 'https://rc-epay.esewa.com.np/api/epay/transaction/status/');
} else {
    if (!defined('ESEWA_API_URL'))      define('ESEWA_API_URL', 'https://epay.esewa.com.np/api/epay/main/v2/form');
    if (!defined('ESEWA_VERIFY_URL'))  define('ESEWA_VERIFY_URL', 'https://epay.esewa.com.np/api/epay/transaction/status/');
}

if (!defined('ESEWA_SUCCESS_URL')) define('ESEWA_SUCCESS_URL', 'http://localhost/photography_studio_rental/esewa_success.php');
if (!defined('ESEWA_FAILURE_URL')) define('ESEWA_FAILURE_URL', 'http://localhost/photography_studio_rental/esewa_failure.php');

// === Session ===
if (!defined('SESSION_CONFIG')) define('SESSION_CONFIG', [
    'lifetime' => 0,
    'path' => '/',
    'secure' => isset($_SERVER['HTTPS']),
    'httponly' => true,
    'samesite' => 'Strict'
]);

if (!defined('DEBUG_MODE')) define('DEBUG_MODE', true);

function logEsewaDebug($message, $data = null) {
    if (DEBUG_MODE) {
        $log = date('Y-m-d H:i:s') . " - $message";
        if ($data) $log .= " - " . (is_array($data) ? json_encode($data) : $data);
        error_log($log . PHP_EOL, 3, __DIR__ . '/esewa_debug.log');
    }
}

function initSecureSession() {
    session_set_cookie_params(SESSION_CONFIG);
    session_start();
    if (!isset($_SESSION['created'])) {
        $_SESSION['created'] = time();
    } elseif (time() - $_SESSION['created'] > 1800) {
        session_regenerate_id(true);
        $_SESSION['created'] = time();
    }
}

function generateEsewaSignature($data) {
    $total_amount = is_numeric($data['total_amount']) ? round($data['total_amount']) : 0;
    $message = "total_amount={$total_amount},transaction_uuid={$data['transaction_uuid']},product_code={$data['product_code']}";
    $hmac = hash_hmac('sha256', $message, ESEWA_SECRET_KEY, true);
    return base64_encode($hmac);
}

function verifyEsewaSignature($responseData, $receivedSignature) {
    if (!isset($responseData['signed_field_names'])) {
        return false;
    }
    $signedFields = explode(',', $responseData['signed_field_names']);
    $message = '';
    foreach ($signedFields as $field) {
        $message .= $field . '=' . ($responseData[$field] ?? '') . ',';
    }
    $message = rtrim($message, ',');
    $hmac = hash_hmac('sha256', $message, ESEWA_SECRET_KEY, true);
    $generatedSignature = base64_encode($hmac);
    return hash_equals($generatedSignature, $receivedSignature);
}
?>