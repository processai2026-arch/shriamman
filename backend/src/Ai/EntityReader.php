<?php
declare(strict_types=1);

namespace App\Ai;

use App\Core\DB;
use App\Core\HttpError;
use App\Core\Router;

/**
 * Reads a catalogued screen for the agent (entities.json). It calls the same GET route as the screen, as the
 * signed-in user, so the route's role and money rules apply. Nothing it runs can change the books: outside a
 * transaction the call is read-only, inside one it is rolled back to a savepoint.
 */
final class EntityReader
{
    private const ROWS = 20;
    private const MAX_BYTES = 14000;
    private const HIDDEN = '/(?:^|_)(?:token|password|secret|hash|sha256|file|path|storage|raw|ocr_text|masked|fields_json)(?:_|$)/';

    public static function read(string $dataset, array $filters): array
    {
        $d = Meta::datasets()[$dataset] ?? throw new HttpError("Unknown dataset $dataset.", 422);
        if (!empty($d['builtin']) || empty($d['route'])) throw new HttpError("Dataset $dataset is not a screen.", 422);
        [$path, $query, $id] = self::request($d, $filters);
        $data = self::get($path, $query);
        $result = ['dataset' => $dataset, 'label' => $d['label']] + self::compact($data);
        $link = isset($d['link']) ? str_replace('{id}', (string)$id, $d['link_by_kind'][$filters['kind'] ?? ''] ?? $d['link']) : null;
        // The screen opens on the same period the agent read, so "show me" shows what was just said.
        $period = array_intersect_key($query, array_flip(['from', 'to', 'month', 'fy']));
        if ($link !== null && $period && str_starts_with($link, '/reports/')) $link .= (str_contains($link, '?') ? '&' : '?') . http_build_query($period);
        return ['result' => $result + ($link ? ['link' => $link] : []), 'card' => self::card($d['label'], $data, $link)];
    }

    /** The screen's own data, whole (not shortened for the model), for a chart the ERP builds itself. */
    public static function raw(string $dataset, array $filters): mixed
    {
        $d = Meta::datasets()[$dataset] ?? throw new HttpError("Unknown dataset $dataset.", 422);
        if (!empty($d['builtin']) || empty($d['route'])) throw new HttpError("Dataset $dataset is not a screen.", 422);
        [$path, $query] = self::request($d, $filters);
        return self::get($path, $query);
    }

    /** @return array{0: string, 1: array, 2: ?int} */
    private static function request(array $d, array $f): array
    {
        $types = Meta::all()['entities']['params'];
        $path = $d['route'];
        $query = [];
        $id = null;
        foreach ($d['params'] ?? [] as $name) {
            $value = $f[$name] ?? null;
            $inPath = str_contains($path, '{' . $name . '}');
            if ($value === null || $value === '') {
                if ($inPath && $name === 'id') throw new HttpError("Give the {$d['label']} id. Use find_records to look it up by name or number.", 422);
                if ($inPath) throw new HttpError('Choose ' . implode(' or ', $d['kinds'] ?? []) . " for {$d['label']}.", 422);
                continue;
            }
            $value = match ($types[$name]['type']) {
                'integer' => filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]])
                    ?: throw new HttpError(str_replace('_', ' ', $name) . ' must be a whole number.', 422),
                'date' => is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}$/D', $value) && strtotime($value)
                    ? $value : throw new HttpError(str_replace('_', ' ', $name) . ' must be a date written YYYY-MM-DD.', 422),
                'month' => is_string($value) && preg_match('/^\d{4}-(0[1-9]|1[0-2])$/D', $value)
                    ? $value : throw new HttpError('month must be written YYYY-MM.', 422),
                default => mb_substr(trim((string)$value), 0, 120),
            };
            if ($name === 'kind' && isset($d['kinds']) && !in_array($value, $d['kinds'], true)) {
                throw new HttpError('Choose ' . implode(' or ', $d['kinds']) . " for {$d['label']}.", 422);
            }
            if ($name === 'id' && $inPath) $id = (int)$value;
            if ($inPath) $path = str_replace('{' . $name . '}', rawurlencode((string)$value), $path);
            else $query[$name] = (string)$value;
        }
        return [$path, $query, $id];
    }

    private static function get(string $path, array $query): mixed
    {
        $pdo = DB::pdo();
        try {
            if ($pdo->inTransaction()) {
                DB::exec('SAVEPOINT agent_read');
                try {
                    return Router::call('GET', $path, $query)['data'];
                } finally {
                    DB::exec('ROLLBACK TO SAVEPOINT agent_read');
                    DB::exec('RELEASE SAVEPOINT agent_read');
                }
            }
            $pdo->beginTransaction();
            try {
                $pdo->exec('SET TRANSACTION READ ONLY');
                return Router::call('GET', $path, $query)['data'];
            } finally {
                if ($pdo->inTransaction()) $pdo->rollBack();
            }
        } catch (\PDOException $e) {
            error_log('[agent read] ' . $path . ': ' . $e->getMessage());
            throw new HttpError('That screen could not be read just now. Open it from the menu.', 422);
        }
    }

    /** Small enough for a model turn: lists keep their first rows and say how many more there are. */
    public static function compact(mixed $data): array
    {
        for ($rows = self::ROWS; ; $rows = intdiv($rows, 2)) {
            if (is_array($data) && array_is_list($data)) {
                $total = count($data);
                $shown = min($total, $rows);
                $out = ['rows' => self::shrink($data, 0, $rows), 'total_rows' => $total]
                    + ($total > $shown ? ['truncated' => true, 'shown_rows' => $shown] : []);
            } else {
                $out = ['record' => self::shrink($data, 0, $rows)];
            }
            if ($rows <= 2 || strlen(json_encode($out, JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR)) <= self::MAX_BYTES) return $out;
        }
    }

    private static function shrink(mixed $v, int $depth, int $rows): mixed
    {
        if (is_string($v)) return mb_strlen($v) > 300 ? mb_substr($v, 0, 300) . '…' : $v;
        if (!is_array($v)) return $v;
        if (array_is_list($v)) {
            $limit = $depth === 0 ? $rows : min($rows, 8);
            $out = array_map(fn($x) => self::shrink($x, $depth + 1, $rows), array_slice($v, 0, $limit));
            if (count($v) > $limit) $out[] = ['more_rows' => count($v) - $limit];
            return $out;
        }
        if ($depth >= 4) return '…';
        $out = [];
        foreach ($v as $k => $x) {
            if ($x === null || $x === '' || $x === [] || (is_string($k) && preg_match(self::HIDDEN, $k))) continue;
            $out[$k] = self::shrink($x, $depth + 1, $rows);
        }
        return $out;
    }

    /** A table card: list rows with up to six readable columns (the most telling first), or one record's fields. */
    private static function card(string $title, mixed $data, ?string $link): array
    {
        $readable = fn(array $row) => array_filter($row, fn($v, $k) => is_scalar($v) && $v !== '' && is_string($k)
            && $k !== 'id' && !str_ends_with($k, '_id') && !preg_match(self::HIDDEN, $k), ARRAY_FILTER_USE_BOTH);
        if (is_array($data) && array_is_list($data)) {
            $first = is_array($data[0] ?? null) ? $readable($data[0]) : [];
            // The columns that say most first (name, Ref, date, status, quantity, amount), then the rest in order.
            $prefer = ['name', 'party', 'ref_no', 'vehicle_no', 'item', 'date', 'voucher_date', 'status', 'kg', 'qty_kg', 'bags', 'amount', 'total', 'balance'];
            $keys = array_keys($first);
            usort($keys, fn($a, $b) => (array_search($a, $prefer, true) === false ? 99 : array_search($a, $prefer, true))
                <=> (array_search($b, $prefer, true) === false ? 99 : array_search($b, $prefer, true)) ?: array_search($a, array_keys($first), true) <=> array_search($b, array_keys($first), true));
            $keys = array_slice($keys, 0, 6);
            $rows = array_map(fn($row) => array_map(fn($k) => is_array($row) ? self::cell($row[$k] ?? '') : '', $keys), array_slice($data, 0, 8));
            return ['type' => 'table', 'title' => $title . (count($data) > 8 ? ' · first 8 of ' . count($data) : ''),
                'columns' => array_map(fn($k) => ucfirst(str_replace('_', ' ', $k)), $keys), 'rows' => $rows] + ($link ? ['link' => $link] : []);
        }
        $fields = is_array($data) ? array_slice($readable($data), 0, 10, true) : [];
        return ['type' => 'table', 'title' => $title, 'columns' => ['', ''],
            'rows' => array_map(fn($k, $v) => [ucfirst(str_replace('_', ' ', $k)), self::cell($v)], array_keys($fields), $fields)] + ($link ? ['link' => $link] : []);
    }

    private static function cell(mixed $v): string
    {
        return is_bool($v) ? ($v ? 'Yes' : 'No') : mb_substr((string)$v, 0, 60);
    }
}
