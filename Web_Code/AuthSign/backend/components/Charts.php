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
        $h = 240;
        $padS = 44; // axis labels side
        $padE = 10;
        $padT = 14;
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
        $lIssued = Ui::t('Issued');
        $lDenied = Ui::t('Denied');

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
            $title = Ui::e($lIssued . ': ' . number_format($d['issued']) . ' · ' . $lDenied . ': ' . number_format($d['denied']) . ' · ' . $d['day']);
            // One hit area per bucket (the whole slot, bigger than the bars); the tooltip lists both series.
            $g = '<g class="mk" data-tip="' . Ui::e($d['day'] . ($hourly ? ' UTC' : '')) . '" data-issued="' . (int) $d['issued'] . '" data-denied="' . (int) $d['denied'] . '"><title>' . $title . '</title>'
                . sprintf('<rect class="hit" x="%.1f" y="%.1f" width="%.1f" height="%.1f" rx="4"/>', $cx - $slot / 2 + 1, $padT, max(1.0, $slot - 2), $plotH);
            foreach ($pair as $k => $series) {
                $val = (int) $d[$series];
                $bh = $top > 0 ? $plotH * $val / $top : 0;
                $bx = $cx - $barW - 1 + $k * ($barW + 2); // 2px gap between the pair
                $g .= $val > 0 ? '<path class="c-' . $series . '" d="' . self::bar($bx, $padT + $plotH, $barW, $bh) . '"/>' : '';
            }
            $svg[] = $g . '</g>';
            if (($n - 1 - $i) % $step === 0) { // every $step-th bucket, always the latest
                $svg[] = sprintf('<text class="ax" x="%.1f" y="%.1f" text-anchor="middle">%s</text>', $cx, $h - $padB + 20, Ui::e($hourly ? substr($d['day'], 11, 5) : substr($d['day'], 5)));
            }
        }
        $summary = $hourly
            ? Ui::t('Tokens issued vs denied per hour, last {n} hours: {i} issued, {d} denied.', ['n' => count($days), 'i' => number_format($tIssued), 'd' => number_format($tDenied)])
            : Ui::t('Tokens issued vs denied per day, last {n} days: {i} issued, {d} denied.', ['n' => count($days), 'i' => number_format($tIssued), 'd' => number_format($tDenied)]);
        $all = $tIssued + $tDenied;
        $rate = $all > 0 ? round(100 * $tDenied / $all, 1) : null;

        $rows = '';
        foreach (array_reverse($days) as $d) {
            $rows .= '<tr><td dir="ltr">' . Ui::e($d['day']) . '</td><td class="n">' . number_format($d['issued']) . '</td><td class="n">' . number_format($d['denied']) . '</td></tr>';
        }

        // Legend doubles as the direct label: series name + its total for the period.
        return '<figure class="chart">'
            . '<div class="legend">'
            . '<span class="lg-item"><span class="key k-issued"></span><span class="lg-l">' . Ui::e($lIssued) . '</span><b class="lg-v">' . number_format($tIssued) . '</b></span>'
            . '<span class="lg-item"><span class="key k-denied"></span><span class="lg-l">' . Ui::e($lDenied) . '</span><b class="lg-v">' . number_format($tDenied) . '</b></span>'
            . '<span class="lg-item lg-rate"><span class="lg-l">' . Ui::e(Ui::t('Denial rate')) . '</span><b class="lg-v">' . ($rate === null ? '—' : Ui::e(rtrim(rtrim(number_format($rate, 1), '0'), '.')) . '%') . '</b></span>'
            . '</div>'
            . '<div class="viz-wrap"><svg id="' . Ui::e($id) . '" class="viz" viewBox="0 0 ' . $w . ' ' . $h . '" role="img" aria-label="' . Ui::e($summary) . '" preserveAspectRatio="xMidYMid meet"'
            . ' data-l-issued="' . Ui::e($lIssued) . '" data-l-denied="' . Ui::e($lDenied) . '">'
            . implode('', $svg) . '</svg></div>'
            . '<details class="tbl"><summary>' . Ui::e(Ui::t('Show as table')) . '</summary><div class="scroll"><table class="mini"><thead><tr><th>' . Ui::e(Ui::t($hourly ? 'Hour (UTC)' : 'Day (UTC)')) . '</th><th class="n">' . Ui::e($lIssued) . '</th><th class="n">' . Ui::e($lDenied) . '</th></tr></thead><tbody>' . $rows . '</tbody></table></div></details>'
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
            return '<p class="empty-inline">' . Ui::icon('check') . '<span>' . Ui::e($empty) . '</span></p>';
        }
        $max = max(1, max(array_column($rows, 'n')));
        $out = '<ul class="ranked">';
        foreach ($rows as $r) {
            $pct = max(1.0, 100 * $r['n'] / $max);
            $x = $rtl ? 100 - $pct : 0;
            $label = $r['label'] === '' ? '—' : $r['label'];
            $name = isset($r['href']) ? '<a href="' . Ui::e($r['href']) . '" title="' . Ui::e($label) . '"><code>' . Ui::e($label) . '</code></a>' : '<code title="' . Ui::e($label) . '">' . Ui::e($label) . '</code>';
            $out .= '<li><span class="rk-name" dir="ltr">' . $name . '</span>'
                . '<svg class="rk-bar" viewBox="0 0 100 10" preserveAspectRatio="none" aria-hidden="true" focusable="false">'
                . '<rect class="trk" x="0" y="0" width="100" height="10" rx="2"/>'
                . sprintf('<rect class="c-%s" x="%.2f" y="0" width="%.2f" height="10" rx="2"/>', Ui::e($series), $x, $pct)
                . '</svg><span class="rk-n">' . number_format($r['n']) . '</span></li>';
        }
        $out .= '</ul>';
        $table = '<details class="tbl"><summary>' . Ui::e(Ui::t('Show as table')) . '</summary><table class="mini"><thead><tr><th>' . Ui::e($labelHeader) . '</th><th class="n">' . Ui::e(Ui::t('Count')) . '</th></tr></thead><tbody>';
        foreach ($rows as $r) {
            $table .= '<tr><td><code>' . Ui::e($r['label']) . '</code></td><td class="n">' . number_format($r['n']) . '</td></tr>';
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
