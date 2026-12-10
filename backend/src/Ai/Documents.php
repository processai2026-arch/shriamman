<?php
declare(strict_types=1);

namespace App\Ai;

use App\Core\Audit;
use App\Core\Auth;
use App\Core\DB;
use App\Core\HttpError;
use App\Domain\Loads;

/**
 * Lorry documents: store privately, read with the routed OCR model, redact identity numbers,
 * match to a lorry and deal (oldest open order of that party first), then run the cross-checks.
 */
final class Documents
{
    private const TYPES = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp', 'application/pdf' => 'pdf',
        'audio/ogg' => 'ogg', 'audio/mpeg' => 'mp3', 'audio/mp4' => 'm4a', 'audio/wav' => 'wav', 'audio/webm' => 'webm'];
    private const MAX_BYTES = 15 * 1024 * 1024;

    public static function upload(array $file, ?int $loadId, ?int $poId, string $source = 'upload'): array
    {
        if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) throw new HttpError('Upload failed', 422);
        if ($file['size'] > self::MAX_BYTES) throw new HttpError('File is larger than 15 MB', 422);
        $mime = self::sniff($file['tmp_name']);
        if (!isset(self::TYPES[$mime])) throw new HttpError('Only photos (JPG, PNG, WebP), PDF files and voice notes (OGG, OPUS, M4A, MP3, WAV, WebM)', 422);
        $sha = hash_file('sha256', $file['tmp_name']);
        if ($dup = DB::one('SELECT id, load_id FROM documents WHERE sha256 = ? AND page_no IS NULL', [$sha])) {
            return ['duplicate' => true] + self::get((int)$dup['id']);
        }
        $rel = 'docs/' . date('Y/m') . "/$sha." . self::TYPES[$mime];
        $abs = storage_path($rel);
        if (!is_dir(dirname($abs))) mkdir(dirname($abs), 0750, true);
        if (!move_uploaded_file($file['tmp_name'], $abs) && !rename($file['tmp_name'], $abs)) throw new HttpError('Could not store the file', 500);
        $audio = str_starts_with($mime, 'audio/');
        $id = DB::insert('documents', ['load_id' => $loadId, 'po_id' => $poId, 'file_path' => $rel, 'original_name' => mb_substr((string)$file['name'], 0, 200),
            'mime' => $mime, 'size_bytes' => (int)$file['size'], 'sha256' => $sha, 'source' => $source, 'uploaded_by' => Auth::id()] + ($audio ? ['doc_type' => 'voice_note'] : []));
        Audit::log('upload', 'document', $id, null, ['name' => $file['name'], 'mime' => $mime]);
        return $audio ? self::transcribe($id) : self::read($id);
    }

    private const VOICE_PROMPT = <<<TXT
This is a phone call recording or a voice note at Shri Amman Dhall Mill, an urad dal mill in Theni. People speak Tamil,
Tanglish or English, usually about buying urad (FAQ, SQ, Nadu) from parties through brokers.
1. Transcribe it faithfully. Write Tamil words in English letters (Tanglish). Numbers as digits (90.50, 120 ton, 3 percent).
2. Then one line starting "DEAL:" that states any purchase deal heard, in English: party, place, commodity and grade,
   quantity, rate and unit, payment terms, delivery (Theni delivery or spot), cash discount, broker. Write "DEAL: none" if there is no deal.
Reply with plain text only.
TXT;

    /** Voice note or call recording to text (Gemini hears Tamil). The transcript and the deal line are kept on the document. */
    public static function transcribe(int $id): array
    {
        $doc = DB::one('SELECT * FROM documents WHERE id = ?', [$id]) ?? throw new HttpError('Not found', 404);
        if (!str_starts_with((string)$doc['mime'], 'audio/')) throw new HttpError('Not a voice note', 422);
        if ($doc['status'] === 'read' && !empty($doc['fields'])) return self::get($id);
        DB::exec("UPDATE documents SET status = 'reading' WHERE id = ?", [$id]);
        try {
            $res = ModelRouter::call('voice_transcribe', [
                'system' => [['text' => self::VOICE_PROMPT, 'cache' => true]],
                'messages' => [['role' => 'user', 'parts' => [
                    ['audio' => ['mime' => $doc['mime'] === 'audio/webm' ? 'audio/webm' : $doc['mime'], 'b64' => base64_encode((string)file_get_contents(storage_path($doc['file_path'])))]],
                    ['text' => 'Transcribe this. File name: ' . $doc['original_name']],
                ]]],
                'meta' => ['file_name' => (string)$doc['original_name'], 'sha256' => $doc['sha256']],
            ], ['audio' => true], null, Auth::id());
        } catch (HttpError $e) {
            DB::exec("UPDATE documents SET status = 'failed', error = ? WHERE id = ?", [$e->getMessage(), $id]);
            throw $e;
        }
        $text = trim((string)$res['text']);
        $deal = null;
        if (preg_match('/^[\s*_#>-]*DEAL[\s*_]*:[\s*_]*(.+)$/mi', $text, $m)) { $deal = trim($m[1], " *_	"); $text = trim(preg_replace('/^[\s*_#>-]*DEAL[\s*_]*:.*$/mi', '', $text)); }
        if (strtolower((string)$deal) === 'none') $deal = null;
        DB::exec("UPDATE documents SET status = 'read', error = NULL, fields = ? WHERE id = ?",
            [json_encode(['transcript' => $text, 'deal' => $deal, 'model' => $res['model']['label'] ?? null], JSON_UNESCAPED_UNICODE), $id]);
        return self::get($id);
    }

    /** File type from its first bytes (never trust the name or the browser). */
    public static function sniff(string $path): string
    {
        $h = (string)file_get_contents($path, false, null, 0, 16);
        return match (true) {
            str_starts_with($h, "\xFF\xD8\xFF") => 'image/jpeg',
            str_starts_with($h, "\x89PNG\r\n\x1A\n") => 'image/png',
            str_starts_with($h, 'RIFF') && substr($h, 8, 4) === 'WEBP' => 'image/webp',
            str_starts_with($h, '%PDF-') => 'application/pdf',
            str_starts_with($h, 'OggS') => 'audio/ogg',                                   // WhatsApp voice notes (.ogg/.opus)
            str_starts_with($h, 'ID3') || (ord($h[0] ?? "\0") === 0xFF && (ord($h[1] ?? "\0") & 0xE0) === 0xE0) => 'audio/mpeg',
            substr($h, 4, 4) === 'ftyp' => 'audio/mp4',                                   // .m4a call recordings
            str_starts_with($h, 'RIFF') && substr($h, 8, 4) === 'WAVE' => 'audio/wav',
            str_starts_with($h, "\x1A\x45\xDF\xA3") => 'audio/webm',                      // browser recording
            default => '',
        };
    }

    public static function get(int $id): array
    {
        $d = DB::one('SELECT id, po_id, load_id, doc_type, original_name, mime, status, fields, confidence, error, page_no, parent_id, created_at FROM documents WHERE id = ?', [$id])
            ?? throw new HttpError('Document not found', 404);
        $d['fields'] = $d['fields'] ? json_decode($d['fields'], true) : null;
        return $d;
    }

    public static function path(int $id): array
    {
        $d = DB::one('SELECT file_path, mime, original_name FROM documents WHERE id = ?', [$id]) ?? throw new HttpError('Document not found', 404);
        return [storage_path($d['file_path']), $d['mime'], $d['original_name']];
    }

    /** OCR one stored file (a PDF bundle becomes one child document per page). */
    public static function read(int $id): array
    {
        $doc = DB::one('SELECT * FROM documents WHERE id = ?', [$id]) ?? throw new HttpError('Document not found', 404);
        if (str_starts_with((string)$doc['mime'], 'audio/')) return self::transcribe($id);
        DB::exec("UPDATE documents SET status = 'reading' WHERE id = ?", [$id]);
        $abs = storage_path($doc['file_path']);
        try {
            $res = ModelRouter::call('ocr_document', [
                'system' => [['text' => self::PROMPT, 'cache' => true]],
                'messages' => [['role' => 'user', 'parts' => [
                    ['image' => ['mime' => $doc['mime'], 'b64' => base64_encode((string)file_get_contents($abs))]],
                    ['text' => 'Read this. File name: ' . $doc['original_name']],
                ]]],
                'json' => true,
                'meta' => ['file_name' => (string)$doc['original_name'], 'sha256' => $doc['sha256']],
            ], ['vision' => true], null, Auth::id());
        } catch (HttpError $e) {
            DB::exec("UPDATE documents SET status = 'failed', error = ? WHERE id = ?", [$e->getMessage(), $id]);
            return self::get($id);
        }
        $json = json_decode(preg_match('/\{.*\}/s', $res['text'], $m) ? $m[0] : $res['text'], true);
        $docs = $json['documents'] ?? (isset($json['doc_type']) ? [$json] : []);
        if (!$docs) {
            DB::exec("UPDATE documents SET status = 'failed', error = 'Could not read this document' WHERE id = ?", [$id]);
            return self::get($id);
        }
        $first = true;
        $touched = [];
        foreach ($docs as $i => $d) {
            $fields = self::redact(self::normalise((array)($d['fields'] ?? [])));
            $type = in_array($d['doc_type'] ?? '', self::DOC_TYPES, true) ? $d['doc_type'] : 'other';
            if ($first && count($docs) === 1) {
                DB::exec("UPDATE documents SET doc_type = ?, fields = ?, confidence = ?, status = 'read', error = NULL WHERE id = ?",
                    [$type, json_encode($fields, JSON_UNESCAPED_UNICODE), (float)($d['confidence'] ?? 0.8), $id]);
                $targetId = $id;
            } else {
                if ($first) DB::exec("UPDATE documents SET status = 'read', doc_type = 'other' WHERE id = ?", [$id]);
                $targetId = DB::insert('documents', ['parent_id' => $id, 'load_id' => $doc['load_id'], 'po_id' => $doc['po_id'], 'doc_type' => $type,
                    'file_path' => $doc['file_path'], 'original_name' => $doc['original_name'], 'mime' => $doc['mime'], 'sha256' => $doc['sha256'],
                    'page_no' => (int)($d['page'] ?? $i + 1), 'status' => 'read', 'fields' => $fields, 'confidence' => (float)($d['confidence'] ?? 0.8), 'uploaded_by' => $doc['uploaded_by']]);
            }
            $first = false;
            $loadId = $doc['load_id'] ? (int)$doc['load_id'] : self::matchLoad($fields, $type);
            if ($loadId) {
                DB::exec('UPDATE documents SET load_id = ?, po_id = (SELECT po_id FROM loads WHERE id = ?) WHERE id = ?', [$loadId, $loadId, $targetId]);
                $touched[$loadId] = true;
            }
            if ($type === 'material_report') self::saveQuality($fields, $loadId, $targetId);
        }
        foreach (array_keys($touched) as $lid) Loads::crossCheck($lid);
        return self::get($id) + ['children' => DB::all('SELECT id, doc_type, page_no, load_id FROM documents WHERE parent_id = ? ORDER BY page_no', [$id]),
                                 'loads' => array_keys($touched), 'model' => $res['model']['label'] ?? null];
    }

    /** Finds the lorry by number; a new lorry of a known party fills that party's oldest open deal first. */
    private static function matchLoad(array $f, string $type): ?int
    {
        $v = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', (string)($f['vehicle_no'] ?? $f['plate'] ?? '')));
        if (strlen($v) < 6) return null;
        $id = DB::value("SELECT ld.id FROM loads ld JOIN purchase_orders p ON p.id = ld.po_id WHERE ld.vehicle_no = ? AND ld.status <> 'posted' ORDER BY ld.id DESC LIMIT 1", [$v]);
        if ($id) return (int)$id;
        if (!in_array($type, ['bill_of_supply', 'tax_invoice', 'proforma'], true)) return null;
        $party = null;
        if (!empty($f['seller_gstin'])) $party = DB::value('SELECT id FROM ledgers WHERE gstin = ?', [$f['seller_gstin']]);
        if (!$party && !empty($f['seller'])) $party = DB::value("SELECT id FROM ledgers WHERE name ILIKE '%' || ? || '%' OR party_name ILIKE '%' || ? || '%' LIMIT 1", [$f['seller'], $f['seller']]);
        if (!$party) return null;
        // oldest open order of this party that still has quantity left
        $po = DB::value("SELECT p.id FROM purchase_orders p JOIN po_progress pg ON pg.po_id = p.id WHERE p.party_ledger_id = ? AND p.status = 'open' AND pg.billed_kg < p.qty_kg ORDER BY p.order_date, p.id LIMIT 1", [$party]);
        if (!$po) return null;
        $l = Loads::create((int)$po, ['vehicle_no' => $v], 'auto');
        return (int)$l['id'];
    }

    private static function saveQuality(array $f, ?int $loadId, int $docId): void
    {
        $party = $loadId ? DB::value('SELECT p.party_ledger_id FROM loads ld JOIN purchase_orders p ON p.id = ld.po_id WHERE ld.id = ?', [$loadId]) : null;
        DB::insert('quality_checks', ['load_id' => $loadId, 'check_date' => $f['date'] ?? date('Y-m-d'), 'bill_no' => $f['bill_no'] ?? null,
            'party_ledger_id' => $party,
            'material_from' => $f['material_from'] ?? null, 'vehicle_no' => $f['vehicle_no'] ?? null, 'origin_kg' => $f['origin_kg'] ?? null,
            'theni_kg' => $f['theni_kg'] ?? null, 'mesh6_g' => $f['mesh6_g'] ?? null, 'mesh4_g' => $f['mesh4_g'] ?? null,
            'mesh_size_alt' => $f['mesh_size_alt'] ?? null, 'moisture_pct' => $f['moisture_pct'] ?? null, 'quality_notes' => $f['quality_notes'] ?? null,
            'outturn_min' => $f['outturn_min'] ?? null, 'outturn_max' => $f['outturn_max'] ?? null, 'document_id' => $docId]);
    }

    private static function normalise(array $f): array
    {
        foreach (['vehicle_no', 'plate'] as $k) if (!empty($f[$k])) $f[$k] = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', (string)$f[$k]));
        foreach (['bags', 'kg', 'net', 'gross', 'tare', 'amount', 'rate_per_kg', 'freight', 'qty', 'rate'] as $k) {
            if (isset($f[$k]) && is_string($f[$k])) $f[$k] = (float)str_replace([',', '₹', ' '], '', $f[$k]);
        }
        if (!empty($f['vehicles']) && is_array($f['vehicles'])) $f['vehicles'] = array_map(fn($v) => strtoupper(preg_replace('/[^A-Za-z0-9]/', '', (string)$v)), $f['vehicles']);
        return $f;
    }

    /** Aadhaar never stored; bank account kept as last 4 only. */
    private static function redact(array $f): array
    {
        unset($f['aadhaar'], $f['aadhaar_no']);
        foreach (['bank_account', 'account_no', 'acct_no'] as $k) if (!empty($f[$k])) $f[$k] = 'XXXX' . substr(preg_replace('/\D/', '', (string)$f[$k]), -4);
        array_walk_recursive($f, function (&$v) { if (is_string($v)) $v = preg_replace('/\b\d{4}\s?\d{4}\s?\d{4}\b/', 'XXXX XXXX XXXX', $v); });
        return $f;
    }

    private const DOC_TYPES = ['bill_of_supply', 'tax_invoice', 'proforma', 'origin_weighbridge', 'theni_weighbridge', 'lorry_receipt', 'declaration_194c',
        'rc', 'gps_photo', 'mill_voucher', 'bank_page', 'material_report', 'purchase_register', 'settlement_sheet', 'bank_statement', 'other'];

    private const PROMPT = <<<TXT
You read purchase documents of Shri Amman Dhall Mill (Theni) for urad (black matpe) lorries. Photos may be rotated, faint, or show
several slips; a PDF may hold one document per page. Handwriting may be English or Tamil.
Return only JSON: {"documents":[{"page":1,"doc_type":"...","confidence":0.0-1.0,"fields":{...}}]}
doc_type and fields:
- bill_of_supply / tax_invoice: bill_no, bill_date (YYYY-MM-DD), seller, seller_gstin, vehicle_no, item, hsn, bags, kg, rate_per_kg, amount
- proforma: proforma_no, date, vehicle_no (often in "Marks"), item, bags, qty, qty_unit (qtl|kg|mt), rate, rate_unit, amount, handwritten_kg, handwritten_amount
- origin_weighbridge (outside Theni, e.g. Chennai): vehicle_no, material, gross, tare, net, at (YYYY-MM-DD HH:MM), bags, bridge
- theni_weighbridge (Theni, e.g. Fores Bridges): vehicle_no, gross, tare, net, at, bridge
- lorry_receipt: lr_no, date, vehicle_no, transporter, from, to, weight_ton, freight, advance
- declaration_194c: declarant, pan, fy, vehicles (array)
- rc: vehicle_no, owner_name, regn_date
- gps_photo: plate, place, lat, lng, at
- mill_voucher: date, payee, vehicle_no, purpose, amount
- bank_page: holder, bank, ifsc, account_no
- material_report: date, bill_no, party, material_from, vehicle_no, origin_kg, theni_kg, mesh6_g, mesh4_g, mesh_size_alt, moisture_pct, quality_notes, outturn_min, outturn_max
  Keep both sample weights. When the printed 4-mesh size is struck out or changed, put the size actually used (e.g. 5) in mesh_size_alt and keep that row's weight in mesh4_g.
- settlement_sheet / purchase_register / other: key figures you can read
Numbers without commas. Never return Aadhaar numbers. Leave out what you cannot read; do not guess.
TXT;
}
