<?php

/**
 * Fired during plugin deactivation
 *
 * @link       https://nive.sk
 * @since      1.0.0
 *
 * @package    Flash_Services
 * @subpackage Flash_Services/includes
 */

/**
 * Fired during plugin deactivation.
 *
 * This class defines all code necessary to run during the plugin's deactivation.
 *
 * @since      1.0.0
 * @package    Flash_Services
 * @subpackage Flash_Services/includes
 * @author     Kopka <praca@kopka.sk>
 */
class Flash_Services_Deactivator {
    public static function deactivate() {
        wp_clear_scheduled_hook('flash_services_guard');

        if ( function_exists('as_unschedule_all_actions') ) {
            as_unschedule_all_actions('flash_services_sync_orders', [], 'flash-services');
            as_unschedule_all_actions('flash_services_sync_orders_continue', [], 'flash-services');
            as_unschedule_all_actions('flash_services_sync_orders_now', [], 'flash-services');
        }
    }
}
