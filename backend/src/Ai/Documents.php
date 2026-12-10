<?php
declare(strict_types=1);

namespace App\Ai;

use App\Core\Audit;
use App\Core\Auth;
use App\Core\DB;
use App\Core\Fmt;
use App\Core\HttpError;
use App\Core\Rules;
use App\Core\V;
use App\Domain\Bank;
use App\Domain\Loads;
use App\Domain\Purchase;

/**
 * Lorry documents: store privately, read with the routed OCR model, redact identity numbers,
 * match to a lorry and deal, then run the cross-checks.
 */
final class Documents
{
    private const TYPES = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp', 'application/pdf' => 'pdf',
        'audio/ogg' => 'ogg', 'audio/mpeg' => 'mp3', 'audio/mp4' => 'm4a', 'audio/wav' => 'wav', 'audio/webm' => 'webm'];
    private const MAX_BYTES = 15 * 1024 * 1024;

    public static function upload(array $file, ?int $loadId, ?int $poId, string $source = 'upload', ?string $docType = null): array
    {
        if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) throw new HttpError('Upload failed', 422);
        if ($file['size'] > self::MAX_BYTES) throw new HttpError('File is larger than 15 MB', 422);
        $mime = self::sniff($file['tmp_name']);
        if (!isset(self::TYPES[$mime])) throw new HttpError('Only photos (JPG, PNG, WebP), PDF files and voice notes (OGG, OPUS, M4A, MP3, WAV, WebM)', 422);
        if ($docType === 'bank_statement') {
            self::bankAccess($docType);
            if (str_starts_with($mime, 'audio/')) throw new HttpError('Choose a PDF, JPG, PNG or WebP statement.', 422);
        }
        $sha = hash_file('sha256', $file['tmp_name']);
        if ($dup = DB::one('SELECT id, doc_type, status FROM documents WHERE sha256 = ? AND page_no IS NULL', [$sha])) {
            if ($docType === 'bank_statement' && $dup['doc_type'] !== $docType) {
                throw new HttpError('This file is already stored with the purchase documents. Choose the bank statement file.', 409);
            }
            if ($docType === 'bank_statement' && $dup['status'] !== 'read') return self::read((int)$dup['id']);
            return ['duplicate' => true] + self::get((int)$dup['id']);
        }
        $rel = 'docs/' . date('Y/m') . "/$sha." . self::TYPES[$mime];
        $abs = storage_path($rel);
        if (!is_dir(dirname($abs))) mkdir(dirname($abs), 0750, true);
        if (!move_uploaded_file($file['tmp_name'], $abs) && !rename($file['tmp_name'], $abs)) throw new HttpError('Could not store the file', 500);
        $audio = str_starts_with($mime, 'audio/');
        $id = DB::insert('documents', ['load_id' => $loadId, 'po_id' => $poId, 'file_path' => $rel, 'original_name' => mb_substr((string)$file['name'], 0, 200),
            'mime' => $mime, 'size_bytes' => (int)$file['size'], 'sha256' => $sha, 'source' => $source, 'uploaded_by' => Auth::id()]
            + ($docType || $audio ? ['doc_type' => $docType ?? 'voice_note'] : []));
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
        self::bankAccess($doc['doc_type']);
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
        $d = DB::one('SELECT id, po_id, load_id, doc_type, original_name, mime, status, fields, confidence, error, page_no, parent_id, created_at,
            match_status, match_reason FROM documents WHERE id = ?', [$id])
            ?? throw new HttpError('Document not found', 404);
        self::bankAccess($d['doc_type']);
        $d['fields'] = $d['fields'] ? json_decode($d['fields'], true) : null;
        return Auth::seesMoney() ? $d : Purchase::withoutMoney($d);
    }

    public static function path(int $id): array
    {
        $d = DB::one('SELECT file_path, mime, original_name, doc_type FROM documents WHERE id = ?', [$id]) ?? throw new HttpError('Document not found', 404);
        self::bankAccess($d['doc_type']);
        return [storage_path($d['file_path']), $d['mime'], $d['original_name']];
    }

    /** OCR one stored file (a PDF bundle becomes one child document per page). */
    public static function read(int $id): array
    {
        $doc = DB::one('SELECT * FROM documents WHERE id = ?', [$id]) ?? throw new HttpError('Document not found', 404);
        self::bankAccess($doc['doc_type']);
        if ($doc['doc_type'] === 'bank_statement') return self::readBankStatement($doc);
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
        return DB::tx(fn() => self::saveRead($doc, $docs, $res['model']['label'] ?? null));
    }

    private static function bankAccess(?string $type): void
    {
        if ($type === 'bank_statement' && !Auth::seesMoney()) throw new HttpError('Document not found', 404);
    }

    private static function readBankStatement(array $doc): array
    {
        $id = (int)$doc['id'];
        if ($doc['status'] === 'read') return self::get($id);
        DB::update('documents', $id, ['status' => 'reading', 'error' => null]);
        try {
            $bytes = file_get_contents(storage_path($doc['file_path']));
            if ($bytes === false) throw new HttpError('The stored file is missing. Choose another copy of the statement.', 422);
            $media = $doc['mime'] === 'application/pdf' ? 'pdf' : 'image';
            $response = ModelRouter::call('ocr_document', [
                'system' => [['text' => self::BANK_PROMPT, 'cache' => true]],
                'messages' => [['role' => 'user', 'parts' => [
                    [$media => ['mime' => $doc['mime'], 'b64' => base64_encode($bytes)]],
                    ['text' => 'Read all the statement pages in order.'],
                ]]],
                'json' => true, 'max_tokens' => 16000,
            ], ['vision' => true], null, Auth::id(), privateDocument: true);
            $json = json_decode(preg_match('/\{.*\}/s', $response['text'], $m) ? $m[0] : $response['text'], true, flags: JSON_BIGINT_AS_STRING);
            $pages = is_array($json['pages'] ?? null) ? $json['pages'] : [];
            $numbers = array_map(fn($page) => (int)($page['page'] ?? 0), $pages);
            sort($numbers);
            if (!$numbers || count($numbers) !== (int)($json['page_count'] ?? 0) || $numbers !== range(1, count($numbers))) {
                throw new HttpError('Some statement pages could not be read. Try a shorter PDF, clearer scans or Excel or CSV.', 422);
            }
            $rows = Bank::ocrRows($json);
            if (!$rows) throw new HttpError('No statement rows could be read. Try a clearer scan or use Excel or CSV.', 422);
            DB::tx(function () use ($id, $rows) {
                DB::update('documents', $id, ['fields' => ['rows' => $rows], 'status' => 'read', 'error' => null]);
                Audit::log('read', 'document', $id, null, ['rows' => count($rows)]);
            });
        } catch (HttpError $e) {
            $error = $e->status === 422 ? $e->getMessage()
                : 'Statement reading is unavailable. Ask the owner to check the production document reader, or use Excel or CSV.';
            DB::update('documents', $id, ['status' => 'failed', 'error' => $error]);
        }
        return self::get($id);
    }

    private const BANK_PROMPT = <<<'TXT'
Transcribe the transaction tables of this bank statement. Return only JSON in this shape:
{"page_count":1,"pages":[{"page":1,"rows":[{"date":"YYYY-MM-DD","description":"","ref":"","debit":"","credit":"","balance":""}]}]}
Give the total physical page count and use one entry per physical page, with an empty rows list for pages without
transactions. Keep rows in printed order, including opening and closing balance rows. Read every
transaction once. Keep the transaction reference, cheque number or UTR as text, including leading zeros. Remove bank
account numbers and personal identity numbers from descriptions, but keep party names and transfer details. Use decimal
amounts without commas and signed balances (negative for debit balances). Use an empty string for unreadable or blank
cells. Do not infer missing amounts or repeat page headers.
TXT;

    private static function saveRead(array $doc, array $docs, ?string $model): array
    {
        $id = (int)$doc['id'];
        $first = true;
        $pages = [];
        foreach ($docs as $i => $d) {
            $fields = self::redact(self::normalise((array)($d['fields'] ?? [])));
            $type = in_array($d['doc_type'] ?? '', self::DOC_TYPES, true) ? $d['doc_type'] : 'other';
            if ($first && count($docs) === 1) {
                DB::exec("UPDATE documents SET doc_type = ?, fields = ?, confidence = ?, status = 'read', error = NULL WHERE id = ?",
                    [$type, json_encode($fields, JSON_UNESCAPED_UNICODE), (float)($d['confidence'] ?? 0.8), $id]);
                $targetId = $id;
            } else {
                if ($first) DB::exec("UPDATE documents SET status = 'read', doc_type = 'other', fields = NULL, match_status = NULL, match_reason = NULL WHERE id = ?", [$id]);
                $page = (int)($d['page'] ?? $i + 1);
                $targetId = DB::value('SELECT id FROM documents WHERE parent_id = ? AND page_no = ?', [$id, $page]);
                $row = ['doc_type' => $type, 'status' => 'read', 'fields' => $fields, 'confidence' => (float)($d['confidence'] ?? 0.8)];
                if ($targetId) {
                    DB::update('documents', (int)$targetId, $row);
                } else {
                    $targetId = DB::insert('documents', $row + ['parent_id' => $id, 'load_id' => $doc['load_id'], 'po_id' => $doc['po_id'],
                        'file_path' => $doc['file_path'], 'original_name' => $doc['original_name'], 'mime' => $doc['mime'], 'sha256' => $doc['sha256'],
                        'page_no' => $page, 'uploaded_by' => $doc['uploaded_by']]);
                }
            }
            $first = false;
            $pages[] = ['id' => (int)$targetId, 'type' => $type, 'fields' => $fields];
        }
        // A bill can establish the lorry for other pages in the same upload.
        $priority = ['bill_of_supply' => 0, 'tax_invoice' => 0, 'proforma' => 1];
        usort($pages, fn($a, $b) => ($priority[$a['type']] ?? 2) <=> ($priority[$b['type']] ?? 2));
        $touched = [];
        foreach ($pages as $page) {
            $loadId = self::matchRead($page['id']);
            if ($loadId) {
                $touched[$loadId] = true;
            }
            if ($page['type'] === 'material_report') self::saveQuality($page['fields'], $loadId, $page['id']);
        }
        foreach (array_keys($touched) as $lid) Loads::crossCheck($lid);
        return self::get($id) + ['children' => DB::all('SELECT id, doc_type, page_no, load_id FROM documents WHERE parent_id = ? ORDER BY page_no', [$id]),
                                 'loads' => array_keys($touched), 'model' => $model];
    }

    /** Assign the stored OCR result. The caller checks the affected lorries after processing all pages. */
    public static function matchRead(int $id): ?int
    {
        return DB::tx(function () use ($id) {
            $doc = DB::one('SELECT id, load_id, po_id, doc_type, fields, status FROM documents WHERE id = ? FOR UPDATE', [$id])
                ?? throw new HttpError('Document not found', 404);
            if ($doc['status'] !== 'read' || $doc['fields'] === null) return null;
            if ($doc['load_id']) {
                $load = DB::one('SELECT id, po_id FROM loads WHERE id = ? FOR UPDATE', [$doc['load_id']]);
                self::link($id, (int)$load['po_id'], (int)$load['id'], 'auto');
                return (int)$load['id'];
            }
            $f = json_decode($doc['fields'], true) ?: [];
            [$loadId, $reason] = self::matchLoad($f, $doc['doc_type'], $doc['po_id'] === null ? null : (int)$doc['po_id']);
            if ($loadId) {
                self::link($id, (int)DB::value('SELECT po_id FROM loads WHERE id = ?', [$loadId]), $loadId, 'auto');
            } else {
                DB::update('documents', $id, ['match_status' => 'unmatched', 'match_reason' => $reason]);
                Audit::log('unmatched', 'document', $id, null, ['reason' => $reason], 'auto');
            }
            return $loadId;
        });
    }

    private static function matchLoad(array $f, string $type, ?int $dealHint): array
    {
        $v = self::vehicle($f);
        if ($v === null) return [null, 'Lorry number was not read. Choose the existing lorry for this document.'];
        DB::value('SELECT pg_advisory_xact_lock(hashtext(?))', ["document-lorry:$v"]);
        $loads = DB::all('SELECT id, po_id FROM loads WHERE vehicle_no = ? AND status = ANY(?::text[]) ORDER BY id DESC FOR UPDATE',
            [$v, DB::arr(Loads::CHECKABLE)]);
        if (count(array_unique(array_column($loads, 'po_id'))) > 1) return [null, 'This lorry number appears on more than one deal. Choose the correct deal and lorry.'];
        if ($loads && ($dealHint === null || (int)$loads[0]['po_id'] === $dealHint)) return [(int)$loads[0]['id'], null];
        if ($loads) return [null, 'The lorry number matches a different deal. Choose the correct deal and lorry.'];
        if (!in_array($type, ['bill_of_supply', 'tax_invoice', 'proforma'], true)) return [null, 'No lorry waiting for this number. Choose a deal and lorry.'];

        $parties = !empty($f['seller_gstin']) ? DB::all('SELECT id FROM ledgers WHERE upper(gstin) = upper(?)', [$f['seller_gstin']]) : [];
        $seller = trim((string)($f['seller'] ?? ''));
        if (!$parties && $seller !== '') {
            $parties = DB::all('SELECT id FROM ledgers WHERE lower(name) = lower(?) OR lower(party_name) = lower(?)', [$seller, $seller]);
            if (!$parties) $parties = DB::all('SELECT id FROM ledgers WHERE strpos(lower(name), lower(?)) > 0', [$seller]);
        }
        if (count($parties) !== 1) return [null, count($parties) ? 'The supplier matches more than one Ledger. Choose the deal.' : 'The supplier was not identified. Choose the deal.'];

        $item = self::itemWords((string)($f['item'] ?? ''), (string)($f['grade'] ?? ''));
        $rate = is_numeric($f['rate_per_kg'] ?? null) ? (float)$f['rate_per_kg'] : null;
        if ($rate === null && $type === 'proforma' && is_numeric($f['rate'] ?? null) && in_array($f['rate_unit'] ?? null, ['kg', 'qtl', 'mt'], true)) {
            $rate = Fmt::ratePerKg((float)$f['rate'], $f['rate_unit']);
        }
        if (!$item || $rate === null || $rate <= 0) return [null, 'The item or bill rate was not read. Choose the deal.'];
        $kg = $type === 'proforma' ? Loads::proformaKg($f) : (is_numeric($f['kg'] ?? null) ? (float)$f['kg'] : null);
        $broker = strtolower(trim((string)($f['broker'] ?? '')));
        $tolerance = Rules::num('rate_tolerance_per_kg', 0);
        $deals = DB::all("SELECT p.id, p.item_id, p.broker_ledger_id, p.rate_per_kg, i.name, i.commodity, i.grade, b.name AS broker, b.party_name AS broker_party
            FROM purchase_orders p JOIN stock_items i ON i.id = p.item_id LEFT JOIN ledgers b ON b.id = p.broker_ledger_id
            WHERE p.party_ledger_id = ? AND p.status = 'open' AND (?::bigint IS NULL OR p.id = ?)
            ORDER BY p.order_date, p.id FOR UPDATE OF p", [$parties[0]['id'], $dealHint, $dealHint]);
        $candidates = [];
        foreach ($deals as $po) {
            if (round(abs((float)$po['rate_per_kg'] - $rate), 4) > $tolerance) continue;
            if ($broker !== '' && !in_array($broker, [strtolower((string)$po['broker']), strtolower((string)$po['broker_party'])], true)) continue;
            $nameWords = self::itemWords($po['name']);
            $grade = self::itemWords((string)$po['grade']);
            $itemWords = array_unique([...self::itemWords($po['commodity']), ...$grade]);
            if ($item !== $nameWords && (array_diff($itemWords, $item) || array_diff($item, $itemWords))) continue;
            if (array_diff($grade, $item)) continue;
            $left = (float)DB::value('SELECT qty_kg - billed_kg - pending_kg FROM po_progress WHERE po_id = ?', [$po['id']]);
            if ($left <= 0 || ($kg !== null && round($kg - $left, 3) > 0)) continue;
            $candidates[] = $po;
        }
        if (!$candidates) return [null, 'No open deal has the matching item, grade, rate, broker and available quantity. Choose the deal.'];
        $terms = array_unique(array_map(fn($p) => implode('/', [$p['item_id'], $p['broker_ledger_id'], $p['rate_per_kg']]), $candidates));
        if (count($terms) > 1) return [null, 'More than one deal fits, with different terms. Choose the correct deal.'];
        $load = Loads::create((int)$candidates[0]['id'], ['vehicle_no' => $v, 'origin_net_kg' => $kg > 0 ? $kg : null], 'auto');
        return [(int)$load['id'], null];
    }

    private static function itemWords(string ...$parts): array
    {
        $s = strtolower(implode(' ', $parts));
        $s = preg_replace('/\b(?:orid|urad|ulundu?|black\s+(?:matpe|gram))\b/', 'urad', $s);
        $s = preg_replace('/\b\d+(?:\.\d+)?\s*kgs?\b/', '', $s);
        $words = array_unique(preg_split('/[^a-z0-9]+/', $s, -1, PREG_SPLIT_NO_EMPTY));
        sort($words);
        return $words;
    }

    private static function vehicle(array $fields): ?string
    {
        try {
            return V::vehicle((string)($fields['vehicle_no'] ?? $fields['plate'] ?? ''));
        } catch (HttpError) {
            return null;
        }
    }

    private static function link(int $id, int $poId, int $loadId, string $via): void
    {
        DB::update('documents', $id, ['po_id' => $poId, 'load_id' => $loadId, 'match_status' => 'matched', 'match_reason' => null]);
        Audit::log('assign', 'document', $id, null, ['po_id' => $poId, 'load_id' => $loadId], $via);
    }

    public static function assign(int $id, int $poId, ?int $loadId): array
    {
        return DB::tx(function () use ($id, $poId, $loadId) {
            $d = DB::one('SELECT load_id, fields, match_status FROM documents WHERE id = ? FOR UPDATE', [$id])
                ?? throw new HttpError('Document not found', 404);
            if ($d['load_id'] || $d['match_status'] !== 'unmatched') throw new HttpError('Refresh the list and choose a document still waiting for a lorry', 409);
            if ($loadId === null) {
                $f = json_decode((string)$d['fields'], true) ?: [];
                $vehicle = self::vehicle($f) ?? throw new HttpError('Lorry number was not read. Choose an existing lorry.', 422);
                $load = Loads::create($poId, ['vehicle_no' => $vehicle]);
                $loadId = (int)$load['id'];
            } else {
                $load = DB::one('SELECT po_id, status FROM loads WHERE id = ? FOR UPDATE', [$loadId]);
                if (!$load || (int)$load['po_id'] !== $poId || !in_array($load['status'], Loads::CHECKABLE, true)) {
                    throw new HttpError('Choose a lorry that is still waiting on this deal', 409);
                }
            }
            self::link($id, $poId, $loadId, 'screen');
            Loads::crossCheck($loadId);
            return self::get($id);
        });
    }

    public static function unmatched(): array
    {
        $rows = DB::all("SELECT id, po_id, doc_type, original_name, page_no, match_reason, fields FROM documents
            WHERE match_status = 'unmatched' ORDER BY id DESC LIMIT 100");
        foreach ($rows as &$row) {
            $row['vehicle_no'] = self::vehicle(json_decode((string)$row['fields'], true) ?: []);
            unset($row['fields']);
        }
        return $rows;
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
        foreach (['bags', 'kg', 'net', 'gross', 'tare', 'amount', 'rate_per_kg', 'freight', 'qty', 'rate', 'handwritten_kg'] as $k) {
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
        'rc', 'gps_photo', 'mill_voucher', 'bank_page', 'material_report', 'purchase_register', 'settlement_sheet', 'other'];

    private const PROMPT = <<<TXT
You read purchase documents of Shri Amman Dhall Mill (Theni) for urad (black matpe) lorries. Photos may be rotated, faint, or show
several slips; a PDF may hold one document per page. Handwriting may be English or Tamil.
Return only JSON: {"documents":[{"page":1,"doc_type":"...","confidence":0.0-1.0,"fields":{...}}]}
doc_type and fields:
For bills and proformas, also include seller, seller_gstin, broker and grade when printed or handwritten.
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
