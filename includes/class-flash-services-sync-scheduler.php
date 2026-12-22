<?php

/**
 * Runs the WMS → WooCommerce order status synchronization automatically
 * via Action Scheduler (part of WooCommerce), independent of external calls.
 *
 * @package    Flash_Services
 * @subpackage Flash_Services/includes
 */

class Flash_Services_Sync_Scheduler
{
    public const HOOK          = 'flash_services_sync_orders';
    public const CONTINUE_HOOK = 'flash_services_sync_orders_continue';
    public const MANUAL_HOOK   = 'flash_services_sync_orders_now';
    public const GROUP         = 'flash-services';
    public const LOCK          = 'flash_services_order_sync_lock';
    public const LAST_RUN      = 'flash_services_last_auto_sync';

    private const INTERVAL    = 15 * MINUTE_IN_SECONDS;
    /** Small batches, so the time budget is checked often even when the WMS answers slowly. */
    private const BATCH_SIZE  = 5;
    private const LOCK_TIME   = 4 * MINUTE_IN_SECONDS;
    private const TIME_BUDGET = 45;

    /**
     * Schedules or unschedules the recurring action according to the setting.
     */
    public function maybe_schedule (): void
    {
        if ( !function_exists('as_has_scheduled_action') || !function_exists('as_schedule_recurring_action') ) {
            return;
        }

        $enabled   = self::is_enabled();
        $scheduled = as_has_scheduled_action(self::HOOK, [], self::GROUP);

        if ( $enabled && !$scheduled ) {
            as_schedule_recurring_action(time() + MINUTE_IN_SECONDS, self::INTERVAL, self::HOOK, [], self::GROUP);
        } elseif ( !$enabled && $scheduled ) {
            as_unschedule_all_actions(self::HOOK, [], self::GROUP);
        }
    }

    public static function is_enabled (): bool
    {
        return 'yes' === get_option('flash_shipping_auto_sync', 'yes');
    }

    /**
     * Recurring entry point: starts a new synchronization run.
     */
    public function run (): void
    {
        if ( !self::is_enabled() ) {
            return;
        }

        // A previous run is still being finished – let it complete first.
        if ( function_exists('as_has_scheduled_action') && as_has_scheduled_action(self::CONTINUE_HOOK, null, self::GROUP) ) {
            return;
        }

        $this->run_pages('', 1);
    }

    /**
     * One-off run started by the "Zkontrolovat teď" button or by the guard; ignores the on/off setting.
     *
     * @return bool False when another run is in progress.
     */
    public function run_manual (): bool
    {
        return $this->run_pages('', 1);
    }

    /**
     * Continues a run that did not fit into one time budget.
     */
    public function run_continue ( $run_id = '', $page = 1 ): void
    {
        $this->run_pages(sanitize_key((string)$run_id), max(1, (int)$page));
    }

    private function run_pages ( string $run_id, int $page ): bool
    {
        if ( get_transient(self::LOCK) ) {
            return false;
        }

        set_transient(self::LOCK, 1, self::LOCK_TIME);

        $started   = microtime(true);
        $processed = 0;
        $failed    = 0;
        $errors    = [];
        $continue  = false;
        $previous  = get_option(self::LAST_RUN, []);

        // Later parts of a long run add to the totals of the first part.
        if ( $page > 1 && is_array($previous) && empty($previous['finished']) ) {
            $processed = (int)( $previous['processed'] ?? 0 );
            $failed    = (int)( $previous['failed'] ?? 0 );
            $errors    = (array)( $previous['errors'] ?? [] );
        }

        try {
            if ( !class_exists('Flash_Services_Order_Sync') ) {
                require_once plugin_dir_path(__FILE__) . 'class-flash-services-order-sync.php';
            }

            $sync = new Flash_Services_Order_Sync();

            while ( true ) {
                $result     = $sync->sync_batch(self::BATCH_SIZE, $page, $run_id);
                $processed += count($result['processed'] ?? []);
                $failed    += count($result['failed'] ?? []);
                $errors     = array_merge($errors, $result['failed'] ?? []);

                // The WMS does not answer at all: stop, the next run tries again.
                if ( !empty($result['failed']) && empty($result['processed']) && 0 === $sync->get_last_status_code() ) {
                    break;
                }

                if ( !empty($result['error']) || empty($result['has_more']) ) {
                    break;
                }

                $run_id = (string)$result['run_id'];
                $page++;

                if ( ( microtime(true) - $started ) >= self::TIME_BUDGET ) {
                    $continue = true;
                    break;
                }
            }
        } finally {
            delete_transient(self::LOCK);
        }

        if ( $continue && function_exists('as_enqueue_async_action') ) {
            as_enqueue_async_action(self::CONTINUE_HOOK, [ $run_id, $page ], self::GROUP);
        }

        update_option(
            self::LAST_RUN,
            [
                'time'      => time(),
                'processed' => $processed,
                'failed'    => $failed,
                'errors'    => array_slice($errors, 0, 50),
                'finished'  => !$continue,
            ],
            false
        );

        return true;
    }
}
