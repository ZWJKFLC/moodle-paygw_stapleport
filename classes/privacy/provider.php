<?php
/**
 * @package paygw_stapleport
 * @copyright 2026 ZWJKFLC
 * @license https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
namespace paygw_stapleport\privacy;
use core_privacy\local\metadata\collection;
use core_privacy\local\request\approved_contextlist;
use core_privacy\local\request\approved_userlist;
use core_privacy\local\request\contextlist;
use core_privacy\local\request\userlist;
use core_privacy\local\request\writer;

class provider implements \core_privacy\local\metadata\provider,
        \core_privacy\local\request\plugin\provider,
        \core_privacy\local\request\core_userlist_provider {
    public static function get_metadata(collection $collection): collection {
        $collection->add_database_table('paygw_stapleport', [
            'userid'=>'privacy:buyer','itemid'=>'privacy:fee','channel'=>'privacy:channel',
            'state'=>'privacy:state','payload'=>'privacy:invoice',
            'expiresat'=>'privacy:expiresat','nextcheck'=>'privacy:nextcheck','failures'=>'privacy:failures'
        ],'privacy:metadata');
        $collection->add_external_location_link('collect', [
            'channel'=>'privacy:channel','amount'=>'privacy:amount','treasury'=>'treasury'
        ],'privacy:external');
        return $collection;
    }
    public static function get_contexts_for_userid(int $userid): contextlist {
        return (new contextlist())->add_from_sql('SELECT c.id FROM {context} c JOIN {paygw_stapleport} p
            ON c.instanceid=p.userid WHERE c.contextlevel=? AND p.userid=?',[CONTEXT_USER,$userid]);
    }
    public static function get_users_in_context(userlist $userlist) {
        $c = $userlist->get_context();
        if ($c instanceof \context_user) {
            $userlist->add_from_sql('userid','SELECT userid FROM {paygw_stapleport} WHERE userid=?',[$c->instanceid]);
        }
    }
    public static function export_user_data(approved_contextlist $contextlist) {
        global $DB;
        foreach ($contextlist as $c) {
            if ($c instanceof \context_user && $c->instanceid == $contextlist->get_user()->id) {
                $rows = $DB->get_records('paygw_stapleport',['userid'=>$c->instanceid]);
                writer::with_context($c)->export_data(['Stapleport Collect'],(object)['invoices'=>array_values($rows)]);
            }
        }
    }
    public static function delete_data_for_all_users_in_context(\context $context) {
        global $DB;
        if ($context instanceof \context_user) {
            $DB->delete_records('paygw_stapleport',['userid'=>$context->instanceid]);
        }
    }
    public static function delete_data_for_user(approved_contextlist $contextlist) {
        foreach ($contextlist as $c) {
            if ($c instanceof \context_user && $c->instanceid == $contextlist->get_user()->id) {
                self::delete_data_for_all_users_in_context($c);
            }
        }
    }
    public static function delete_data_for_users(approved_userlist $userlist) {
        $c = $userlist->get_context();
        if ($c instanceof \context_user && in_array($c->instanceid, $userlist->get_userids())) {
            self::delete_data_for_all_users_in_context($c);
        }
    }
}
