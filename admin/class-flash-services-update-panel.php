<?php

/**
 * "Aktualizace" section in WooCommerce > Settings > Flash Shipping.
 *
 * Shows the installed and the newest GitHub version, lets the administrator check
 * for a new version right away and start the standard WordPress plugin update.
 * Nothing is updated without the administrator clicking "Aktualizovat".
 *
 * @package    Flash_Services
 * @subpackage Flash_Services/admin
 */

class Flash_Services_Update_Panel
{
    private const CHECK_ACTION     = 'flash_services_check_updates';
    private const ERROR_TRANSIENT  = 'flash_services_update_check_errors';
    private const RELEASES_URL     = 'https://github.com/bombora-tech/flash-services-ff/releases';

    /**
     * Renders the custom settings field "flash_services_update_status".
     */
    public function render_field ( $value ): void
    {
        // The section has no options to save.
        $GLOBALS['hide_save_button'] = true;

        $checker = function_exists('flash_services_get_update_checker') ? flash_services_get_update_checker() : null;
        $title   = isset($value['title']) ? (string)$value['title'] : (string)( $value['name'] ?? '' );

        echo '<tr valign="top"><th scope="row" class="titledesc">' . esc_html($title) . '</th><td class="forminp">';

        $this->render_check_result_notice();

        if ( !$checker ) {
            echo '<p>' . esc_html__('Kontrola aktualizací není k dispozici (chybí knihovna lib/plugin-update-checker).', 'flash-services') . '</p>';
            echo '</td></tr>';

            return;
        }

        $installed   = defined('FLASH_SERVICES_VERSION') ? FLASH_SERVICES_VERSION : '';
        $update      = $checker->getUpdate();
        $last_check  = (int)$checker->getUpdateState()->getLastCheck();
        $plugin_file = plugin_basename(FLASH_SERVICES_FILE);
        $latest      = $update ? (string)$update->version : $installed;

        echo '<table class="widefat striped" style="max-width:640px"><tbody>';
        $this->render_row(__('Nainstalovaná verze', 'flash-services'), esc_html($installed));
        $this->render_row(
            __('Nejnovější verze na GitHubu', 'flash-services'),
            $update
                ? '<strong style="color:#b32d2e">' . esc_html($latest) . '</strong> – ' . esc_html__('je k dispozici aktualizace', 'flash-services')
                : esc_html($latest) . ' – ' . esc_html__('máte aktuální verzi', 'flash-services')
        );
        $this->render_row(
            __('Poslední kontrola', 'flash-services'),
            $last_check ? esc_html(wp_date('j. n. Y H:i', $last_check)) : esc_html__('zatím neproběhla', 'flash-services')
        );
        $this->render_row(__('Složka pluginu', 'flash-services'), '<code>' . esc_html(dirname($plugin_file)) . '</code>');
        $this->render_row(
            __('Zdroj', 'flash-services'),
            '<a href="' . esc_url(self::RELEASES_URL) . '" target="_blank" rel="noopener noreferrer">' . esc_html__('GitHub – přehled verzí a změn', 'flash-services') . '</a>'
        );
        echo '</tbody></table>';

        echo '<p style="margin-top:12px">';
        printf(
            '<a class="button" href="%s">%s</a> ',
            esc_url(wp_nonce_url(admin_url('admin-post.php?action=' . self::CHECK_ACTION), self::CHECK_ACTION)),
            esc_html__('Zkontrolovat aktualizace', 'flash-services')
        );

        if ( $update ) {
            if ( defined('DISALLOW_FILE_MODS') && DISALLOW_FILE_MODS ) {
                echo '<span class="description">' . esc_html__('Aktualizace jsou na tomto webu zakázané (DISALLOW_FILE_MODS).', 'flash-services') . '</span>';
            } elseif ( current_user_can('update_plugins') ) {
                printf(
                    '<a class="button button-primary" href="%s">%s</a>',
                    esc_url(wp_nonce_url(
                        self_admin_url('update.php?action=upgrade-plugin&plugin=' . rawurlencode($plugin_file)),
                        'upgrade-plugin_' . $plugin_file
                    )),
                    /* translators: %s: version number */
                    esc_html(sprintf(__('Aktualizovat na %s', 'flash-services'), $latest))
                );
            } else {
                echo '<span class="description">' . esc_html__('Pro aktualizaci je potřeba oprávnění „update_plugins“.', 'flash-services') . '</span>';
            }
        }

        echo '</p>';
        echo '<p class="description">' . esc_html__(
            'WordPress kontroluje nové verze automaticky zhruba každých 12 hodin. Aktualizace se nikdy neinstaluje sama – vždy ji spustíte tlačítkem.',
            'flash-services'
        ) . '</p>';
        echo '</td></tr>';
    }

    /**
     * Forces an update check and returns to the settings section.
     */
    public function handle_check (): void
    {
        if ( !current_user_can('update_plugins') && !current_user_can('manage_woocommerce') ) {
            wp_die(esc_html__('Nemáte oprávnění.', 'flash-services'), 403);
        }

        check_admin_referer(self::CHECK_ACTION);

        $checker = function_exists('flash_services_get_update_checker') ? flash_services_get_update_checker() : null;
        $result  = 'error';

        if ( $checker ) {
            $update = $checker->checkForUpdates();
            $result = $update ? 'update_available' : 'no_update';

            if ( !$update ) {
                $messages = $this->get_critical_error_messages($checker->getLastRequestApiErrors());

                if ( $messages ) {
                    $result = 'error';
                    set_transient(self::ERROR_TRANSIENT, $messages, MINUTE_IN_SECONDS);
                }
            }
        }

        wp_safe_redirect(add_query_arg(
            [
                'page'                => 'wc-settings',
                'tab'                 => 'flash_shipping',
                'section'             => 'updates',
                'flash_update_result' => $result,
            ],
            admin_url('admin.php')
        ));
        exit;
    }

    private function render_check_result_notice (): void
    {
        $result = isset($_GET['flash_update_result']) ? sanitize_key(wp_unslash($_GET['flash_update_result'])) : '';

        if ( '' === $result ) {
            return;
        }

        if ( 'update_available' === $result ) {
            echo '<div class="notice notice-warning inline"><p>' . esc_html__('Je k dispozici nová verze.', 'flash-services') . '</p></div>';
        } elseif ( 'no_update' === $result ) {
            echo '<div class="notice notice-success inline"><p>' . esc_html__('Máte nejnovější verzi.', 'flash-services') . '</p></div>';
        } else {
            $messages = get_transient(self::ERROR_TRANSIENT);
            delete_transient(self::ERROR_TRANSIENT);

            echo '<div class="notice notice-error inline"><p>' . esc_html__('Kontrola aktualizací se nezdařila.', 'flash-services') . '</p>';

            if ( is_array($messages) ) {
                echo '<ul style="list-style:disc;margin-left:20px">';

                foreach ( $messages as $message ) {
                    echo '<li>' . esc_html($message) . '</li>';
                }

                echo '</ul>';
            }

            echo '</div>';
        }
    }

    /**
     * Keeps only errors that block updates (a missing readme on GitHub is harmless).
     */
    private function get_critical_error_messages ( $errors ): array
    {
        $messages = [];

        if ( !is_array($errors) ) {
            return $messages;
        }

        foreach ( $errors as $item ) {
            $error = $item['error'] ?? null;

            if ( !$error instanceof WP_Error ) {
                continue;
            }

            $message = sanitize_text_field($error->get_error_message());

            // A missing readme / changelog on GitHub (404) is harmless; other HTTP errors explain the failure.
            if ( 'puc-github-http-error' === $error->get_error_code() && false !== strpos($message, 'status code: 404') ) {
                continue;
            }

            if ( false !== strpos($message, 'status code: 403') || false !== strpos($message, 'status code: 429') ) {
                $message .= ' ' . __('GitHub pravděpodobně omezil počet dotazů z IP adresy serveru. Pomůže token FLASH_SERVICES_GITHUB_TOKEN ve wp-config.php (viz README), nebo počkejte zhruba hodinu.', 'flash-services');
            }

            $messages[] = substr($message, 0, 500);
        }

        return array_values(array_unique($messages));
    }

    private function render_row ( string $label, string $html_value ): void
    {
        echo '<tr><td style="width:40%">' . esc_html($label) . '</td><td>' . $html_value . '</td></tr>'; // Values are escaped by callers.
    }
}
