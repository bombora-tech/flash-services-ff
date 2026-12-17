<?php

/**
 * "Flash WMS" item in the left admin menu (below WooCommerce) and quick links
 * in the plugin list.
 *
 * @package    Flash_Services
 * @subpackage Flash_Services/admin
 */

class Flash_Services_Admin_Menu
{
    private const CAPABILITY   = 'manage_woocommerce';
    private const SETTINGS_URL = 'admin.php?page=wc-settings&tab=flash_shipping';
    private const UPDATES_URL  = 'admin.php?page=wc-settings&tab=flash_shipping&section=updates';
    private const CONFIG_URL   = 'admin.php?page=wc-settings&tab=flash_shipping&section=connection';
    private const STOCK_SLUG   = 'flash-services-stock';

    /** Just below WooCommerce (55.5) and Products (55.6). */
    private const MENU_POSITION = '55.7';

    private $stock_compare;

    public function __construct ( Flash_Services_Stock_Compare $stock_compare )
    {
        $this->stock_compare = $stock_compare;
    }

    public function register_menu (): void
    {
        add_menu_page(
            __('Flash WMS', 'flash-services'),
            __('Flash WMS', 'flash-services'),
            self::CAPABILITY,
            self::SETTINGS_URL,
            '',
            'dashicons-archive',
            self::MENU_POSITION
        );

        add_submenu_page(
            self::SETTINGS_URL,
            __('Přehled', 'flash-services'),
            __('Přehled', 'flash-services'),
            self::CAPABILITY,
            self::SETTINGS_URL
        );

        add_submenu_page(
            self::SETTINGS_URL,
            __('Nastavení', 'flash-services'),
            __('Nastavení', 'flash-services'),
            self::CAPABILITY,
            self::CONFIG_URL
        );

        add_submenu_page(
            self::SETTINGS_URL,
            __('Sklad WMS vs. web', 'flash-services'),
            __('Sklad', 'flash-services'),
            self::CAPABILITY,
            self::STOCK_SLUG,
            [ $this->stock_compare, 'render_page' ]
        );

        add_submenu_page(
            self::SETTINGS_URL,
            __('Aktualizace', 'flash-services'),
            __('Aktualizace', 'flash-services'),
            self::CAPABILITY,
            self::UPDATES_URL
        );
    }

    /**
     * Keeps "Flash WMS" highlighted on the Flash Shipping settings tab (it lives under WooCommerce > Settings).
     */
    public function highlight_parent ( $parent_file )
    {
        return $this->is_flash_settings_screen() ? self::SETTINGS_URL : $parent_file;
    }

    public function highlight_submenu ( $submenu_file )
    {
        if ( !$this->is_flash_settings_screen() ) {
            return $submenu_file;
        }

        $section = isset($_GET['section']) ? sanitize_key(wp_unslash($_GET['section'])) : '';

        if ( '' === $section ) {
            return self::SETTINGS_URL;
        }

        return 'updates' === $section ? self::UPDATES_URL : self::CONFIG_URL;
    }

    /**
     * Adds "Nastavení" and "Sklad WMS" links to the plugin row in Plugins.
     */
    public function add_plugin_action_links ( $links ): array
    {
        $links = is_array($links) ? $links : [];

        $own = [
            'settings' => '<a href="' . esc_url(admin_url(self::SETTINGS_URL)) . '">' . esc_html__('Přehled a nastavení', 'flash-services') . '</a>',
            'stock'    => '<a href="' . esc_url(admin_url('admin.php?page=' . self::STOCK_SLUG)) . '">' . esc_html__('Sklad WMS', 'flash-services') . '</a>',
        ];

        return array_merge($own, $links);
    }

    private function is_flash_settings_screen (): bool
    {
        $page = isset($_GET['page']) ? sanitize_key(wp_unslash($_GET['page'])) : '';
        $tab  = isset($_GET['tab']) ? sanitize_key(wp_unslash($_GET['tab'])) : '';

        return 'wc-settings' === $page && 'flash_shipping' === $tab;
    }
}
