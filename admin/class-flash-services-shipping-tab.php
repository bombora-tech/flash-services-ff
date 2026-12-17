<?php

if ( class_exists('WC_Settings_Page') ) {

    class Flash_Services_Shipping_Tab extends WC_Settings_Page
    {
        private const PICKUP_SUGGESTIONS_TRANSIENT = 'flash_services_pickup_meta_suggestions';

        private $recent_pickup_meta_key_suggestions = null;

        public function __construct ()
        {
            $this->id    = 'flash_shipping';
            $this->label = __('Flash Shipping', 'flash-services');

            parent::__construct();
        }

        protected function get_own_sections ()
        {
            return [
                ''         => __('API', 'flash-services'),
                'orders'   => __('Objednávky', 'flash-services'),
                'shipping' => __('Dopravy', 'flash-services'),
                'updates'  => __('Aktualizace', 'flash-services'),
            ];
        }

        public function get_settings ( $current_section = '' )
        {
            switch ( $current_section ) {
                case 'orders':
                    return $this->getOrderSettings();
                case 'shipping':
                    return $this->getShippingSettings();
                case 'updates':
                    return $this->getUpdateSettings();
                case '':
                default:
                    return $this->getApiSettings();
            }
        }

        private function getApiSettings (): array
        {
            return [
                [
                    'name' => __('Nastavení API', 'flash-services'),
                    'type' => 'title',
                    'id'   => 'flash_shipping_api_title',
                ],
                [
                    'name'    => __('Dev režim', 'flash-services'),
                    'id'      => 'flash_shipping_dev_mode',
                    'type'    => 'checkbox',
                    'desc'    => __('Zapnout dev režim (demo API Stockisimo) pro testování.', 'flash-services'),
                    'default' => 'no',
                ],
                [
                    'name'     => __('API Token', 'flash-services'),
                    'id'       => 'flash_shipping_api_token',
                    'type'     => 'password',
                    'desc'     => __('Token pro přístup k API Flash WMS.', 'flash-services'),
                    'autoload' => false,
                ],
                [
                    'name'     => __('API Sekret', 'flash-services'),
                    'id'       => 'flash_shipping_api_secret',
                    'type'     => 'password',
                    'desc'     => __('Secret pro přístup k API Flash WMS.', 'flash-services'),
                    'autoload' => false,
                ],
                [
                    'name'     => __('Sync Secret', 'flash-services'),
                    'id'       => 'flash_shipping_sync_secret',
                    'type'     => 'password',
                    'desc'     => __('Samostatný secret pro externí synchronizaci. Posílejte ho v hlavičce X-Flash-Sync-Secret.', 'flash-services'),
                    'autoload' => false,
                ],
                [
                    'name'     => __('Povolit přihlášení v URL', 'flash-services'),
                    'id'       => 'flash_shipping_allow_sync_query_auth',
                    'type'     => 'checkbox',
                    'desc'     => __('Starý režim. Po přechodu externího volání na HTTP hlavičky ho vypněte.', 'flash-services'),
                    'default'  => 'yes',
                    'autoload' => false,
                ],
                [
                    'name'     => __('Povolit údaje WMS pro synchronizaci', 'flash-services'),
                    'id'       => 'flash_shipping_allow_legacy_sync_auth',
                    'type'     => 'checkbox',
                    'desc'     => __('Starý režim. Po nastavení Sync Secretu ho vypněte.', 'flash-services'),
                    'default'  => 'yes',
                    'autoload' => false,
                ],
                [
                    'name'        => __('E-mail pro upozornění', 'flash-services'),
                    'id'          => 'flash_shipping_alert_email',
                    'type'        => 'email',
                    'default'     => '',
                    'placeholder' => get_option('admin_email'),
                    'desc'        => __('Sem přijde upozornění, když se objednávku nepodaří odeslat do WMS ani po opakovaných pokusech. Prázdné = e-mail administrátora.', 'flash-services'),
                ],
                [
                    'name'    => __('Automatická synchronizace stavů', 'flash-services'),
                    'id'      => 'flash_shipping_auto_sync',
                    'type'    => 'checkbox',
                    'default' => 'yes',
                    'desc'    => __('Každých 15 minut zkontrolovat ve WMS všechny rozpracované objednávky: Hotovo → Zabaleno, převzato dopravcem → Na cestě, doručeno → stav níže, vráceno → stav níže.', 'flash-services'),
                    'desc_tip' => $this->get_last_auto_sync_text(),
                ],
                [
                    'name' => __('Jednorázová synchronizace', 'flash-services'),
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
                    'desc'    => __('Nastaví se, když WMS hlásí doručení (del).', 'flash-services'),
                ],
                [
                    'name'    => __('Stav po vrácení', 'flash-services'),
                    'id'      => 'flash_shipping_returned_status',
                    'type'    => 'select',
                    'class'   => 'wc-enhanced-select',
                    'default' => 'wc-vraceno-na-sklad',
                    'options' => wc_get_order_statuses(),
                    'desc'    => __('Nastaví se, když zásilku příjemce odmítl nebo se vrací odesílateli (rej, pb, ret, rpa).', 'flash-services'),
                ],
                [
                    'name' => __('Test dat objednávky', 'flash-services'),
                    'id'   => 'flash_shipping_order_payload_preview',
                    'type' => 'flash_services_order_payload_preview',
                    'desc' => __(
                        'Zadejte ID objednávky a zobrazí se JSON, který by plugin poslal do WMS. Nic se neodešle.',
                        'flash-services'
                    ),
                ],
                [
                    'type' => 'sectionend',
                    'id'   => 'flash_shipping_api_title',
                ],
            ];
        }

        private function get_last_auto_sync_text (): string
        {
            $last_run = get_option('flash_services_last_auto_sync', []);

            if ( !is_array($last_run) || empty($last_run['time']) ) {
                return __('Automatická synchronizace zatím neproběhla.', 'flash-services');
            }

            return sprintf(
                /* translators: 1: date and time, 2: synced orders, 3: failed orders */
                __('Poslední běh: %1$s – synchronizováno %2$d, chyb %3$d.', 'flash-services'),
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

        private function getOrderSettings (): array
        {
            return [
                [
                    'name' => __('Nastavení objednávek', 'flash-services'),
                    'type' => 'title',
                    'id'   => 'flash_shipping_order_title',
                ],
                [
                    'name' => __('Prefix objednávky', 'flash-services'),
                    'id'   => 'flash_shipping_order_prefix',
                    'type' => 'text',
                    'desc' => __('Prefix, který se přidá před číslo objednávky odesílané do WMS.', 'flash-services'),
                ],
                [
                    'name'     => __('Balíčky posílat jako jeden produkt', 'flash-services'),
                    'id'       => 'flash_shipping_bundle_parent_product_ids',
                    'type'     => 'flash_services_product_search',
                    'desc'     => __(
                        'Vyberte balíčky, které se mají do WMS posílat jako jeden produkt. Balíček, který v seznamu není, se odešle jako jednotlivé položky.',
                        'flash-services'
                    ),
                    'autoload' => false,
                ],
                [
                    'name'     => __('Při nedostatku balení posílat po kusech', 'flash-services'),
                    'id'       => 'flash_shipping_bundle_split_on_shortage',
                    'type'     => 'checkbox',
                    'default'  => 'no',
                    'desc'     => __('Zapnout – před odesláním objednávky zkontrolovat ve WMS, zda jsou celá balení ze seznamu výše skladem.', 'flash-services'),
                    'desc_tip' => __(
                        'Platí jen pro balíčky ze seznamu „Balíčky posílat jako jeden produkt“. Rozhoduje množství „dostupné“ ve WMS (bez rezervací) v okamžiku odeslání objednávky.<br><br>'
                        . '<strong>Příklady</strong> – zákazník objedná 3× balení Kazbegi Hrušková limonáda 20 × 0,5 l:<br>'
                        . '• Ve WMS jsou 3 a více balení → odešle se 3× balení (stejně jako při vypnuté volbě).<br>'
                        . '• Ve WMS jsou 2 balení a aspoň 20 kusů limonády → odešle se 2× balení + 20× limonáda po kusech.<br>'
                        . '• Ve WMS není žádné balení a je aspoň 60 kusů → odešle se 60× limonáda po kusech.<br>'
                        . '• Ve WMS nejsou dost balení ani kusů → odešle se 3× balení (stejně jako při vypnuté volbě) a sklad počká na naskladnění.<br><br>'
                        . 'Kusy, které zákazník objednal zvlášť ve stejné objednávce, se při výpočtu odečtou. Každé rozdělení se zapíše do poznámky objednávky. '
                        . 'Když WMS nevrátí stav skladu (výpadek), objednávka se neodešle naslepo – odeslání se zopakuje později.',
                        'flash-services'
                    ),
                ],
                [
                    'type' => 'sectionend',
                    'id'   => 'flash_shipping_order_title',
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
                    'name' => __('Synchronizace doprav', 'flash-services'),
                    'type' => 'title',
                    'id'   => 'flash_shipping_sync_link',
                    'desc' => '<a href="' . esc_url( wp_nonce_url( admin_url('admin.php?page=wc-settings&tab=flash_shipping&section=shipping&do_sync=1'), 'flash_services_sync_shipping_methods' ) ) . '" class="button button-primary" style="margin-bottom: 20px;">' . esc_html__('Synchronizovat dopravy', 'flash-services') . '</a>',
                ],
                [
                    'name'     => __('Dopravy s výdejním místem', 'flash-services'),
                    'id'       => 'flash_shipping_external_id_shipping_methods',
                    'type'     => 'flash_services_shipping_method_multiselect',
                    'desc'     => __(
                        'Vyberte jen ty dopravy WooCommerce, u kterých se má hledat a posílat ID výdejního místa jako shipping_extern_id.',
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
                        __('Nastavení pro zónu: %s', 'flash-services'),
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
                                'Volitelné. Meta klíče nebo podporované zdroje oddělte čárkou, středníkem nebo mezerou. Pro hodnotu uvnitř pole použijte tečku, například _ppl_data.code. Hodnota packetery_order načte point_id z tabulky packetery_order.',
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
}
