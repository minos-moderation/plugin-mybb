<?php

/*
 * The mock gateway of client-php with its mock-only `X-Minos-Mock-Error` header set, served
 * by PHP's built-in server for EndToEndTest: the plugin sends no such header, so the test
 * sets it in front of the mock.
 *
 *   php -S 127.0.0.1:<port> forced-router.php
 *
 * While the file MINOS_E2E_FORCE holds a code, the mock's routes under MINOS_E2E_MOCK
 * answer as if asked for that code; once it is gone, they answer as usual. Each request's
 * `X-Gateway-Key` is appended to MINOS_E2E_KEYS, one line each. Test data only.
 */

file_put_contents((string)getenv('MINOS_E2E_KEYS'), ($_SERVER['HTTP_X_GATEWAY_KEY'] ?? '') . "\n", FILE_APPEND | LOCK_EX);
$minosForceFile = (string)getenv('MINOS_E2E_FORCE');
if (is_file($minosForceFile)) {
    $_SERVER['HTTP_X_MINOS_MOCK_ERROR'] = trim((string)file_get_contents($minosForceFile));
}
require getenv('MINOS_E2E_MOCK') . '/public/index.php';
return true;
