<?php
/**
 * @package paygw_stapleport
 * @copyright 2026 ZWJKFLC
 * @license https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
use core_payment\helper;
use paygw_stapleport\Collect;
use paygw_stapleport\Quote;

require_once __DIR__.'/../../../config.php';
require_once __DIR__.'/Collect.php';
require_once __DIR__.'/Quote.php';
require_login(null, false);
header('Cache-Control: private, no-store');
header('Referrer-Policy: no-referrer');
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
$item = required_param('sp_order', PARAM_INT);
$uid = (int)$USER->id;
$table = 'paygw_stapleport';
if (isguestuser() || $item <= 0) {
    http_response_code(403);
    exit;
}
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_sesskey();
    $SESSION->collectitems[$item] = true;
    header('Location: '.$CFG->wwwroot.'/payment/gateway/stapleport/pay.php?sp_order='.$item, true, 303);
    exit;
}
if (empty($SESSION->collectitems[$item]) || $_SERVER['REQUEST_METHOD'] !== 'GET') {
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
\core\session\manager::write_close();
function paygw_stapleport_terms(int $item, int $uid): array {
    global $DB;
    $e = $DB->get_record('enrol', ['id'=>$item,'enrol'=>'fee','status'=>ENROL_INSTANCE_ENABLED], '*', MUST_EXIST);
    if (!enrol_is_enabled('fee') || !get_course($e->courseid)->visible || $e->cost <= 0 ||
            $e->enrolstartdate > time() || ($e->enrolenddate && $e->enrolenddate < time()) ||
            !in_array('stapleport', helper::get_available_gateways('enrol_fee','fee',$item), true)) {
        throw new RuntimeException();
    }
    $cfg = helper::get_gateway_configuration('enrol_fee','fee',$item,'stapleport');
    $wallet = strtolower(trim($cfg['treasury'] ?? ''));
    $mode = $cfg['environment'] ?? '';
    if (!Collect::valid_treasury($wallet) || !in_array($mode, ['test','live'], true)) {
        throw new RuntimeException();
    }
    $cost = helper::get_rounded_cost($e->cost,$e->currency,helper::get_gateway_surcharge('stapleport'));
    return [$wallet,$mode,number_format($cost,2,'.',''),$e->currency,(int)$e->customint1,(int)$e->courseid,
        (int)$e->roleid,(int)$e->enrolperiod,$uid,$item];
}
function paygw_stapleport_eligible(int $item, int $uid, int $course): void {
    global $DB;
    if ($DB->record_exists('user_enrolments',['userid'=>$uid,'enrolid'=>$item]) ||
            is_enrolled(context_course::instance($course), $uid)) {
        throw new RuntimeException();
    }
}
$lock = null;
try {
    $lock = \core\lock\lock_config::get_lock_factory($table)->get_lock('buyer'.$uid, 5);
    if (!$lock) {
        throw new RuntimeException();
    }
    $terms = paygw_stapleport_terms($item, $uid);
    [$wallet,$mode,$total,$currency,$account,$course] = $terms;
    $test = $mode === 'test';
    $collect = new Collect($test);
    $where = ['userid'=>$uid,'itemid'=>$item];
    $rows = $DB->get_records($table,$where,'id DESC','*',0,1);
    $row = reset($rows);
    $data = $row ? json_decode($row->payload,true,16,JSON_THROW_ON_ERROR) : [];
    if (!$row || $row->state === 'expired' || ($row->state === 'simulated' && $data['terms'] !== $terms)) {
        paygw_stapleport_eligible($item,$uid,$course);
        $channel = bin2hex(random_bytes(16));
        $quote = Quote::fetch($currency,$total);
        $invoice = $collect->create($wallet,$channel,$quote['amount']);
        $data = compact('terms','invoice','quote');
        $row = (object)($where + ['channel'=>$channel,'state'=>'pending','payload'=>json_encode($data,JSON_THROW_ON_ERROR)]);
        $row->id = $DB->insert_record($table,$row);
    }
    $i = $data['invoice'];
    if ($terms !== $data['terms'] || $i['channel'] !== $row->channel || $i['chain'] !== $collect->chain ||
            $i['treasury'] !== $wallet || $i['amount'] !== $data['quote']['amount']) {
        throw new RuntimeException();
    }
    if (in_array($row->state,['pending','confirming'],true)) {
        paygw_stapleport_eligible($item,$uid,$course);
        $state = $collect->check($i);
        $tx = $DB->start_delegated_transaction();
        try {
            if (!$test && $state === 'paid') {
                paygw_stapleport_eligible($item,$uid,$course);
                if (paygw_stapleport_terms($item,$uid) !== $terms) {
                    throw new RuntimeException();
                }
                $pid = helper::save_payment($account,'enrol_fee','fee',$item,$uid,(float)$total,$currency,'stapleport');
                if (!helper::deliver_order('enrol_fee','fee',$item,$pid,$uid)) {
                    throw new RuntimeException();
                }
            }
            $row->state = $state;
            $DB->update_record($table,$row);
            $tx->allow_commit();
        } catch (Throwable $e) {
            $tx->rollback($e);
        }
    }
    echo json_encode([
        'invoice'=>['id'=>$i['id'],'amount'=>$i['amount'],'address'=>$i['wallet'],'chainId'=>$i['chain'],
            'expiresAt'=>$i['expires']*1000,'symbol'=>$test?'USDSP':'USDT',
            'token'=>$test?'0x0000000000000000000000000000000000000000':'0x55d398326f99059fF775485246999027B3197955'],
        'state'=>$row->state === 'simulated'?'test_paid':$row->state,'rate'=>$data['quote']['label'],
        'back'=>helper::get_success_url('enrol_fee','fee',$item)->out(false)
    ], JSON_THROW_ON_ERROR);
} catch (Throwable $e) {
    http_response_code(503);
    echo '{"error":"Checkout unavailable"}';
} finally {
    if ($lock) {
        $lock->release();
    }
}
