<?php
declare(strict_types=1);

namespace App\Ai;

use App\Core\Auth;
use App\Core\DB;
use App\Core\Fmt;
use App\Domain\Purchase;

/** Voice / text -> draft purchase deal. The model extracts words; matching to masters is done here. */
final class Drafts
{
    public static function purchase(array $a, int $cid): array
    {
        $fields = array_filter($a, fn($v) => $v !== null && $v !== '' && $v !== []);
        $text = (string)($a['text'] ?? '');
        $source = 'agent';

        // Fill what the calling model did not give by a cheap extraction call (masked).
        $need = ['party', 'qty_kg', 'rate_input', 'payment_terms', 'delivery_place', 'commodity'];
        if ($text !== '' && array_diff($need, array_keys($fields))) {
            $m = new Masker($cid);
            $res = ModelRouter::call('extract_entities', [
                'system' => [['text' => self::EXTRACT, 'cache' => true]],
                'messages' => [['role' => 'user', 'parts' => [['text' => $m->mask($text)]]]],
                'json' => true,
            ], [], $cid, Auth::id());
            $got = json_decode(self::jsonOnly($res['text']), true);
            if (is_array($got)) $fields += array_filter($m->unmaskDeep($got), fn($v) => $v !== null && $v !== '');
        }

        $out = []; $labels = [];
        // party
        if (!empty($fields['party'])) {
            $p = self::match('ledgers l JOIN ledger_groups g ON g.id = l.group_id', "g.name = 'Sundry Creditors'", (string)$fields['party']);
            if ($p) { $out['party_ledger_id'] = (int)$p['id']; $labels['Party'] = $p['name']; }
            else $labels['Party'] = $fields['party'] . ' (new - not in ledgers)';
        }
        // commodity + grade -> raw stock item
        // "FAQ urad", "Nadu orid", "ulundu SQ": commodity and grade often come together; Tally names say "Orid".
        $said = mb_strtolower(trim(($fields['commodity'] ?? '') . ' ' . ($fields['grade'] ?? '')) ?: 'urad');
        $commodity = preg_match('/urad|orid|ulundu|uzhundu|black matpe/', $said) ? 'urad' : (preg_match('/toor|thuvaram|tur\b/', $said) ? 'toor' : (preg_match('/moong|pasi|green gram/', $said) ? 'moong' : trim(preg_replace('/\b(faq|sq|nadu|machine|cleaned)\b/', '', $said))));
        $grade = preg_match('/\b(faq|sq|nadu)\b/', $said, $gm) ? $gm[1] : (string)($fields['grade'] ?? '');
        $item = DB::one("SELECT id, name FROM stock_items WHERE kind = 'raw' AND is_active AND commodity ILIKE ?
                          ORDER BY (COALESCE(grade, '') ILIKE ? OR name ILIKE ?) DESC, id LIMIT 1", [$commodity, $grade ?: '-', $grade ? "%$grade%" : '-']);
        if ($item) { $out['item_id'] = (int)$item['id']; $labels['Commodity'] = $item['name']; }
        if (isset($fields['qty_kg'])) { $out['qty_kg'] = (float)$fields['qty_kg']; $labels['Quantity'] = number_format((float)$fields['qty_kg']) . ' kg'; }
        if (isset($fields['rate_input'])) {
            $unit = in_array($fields['rate_unit'] ?? 'kg', ['kg', 'qtl', 'mt'], true) ? ($fields['rate_unit'] ?? 'kg') : 'kg';
            if ($unit === 'kg' && (float)$fields['rate_input'] > 1000) $unit = 'qtl';
            $out['rate_input'] = (float)$fields['rate_input']; $out['rate_unit'] = $unit;
            $labels['Rate'] = '₹' . $fields['rate_input'] . ' / ' . $unit . ($unit !== 'kg' ? ' = ₹' . round(Fmt::ratePerKg((float)$fields['rate_input'], $unit), 2) . '/kg' : '');
        }
        if (!empty($fields['payment_terms'])) { $out['payment_terms'] = $fields['payment_terms']; $labels['Payment'] = ucfirst(str_replace('_', ' ', $fields['payment_terms'])); }
        // Broker: by the name given, else any known broker named anywhere in the message ("Ravi from SMI Brokers").
        $b = !empty($fields['broker']) ? self::match('ledgers l', 'l.is_broker', (string)$fields['broker']) : null;
        if (!$b && $text !== '') {
            foreach (DB::all('SELECT id, name FROM ledgers WHERE is_broker AND is_active') as $br) {
                if (preg_match('/\b' . preg_quote($br['name'], '/') . '\b/i', $text)) { $b = $br; break; }
            }
        }
        if ($b) { $out['broker_ledger_id'] = (int)$b['id']; $labels['Broker'] = $b['name']; }
        elseif (!empty($fields['broker'])) $labels['Broker'] = $fields['broker'] . ' (new)';
        if (!empty($fields['party']) && empty($out['party_ledger_id'])) $out['new_party'] = (string)$fields['party'];
        if (!empty($fields['delivery_place'])) { $out['delivery_place'] = $fields['delivery_place']; $labels['Delivery terms'] = $fields['delivery_place'] === 'spot' ? 'Spot' : 'Theni delivery'; }
        if (isset($fields['cd_percent'])) { $out['cd_percent'] = (float)$fields['cd_percent']; $labels['Cash discount'] = $fields['cd_percent'] . '%'; }
        $out['source'] = 'voice' === ($a['source'] ?? '') ? 'voice' : 'agent';
        if ($out['qty_kg'] ?? null) $labels['Value'] = isset($out['rate_input']) ? Fmt::inr($out['qty_kg'] * Fmt::ratePerKg($out['rate_input'], $out['rate_unit'])) : null;

        return ['fields' => $out, 'labels' => array_filter($labels), 'missing' => Purchase::missing($out), 'source' => $source,
                'options' => [
                    'payment_terms' => ['advance', 'against_lr', 'cad', 'credit'],
                    'delivery_place' => ['theni', 'spot'],
                    'cd_percent' => [0, 1, 2, 3],
                    'parties' => DB::all("SELECT l.id, l.name FROM ledgers l JOIN ledger_groups g ON g.id = l.group_id WHERE g.name = 'Sundry Creditors' AND l.is_active ORDER BY l.name LIMIT 200"),
                    'items' => DB::all("SELECT id, name FROM stock_items WHERE kind = 'raw' AND is_active ORDER BY name"),
                    'brokers' => DB::all("SELECT id, name FROM ledgers WHERE is_broker AND is_active ORDER BY name"),
                ]];
    }

    private static function match(string $from, string $where, string $name): ?array
    {
        return DB::one("SELECT l.id, l.name FROM $from WHERE $where AND l.is_active
                         AND (l.name ILIKE '%' || ? || '%' OR l.party_name ILIKE '%' || ? || '%' OR similarity(l.name, ?) > 0.3)
                         ORDER BY similarity(l.name, ?) DESC LIMIT 1", [$name, $name, $name, $name]);
    }

    private static function jsonOnly(string $s): string
    {
        $s = trim($s);
        if (preg_match('/\{.*\}/s', $s, $m)) return $m[0];
        return $s;
    }

    private const EXTRACT = <<<TXT
Extract a pulses purchase deal from a broker call or message (Tamil, Tanglish or English) for an urad dal mill.
Return only JSON with these keys when present: party, commodity (urad|toor|moong), grade (FAQ|SQ|Nadu|Machine cleaned),
qty_kg (number; 1 ton = 1000 kg, 1 quintal = 100 kg, 1 box = 25 tons, 1 bag = 50 kg unless told), rate_input (number as said),
rate_unit (kg|qtl|mt), payment_terms (advance|against_lr|cad|credit), delivery_place (theni|spot), cd_percent, broker.
Codes like PARTY_07 are names: copy them unchanged. Omit keys you are not sure of.
TXT;
}
