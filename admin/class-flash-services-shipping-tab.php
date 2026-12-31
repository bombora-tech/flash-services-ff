<?php

/**
 * Settings page of the plugin: Flash WMS (own admin menu item).
 *
 * Fields are rendered and saved with WooCommerce's settings API (WC_Admin_Settings),
 * so the stored option names stay the same as in the former WooCommerce settings tab.
 */
class Flash_Services_Shipping_Tab
{
    public const PAGE_SLUG  = 'flash-wms';
    private const NONCE     = 'flash_wms_settings';
    private const PICKUP_SUGGESTIONS_TRANSIENT = 'flash_services_pickup_meta_suggestions';

    private $recent_pickup_meta_key_suggestions = null;

    public static function current_section (): string
    {
        $section  = isset($_GET['section']) ? sanitize_key(wp_unslash($_GET['section'])) : '';
        $sections = Flash_Services_Overview::get_sections();

        return isset($sections[$section]) ? $section : '';
    }

    private static function load_wc_settings_api (): bool
    {
        if ( !class_exists('WC_Admin_Settings') && function_exists('WC') ) {
            $file = WC()->plugin_path() . '/includes/admin/class-wc-admin-settings.php';

            if ( file_exists($file) ) {
                include_once $file;
            }
        }

        return class_exists('WC_Admin_Settings');
    }

    /**
     * Saves the posted section (runs on load-<page>, before any output) and redirects back.
     */
    public function maybe_save (): void
    {
        if ( 'POST' !== ( $_SERVER['REQUEST_METHOD'] ?? '' ) || empty($_POST['flash_wms_save']) ) {
            return;
        }

        if ( !current_user_can('manage_woocommerce') ) {
            wp_die(esc_html__('Nemáte oprávnění.', 'flash-services'), 403);
        }

        check_admin_referer(self::NONCE);

        $section = self::current_section();

        if ( '' === $section || !self::load_wc_settings_api() ) {
            return;
        }

        WC_Admin_Settings::save_fields($this->get_settings($section));

        wp_safe_redirect(add_query_arg(
            [ 'page' => self::PAGE_SLUG, 'section' => $section, 'saved' => 1 ],
            admin_url('admin.php')
        ));
        exit;
    }

    public function enqueue_assets (): void
    {
        // WooCommerce field styles, help tips and product/enhanced selects.
        foreach ( [ 'woocommerce_admin_styles' ] as $style ) {
            if ( wp_style_is($style, 'registered') ) {
                wp_enqueue_style($style);
            }
        }

        foreach ( [ 'woocommerce_admin', 'wc-enhanced-select', 'jquery-tiptip' ] as $script ) {
            if ( wp_script_is($script, 'registered') ) {
                wp_enqueue_script($script);
            }
        }
    }

    public function render_page (): void
    {
        if ( !current_user_can('manage_woocommerce') ) {
            return;
        }

        $section = self::current_section();

        echo '<div class="wrap fs-wrap">';
        echo '<h1 class="screen-reader-text">' . esc_html__('Flash WMS', 'flash-services') . '</h1>';
        Flash_Services_Overview::render_header($section);

        if ( '' === $section ) {
            Flash_Services_Overview::render_dashboard();
            echo '</div>';

            return;
        }

        if ( !empty($_GET['saved']) ) {
            echo '<div class="notice notice-success is-dismissible inline"><p>' . esc_html__('Nastavení uloženo.', 'flash-services') . '</p></div>';
        }

        if ( !self::load_wc_settings_api() ) {
            echo '<div class="notice notice-error inline"><p>' . esc_html__('Nastavení vyžaduje aktivní WooCommerce.', 'flash-services') . '</p></div></div>';

            return;
        }

        echo '<form method="post" id="mainform" action="" enctype="multipart/form-data"><div class="fs-settings">';
        WC_Admin_Settings::output_fields($this->get_settings($section));

        if ( 'updates' !== $section ) {
            wp_nonce_field(self::NONCE);
            echo '<p class="submit"><button type="submit" name="flash_wms_save" value="1" class="button-primary">'
                 . esc_html__('Uložit změny', 'flash-services') . '</button></p>';
        }

        echo '</div></form></div>';
    }

    public function get_settings ( $current_section = '' )
    {
        switch ( $current_section ) {
            case 'connection':
                return $this->getConnectionSettings();
            case 'orders':
                return $this->getOrderSettings();
            case 'sync':
                return $this->getSyncSettings();
            case 'shipping':
                return $this->getShippingSettings();
            case 'advanced':
                return $this->getAdvancedSettings();
            case 'updates':
                return $this->getUpdateSettings();
            default:
                return [];
        }
    }

    private function getConnectionSettings (): array
    {
        return [
            [
                'name' => __('Připojení k WMS', 'flash-services'),
                'type' => 'title',
                'desc' => __('Přístupové údaje k API Flash WMS (Stockisimo). Najdete je ve WMS v detailu klienta. Po uložení ověřte spojení tlačítkem níže.', 'flash-services'),
                'id'   => 'flash_shipping_api_title',
            ],
            [
                'name'     => __('API Token', 'flash-services'),
                'id'       => 'flash_shipping_api_token',
                'type'     => 'password',
                'autoload' => false,
            ],
            [
                'name'     => __('API Secret', 'flash-services'),
                'id'       => 'flash_shipping_api_secret',
                'type'     => 'password',
                'autoload' => false,
            ],
            [
                'name'    => __('Testovací server', 'flash-services'),
                'id'      => 'flash_shipping_dev_mode',
                'type'    => 'checkbox',
                'desc'    => __('Posílat data na testovací (demo) server místo ostrého skladu', 'flash-services'),
                'desc_tip' => __('Jen pro testování. Na ostrém webu musí být vypnuto, jinak objednávky do skladu nedorazí.', 'flash-services'),
                'default' => 'no',
            ],
            [
                'name' => __('Ověření spojení', 'flash-services'),
                'id'   => 'flash_shipping_connection_test',
                'type' => 'flash_services_connection_test',
            ],
            [
                'type' => 'sectionend',
                'id'   => 'flash_shipping_api_title',
            ],
        ];
    }

    private function getOrderSettings (): array
    {
        return [
            [
                'name' => __('Odesílání objednávek', 'flash-services'),
                'type' => 'title',
                'desc' => __('Objednávka se do WMS odešle automaticky, jakmile přejde do stavu Zpracovává se. Když WMS neodpovídá, plugin to zkusí znovu (za 2, 10, 30, 60 a 180 minut).', 'flash-services'),
                'id'   => 'flash_shipping_order_title',
            ],
            [
                'name'        => __('E-mail pro upozornění', 'flash-services'),
                'id'          => 'flash_shipping_alert_email',
                'type'        => 'email',
                'default'     => '',
                'placeholder' => get_option('admin_email'),
                'desc'        => __('Kam poslat upozornění, když objednávka neodejde ani po všech pokusech. Prázdné = e-mail administrátora.', 'flash-services'),
            ],
            [
                'name' => __('Prefix čísla objednávky', 'flash-services'),
                'id'   => 'flash_shipping_order_prefix',
                'type' => 'text',
                'desc' => __('Jen pro starší objednávky, které mají jako číslo své ID (např. CZ → CZ80739). Objednávky očíslované v Bombora → Číslování objednávek jdou do WMS přesně pod svým číslem, bez prefixu. Prefix nemažte, dokud nejsou vyřízené všechny starší objednávky.', 'flash-services'),
            ],
            [
                'type' => 'sectionend',
                'id'   => 'flash_shipping_order_title',
            ],
            [
                'name' => __('Balíčky (celá balení)', 'flash-services'),
                'type' => 'title',
                'desc' => __('Balíček na webu (např. limonáda 20 × 0,5 l) se do WMS běžně posílá jako jednotlivé kusy. Balíčky vybrané zde má sklad jako samostatnou položku a posílají se jako jedno balení.', 'flash-services'),
                'id'   => 'flash_shipping_bundle_title',
            ],
            [
                'name'     => __('Posílat jako celé balení', 'flash-services'),
                'id'       => 'flash_shipping_bundle_parent_product_ids',
                'type'     => 'flash_services_product_search',
                'autoload' => false,
            ],
            [
                'name'     => __('Chybí balení na skladě', 'flash-services'),
                'id'       => 'flash_shipping_bundle_split_on_shortage',
                'type'     => 'checkbox',
                'default'  => 'no',
                'desc'     => __('Když celé balení ve WMS chybí, poslat místo něj jednotlivé kusy', 'flash-services'),
                'desc_tip' => __(
                    'Před odesláním se ve WMS zkontroluje dostupné množství balení i kusů. Každé rozdělení se zapíše do poznámky objednávky.'
                    . '<details class="fs-details"><summary>Příklady – zákazník objedná 3× balení limonády 20 × 0,5 l</summary><ul>'
                    . '<li>Ve WMS jsou 3 a více balení → <strong>3× balení</strong></li>'
                    . '<li>2 balení a aspoň 20 kusů → <strong>2× balení + 20 kusů</strong></li>'
                    . '<li>Žádné balení, aspoň 60 kusů → <strong>60 kusů</strong></li>'
                    . '<li>Nestačí balení ani kusy → <strong>3× balení</strong> (sklad počká na naskladnění)</li>'
                    . '</ul><p>Kusy objednané zvlášť ve stejné objednávce se odečtou. Když WMS stav skladu nevrátí, objednávka se odešle později, ne naslepo.</p></details>',
                    'flash-services'
                ),
            ],
            [
                'type' => 'sectionend',
                'id'   => 'flash_shipping_bundle_title',
            ],
        ];
    }

    private function getSyncSettings (): array
    {
        return [
            [
                'name' => __('Stavy objednávek z WMS', 'flash-services'),
                'type' => 'title',
                'desc' => __('Plugin podle WMS mění stav rozpracovaných objednávek (Zpracovává se, Zabaleno, Na cestě, K vyzvednutí). Stav jde vždy jen dopředu.', 'flash-services')
                          . '<details class="fs-details"><summary>' . esc_html__('Jak se stavy mapují', 'flash-services') . '</summary>'
                          . '<table class="fs-mini-table"><tbody>'
                          . '<tr><td>Ve WMS hotovo (zabaleno)</td><td>→ Zabaleno</td></tr>'
                          . '<tr><td>Převzal dopravce</td><td>→ Na cestě <span class="fs-muted">(odejde e-mail se sledováním)</span></td></tr>'
                          . '<tr><td>Připraveno k vyzvednutí</td><td>→ K vyzvednutí <span class="fs-muted">(odejde e-mail zákazníkovi)</span></td></tr>'
                          . '<tr><td>Doručeno</td><td>→ Stav po doručení</td></tr>'
                          . '<tr><td>Odmítnuto / vrací se / vráceno</td><td>→ Stav po vrácení <span class="fs-muted">(odejde e-mail zákazníkovi)</span></td></tr>'
                          . '<tr><td>DPD s kódem pb</td><td>beze změny, nejspíš čeká na výdejním místě; po 10 dnech → Stav po vrácení</td></tr>'
                          . '</tbody></table>'
                          . '<p class="fs-muted">Kódy WMS: hotovo <code>ok</code>; dopravce <code>arr pfd dep att cus</code>; k vyzvednutí <code>rfp</code>; doručeno <code>del</code>; vrací se / vráceno <code>rej pb ret rpa</code>; beze změny <code>rpd can</code> (jen u Messengeru <code>rpd</code> → Na cestě).</p>'
                          . '</details>',
                'id'   => 'flash_shipping_sync_title',
            ],
            [
                'name'     => __('Automaticky', 'flash-services'),
                'id'       => 'flash_shipping_auto_sync',
                'type'     => 'checkbox',
                'default'  => 'yes',
                'desc'     => __('Kontrolovat stavy ve WMS každých 15 minut', 'flash-services'),
                'desc_tip' => $this->get_last_auto_sync_text(),
            ],
            [
                'name' => __('Hned teď', 'flash-services'),
                'id'   => 'flash_shipping_sync_now',
                'type' => 'flash_services_sync_now',
            ],
            [
                'name'    => __('Stav po doručení', 'flash-services'),
                'id'      => 'flash_shipping_delivered_status',
                'type'    => 'select',
                'class'   => 'wc-enhanced-select',
                'default' => 'wc-completed',
                'options' => wc_get_order_statuses(),
            ],
            [
                'name'    => __('Stav po vrácení', 'flash-services'),
                'id'      => 'flash_shipping_returned_status',
                'type'    => 'select',
                'class'   => 'wc-enhanced-select',
                'default' => 'wc-vraceno-na-sklad',
                'options' => wc_get_order_statuses(),
                'desc'    => __('Zásilku příjemce odmítl nebo se vrátila do skladu.', 'flash-services'),
            ],
            [
                'type' => 'sectionend',
                'id'   => 'flash_shipping_sync_title',
            ],
        ];
    }

    private function getAdvancedSettings (): array
    {
        return [
            [
                'name' => __('Nové produkty ve WMS', 'flash-services'),
                'type' => 'title',
                'desc' => __('Platí pro produkty, které zakládáte ve WMS z webu (Produkty → Hromadné akce → Odeslat do WMS). Položek, které už ve WMS jsou, se to netýká – u nich typ vyskladnění změňte ve Stocki.', 'flash-services'),
                'id'   => 'flash_shipping_item_title',
            ],
            [
                'name'     => __('Typ vyskladnění', 'flash-services'),
                'id'       => 'flash_shipping_item_rule',
                'type'     => 'select',
                'default'  => '',
                'options'  => [
                    ''        => __('Neposílat (podle výchozího nastavení skladu)', 'flash-services'),
                    'FIFO'    => __('FIFO – nejdřív se vydává nejstarší naskladněné zboží', 'flash-services'),
                    'FEFO'    => __('FEFO – nejdřív se vydává zboží s nejbližší expirací', 'flash-services'),
                    'LIFO'    => __('LIFO – nejdřív se vydává naposledy naskladněné zboží', 'flash-services'),
                    'DEFAULT' => __('DEFAULT – výchozí pravidlo Stocki', 'flash-services'),
                ],
                'desc'     => __('Pošle se jako pole „rule“. Pokud ho WMS při založení odmítne, produkt se založí bez něj a ve výsledku uvidíte žluté upozornění.', 'flash-services'),
                'autoload' => false,
            ],
            [
                'type' => 'sectionend',
                'id'   => 'flash_shipping_item_title',
            ],
            [
                'name' => __('Test dat objednávky', 'flash-services'),
                'type' => 'title',
                'desc' => __('Ukáže, co by plugin poslal do WMS pro zadanou objednávku. Nic se neodešle.', 'flash-services'),
                'id'   => 'flash_shipping_preview_title',
            ],
            [
                'name' => __('ID objednávky', 'flash-services'),
                'id'   => 'flash_shipping_order_payload_preview',
                'type' => 'flash_services_order_payload_preview',
            ],
            [
                'type' => 'sectionend',
                'id'   => 'flash_shipping_preview_title',
            ],
            [
                'name' => __('Externí synchronizace (endpoint)', 'flash-services'),
                'type' => 'title',
                'desc' => __('Jen pro externí služby, které volají /wp-json/flash-sync/v1/orders/. Automatická synchronizace pluginu tato nastavení nepotřebuje.', 'flash-services'),
                'id'   => 'flash_shipping_endpoint_title',
            ],
            [
                'name'     => __('Sync Secret', 'flash-services'),
                'id'       => 'flash_shipping_sync_secret',
                'type'     => 'password',
                'desc'     => __('Posílá se v hlavičce X-Flash-Sync-Secret.', 'flash-services'),
                'autoload' => false,
            ],
            [
                'name'     => __('Přihlášení v URL', 'flash-services'),
                'id'       => 'flash_shipping_allow_sync_query_auth',
                'type'     => 'checkbox',
                'desc'     => __('Povolit (starý způsob, méně bezpečný)', 'flash-services'),
                'desc_tip' => __('Vypněte, jakmile externí volání posílá údaje v HTTP hlavičkách.', 'flash-services'),
                'default'  => 'yes',
                'autoload' => false,
            ],
            [
                'name'     => __('Údaje WMS pro endpoint', 'flash-services'),
                'id'       => 'flash_shipping_allow_legacy_sync_auth',
                'type'     => 'checkbox',
                'desc'     => __('Povolit přihlášení API Tokenem a Secretem (starý způsob)', 'flash-services'),
                'desc_tip' => __('Vypněte po nastavení Sync Secretu.', 'flash-services'),
                'default'  => 'yes',
                'autoload' => false,
            ],
            [
                'type' => 'sectionend',
                'id'   => 'flash_shipping_endpoint_title',
            ],
        ];
    }

    private function get_last_auto_sync_text (): string
    {
        $last_run = get_option('flash_services_last_auto_sync', []);

        if ( !is_array($last_run) || empty($last_run['time']) ) {
            return __('Zatím neproběhla.', 'flash-services');
        }

        return sprintf(
            /* translators: 1: date and time, 2: synced orders, 3: failed orders */
            __('Poslední běh %1$s · zkontrolováno %2$d objednávek · chyb %3$d', 'flash-services'),
            wp_date('j. n. Y H:i', (int)$last_run['time']),
            (int)( $last_run['processed'] ?? 0 ),
            (int)( $last_run['failed'] ?? 0 )
        );
    }

    private function getUpdateSettings (): array
    {
        return [
            [
                'name' => __('Aktualizace pluginu', 'flash-services'),
                'type' => 'title',
                'id'   => 'flash_shipping_updates_title',
            ],
            [
                'name' => __('Verze', 'flash-services'),
                'id'   => 'flash_shipping_update_status',
                'type' => 'flash_services_update_status',
            ],
            [
                'type' => 'sectionend',
                'id'   => 'flash_shipping_updates_title',
            ],
        ];
    }

    private function getShippingSettings (): array
    {
        $zones                        = $this->getShippingZones();
        $type_options                 = $this->getTypeShipping();
        $external_shipping_method_ids = $this->getExternalShippingMethodIds();
        $settings                     = [
            [
                'name' => __('Dopravy', 'flash-services'),
                'type' => 'title',
                'id'   => 'flash_shipping_sync_link',
                'desc' => esc_html__('Ke každé dopravě WooCommerce vyberte typ dopravy ve WMS. Seznam typů načtete tlačítkem.', 'flash-services')
                          . '<p><a href="' . esc_url( wp_nonce_url( admin_url('admin.php?page=flash-wms&section=shipping&do_sync=1'), 'flash_services_sync_shipping_methods' ) ) . '" class="button">' . esc_html__('Načíst typy doprav z WMS', 'flash-services') . '</a></p>',
            ],
            [
                'name'     => __('Dopravy s výdejním místem', 'flash-services'),
                'id'       => 'flash_shipping_external_id_shipping_methods',
                'type'     => 'flash_services_shipping_method_multiselect',
                'desc'     => __(
                    'Dopravy na výdejní místo (Zásilkovna, PPL Parcelshop…). Jen u nich se do WMS posílá ID výdejního místa.',
                    'flash-services'
                ),
                'options'  => $this->getExternalShippingMethodOptions($zones),
                'autoload' => false,
            ],
            [
                'type' => 'sectionend',
                'id'   => 'flash_shipping_sync_link',
            ],
        ];

        foreach ( $zones as $zone ) {
            $zone_name = isset($zone['zone_name']) ? sanitize_text_field((string)$zone['zone_name']) : __('Zóna bez názvu', 'flash-services');
            $zone_id   = 'flash_shipping_zone_' . (int)$zone['zone_id'];

            $settings[] = [
                'name' => sprintf(
                    /* translators: %s: WooCommerce shipping zone name. */
                    __('Zóna: %s', 'flash-services'),
                    $zone_name
                ),
                'type' => 'title',
                'id'   => $zone_id,
            ];

            foreach ( $zone['shipping_methods'] as $method ) {
                $instance_id                  = isset($method->instance_id) ? (string)$method->instance_id : '';
                $method_title                 = wp_strip_all_tags($method->get_title());
                $setting_key                  = 'flash_shipping_id_' . $instance_id;
                $external_id_keys_setting_key = 'flash_shipping_external_id_meta_keys_' . $instance_id;

                if ( '' === $instance_id ) {
                    continue;
                }

                $settings[] = [
                    'name'     => $method_title,
                    'id'       => $setting_key,
                    'type'     => 'select',
                    'options'  => $type_options,
                    'autoload' => false,
                ];

                if ( in_array($instance_id, $external_shipping_method_ids, true) ) {
                    $settings[] = [
                        'name'              => sprintf(
                            /* translators: %s: WooCommerce shipping method title. */
                            __('%s – ID výdejního místa', 'flash-services'),
                            $method_title
                        ),
                        'id'                => $external_id_keys_setting_key,
                        'type'              => 'flash_services_meta_key_input',
                        'desc'              => __(
                            'Kde plugin najde ID výdejního místa. Obvykle stačí kliknout na navržený klíč níže. Více klíčů oddělte čárkou.',
                            'flash-services'
                        ),
                        'suggestions'       => $this->getPickupMetaKeySuggestions($method),
                        'custom_attributes' => [
                            'placeholder' => '_ppl_data.code, packetery_order, tgls_pickup_id, _dpd_parcel_shop_id',
                        ],
                        'autoload'          => false,
                    ];
                }
            }

            $settings[] = [
                'type' => 'sectionend',
                'id'   => $zone_id,
            ];
        }

        return $settings;
    }

    /**
     * Returns all WooCommerce shipping zones, including the fallback zone.
     */
    private function getShippingZones (): array
    {
        $zones         = WC_Shipping_Zones::get_zones();
        $fallback_zone = new WC_Shipping_Zone(0);

        if ( !isset($zones[0]) ) {
            $zones[0]                     = $fallback_zone->get_data();
            $zones[0]['zone_id']          = 0;
            $zones[0]['shipping_methods'] = $fallback_zone->get_shipping_methods(false, 'admin');
        }

        return $zones;
    }

    private function getPickupMetaKeySuggestions ( $method ): array
    {
        $method_id   = isset($method->id) ? (string)$method->id : '';
        $instance_id = isset($method->instance_id) ? (string)$method->instance_id : '';
        $resolver    = new Flash_Services_Pickup_External_Id_Resolver();
        $found_keys  = $this->getRecentPickupMetaKeySuggestions();
        $keys        = array_merge(
            $resolver->get_default_meta_keys_for_method($method_id),
            $found_keys['instances'][$instance_id] ?? [],
            $found_keys['methods'][$method_id] ?? []
        );

        return array_values(array_unique(array_filter($keys)));
    }

    private function getExternalShippingMethodIds (): array
    {
        $method_ids = get_option('flash_shipping_external_id_shipping_methods', []);

        if ( !is_array($method_ids) ) {
            $method_ids = preg_split('/[\s,;]+/', (string)$method_ids, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        }

        return array_values(array_unique(array_filter(array_map('strval', $method_ids))));
    }

    private function getExternalShippingMethodOptions ( array $zones ): array
    {
        $options = [];

        foreach ( $zones as $zone ) {
            $zone_name = isset($zone['zone_name']) ? sanitize_text_field((string)$zone['zone_name']) : '';

            foreach ( $zone['shipping_methods'] as $method ) {
                $instance_id = isset($method->instance_id) ? (string)$method->instance_id : '';

                if ( '' === $instance_id ) {
                    continue;
                }

                $method_title = wp_strip_all_tags($method->get_title());
                $options[$instance_id] = sprintf(
                    '%s - %s (#%s)',
                    '' !== $zone_name ? $zone_name : __('Zóna bez názvu', 'flash-services'),
                    $method_title,
                    $instance_id
                );
            }
        }

        return $options;
    }

    private function getRecentPickupMetaKeySuggestions (): array
    {
        if ( null !== $this->recent_pickup_meta_key_suggestions ) {
            return $this->recent_pickup_meta_key_suggestions;
        }

        $cached_suggestions = get_transient(self::PICKUP_SUGGESTIONS_TRANSIENT);

        if ( is_array($cached_suggestions) ) {
            $this->recent_pickup_meta_key_suggestions = $cached_suggestions;

            return $cached_suggestions;
        }

        $suggestions = [
            'instances' => [],
            'methods'   => [],
        ];

        if ( !function_exists('wc_get_orders') ) {
            $this->recent_pickup_meta_key_suggestions = $suggestions;

            return $suggestions;
        }

        $order_statuses = function_exists('wc_get_order_statuses') ? array_keys(wc_get_order_statuses()) : [];
        $orders         = wc_get_orders(
            [
                'limit'   => 30,
                'status'  => $order_statuses,
                'orderby' => 'date',
                'order'   => 'DESC',
                'return'  => 'objects',
            ]
        );

        foreach ( $orders as $order ) {
            if ( !is_object($order) || !method_exists($order, 'get_items') ) {
                continue;
            }

            $order_meta_keys = $this->getLikelyPickupMetaKeys($order->get_meta_data());

            foreach ( $order->get_items('shipping') as $shipping_item ) {
                $method_id   = method_exists($shipping_item, 'get_method_id') ? (string)$shipping_item->get_method_id() : '';
                $instance_id = method_exists($shipping_item, 'get_instance_id') ? (string)$shipping_item->get_instance_id() : '';
                $keys        = array_merge(
                    $order_meta_keys,
                    $this->getLikelyPickupMetaKeys($shipping_item->get_meta_data())
                );

                if ( empty($keys) ) {
                    continue;
                }

                if ( '' !== $instance_id ) {
                    $suggestions['instances'][$instance_id] = array_merge(
                        $suggestions['instances'][$instance_id] ?? [],
                        $keys
                    );
                }

                if ( '' !== $method_id ) {
                    $suggestions['methods'][$method_id] = array_merge(
                        $suggestions['methods'][$method_id] ?? [],
                        $keys
                    );
                }
            }
        }

        foreach ( $suggestions as $group => $items ) {
            foreach ( $items as $key => $keys ) {
                $suggestions[$group][$key] = array_values(array_unique(array_filter($keys)));
            }
        }

        $this->recent_pickup_meta_key_suggestions = $suggestions;
        set_transient(self::PICKUP_SUGGESTIONS_TRANSIENT, $suggestions, 5 * MINUTE_IN_SECONDS);

        return $suggestions;
    }

    private function getLikelyPickupMetaKeys ( array $meta_data ): array
    {
        $keys = [];

        foreach ( $meta_data as $meta ) {
            if ( !is_object($meta) || !method_exists($meta, 'get_data') ) {
                continue;
            }

            $data  = $meta->get_data();
            $key   = isset($data['key']) ? (string)$data['key'] : '';
            $value = $data['value'] ?? null;

            if ( '' !== $key && $this->isLikelyPickupMetaKey($key, $value) ) {
                $keys[] = $key;
            }
        }

        return array_values(array_unique($keys));
    }

    private function isLikelyPickupMetaKey ( string $key, $value ): bool
    {
        $key_lower = strtolower($key);

        if ( preg_match('/ppl|parcel|pickup|point|shop|branch|packeta|packetery|zasilkovna|gls|dpd|pcl/', $key_lower) ) {
            return true;
        }

        if ( is_array($value) || is_object($value) ) {
            foreach ( array_keys((array)$value) as $value_key ) {
                if ( preg_match('/^(id|code|point_id|pickup_id|pickup_point_id|parcelshop_id|parcel_shop_id|pclshopid)$/', strtolower((string)$value_key)) ) {
                    return true;
                }
            }
        }

        return false;
    }

    private function getTypeShipping (): array
    {
        $shipping_types = get_option('flash_shipping_types', []);
        $type_options   = [ '' => __('Vyberte', 'flash-services') ];

        foreach ( $shipping_types as $type ) {
            if ( !is_array($type) || !isset($type['id'], $type['name']) ) {
                continue;
            }

            $type_options[$type['id']] = $type['name'];
        }

        return $type_options;
    }
}
