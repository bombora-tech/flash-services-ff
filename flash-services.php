<?php

/**
 * The plugin bootstrap file
 *
 * This file is read by WordPress to generate the plugin information in the plugin
 * admin area. This file also includes all of the dependencies used by the plugin,
 * registers the activation and deactivation functions, and defines a function
 * that starts the plugin.
 *
 * @link              #
 * @since             1.4
 * @package           Flash_Services
 *
 * @wordpress-plugin
 * Plugin Name:       Flash Services API
 * Plugin URI:        https://www.zgruzie.cz
 * Description:       API (Application Public Interface) slouží k napojení Vašeho e-shopu nebo ekonomického softwaru na aplikaci multiklientského skladu Flash WMS. API vyžaduje obousměrnou komunikaci, pro zajištění výměny potřebných informací.
 * Version:           1.4.7
 * Author:            Kopka
 * Author URI:        #
 * License:           GPL-2.0+
 * License URI:       http://www.gnu.org/licenses/gpl-2.0.txt
 * Text Domain:       flash-services
 * Domain Path:       /languages
 */

// If this file is called directly, abort.
if ( ! defined('WPINC') ) {
    die;
}

/**
 * Currently plugin version.
 * Start at version 1.0.0 and use SemVer - https://semver.org
 * Rename this for your plugin and update it as you release new versions.
 */
define('FLASH_SERVICES_VERSION', '1.4.7');
define('FLASH_SERVICES_FILE', __FILE__);

/**
 * Checks GitHub for new plugin versions and offers them in Plugins > Updates.
 *
 * Updates are never installed automatically; the administrator confirms each one.
 * A new version is published by creating a GitHub Release (e.g. tag v1.5) whose
 * plugin header "Version" is higher than the installed one.
 */
function flash_services_init_update_checker ()
{
    $library = plugin_dir_path(__FILE__) . 'lib/plugin-update-checker/plugin-update-checker.php';

    if ( ! file_exists($library) ) {
        return;
    }

    require_once $library;

    if ( ! class_exists(\YahnisElsts\PluginUpdateChecker\v6\PucFactory::class) ) {
        return;
    }

    $update_checker = \YahnisElsts\PluginUpdateChecker\v6\PucFactory::buildUpdateChecker(
        'https://github.com/bombora-tech/flash-services-ff/',
        __FILE__,
        'flash-services'
    );

    $update_checker->setBranch('main');

    // Versions are released by merging into "main", so only the branch is checked.
    // Skipping the release and tag lookups saves GitHub API calls (60/hour per server IP without a token).
    add_filter(
        'puc_vcs_update_detection_strategies',
        static function ( $strategies, $slug = '' ) {
            if ( 'flash-services' !== $slug || !isset($strategies['branch']) ) {
                return $strategies;
            }

            return [ 'branch' => $strategies['branch'] ];
        },
        10,
        2
    );

    // Optional token for higher GitHub API limits or if the repository becomes private.
    if ( defined('FLASH_SERVICES_GITHUB_TOKEN') && FLASH_SERVICES_GITHUB_TOKEN ) {
        $update_checker->setAuthentication(FLASH_SERVICES_GITHUB_TOKEN);
    }

    $GLOBALS['flash_services_update_checker'] = $update_checker;
}

/**
 * Returns the GitHub update checker instance, or null when the library is missing.
 *
 * @return \YahnisElsts\PluginUpdateChecker\v6p0\Plugin\UpdateChecker|null
 */
function flash_services_get_update_checker ()
{
    return $GLOBALS['flash_services_update_checker'] ?? null;
}

flash_services_init_update_checker();

/**
 * Declares support for WooCommerce High-Performance Order Storage.
 */
function flash_services_declare_hpos_compatibility ()
{
    if ( class_exists(\Automattic\WooCommerce\Utilities\FeaturesUtil::class) ) {
        \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility(
            'custom_order_tables',
            __FILE__,
            true
        );
    }
}

add_action('before_woocommerce_init', 'flash_services_declare_hpos_compatibility');

if ( ! function_exists('flash_services_is_woocommerce_active') ) {
    function flash_services_is_woocommerce_active ()
    {
        $active_plugins = (array) apply_filters('active_plugins', get_option('active_plugins', []));

        if ( in_array('woocommerce/woocommerce.php', $active_plugins, true) ) {
            return true;
        }

        if ( is_multisite() && !function_exists('is_plugin_active_for_network') && defined('ABSPATH') ) {
            require_once ABSPATH . 'wp-admin/includes/plugin.php';
        }

        return is_multisite()
               && function_exists('is_plugin_active_for_network')
               && is_plugin_active_for_network('woocommerce/woocommerce.php');
    }
}

/**
 * The code that runs during plugin activation.
 * This action is documented in includes/class-flash-services-activator.php
 */
function activate_flash_services ()
{
    require_once plugin_dir_path(__FILE__) . 'includes/class-flash-services-activator.php';
    Flash_Services_Activator::activate();
}

/**
 * The code that runs during plugin deactivation.
 * This action is documented in includes/class-flash-services-deactivator.php
 */
function deactivate_flash_services ()
{
    require_once plugin_dir_path(__FILE__) . 'includes/class-flash-services-deactivator.php';
    Flash_Services_Deactivator::deactivate();
}

register_activation_hook(__FILE__, 'activate_flash_services');
register_deactivation_hook(__FILE__, 'deactivate_flash_services');

/**
 * The core plugin class that is used to define internationalization,
 * admin-specific hooks, and REST endpoints.
 */
require plugin_dir_path(__FILE__) . 'includes/class-flash-services.php';

/**
 * Begins execution of the plugin.
 *
 * Since everything within the plugin is registered via hooks,
 * then kicking off the plugin from this point in the file does
 * not affect the page life cycle.
 *
 * @since    1.0.0
 */
function run_flash_services ()
{

    $plugin = new Flash_Services();
    $plugin->run();
}

run_flash_services();

function run_flash_services_order_handler ()
{
    new Flash_Services_Order();
}

if ( flash_services_is_woocommerce_active() ) {
    run_flash_services_order_handler();
}

function run_flash_services_products_handler ()
{
    new Flash_Services_Products();
}

if ( is_admin() && flash_services_is_woocommerce_active() ) {
    run_flash_services_products_handler();
}

define('FLASH_SERVICES_DIR', plugin_dir_path(__FILE__));
