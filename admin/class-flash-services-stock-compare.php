<?php

/**
 * Read-only comparison of stock levels in Flash WMS (Stockisimo) and WooCommerce.
 *
 * Adds the page WooCommerce > Sklad WMS vs. web with a per-SKU table and a CSV export.
 * Nothing is written to WooCommerce or to the WMS.
 *
 * @package    Flash_Services
 * @subpackage Flash_Services/admin
 */

class Flash_Services_Stock_Compare
{
    private const PAGE_SLUG       = 'flash-services-stock';
    private const CACHE_TRANSIENT = 'flash_services_wms_stock_cache';
    private const CACHE_LIFETIME  = 10 * MINUTE_IN_SECONDS;
    private const WMS_PAGE_SIZE   = 100;
    private const WMS_MAX_PAGES   = 500;
    private const CAPABILITY      = 'manage_woocommerce';

    private const STATE_LABELS = [
        'diff'        => 'Rozdíl',
        'missing_wms' => 'Chybí ve WMS',
        'wms_only'    => 'Jen ve WMS',
        'not_managed' => 'Web nesleduje sklad',
        'no_sku'      => 'Bez SKU',
        'ok'          => 'Sedí',
    ];

    public function register_menu (): void
    {
        add_submenu_page(
            'woocommerce',
            __('Sklad WMS vs. web', 'flash-services'),
            __('Sklad WMS vs. web', 'flash-services'),
            self::CAPABILITY,
            self::PAGE_SLUG,
            [ $this, 'render_page' ]
        );
    }

    /**
     * Clears the cached WMS stock and reloads the page.
     */
    public function handle_refresh (): void
    {
        if ( !current_user_can(self::CAPABILITY) ) {
            wp_die(esc_html__('Nemáte oprávnění.', 'flash-services'), 403);
        }

        check_admin_referer('flash_services_stock_refresh');
        delete_transient(self::CACHE_TRANSIENT);

        wp_safe_redirect(admin_url('admin.php?page=' . self::PAGE_SLUG));
        exit;
    }

    /**
     * Streams the comparison as CSV (semicolon-separated, UTF-8 with BOM for Excel).
     */
    public function handle_csv_export (): void
    {
        if ( !current_user_can(self::CAPABILITY) ) {
            wp_die(esc_html__('Nemáte oprávnění.', 'flash-services'), 403);
        }

        check_admin_referer('flash_services_stock_csv');

        $data = $this->get_comparison();

        if ( isset($data['error']) ) {
            wp_die(esc_html($data['error']), 502);
        }

        nocache_headers();
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="sklad-wms-vs-web-' . gmdate('Y-m-d-His') . '.csv"');

        $output = fopen('php://output', 'w');
        fwrite($output, "\xEF\xBB\xBF");

        fputcsv($output, [
            'SKU',
            'Produkt',
            'ID produktu',
            'Web – skladem',
            'Web – stav',
            'WMS – dostupné',
            'WMS – rezervováno',
            'WMS – celkem',
            'Rozdíl (web − WMS dostupné)',
            'Výsledek',
        ], ';');

        foreach ( $data['rows'] as $row ) {
            fputcsv($output, [
                $this->csv_safe($row['sku']),
                $this->csv_safe($row['name']),
                $row['product_id'] ?: '',
                $row['woo_qty'] ?? '',
                $row['woo_status'],
                $row['wms_available'] ?? '',
                $row['wms_reserved'] ?? '',
                $row['wms_amount'] ?? '',
                $row['diff'] ?? '',
                self::STATE_LABELS[$row['state']] ?? $row['state'],
            ], ';');
        }

        fclose($output);
        exit;
    }

    public function render_page (): void
    {
        if ( !current_user_can(self::CAPABILITY) ) {
            return;
        }

        $data   = $this->get_comparison();
        $filter = isset($_GET['state']) ? sanitize_key(wp_unslash($_GET['state'])) : 'problems';
        $search = isset($_GET['s']) ? sanitize_text_field(wp_unslash($_GET['s'])) : '';

        echo '<div class="wrap">';
        echo '<h1>' . esc_html__('Sklad WMS vs. web', 'flash-services') . '</h1>';

        if ( isset($data['error']) ) {
            echo '<div class="notice notice-error"><p>' . esc_html($data['error']) . '</p></div>';
            $this->render_actions();
            echo '</div>';

            return;
        }

        $counts = array_fill_keys(array_keys(self::STATE_LABELS), 0);

        foreach ( $data['rows'] as $row ) {
            $counts[$row['state']]++;
        }

        $problem_states = [ 'diff', 'missing_wms', 'wms_only', 'no_sku' ];
        $problem_count  = 0;

        foreach ( $problem_states as $state ) {
            $problem_count += $counts[$state];
        }

        printf(
            '<p>%s <strong>%s</strong>. %s</p>',
            esc_html__('Stav WMS načten:', 'flash-services'),
            esc_html(wp_date('j. n. Y H:i', $data['fetched_at'])),
            esc_html__('Porovnává se sklad na webu s množstvím „dostupné“ ve WMS (celkem minus rezervace na otevřené výdejky). Objednávky, které ještě nebyly odeslány do WMS (např. čekají na platbu), sníží sklad na webu, ale ve WMS ještě ne – proto mohou způsobit dočasný rozdíl.', 'flash-services')
        );

        $this->render_actions();
        $this->render_filters($filter, $counts, $problem_count, $search);

        $rows = array_filter(
            $data['rows'],
            static function ( $row ) use ( $filter, $problem_states, $search ) {
                if ( 'problems' === $filter && !in_array($row['state'], $problem_states, true) ) {
                    return false;
                }

                if ( !in_array($filter, [ 'problems', 'all' ], true) && $row['state'] !== $filter ) {
                    return false;
                }

                if ( '' !== $search ) {
                    $haystack = function_exists('mb_strtolower')
                        ? mb_strtolower($row['sku'] . ' ' . $row['name'])
                        : strtolower($row['sku'] . ' ' . $row['name']);
                    $needle   = function_exists('mb_strtolower') ? mb_strtolower($search) : strtolower($search);

                    return false !== strpos($haystack, $needle);
                }

                return true;
            }
        );

        $this->render_table($rows);
        echo '</div>';
    }

    private function render_actions (): void
    {
        echo '<p>';
        printf(
            '<a class="button" href="%s">%s</a> ',
            esc_url(wp_nonce_url(admin_url('admin-post.php?action=flash_services_stock_refresh'), 'flash_services_stock_refresh')),
            esc_html__('Načíst znovu z WMS', 'flash-services')
        );
        printf(
            '<a class="button button-primary" href="%s">%s</a>',
            esc_url(wp_nonce_url(admin_url('admin-post.php?action=flash_services_stock_csv'), 'flash_services_stock_csv')),
            esc_html__('Export CSV (vše)', 'flash-services')
        );
        echo '</p>';
    }

    private function render_filters ( string $current, array $counts, int $problem_count, string $search ): void
    {
        $base  = admin_url('admin.php?page=' . self::PAGE_SLUG);
        $links = [
            'problems' => sprintf('%s (%d)', __('Jen problémy', 'flash-services'), $problem_count),
            'all'      => sprintf('%s (%d)', __('Vše', 'flash-services'), array_sum($counts)),
        ];

        foreach ( self::STATE_LABELS as $state => $label ) {
            $links[$state] = sprintf('%s (%d)', $label, $counts[$state]);
        }

        $items = [];

        foreach ( $links as $state => $label ) {
            $items[] = sprintf(
                '<a href="%s"%s>%s</a>',
                esc_url(add_query_arg('state', $state, $base)),
                $state === $current ? ' class="current" aria-current="page"' : '',
                esc_html($label)
            );
        }

        echo '<ul class="subsubsub"><li>' . implode(' | </li><li>', $items) . '</li></ul>';

        echo '<form method="get" style="float:right;margin:8px 0;">';
        echo '<input type="hidden" name="page" value="' . esc_attr(self::PAGE_SLUG) . '">';
        echo '<input type="hidden" name="state" value="' . esc_attr($current) . '">';
        echo '<input type="search" name="s" value="' . esc_attr($search) . '" placeholder="' . esc_attr__('SKU nebo název', 'flash-services') . '"> ';
        echo '<button class="button">' . esc_html__('Hledat', 'flash-services') . '</button>';
        echo '</form><br class="clear">';
    }

    private function render_table ( array $rows ): void
    {
        echo '<table class="widefat striped"><thead><tr>';

        foreach ( [ 'SKU', 'Produkt', 'Web – skladem', 'WMS – dostupné', 'WMS – rezervováno', 'WMS – celkem', 'Rozdíl', 'Výsledek' ] as $heading ) {
            echo '<th>' . esc_html($heading) . '</th>';
        }

        echo '</tr></thead><tbody>';

        if ( empty($rows) ) {
            echo '<tr><td colspan="8">' . esc_html__('Žádné položky.', 'flash-services') . '</td></tr>';
        }

        foreach ( $rows as $row ) {
            $name = esc_html($row['name']);

            if ( $row['product_id'] ) {
                $edit_link = get_edit_post_link($row['parent_id'] ?: $row['product_id']);

                if ( $edit_link ) {
                    $name = '<a href="' . esc_url($edit_link) . '">' . $name . '</a>';
                }
            }

            $woo_qty = null === $row['woo_qty'] ? '—' : (string)$row['woo_qty'];

            if ( 'not_managed' === $row['state'] || ( null === $row['woo_qty'] && $row['product_id'] ) ) {
                $woo_qty = $row['woo_status'];
            }

            $diff = $row['diff'];
            $diff = null === $diff ? '—' : ( $diff > 0 ? '+' . $diff : (string)$diff );
            $diff_style = ( 'diff' === $row['state'] ) ? ' style="font-weight:600;color:#b32d2e;"' : '';

            echo '<tr>';
            echo '<td><code>' . esc_html('' !== $row['sku'] ? $row['sku'] : '—') . '</code></td>';
            echo '<td>' . $name . '</td>'; // Escaped above.
            echo '<td>' . esc_html($woo_qty) . '</td>';
            echo '<td>' . esc_html($this->format_number($row['wms_available'])) . '</td>';
            echo '<td>' . esc_html($this->format_number($row['wms_reserved'])) . '</td>';
            echo '<td>' . esc_html($this->format_number($row['wms_amount'])) . '</td>';
            echo '<td' . $diff_style . '>' . esc_html($diff) . '</td>';
            echo '<td>' . esc_html(self::STATE_LABELS[$row['state']] ?? $row['state']) . '</td>';
            echo '</tr>';
        }

        echo '</tbody></table>';
    }

    /**
     * Builds the comparison rows, sorted so the largest differences come first.
     */
    private function get_comparison (): array
    {
        $wms = $this->get_wms_stock();

        if ( isset($wms['error']) ) {
            return $wms;
        }

        $wms_stock = $wms['stock'];
        $rows      = [];
        $seen_skus = [];

        foreach ( $this->get_woo_products() as $product_row ) {
            $sku = $product_row['sku'];

            if ( '' === $sku ) {
                $rows[] = $this->build_row($product_row, null, 'no_sku');
                continue;
            }

            if ( isset($seen_skus[$sku]) ) {
                continue;
            }

            $seen_skus[$sku] = true;
            $wms_row         = $wms_stock[$sku] ?? null;

            if ( null === $wms_row ) {
                $state = 'missing_wms';
            } elseif ( !$product_row['manage_stock'] ) {
                $state = 'not_managed';
            } elseif ( (float)$product_row['woo_qty'] !== (float)$wms_row['available_amount'] ) {
                $state = 'diff';
            } else {
                $state = 'ok';
            }

            $rows[] = $this->build_row($product_row, $wms_row, $state);
        }

        foreach ( $wms_stock as $sku => $wms_row ) {
            if ( isset($seen_skus[$sku]) ) {
                continue;
            }

            $rows[] = $this->build_row(
                [
                    'sku'          => (string)$sku,
                    'name'         => '',
                    'product_id'   => 0,
                    'parent_id'    => 0,
                    'manage_stock' => false,
                    'woo_qty'      => null,
                    'woo_status'   => '',
                ],
                $wms_row,
                'wms_only'
            );
        }

        $state_order = array_flip(array_keys(self::STATE_LABELS));

        usort(
            $rows,
            static function ( $a, $b ) use ( $state_order ) {
                $by_state = $state_order[$a['state']] <=> $state_order[$b['state']];

                if ( 0 !== $by_state ) {
                    return $by_state;
                }

                $by_diff = abs((float)$b['diff']) <=> abs((float)$a['diff']);

                return 0 !== $by_diff ? $by_diff : strcmp($a['sku'], $b['sku']);
            }
        );

        return [
            'rows'       => $rows,
            'fetched_at' => $wms['fetched_at'],
        ];
    }

    private function build_row ( array $product_row, ?array $wms_row, string $state ): array
    {
        $available = null !== $wms_row ? $wms_row['available_amount'] : null;
        $diff      = null;

        if ( 'diff' === $state || 'ok' === $state ) {
            $diff = $this->clean_number((float)$product_row['woo_qty'] - (float)$available);
        }

        return [
            'sku'           => $product_row['sku'],
            'name'          => $product_row['name'],
            'product_id'    => $product_row['product_id'],
            'parent_id'     => $product_row['parent_id'],
            'woo_qty'       => $product_row['woo_qty'],
            'woo_status'    => $product_row['woo_status'],
            'wms_available' => $available,
            'wms_reserved'  => null !== $wms_row ? $wms_row['reserved_amount'] : null,
            'wms_amount'    => null !== $wms_row ? $wms_row['amount'] : null,
            'diff'          => $diff,
            'state'         => $state,
        ];
    }

    /**
     * Loads stock from GET /item/stock/ (all pages), cached for a few minutes.
     */
    private function get_wms_stock (): array
    {
        $cached = get_transient(self::CACHE_TRANSIENT);

        if ( is_array($cached) && isset($cached['stock'], $cached['fetched_at']) ) {
            return $cached;
        }

        $connector = new Flash_Services_Connector();
        $stock     = [];

        for ( $page = 1; $page <= self::WMS_MAX_PAGES; $page++ ) {
            $response = $connector->get_response_get(
                'item/stock/',
                [
                    'page'      => $page,
                    'page_size' => self::WMS_PAGE_SIZE,
                ]
            );

            if ( !is_array($response) ) {
                return [
                    'error' => sprintf(
                        /* translators: %s: technical error */
                        __('Nepodařilo se načíst sklad z WMS: %s', 'flash-services'),
                        $connector->get_error_status() ?: __('neznámá chyba', 'flash-services')
                    ),
                ];
            }

            $results = isset($response['results']) && is_array($response['results'])
                ? $response['results']
                : $response;

            $this->parse_stock_results($results, $stock);

            if ( empty($response['next']) || empty($results) ) {
                break;
            }
        }

        $data = [
            'stock'      => $stock,
            'fetched_at' => time(),
        ];

        set_transient(self::CACHE_TRANSIENT, $data, self::CACHE_LIFETIME);

        return $data;
    }

    /**
     * Accepts both documented shapes: [{"CODE": {...}}] and [{"code": "CODE", ...}].
     */
    private function parse_stock_results ( array $results, array &$stock ): void
    {
        foreach ( $results as $key => $row ) {
            if ( !is_array($row) ) {
                continue;
            }

            if ( isset($row['code']) && is_scalar($row['code']) && $this->looks_like_stock_row($row) ) {
                $this->add_stock_row($stock, (string)$row['code'], $row);
                continue;
            }

            if ( is_string($key) && $this->looks_like_stock_row($row) ) {
                $this->add_stock_row($stock, $key, $row);
                continue;
            }

            foreach ( $row as $code => $values ) {
                if ( is_array($values) && $this->looks_like_stock_row($values) ) {
                    $this->add_stock_row($stock, (string)$code, $values);
                }
            }
        }
    }

    private function looks_like_stock_row ( array $row ): bool
    {
        return isset($row['available_amount']) || isset($row['amount']);
    }

    private function add_stock_row ( array &$stock, string $code, array $row ): void
    {
        $code = trim($code);

        if ( '' === $code ) {
            return;
        }

        if ( !isset($stock[$code]) ) {
            $stock[$code] = [
                'amount'           => 0.0,
                'available_amount' => 0.0,
                'reserved_amount'  => 0.0,
            ];
        }

        foreach ( [ 'amount', 'available_amount', 'reserved_amount' ] as $field ) {
            $stock[$code][$field] = $this->clean_number($stock[$code][$field] + (float)( $row[$field] ?? 0 ));
        }
    }

    /**
     * Returns simple products and variations in the default WPML language.
     */
    private function get_woo_products (): array
    {
        $ids = get_posts(
            [
                'post_type'        => [ 'product', 'product_variation' ],
                'post_status'      => [ 'publish', 'private', 'draft', 'pending', 'future' ],
                'numberposts'      => -1,
                'fields'           => 'ids',
                'orderby'          => 'ID',
                'order'            => 'ASC',
                'suppress_filters' => true,
                'no_found_rows'    => true,
            ]
        );

        $bundle_items   = new Flash_Services_Bundle_Order_Items();
        $bundle_parents = $bundle_items->get_bundle_parent_product_ids();
        $products       = [];

        foreach ( $ids as $id ) {
            if ( !Flash_Services_Product_Helper::is_default_language($id) ) {
                continue;
            }

            $product = wc_get_product($id);

            if ( !$product ) {
                continue;
            }

            $type = $product->get_type();

            if ( in_array($type, [ 'variable', 'grouped', 'external' ], true) ) {
                continue;
            }

            // Bundles exist in the WMS only when they are exported as the main product.
            if ( 'woosb' === $type ) {
                if ( !in_array((int)$id, $bundle_parents, true) ) {
                    continue;
                }
            } elseif ( $product->is_virtual() ) {
                continue;
            }

            if ( $product->is_type('variation') && 'trash' === get_post_status($product->get_parent_id()) ) {
                continue;
            }

            $manage_stock = $product->managing_stock();
            $qty          = $manage_stock ? $product->get_stock_quantity() : null;

            $products[] = [
                'sku'          => trim((string)$product->get_sku()),
                'name'         => wp_strip_all_tags($product->get_name()),
                'product_id'   => (int)$id,
                'parent_id'    => $product->is_type('variation') ? (int)$product->get_parent_id() : 0,
                'manage_stock' => $manage_stock,
                'woo_qty'      => null !== $qty ? $this->clean_number((float)$qty) : null,
                'woo_status'   => $this->get_stock_status_label($product->get_stock_status()),
            ];
        }

        return $products;
    }

    private function get_stock_status_label ( string $status ): string
    {
        $options = function_exists('wc_get_product_stock_status_options') ? wc_get_product_stock_status_options() : [];

        return isset($options[$status]) ? (string)$options[$status] : $status;
    }

    /**
     * Returns an int for whole numbers and a float otherwise, so the table shows "5" instead of "5.0".
     */
    private function clean_number ( float $value )
    {
        $value = round($value, 3);

        return floor($value) === $value ? (int)$value : $value;
    }

    private function format_number ( $value ): string
    {
        return null === $value ? '—' : (string)$value;
    }

    /**
     * Prevents spreadsheet formula injection from product names or SKUs.
     */
    private function csv_safe ( string $value ): string
    {
        return preg_match('/^[=+\-@\t\r]/', $value) ? "'" . $value : $value;
    }
}
