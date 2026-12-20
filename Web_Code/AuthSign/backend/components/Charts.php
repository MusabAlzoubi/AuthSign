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

    /**
     * A donut with a legend (label, value, share). Slices keep their order; zero slices
     * are listed in the legend but not drawn. Colours come from classes ("d-1".."d-6",
     * or semantic "d-ok", "d-bad", "d-idle", "d-warn"), never from inline style.
     *
     * @param array<int,array{label:string,n:int,cls:string,href?:string}> $slices
     */
    public static function donut(array $slices, string $centerValue, string $centerLabel, string $summary, string $empty = ''): string
    {
        $total = array_sum(array_column($slices, 'n'));
        if ($total === 0 && $empty !== '') {
            return '<p class="empty-inline">' . Ui::icon('check') . '<span>' . Ui::e($empty) . '</span></p>';
        }
        $r = 15.915; // circumference 100
        $svg = '<svg class="donut" viewBox="0 0 42 42" role="img" aria-label="' . Ui::e($summary) . '">'
            . '<circle class="dn-trk" cx="21" cy="21" r="' . $r . '" fill="none" stroke-width="5"/>';
        $offset = 25.0; // start at 12 o'clock
        $gap = count(array_filter($slices, static function ($x) { return $x['n'] > 0; })) > 1 ? 0.6 : 0.0;
        foreach ($slices as $sl) {
            if ($sl['n'] <= 0 || $total === 0) {
                continue;
            }
            $len = 100 * $sl['n'] / $total;
            $svg .= sprintf(
                '<circle class="dn %s" cx="21" cy="21" r="%s" fill="none" stroke-width="5" stroke-dasharray="%.3f %.3f" stroke-dashoffset="%.3f"><title>%s</title></circle>',
                Ui::e($sl['cls']), $r, max(0.01, $len - $gap), 100 - max(0.01, $len - $gap), $offset, Ui::e($sl['label'] . ': ' . number_format($sl['n']))
            );
            $offset -= $len;
        }
        $svg .= '<text class="dn-v" x="21" y="21.2" text-anchor="middle" dominant-baseline="middle">' . Ui::e($centerValue) . '</text>'
            . '<text class="dn-l" x="21" y="27" text-anchor="middle">' . Ui::e($centerLabel) . '</text></svg>';
        $legend = '<ul class="dn-legend">';
        foreach ($slices as $sl) {
            $pct = $total > 0 ? round(100 * $sl['n'] / $total) : 0;
            $label = isset($sl['href']) ? '<a href="' . Ui::e($sl['href']) . '">' . Ui::e($sl['label']) . '</a>' : Ui::e($sl['label']);
            $legend .= '<li' . ($sl['n'] === 0 ? ' class="zero"' : '') . '><span class="dn-key ' . Ui::e($sl['cls']) . '" aria-hidden="true"></span><span class="dn-name">' . $label . '</span>'
                . '<span class="dn-n">' . number_format($sl['n']) . '</span><span class="dn-p">' . $pct . '%</span></li>';
        }

        return '<div class="donut-wrap">' . $svg . $legend . '</ul></div>';
    }

    /**
     * Denial rate per bucket (denied / (issued + denied)) as a line with a soft area,
     * plus its average. Buckets without requests break the line.
     *
     * @param array<int,array{day:string,issued:int,denied:int}> $days oldest first
     */
    public static function rate(array $days, bool $rtl, string $id): string
    {
        $w = 720;
        $h = 180;
        $padS = 44;
        $padE = 10;
        $padT = 12;
        $padB = 30;
        $n = max(1, count($days));
        $hourly = $days !== [] && strlen((string) $days[0]['day']) > 10;
        $plotW = $w - $padS - $padE;
        $plotH = $h - $padT - $padB;
        $x0 = $rtl ? $padE : $padS;
        $rates = [];
        $sumI = 0;
        $sumD = 0;
        foreach ($days as $d) {
            $all = $d['issued'] + $d['denied'];
            $rates[] = $all > 0 ? 100 * $d['denied'] / $all : null;
            $sumI += $d['issued'];
            $sumD += $d['denied'];
        }
        $peak = max(array_merge([0.0], array_filter($rates, static function ($v) { return $v !== null; })));
        $top = $peak <= 10 ? 10 : ($peak <= 25 ? 25 : ($peak <= 50 ? 50 : 100));
        $avg = ($sumI + $sumD) > 0 ? 100 * $sumD / ($sumI + $sumD) : null;
        $xAt = static function (int $i) use ($n, $plotW, $x0, $rtl): float {
            $t = $n === 1 ? 0.5 : $i / ($n - 1);

            return $rtl ? $x0 + $plotW - $t * $plotW : $x0 + $t * $plotW;
        };
        $yAt = static function (float $v) use ($top, $plotH, $padT): float {
            return $padT + $plotH - ($v / $top) * $plotH;
        };
        $svg = [];
        foreach ([0, 0.5, 1] as $f) {
            $v = $top * $f;
            $y = $yAt($v);
            $svg[] = sprintf('<line class="grid%s" x1="%.1f" x2="%.1f" y1="%.1f" y2="%.1f"/>', $f === 0 ? ' base' : '', $x0, $x0 + $plotW, $y, $y);
            $svg[] = sprintf('<text class="ax" x="%.1f" y="%.1f" text-anchor="%s">%s%%</text>', $rtl ? $x0 + $plotW + 6 : $x0 - 6, $y + 4, $rtl ? 'start' : 'end', Ui::e((string) round($v)));
        }
        if ($avg !== null && $avg > 0) {
            $ya = $yAt(min($top, $avg));
            $svg[] = sprintf('<line class="avg" x1="%.1f" x2="%.1f" y1="%.1f" y2="%.1f"/>', $x0, $x0 + $plotW, $ya, $ya);
        }
        // Segments between buckets that had requests.
        $seg = [];
        $flush = static function (array $pts) use (&$svg, $yAt): void {
            if ($pts === []) {
                return;
            }
            $line = 'M' . implode(' L', array_map(static function ($p) { return sprintf('%.1f %.1f', $p[0], $p[1]); }, $pts));
            $base = $yAt(0);
            $area = $line . sprintf(' L%.1f %.1f L%.1f %.1f Z', end($pts)[0], $base, $pts[0][0], $base);
            $svg[] = '<path class="rt-area" d="' . $area . '"/>';
            $svg[] = '<path class="rt-line" d="' . $line . '"/>';
        };
        foreach ($rates as $i => $v) {
            if ($v === null) {
                $flush($seg);
                $seg = [];
                continue;
            }
            $seg[] = [$xAt($i), $yAt($v)];
        }
        $flush($seg);
        $step = $n <= 14 ? 2 : (int) ceil($n / 8);
        foreach ($days as $i => $d) {
            if ($rates[$i] !== null) {
                $svg[] = sprintf('<circle class="rt-dot" cx="%.1f" cy="%.1f" r="2.6"><title>%s</title></circle>', $xAt($i), $yAt($rates[$i]), Ui::e($d['day'] . ': ' . round($rates[$i], 1) . '%'));
            }
            if ($i % $step === 0 || $i === $n - 1) {
                $svg[] = sprintf('<text class="ax" x="%.1f" y="%.1f" text-anchor="middle">%s</text>', $xAt($i), $h - $padB + 18, Ui::e($hourly ? substr($d['day'], 11, 5) : substr($d['day'], 5)));
            }
        }
        $summary = Ui::t('Denial rate per period; average {a}', ['a' => $avg === null ? '—' : round($avg, 1) . '%']);
        $rows = '';
        foreach ($days as $i => $d) {
            $rows .= '<tr><td dir="ltr">' . Ui::e($d['day']) . '</td><td class="n">' . ($rates[$i] === null ? '—' : Ui::e((string) round($rates[$i], 1)) . '%') . '</td></tr>';
        }

        return '<figure class="chart"><div class="legend"><span class="lg-item"><span class="key k-rate"></span><span class="lg-l">' . Ui::e(Ui::t('Denial rate')) . '</span></span>'
            . '<span class="lg-item"><span class="key k-avg"></span><span class="lg-l">' . Ui::e(Ui::t('Average')) . '</span><b class="lg-v">' . ($avg === null ? '—' : Ui::e((string) round($avg, 1)) . '%') . '</b></span></div>'
            . '<svg id="' . Ui::e($id) . '" class="viz rate" viewBox="0 0 ' . $w . ' ' . $h . '" role="img" aria-label="' . Ui::e($summary) . '" preserveAspectRatio="xMidYMid meet">' . implode('', $svg) . '</svg>'
            . '<details class="tbl"><summary>' . Ui::e(Ui::t('Show as table')) . '</summary><div class="scroll"><table class="mini"><thead><tr><th>' . Ui::e(Ui::t($hourly ? 'Hour (UTC)' : 'Day (UTC)')) . '</th><th class="n">' . Ui::e(Ui::t('Denial rate')) . '</th></tr></thead><tbody>' . $rows . '</tbody></table></div></details></figure>';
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
