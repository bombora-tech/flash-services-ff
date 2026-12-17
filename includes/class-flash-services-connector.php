<?php

/**
 * Fired during plugin connector
 *
 * @link       https://nive.sk
 * @since      1.0.0
 *
 * @package    Flash_Services
 * @subpackage Flash_Services/includes
 */

class Flash_Services_Connector
{

    /**
     * @var string
     */
    protected $prefix = '';
    /**
     * @var string
     */

    private $api_url = '';
    private $api_token = '';
    private $api_secret = '';
    private $error_status = '';
    private $settings_loaded = false;

    /**
     * HTTP status of the last request (0 = no response: connection error / timeout).
     *
     * @var int
     */
    private $last_status_code = 0;

    /**
     * Constructor
     */

    public function __construct ()
    {
        $this->prefix = $this->get_prefix_order();
    }

    public function get_prefix_order (): string
    {
        $prefix = get_option('flash_shipping_order_prefix');

        if ( ! $prefix ) {
            return '';
        }

        return $prefix;
    }

    /**
     * Get loaded settings
     *
     * @return void
     */

    public function getLoadedSettings (): void
    {
        $this->api_token  = get_option('flash_shipping_api_token', '');
        $this->api_secret = get_option('flash_shipping_api_secret', '');
        $this->settings_loaded = true;

        if ( ! $this->api_token || ! $this->api_secret ) {
            $this->error_status = 'Není nastaven API Token nebo API Secret.';
        } else {
            $this->error_status = '';
        }

        $dev_mode = get_option('flash_shipping_dev_mode', 'no');

        if ( $dev_mode === 'yes' ) {
            $this->api_url = 'https://www.demo.stockisimo.cz/api/v3/';
        } else {
            $this->api_url = 'https://www.vontom.stockisimo.cz/api/v3/';
        }
    }

    /**
     * Get response from API server
     *
     * @param  int    $page
     * @param  array  $params
     *
     * @return mixed
     */

    public function get_response ( $path, $params = [] )
    {
        return $this->request( 'POST', $path, $params );
    }

    public function get_response_get ( $path, $params = [] )
    {
        return $this->request( 'GET', $path, $params );
    }

    public function get_response_path ( $path )
    {
        return $this->request( 'GET', $path, [], false );
    }

    /**
     * Get error status
     *
     * @return string
     */
    public function get_error_status (): string
    {
        return $this->error_status;
    }

    /**
     * HTTP status of the last request; 0 when the WMS did not answer at all.
     */
    public function get_last_status_code (): int
    {
        return $this->last_status_code;
    }

    /**
     * True when the last failure is temporary (WMS offline, restarting, overloaded) and worth retrying.
     */
    public function is_last_error_temporary (): bool
    {
        $code = $this->last_status_code;

        return 0 === $code || 408 === $code || 429 === $code || $code >= 500;
    }

    private function request ( $method, $path, $params = [], $send_json_header = true )
    {
        $this->error_status     = '';
        $this->last_status_code = 0;

        if ( !$this->settings_loaded ) {
            $this->getLoadedSettings();
        }

        $method  = strtoupper($method);
        $api_url = $this->api_url . $path;
        $headers = [
            'X-ApiToken'  => $this->api_token,
            'X-ApiSecret' => $this->api_secret,
        ];
        $log_context = $this->get_request_log_context($method, $path, $params);

        if ( !$this->api_token || !$this->api_secret ) {
            $this->error_status = 'Není nastaven API Token nebo API Secret.';
            $this->log(
                'warning',
                'Flash WMS API request is missing token or secret.',
                $log_context
            );

            return false;
        }

        if ( $send_json_header ) {
            $headers['Content-Type'] = 'application/json';
        }

        $args = [
            'method'              => $method,
            'timeout'             => 20,
            'redirection'         => 3,
            'limit_response_size' => 2 * 1024 * 1024,
            'headers'             => $headers,
            'sslverify'           => true,
        ];

        if ( 'GET' === $method ) {
            if ( ! empty( $params ) ) {
                $api_url = add_query_arg( $params, $api_url );
            }
        } else {
            $args['body'] = wp_json_encode( $params );
        }

        $response = wp_safe_remote_request( $api_url, $args );

        if ( is_wp_error( $response ) ) {
            $this->error_status = 'WMS neodpovídá (chyba spojení): ' . $response->get_error_message();
            $this->log(
                'error',
                'Flash WMS API connection error.',
                array_merge(
                    $log_context,
                    [
                        'error_message' => $response->get_error_message(),
                    ]
                )
            );

            return false;
        }

        $status_code            = (int) wp_remote_retrieve_response_code( $response );
        $this->last_status_code = $status_code;
        $raw_body               = wp_remote_retrieve_body( $response );
        $decoded                = json_decode( $raw_body, true );

        if ( $status_code < 200 || $status_code >= 300 ) {
            $response_message   = $this->get_response_error_message($decoded);
            $this->error_status = 'WMS vrátil chybu HTTP ' . $status_code;

            if ( '' !== $response_message ) {
                $this->error_status .= ': ' . $response_message;
            }

            $this->log(
                'error',
                'Flash WMS API HTTP error.',
                array_merge(
                    $log_context,
                    [
                        'status_code'   => $status_code,
                        'wms_message'   => $response_message,
                        'response_size' => strlen((string)$raw_body),
                    ]
                )
            );

            return false;
        }

        if ( '' !== trim((string)$raw_body) && null === $decoded && JSON_ERROR_NONE !== json_last_error() ) {
            $this->error_status = 'WMS vrátil neplatnou odpověď: ' . json_last_error_msg();
            $this->log(
                'error',
                'Flash WMS API returned invalid JSON.',
                array_merge(
                    $log_context,
                    [
                        'status_code' => $status_code,
                        'json_error'  => json_last_error_msg(),
                        'response_size' => strlen((string)$raw_body),
                    ]
                )
            );

            return false;
        }

        if ( apply_filters('flash_services_log_successful_requests', false, $method, $path, $params) ) {
            $this->log(
                'info',
                'Flash WMS API request successful.',
                array_merge(
                    $log_context,
                    [
                        'status_code' => $status_code,
                    ]
                )
            );
        }

        return $decoded;
    }

    protected function log ( $level, $message, array $context = [] ): void
    {
        $context['source'] = 'flash-services';

        if ( function_exists('wc_get_logger') ) {
            wc_get_logger()->log($level, $message, $context);

            return;
        }

        if ( defined('WP_DEBUG') && WP_DEBUG ) {
            error_log('[flash-services] ' . $message . ' ' . wp_json_encode($context));
        }
    }

    private function get_request_log_context ( $method, $path, $params ): array
    {
        $context = [
            'method' => (string)$method,
            'path'   => (string)$path,
        ];

        if ( !is_array($params) ) {
            return $context;
        }

        if ( isset($params['number']) ) {
            $context['order_number'] = (string)$params['number'];
        }

        if ( isset($params['code']) ) {
            $context['item_code'] = (string)$params['code'];
        }

        $context['param_keys'] = implode(',', array_keys($params));

        return $context;
    }

    /**
     * Extracts a short technical error message for an authorized admin response.
     */
    private function get_response_error_message ( $decoded ): string
    {
        if ( !is_array($decoded) ) {
            return '';
        }

        // Stockisimo returns {"result":"Error","msg":"..."}; other keys are kept for safety.
        foreach ( [ 'msg', 'message', 'error', 'detail', 'errors' ] as $key ) {
            if ( !isset($decoded[$key]) ) {
                continue;
            }

            $value = $decoded[$key];

            if ( is_array($value) ) {
                $value = wp_json_encode($value, JSON_UNESCAPED_UNICODE);
            }

            if ( is_scalar($value) && '' !== trim((string)$value) ) {
                return substr(sanitize_text_field((string)$value), 0, 300);
            }
        }

        // Validation errors may come as {"field": ["message"]}.
        $parts = [];

        foreach ( $decoded as $field => $value ) {
            if ( 'result' === $field ) {
                continue;
            }

            if ( is_array($value) ) {
                $value = implode(' ', array_filter($value, 'is_scalar'));
            }

            if ( is_scalar($value) && '' !== trim((string)$value) ) {
                $parts[] = $field . ': ' . $value;
            }
        }

        return substr(sanitize_text_field(implode('; ', $parts)), 0, 300);
    }

}
