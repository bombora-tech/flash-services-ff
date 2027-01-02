<?php

/**
 * Overview (dashboard), shared header/navigation, connection test and admin styles.
 *
 * @package    Flash_Services
 * @subpackage Flash_Services/admin
 */

class Flash_Services_Overview
{
    public const TEST_OPTION   = 'flash_services_connection_test';
    private const SETTINGS_URL = 'admin.php?page=flash-wms';
    private const STOCK_SLUG   = 'flash-services-stock';

    /**
     * Sections of the Flash WMS settings tab, in display order.
     */
    public static function get_sections (): array
    {
        return [
            ''           => __('Přehled', 'flash-services'),
            'connection' => __('Připojení', 'flash-services'),
            'orders'     => __('Odesílání objednávek', 'flash-services'),
            'sync'       => __('Stavy objednávek', 'flash-services'),
            'shipping'   => __('Dopravy', 'flash-services'),
            'advanced'   => __('Pokročilé', 'flash-services'),
            'updates'    => __('Aktualizace', 'flash-services'),
        ];
    }

    public static function section_url ( string $section = '' ): string
    {
        return admin_url(self::SETTINGS_URL . ( '' !== $section ? '&section=' . $section : '' ));
    }

    /**
     * Header with title, environment badge and navigation; $active is a section key or 'stock'.
     */
    public static function render_header ( string $active = '' ): void
    {
        $is_dev  = 'yes' === get_option('flash_shipping_dev_mode', 'no');
        $version = defined('FLASH_SERVICES_VERSION') ? FLASH_SERVICES_VERSION : '';

        echo '<div class="fs-header">';
        echo '<div class="fs-header__title"><span class="fs-header__icon">' . Flash_Services_Admin_Menu::get_icon_svg('currentColor', 26) . '</span>';
        echo '<div><h1>' . esc_html__('Flash WMS', 'flash-services') . '</h1>';
        echo '<p>' . esc_html__('Napojení e-shopu na sklad (Stockisimo)', 'flash-services') . '</p></div></div>';
        echo '<div class="fs-header__badges">';
        echo $is_dev
            ? '<span class="fs-badge fs-badge--warn">' . esc_html__('Testovací server', 'flash-services') . '</span>'
            : '<span class="fs-badge fs-badge--ok">' . esc_html__('Ostrý sklad', 'flash-services') . '</span>';
        echo '<span class="fs-badge">v' . esc_html($version) . '</span>';
        echo '</div></div>';

        echo '<nav class="fs-nav" aria-label="' . esc_attr__('Flash WMS', 'flash-services') . '">';

        foreach ( self::get_sections() as $key => $label ) {
            printf(
                '<a href="%1$s" class="fs-nav__item%2$s"%3$s>%4$s</a>',
                esc_url(self::section_url($key)),
                $key === $active ? ' is-active' : '',
                $key === $active ? ' aria-current="page"' : '',
                esc_html($label)
            );

            if ( 'sync' === $key ) {
                printf(
                    '<a href="%1$s" class="fs-nav__item%2$s"%3$s>%4$s</a>',
                    esc_url(admin_url('admin.php?page=' . self::STOCK_SLUG)),
                    'stock' === $active ? ' is-active' : '',
                    'stock' === $active ? ' aria-current="page"' : '',
                    esc_html__('Sklad', 'flash-services')
                );
            }
        }

        echo '</nav>';
    }

    /**
     * Overview page: state of connection, sending, status sync, stock and version at a glance.
     */
    public static function render_dashboard (): void
    {
        self::render_action_notices();

        echo '<div class="fs-grid">';
        self::card_sending();
        self::card_sync();
        self::card_connection();
        self::card_stock();
        self::card_version();
        self::card_help();
        echo '</div>';
    }

    private static function card_open ( string $title, string $icon, string $state = '', string $state_label = '' ): void
    {
        echo '<section class="fs-card"><header class="fs-card__head">';
        echo '<h2><span class="dashicons ' . esc_attr($icon) . '" aria-hidden="true"></span>' . esc_html($title) . '</h2>';

        if ( '' !== $state ) {
            echo '<span class="fs-pill fs-pill--' . esc_attr($state) . '">' . esc_html($state_label) . '</span>';
        }

        echo '</header><div class="fs-card__body">';
    }

    private static function card_close ( string $actions_html = '' ): void
    {
        echo '</div>';

        if ( '' !== $actions_html ) {
            echo '<footer class="fs-card__foot">' . $actions_html . '</footer>'; // Built from escaped parts.
        }

        echo '</section>';
    }

    private static function row ( string $label, string $value_html ): void
    {
        echo '<div class="fs-row"><span class="fs-row__label">' . esc_html($label) . '</span><span class="fs-row__value">' . $value_html . '</span></div>';
    }

    private static function card_connection (): void
    {
        $has_keys = '' !== (string)get_option('flash_shipping_api_token', '') && '' !== (string)get_option('flash_shipping_api_secret', '');
        $test     = get_option(self::TEST_OPTION, []);
        $tested   = is_array($test) && !empty($test['time']);

        if ( !$has_keys ) {
            $state = [ 'bad', __('Nenastaveno', 'flash-services') ];
        } elseif ( $tested && empty($test['ok']) ) {
            $state = [ 'bad', __('Chyba spojení', 'flash-services') ];
        } elseif ( $tested ) {
            $state = [ 'ok', __('Funguje', 'flash-services') ];
        } else {
            $state = [ 'neutral', __('Neověřeno', 'flash-services') ];
        }

        self::card_open(__('Připojení', 'flash-services'), 'dashicons-admin-links', $state[0], $state[1]);

        self::row(
            __('Server', 'flash-services'),
            'yes' === get_option('flash_shipping_dev_mode', 'no')
                ? esc_html__('Testovací (demo)', 'flash-services')
                : esc_html__('Ostrý sklad', 'flash-services')
        );
        self::row(__('Přístupové údaje', 'flash-services'), $has_keys ? esc_html__('Vyplněno', 'flash-services') : '<strong>' . esc_html__('Chybí', 'flash-services') . '</strong>');

        if ( $tested ) {
            self::row(
                __('Poslední test', 'flash-services'),
                esc_html(wp_date('j. n. Y H:i', (int)$test['time'])) . ( !empty($test['message']) ? '<br><span class="fs-muted">' . esc_html($test['message']) . '</span>' : '' )
            );
        }

        self::card_close(
            self::test_button()
            . '<a class="button-link" href="' . esc_url(self::section_url('connection')) . '">' . esc_html__('Nastavení připojení', 'flash-services') . '</a>'
        );
    }

    private static function card_sending (): void
    {
        $pending = self::count_pending_sends();
        $failed  = self::get_failed_orders();
        $overdue = Flash_Services_Guard::get_overdue_orders();
        $waiting = Flash_Services_Guard::get_orders_on_hold(Flash_Services_B2B::HOLD_CARRIER);

        // Orders waiting for a person are not failures, even when an older attempt left an error.
        $failed = array_values(array_filter($failed, static fn( $order ) => '' === Flash_Services_B2B::get_hold_reason($order)));

        // Waiting too long is a problem even when no attempt has failed yet.
        foreach ( $overdue as $order ) {
            if ( !in_array($order->get_id(), array_map(static function ( $o ) { return $o->get_id(); }, $failed), true) ) {
                $failed[] = $order;
            }
        }

        $state = empty($failed)
            ? [ 'ok', __('Bez chyb', 'flash-services') ]
            : [ 'bad', sprintf(_n('%d neodeslaná', '%d neodeslané', count($failed), 'flash-services'), count($failed)) ];

        self::card_open(__('Odesílání objednávek', 'flash-services'), 'dashicons-upload', $state[0], $state[1]);

        self::row(__('Čeká ve frontě', 'flash-services'), esc_html((string)$pending));

        if ( empty($failed) && empty($waiting) ) {
            echo '<p class="fs-muted">' . esc_html__('Všechny objednávky ve stavu Zpracovává se jsou odeslané do skladu, nebo se právě odesílají.', 'flash-services') . '</p>';
        } elseif ( !empty($failed) ) {
            echo '<p class="fs-card__subtitle">' . esc_html__('Neodeslané objednávky', 'flash-services') . '</p><ul class="fs-list">';

            foreach ( array_slice($failed, 0, 6) as $order ) {
                printf(
                    '<li><a href="%1$s">#%2$s</a> <span class="fs-muted">%3$s</span></li>',
                    esc_url($order->get_edit_order_url()),
                    esc_html($order->get_order_number()),
                    esc_html(wp_trim_words((string)$order->get_meta(Flash_Services_Order::META_SEND_ERROR, true) ?: __('Čeká déle než 15 minut, plugin ji odešle při další kontrole.', 'flash-services'), 12))
                );
            }

            echo '</ul><p class="fs-muted">' . esc_html__('Po opravě: Objednávky → označit → Hromadné akce → Odeslat do WMS.', 'flash-services') . '</p>';
        }

        if ( !empty($waiting) ) {
            echo '<p class="fs-card__subtitle">' . esc_html__('Čeká na výběr dopravce', 'flash-services') . '</p><ul class="fs-list">';

            foreach ( $waiting as $order ) {
                printf('<li><a href="%1$s">#%2$s</a></li>', esc_url($order->get_edit_order_url()), esc_html($order->get_order_number()));
            }

            echo '</ul>';
        }

        $last_guard = (int)get_option(Flash_Services_Guard::LAST_CHECK, 0);

        self::row(
            __('Pojistka proti neodeslání', 'flash-services'),
            $last_guard ? esc_html(sprintf(__('poslední kontrola %s', 'flash-services'), wp_date('j. n. Y H:i', $last_guard))) : esc_html__('zatím neproběhla', 'flash-services')
        );

        if ( Flash_Services_Guard::is_queue_delayed() ) {
            echo '<p><span class="fs-pill fs-pill--warn">' . esc_html__('Fronta webu má zpoždění', 'flash-services') . '</span> <span class="fs-muted">'
                 . esc_html__('Úlohy na pozadí čekají déle než 30 minut. Objednávky se odesílají i tak, ale zkontrolujte cron na hostingu.', 'flash-services') . '</span></p>';
        }

        self::card_close(
            '<a class="button" href="' . esc_url(admin_url('admin.php?page=wc-orders&status=wc-processing')) . '">' . esc_html__('Objednávky ke zpracování', 'flash-services') . '</a>'
            . '<a class="button-link" href="' . esc_url(self::section_url('orders')) . '">' . esc_html__('Nastavení odesílání', 'flash-services') . '</a>'
        );
    }

    private static function card_sync (): void
    {
        $enabled  = class_exists('Flash_Services_Sync_Scheduler') && Flash_Services_Sync_Scheduler::is_enabled();
        $last_run = get_option('flash_services_last_auto_sync', []);
        $next     = function_exists('as_next_scheduled_action') ? as_next_scheduled_action('flash_services_sync_orders', null, 'flash-services') : false;

        $errors   = is_array($last_run) ? (array)( $last_run['errors'] ?? [] ) : [];

        self::card_open(
            __('Stavy objednávek', 'flash-services'),
            'dashicons-update',
            $errors ? 'warn' : ( $enabled ? 'ok' : 'neutral' ),
            $errors ? sprintf(__('Chyby: %d', 'flash-services'), count($errors)) : ( $enabled ? __('Automaticky', 'flash-services') : __('Vypnuto', 'flash-services') )
        );

        if ( is_array($last_run) && !empty($last_run['time']) ) {
            self::row(__('Poslední kontrola', 'flash-services'), esc_html(wp_date('j. n. Y H:i', (int)$last_run['time'])));
            self::row(__('Zkontrolováno', 'flash-services'), esc_html(sprintf(__('%1$d objednávek, chyb %2$d', 'flash-services'), (int)( $last_run['processed'] ?? 0 ), (int)( $last_run['failed'] ?? 0 ))));
        } else {
            self::row(__('Poslední kontrola', 'flash-services'), esc_html__('zatím neproběhla', 'flash-services'));
        }

        if ( $enabled && is_int($next) ) {
            self::row(__('Další kontrola', 'flash-services'), esc_html(wp_date('H:i', $next)));
        }

        self::render_sync_errors($errors);

        self::card_close(
            '<a class="button" href="' . esc_url(wp_nonce_url(admin_url('admin-post.php?action=flash_services_sync_all_now'), 'flash_services_sync_all_now')) . '">' . esc_html__('Zkontrolovat teď', 'flash-services') . '</a>'
            . '<a class="button-link" href="' . esc_url(self::section_url('sync')) . '">' . esc_html__('Nastavení stavů', 'flash-services') . '</a>'
        );
    }

    private static function card_stock (): void
    {
        self::card_open(__('Sklad', 'flash-services'), 'dashicons-chart-bar');

        echo '<p>' . esc_html__('Porovnání množství ve WMS a na webu pro každé SKU, s exportem do Excelu.', 'flash-services') . '</p>';
        echo '<p class="fs-muted">' . esc_html__('Nové produkty pošlete do WMS v seznamu produktů: označit → Hromadné akce → Odeslat do WMS (včetně EAN).', 'flash-services') . '</p>';

        self::card_close(
            '<a class="button" href="' . esc_url(admin_url('admin.php?page=' . self::STOCK_SLUG)) . '">' . esc_html__('Otevřít sklad', 'flash-services') . '</a>'
            . '<a class="button-link" href="' . esc_url(admin_url('edit.php?post_type=product')) . '">' . esc_html__('Produkty', 'flash-services') . '</a>'
        );
    }

    private static function card_version (): void
    {
        $checker = function_exists('flash_services_get_update_checker') ? flash_services_get_update_checker() : null;
        $update  = $checker ? $checker->getUpdate() : null;

        self::card_open(
            __('Verze pluginu', 'flash-services'),
            'dashicons-admin-plugins',
            $update ? 'warn' : 'ok',
            $update ? __('Je nová verze', 'flash-services') : __('Aktuální', 'flash-services')
        );

        self::row(__('Nainstalováno', 'flash-services'), esc_html(defined('FLASH_SERVICES_VERSION') ? FLASH_SERVICES_VERSION : ''));

        if ( $update ) {
            self::row(__('K dispozici', 'flash-services'), '<strong>' . esc_html((string)$update->version) . '</strong>');
        }

        self::card_close('<a class="button" href="' . esc_url(self::section_url('updates')) . '">' . esc_html__('Aktualizace', 'flash-services') . '</a>');
    }

    private static function card_help (): void
    {
        self::card_open(__('Jak to funguje', 'flash-services'), 'dashicons-info-outline');

        echo '<ol class="fs-steps">';
        echo '<li>' . wp_kses_post(__('Objednávka přejde do <strong>Zpracovává se</strong> → plugin ji na pozadí pošle do WMS.', 'flash-services')) . '</li>';
        echo '<li>' . wp_kses_post(__('Sklad ji zabalí → objednávka se přepne na <strong>Zabaleno</strong>.', 'flash-services')) . '</li>';
        echo '<li>' . wp_kses_post(__('Převezme ji dopravce → <strong>Na cestě</strong>, zákazník dostane e-mail se sledováním.', 'flash-services')) . '</li>';
        echo '<li>' . wp_kses_post(__('Doručení nebo vrácení → stav podle nastavení (<strong>Dokončeno</strong> / <strong>Vráceno na sklad</strong>).', 'flash-services')) . '</li>';
        echo '</ol>';
        echo '<p class="fs-muted">' . esc_html__('U každé objednávky je vlevo rámeček Flash WMS se stavem ze skladu a tlačítkem pro okamžitou synchronizaci.', 'flash-services') . '</p>';

        self::card_close();
    }

    /**
     * Orders that failed to reach the WMS (send error recorded, not marked as sent).
     *
     * @return WC_Order[]
     */
    private static function get_failed_orders (): array
    {
        if ( !function_exists('wc_get_orders') || !class_exists('Flash_Services_Order') ) {
            return [];
        }

        return wc_get_orders([
            'limit'      => 20,
            'orderby'    => 'date',
            'order'      => 'DESC',
            'status'     => [ 'wc-processing', 'wc-on-hold' ],
            'meta_query' => [
                'relation' => 'AND',
                [ 'key' => Flash_Services_Order::META_SEND_ERROR, 'compare' => 'EXISTS' ],
                [ 'key' => Flash_Services_Order::META_SENT, 'compare' => 'NOT EXISTS' ],
            ],
        ]);
    }

    private static function count_pending_sends (): int
    {
        if ( !function_exists('as_get_scheduled_actions') || !class_exists('Flash_Services_Order') ) {
            return 0;
        }

        $ids = as_get_scheduled_actions(
            [
                'hook'     => Flash_Services_Order::SEND_HOOK,
                'group'    => Flash_Services_Order::GROUP,
                'status'   => 'pending',
                'per_page' => 500,
            ],
            'ids'
        );

        return is_array($ids) ? count($ids) : 0;
    }

    // ------------------------------------------------------------------
    // Connection test
    // ------------------------------------------------------------------

    private static function test_button (): string
    {
        return '<a class="button button-primary" href="' . esc_url(wp_nonce_url(admin_url('admin-post.php?action=flash_services_test_connection'), 'flash_services_test_connection')) . '">'
               . esc_html__('Otestovat připojení', 'flash-services') . '</a>';
    }

    /**
     * Settings field "flash_services_connection_test" (Připojení section).
     */
    public function render_connection_test_field ( $value ): void
    {
        $title = isset($value['title']) ? (string)$value['title'] : (string)( $value['name'] ?? '' );
        $test  = get_option(self::TEST_OPTION, []);

        echo '<tr valign="top"><th scope="row" class="titledesc">' . esc_html($title) . '</th><td class="forminp">';
        echo self::test_button(); // Escaped inside.

        if ( is_array($test) && !empty($test['time']) ) {
            printf(
                ' <span class="fs-pill fs-pill--%1$s">%2$s</span> <span class="fs-muted">%3$s – %4$s</span>',
                !empty($test['ok']) ? 'ok' : 'bad',
                !empty($test['ok']) ? esc_html__('Funguje', 'flash-services') : esc_html__('Chyba', 'flash-services'),
                esc_html(wp_date('j. n. Y H:i', (int)$test['time'])),
                esc_html((string)( $test['message'] ?? '' ))
            );
        }

        echo '<p class="description">' . esc_html__('Nejdřív uložte změny, test použije uložené údaje.', 'flash-services') . '</p>';
        echo '</td></tr>';
    }

    /**
     * Calls GET shipping_type/ and stores the result.
     */
    public function handle_test_connection (): void
    {
        if ( !current_user_can('manage_woocommerce') ) {
            wp_die(esc_html__('Nemáte oprávnění.', 'flash-services'), 403);
        }

        check_admin_referer('flash_services_test_connection');

        $connector = new Flash_Services_Connector();
        $response  = $connector->get_response_get('shipping_type/');

        if ( is_array($response) ) {
            $count   = isset($response['results']) && is_array($response['results']) ? count($response['results']) : count($response);
            $message = sprintf(__('WMS odpovídá, načteno %d typů doprav.', 'flash-services'), $count);
            $ok      = true;
        } else {
            $message = $connector->get_error_status() ?: __('WMS neodpovídá.', 'flash-services');
            $ok      = false;
        }

        update_option(self::TEST_OPTION, [ 'time' => time(), 'ok' => $ok, 'message' => $message ], false);

        $back = wp_get_referer() ?: self::section_url();

        wp_safe_redirect(add_query_arg('flash_test', $ok ? 'ok' : 'failed', $back));
        exit;
    }

    private static function render_action_notices (): void
    {
        $test = isset($_GET['flash_test']) ? sanitize_key(wp_unslash($_GET['flash_test'])) : '';
        $sync = isset($_GET['flash_sync_all']) ? sanitize_key(wp_unslash($_GET['flash_sync_all'])) : '';

        if ( 'ok' === $test ) {
            echo '<div class="notice notice-success inline"><p>' . esc_html__('Spojení s WMS funguje.', 'flash-services') . '</p></div>';
        } elseif ( 'failed' === $test ) {
            echo '<div class="notice notice-error inline"><p>' . esc_html__('Spojení s WMS se nepodařilo – podrobnosti jsou v kartě Připojení.', 'flash-services') . '</p></div>';
        }

        self::render_sync_notice($sync);
    }

    /**
     * Result of the "Zkontrolovat teď" button.
     */
    public static function render_sync_notice ( string $result ): void
    {
        if ( 'busy' === $result ) {
            echo '<div class="notice notice-warning inline"><p>' . esc_html__('Kontrola stavů právě běží. Zkuste to znovu za pár minut.', 'flash-services') . '</p></div>';
        } elseif ( 'done' === $result ) {
            $last_run = get_option('flash_services_last_auto_sync', []);

            echo '<div class="notice notice-success inline"><p>' . esc_html(
                is_array($last_run) && empty($last_run['finished'])
                    ? __('Zkontrolována první část objednávek, zbytek se dokončí na pozadí.', 'flash-services')
                    : __('Stavy objednávek jsou zkontrolované.', 'flash-services')
            ) . '</p></div>';
        }
    }

    /**
     * Orders whose status could not be read in the last check, with the reason.
     */
    private static function render_sync_errors ( array $errors ): void
    {
        if ( empty($errors) ) {
            return;
        }

        echo '<details class="fs-details" open><summary>' . esc_html(sprintf(__('Objednávky s chybou (%d)', 'flash-services'), count($errors))) . '</summary><ul class="fs-list">';

        foreach ( $errors as $error ) {
            $order = wc_get_order((int)( $error['order_id'] ?? 0 ));

            if ( !$order ) {
                continue;
            }

            printf(
                '<li><a href="%1$s">#%2$s</a> (%3$s) <span class="fs-muted">%4$s</span></li>',
                esc_url($order->get_edit_order_url()),
                esc_html($order->get_order_number()),
                esc_html(wc_get_order_status_name($order->get_status())),
                esc_html(
                    !empty($error['missing'])
                        ? sprintf(__('Výdejka %s ve WMS není.', 'flash-services'), (string)( $error['order_number'] ?? '' ))
                        : (string)( $error['message'] ?? '' )
                )
            );
        }

        echo '</ul></details>';
    }

    // ------------------------------------------------------------------
    // Assets
    // ------------------------------------------------------------------

    public static function is_plugin_screen (): bool
    {
        $page = isset($_GET['page']) ? sanitize_key(wp_unslash($_GET['page'])) : '';
        return 'flash-wms' === $page || self::STOCK_SLUG === $page;
    }

    private static function is_order_screen (): bool
    {
        $screen = function_exists('get_current_screen') ? get_current_screen() : null;

        return $screen && in_array($screen->id, [ 'woocommerce_page_wc-orders', 'shop_order', 'edit-shop_order' ], true);
    }

    public function enqueue_assets (): void
    {
        if ( !self::is_plugin_screen() && !self::is_order_screen() ) {
            return;
        }

        wp_enqueue_style(
            'flash-services-admin',
            plugins_url('admin/css/flash-services-admin.css', FLASH_SERVICES_FILE),
            [],
            defined('FLASH_SERVICES_VERSION') ? FLASH_SERVICES_VERSION : false
        );
    }

    public function add_body_class ( $classes ): string
    {
        return self::is_plugin_screen() ? $classes . ' fs-screen' : (string)$classes;
    }
}
