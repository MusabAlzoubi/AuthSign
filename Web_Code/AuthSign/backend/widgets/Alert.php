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
                $out .= '<div class="alert ' . self::KINDS[$type] . '" role="' . ($type === 'err' ? 'alert' : 'status') . '">' . Ui::e($message) . "</div>\n";
            }
        }

        return $out;
    }
}
