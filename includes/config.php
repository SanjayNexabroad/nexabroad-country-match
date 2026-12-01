<?php
declare(strict_types=1);

// Country Match production configuration.
// Secrets are loaded from outside public_html and are never hardcoded here.
function cm_environment(string $key): string
{
    $value = getenv($key);
    if ($value === false && isset($_ENV[$key])) {
        $value = $_ENV[$key];
    }
    return is_string($value) ? trim($value) : '';
}

$secrets = [];
$secretFile = dirname(__DIR__, 3) . '/countrymatch-secrets.php';
if (is_file($secretFile) && is_readable($secretFile)) {
    $loadedSecrets = require $secretFile;
    if (is_array($loadedSecrets)) {
        $secrets = $loadedSecrets;
    }
}

define('DB_HOST', (string)($secrets['db_host'] ?? cm_environment('CM_DB_HOST') ?: 'localhost'));
define('DB_NAME', 'u503219270_Nexabroadact');
define('DB_USER', 'u503219270_sanjayrai20002');
define('DB_PASS', (string)($secrets['db_pass'] ?? cm_environment('CM_DB_PASS')));

define('PRICE_MULTI_COUNTRY', 99);
define('APP_ENV', 'production');
define('RAZORPAY_KEY_ID', (string)($secrets['razorpay_key_id'] ?? cm_environment('CM_RAZORPAY_KEY_ID')));
define('RAZORPAY_KEY_SECRET', (string)($secrets['razorpay_key_secret'] ?? cm_environment('CM_RAZORPAY_KEY_SECRET')));
define('OPENAI_API_KEY', (string)($secrets['openai_api_key'] ?? cm_environment('CM_OPENAI_API_KEY')));