<?php
/**
 * @package paygw_stapleport
 * @copyright 2026 ZWJKFLC
 * @license https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
namespace paygw_stapleport\task;

defined('MOODLE_INTERNAL') || die();

class verify extends \core\task\scheduled_task {
    public function get_name(): string {
        return get_string('taskverify', 'paygw_stapleport');
    }

    public function execute(): void {
        require_once __DIR__.'/../../locallib.php';
        $until = microtime(true) + 45;
        $total = 0;
        $due = $this->due(time());
        foreach ($due as $row) {
            if (microtime(true) >= $until || $total >= 12) {
                break;
            }
            try {
                $result = paygw_stapleport_status((int)$row->itemid, (int)$row->userid, false, (int)$row->id);
                if (($result['state'] ?? '') === 'review') {
                    mtrace('Stapleport invoice #'.$row->id.' needs manual review.');
                }
            } catch (\Throwable $error) {
                mtrace('Stapleport invoice #'.$row->id.' could not be verified. Check the next run.');
            }
            $total++;
        }
        if ($total < count($due) || $total === 12) {
            mtrace('Stapleport verification reached a batch limit. Check for a persistent backlog.');
        }
        mtrace('Stapleport checks attempted: '.$total);
    }

    private function due(int $now): array {
        global $DB;
        $active = "state IN ('pending','confirming')";
        $due = 'nextcheck >= 0 AND nextcheck <= ?';
        $take = static fn($filter, $order, $params) => array_values($DB->get_records_select(
            'paygw_stapleport', "$due AND $filter", [$now, ...$params], $order, 'id,userid,itemid', 0, 12));
        $urgent = $take("$active AND expiresat > ? AND expiresat <= ?", 'nextcheck,expiresat,id', [$now, $now + 180]);
        $ordinary = $take("$active AND (expiresat <= ? OR expiresat > ?)", 'nextcheck,id', [$now, $now + 180]);
        $expired = $take("state = 'expired'", 'nextcheck,id', []);
        $queue = [];
        $lanes = intdiv($now,60) % 2 === 0 ? [$urgent,$ordinary] : [$ordinary,$urgent];
        for ($i = 0; $i < 12; $i++) {
            foreach ([$lanes[0][$i] ?? null, $lanes[1][$i] ?? null, $expired[$i] ?? null] as $row) {
                if ($row) {
                    $queue[$row->id] = $row;
                }
            }
        }
        return $queue;
    }
}
