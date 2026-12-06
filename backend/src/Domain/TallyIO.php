<?php
declare(strict_types=1);

namespace App\Domain;

use App\Core\Audit;
use App\Core\DB;
use App\Core\HttpError;

/**
 * Import and export in Tally's own shapes, so the mill can move data both ways for as long as it wants:
 *  - Export: Day Book vouchers and ledger masters as Tally XML (Gateway of Tally > Import Data), or CSV for Excel.
 *  - Import: ledgers and stock items from Excel/CSV rows (parsed in the browser) or a Tally masters XML export.
 * Every import runs as a preview first; nothing is written until the preview is confirmed.
 */
final class TallyIO
{
    // ── Export ────────────────────────────────────────────────────────────────

    private static function x(?string $v): string { return htmlspecialchars((string)$v, ENT_XML1 | ENT_QUOTES, 'UTF-8'); }

    /** Tally amounts: debit is negative with ISDEEMEDPOSITIVE Yes; our books store + Dr / − Cr. */
    private static function amt(float $ours): string { return number_format(-$ours, 2, '.', ''); }

    public static function vouchersXml(string $from, string $to): string
    {
        $company = (string)DB::value('SELECT name FROM company WHERE id = 1');
        $vs = DB::all("SELECT v.*, t.name AS type, l.name AS party FROM vouchers v JOIN voucher_types t ON t.id = v.voucher_type_id
                        LEFT JOIN ledgers l ON l.id = v.party_ledger_id WHERE v.voucher_date BETWEEN ? AND ? AND v.status = 'active' ORDER BY v.voucher_date, v.id", [$from, $to]);
        $out = [];
        foreach ($vs as $v) {
            $entries = DB::all('SELECT e.*, l.name AS ledger FROM voucher_entries e JOIN ledgers l ON l.id = e.ledger_id WHERE e.voucher_id = ? ORDER BY e.sort', [$v['id']]);
            $moves = DB::all('SELECT m.*, i.name AS item, g.name AS godown, u.name AS unit FROM stock_moves m JOIN stock_items i ON i.id = m.item_id
                               JOIN godowns g ON g.id = m.godown_id JOIN units u ON u.id = i.unit_id WHERE m.voucher_id = ?', [$v['id']]);
            $x = '  <TALLYMESSAGE xmlns:UDF="TallyUDF">' . "\n";
            $x .= '   <VOUCHER VCHTYPE="' . self::x($v['type']) . '" ACTION="Create">' . "\n";
            $x .= '    <DATE>' . str_replace('-', '', $v['voucher_date']) . "</DATE>\n";
            $x .= '    <VOUCHERTYPENAME>' . self::x($v['type']) . "</VOUCHERTYPENAME>\n";
            $x .= '    <VOUCHERNUMBER>' . self::x($v['voucher_no']) . "</VOUCHERNUMBER>\n";
            if ($v['party']) $x .= '    <PARTYLEDGERNAME>' . self::x($v['party']) . "</PARTYLEDGERNAME>\n";
            if ($v['supplier_inv_no']) $x .= '    <REFERENCE>' . self::x($v['supplier_inv_no']) . "</REFERENCE>\n";
            if ($v['narration']) $x .= '    <NARRATION>' . self::x($v['narration']) . "</NARRATION>\n";
            foreach ($moves as $m) {
                $qty = rtrim(rtrim(number_format((float)$m['bags'], 3, '.', ''), '0'), '.') . ' ' . $m['unit'];
                $x .= "    <ALLINVENTORYENTRIES.LIST>\n";
                $x .= '     <STOCKITEMNAME>' . self::x($m['item']) . "</STOCKITEMNAME>\n";
                $x .= '     <ISDEEMEDPOSITIVE>' . ((int)$m['direction'] > 0 ? 'Yes' : 'No') . "</ISDEEMEDPOSITIVE>\n";
                $x .= "     <ACTUALQTY>$qty</ACTUALQTY>\n     <BILLEDQTY>$qty</BILLEDQTY>\n";
                if ((float)$m['value']) $x .= '     <AMOUNT>' . self::amt((int)$m['direction'] * (float)$m['value']) . "</AMOUNT>\n";
                $x .= '     <BATCHALLOCATIONS.LIST><GODOWNNAME>' . self::x($m['godown']) . "</GODOWNNAME><ACTUALQTY>$qty</ACTUALQTY><BILLEDQTY>$qty</BILLEDQTY></BATCHALLOCATIONS.LIST>\n";
                $x .= "    </ALLINVENTORYENTRIES.LIST>\n";
            }
            foreach ($entries as $e) {
                $a = (float)$e['amount'];
                $x .= "    <ALLLEDGERENTRIES.LIST>\n";
                $x .= '     <LEDGERNAME>' . self::x($e['ledger']) . "</LEDGERNAME>\n";
                $x .= '     <ISDEEMEDPOSITIVE>' . ($a > 0 ? 'Yes' : 'No') . "</ISDEEMEDPOSITIVE>\n";
                $x .= '     <AMOUNT>' . self::amt($a) . "</AMOUNT>\n";
                if ($e['bill_ref_kind']) {
                    $kind = ['new' => 'New Ref', 'agst' => 'Agst Ref', 'advance' => 'Advance', 'on_account' => 'On Account'][$e['bill_ref_kind']] ?? 'On Account';
                    $x .= '     <BILLALLOCATIONS.LIST><NAME>' . self::x($e['bill_ref_no'] ?: 'On Account') . "</NAME><BILLTYPE>$kind</BILLTYPE><AMOUNT>" . self::amt($a) . "</AMOUNT></BILLALLOCATIONS.LIST>\n";
                }
                $x .= "    </ALLLEDGERENTRIES.LIST>\n";
            }
            $x .= "   </VOUCHER>\n  </TALLYMESSAGE>\n";
            $out[] = $x;
        }
        return self::envelope('Vouchers', $company, implode('', $out));
    }

    public static function ledgersXml(): string
    {
        $company = (string)DB::value('SELECT name FROM company WHERE id = 1');
        $rows = DB::all('SELECT l.*, g.name AS grp FROM ledgers l JOIN ledger_groups g ON g.id = l.group_id WHERE l.is_active ORDER BY l.name');
        $out = '';
        foreach ($rows as $l) {
            $out .= '  <TALLYMESSAGE xmlns:UDF="TallyUDF">' . "\n" . '   <LEDGER NAME="' . self::x($l['name']) . '" ACTION="Create">' . "\n";
            $out .= '    <NAME.LIST><NAME>' . self::x($l['name']) . "</NAME></NAME.LIST>\n";
            $out .= '    <PARENT>' . self::x($l['grp']) . "</PARENT>\n";
            $out .= '    <ISBILLWISEON>' . ($l['bill_wise'] ? 'Yes' : 'No') . "</ISBILLWISEON>\n";
            if ($l['gstin']) $out .= '    <PARTYGSTIN>' . self::x($l['gstin']) . "</PARTYGSTIN>\n";
            if ($l['pan']) $out .= '    <INCOMETAXNUMBER>' . self::x($l['pan']) . "</INCOMETAXNUMBER>\n";
            if ($l['state_name']) $out .= '    <LEDSTATENAME>' . self::x($l['state_name']) . "</LEDSTATENAME>\n";
            if ($l['phone']) $out .= '    <LEDGERPHONE>' . self::x($l['phone']) . "</LEDGERPHONE>\n";
            if ($l['email']) $out .= '    <EMAIL>' . self::x($l['email']) . "</EMAIL>\n";
            if ((float)$l['opening_balance']) $out .= '    <OPENINGBALANCE>' . self::amt((float)$l['opening_balance']) . "</OPENINGBALANCE>\n";
            $out .= "   </LEDGER>\n  </TALLYMESSAGE>\n";
        }
        return self::envelope('All Masters', $company, $out);
    }

    private static function envelope(string $report, string $company, string $messages): string
    {
        return "<ENVELOPE>\n <HEADER>\n  <TALLYREQUEST>Import Data</TALLYREQUEST>\n </HEADER>\n <BODY>\n  <IMPORTDATA>\n   <REQUESTDESC>\n"
            . "    <REPORTNAME>$report</REPORTNAME>\n    <STATICVARIABLES><SVCURRENTCOMPANY>" . self::x($company) . "</SVCURRENTCOMPANY></STATICVARIABLES>\n"
            . "   </REQUESTDESC>\n   <REQUESTDATA>\n$messages   </REQUESTDATA>\n  </IMPORTDATA>\n </BODY>\n</ENVELOPE>\n";
    }

    /** CSV that Excel opens directly (UTF-8 with BOM, Indian dates). */
    public static function csv(array $head, array $rows): string
    {
        $f = fopen('php://temp', 'w+');
        fwrite($f, "\xEF\xBB\xBF");
        fputcsv($f, $head, ',', '"', '');
        // Text that starts with = + - @ would run as a formula in Excel: prefix it with ' (numbers stay numbers).
        $safe = fn($v) => is_string($v) && !is_numeric($v) && preg_match('/^[=+\-@\t\r]/', $v) ? "'" . $v : $v;
        foreach ($rows as $r) fputcsv($f, array_map(fn($v) => is_bool($v) ? ($v ? 'Yes' : 'No') : $safe($v), $r), ',', '"', '');
        rewind($f);
        return (string)stream_get_contents($f);
    }

    public static function dayBookRows(string $from, string $to): array
    {
        return DB::all("SELECT to_char(v.voucher_date, 'DD-MM-YYYY') AS date, t.name AS voucher_type, v.voucher_no, l.name AS ledger,
                               CASE WHEN e.amount > 0 THEN e.amount END AS debit, CASE WHEN e.amount < 0 THEN -e.amount END AS credit,
                               e.bill_ref_no AS bill_ref, v.narration, v.via
                          FROM vouchers v JOIN voucher_types t ON t.id = v.voucher_type_id JOIN voucher_entries e ON e.voucher_id = v.id JOIN ledgers l ON l.id = e.ledger_id
                         WHERE v.voucher_date BETWEEN ? AND ? AND v.status = 'active' ORDER BY v.voucher_date, v.id, e.sort", [$from, $to]);
    }

    // ── Import ────────────────────────────────────────────────────────────────

    /** Tally masters XML (LEDGER elements) to plain rows. */
    public static function parseLedgersXml(string $xml): array
    {
        $prev = libxml_use_internal_errors(true);
        $doc = simplexml_load_string($xml, \SimpleXMLElement::class, LIBXML_NONET | LIBXML_NOCDATA);
        libxml_use_internal_errors($prev);
        if (!$doc) throw new HttpError('That file is not valid Tally XML', 422);
        $rows = [];
        foreach ($doc->xpath('//LEDGER') ?: [] as $l) {
            $name = trim((string)($l['NAME'] ?? '')) ?: trim((string)($l->{'NAME.LIST'}->NAME ?? ''));
            if ($name === '') continue;
            $ob = (string)($l->OPENINGBALANCE ?? '');
            $rows[] = ['name' => $name, 'group' => trim((string)$l->PARENT), 'gstin' => trim((string)($l->PARTYGSTIN ?? $l->GSTIN ?? '')),
                       'pan' => trim((string)($l->INCOMETAXNUMBER ?? '')), 'state' => trim((string)($l->LEDSTATENAME ?? $l->STATENAME ?? '')),
                       'phone' => trim((string)($l->LEDGERPHONE ?? '')), 'email' => trim((string)($l->EMAIL ?? '')),
                       'opening_balance' => $ob === '' ? null : -(float)$ob];
        }
        return $rows;
    }

    /** Header names people use in Excel, mapped to ours. */
    private const LEDGER_COLS = [
        'name' => ['name', 'ledger', 'ledger name', 'particulars', 'party', 'party name'],
        'group' => ['group', 'under', 'parent', 'ledger group'],
        'gstin' => ['gstin', 'gst no', 'gstin/uin', 'gst number'],
        'pan' => ['pan', 'pan no', 'it pan'],
        'phone' => ['phone', 'mobile', 'contact', 'phone no'],
        'email' => ['email', 'e-mail', 'mail'],
        'state' => ['state', 'state name'],
        'opening_balance' => ['opening_balance', 'opening', 'opening balance', 'op bal', 'op. balance'],
        'dr_cr' => ['dr/cr', 'drcr', 'type'],
    ];
    private const ITEM_COLS = [
        'name' => ['name', 'item', 'stock item', 'item name', 'particulars'],
        'group' => ['group', 'under', 'stock group'],
        'unit' => ['unit', 'uom', 'units'],
        'hsn' => ['hsn', 'hsn/sac', 'hsn code'],
        'gst_rate' => ['gst', 'gst rate', 'gst %', 'tax rate'],
        'kind' => ['kind', 'type'],
    ];

    private static function pick(array $row, array $cols): array
    {
        $norm = [];
        foreach ($row as $k => $v) $norm[strtolower(trim((string)$k))] = is_string($v) ? trim($v) : $v;
        $out = [];
        foreach ($cols as $key => $names) {
            foreach ($names as $n) if (array_key_exists($n, $norm) && $norm[$n] !== '' && $norm[$n] !== null) { $out[$key] = $norm[$n]; break; }
        }
        return $out;
    }

    private static function money(mixed $v): ?float
    {
        if ($v === null || $v === '') return null;
        if (is_numeric($v)) return (float)$v;
        $s = strtolower((string)$v);
        $neg = str_contains($s, 'cr') || str_starts_with(trim($s), '-') || str_starts_with(trim($s), '(');
        $n = (float)preg_replace('/[^0-9.]/', '', $s);
        return $neg ? -$n : $n;
    }

    /** Preview (dry run) or apply a ledger import. Each row gets an action: create, update, skip or error. */
    public static function importLedgers(array $rows, bool $apply): array
    {
        $groups = array_column(DB::all('SELECT id, name FROM ledger_groups'), 'id', 'name');
        $lower = array_change_key_case($groups);
        $result = [];
        $work = function () use ($rows, $apply, $lower, &$result) {
            foreach ($rows as $i => $raw) {
                $r = self::pick($raw, self::LEDGER_COLS);
                $name = trim((string)($r['name'] ?? ''));
                if ($name === '') { $result[] = ['row' => $i + 1, 'action' => 'skip', 'name' => '', 'note' => 'No ledger name']; continue; }
                $gid = $lower[strtolower(trim((string)($r['group'] ?? '')))] ?? null;
                $ob = self::money($r['opening_balance'] ?? null);
                if ($ob !== null && isset($r['dr_cr']) && stripos((string)$r['dr_cr'], 'cr') !== false) $ob = -abs($ob);
                $gstin = strtoupper(preg_replace('/\s+/', '', (string)($r['gstin'] ?? '')));
                if ($gstin !== '' && !preg_match('/^\d{2}[A-Z]{5}\d{4}[A-Z][A-Z\d]Z[A-Z\d]$/', $gstin)) { $result[] = ['row' => $i + 1, 'action' => 'error', 'name' => $name, 'note' => "GSTIN $gstin does not look right"]; continue; }
                $pan = strtoupper(trim((string)($r['pan'] ?? ''))) ?: ($gstin ? substr($gstin, 2, 10) : '');
                $have = DB::one('SELECT * FROM ledgers WHERE lower(name) = lower(?)', [$name]);
                if (!$have && !$gid) { $result[] = ['row' => $i + 1, 'action' => 'error', 'name' => $name, 'note' => 'Unknown group "' . ($r['group'] ?? '') . '"']; continue; }
                [$place, $party] = str_contains($name, ' - ') ? array_map('trim', explode(' - ', $name, 2)) : [null, $name];
                $data = array_filter(['group_id' => $gid, 'gstin' => $gstin ?: null, 'pan' => $pan ?: null, 'phone' => $r['phone'] ?? null, 'email' => $r['email'] ?? null,
                                      'state_name' => $r['state'] ?? null, 'opening_balance' => $ob], fn($v) => $v !== null && $v !== '');
                if ($have) {
                    // Only what is different; numbers compared as numbers.
                    $data = array_filter($data, fn($v, $k) => is_numeric($v) && is_numeric($have[$k] ?? null) ? abs((float)$v - (float)$have[$k]) > 0.004 : (string)$v !== (string)($have[$k] ?? ''), ARRAY_FILTER_USE_BOTH);
                    if (!$data) { $result[] = ['row' => $i + 1, 'action' => 'skip', 'name' => $name, 'note' => 'No change']; continue; }
                    $labels = ['group_id' => 'group', 'gstin' => 'GSTIN', 'pan' => 'PAN', 'phone' => 'phone', 'email' => 'email', 'state_name' => 'state', 'opening_balance' => 'opening balance'];
                    $result[] = ['row' => $i + 1, 'action' => 'update', 'name' => $name, 'note' => 'Changes ' . implode(', ', array_map(fn($k) => $labels[$k] ?? $k, array_keys($data)))];
                    if ($apply && $data) DB::update('ledgers', (int)$have['id'], $data);
                } else {
                    $result[] = ['row' => $i + 1, 'action' => 'create', 'name' => $name, 'note' => $r['group'] ?? ''];
                    if ($apply) DB::insert('ledgers', $data + ['name' => $name, 'place' => $place, 'party_name' => $party,
                        'bill_wise' => in_array($r['group'] ?? '', ['Sundry Creditors', 'Sundry Debtors'], true)]);
                }
            }
        };
        $apply ? DB::tx($work) : $work();
        if ($apply) Audit::log('import', 'ledgers', null, null, ['rows' => count($rows), 'summary' => self::summary($result)]);
        return ['applied' => $apply, 'summary' => self::summary($result), 'rows' => $result];
    }

    public static function importItems(array $rows, bool $apply): array
    {
        $groups = array_change_key_case(array_column(DB::all('SELECT id, name FROM stock_groups'), 'id', 'name'));
        $units = array_change_key_case(array_column(DB::all('SELECT id, name FROM units'), 'id', 'name'));
        $kg = $units['kgs'] ?? null;
        $result = [];
        $work = function () use ($rows, $apply, $groups, $units, $kg, &$result) {
            foreach ($rows as $i => $raw) {
                $r = self::pick($raw, self::ITEM_COLS);
                $name = trim((string)($r['name'] ?? ''));
                if ($name === '') { $result[] = ['row' => $i + 1, 'action' => 'skip', 'name' => '', 'note' => 'No item name']; continue; }
                $unit = $units[strtolower((string)($r['unit'] ?? 'bag'))] ?? $units['bag'] ?? null;
                if (!$unit) { $result[] = ['row' => $i + 1, 'action' => 'error', 'name' => $name, 'note' => 'Unknown unit']; continue; }
                $n = strtolower($name);
                // Tally item names carry the bag size and kind: "50kgs Faq Orid", "30kgs Orid Dhall (Split)".
                $pack = preg_match('/(\d+(?:\.\d+)?)\s*kgs?\b/', $n, $m) ? (float)$m[1] : null;
                $kind = strtolower((string)($r['kind'] ?? '')) ?: (preg_match('/dhall|dal\b/', $n) ? (preg_match('/split|husk|dust|kurunai|thavudu|pattai/', $n) ? 'byproduct' : 'finished')
                         : (preg_match('/husk|dust|kurunai|thavudu|pattai/', $n) ? 'byproduct' : (preg_match('/bag|cover|gunny/', $n) && !preg_match('/orid|urad|toor|moong/', $n) ? 'packing' : 'raw')));
                $commodity = preg_match('/orid|urad|ulundu/', $n) ? 'urad' : (preg_match('/toor|thuvaram/', $n) ? 'toor' : (preg_match('/moong|pasi/', $n) ? 'moong' : 'other'));
                $have = DB::value('SELECT id FROM stock_items WHERE lower(name) = lower(?)', [$name]);
                if ($have) { $result[] = ['row' => $i + 1, 'action' => 'skip', 'name' => $name, 'note' => 'Already exists']; continue; }
                $result[] = ['row' => $i + 1, 'action' => 'create', 'name' => $name, 'note' => "$kind · $commodity" . ($pack ? " · {$pack} kg bag" : '')];
                if ($apply) DB::insert('stock_items', ['name' => $name, 'kind' => in_array($kind, ['raw', 'finished', 'byproduct', 'packing', 'trading'], true) ? $kind : 'trading',
                    'commodity' => $commodity, 'pack_kg' => $pack, 'unit_id' => $unit, 'alt_unit_id' => $kg, 'hsn' => $r['hsn'] ?? null,
                    'gst_rate' => isset($r['gst_rate']) ? (float)$r['gst_rate'] : 0, 'stock_group_id' => $groups[strtolower((string)($r['group'] ?? ''))] ?? null]);
            }
        };
        $apply ? DB::tx($work) : $work();
        if ($apply) Audit::log('import', 'stock_items', null, null, ['rows' => count($rows), 'summary' => self::summary($result)]);
        return ['applied' => $apply, 'summary' => self::summary($result), 'rows' => $result];
    }

    private static function summary(array $result): array
    {
        $s = ['create' => 0, 'update' => 0, 'skip' => 0, 'error' => 0];
        foreach ($result as $r) $s[$r['action']]++;
        return $s;
    }
}
