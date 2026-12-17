<?php

/**
 * "Flash WMS" item in the left admin menu (directly above WooCommerce) and quick links
 * in the plugin list.
 *
 * @package    Flash_Services
 * @subpackage Flash_Services/admin
 */

class Flash_Services_Admin_Menu
{
    private const CAPABILITY  = 'manage_woocommerce';
    private const PAGE_SLUG   = 'flash-wms';
    private const CONFIG_URL  = 'admin.php?page=flash-wms&section=connection';
    private const UPDATES_URL = 'admin.php?page=flash-wms&section=updates';
    private const STOCK_SLUG  = 'flash-services-stock';

    /** Directly above WooCommerce (55.5). */
    private const MENU_POSITION = '55.4';

    private $stock_compare;
    private $settings_page;

    public function __construct ( Flash_Services_Stock_Compare $stock_compare, Flash_Services_Shipping_Tab $settings_page )
    {
        $this->stock_compare = $stock_compare;
        $this->settings_page = $settings_page;
    }

    /**
     * Menu icon: box (warehouse) with a lightning bolt (Flash), as an SVG data URI
     * so WordPress colours it like the other menu icons.
     */
    public static function get_icon_data_uri (): string
    {
        return 'data:image/svg+xml;base64,' . base64_encode(self::get_icon_svg('black'));
    }

    public static function get_icon_svg ( string $color = 'currentColor', int $size = 0 ): string
    {
        $size_attr = $size > 0 ? ' width="' . $size . '" height="' . $size . '"' : '';

        return '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 20 20"' . $size_attr . ' aria-hidden="true" focusable="false">'
               . '<path fill="' . esc_attr($color) . '" fill-rule="evenodd" d="M10 .8 18.2 5 10 9.2 1.8 5 10 .8ZM1.8 6.4l7.5 3.9v8.9L1.8 15.3V6.4Zm16.4 0v8.9l-7.5 3.9v-8.9l7.5-3.9Zm-2.6 1.9-4 5.7h2.3l-.9 3.7 4.1-5.7h-2.3l.8-3.7Z"/>'
               . '</svg>';
    }

    public function register_menu (): void
    {
        $hook = add_menu_page(
            __('Flash WMS', 'flash-services'),
            __('Flash WMS', 'flash-services'),
            self::CAPABILITY,
            self::PAGE_SLUG,
            [ $this->settings_page, 'render_page' ],
            self::get_icon_data_uri(),
            self::MENU_POSITION
        );

        if ( $hook ) {
            add_action('load-' . $hook, [ $this->settings_page, 'maybe_save' ]);
            add_action('admin_enqueue_scripts', function ( $hook_suffix ) use ( $hook ) {
                if ( $hook_suffix === $hook ) {
                    $this->settings_page->enqueue_assets();
                }
            }, 20);
        }

        add_submenu_page(self::PAGE_SLUG, __('Přehled', 'flash-services'), __('Přehled', 'flash-services'), self::CAPABILITY, self::PAGE_SLUG);
        add_submenu_page(self::PAGE_SLUG, __('Nastavení', 'flash-services'), __('Nastavení', 'flash-services'), self::CAPABILITY, self::CONFIG_URL);
        add_submenu_page(
            self::PAGE_SLUG,
            __('Sklad WMS vs. web', 'flash-services'),
            __('Sklad', 'flash-services'),
            self::CAPABILITY,
            self::STOCK_SLUG,
            [ $this->stock_compare, 'render_page' ]
        );
        add_submenu_page(self::PAGE_SLUG, __('Aktualizace', 'flash-services'), __('Aktualizace', 'flash-services'), self::CAPABILITY, self::UPDATES_URL);
    }

    /**
     * Highlights the right submenu item for the section that is open.
     */
    public function highlight_submenu ( $submenu_file )
    {
        $page = isset($_GET['page']) ? sanitize_key(wp_unslash($_GET['page'])) : '';

        if ( self::PAGE_SLUG !== $page ) {
            return $submenu_file;
        }

        $section = isset($_GET['section']) ? sanitize_key(wp_unslash($_GET['section'])) : '';

        if ( '' === $section ) {
            return self::PAGE_SLUG;
        }

        return 'updates' === $section ? self::UPDATES_URL : self::CONFIG_URL;
    }

    /**
     * Old address (WooCommerce > Nastavení > Flash Shipping) → the plugin's own page.
     */
    public function redirect_old_settings_url (): void
    {
        $page = isset($_GET['page']) ? sanitize_key(wp_unslash($_GET['page'])) : '';
        $tab  = isset($_GET['tab']) ? sanitize_key(wp_unslash($_GET['tab'])) : '';

        if ( 'wc-settings' !== $page || 'flash_shipping' !== $tab || 'GET' !== ( $_SERVER['REQUEST_METHOD'] ?? '' ) ) {
            return;
        }

        $args = [];

        foreach ( wp_unslash($_GET) as $key => $value ) {
            if ( is_scalar($value) && !in_array($key, [ 'page', 'tab' ], true) ) {
                $args[sanitize_key($key)] = rawurlencode(sanitize_text_field((string)$value));
            }
        }

        $args = array_merge([ 'page' => self::PAGE_SLUG ], $args);

        wp_safe_redirect(add_query_arg($args, admin_url('admin.php')));
        exit;
    }

    /**
     * Adds "Přehled a nastavení" and "Sklad WMS" links to the plugin row in Plugins.
     */
    public function add_plugin_action_links ( $links ): array
    {
        $links = is_array($links) ? $links : [];

        $own = [
            'settings' => '<a href="' . esc_url(admin_url('admin.php?page=' . self::PAGE_SLUG)) . '">' . esc_html__('Přehled a nastavení', 'flash-services') . '</a>',
            'stock'    => '<a href="' . esc_url(admin_url('admin.php?page=' . self::STOCK_SLUG)) . '">' . esc_html__('Sklad WMS', 'flash-services') . '</a>',
        ];

        return array_merge($own, $links);
    }
}
