<?php

/**
 * Fired when the plugin is uninstalled.
 *
 * When populating this file, consider the following flow
 * of control:
 *
 * - This method should be static
 * - Check if the $_REQUEST content actually is the plugin name
 * - Run an admin referrer check to make sure it goes through authentication
 * - Verify the output of $_GET makes sense
 * - Repeat with other user roles. Best directly by using the links/query string parameters.
 * - Repeat things for multisite. Once for a single site in the network, once sitewide.
 *
 * This file may be updated more in future version of the Boilerplate; however, this is the
 * general skeleton and outline for how the file should work.
 *
 * For more information, see the following discussion:
 * https://github.com/tommcfarlin/WordPress-Plugin-Boilerplate/pull/123#issuecomment-28541913
 *
 * @link       https://nive.sk
 * @since      1.0.0
 *
 * @package    Flash_Services
 */

// If uninstall not called from WordPress, then exit.
if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

/**
 * Deletes all plugin settings from the current WordPress site.
 */
function flash_services_delete_site_options (): void
{
    global $wpdb;

    $option_name_pattern = $wpdb->esc_like('flash_shipping_') . '%';
    $option_names        = $wpdb->get_col(
        $wpdb->prepare(
            "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s",
            $option_name_pattern
        )
    );

    foreach ( $option_names as $option_name ) {
        delete_option($option_name);
    }
}

if ( is_multisite() ) {
    $site_ids = get_sites([ 'fields' => 'ids', 'number' => 0 ]);

    foreach ( $site_ids as $site_id ) {
        switch_to_blog($site_id);
        flash_services_delete_site_options();
        restore_current_blog();
    }
} else {
    flash_services_delete_site_options();
}
