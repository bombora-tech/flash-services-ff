<?php

/**
 * The admin-specific functionality of the plugin.
 *
 * @link       https://nive.sk
 * @since      1.0.0
 *
 * @package    Flash_Services
 * @subpackage Flash_Services/admin
 */

class Flash_Services_Admin
{
    public function __construct( $plugin_name, $version )
    {
    }

    /**
     * Displays WMS tracking links in the WooCommerce order admin detail.
     */
    public function display_wms_packages_in_order_admin( $order ) {
        if ( !$order instanceof WC_Order ) {
            return;
        }

        $tracking_links = (new Flash_Services_Order_Tracking())->get_tracking_links_for_order($order);

        if ( empty($tracking_links) ) {
            return;
        }

        echo '<p><strong>' . esc_html__( 'Sledovací čísla:', 'flash-services' ) . '</strong></p>';
        echo '<ul style="margin:0 0 12px 0;">';

        foreach ( $tracking_links as $tracking_link ) {
            echo '<li>';

            if ( '' !== $tracking_link['url'] ) {
                echo '<a href="' . esc_url($tracking_link['url']) . '" target="_blank" rel="noopener noreferrer">' . esc_html($tracking_link['number']) . '</a>';
            } else {
                echo esc_html($tracking_link['number']);
            }

            echo '</li>';
        }

        echo '</ul>';
    }


    /**
     * Renders the Flash WMS box in the left order column (below Customer).
     */
    public function display_wms_box_in_order_admin( $order ): void {
        if ( $order instanceof WC_Order ) {
            $this->render_wms_sync_status( $order );
        }
    }

    /**
     * Czech labels of WMS operation and delivery status codes.
     */
    public const WMS_STATUS_LABELS = [
        'wt'   => 'Čeká na dodání zboží',
        'new'  => 'Nová',
        'pen'  => 'Čeká na zpracování',
        'proc' => 'Vychystává se',
        'res'  => 'Kontrola (přeskenování)',
        'box'  => 'Balí se',
        'ok'   => 'Hotovo – zabaleno',
        'rpd'  => 'Dopravce má data zásilky',
        'arr'  => 'Převzato dopravcem',
        'pfd'  => 'Připraveno k odjezdu',
        'dep'  => 'Na cestě',
        'rfp'  => 'Připraveno k vyzvednutí',
        'del'  => 'Doručeno',
        'pb'   => 'Vrací se odesílateli',
        'ret'  => 'Vráceno',
        'can'  => 'Zrušeno',
        'rpa'  => 'Vratka dorazila do skladu',
        'rej'  => 'Odmítnuto příjemcem',
        'att'  => 'Neúspěšný pokus o doručení',
        'cus'  => 'Celní řízení',
    ];

    private function wms_status_html( string $code ): string {
        if ( '' === $code ) {
            return '<span class="fs-muted">—</span>';
        }

        $label = self::WMS_STATUS_LABELS[ $code ] ?? $code;

        return esc_html( $label ) . ( isset( self::WMS_STATUS_LABELS[ $code ] ) ? ' <code class="fs-code">' . esc_html( $code ) . '</code>' : '' );
    }

    /**
     * Shows the last known WMS status of the order and a button to sync it now.
     */
    private function render_wms_sync_status( WC_Order $order ): void {
        $wms_status      = (string) $order->get_meta( Flash_Services_Order_Sync::META_WMS_STATUS, true );
        $shipping_status = (string) $order->get_meta( Flash_Services_Order_Sync::META_WMS_SHIPPING_STATUS, true );
        $synced_at       = Flash_Services_Order_Sync::get_synced_at( $order );
        $sync_error      = (string) $order->get_meta( Flash_Services_Order_Sync::META_SYNC_ERROR, true );
        $result          = isset( $_GET['flash_sync_result'] ) ? sanitize_key( wp_unslash( $_GET['flash_sync_result'] ) ) : '';
        $is_sent         = '' !== (string) $order->get_meta( Flash_Services_Order::META_SENT, true );
        $send_error      = (string) $order->get_meta( Flash_Services_Order::META_SEND_ERROR, true );

        $is_missing      = $is_sent && '' !== (string) $order->get_meta( Flash_Services_Order_Sync::META_WMS_MISSING, true );

        $hold            = $is_sent && ! $is_missing ? '' : Flash_Services_B2B::get_hold_reason( $order );
        $needs_carrier   = Flash_Services_B2B::HOLD_CARRIER === $hold;

        if ( $is_missing ) {
            $pill = '<span class="fs-pill fs-pill--warn">' . esc_html__( 'Ve WMS není', 'flash-services' ) . '</span>';
        } elseif ( $is_sent ) {
            $pill = '<span class="fs-pill fs-pill--ok">' . esc_html__( 'Ve skladu', 'flash-services' ) . '</span>';
        } elseif ( $needs_carrier ) {
            $pill = '<span class="fs-pill fs-pill--warn">' . esc_html__( 'Vyberte dopravce', 'flash-services' ) . '</span>';
        } elseif ( '' !== $send_error ) {
            $pill = '<span class="fs-pill fs-pill--bad">' . esc_html__( 'Neodesláno', 'flash-services' ) . '</span>';
        } else {
            $pill = '<span class="fs-pill fs-pill--neutral">' . esc_html__( 'Zatím neodesláno', 'flash-services' ) . '</span>';
        }

        echo '<div class="form-field form-field-wide fs-order-box">';
        echo '<div class="fs-order-box__head"><strong><span class="fs-order-box__icon">' . Flash_Services_Admin_Menu::get_icon_svg( 'currentColor', 16 ) . '</span> ' . esc_html__( 'Flash WMS', 'flash-services' ) . '</strong>' . $pill . '</div>'; // Pill escaped above.

        if ( 'ok' === $result ) {
            echo '<p class="fs-order-box__flash fs-order-box__flash--ok">' . esc_html__( 'Stav načten ze skladu.', 'flash-services' ) . '</p>';
        } elseif ( 'failed' === $result ) {
            echo '<p class="fs-order-box__flash fs-order-box__flash--bad">' . esc_html__( 'Stav se nepodařilo načíst.', 'flash-services' ) . '</p>';
        }

        if ( ! $is_sent && ! $needs_carrier && '' !== $send_error ) {
            echo '<p class="fs-order-box__error">' . esc_html( $send_error ) . '</p>';
        }

        if ( '' !== $hold && ! $needs_carrier ) {
            echo '<p class="description">' . esc_html( Flash_Services_B2B::get_hold_message( $hold ) ) . '</p>';
        }

        if ( $is_missing ) {
            echo '<p class="description">' . esc_html__( 'Objednávka už byla odeslaná, ale ve WMS teď není. Automaticky se znovu nepošle. Až ji budete chtít ve skladu, klikněte na „Odeslat do WMS“.', 'flash-services' ) . '</p>';
        }

        echo '<dl class="fs-order-box__list">';
        echo '<dt>' . esc_html__( 'Sklad', 'flash-services' ) . '</dt><dd>' . $this->wms_status_html( $wms_status ) . '</dd>';
        echo '<dt>' . esc_html__( 'Doprava', 'flash-services' ) . '</dt><dd>' . $this->wms_status_html( $shipping_status ) . '</dd>';
        echo '<dt>' . esc_html__( 'Načteno', 'flash-services' ) . '</dt><dd>' . ( $synced_at ? esc_html( wp_date( 'j. n. Y H:i', $synced_at ) ) : '<span class="fs-muted">' . esc_html__( 'zatím ne', 'flash-services' ) . '</span>' ) . '</dd>';
        echo '</dl>';

        if ( '' !== $sync_error && ! $is_missing ) {
            echo '<p class="fs-order-box__error">' . esc_html( $sync_error ) . '</p>';
        }

        if ( current_user_can( 'edit_shop_orders' ) || current_user_can( 'manage_woocommerce' ) ) {
            $url = wp_nonce_url(
                admin_url( 'admin-post.php?action=flash_services_sync_order&order_id=' . $order->get_id() ),
                'flash_services_sync_order_' . $order->get_id()
            );

            $can_send    = ( ! $is_sent || $is_missing ) && ( '' === $hold || $needs_carrier ) && current_user_can( 'manage_woocommerce' );
            $pick_option = $can_send && Flash_Services_B2B::is_wholesale_shop();

            if ( $pick_option ) {
                $this->render_carrier_select( $order );
            }

            echo '<p class="fs-order-box__actions">';

            if ( $can_send ) {
                $send_url = wp_nonce_url(
                    admin_url( 'admin-post.php?action=flash_services_send_order&order_id=' . $order->get_id() ),
                    'flash_services_send_order_' . $order->get_id()
                );

                // The box is inside the order form, so the chosen carrier is added to the link.
                $onclick = "var s=document.getElementById('flash_wms_carrier');if(!s.value){window.alert(" . wp_json_encode( __( 'Nejdřív vyberte dopravce.', 'flash-services' ) ) . ");s.focus();return false;}this.href+='&wms_carrier='+encodeURIComponent(s.value);";

                echo '<a class="button button-small button-primary" href="' . esc_url( $send_url ) . '"' . ( $pick_option ? ' onclick="' . esc_attr( $onclick ) . '"' : '' ) . '>'
                     . esc_html__( 'Odeslat do WMS', 'flash-services' ) . '</a> ';
            }

            echo '<a class="button button-small" href="' . esc_url( $url ) . '">'
                 . esc_html__( 'Načíst stav ze skladu', 'flash-services' ) . '</a></p>';

            if ( $is_sent && current_user_can( 'manage_woocommerce' ) ) {
                $resend_prefix = (string) get_option( 'flash_shipping_order_prefix', '' );
                $resend_number = Flash_Services_Order::suggest_resend_number( $order, $resend_prefix );
                $resend_from   = Flash_Services_Order_Sync::get_tracked_number( $order, $resend_prefix );
                $resend_url    = wp_nonce_url(
                    admin_url( 'admin-post.php?action=flash_services_resend_order&order_id=' . $order->get_id() ),
                    'flash_services_resend_order_' . $order->get_id()
                );
                $confirm = sprintf(
                    /* translators: 1: new WMS number, 2: current WMS number */
                    __( 'Odeslat objednávku do WMS znovu jako %1$s (nebo další volné číslo)? Původní výdejku %2$s musí být ve WMS smazaná nebo stornovaná, jinak se zboží vyskladní dvakrát.', 'flash-services' ),
                    $resend_number,
                    $resend_from
                );

                echo '<details class="fs-order-box__more"><summary>' . esc_html__( 'Výdejka ve WMS chybí nebo je špatně?', 'flash-services' ) . '</summary>';
                echo '<p class="description">' . esc_html(
                    sprintf(
                        /* translators: %s: current WMS number */
                        __( 'Když jste výdejku %s ve WMS smazali, API ji může vracet dál a pod stejným číslem ji nejde poslat znovu. Pošlete objednávku pod novým číslem – s aktuálními položkami a rozdělením balení.', 'flash-services' ),
                        $resend_from
                    )
                ) . '</p>';
                echo '<p><a class="button button-small" href="' . esc_url( $resend_url ) . '" onclick="return window.confirm(' . esc_attr( wp_json_encode( $confirm ) ) . ');">'
                     . esc_html( sprintf( __( 'Odeslat znovu jako %s', 'flash-services' ), $resend_number ) ) . '</a></p>';
                echo '</details>';
            }
        }

        $prefix         = (string) get_option( 'flash_shipping_order_prefix', '' );
        $base_number    = Flash_Services_Order_Sync::get_wms_base_number( $order, $prefix );
        $tracked_number = Flash_Services_Order_Sync::get_tracked_number( $order, $prefix );
        $is_custom      = $tracked_number !== $base_number;

        echo '<details class="fs-order-box__more"' . ( $is_custom ? ' open' : '' ) . '><summary>'
             . esc_html( sprintf( __( 'Číslo výdejky ve WMS: %s', 'flash-services' ), $tracked_number ) ) . '</summary>';
        echo '<input type="text" id="flash_wms_number" name="flash_wms_number" value="' . esc_attr( $tracked_number ) . '" placeholder="' . esc_attr( $base_number ) . '" aria-label="' . esc_attr__( 'Číslo výdejky ve WMS', 'flash-services' ) . '">';
        wp_nonce_field( 'flash_services_wms_number', 'flash_wms_number_nonce' );
        echo '<span class="description">' . esc_html(
            sprintf(
                /* translators: %s: example number */
                __( 'Měňte jen při ručním opětovném odeslání. Výdejku %s-2 plugin najde sám; jinou zadejte sem a uložte tlačítkem Aktualizovat.', 'flash-services' ),
                $base_number
            )
        ) . '</span></details>';

        echo '</div>';
    }

    /**
     * Wholesale shop: choice of the WMS carrier for this order.
     */
    private function render_carrier_select( WC_Order $order ): void {
        $types    = get_option( 'flash_shipping_types', [] );
        $selected = Flash_Services_Order::get_carrier_id( $order );

        echo '<p class="fs-order-box__carrier"><label for="flash_wms_carrier">' . esc_html__( 'Dopravce', 'flash-services' ) . '</label>';
        echo '<select id="flash_wms_carrier"><option value="">' . esc_html__( 'Vyberte dopravce', 'flash-services' ) . '</option>';

        foreach ( is_array( $types ) ? $types : [] as $type ) {
            if ( is_array( $type ) && isset( $type['id'], $type['name'] ) ) {
                echo '<option value="' . esc_attr( $type['id'] ) . '"' . selected( (string) $type['id'], $selected, false ) . '>' . esc_html( $type['name'] ) . '</option>';
            }
        }

        echo '</select>';

        if ( empty( $types ) ) {
            echo ' <a href="' . esc_url( admin_url( 'admin.php?page=flash-wms&section=shipping' ) ) . '">' . esc_html__( 'Nejdřív načtěte typy doprav z WMS', 'flash-services' ) . '</a>';
        }

        echo '</p>';
    }

    /**
     * Checks the status of all open orders right away, without the background queue.
     */
    public function handle_sync_all_now(): void {
        if ( ! current_user_can( 'manage_woocommerce' ) ) {
            wp_die( esc_html__( 'Nemáte oprávnění.', 'flash-services' ), 403 );
        }

        check_admin_referer( 'flash_services_sync_all_now' );

        $result = ( new Flash_Services_Sync_Scheduler() )->run_manual() ? 'done' : 'busy';

        $back = wp_get_referer() ?: admin_url( 'admin.php?page=flash-wms&section=sync' );

        wp_safe_redirect( add_query_arg( 'flash_sync_all', $result, remove_query_arg( [ 'flash_sync_all', 'flash_test' ], $back ) ) );
        exit;
    }

    /**
     * Renders the "Synchronizovat všechny teď" button in Flash Shipping > API.
     */
    public function render_sync_now_field( $value ): void {
        $title  = isset( $value['title'] ) ? (string) $value['title'] : (string) ( $value['name'] ?? '' );
        $result = isset( $_GET['flash_sync_all'] ) ? sanitize_key( wp_unslash( $_GET['flash_sync_all'] ) ) : '';
        $url    = wp_nonce_url( admin_url( 'admin-post.php?action=flash_services_sync_all_now' ), 'flash_services_sync_all_now' );

        echo '<tr valign="top"><th scope="row" class="titledesc">' . esc_html( $title ) . '</th><td class="forminp">';

        Flash_Services_Overview::render_sync_notice( $result );

        echo '<a class="button" href="' . esc_url( $url ) . '">' . esc_html__( 'Zkontrolovat všechny objednávky teď', 'flash-services' ) . '</a>';
        echo '<p class="description">' . esc_html__( 'Nemusíte čekat na další automatickou kontrolu. Funguje i při vypnutém automatickém režimu.', 'flash-services' ) . '</p>';
        echo '</td></tr>';
    }

    /**
     * Saves the "Číslo ve WMS" field when the order is updated.
     */
    public function save_wms_number( $order_id ): void {
        if ( ! isset( $_POST['flash_wms_number'], $_POST['flash_wms_number_nonce'] ) ) {
            return;
        }

        if ( ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['flash_wms_number_nonce'] ) ), 'flash_services_wms_number' ) ) {
            return;
        }

        if ( ! current_user_can( 'edit_shop_orders' ) && ! current_user_can( 'manage_woocommerce' ) ) {
            return;
        }

        $order = wc_get_order( $order_id );

        if ( ! $order ) {
            return;
        }

        $prefix      = (string) get_option( 'flash_shipping_order_prefix', '' );
        $base_number = Flash_Services_Order_Sync::get_wms_base_number( $order, $prefix );
        $new_number  = sanitize_text_field( wp_unslash( $_POST['flash_wms_number'] ) );
        $old_number  = Flash_Services_Order_Sync::get_tracked_number( $order, $prefix );

        if ( $new_number === $old_number ) {
            return;
        }

        if ( '' === $new_number || $new_number === $base_number ) {
            $order->delete_meta_data( Flash_Services_Order_Sync::META_WMS_NUMBER );
            $new_number = $base_number;
        } else {
            $order->update_meta_data( Flash_Services_Order_Sync::META_WMS_NUMBER, $new_number );
        }

        $order->delete_meta_data( Flash_Services_Order_Sync::META_SYNC_ERROR );
        $order->delete_meta_data( Flash_Services_Order_Sync::META_WMS_MISSING );
        $order->save_meta_data();
        $order->add_order_note( sprintf( 'WMS: číslo výdejky změněno ručně z %1$s na %2$s.', $old_number, $new_number ) );
    }

    /**
     * Synchronizes one order with the WMS and returns to the order screen.
     */
    public function handle_sync_single_order(): void {
        $order_id = isset( $_GET['order_id'] ) ? absint( wp_unslash( $_GET['order_id'] ) ) : 0;

        if ( ! current_user_can( 'edit_shop_orders' ) && ! current_user_can( 'manage_woocommerce' ) ) {
            wp_die( esc_html__( 'Nemáte oprávnění.', 'flash-services' ), 403 );
        }

        check_admin_referer( 'flash_services_sync_order_' . $order_id );

        $order = wc_get_order( $order_id );

        if ( ! $order ) {
            wp_die( esc_html__( 'Objednávka nebyla nalezena.', 'flash-services' ), 404 );
        }

        $sync   = new Flash_Services_Order_Sync();
        $result = $sync->sync_order( $order );

        wp_safe_redirect( add_query_arg( 'flash_sync_result', 'failed' === $result['result'] ? 'failed' : 'ok', $order->get_edit_order_url() ) );
        exit;
    }

    public function render_product_search_field( $value ): void {
        $field_id    = isset( $value['id'] ) ? (string) $value['id'] : '';
        $field_title = isset( $value['title'] ) ? (string) $value['title'] : ( $value['name'] ?? '' );
        $field_value = isset( $value['value'] ) ? (array) $value['value'] : [];
        $description = isset( $value['desc'] ) ? (string) $value['desc'] : '';
        $product_ids = array_filter( array_map( 'absint', $field_value ) );

        ?>
        <tr>
            <th scope="row" class="titledesc">
                <label for="<?php echo esc_attr( $field_id ); ?>"><?php echo esc_html( $field_title ); ?></label>
            </th>
            <td class="forminp forminp-flash-services-product-search">
                <select
                    class="wc-product-search"
                    multiple="multiple"
                    style="width: 50%;"
                    id="<?php echo esc_attr( $field_id ); ?>"
                    name="<?php echo esc_attr( $field_id ); ?>[]"
                    data-placeholder="<?php esc_attr_e( 'Vyhledat produkt…', 'flash-services' ); ?>"
                    data-action="woocommerce_json_search_products"
                >
                    <?php
                    foreach ( $product_ids as $product_id ) {
                        $product = wc_get_product( $product_id );

                        if ( ! $product ) {
                            continue;
                        }

                        echo '<option value="' . esc_attr( $product_id ) . '" selected="selected">'
                                . esc_html( wp_strip_all_tags( $product->get_formatted_name() ) )
                                . '</option>';
                    }
                    ?>
                </select>
                <?php if ( '' !== $description ) : ?>
                    <p class="description"><?php echo esc_html( $description ); ?></p>
                <?php endif; ?>
            </td>
        </tr>
        <?php
    }

    public function render_meta_key_input_field( $value ): void {
        $field_id          = isset( $value['id'] ) ? (string) $value['id'] : '';
        $field_title       = isset( $value['title'] ) ? (string) $value['title'] : ( $value['name'] ?? '' );
        $field_value       = isset( $value['value'] ) ? (string) $value['value'] : (string)get_option($field_id, '');
        $description       = isset( $value['desc'] ) ? (string) $value['desc'] : '';
        $suggestions       = isset( $value['suggestions'] ) && is_array( $value['suggestions'] ) ? $value['suggestions'] : [];
        $suggestions       = array_values( array_unique( array_filter( array_map( 'strval', $suggestions ) ) ) );
        $datalist_id       = $field_id . '_suggestions';
        $placeholder       = $value['custom_attributes']['placeholder'] ?? '';

        ?>
        <tr>
            <th scope="row" class="titledesc">
                <label for="<?php echo esc_attr( $field_id ); ?>"><?php echo esc_html( $field_title ); ?></label>
            </th>
            <td class="forminp forminp-text">
                <input
                    name="<?php echo esc_attr( $field_id ); ?>"
                    id="<?php echo esc_attr( $field_id ); ?>"
                    type="text"
                    style="min-width: 420px; max-width: 100%;"
                    value="<?php echo esc_attr( $field_value ); ?>"
                    placeholder="<?php echo esc_attr( $placeholder ); ?>"
                    list="<?php echo esc_attr( $datalist_id ); ?>"
                />

                <?php if ( !empty($suggestions) ) : ?>
                    <datalist id="<?php echo esc_attr( $datalist_id ); ?>">
                        <?php foreach ( $suggestions as $suggestion ) : ?>
                            <option value="<?php echo esc_attr( $suggestion ); ?>"></option>
                        <?php endforeach; ?>
                    </datalist>
                <?php endif; ?>

                <?php if ( !empty($suggestions) ) : ?>
                    <p class="description">
                        <?php echo esc_html__( 'Známé nebo nalezené klíče – kliknutím klíč přidáte do pole:', 'flash-services' ); ?>
                        <?php foreach ( $suggestions as $suggestion ) : ?>
                            <button
                                type="button"
                                class="button-link"
                                style="display:inline-block;margin:2px 6px 2px 0;"
                                onclick="(function(input,key){if(!input){return;}var parts=input.value.split(/[\s,;]+/).filter(Boolean);if(parts.indexOf(key)===-1){parts.push(key);}input.value=parts.join(', ');})(document.getElementById('<?php echo esc_js( $field_id ); ?>'), '<?php echo esc_js( $suggestion ); ?>');"
                            ><code><?php echo esc_html( $suggestion ); ?></code></button>
                        <?php endforeach; ?>
                    </p>
                <?php else : ?>
                    <p class="description">
                        <?php echo esc_html__( 'Pro tuto dopravu zatím nebyly nalezeny žádné uložené klíče. Po první objednávce s výdejním místem se tu mohou zobrazit návrhy.', 'flash-services' ); ?>
                    </p>
                <?php endif; ?>

                <?php if ( '' !== $description ) : ?>
                    <p class="description"><?php echo esc_html( $description ); ?></p>
                <?php endif; ?>
            </td>
        </tr>
        <?php
    }

    public function render_shipping_method_multiselect_field( $value ): void {
        $field_id    = isset( $value['id'] ) ? (string) $value['id'] : '';
        $field_title = isset( $value['title'] ) ? (string) $value['title'] : ( $value['name'] ?? '' );
        $description = isset( $value['desc'] ) ? (string) $value['desc'] : '';
        $options     = isset( $value['options'] ) && is_array( $value['options'] ) ? $value['options'] : [];
        $selected    = get_option($field_id, []);

        if ( !is_array($selected) ) {
            $selected = preg_split('/[\s,;]+/', (string)$selected, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        }

        $selected = array_values(array_unique(array_filter(array_map('strval', $selected))));

        ?>
        <tr>
            <th scope="row" class="titledesc">
                <label for="<?php echo esc_attr( $field_id ); ?>"><?php echo esc_html( $field_title ); ?></label>
            </th>
            <td class="forminp forminp-multiselect">
                <select
                    name="<?php echo esc_attr( $field_id ); ?>[]"
                    id="<?php echo esc_attr( $field_id ); ?>"
                    multiple="multiple"
                    class="wc-enhanced-select"
                    style="min-width: 420px; max-width: 100%;"
                    data-placeholder="<?php esc_attr_e( 'Vyberte dopravy…', 'flash-services' ); ?>"
                >
                    <?php foreach ( $options as $option_value => $option_label ) : ?>
                        <option
                            value="<?php echo esc_attr( $option_value ); ?>"
                            <?php selected( in_array((string)$option_value, $selected, true) ); ?>
                        >
                            <?php echo esc_html( $option_label ); ?>
                        </option>
                    <?php endforeach; ?>
                </select>

                <?php if ( '' !== $description ) : ?>
                    <p class="description"><?php echo esc_html( $description ); ?></p>
                <?php endif; ?>

                <p class="description">
                    <?php echo esc_html__( 'Jen u vybraných doprav se níže zobrazí nastavení meta klíčů a jen ty mohou posílat shipping_extern_id.', 'flash-services' ); ?>
                </p>
            </td>
        </tr>
        <?php
    }

    public function render_order_payload_preview_field( $value ): void {
        $field_id      = isset( $value['id'] ) ? (string) $value['id'] : 'flash_shipping_order_payload_preview';
        $field_title   = isset( $value['title'] ) ? (string) $value['title'] : ( $value['name'] ?? '' );
        $description   = isset( $value['desc'] ) ? (string) $value['desc'] : '';
        $order_id      = isset( $_GET['flash_preview_order_id'] ) ? absint( wp_unslash( $_GET['flash_preview_order_id'] ) ) : 0;
        $nonce         = isset( $_GET['flash_preview_nonce'] ) ? sanitize_text_field( wp_unslash( $_GET['flash_preview_nonce'] ) ) : '';
        $preview_url   = add_query_arg(
            [
                'page'                   => 'flash-wms',
                'section'                => 'advanced',
                'flash_preview_order_id' => '__ORDER_ID__',
                'flash_preview_nonce'    => wp_create_nonce( 'flash_services_preview_order_payload' ),
            ],
            admin_url( 'admin.php' )
        );
        $preview_data  = null;
        $preview_error = '';

        if ( $order_id > 0 ) {
            if ( ! current_user_can( 'manage_woocommerce' ) ) {
                $preview_error = __( 'Nemáte oprávnění zobrazit data objednávky.', 'flash-services' );
            } elseif ( ! wp_verify_nonce( $nonce, 'flash_services_preview_order_payload' ) ) {
                $preview_error = __( 'Neplatný bezpečnostní token. Zkuste náhled spustit znovu.', 'flash-services' );
            } else {
                $preview_data = $this->get_order_payload_preview( $order_id );
            }
        }

        ?>
        <tr>
            <th scope="row" class="titledesc">
                <label for="<?php echo esc_attr( $field_id ); ?>"><?php echo esc_html( $field_title ); ?></label>
            </th>
            <td class="forminp forminp-text">
                <input
                    id="<?php echo esc_attr( $field_id ); ?>"
                    type="number"
                    min="1"
                    step="1"
                    value="<?php echo esc_attr( $order_id ?: '' ); ?>"
                    placeholder="<?php esc_attr_e( 'ID objednávky', 'flash-services' ); ?>"
                    style="width: 160px;"
                />
                <button
                    type="button"
                    class="button"
                    data-preview-url="<?php echo esc_attr( $preview_url ); ?>"
                    onclick="(function(button){var input=document.getElementById('<?php echo esc_js( $field_id ); ?>');var id=input ? input.value : '';if(!id){return;}window.location.href=button.getAttribute('data-preview-url').replace('__ORDER_ID__', encodeURIComponent(id));})(this);"
                >
                    <?php echo esc_html__( 'Zobrazit data', 'flash-services' ); ?>
                </button>

                <?php if ( '' !== $description ) : ?>
                    <p class="description"><?php echo esc_html( $description ); ?></p>
                <?php endif; ?>

                <?php if ( '' !== $preview_error ) : ?>
                    <p class="notice notice-error inline" style="padding:8px 12px;"><?php echo esc_html( $preview_error ); ?></p>
                <?php endif; ?>

                <?php if ( null !== $preview_data ) : ?>
                    <?php
                    $payload      = $preview_data['payload'] ?? $preview_data;
                    $debug        = $preview_data['pickup_external_id_debug'] ?? [];
                    $preview_json = wp_json_encode( $payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
                    $debug_json   = wp_json_encode( $debug, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
                    ?>
                    <p>
                        <strong>
                            <?php
                            printf(
                                /* translators: %d: WooCommerce order ID. */
                                esc_html__( 'Data pro objednávku #%d:', 'flash-services' ),
                                $order_id
                            );
                            ?>
                        </strong>
                    </p>
                    <textarea
                        readonly="readonly"
                        style="width:100%;min-height:420px;font-family:Menlo,Consolas,monospace;font-size:12px;"
                    ><?php echo esc_textarea( false !== $preview_json ? $preview_json : '' ); ?></textarea>

                    <p>
                        <strong><?php echo esc_html__( 'Diagnostika výdejního místa:', 'flash-services' ); ?></strong>
                    </p>
                    <textarea
                        readonly="readonly"
                        style="width:100%;min-height:320px;font-family:Menlo,Consolas,monospace;font-size:12px;"
                    ><?php echo esc_textarea( false !== $debug_json ? $debug_json : '' ); ?></textarea>
                <?php endif; ?>
            </td>
        </tr>
        <?php
    }

    private function get_order_payload_preview( int $order_id ): array {
        if ( ! class_exists( 'Flash_Services_Order' ) ) {
            require_once plugin_dir_path( dirname( __FILE__ ) ) . 'includes/class-flash-services-order.php';
        }

        $order_handler = new Flash_Services_Order( false );

        return $order_handler->get_order_preview_data( $order_id );
    }

    public function sanitize_bundle_parent_product_ids( $value, $option, $raw_value ): array {
        $product_ids = array_filter( array_map( 'absint', (array) $raw_value ) );
        $product_ids = array_map( [ 'Flash_Services_Product_Helper', 'get_default_product_id' ], $product_ids );
        $product_ids = array_filter( array_map( 'absint', $product_ids ) );

        return array_values( array_unique( $product_ids ) );
    }

    public function sanitize_external_shipping_method_ids( $value, $option, $raw_value ): array {
        $method_ids = array_filter(array_map('sanitize_text_field', array_map('strval', (array)$raw_value)));

        return array_values(array_unique($method_ids));
    }


    public function fetch_shipping_methods_from_api() {
        $page    = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';
        $tab     = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : '';
        $do_sync = isset( $_GET['do_sync'] ) ? sanitize_text_field( wp_unslash( $_GET['do_sync'] ) ) : '';

        if (
            'flash-wms' === $page
            && '1' === $do_sync
        ) {
            if ( ! current_user_can( 'manage_woocommerce' ) ) {
                return;
            }

            check_admin_referer( 'flash_services_sync_shipping_methods' );

            $result = $this->sync_shipping_methods();

            if ( is_wp_error($result) ) {
                $message = $result->get_error_message();

                add_action( 'admin_notices', static function () use ( $message ) {
                    echo '<div class="notice notice-error is-dismissible"><p>' .
                         esc_html($message) .
                         '</p></div>';
                } );

                return;
            }

            add_action( 'admin_notices', static function () {
                echo '<div class="notice notice-success is-dismissible"><p>' .
                     esc_html__( 'Dopravy byly úspěšně synchronizovány.', 'flash-services' ) .
                     '</p></div>';
            } );
        }
    }

    /**
     * Loads WMS shipping types without deleting a valid previous configuration on failure.
     */
    private function sync_shipping_methods()
    {

        $flash_api = new Flash_Services_Connector();
        $response = $flash_api->get_response_get('shipping_type/');

        if ( !is_array($response) || !isset($response['results']) || !is_array($response['results']) ) {
            return new WP_Error(
                'flash_services_shipping_sync_failed',
                sprintf(
                    /* translators: %s: WMS API error message. */
                    __('Dopravy se nepodařilo synchronizovat. Původní mapování zůstalo zachované. %s', 'flash-services'),
                    $flash_api->get_error_status()
                )
            );
        }

        $shipping_types = [];

        foreach ( $response['results'] as $shipping_type ) {
            if ( ! is_array( $shipping_type ) ) {
                continue;
            }

            $shipping_id   = isset( $shipping_type['id'] ) ? sanitize_text_field( (string) $shipping_type['id'] ) : '';
            $shipping_name = isset( $shipping_type['name'] ) ? sanitize_text_field( (string) $shipping_type['name'] ) : '';

            if ( '' === $shipping_id || '' === $shipping_name ) {
                continue;
            }

            $shipping_types[] = [
                'id'   => $shipping_id,
                'name' => $shipping_name,
            ];
        }

        update_option('flash_shipping_types', $shipping_types, false);

        return true;
    }

}
