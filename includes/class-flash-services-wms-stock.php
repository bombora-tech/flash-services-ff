<?php

/**
 * Stock levels from the Flash WMS (GET item/stock/), shared by the stock comparison page
 * and by order export (splitting bundles that are out of stock).
 *
 * @package    Flash_Services
 * @subpackage Flash_Services/includes
 */

class Flash_Services_Wms_Stock
{
    private const CACHE_TRANSIENT = 'flash_services_wms_stock_cache';
    private const CACHE_LIFETIME  = 10 * MINUTE_IN_SECONDS;
    private const PAGE_SIZE       = 100;
    private const MAX_PAGES       = 500;

    /**
     * Returns ['stock' => [code => [amount, available_amount, reserved_amount]], 'fetched_at' => int]
     * or ['error' => string]. Cached data older than $max_age seconds is reloaded.
     */
    public static function get_stock ( int $max_age = self::CACHE_LIFETIME ): array
    {
        $cached = get_transient(self::CACHE_TRANSIENT);

        if ( is_array($cached) && isset($cached['stock'], $cached['fetched_at'])
             && ( time() - (int)$cached['fetched_at'] ) <= $max_age ) {
            return $cached;
        }

        $connector = new Flash_Services_Connector();
        $stock     = [];

        for ( $page = 1; $page <= self::MAX_PAGES; $page++ ) {
            $response = $connector->get_response_get(
                'item/stock/',
                [
                    'page'      => $page,
                    'page_size' => self::PAGE_SIZE,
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

            self::parse_stock_results($results, $stock);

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

    public static function clear_cache (): void
    {
        delete_transient(self::CACHE_TRANSIENT);
    }

    /**
     * Accepts the documented shapes: [{"CODE": {...}}], {"CODE": {...}} and [{"code": "CODE", ...}].
     */
    public static function parse_stock_results ( array $results, array &$stock ): void
    {
        foreach ( $results as $key => $row ) {
            if ( !is_array($row) ) {
                continue;
            }

            if ( isset($row['code']) && is_scalar($row['code']) && self::looks_like_stock_row($row) ) {
                self::add_stock_row($stock, (string)$row['code'], $row);
                continue;
            }

            if ( is_string($key) && self::looks_like_stock_row($row) ) {
                self::add_stock_row($stock, $key, $row);
                continue;
            }

            foreach ( $row as $code => $values ) {
                if ( is_array($values) && self::looks_like_stock_row($values) ) {
                    self::add_stock_row($stock, (string)$code, $values);
                }
            }
        }
    }

    private static function looks_like_stock_row ( array $row ): bool
    {
        return isset($row['available_amount']) || isset($row['amount']);
    }

    private static function add_stock_row ( array &$stock, string $code, array $row ): void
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
            $value = round($stock[$code][$field] + (float)( $row[$field] ?? 0 ), 3);
            $stock[$code][$field] = floor($value) === $value ? (int)$value : $value;
        }
    }
}
