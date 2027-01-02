<?php

/**
 * Safety net: makes sure paid orders reach the WMS even when the background queue
 * (Action Scheduler) is blocked or the server cron does not run.
 *
 * It does not depend on Action Scheduler. It is started by
 *  - its own WP-Cron event every 5 minutes, and
 *  - any PHP request to the site when the last check is older than 10 minutes
 *    (after the response has been sent, so visitors do not wait).
 *
 * @package    Flash_Services
 * @subpackage Flash_Services/includes
 */

class Flash_Services_Guard
{
    public const CRON_HOOK   = 'flash_services_guard';
    public const CRON_PERIOD = 'flash_services_5min';
    public const LAST_CHECK  = 'flash_services_guard_last';
    public const META_NEXT   = '_flash_wms_guard_next';

    private const LAST_ALERT = 'flash_services_guard_alert';

    /** Seconds between checks: started by cron / by a site visit. */
    private const INTERVAL_CRON  = 4 * MINUTE_IN_SECONDS;
    private const INTERVAL_VISIT = 10 * MINUTE_IN_SECONDS;

    /** The normal background job gets this long before the guard sends the order itself. */
    private const GRACE = 4 * MINUTE_IN_SECONDS;

    /** Only orders paid / created in this period are sent automatically. */
    private const MAX_AGE = 14 * DAY_IN_SECONDS;

    /** Orders not in the WMS after this time are reported as a problem. */
    private const ALERT_AFTER = 15 * MINUTE_IN_SECONDS;
    private const ALERT_AGAIN = 6 * HOUR_IN_SECONDS;

    private const SEND_BUDGET = 40;

    /** A background action running longer than this is considered dead. */
    private const STUCK_AFTER = 10 * MINUTE_IN_SECONDS;

    public function register (): void
    {
        add_filter('cron_schedules', [ $this, 'add_cron_period' ]);
        add_action('init', [ $this, 'schedule' ]);
        add_action(self::CRON_HOOK, [ $this, 'run_from_cron' ]);
        add_action('shutdown', [ $this, 'maybe_run_after_visit' ], PHP_INT_MAX);
    }

    public function add_cron_period ( $schedules ): array
    {
        $schedules = is_array($schedules) ? $schedules : [];

        $schedules[self::CRON_PERIOD] = [ 'interval' => 5 * MINUTE_IN_SECONDS, 'display' => 'Flash WMS: 5 min' ];

        return $schedules;
    }

    public function schedule (): void
    {
        if ( !wp_next_scheduled(self::CRON_HOOK) ) {
            wp_schedule_event(time() + MINUTE_IN_SECONDS, self::CRON_PERIOD, self::CRON_HOOK);
        }
    }

    public function run_from_cron (): void
    {
        if ( $this->claim_check(self::INTERVAL_CRON) ) {
            $this->run();
        }
    }

    public function maybe_run_after_visit (): void
    {
        if ( wp_installing() || wp_doing_cron() || ( defined('WP_CLI') && WP_CLI ) || !did_action('init') || !function_exists('wc_get_orders') ) {
            return;
        }

        if ( time() - (int)get_option(self::LAST_CHECK, 0) < self::INTERVAL_VISIT ) {
            return;
        }

        // Without this the visitor would wait for the check to finish.
        if ( !self::can_finish_request() || !$this->claim_check(self::INTERVAL_VISIT) ) {
            return;
        }

        self::finish_request();
        $this->run();
    }

    public static function can_finish_request (): bool
    {
        return function_exists('fastcgi_finish_request') || function_exists('litespeed_finish_request') || wp_doing_cron();
    }

    /**
     * Sends the response to the browser; the script continues in the background.
     */
    public static function finish_request (): void
    {
        ignore_user_abort(true);

        if ( function_exists('session_status') && PHP_SESSION_ACTIVE === session_status() ) {
            session_write_close();
        }

        if ( function_exists('fastcgi_finish_request') ) {
            fastcgi_finish_request();
        } elseif ( function_exists('litespeed_finish_request') ) {
            litespeed_finish_request();
        }

        if ( function_exists('set_time_limit') ) {
            @set_time_limit(300); // phpcs:ignore -- may be disabled on the hosting.
        }
    }

    /**
     * Each step is independent: a failure in one must not stop the others. Orders go first,
     * the shared queue (jobs of other plugins, which may hang) goes last.
     */
    public function run (): void
    {
        foreach ( [ 'release_stuck_actions', 'send_unsent_orders', 'run_overdue_status_sync', 'send_alert', 'run_overdue_queue' ] as $step ) {
            try {
                $this->$step();
            } catch ( Throwable $e ) {
                self::log('error', 'Guard step failed.', [ 'step' => $step, 'error_message' => $e->getMessage() ]);
            }
        }
    }

    /**
     * Atomically takes the next check, so parallel visits do not run it twice.
     */
    private function claim_check ( int $interval ): bool
    {
        global $wpdb;

        $now  = time();
        $last = get_option(self::LAST_CHECK, false);

        if ( false === $last ) {
            return add_option(self::LAST_CHECK, (string)$now);
        }

        if ( $now - (int)$last < $interval ) {
            return false;
        }

        $won = $wpdb->query($wpdb->prepare(
            "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND option_value = %s",
            (string)$now,
            self::LAST_CHECK,
            (string)$last
        ));

        wp_cache_delete(self::LAST_CHECK, 'options');
        wp_cache_delete('alloptions', 'options');

        return 1 === (int)$won;
    }

    // ------------------------------------------------------------------
    // Orders
    // ------------------------------------------------------------------

    /**
     * Processing orders that are not in the WMS, waiting at least $min_age seconds.
     *
     * @return WC_Order[]
     */
    public static function get_unsent_orders ( int $min_age = 0 ): array
    {
        if ( !function_exists('wc_get_orders') ) {
            return [];
        }

        $orders = wc_get_orders([
            'type'         => 'shop_order',
            'limit'        => -1,
            'orderby'      => 'date',
            'order'        => 'ASC',
            'status'       => [ 'wc-processing' ],
            // Bank transfers may be paid weeks after the order was created.
            'date_created' => '>' . ( time() - 60 * DAY_IN_SECONDS ),
            'meta_query'   => [
                [ 'key' => Flash_Services_Order::META_SENT, 'compare' => 'NOT EXISTS' ],
            ],
        ]);

        return array_values(array_filter(
            is_array($orders) ? $orders : [],
            static function ( $order ) use ( $min_age ) {
                // Checked again here: the legacy order storage may ignore meta_query.
                if ( !$order instanceof WC_Order || '' !== (string)$order->get_meta(Flash_Services_Order::META_SENT, true) ) {
                    return false;
                }

                if ( !self::needs_warehouse($order) || '' !== Flash_Services_B2B::get_hold_reason($order) ) {
                    return false;
                }

                $age = time() - self::get_ready_time($order);

                // Automatic sending happens only once, see Flash_Services_Order::was_sent().
                return $age >= $min_age && $age <= self::MAX_AGE && !Flash_Services_Order::was_sent($order);
            }
        ));
    }

    public static function get_overdue_orders (): array
    {
        return self::get_unsent_orders(self::ALERT_AFTER);
    }

    /**
     * False for orders with virtual products only (e.g. gift vouchers) – nothing to pack.
     */
    private static function needs_warehouse ( WC_Order $order ): bool
    {
        foreach ( $order->get_items() as $item ) {
            $product = $item instanceof WC_Order_Item_Product ? $item->get_product() : null;

            if ( !$product || $product->needs_shipping() ) {
                return true;
            }
        }

        return false;
    }

    private static function get_ready_time ( WC_Order $order ): int
    {
        $created = $order->get_date_created();
        $paid    = $order->get_date_paid();

        return max($created ? $created->getTimestamp() : 0, $paid ? $paid->getTimestamp() : 0);
    }

    private function send_unsent_orders (): void
    {
        $started = microtime(true);
        $sender  = null;

        foreach ( self::get_unsent_orders(self::GRACE) as $order ) {
            if ( (int)$order->get_meta(self::META_NEXT, true) > time() ) {
                continue;
            }

            if ( microtime(true) - $started > self::SEND_BUDGET ) {
                break;
            }

            $sender = $sender ?: new Flash_Services_Order(false);
            $result = $sender->send_data_api($order->get_id());
            $order  = wc_get_order($order->get_id());

            if ( 'Success' === ( $result['result'] ?? '' ) ) {
                $order->delete_meta_data(self::META_NEXT);
                $order->save_meta_data();
                self::log('warning', 'Order sent by the guard: the background queue did not send it.', [ 'order_id' => $order->get_id() ]);

                continue;
            }

            // WMS offline: try at every check. Wrong data: try every hour, somebody may have fixed it.
            $wait = !empty($result['temporary']) ? 0 : HOUR_IN_SECONDS;

            $order->update_meta_data(self::META_NEXT, time() + $wait);
            $order->update_meta_data(Flash_Services_Order::META_SEND_ERROR, (string)( $result['message'] ?? '' ));
            $order->save_meta_data();
        }
    }

    /**
     * E-mail about orders which still are not in the WMS. Sent when a new order gets stuck,
     * then every 6 hours until the problem is solved. An order deleted in the WMS is reported
     * only once: it is usually deliberate and it is never sent again automatically.
     */
    private function send_alert (): void
    {
        $lines = [];

        foreach ( self::get_overdue_orders() as $order ) {
            $reason = trim((string)$order->get_meta(Flash_Services_Order::META_SEND_ERROR, true));

            $lines[$order->get_id()] = sprintf(
                "Objednávka %1\$s – NENÍ ve skladu. Důvod: %2\$s\n%3\$s",
                $order->get_order_number(),
                '' !== $reason ? $reason : 'zatím neznámý',
                $order->get_edit_order_url()
            );
        }

        $has_unsent = !empty($lines);

        $carrier_orders = self::get_orders_on_hold(Flash_Services_B2B::HOLD_CARRIER, self::ALERT_AFTER);

        foreach ( $carrier_orders as $order ) {
            $lines[$order->get_id()] = sprintf(
                "Objednávka %1\$s – čeká na výběr dopravce. Vyberte ho v objednávce v rámečku Flash WMS a odešlete ji do skladu.\n%2\$s",
                $order->get_order_number(),
                $order->get_edit_order_url()
            );
        }

        foreach ( self::get_orders_on_hold(Flash_Services_B2B::HOLD_SPLIT, self::ALERT_AFTER) as $order ) {
            $lines[$order->get_id()] = sprintf(
                "Objednávka %1\$s – čeká na oddělení lihovin pro S & V STOCK. Po rozdělení se zbytek odešle do skladu sám (nebo po výběru dopravce).\n%2\$s",
                $order->get_order_number(),
                $order->get_edit_order_url()
            );
        }

        foreach ( self::get_missing_in_wms() as $order ) {
            $lines[$order->get_id()] = sprintf(
                "Objednávka %1\$s – už byla odeslaná, ale výdejka %2\$s ve WMS teď není. Automaticky se znovu nepošle; až ji budete chtít ve skladu, odešlete ji ručně.\n%3\$s",
                $order->get_order_number(),
                Flash_Services_Order_Sync::get_tracked_number($order, (string)get_option('flash_shipping_order_prefix', '')),
                $order->get_edit_order_url()
            );
        }

        if ( empty($lines) ) {
            delete_option(self::LAST_ALERT);

            return;
        }

        $last  = get_option(self::LAST_ALERT, []);
        $known = is_array($last) ? (array)( $last['ids'] ?? [] ) : [];
        $time  = is_array($last) ? (int)( $last['time'] ?? 0 ) : 0;

        if ( !array_diff(array_keys($lines), $known) && ( !$has_unsent || time() - $time < self::ALERT_AGAIN ) ) {
            return;
        }

        $to = trim((string)get_option('flash_shipping_alert_email', ''));
        $to = is_email($to) ? $to : (string)get_option('admin_email');

        update_option(self::LAST_ALERT, [ 'time' => time(), 'ids' => array_keys($lines) ], false);

        if ( '' === $to ) {
            return;
        }

        // Choosing the carrier is normal work on the wholesale shop, not a failure.
        $subject = count($carrier_orders) === count($lines)
            ? '[%1$s] Vyberte dopravce – čekající objednávky: %2$d'
            : '[%1$s] Pozor: %2$d objednávek není ve skladu';

        wp_mail(
            $to,
            sprintf($subject, wp_specialchars_decode(get_bloginfo('name'), ENT_QUOTES), count($lines)),
            implode("\n\n", $lines) . "\n\n"
                . ( $has_unsent ? 'Objednávky, které se nepodařilo odeslat, plugin dál zkouší odeslat sám. ' : '' )
                . 'Přehled: ' . admin_url('admin.php?page=flash-wms')
        );
    }

    /**
     * Wholesale orders which wait for a person (splitting off the spirits, choosing the carrier). Reported once.
     *
     * @return WC_Order[]
     */
    public static function get_orders_on_hold ( string $reason, int $min_age = 0 ): array
    {
        if ( !Flash_Services_B2B::is_wholesale_shop() ) {
            return [];
        }

        $orders = wc_get_orders([
            'type'         => 'shop_order',
            'limit'        => -1,
            'status'       => [ 'wc-processing' ],
            'date_created' => '>' . ( time() - 60 * DAY_IN_SECONDS ),
        ]);

        return array_values(array_filter(
            is_array($orders) ? $orders : [],
            static fn( $order ) => $order instanceof WC_Order
                && !Flash_Services_Order::was_sent($order)
                && self::needs_warehouse($order)
                && $reason === Flash_Services_B2B::get_hold_reason($order)
                && time() - self::get_ready_time($order) >= $min_age
        ));
    }

    /**
     * Orders in "Zpracovává se" that were sent, but the last status check did not find them in the WMS.
     *
     * @return WC_Order[]
     */
    public static function get_missing_in_wms (): array
    {
        $orders = wc_get_orders([
            'type'         => 'shop_order',
            'limit'        => -1,
            'status'       => [ 'wc-processing' ],
            'date_created' => '>' . ( time() - 60 * DAY_IN_SECONDS ),
            'meta_query'   => [
                [ 'key' => Flash_Services_Order_Sync::META_WMS_MISSING, 'compare' => 'EXISTS' ],
            ],
        ]);

        // Checked again here: the legacy order storage may ignore meta_query.
        return array_values(array_filter(
            is_array($orders) ? $orders : [],
            static fn( $order ) => $order instanceof WC_Order && '' !== (string)$order->get_meta(Flash_Services_Order_Sync::META_WMS_MISSING, true)
        ));
    }

    // ------------------------------------------------------------------
    // Background queue (Action Scheduler)
    // ------------------------------------------------------------------

    /**
     * One dead action blocks the whole queue until Action Scheduler cleans it up, which it only
     * does from WP-Cron. Uses its own cleaner, so the action ends as "failed" with a log entry.
     */
    private function release_stuck_actions (): void
    {
        if ( !class_exists('ActionScheduler_QueueCleaner') || !self::has_stuck_action() ) {
            return;
        }

        $cleaner = new ActionScheduler_QueueCleaner();
        $cleaner->reset_timeouts(self::STUCK_AFTER);
        $cleaner->mark_failures(self::STUCK_AFTER);

        self::log('warning', 'Stuck background action released.');
    }

    private static function has_stuck_action (): bool
    {
        return function_exists('as_get_scheduled_actions') && !empty(as_get_scheduled_actions(
            [
                'status'           => 'in-progress',
                'modified'         => gmdate('Y-m-d H:i:s', time() - self::STUCK_AFTER),
                'modified_compare' => '<=',
                'per_page'         => 1,
            ],
            'ids'
        ));
    }

    /**
     * True when due actions have been waiting for more than 30 minutes (queue blocked or no cron).
     */
    public static function is_queue_delayed ( int $seconds = 1800 ): bool
    {
        return function_exists('as_get_scheduled_actions') && !empty(as_get_scheduled_actions(
            [
                'status'       => 'pending',
                'date'         => gmdate('Y-m-d H:i:s', time() - $seconds),
                'date_compare' => '<=',
                'per_page'     => 1,
            ],
            'ids'
        ));
    }

    /**
     * Status check directly, when the queue has not run it for 30 minutes.
     */
    private function run_overdue_status_sync (): void
    {
        $last_run = get_option(Flash_Services_Sync_Scheduler::LAST_RUN, []);
        $last     = is_array($last_run) ? (int)( $last_run['time'] ?? 0 ) : 0;

        if ( Flash_Services_Sync_Scheduler::is_enabled() && time() - $last > 30 * MINUTE_IN_SECONDS ) {
            ( new Flash_Services_Sync_Scheduler() )->run_manual();
        }
    }

    /**
     * Lets Action Scheduler process one round when nobody else does.
     */
    private function run_overdue_queue (): void
    {
        if ( class_exists('ActionScheduler_QueueRunner') && self::is_queue_delayed(10 * MINUTE_IN_SECONDS) ) {
            ActionScheduler_QueueRunner::instance()->run('Flash WMS');
        }
    }

    private static function log ( string $level, string $message, array $context = [] ): void
    {
        if ( function_exists('wc_get_logger') ) {
            wc_get_logger()->log($level, $message, array_merge($context, [ 'source' => 'flash-services' ]));
        }
    }
}
