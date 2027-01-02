<?php

/**
 * The file that defines the core plugin class
 *
 * A class definition that loads dependencies and registers admin/REST hooks.
 *
 * @link       https://nive.sk
 * @since      1.0.0
 *
 * @package    Flash_Services
 * @subpackage Flash_Services/includes
 */

/**
 * The core plugin class.
 *
 * This is used to define internationalization, admin-specific hooks, and REST endpoints.
 *
 * Also maintains the unique identifier of this plugin as well as the current
 * version of the plugin.
 *
 * @since      1.0.0
 * @package    Flash_Services
 * @subpackage Flash_Services/includes
 * @author     Kopka <praca@kopka.sk>
 */
class Flash_Services
{
    private const SYNC_LOCK_TRANSIENT = 'flash_services_order_sync_lock';

    /**
     * The loader that's responsible for maintaining and registering all hooks that power
     * the plugin.
     *
     * @since    1.0.0
     * @access   protected
     * @var      Flash_Services_Loader $loader Maintains and registers all hooks for the plugin.
     */
    protected $loader;

    /**
     * The unique identifier of this plugin.
     *
     * @since    1.0.0
     * @access   protected
     * @var      string $plugin_name The string used to uniquely identify this plugin.
     */
    protected $plugin_name;

    /**
     * The current version of the plugin.
     *
     * @since    1.0.0
     * @access   protected
     * @var      string $version The current version of the plugin.
     */
    protected $version;

    /**
     * Define the core functionality of the plugin.
     *
     * Set the plugin name and the plugin version that can be used throughout the plugin.
     * Load the dependencies, define the locale, and set the hooks for the admin area.
     *
     * @since    1.0.0
     */
    public function __construct ()
    {
        if ( defined('FLASH_SERVICES_VERSION') ) {
            $this->version = FLASH_SERVICES_VERSION;
        } else {
            $this->version = '1.0.0';
        }
        $this->plugin_name = 'flash-services';

        $this->load_dependencies();
        $this->set_locale();

        if ( $this->is_WooActive() ) {
            if ( is_admin() ) {
                $this->define_admin_hooks();
            }

            $this->define_tracking_hooks();
            $this->define_sync_hooks();
            $this->registerEndpoints();
        }
    }

    /**
     * Registers the automatic WMS order status synchronization (Action Scheduler).
     */
    private function define_sync_hooks (): void
    {
        $scheduler = new Flash_Services_Sync_Scheduler();

        $this->loader->add_action('admin_init', $scheduler, 'maybe_schedule');
        $this->loader->add_action(Flash_Services_Sync_Scheduler::HOOK, $scheduler, 'run');
        $this->loader->add_action(Flash_Services_Sync_Scheduler::CONTINUE_HOOK, $scheduler, 'run_continue', 10, 2);
        $this->loader->add_action(Flash_Services_Sync_Scheduler::MANUAL_HOOK, $scheduler, 'run_manual');

        ( new Flash_Services_Guard() )->register();

        // Re-opening a delivered / returned order (e.g. for a re-shipment) closes its current WMS number.
        add_action(
            'woocommerce_order_status_changed',
            static function ( $order_id, $from, $to, $order = null ) {
                Flash_Services_Order_Sync::mark_reopened_order($order_id, (string)$from, (string)$to, $order);
            },
            10,
            4
        );
    }

    /**
     * Load the required dependencies for this plugin.
     *
     * Include the following files that make up the plugin:
     *
     * - Flash_Services_Loader. Orchestrates the hooks of the plugin.
     * - Flash_Services_i18n. Defines internationalization functionality.
     * - Flash_Services_Admin. Defines all hooks for the admin area.
     *
     * Create an instance of the loader which will be used to register the hooks
     * with WordPress.
     *
     * @since    1.0.0
     * @access   private
     */
    private function load_dependencies ()
    {

        /**
         * The class responsible for orchestrating the actions and filters of the
         * core plugin.
         */
        require_once plugin_dir_path(dirname(__FILE__)) . 'includes/class-flash-services-loader.php';

        /**
         * The class responsible for defining internationalization functionality
         * of the plugin.
         */
        require_once plugin_dir_path(dirname(__FILE__)) . 'includes/class-flash-services-i18n.php';

        /**
         * Api connector
         * of the plugin.
         */
        require_once plugin_dir_path(dirname(__FILE__)) . 'includes/class-flash-services-connector.php';
        require_once plugin_dir_path(dirname(__FILE__)) . 'includes/class-flash-services-notice.php';
        require_once plugin_dir_path(dirname(__FILE__)) . 'includes/class-flash-services-product-helper.php';
        require_once plugin_dir_path(dirname(__FILE__)) . 'includes/class-flash-services-bundle-order-items.php';
        require_once plugin_dir_path(dirname(__FILE__)) . 'includes/class-flash-services-wms-stock.php';
        require_once plugin_dir_path(dirname(__FILE__)) . 'includes/class-flash-services-pickup-external-id-resolver.php';
        require_once plugin_dir_path(dirname(__FILE__)) . 'includes/class-flash-services-order-tracking.php';

        /**
         *  Processing order data
         * of the plugin.
         */
        require_once plugin_dir_path(dirname(__FILE__)) . 'includes/class-flash-services-b2b.php';
        require_once plugin_dir_path(dirname(__FILE__)) . 'includes/class-flash-services-order.php';
        require_once plugin_dir_path(dirname(__FILE__)) . 'includes/class-flash-services-order-sync.php';
        require_once plugin_dir_path(dirname(__FILE__)) . 'includes/class-flash-services-sync-scheduler.php';
        require_once plugin_dir_path(dirname(__FILE__)) . 'includes/class-flash-services-guard.php';

        if ( is_admin() ) {
            require_once plugin_dir_path(dirname(__FILE__)) . 'includes/class-flash-services-products.php';
            require_once plugin_dir_path(dirname(__FILE__)) . 'admin/class-flash-services-admin.php';
            require_once plugin_dir_path(dirname(__FILE__)) . 'admin/class-flash-services-stock-compare.php';
            require_once plugin_dir_path(dirname(__FILE__)) . 'admin/class-flash-services-admin-menu.php';
            require_once plugin_dir_path(dirname(__FILE__)) . 'admin/class-flash-services-overview.php';
            require_once plugin_dir_path(dirname(__FILE__)) . 'admin/class-flash-services-shipping-tab.php';
            require_once plugin_dir_path(dirname(__FILE__)) . 'admin/class-flash-services-update-panel.php';
            require_once plugin_dir_path(dirname(__FILE__)) . 'admin/class-flash-services-order-column.php';
        }

        $this->loader = new Flash_Services_Loader();
    }

    /**
     * Define the locale for this plugin for internationalization.
     *
     * Uses the Flash_Services_i18n class in order to set the domain and to register the hook
     * with WordPress.
     *
     * @since    1.0.0
     * @access   private
     */
    private function set_locale ()
    {

        $plugin_i18n = new Flash_Services_i18n();

        $this->loader->add_action('plugins_loaded', $plugin_i18n, 'load_plugin_textdomain');
    }

    /**
     * The function checks if the WooCommerce plugin is active either on a single site or on a multisite
     * network.
     *
     * @return The function is_WooActive() returns a boolean value. It returns true if the WooCommerce
     * plugin is active either on a single site or on a multisite network, and it returns false if the
     * WooCommerce plugin is not active.
     */
    private function is_WooActive (): bool
    {
        if ( function_exists('flash_services_is_woocommerce_active') ) {
            return flash_services_is_woocommerce_active();
        }

        $active_plugins = (array) apply_filters('active_plugins', get_option('active_plugins', []));

        if ( in_array('woocommerce/woocommerce.php', $active_plugins, true) ) {
            return true;
        }

        return is_multisite()
               && function_exists('is_plugin_active_for_network')
               && is_plugin_active_for_network('woocommerce/woocommerce.php');
    }

    /**
     * Register all of the hooks related to the admin area functionality
     * of the plugin.
     *
     * @since    1.0.0
     * @access   private
     */
    private function define_admin_hooks ()
    {

        $plugin_admin = new Flash_Services_Admin($this->get_plugin_name(), $this->get_version());

        $this->loader->add_action(
            'woocommerce_admin_order_data_after_billing_address',
            $plugin_admin,
            'display_wms_packages_in_order_admin',
            10,
            3,
        );
        $this->loader->add_action('admin_init', $plugin_admin, 'fetch_shipping_methods_from_api');
        $this->loader->add_action('woocommerce_admin_field_flash_services_product_search', $plugin_admin, 'render_product_search_field', 10, 1);
        $this->loader->add_action('woocommerce_admin_field_flash_services_meta_key_input', $plugin_admin, 'render_meta_key_input_field', 10, 1);
        $this->loader->add_action('woocommerce_admin_field_flash_services_shipping_method_multiselect', $plugin_admin, 'render_shipping_method_multiselect_field', 10, 1);
        $this->loader->add_action('woocommerce_admin_field_flash_services_order_payload_preview', $plugin_admin, 'render_order_payload_preview_field', 10, 1);
        $this->loader->add_filter('woocommerce_admin_settings_sanitize_option_flash_shipping_bundle_parent_product_ids', $plugin_admin, 'sanitize_bundle_parent_product_ids', 10, 3);
        $this->loader->add_filter('woocommerce_admin_settings_sanitize_option_flash_shipping_external_id_shipping_methods', $plugin_admin, 'sanitize_external_shipping_method_ids', 10, 3);

        $stock_compare = new Flash_Services_Stock_Compare();

        $overview = new Flash_Services_Overview();

        $this->loader->add_action('admin_post_flash_services_test_connection', $overview, 'handle_test_connection');
        $this->loader->add_action('woocommerce_admin_field_flash_services_connection_test', $overview, 'render_connection_test_field', 10, 1);
        $this->loader->add_action('admin_enqueue_scripts', $overview, 'enqueue_assets');
        $this->loader->add_filter('admin_body_class', $overview, 'add_body_class');

        $admin_menu = new Flash_Services_Admin_Menu($stock_compare, new Flash_Services_Shipping_Tab());

        $this->loader->add_action('admin_init', $admin_menu, 'redirect_old_settings_url', 1);

        $this->loader->add_action('admin_menu', $admin_menu, 'register_menu', 60);
        $this->loader->add_filter('submenu_file', $admin_menu, 'highlight_submenu', 20);

        if ( defined('FLASH_SERVICES_FILE') ) {
            $this->loader->add_filter('plugin_action_links_' . plugin_basename(FLASH_SERVICES_FILE), $admin_menu, 'add_plugin_action_links');
        }
        $this->loader->add_action('admin_post_flash_services_stock_refresh', $stock_compare, 'handle_refresh');
        $this->loader->add_action('admin_post_flash_services_stock_csv', $stock_compare, 'handle_csv_export');

        // "WMS" column in the orders list (HPOS and legacy).
        $order_column = new Flash_Services_Order_Column();

        $this->loader->add_filter('manage_woocommerce_page_wc-orders_columns', $order_column, 'add_column', 20);
        $this->loader->add_filter('manage_edit-shop_order_columns', $order_column, 'add_column', 20);
        $this->loader->add_action('manage_woocommerce_page_wc-orders_custom_column', $order_column, 'render_column', 10, 2);
        $this->loader->add_action('manage_shop_order_posts_custom_column', $order_column, 'render_column', 10, 2);

        $update_panel = new Flash_Services_Update_Panel();

        $this->loader->add_action('woocommerce_admin_field_flash_services_update_status', $update_panel, 'render_field', 10, 1);
        $this->loader->add_action('admin_post_flash_services_check_updates', $update_panel, 'handle_check');
        $this->loader->add_action('admin_post_flash_services_sync_order', $plugin_admin, 'handle_sync_single_order');
        $this->loader->add_action('admin_post_flash_services_sync_all_now', $plugin_admin, 'handle_sync_all_now');
        $this->loader->add_action('woocommerce_process_shop_order_meta', $plugin_admin, 'save_wms_number', 50, 1);
        $this->loader->add_action('woocommerce_admin_order_data_after_order_details', $plugin_admin, 'display_wms_box_in_order_admin', 20, 1);
        $this->loader->add_action('woocommerce_admin_field_flash_services_sync_now', $plugin_admin, 'render_sync_now_field', 10, 1);
    }

    /**
     * Register tracking hooks used by customer e-mails.
     */
    private function define_tracking_hooks (): void
    {
        $order_tracking = new Flash_Services_Order_Tracking();

        $this->loader->add_action('init', $order_tracking, 'register_shortcode');
        $this->loader->add_action('woocommerce_email_order_meta', $order_tracking, 'add_tracking_links_to_email', 20, 4);
        $this->loader->add_filter('viwec_register_replace_shortcode', $order_tracking, 'add_viwec_tracking_replacements', 10, 3);
        $this->loader->add_filter('viwec_register_preview_shortcode', $order_tracking, 'add_viwec_tracking_preview_replacements', 10, 2);
    }

    /**
     * The name of the plugin used to uniquely identify it within the context of
     * WordPress and to define internationalization functionality.
     *
     * @return    string    The name of the plugin.
     * @since     1.0.0
     */
    public function get_plugin_name ()
    {
        return $this->plugin_name;
    }

    /**
     * Retrieve the version number of the plugin.
     *
     * @return    string    The version number of the plugin.
     * @since     1.0.0
     */
    public function get_version ()
    {
        return $this->version;
    }

    /**
     * Register the REST API endpoints.
     *
     * @since    1.0.0
     */
    private function registerEndpoints ()
    {
        add_action(
            'rest_api_init',
            function () {
                register_rest_route(
                    'flash-sync/v1',
                    '/orders/',
                    [
                        'methods'             => [ WP_REST_Server::READABLE, WP_REST_Server::CREATABLE ],
                        'callback'            => [ $this, 'flash_sync_orders_endpoint' ],
                        'permission_callback' => [ $this, 'can_access_sync_orders_endpoint' ],
                    ],
                );
            },
        );
    }

    public function can_access_sync_orders_endpoint ( WP_REST_Request $request )
    {
        if ( current_user_can( 'manage_woocommerce' ) ) {
            return true;
        }

        $stored_sync_secret  = (string)get_option('flash_shipping_sync_secret', '');
        $request_sync_secret = (string)$request->get_header('X-Flash-Sync-Secret');
        $allow_query_auth    = 'yes' === get_option('flash_shipping_allow_sync_query_auth', 'yes');
        $allow_legacy_auth   = 'yes' === get_option('flash_shipping_allow_legacy_sync_auth', 'yes');
        $used_query_auth     = false;

        if ( '' === $request_sync_secret && $allow_query_auth ) {
            $request_sync_secret = (string)$request->get_param('flash_sync_secret');
            $used_query_auth     = '' !== $request_sync_secret;
        }

        if (
            '' !== $stored_sync_secret
            && hash_equals($stored_sync_secret, $request_sync_secret)
        ) {
            $this->log_query_auth_warning($used_query_auth);

            return true;
        }

        if ( !$allow_legacy_auth ) {
            return $this->get_unauthorized_sync_error($request_sync_secret, '', $used_query_auth);
        }

        $stored_token  = (string) get_option( 'flash_shipping_api_token', '' );
        $stored_secret = (string) get_option( 'flash_shipping_api_secret', '' );
        $request_token  = (string) $request->get_header( 'X-ApiToken' );
        $request_secret = (string) $request->get_header( 'X-ApiSecret' );

        if ( '' === $request_token && $allow_query_auth ) {
            $request_token  = (string) $request->get_param( 'flash_token' );
            $used_query_auth = '' !== $request_token;
        }

        if ( '' === $request_secret && $allow_query_auth ) {
            $request_secret = (string) $request->get_param( 'flash_secret' );
            $used_query_auth = $used_query_auth || '' !== $request_secret;
        }

        if (
            '' !== $stored_token
            && '' !== $stored_secret
            && hash_equals( $stored_token, $request_token )
            && hash_equals( $stored_secret, $request_secret )
        ) {
            $this->log_query_auth_warning($used_query_auth);

            return true;
        }

        return $this->get_unauthorized_sync_error($request_token, $request_secret, $used_query_auth);
    }

    /**
     * Logs use of credentials in a URL without recording their values.
     */
    private function log_query_auth_warning ( bool $used_query_auth ): void
    {
        if ( !$used_query_auth ) {
            return;
        }

        $this->log_event(
            'warning',
            'Flash sync endpoint used query string credentials. Use authentication headers instead.',
            [ 'endpoint' => 'flash-sync/v1/orders' ]
        );
    }

    /**
     * Builds a consistent unauthorized response for the synchronization endpoint.
     */
    private function get_unauthorized_sync_error ( string $request_token, string $request_secret, bool $used_query_auth ): WP_Error
    {
        $this->log_event(
            'warning',
            'Unauthorized Flash sync endpoint request.',
            [
                'endpoint'       => 'flash-sync/v1/orders',
                'has_token'      => '' !== $request_token ? 'yes' : 'no',
                'has_secret'     => '' !== $request_secret ? 'yes' : 'no',
                'used_query_auth' => $used_query_auth ? 'yes' : 'no',
            ]
        );

        return new WP_Error(
            'flash_services_forbidden',
            __( 'Unauthorized request.', 'flash-services' ),
            [ 'status' => 401 ]
        );
    }

    public function flash_sync_orders_endpoint ( WP_REST_Request $request )
    {
        if ( get_transient(self::SYNC_LOCK_TRANSIENT) ) {
            return new WP_Error(
                'flash_services_sync_locked',
                __('Order synchronization is already running.', 'flash-services'),
                [ 'status' => 409 ]
            );
        }

        if ( !class_exists('Flash_Services_Order_Sync') ) {
            require_once plugin_dir_path(dirname(__FILE__)) . 'includes/class-flash-services-order-sync.php';
        }

        $limit  = (int)$request->get_param('limit') ?: 20;
        $page   = (int)$request->get_param('page') ?: 1;
        $run_id = sanitize_key((string)$request->get_param('run_id'));

        $limit = max( 1, min( 50, $limit ) );
        $page  = max( 1, $page );

        set_transient(self::SYNC_LOCK_TRANSIENT, wp_generate_password(20, false, false), 15 * MINUTE_IN_SECONDS);

        try {
            $sync   = new Flash_Services_Order_Sync();
            $result = $sync->sync_batch($limit, $page, $run_id);
        } finally {
            delete_transient(self::SYNC_LOCK_TRANSIENT);
        }

        $response = [
            'message'   => $result['message'] ?? '',
            'processed' => $result['processed'] ?? [],
            'failed'    => $result['failed'] ?? [],
        ];

        if ( ! empty($result['has_more']) ) {
            $next_run_id          = sanitize_key((string)($result['run_id'] ?? ''));
            $response['run_id']   = $next_run_id;
            $response['next_url'] = add_query_arg(
                [
                    'limit'  => $limit,
                    'page'   => $page + 1,
                    'run_id' => $next_run_id,
                ],
                rest_url('flash-sync/v1/orders/')
            );
        }

        if ( !empty($result['error']) ) {
            $status_code = 400;
        } else {
            $status_code = !empty($response['failed']) && empty($response['processed']) ? 502 : 200;
        }

        return new WP_REST_Response($response, $status_code);
    }

    private function log_event ( $level, $message, array $context = [] ): void
    {
        $context['source'] = 'flash-services';

        if ( function_exists('wc_get_logger') ) {
            wc_get_logger()->log($level, $message, $context);

            return;
        }

        if ( defined('WP_DEBUG') && WP_DEBUG ) {
            error_log('[flash-services] ' . $message . ' ' . wp_json_encode($context));
        }
    }

    /**
     * Run the loader to execute all of the hooks with WordPress.
     *
     * @since    1.0.0
     */
    public function run ()
    {
        $this->loader->run();
    }

    /**
     * The reference to the class that orchestrates the hooks with the plugin.
     *
     * @return    Flash_Services_Loader    Orchestrates the hooks of the plugin.
     * @since     1.0.0
     */
    public function get_loader ()
    {
        return $this->loader;
    }

}
