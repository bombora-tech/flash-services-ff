<?php
/**
 * Result notices after a WMS operation: green = done, yellow = nothing changed / needs a check,
 * red = failed. The notice takes the colour of its worst line.
 *
 * @package Flash_Services
 */

defined('ABSPATH') || exit;

class Flash_Services_Notice
{
    private const COLORS = [
        'ok'    => '#00a32a',
        'warn'  => '#996800',
        'error' => '#d63638',
    ];

    private const LABELS = [
        'ok'    => 'OK',
        'warn'  => 'Zkontrolovat',
        'error' => 'Chyba',
    ];

    /**
     * @param string[] $levels Level of each line (ok | warn | error).
     */
    public static function open ( string $title, array $levels ): void
    {
        $class = 'notice-success';

        if ( in_array('error', $levels, true) ) {
            $class = 'notice-error';
        } elseif ( in_array('warn', $levels, true) ) {
            $class = 'notice-warning';
        }

        $counts = array_count_values($levels);
        $parts  = [];

        foreach ( [ 'ok' => 'v pořádku', 'warn' => 'ke kontrole', 'error' => 's chybou' ] as $level => $label ) {
            if ( !empty($counts[$level]) ) {
                $parts[] = $counts[$level] . ' ' . $label;
            }
        }

        echo '<div class="notice ' . esc_attr($class) . ' is-dismissible fs-result-notice"><p><strong>' . esc_html($title) . '</strong>'
             . ( count($levels) > 1 ? ' <span class="fs-muted">(' . esc_html(implode(', ', $parts)) . ')</span>' : '' )
             . '</p><ul style="margin:0 0 8px 0">';
    }

    public static function line ( string $level, string $label, string $message ): void
    {
        $level = isset(self::COLORS[$level]) ? $level : 'error';
        $color = self::COLORS[$level];

        printf(
            '<li style="display:flex;gap:8px;align-items:baseline;margin:4px 0"><span style="flex:none;min-width:86px;text-align:center;padding:1px 8px;border-radius:10px;font-size:11px;font-weight:600;color:#fff;background:%1$s">%2$s</span><span><strong style="color:%1$s">%3$s</strong> – %4$s</span></li>',
            esc_attr($color),
            esc_html(self::LABELS[$level]),
            esc_html($label),
            esc_html($message)
        );
    }

    public static function close (): void
    {
        echo '</ul></div>';
    }
}
