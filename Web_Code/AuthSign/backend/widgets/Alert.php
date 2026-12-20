<?php

declare(strict_types=1);

namespace backend\widgets;

use backend\components\Ui;

/**
 * Flash messages as Bootstrap alerts. Plain markup (no Bootstrap JS, no inline
 * script), every message HTML-encoded. Only the dashboard's own kinds are shown:
 * ok (success) and err (danger).
 */
final class Alert
{
    private const KINDS = ['ok' => 'alert-success', 'err' => 'alert-danger'];

    /** @param array<string,string|string[]> $flashes as Session::getAllFlashes() returns them */
    public static function render(array $flashes): string
    {
        $out = '';
        foreach ($flashes as $type => $list) {
            if (!isset(self::KINDS[$type])) {
                continue;
            }
            foreach ((array) $list as $message) {
                $out .= '<div class="alert ' . self::KINDS[$type] . ' as-flash" role="' . ($type === 'err' ? 'alert' : 'status') . '">'
                    . Ui::icon($type === 'err' ? 'alert' : 'check') . '<span>' . Ui::e($message) . '</span>'
                    . '<button class="btn-close as-flash-x" type="button" data-dismiss hidden aria-label="' . Ui::e(Ui::t('Dismiss')) . '"></button>'
                    . "</div>\n";
            }
        }

        return $out;
    }
}
