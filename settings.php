<?php
defined('MOODLE_INTERNAL') || die();
if ($ADMIN->fulltree) {
    \core_payment\helper::add_common_gateway_settings($settings, 'paygw_stapleport');
}
