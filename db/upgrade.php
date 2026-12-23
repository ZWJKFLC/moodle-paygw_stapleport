<?php
/**
 * @package paygw_stapleport
 * @copyright 2026 ZWJKFLC
 * @license https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
defined('MOODLE_INTERNAL') || die();

function xmldb_paygw_stapleport_upgrade($oldversion) {
    global $DB;
    if ($oldversion < 2026122301) {
        $manager = $DB->get_manager();
        $table = new xmldb_table('paygw_stapleport');
        $previous = 'state';
        foreach (['expiresat', 'nextcheck', 'failures'] as $name) {
            $field = new xmldb_field($name, XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, 0, $previous);
            if (!$manager->field_exists($table, $field)) {
                $manager->add_field($table, $field);
            }
            $previous = $name;
        }
        $index = new xmldb_index('scan', XMLDB_INDEX_NOTUNIQUE, ['state','nextcheck','expiresat']);
        if (!$manager->index_exists($table, $index)) {
            $manager->add_index($table, $index);
        }
        upgrade_plugin_savepoint(true, 2026122301, 'paygw', 'stapleport');
    }
    return true;
}
