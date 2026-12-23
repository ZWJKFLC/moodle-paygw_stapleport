<?php
/**
 * @package paygw_stapleport
 * @copyright 2026 ZWJKFLC
 * @license https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
require_once __DIR__.'/../../../config.php';
require_once __DIR__.'/locallib.php';
require_login(null, false);
header('Cache-Control: private, no-store');
header('Referrer-Policy: no-referrer');
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
$item = required_param('sp_order', PARAM_INT);
$uid = (int)$USER->id;
if (isguestuser() || $item <= 0) {
    http_response_code(403);
    exit;
}
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_sesskey();
    $attempt = bin2hex(random_bytes(16));
    $SESSION->collectitems[$item] = ['attempt'=>$attempt, 'start'=>true];
    header('Location: '.$CFG->wwwroot.'/payment/gateway/stapleport/pay.php?sp_order='.$item.'&attempt='.$attempt, true, 303);
    exit;
}
$attempt = optional_param('attempt', '', PARAM_ALPHANUM);
if (!$attempt || !hash_equals($SESSION->collectitems[$item]['attempt'] ?? '', $attempt) || $_SERVER['REQUEST_METHOD'] !== 'GET') {
    http_response_code(403);
    exit;
}
if (!optional_param('status', 0, PARAM_INT)) {
    header('Content-Type: text/html; charset=utf-8');
    readfile(__DIR__.'/checkout.html');
    exit;
}
if (($_SERVER['HTTP_X_STAPLEPORT_STATUS'] ?? '') !== '1') {
    http_response_code(403);
    exit;
}
header('Content-Type: application/json');
$start = !empty($SESSION->collectitems[$item]['start']);
unset($SESSION->collectitems[$item]['start']);
\core\session\manager::write_close();
try {
    echo json_encode(paygw_stapleport_status($item, $uid, $start), JSON_THROW_ON_ERROR);
} catch (Throwable $e) {
    http_response_code(503);
    echo '{"error":"Checkout unavailable"}';
}
