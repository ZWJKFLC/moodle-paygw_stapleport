<?php
/**
 * @package paygw_stapleport
 * @copyright 2026 ZWJKFLC
 * @license https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace {
    PHP_SAPI === 'cli' or exit;
    define('MOODLE_INTERNAL', true);
    define('MUST_EXIST', 2);
    define('ENROL_INSTANCE_ENABLED', 0);
    require_once __DIR__.'/fixture.php';
    require_once __DIR__.'/../locallib.php';
    require_once __DIR__.'/../classes/task/verify.php';
    function mtrace(string $text): void { $GLOBALS['traces'][]=$text; }

    function get_course($id) { return (object)['visible'=>true]; }
    function enrol_is_enabled($name) { return $name === 'fee'; }
    function is_enrolled($course,$uid) { return $GLOBALS['DB']->enrolled; }
    class context_course {
        public static function instance($id) { return $id; }
    }
    class FakeDatabase {
        public array $rows = [], $payments = [];
        public int $deliveries = 0;
        public bool $enrolled = false, $enabled = true, $fail = false;
        public string $wallet = paygw_stapleport\TREASURY;
        public object $fee;

        public function __construct(public bool $test) {
            $this->fee = (object)['cost'=>1,'currency'=>'USD','courseid'=>10,'customint1'=>11,'roleid'=>5,
                'enrolperiod'=>0,'enrolstartdate'=>0,'enrolenddate'=>0];
        }
        public function get_record($table,$where) {
            if ($table==='paygw_stapleport') {
                $row=$this->rows[$where['id']] ?? null;
                return $row && $row->userid===$where['userid'] && $row->itemid===$where['itemid'] ? clone $row : false;
            }
            return clone $this->fee;
        }
        public function get_records_select($table,$filter,$params,$order,$fields,$start,$max) {
            $items=array_filter($this->rows,static function($row) use ($filter,$params) {
                if ($row->nextcheck < 0 || $row->nextcheck > $params[0]) {
                    return false;
                }
                if (count($params)===1) {
                    return $row->state==='expired';
                }
                $urgent=$row->expiresat>$params[1] && $row->expiresat<=$params[2];
                return in_array($row->state,['pending','confirming'],true) && $urgent===str_contains($filter,'expiresat > ? AND');
            });
            return array_slice($items,$start,$max);
        }
        public function get_records($table,$where) {
            $matches=array_filter($this->rows,fn($row)=>$row->userid===$where['userid'] && $row->itemid===$where['itemid']);
            return $matches ? [clone end($matches)] : [];
        }
        public function insert_record($table,$row) {
            $id = count($this->rows)+1;
            $this->rows[$id] = clone $row;
            $this->rows[$id]->id = $id;
            return $id;
        }
        public function record_exists($table,$where) {
            if ($table === 'paygw_stapleport') {
                foreach ($this->rows as $row) {
                    if ($row->state===$where['state'] && $row->itemid===$where['itemid'] && $row->userid===$where['userid']) {
                        return true;
                    }
                }
                return false;
            }
            if ($table === 'user') {
                return empty($GLOBALS['suspended']);
            }
            if ($table === 'user_enrolments') {
                return $this->enrolled;
            }
            paygw_stapleport\verify($table === 'payments' && $where === [
                'component'=>'enrol_fee','paymentarea'=>'fee','itemid'=>12,'userid'=>42], 'payment scope');
            return (bool)$this->payments;
        }
        public function set_field($table,$field,$value,$where) { $this->rows[$where['id']]->$field = $value; }
        public function update_record($table,$row) {
            foreach ($row as $key=>$value) {
                $this->rows[$row->id]->$key=$value;
            }
        }
        public function start_delegated_transaction() {
            return new class(clone $this) {
                public function __construct(public object $snapshot) {}
                public function rollback($e) { $GLOBALS['DB'] = $this->snapshot; throw $e; }
                public function allow_commit() {}
            };
        }
    }
}

namespace core\task {
    class scheduled_task {}
}

namespace core\lock {
    class lock_config {
        public static bool $locked = false;
        public static function get_lock_factory($name) { return new self; }
        public function get_lock($key,$timeout) {
            if (self::$locked) {
                return false;
            }
            self::$locked = true;
            return $this;
        }
        public function release() { self::$locked = false; }
    }
}

namespace core_payment {
    class helper {
        public static function get_available_gateways() {
            return $GLOBALS['DB']->enabled ? ['paypal','stapleport'] : ['paypal'];
        }
        public static function get_gateway_configuration() {
            global $DB;
            return ['environment'=>$DB->test ? 'test' : 'live','treasury'=>$DB->wallet];
        }
        public static function get_gateway_surcharge() { return 0; }
        public static function get_rounded_cost($cost) { return $cost; }
        public static function get_success_url() { return new self; }
        public function out() { return '/course/view.php?id=10'; }
        public static function save_payment(...$args) {
            \paygw_stapleport\verify($args === [11,'enrol_fee','fee',12,42,1.0,'USD','stapleport'], 'payment');
            $GLOBALS['DB']->payments[] = 'stapleport';
            return 99;
        }
        public static function deliver_order(...$args) {
            global $DB;
            \paygw_stapleport\verify($args === ['enrol_fee','fee',12,99,42], 'delivery');
            $DB->deliveries++;
            $DB->enrolled = true;
            return !$DB->fail;
        }
    }
}

namespace paygw_stapleport {
    function resetCheckout(bool $test=false): void {
        prepareOrder($test, 1234);
        $GLOBALS['DB'] = new \FakeDatabase($test);
    }
    $start = fn()=>paygw_stapleport_status(12,42,true);
    $poll = fn()=>paygw_stapleport_status(12,42,false);
    foreach ([true,false] as $test) {
        foreach (['partial','rpc','api','block','funded','expired','excess'] as $case) {
            resetCheckout($test);
            exercise($start,$case,$test);
            $count = !$test && !in_array($case,['expired','excess'],true) ? 1 : 0;
            verify(count($DB->payments) === $count && $DB->deliveries === $count && count($DB->rows) === 1, $case);
        }
    }
    foreach (['cost','account','mode','wallet','gateway','enrolled','other'] as $change) {
        resetCheckout();
        expectState($start(),'pending');
        $hook = static function() use ($change) {
            global $DB;
            match ($change) {
                'cost' => $DB->fee->cost = 2,
                'account' => $DB->fee->customint1 = 22,
                'mode' => $DB->test = true,
                'wallet' => $DB->wallet = ROTATED,
                'gateway' => $DB->enabled = false,
                'enrolled' => $DB->enrolled = true,
                'other' => $DB->payments = ['paypal'],
            };
        };
        rejected($poll);
        $height = '0x2';
        $order['live_received'] = (string)($rpc = DUE);
        if (in_array($change,['gateway','enrolled','other'],true)) {
            rejected($poll);
        } else {
            expectState($poll(),'review');
        }
        verify(!$DB->deliveries && $DB->payments === ($change==='other' ? ['paypal'] : []), $change);
    }
    resetCheckout();
    rejected($poll);
    expectState($start(),'pending');
    $hook = static function() use ($poll) { rejected($poll); };
    expectState($poll(),'pending');
    $hook = null;
    $DB->rows[1]->state = 'confirming';
    expectState($poll(),'confirming');
    $height = '0x2';
    $order['live_received'] = (string)($rpc = DUE);
    $DB->fail = true;
    rejected($poll);
    verify(!$DB->payments && !$DB->deliveries && $DB->rows[1]->state==='confirming', 'transaction rollback');
    $DB->fail = false;
    expectState($poll(),'paid');
    expectState($start(),'paid');
    verify($DB->deliveries === 1 && count($DB->payments) === 1, 'single delivery');
    resetCheckout();
    expectState($start(),'pending');
    $GLOBALS['clockOffset'] = 130;
    $order['status'] = 'expired';
    expectState($poll(),'expired');
    expectState($poll(),'expired');
    $rpc = 1;
    expectState($start(),'review');
    verify(count($DB->rows)===1,'late receipt after expiry');
    resetCheckout();
    expectState($start(),'pending');
    $GLOBALS['clockOffset'] = 130;
    $order['status'] = 'expired';
    expectState($poll(),'expired');
    $GLOBALS['nextInvoice'] = 5678;
    $retry = $start();
    expectState($retry,'pending');
    verify($retry['invoice']['id']==='test5678' && count($DB->rows)===2, 'explicit fresh attempt');
    resetCheckout(true);
    expectState($start(),'pending');
    $height = '0x2';
    $order['live_received'] = (string)($rpc = DUE);
    expectState($poll(),'test_paid');
    $DB->test = false;
    expectState($poll(),'test_paid');
    verify(!$DB->payments && !$DB->deliveries && count($DB->rows)===1, 'old tab cannot switch to live');
    prepareOrder(false,5678);
    expectState($start(),'pending');
    verify(!$DB->payments && !$DB->deliveries && count($DB->rows)===2, 'new live invoice has no test credit');
    resetCheckout(true);
    $order['live_received'] = '1';
    $hook = static function() { $GLOBALS['order']['live_received']='0'; };
    expectState($start(),'confirming');
    $task = new \paygw_stapleport\task\verify();
    $run = static function() use ($task) {
        $GLOBALS['traces'] = [];
        $task->execute();
        return $GLOBALS['traces'];
    };
    foreach ([false,true] as $test) {
        resetCheckout($test);
        expectState($start(),'pending');
        $DB->rows[1]->nextcheck = 0;
        $DB->rows[1]->expiresat = 0;
        $height = '0x2';
        $order['live_received'] = (string)($rpc = DUE);
        $failure = 'rpc';
        $logs = $run();
        verify($DB->rows[1]->state==='confirming' && $DB->rows[1]->failures===1 &&
            $DB->rows[1]->nextcheck>time() && count($logs)===2 && str_contains($logs[0],'#1'), 'scan retry');
        $failure = '';
        $run();
        verify(!$DB->payments && !$DB->deliveries,'retry delay');
        $DB->rows[1]->nextcheck = 0;
        $DB->fail = !$test;
        $run();
        if (!$test) {
            verify(!$DB->payments && !$DB->deliveries && $DB->rows[1]->failures===2,'retry delivery after rollback');
            $DB->rows[1]->nextcheck = 0;
            $DB->fail = false;
            $run();
        }
        $run();
        verify(count($DB->payments)===($test?0:1) && $DB->deliveries===($test?0:1) &&
            $DB->rows[1]->nextcheck===-1 && $DB->rows[1]->failures===0, 'closed checkout '.$test);
        expectState($poll(),$test?'test_paid':'paid');
    }
    foreach (['suspended','other','disabled','parallel','cost'] as $reason) {
        resetCheckout();
        expectState($start(),'pending');
        $DB->rows[1]->nextcheck=0;
        $height='0x2';
        $order['live_received']=(string)($rpc=DUE);
        match($reason) {
            'suspended' => $GLOBALS['suspended']=true,
            'other' => $DB->payments=['paypal'],
            'disabled' => $DB->enabled=false,
            'parallel' => \core\lock\lock_config::$locked=true,
            'cost' => $DB->fee->cost=3,
        };
        $run();
        verify(!$DB->deliveries && $DB->payments===($reason==='other'?['paypal']:[]),'scheduled '.$reason);
        $GLOBALS['suspended']=false;
        \core\lock\lock_config::$locked=false;
    }
    resetCheckout();
    expectState($start(),'pending');
    $DB->rows[1]->nextcheck=0;
    $GLOBALS['clockOffset']=130;
    $order['status']='expired';
    $GLOBALS['blockLag']=30;
    $run();
    verify($DB->rows[1]->state==='pending' && $DB->rows[1]->failures===1,'stale block cannot certify empty expiry');
    $GLOBALS['blockLag']=0;
    $DB->rows[1]->nextcheck=0;
    $run();
    verify($DB->rows[1]->state==='expired' && $DB->rows[1]->nextcheck>time(),'late check scheduled');
    $oldOrder=$order;
    $GLOBALS['nextInvoice']=1235;
    expectState($start(),'pending');
    verify(count($DB->rows)===2,'new attempt after empty expiry');
    $order=$oldOrder;
    $DB->rows[1]->nextcheck=0;
    $GLOBALS['clockOffset']=130;
    $rpc=1;
    $run();
    verify($DB->rows[1]->state==='review' && $DB->rows[2]->state==='pending' && !$DB->payments,
        'recheck the selected older attempt only');
    rejected($poll);
    verify(paygw_stapleport_nextcheck('expired',1,86401)===-1,'stop scanning old empty invoices');
    resetCheckout();
    expectState($start(),'pending');
    $DB->rows[1]->nextcheck=0;
    for ($id=2;$id<=32;$id++) {
        $row=clone $DB->rows[1];
        $row->id=$id;
        $row->userid=$id;
        $row->payload='invalid';
        if ($id<=16) {
            $row->expiresat=time()+900;
        }
        $DB->rows[$id]=$row;
    }
    $logs=$run();
    verify(str_contains(implode(' ',$logs),'backlog'),'report batch pressure');
    verify($DB->rows[1]->nextcheck>0 && $DB->rows[2]->nextcheck>0 && $DB->rows[17]->nextcheck>0 &&
        count(array_filter($DB->rows,fn($row)=>$row->nextcheck>0))===12,'mixed batch, isolated failures and cap');
    $run();
    verify(count(array_filter($DB->rows,fn($row)=>$row->nextcheck>0))===24,'continue through backlog');
    echo "Moodle checkout and scheduled verification regressions passed\n";
}
