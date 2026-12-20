<?php

declare(strict_types=1);

namespace backend\components;

/**
 * Small server-rendered SVG charts for the dashboard: no library, no script, no inline
 * style (the CSP forbids it; SVG presentation attributes and CSS classes only).
 *
 * Accessibility: every chart has a text summary (role="img" + aria-label) and a data
 * table behind a <details> toggle; series are named in a legend, never by colour alone.
 * RTL: the time axis runs in the reading direction (newest day at the reading end) and
 * horizontal bars grow from the start edge.
 */
final class Charts
{
    /**
     * Grouped bars per day (or per hour when 'day' is "Y-m-d H:00"): tokens issued vs denied.
     *
     * @param array<int,array{day:string,issued:int,denied:int}> $days oldest first
     */
    public static function daily(array $days, bool $rtl, string $id): string
    {
        $w = 720;
        $h = 230;
        $padS = 44; // axis labels side
        $padE = 10;
        $padT = 12;
        $padB = 34;
        $n = max(1, count($days));
        $hourly = $days !== [] && strlen((string) $days[0]['day']) > 10;
        $step = $n <= 14 ? 2 : (int) ceil($n / 8);
        $max = 0;
        $tIssued = 0;
        $tDenied = 0;
        foreach ($days as $d) {
            $max = max($max, $d['issued'], $d['denied']);
            $tIssued += $d['issued'];
            $tDenied += $d['denied'];
        }
        $top = self::niceMax($max);
        $plotW = $w - $padS - $padE;
        $plotH = $h - $padT - $padB;
        $slot = $plotW / $n;
        $barW = max(3.0, min(18.0, ($slot - 8) / 2));
        $x0 = $rtl ? $padE : $padS; // left edge of the plot

        $svg = [];
        // Grid + y labels (recessive).
        for ($i = 0; $i <= 4; $i++) {
            $v = (int) round($top * $i / 4);
            $y = $padT + $plotH - $plotH * $i / 4;
            $svg[] = sprintf('<line class="grid%s" x1="%.1f" x2="%.1f" y1="%.1f" y2="%.1f"/>', $i === 0 ? ' base' : '', $x0, $x0 + $plotW, $y, $y);
            $lx = $rtl ? $w - $padS + 6 : $padS - 6;
            $svg[] = sprintf('<text class="ax" x="%.1f" y="%.1f" text-anchor="%s">%s</text>', $lx, $y + 4, $rtl ? 'start' : 'end', Ui::e(self::short($v)));
        }
        foreach (array_values($days) as $i => $d) {
            $pos = $rtl ? $n - 1 - $i : $i;
            $cx = $x0 + $slot * ($pos + 0.5);
            $first = $rtl ? 'denied' : 'issued';
            $pair = [$first, $first === 'issued' ? 'denied' : 'issued'];
            foreach ($pair as $k => $series) {
                $val = (int) $d[$series];
                $bh = $top > 0 ? $plotH * $val / $top : 0;
                $bx = $cx - $barW - 1 + $k * ($barW + 2); // 2px gap between the pair
                $label = Ui::t($series === 'issued' ? 'Issued' : 'Denied') . ': ' . number_format($val) . ' · ' . $d['day'];
                $svg[] = '<g class="mk"><title>' . Ui::e($label) . '</title>'
                    . sprintf('<rect class="hit" x="%.1f" y="%.1f" width="%.1f" height="%.1f"/>', $bx - 1, $padT, $barW + 2, $plotH)
                    . ($val > 0 ? '<path class="c-' . $series . '" d="' . self::bar($bx, $padT + $plotH, $barW, $bh) . '"/>' : '')
                    . '</g>';
            }
            if (($n - 1 - $i) % $step === 0) { // every $step-th bucket, always the latest
                $svg[] = sprintf('<text class="ax" x="%.1f" y="%.1f" text-anchor="middle">%s</text>', $cx, $h - $padB + 18, Ui::e($hourly ? substr($d['day'], 11, 5) : substr($d['day'], 5)));
            }
        }
        $summary = $hourly
            ? Ui::t('Tokens issued vs denied per hour, last {n} hours: {i} issued, {d} denied.', ['n' => count($days), 'i' => number_format($tIssued), 'd' => number_format($tDenied)])
            : Ui::t('Tokens issued vs denied per day, last {n} days: {i} issued, {d} denied.', ['n' => count($days), 'i' => number_format($tIssued), 'd' => number_format($tDenied)]);

        $rows = '';
        foreach (array_reverse($days) as $d) {
            $rows .= '<tr><td dir="ltr">' . Ui::e($d['day']) . '</td><td>' . number_format($d['issued']) . '</td><td>' . number_format($d['denied']) . '</td></tr>';
        }

        return '<figure class="chart">'
            . '<div class="legend"><span class="key k-issued"></span>' . Ui::e(Ui::t('Issued')) . ' <span class="key k-denied"></span>' . Ui::e(Ui::t('Denied')) . '</div>'
            . '<svg id="' . Ui::e($id) . '" class="viz" viewBox="0 0 ' . $w . ' ' . $h . '" role="img" aria-label="' . Ui::e($summary) . '" preserveAspectRatio="xMidYMid meet">'
            . implode('', $svg) . '</svg>'
            . '<details class="tbl"><summary>' . Ui::e(Ui::t('Show as table')) . '</summary><table class="mini"><thead><tr><th>' . Ui::e(Ui::t($hourly ? 'Hour (UTC)' : 'Day (UTC)')) . '</th><th>' . Ui::e(Ui::t('Issued')) . '</th><th>' . Ui::e(Ui::t('Denied')) . '</th></tr></thead><tbody>' . $rows . '</tbody></table></details>'
            . '</figure>';
    }

    /**
     * A ranked list with one horizontal bar per row (single series, so no legend).
     *
     * @param array<int,array{label:string,n:int,href?:string}> $rows
     */
    public static function ranked(array $rows, bool $rtl, string $series, string $labelHeader, string $empty): string
    {
        if ($rows === []) {
            return '<p class="muted small">' . Ui::e($empty) . '</p>';
        }
        $max = max(1, max(array_column($rows, 'n')));
        $out = '<ul class="ranked">';
        foreach ($rows as $r) {
            $pct = max(1.0, 100 * $r['n'] / $max);
            $x = $rtl ? 100 - $pct : 0;
            $label = $r['label'] === '' ? '—' : $r['label'];
            $name = isset($r['href']) ? '<a href="' . Ui::e($r['href']) . '"><code>' . Ui::e($label) . '</code></a>' : '<code>' . Ui::e($label) . '</code>';
            $out .= '<li><span class="rk-name">' . $name . '</span>'
                . '<svg class="rk-bar" viewBox="0 0 100 10" preserveAspectRatio="none" aria-hidden="true" focusable="false">'
                . sprintf('<rect class="c-%s" x="%.2f" y="0" width="%.2f" height="10" rx="1"/>', Ui::e($series), $x, $pct)
                . '</svg><span class="rk-n">' . number_format($r['n']) . '</span></li>';
        }
        $out .= '</ul>';
        $table = '<details class="tbl"><summary>' . Ui::e(Ui::t('Show as table')) . '</summary><table class="mini"><thead><tr><th>' . Ui::e($labelHeader) . '</th><th>' . Ui::e(Ui::t('Count')) . '</th></tr></thead><tbody>';
        foreach ($rows as $r) {
            $table .= '<tr><td><code>' . Ui::e($r['label']) . '</code></td><td>' . number_format($r['n']) . '</td></tr>';
        }

        return $out . $table . '</tbody></table></details>';
    }

    /** A bar with rounded top corners (4px), anchored to the baseline. */
    private static function bar(float $x, float $base, float $w, float $h): string
    {
        $h = max(1.0, $h);
        $r = min(4.0, $w / 2, $h);
        $top = $base - $h;

        return sprintf(
            'M%.1f %.1fV%.1fQ%.1f %.1f %.1f %.1fH%.1fQ%.1f %.1f %.1f %.1fV%.1fZ',
            $x, $base, $top + $r, $x, $top, $x + $r, $top, $x + $w - $r, $x + $w, $top, $x + $w, $top + $r, $base
        );
    }

    private static function niceMax(int $max): int
    {
        if ($max <= 4) {
            return 4;
        }
        $mag = 10 ** (int) floor(log10($max));
        foreach ([1, 2, 2.5, 5, 10] as $m) {
            $cand = (int) ceil($m * $mag);
            if ($cand >= $max && $cand % 4 === 0) {
                return $cand;
            }
        }

        return (int) (ceil($max / 4) * 4);
    }

    private static function short(int $v): string
    {
        if ($v >= 1000000) {
            return rtrim(rtrim(number_format($v / 1000000, 1), '0'), '.') . 'M';
        }
        if ($v >= 10000) {
            return rtrim(rtrim(number_format($v / 1000, 1), '0'), '.') . 'k';
        }

        return (string) $v;
    }
}
