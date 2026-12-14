<?php
declare(strict_types=1);

namespace App\Ai;

use App\Core\Auth;
use App\Core\DB;
use App\Core\Fmt;
use App\Core\HttpError;

/**
 * Charts and tables the agent puts on screen (read_data with show). The model only chooses what to show (dataset, kind, measure, how many,
 * what to highlight); the ERP reads the data with the user's own role rules, computes and formats every figure, and
 * returns a short summary for the model to say in one sentence. The model never writes a chart's numbers.
 * The datasets that can be shown, their rows, label, measures (with units) and kinds are in entities.json → view.
 */
final class Views
{
    public const KINDS = ['bar', 'columns', 'line', 'compare', 'kpis', 'table'];
    private const MAX_ROWS = 20;

    /** @return array<string, array> dataset => view block */
    public static function catalogue(?\Closure $can = null): array
    {
        $out = [];
        foreach (Meta::datasets() as $key => $d) {
            if (empty($d['view'])) continue;
            if ($can !== null && ($roles = Meta::datasetRoles($d)) !== null && !$can($roles)) continue;
            $out[$key] = $d['view'];
        }
        return $out;
    }

    /** How to ask for a chart, added to read_data's description. */
    public static function help(?\Closure $can = null): string
    {
        $money = $can === null || $can(['owner', 'manager', 'accountant']);
        $lines = [];
        foreach (self::catalogue($can) as $key => $v) {
            $measures = $money ? $v['measures'] : array_filter($v['measures'], fn($spec) => ($spec['unit'] ?? null) !== 'inr');
            if (!$measures) continue;
            $lines[] = "$key (" . implode(', ', array_map(fn($m, $spec) => "$m={$spec['label']}", array_keys($measures), $measures))
                . '; ' . implode('/', $v['kinds']) . ')';
        }
        return 'To show figures on screen as a chart, figure tiles or a table, add show: the ERP computes every number. Then say one sentence '
            . 'from the reply\'s facts and point to the screen; never read the rows aloud and never state a figure that is not in the facts. '
            . 'Can be shown: ' . implode('; ', $lines) . '. To change a chart on screen, send its view_id with show.';
    }

    public static function showSchema(): array
    {
        return ['type' => 'object', 'description' => 'Show the figures as a chart instead of reading rows.', 'properties' => [
            'kind' => ['type' => 'string', 'enum' => self::KINDS, 'description' => 'bar ranks names; columns or line show change over days; compare shows two measures side by side; kpis gives headline figures; table lists rows.'],
            'measure' => ['type' => 'string', 'description' => 'Which figure to show, from the list.'],
            'compare_with' => ['type' => 'string', 'description' => 'For compare: the second measure, in the same unit.'],
            'top' => ['type' => 'integer', 'description' => 'How many rows, at most 20. The rest are added up as Other.'],
            'highlight' => ['type' => 'string', 'description' => 'A name or Ref to mark on the chart.'],
        ]];
    }

    /** @return array{0: array, 1: array} result for the model, card for the screen */
    public static function show(array $a, int $cid, ?string $id = null): array
    {
        $dataset = (string)($a['dataset'] ?? '');
        $view = self::catalogue()[$dataset] ?? throw new HttpError('Choose a dataset that can be shown as a chart.', 422);
        $kind = (string)($a['kind'] ?? $view['default']);
        if (!in_array($kind, $view['kinds'], true)) throw new HttpError("Show $dataset as " . implode(', ', $view['kinds']) . '.', 422);
        $measure = (string)($a['measure'] ?? $view['measure']);
        $spec = $view['measures'][$measure] ?? throw new HttpError("Choose a measure of $dataset: " . implode(', ', array_keys($view['measures'])) . '.', 422);
        $second = null;
        if ($kind === 'compare') {
            $with = (string)($a['compare_with'] ?? '');
            $second = $view['measures'][$with] ?? throw new HttpError('Choose the second measure to compare with.', 422);
            // One axis: two measures are only drawn together in the same unit.
            if ($second['unit'] !== $spec['unit']) throw new HttpError('These two figures are in different units; show them as two charts.', 422);
        }
        foreach (array_filter([$spec, $second]) as $m) {
            if ($m['unit'] === 'inr' && !Auth::seesMoney()) throw new HttpError('Rupee figures are for the owner, manager and accountant.', 403);
        }
        $filters = is_array($a['filters'] ?? null) ? $a['filters'] : [];
        $top = max(1, min(self::MAX_ROWS, (int)($a['top'] ?? 8)));
        $highlight = trim((string)($a['highlight'] ?? ''));

        $sourceMeta = [];
        $rows = self::rows($dataset, $view, $filters, $sourceMeta);
        $time = isset($view['time']) && in_array($kind, ['line', 'columns'], true);
        $series = self::series($rows, $view, $measure, $second ? (string)$a['compare_with'] : null, $time ? (string)$view['time'] : null);
        // Compute full dataset totals BEFORE applying top-N or time-window truncation.
        $total = array_sum(array_column($series, 'v'));
        $totalSeriesRows = count($series);
        $partialCoverage = !empty($sourceMeta['partial_coverage']);
        $timeTruncated = false;
        if ($time) {
            usort($series, fn($x, $y) => strcmp($x['sort_key'], $y['sort_key']));
            if (count($series) > self::MAX_ROWS) {
                $partialCoverage = true;
                $timeTruncated = true;
                $series = array_slice($series, -self::MAX_ROWS);
            }
        } else {
            usort($series, fn($x, $y) => $y['v'] <=> $x['v']);
            if (count($series) > $top) {
                $rest = array_slice($series, $top);
                $series = array_slice($series, 0, $top);
                $series[] = ['key' => 'other', 'label' => 'Other (' . count($rest) . ')', 'v' => array_sum(array_column($rest, 'v'))]
                    + ($second ? ['v2' => array_sum(array_column($rest, 'v2'))] : []);
            }
        }
        foreach ($series as &$sRow) unset($sRow['sort_key']);
        unset($sRow);
        $unit = $spec['unit'];
        // One scale per chart: every weight in tonnes when the largest is 10 t or more, otherwise every weight in kg.
        $tonnes = $unit === 'kg' && max(array_map('abs', [0, ...array_column($series, 'v'), ...array_column($series, 'v2')])) >= 10000;
        foreach ($series as &$row) {
            $row['display'] = self::format($row['v'], $unit, $tonnes);
            if ($second) $row['display2'] = self::format($row['v2'], $unit, $tonnes);
            $row['highlight'] = $highlight !== '' && mb_stripos($row['label'], $highlight) !== false;
        }
        unset($row);

        $visibleTotal = $timeTruncated ? array_sum(array_column($series, 'v')) : $total;
        $facts = self::facts($series, $spec, $total, $time, $highlight, $tonnes, $timeTruncated ? $visibleTotal : null, $timeTruncated ? $totalSeriesRows : null);
        if ($timeTruncated) {
            $facts[] = 'Showing latest ' . count($series) . " of $totalSeriesRows days.";
        } elseif ($partialCoverage && !empty($sourceMeta['total_rows']) && (int)$sourceMeta['total_rows'] > count($rows)) {
            $facts[] = 'Showing ' . count($rows) . " of {$sourceMeta['total_rows']} source rows.";
        }
        $id ??= 'view-' . bin2hex(random_bytes(6));
        $request = ['dataset' => $dataset, 'kind' => $kind, 'measure' => $measure, 'filters' => $filters, 'top' => $top, 'highlight' => $highlight]
            + ($second ? ['compare_with' => (string)$a['compare_with']] : []);
        DB::exec('INSERT INTO ai_views (id, conversation_id, request) VALUES (?, ?, ?) ON CONFLICT (id) DO UPDATE SET request = EXCLUDED.request',
            [$id, $cid, json_encode($request, JSON_UNESCAPED_UNICODE)]);
        $link = Meta::datasets()[$dataset]['link'] ?? null;
        $periodQuery = array_filter(array_intersect_key($filters, array_flip(['from', 'to', 'month', 'fy'])),
            fn($v) => is_scalar($v) && (string)$v !== '');
        if ($link !== null && $periodQuery) {
            $link .= (str_contains($link, '?') ? '&' : '?') . http_build_query($periodQuery);
        }
        $title = $spec['label'] . ($second ? " and {$second['label']}" : '') . ' · ' . Meta::datasets()[$dataset]['label'];
        $card = ['type' => 'view', 'view_id' => $id, 'kind' => $kind, 'title' => $title, 'unit' => $unit, 'measure' => $spec['label'],
            'compare' => $second['label'] ?? null, 'as_of' => date('c'), 'rows' => $series, 'total' => self::format($total, $unit, $tonnes || abs($total) >= 10000),
            'scale' => $tonnes ? 't' : null, 'total_rows' => $sourceMeta['total_rows'] ?? $totalSeriesRows,
            'partial_coverage' => $partialCoverage, 'facts' => $facts, 'link' => $link];
        $result = ['view_id' => $id, 'kind' => $kind, 'title' => $title, 'facts' => $facts, 'rows_shown' => count($series),
            'total_rows' => $sourceMeta['total_rows'] ?? $totalSeriesRows, 'partial_coverage' => $partialCoverage,
            'say' => 'The chart is on screen. Say one sentence from these facts; do not read the rows aloud.'];
        return [$result, $card];
    }

    /** @return array{0: array, 1: array} */
    public static function focus(array $a, int $cid): array
    {
        $id = (string)($a['view_id'] ?? '');
        $saved = DB::value('SELECT request FROM ai_views WHERE id = ? AND conversation_id = ?', [$id, $cid])
            ?? throw new HttpError('That chart is no longer on screen. Show it again.', 404);
        $request = array_replace(json_decode($saved, true), array_filter(array_intersect_key($a, array_flip(['highlight', 'measure', 'kind'])), fn($v) => $v !== null && $v !== ''));
        return self::show($request, $cid, $id);
    }

    /** The dataset's rows, read with the user's role rules. */
    private static function rows(string $dataset, array $view, array $filters, array &$meta = []): array
    {
        $data = in_array($dataset, DataSets::BUILTIN, true) ? DataSets::read($dataset, $filters)['result'] : EntityReader::raw($dataset, $filters);
        $meta = ['total_rows' => $data['total_rows'] ?? null, 'partial_coverage' => !empty($data['partial_coverage'])];
        $rows = $view['rows'] === '' ? $data : ($data[$view['rows']] ?? []);
        return is_array($rows) && array_is_list($rows) ? $rows : [];
    }

    /** One entry per label (or time bucket on columns/line): values of the same group are summed together. */
    private static function series(array $rows, array $view, string $measure, ?string $with, ?string $timeField = null): array
    {
        $out = [];
        $abs = !empty($view['measures'][$measure]['abs']);
        foreach ($rows as $row) {
            if (!is_array($row) || !array_key_exists($measure, $row)) continue;
            if ($timeField !== null) {
                $tVal = trim((string)($row[$timeField] ?? ''));
                if ($tVal === '') continue;
                $label = $tVal;
                $sortKey = $tVal;
            } else {
                $label = trim((isset($view['prefix_key'], $row[$view['key']]) ? $view['prefix_key'] . $row[$view['key']] . ' · ' : '')
                    . (string)($row[$view['label']] ?? '—') . (isset($view['label2']) && ($row[$view['label2']] ?? '') !== '' ? ' · ' . $row[$view['label2']] : ''));
                $sortKey = $label;
            }
            $out[$label] ??= ['key' => substr(md5($label), 0, 10), 'label' => $label, 'sort_key' => $sortKey, 'v' => 0.0] + ($with ? ['v2' => 0.0] : []);
            $v = (float)$row[$measure];
            $out[$label]['v'] += $abs ? abs($v) : $v;
            if ($with) $out[$label]['v2'] += (float)($row[$with] ?? 0);
        }
        return array_values($out);
    }

    /** A few facts the model may say, every figure computed here. */
    private static function facts(array $series, array $spec, float $total, bool $time, string $highlight, bool $tonnes, ?float $visibleTotal = null, ?int $totalPeriods = null): array
    {
        $real = array_values(array_filter($series, fn($r) => $r['key'] !== 'other'));
        if (!$real) return ['No figures for this choice.'];
        $unit = $spec['unit'];
        $facts = [];
        if ($time) {
            $first = $real[0];
            $last = end($real);
            $best = array_reduce($real, fn($c, $r) => $c === null || $r['v'] > $c['v'] ? $r : $c);
            if ($visibleTotal !== null && $totalPeriods !== null) {
                $facts[] = "{$spec['label']} from {$first['label']} to {$last['label']} (last " . count($real) . " of $totalPeriods days): "
                    . self::format($visibleTotal, $unit, $tonnes || abs($visibleTotal) >= 10000)
                    . ' (full period total ' . self::format($total, $unit, $tonnes || abs($total) >= 10000) . ').';
            } else {
                $facts[] = "{$spec['label']} from {$first['label']} to {$last['label']}: total " . self::format($total, $unit, $tonnes || abs($total) >= 10000) . '.';
            }
            $facts[] = "Highest on {$best['label']}: {$best['display']}.";
            $facts[] = "Latest, {$last['label']}: {$last['display']}.";
        } else {
            $top = $real[0];
            $share = $total != 0.0 ? round(100 * $top['v'] / $total) : 0;
            $facts[] = "Top: {$top['label']}, {$top['display']} ($share% of the total).";
            $facts[] = 'Total ' . self::format($total, $unit, $tonnes || abs($total) >= 10000) . ' across ' . count($real) . (count($series) > count($real) ? '+' : '') . ' rows.';
        }
        if ($highlight !== '' && ($marked = array_values(array_filter($real, fn($r) => $r['highlight'])))) {
            $facts[] = "Marked: {$marked[0]['label']}, {$marked[0]['display']}.";
        } elseif ($highlight !== '') {
            $facts[] = "Nothing named $highlight is on this chart.";
        }
        return $facts;
    }

    /** Figures in a reply (including single-digit figures, signed values, and unit-typed amounts) not on the shown charts. */
    public static function unknownNumbers(string $reply, array $cards): array
    {
        $views = array_filter($cards, fn($c) => ($c['type'] ?? null) === 'view');
        if (!$views || $reply === '') return [];
        $norm = static function (string|float $n): string {
            $s = str_replace(',', '', trim((string)$n));
            if (!is_numeric($s)) return $s;
            $f = (float)$s;
            if (abs($f) < 0.00005) return '0';
            $sign = $f < 0 ? '-' : '';
            $a = abs($f);
            $body = str_contains($s, '.') || abs($a - round($a)) >= 0.00005
                ? rtrim(rtrim(number_format($a, 4, '.', ''), '0'), '.')
                : (string)(int)round($a);
            return $sign . $body;
        };
        $knownTokens = [];
        $knownKg = [];
        $knownTonnes = [];
        $knownCurrency = [];
        $knownScaled = [];
        foreach ($views as $c) {
            $text = implode(' ', [
                implode(' ', $c['facts'] ?? []),
                (string)($c['total'] ?? ''),
                implode(' ', array_column($c['rows'] ?? [], 'display')),
                implode(' ', array_column($c['rows'] ?? [], 'display2')),
                implode(' ', array_column($c['rows'] ?? [], 'label')),
            ]);
            if (preg_match_all('/(?<![\pL\pN._])-?\d[\d,]*(?:\.\d+)?(?![\pL\pN_]|\.\d)/u', $text, $km)) {
                foreach ($km[0] as $k) {
                    $kNorm = $norm($k);
                    $knownTokens[$kNorm] = true;
                    $knownScaled[$kNorm] = true;
                }
            }
            if (preg_match_all('/(?:₹|rs\.?|inr)\s*(-?\d[\d,]*(?:\.\d+)?)|(-?)(?:₹|rs\.?|inr)\s*(\d[\d,]*(?:\.\d+)?)/iu', $text, $cm, PREG_SET_ORDER)) {
                foreach ($cm as $m) {
                    $val = $m[1] !== '' ? $m[1] : ($m[2] . $m[3]);
                    $knownCurrency[$norm($val)] = true;
                }
            }
            // Capture scaled mentions already written in chart facts/labels (e.g. "25 t", "25,000 kg", "5 lakh").
            if (preg_match_all('/(-?\d[\d,]*(?:\.\d+)?)\s*(t|ton|tons|tonne|tonnes|kg|kgs|kilo|kilos|lakh|lakhs|crore|crores|k)\b/iu', $text, $sm, PREG_SET_ORDER)) {
                foreach ($sm as $s) {
                    $num = (float)str_replace(',', '', $s[1]);
                    $u = mb_strtolower($s[2]);
                    if (in_array($u, ['t', 'ton', 'tons', 'tonne', 'tonnes'], true)) {
                        $knownTonnes[$norm($num)] = true;
                        $knownKg[$norm($num * 1000)] = true;
                    } elseif (in_array($u, ['kg', 'kgs', 'kilo', 'kilos'], true)) {
                        $knownKg[$norm($num)] = true;
                        $knownTonnes[$norm($num / 1000)] = true;
                    } elseif (in_array($u, ['lakh', 'lakhs'], true)) {
                        $knownScaled[$norm($num * 100000)] = true;
                        $knownCurrency[$norm($num * 100000)] = true;
                    } elseif (in_array($u, ['crore', 'crores'], true)) {
                        $knownScaled[$norm($num * 10000000)] = true;
                        $knownCurrency[$norm($num * 10000000)] = true;
                    } elseif ($u === 'k') {
                        $knownScaled[$norm($num * 1000)] = true;
                    }
                }
            }
            $unit = $c['unit'] ?? null;
            $isKg = $unit === 'kg';
            $isInr = $unit === 'inr';
            $rowSum = 0.0;
            foreach ($c['rows'] ?? [] as $row) {
                foreach (['v', 'v2'] as $vk) {
                    if (!isset($row[$vk])) continue;
                    $val = (float)$row[$vk];
                    if ($vk === 'v') $rowSum += $val;
                    $knownScaled[$norm($val)] = true;
                    if ($isInr) $knownCurrency[$norm($val)] = true;
                    if ($isKg) {
                        $knownKg[$norm($val)] = true;
                        $knownTonnes[$norm($val / 1000.0)] = true;
                    }
                }
            }
            if ($isInr) $knownCurrency[$norm($rowSum)] = true;
            if ($isKg) {
                $knownKg[$norm($rowSum)] = true;
                $knownTonnes[$norm($rowSum / 1000.0)] = true;
            }
        }
        $pattern = '/(?<![\pL\pN._])(?:(-?)(₹|rs\.?|inr)\s*|(?:(-?)))(\d[\d,]*(?:\.\d+)?)(?:\s*(%|percent|lakh|lakhs|crore|crores|thousand|k|t|ton|tons|tonne|tonnes|kg|kgs|kilo|kilos|qtl|quintal|quintals|bag|bags))?(?![\pL\pN_]|\.\d)/iu';
        if (!preg_match_all($pattern, $reply, $m, PREG_SET_ORDER | PREG_OFFSET_CAPTURE)) return [];
        $unknown = [];
        foreach ($m as $match) {
            $offset = (int)$match[0][1];
            $sign = ($match[1][0] !== '' ? $match[1][0] : $match[3][0]);
            $currency = trim($match[2][0] ?? '');
            $digits = $match[4][0];
            $rawNum = $sign . $digits;
            $unitWord = mb_strtolower(trim($match[5][0] ?? ''));
            // Skip ordinary list bullets ("1. ...", "2) ...") and explicit date/ref/ordinal prefixes ("top 3", "last 5").
            $before = mb_substr($reply, max(0, $offset - 12), min(12, $offset));
            $after = substr($reply, $offset + strlen($match[0][0]), 2);
            if ($currency === '' && $unitWord === '' && strlen(str_replace('.', '', $digits)) === 1) {
                if (($offset === 0 || preg_match('/(?:^|\n)\s*$/', $before)) && ($after !== '' && ($after[0] === '.' || $after[0] === ')'))) continue;
                if (preg_match('/\b(?:top|last|next|first|ref|no\.?|#)\s*$/iu', $before)) continue;
            }
            $clean = $norm($rawNum);
            $val = (float)str_replace(',', '', $rawNum);
            $matched = match (true) {
                in_array($unitWord, ['kg', 'kgs', 'kilo', 'kilos'], true) => isset($knownKg[$clean]),
                in_array($unitWord, ['t', 'ton', 'tons', 'tonne', 'tonnes'], true) => isset($knownTonnes[$clean]) || isset($knownKg[$norm($val * 1000)]),
                in_array($unitWord, ['lakh', 'lakhs'], true) => isset($knownCurrency[$norm($val * 100000)]) || isset($knownScaled[$norm($val * 100000)]),
                in_array($unitWord, ['crore', 'crores'], true) => isset($knownCurrency[$norm($val * 10000000)]) || isset($knownScaled[$norm($val * 10000000)]),
                in_array($unitWord, ['thousand', 'k'], true) => isset($knownScaled[$norm($val * 1000)]),
                $currency !== '' => isset($knownCurrency[$clean]),
                default => isset($knownTokens[$clean]),
            };
            if (!$matched && !in_array($rawNum, $unknown, true)) {
                $unknown[] = $rawNum;
                if (count($unknown) >= 3) break;
            }
        }
        return $unknown;
    }

    /** A figure as shown: rupees in Indian grouping, weight in kg or (with $tonnes, or from 10 t) in tonnes. */
    public static function format(float $v, string $unit, ?bool $tonnes = null): string
    {
        return match ($unit) {
            'inr' => Fmt::inr($v),
            'kg' => ($tonnes ?? abs($v) >= 10000) ? rtrim(rtrim(number_format($v / 1000, 2), '0'), '.') . ' t' : number_format($v) . ' kg',
            default => number_format($v),
        };
    }
}
