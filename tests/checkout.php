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
        public function get_record($table) { return clone $this->fee; }
        public function get_records($table) { return $this->rows ? [clone end($this->rows)] : []; }
        public function insert_record($table,$row) {
            $id = count($this->rows)+1;
            $this->rows[$id] = clone $row;
            $this->rows[$id]->id = $id;
            return $id;
        }
        public function record_exists($table,$where) {
            if ($table === 'user_enrolments') {
                return $this->enrolled;
            }
            paygw_stapleport\verify($table === 'payments' && $where === [
                'component'=>'enrol_fee','paymentarea'=>'fee','itemid'=>12,'userid'=>42], 'payment scope');
            return (bool)$this->payments;
        }
        public function set_field($table,$field,$value,$where) { $this->rows[$where['id']]->$field = $value; }
        public function update_record($table,$row) { $this->rows[$row->id] = clone $row; }
        public function start_delegated_transaction() {
            return new class(clone $this) {
                public function __construct(public object $snapshot) {}
                public function rollback($e) { $GLOBALS['DB'] = $this->snapshot; throw $e; }
                public function allow_commit() {}
            };
        }
    }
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
    echo "Moodle checkout regressions passed\n";
}
