<?php
/**
 * Maintenance status endpoint.
 * Polled by maintenance.html while the .maintenance flag file exists in the
 * site root. Always returns JSON: {"maintenance": true|false}.
 * Never cached by browser or service worker.
 */
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');
header('Expires: 0');

$root = dirname(__DIR__);
$flag = is_file($root . '/.maintenance')
    || is_file($root . '/.maintenance.on')
    || is_file($root . '/maintenance.on')
    || is_file($root . '/maintenance.flag');
header('X-AY-Maintenance: ' . ($flag ? '1' : '0'));
echo json_encode(['maintenance' => $flag]);
