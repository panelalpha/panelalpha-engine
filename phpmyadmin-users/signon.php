<?php

declare(strict_types=1);

ini_set('session.use_cookies', 'true');
session_set_cookie_params(0, '/phpmyadmin/', '', false, true);
session_name('PMASignonSession');
@session_start();

$token = (!empty($_REQUEST['pmassotoken']) && is_string($_REQUEST['pmassotoken'])) ? $_REQUEST['pmassotoken'] : null;

if ($token) {

    $curl = curl_init();
    curl_setopt($curl, CURLOPT_CUSTOMREQUEST, 'PUT');
    curl_setopt($curl, CURLOPT_URL, 'http://core.shared-hosting.palocal/api/mysql/phpmyadmin-sso-token');
    curl_setopt($curl, CURLOPT_HTTPHEADER, ['Content-Type: application/json']);
    curl_setopt($curl, CURLOPT_POSTFIELDS, json_encode(['token' => $token]));
    curl_setopt($curl, CURLOPT_RETURNTRANSFER, true);
    $response = curl_exec($curl);
    $error = curl_error($curl);
    curl_close($curl);

    $result = json_decode($response);

    if (
        !empty($error)
        || empty($result)
        || empty($result->data)
        || empty($result->data->username)
        || empty($result->data->password)
    ) {
        signedOut('This phpMyAdmin link has expired or was already used. Open phpMyAdmin again from your control panel.');
    }

    session_regenerate_id(true);
    $_SESSION['PMA_single_signon_user'] = $result->data->username;
    $_SESSION['PMA_single_signon_password'] = $result->data->password;
    $_SESSION['PMA_single_signon_HMAC_secret'] = hash('sha1', uniqid(strval(rand()), true));

    @session_write_close();
    @ob_clean();
    header('Location: ./index.php');
    die();
}

signedOut('You are signed out of phpMyAdmin. Open it again from your control panel.');

/**
 * Answered here rather than redirected: `..` is the project's own website, and nothing under /phpmyadmin/ opens
 * without a session. Log out and an expired session both arrive here without a token.
 */
function signedOut(string $message): void
{
    session_destroy();
    @ob_clean();
    http_response_code(200);
    header('Content-Type: text/html; charset=utf-8');
    header('Cache-Control: no-store');
    echo '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><title>phpMyAdmin</title></head><body><p>'
        . htmlspecialchars($message, ENT_QUOTES)
        . '</p></body></html>';
    exit;
}
