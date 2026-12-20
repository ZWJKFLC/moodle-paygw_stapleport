<?php
/**
 * @package paygw_stapleport
 * @copyright 2026 ZWJKFLC
 * @license https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
namespace paygw_stapleport;
use core_payment\form\account_gateway;

defined('MOODLE_INTERNAL') || die();
require_once __DIR__.'/../Collect.php';

class gateway extends \core_payment\gateway {
    public static function get_supported_currencies(): array {
        return ['USD','EUR','CNY'];
    }

    public static function add_configuration_to_gateway_form(account_gateway $form): void {
        $m = $form->get_mform();
        $m->addElement('text','treasury',get_string('treasury','paygw_stapleport'));
        $m->setType('treasury',PARAM_RAW_TRIMMED);
        $m->addElement('select','environment',get_string('environment','paygw_stapleport'),
            ['test'=>'Stapleport Testnet (78756)','live'=>'BNB Smart Chain (56) USDT']);
        $m->setDefault('environment','test');
    }

    public static function validate_gateway_form(account_gateway $form, \stdClass $data, array $files, array &$errors): void {
        if ($data->enabled && !Collect::valid_treasury($data->treasury ?? '')) {
            $errors['treasury'] = get_string('gatewaycannotbeenabled','payment');
        }
    }
}
