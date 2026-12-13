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

        $rows = self::rows($dataset, $view, $filters);
        $series = self::series($rows, $view, $measure, $second ? (string)$a['compare_with'] : null);
        $time = isset($view['time']) && in_array($kind, ['line', 'columns'], true);
        if ($time) {
            usort($series, fn($x, $y) => strcmp($x['label'], $y['label']));
            $series = array_slice($series, -self::MAX_ROWS);
        } else {
            usort($series, fn($x, $y) => $y['v'] <=> $x['v']);
            if (count($series) > $top) {
                $rest = array_slice($series, $top);
                $series = array_slice($series, 0, $top);
                $series[] = ['key' => 'other', 'label' => 'Other (' . count($rest) . ')', 'v' => array_sum(array_column($rest, 'v'))]
                    + ($second ? ['v2' => array_sum(array_column($rest, 'v2'))] : []);
            }
        }
        $unit = $spec['unit'];
        $total = array_sum(array_column($series, 'v'));
        // One scale per chart: every weight in tonnes when the largest is 10 t or more, otherwise every weight in kg.
        $tonnes = $unit === 'kg' && max(array_map('abs', [0, ...array_column($series, 'v'), ...array_column($series, 'v2')])) >= 10000;
        foreach ($series as &$row) {
            $row['display'] = self::format($row['v'], $unit, $tonnes);
            if ($second) $row['display2'] = self::format($row['v2'], $unit, $tonnes);
            $row['highlight'] = $highlight !== '' && mb_stripos($row['label'], $highlight) !== false;
        }
        unset($row);

        $facts = self::facts($series, $spec, $total, $time, $highlight, $tonnes);
        $id ??= 'view-' . bin2hex(random_bytes(6));
        $request = ['dataset' => $dataset, 'kind' => $kind, 'measure' => $measure, 'filters' => $filters, 'top' => $top, 'highlight' => $highlight]
            + ($second ? ['compare_with' => (string)$a['compare_with']] : []);
        DB::exec('INSERT INTO ai_views (id, conversation_id, request) VALUES (?, ?, ?) ON CONFLICT (id) DO UPDATE SET request = EXCLUDED.request',
            [$id, $cid, json_encode($request, JSON_UNESCAPED_UNICODE)]);
        $link = Meta::datasets()[$dataset]['link'] ?? null;
        $title = $spec['label'] . ($second ? " and {$second['label']}" : '') . ' · ' . Meta::datasets()[$dataset]['label'];
        $card = ['type' => 'view', 'view_id' => $id, 'kind' => $kind, 'title' => $title, 'unit' => $unit, 'measure' => $spec['label'],
            'compare' => $second['label'] ?? null, 'as_of' => date('c'), 'rows' => $series, 'total' => self::format($total, $unit, $tonnes || abs($total) >= 10000),
            'scale' => $tonnes ? 't' : null,
            'facts' => $facts, 'link' => $link];
        $result = ['view_id' => $id, 'kind' => $kind, 'title' => $title, 'facts' => $facts, 'rows_shown' => count($series),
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
    private static function rows(string $dataset, array $view, array $filters): array
    {
        $data = in_array($dataset, DataSets::BUILTIN, true) ? DataSets::read($dataset, $filters)['result'] : EntityReader::raw($dataset, $filters);
        $rows = $view['rows'] === '' ? $data : ($data[$view['rows']] ?? []);
        return is_array($rows) && array_is_list($rows) ? $rows : [];
    }

    /** One entry per label: values of the same name are added together (a party's several bills). */
    private static function series(array $rows, array $view, string $measure, ?string $with): array
    {
        $out = [];
        $abs = !empty($view['measures'][$measure]['abs']);
        foreach ($rows as $row) {
            if (!is_array($row) || !array_key_exists($measure, $row)) continue;
            $label = trim((isset($view['prefix_key'], $row[$view['key']]) ? $view['prefix_key'] . $row[$view['key']] . ' · ' : '')
                . (string)($row[$view['label']] ?? '—') . (isset($view['label2']) && ($row[$view['label2']] ?? '') !== '' ? ' · ' . $row[$view['label2']] : ''));
            $out[$label] ??= ['key' => substr(md5($label), 0, 10), 'label' => $label, 'v' => 0.0] + ($with ? ['v2' => 0.0] : []);
            $v = (float)$row[$measure];
            $out[$label]['v'] += $abs ? abs($v) : $v;
            if ($with) $out[$label]['v2'] += (float)($row[$with] ?? 0);
        }
        return array_values($out);
    }

    /** A few facts the model may say, every figure computed here. */
    private static function facts(array $series, array $spec, float $total, bool $time, string $highlight, bool $tonnes): array
    {
        $real = array_values(array_filter($series, fn($r) => $r['key'] !== 'other'));
        if (!$real) return ['No figures for this choice.'];
        $unit = $spec['unit'];
        $facts = [];
        if ($time) {
            $first = $real[0];
            $last = end($real);
            $best = array_reduce($real, fn($c, $r) => $c === null || $r['v'] > $c['v'] ? $r : $c);
            $facts[] = "{$spec['label']} from {$first['label']} to {$last['label']}: total " . self::format($total, $unit, $tonnes || abs($total) >= 10000) . '.';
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

    /** Figures in a reply (two digits or more) that appear nowhere on the charts shown with it. */
    public static function unknownNumbers(string $reply, array $cards): array
    {
        $views = array_filter($cards, fn($c) => ($c['type'] ?? null) === 'view');
        if (!$views || $reply === '') return [];
        $known = str_replace(',', '', implode(' ', array_map(fn($c) => json_encode([$c['facts'], $c['total'], array_column($c['rows'], 'display'),
            array_column($c['rows'], 'display2'), array_column($c['rows'], 'label')], JSON_UNESCAPED_UNICODE), $views)));
        preg_match_all('/\d[\d,]*(?:\.\d+)?/', $reply, $m);
        $unknown = array_filter(array_unique($m[0]), fn($n) => strlen(str_replace(',', '', $n)) >= 2 && !str_contains($known, str_replace(',', '', $n)));
        return array_slice(array_values($unknown), 0, 3);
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
