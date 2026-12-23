<?php
/**
 * @package paygw_stapleport
 * @copyright 2026 ZWJKFLC
 * @license https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
use core_payment\helper;
use paygw_stapleport\Collect;
use paygw_stapleport\Quote;

defined('MOODLE_INTERNAL') || die();
require_once __DIR__.'/Collect.php';
require_once __DIR__.'/Quote.php';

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
    if (!$DB->record_exists('user',['id'=>$uid,'deleted'=>0,'confirmed'=>1,'suspended'=>0]) ||
            $DB->record_exists('payments', ['component'=>'enrol_fee','paymentarea'=>'fee','itemid'=>$item,'userid'=>$uid]) ||
            $DB->record_exists('user_enrolments',['userid'=>$uid,'enrolid'=>$item]) ||
            is_enrolled(context_course::instance($course), $uid)) {
        throw new RuntimeException();
    }
}

function paygw_stapleport_nextcheck(string $state, int $expires, int $now): int {
    if ($state === 'expired') {
        foreach ([120,900,3600,86400] as $delay) {
            if ($expires + $delay > $now) {
                return $expires + $delay;
            }
        }
        return -1;
    }
    return in_array($state,['pending','confirming'],true) ? $now + 45 : -1;
}

function paygw_stapleport_status(int $item, int $uid, bool $start, int $scanid = 0): array {
    global $DB;
    $table = 'paygw_stapleport';
    $lock = \core\lock\lock_config::get_lock_factory($table)->get_lock('buyer'.$uid, $scanid ? 0 : 5);
    if (!$lock) {
        throw new RuntimeException();
    }
    try {
        $where = ['userid'=>$uid,'itemid'=>$item];
        $rows = $DB->get_records($table,$where,'id DESC','*',0,1);
        $row = reset($rows);
        if ($scanid) {
            $start = false;
            $latest = $row && (int)$row->id === $scanid;
            $row = $latest ? $row : $DB->get_record($table,$where + ['id'=>$scanid]);
            if (!$row || !in_array($row->state,['pending','confirming','expired'],true) ||
                    $row->nextcheck < 0 || $row->nextcheck > time()) {
                return [];
            }
            $row->failures = min(10,(int)$row->failures + 1);
            $row->nextcheck = time() + min(600,45 * (1 << min(4,$row->failures-1)));
            if ($row->expiresat > time() && $row->expiresat < time()+180) {
                $row->nextcheck = time()+45;
            }
            $DB->update_record($table,(object)['id'=>$row->id,'nextcheck'=>$row->nextcheck,'failures'=>$row->failures]);
        }
        $data = $row ? json_decode($row->payload,true,16,JSON_THROW_ON_ERROR) : [];
        if ($row && $row->state === 'simulated' && $start && $data['terms'] !== paygw_stapleport_terms($item,$uid)) {
            $row = false;
        }
        if (!$scanid && (!$row || !in_array($row->state,['paid','simulated','review'],true)) &&
                $DB->record_exists($table,$where + ['state'=>'review'])) {
            throw new RuntimeException();
        }
        do {
            if (!$row) {
                if (!$start) {
                    throw new RuntimeException();
                }
                $terms = paygw_stapleport_terms($item,$uid);
                [$wallet,$mode,$total,$currency,,$course] = $terms;
                paygw_stapleport_eligible($item,$uid,$course);
                $channel = bin2hex(random_bytes(16));
                $quote = Quote::fetch($currency,$total);
                $invoice = (new Collect($mode === 'test'))->create($wallet,$channel,$quote['amount']);
                $data = compact('terms','invoice','quote');
                $row = (object)($where + ['channel'=>$channel,'state'=>empty($invoice['observed'])?'pending':'confirming',
                    'expiresat'=>$invoice['expires'],'nextcheck'=>time()+45,'failures'=>0,
                    'payload'=>json_encode($data,JSON_THROW_ON_ERROR)]);
                $row->id = $DB->insert_record($table,$row);
                $start = false;
            }
            $terms = $data['terms'];
            [$wallet,$mode,$total,$currency,$account,$course] = $terms;
            $test = $mode === 'test';
            $collect = new Collect($test);
            $i = $data['invoice'];
            if ($terms[8] !== $uid || $terms[9] !== $item || !in_array($mode,['test','live'],true) ||
                    $i['channel'] !== $row->channel || $i['chain'] !== $collect->chain ||
                    $i['treasury'] !== $wallet || $i['amount'] !== $data['quote']['amount'] ||
                    ($row->state === 'paid' && $test) || ($row->state === 'simulated' && !$test)) {
                throw new RuntimeException();
            }
            if (in_array($row->state,['paid','simulated','review'],true)) {
                break;
            }
            if (!in_array($row->state,['pending','confirming','expired'],true)) {
                throw new RuntimeException();
            }
            $expired = $row->state === 'expired';
            if ($expired && !$start && !$scanid) {
                break;
            }
            $archived = $scanid && !$latest;
            $observe = static function() use ($DB,$table,$row,$expired,$archived): void {
                if ($expired || $archived) {
                    $DB->set_field($table,'state','review',['id'=>$row->id]);
                    $row->state = 'review';
                    return;
                }
                if ($row->state !== 'confirming') {
                    $DB->set_field($table,'state','confirming',['id'=>$row->id]);
                    $row->state = 'confirming';
                }
            };
            $state = $collect->check($i,$observe);
            if ($row->state === 'confirming') {
                $state = match ($state) {
                    'pending' => 'confirming',
                    'expired' => 'review',
                    default => $state,
                };
            }
            if ($row->state === 'review' || ($archived && !$expired)) {
                $state = 'review';
            } else if ($expired && $state !== 'expired') {
                $state = 'review';
            } else if ($state === 'expired' && $start) {
                $DB->update_record($table,(object)['id'=>$row->id,'state'=>'expired',
                    'expiresat'=>$i['expires'],'nextcheck'=>paygw_stapleport_nextcheck('expired',$i['expires'],time()),
                    'failures'=>0]);
                $row = false;
                continue;
            }
            $tx = $DB->start_delegated_transaction();
            try {
                if (in_array($state,['paid','simulated'],true) && $DB->record_exists($table,$where + ['state'=>'review'])) {
                    $state = 'review';
                }
                if (in_array($state,['pending','paid','simulated'],true)) {
                    paygw_stapleport_eligible($item,$uid,$course);
                    if (paygw_stapleport_terms($item,$uid) !== $terms) {
                        if ($state === 'pending') {
                            throw new RuntimeException();
                        }
                        $state = 'review';
                    }
                }
                if ($state === 'paid' && !$test) {
                    $pid = helper::save_payment($account,'enrol_fee','fee',$item,$uid,(float)$total,$currency,'stapleport');
                    if (!helper::deliver_order('enrol_fee','fee',$item,$pid,$uid)) {
                        throw new RuntimeException();
                    }
                }
                if ($scanid || $state !== $row->state || empty($row->expiresat) || !empty($row->failures)) {
                    $row->state = $state;
                    $row->expiresat = $i['expires'];
                    $row->nextcheck = paygw_stapleport_nextcheck($state,$row->expiresat,time());
                    $row->failures = 0;
                    $DB->update_record($table,$row);
                }
                $tx->allow_commit();
            } catch (Throwable $e) {
                $tx->rollback($e);
            }
        } while (!$row);
        if ($scanid) {
            return ['state'=>$row->state];
        }
        return [
            'invoice'=>['id'=>$i['id'],'amount'=>$i['amount'],'address'=>$row->state === 'pending' ? $i['wallet'] : null,
                'chainId'=>$i['chain'],'expiresAt'=>$i['expires']*1000,'symbol'=>$test?'USDSP':'USDT',
                'token'=>$test?'0x0000000000000000000000000000000000000000':'0x55d398326f99059fF775485246999027B3197955'],
            'state'=>$row->state === 'simulated'?'test_paid':$row->state,'rate'=>$data['quote']['label'],
            'back'=>helper::get_success_url('enrol_fee','fee',$item)->out(false)
        ];
    } finally {
        $lock->release();
    }
}
