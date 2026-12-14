<?php
declare(strict_types=1);

namespace App\Ai;

use App\Ai\Providers\GeminiProvider;
use App\Core\Audit;
use App\Core\Auth;
use App\Core\DB;
use App\Core\Fmt;
use App\Core\HttpError;
use App\Core\Rules;
use App\Core\V;
use App\Domain\Bank;
use App\Domain\LoadEvidence;
use App\Domain\Loads;
use App\Domain\Purchase;
use App\Domain\PurchaseAdjustments;
use App\Domain\StaffKpi;

/**
 * Lorry documents: store privately, read with the routed OCR model, redact identity numbers,
 * match to a lorry and deal, then run the cross-checks.
 */
final class Documents
{
    private const TYPES = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp', 'application/pdf' => 'pdf',
        'audio/ogg' => 'ogg', 'audio/mpeg' => 'mp3', 'audio/mp4' => 'm4a', 'audio/wav' => 'wav', 'audio/webm' => 'webm',
        'video/mp4' => 'mp4', 'video/webm' => 'webm', 'video/quicktime' => 'mov'];
    private const MAX_DOCUMENT_BYTES = 15 * 1024 * 1024;
    private const MAX_VIDEO_BYTES = 25 * 1024 * 1024;
    private const MAX_AUDIO_BYTES = 100 * 1024 * 1024;
    private const GPS_SLOT_DOC_TYPES = ['gps_arrival_tarpaulin', 'gps_unloading', 'gps_empty_lorry', 'gps_clean_area'];
    private const UPLOAD_CATEGORIES = ['general', 'bank_page', 'rc', 'purchase_register', 'store_only', 'bank_statement'];
    public const COMMERCIAL_TYPES = [
        'tax_invoice', 'bill_of_supply', 'proforma', 'lorry_receipt', 'mill_voucher',
        'supplier_payment_voucher', 'bank_page', 'bank_statement',
        'purchase_register', 'settlement_sheet', 'voice_note',
    ];
    public const COMMERCIAL_CATEGORIES = ['bank_page', 'bank_statement', 'purchase_register'];
    private const PRIVATE_COMMERCIAL_TYPES = [
        'supplier_payment_voucher', 'bank_page', 'bank_statement',
        'purchase_register', 'settlement_sheet', 'voice_note',
    ];

    public static function upload(array $file, ?int $loadId, ?int $poId, string $source = 'upload', ?string $category = null, bool $sendOnce = false, ?int $liveConversationId = null, bool $manualMode = false, ?string $docType = null, array $meta = []): array
    {
        if ($docType !== null && !in_array($docType, self::DOC_TYPES, true)) {
            throw new HttpError('Unsupported document type.', 422);
        }
        $isGpsSlot = $docType !== null && in_array($docType, self::GPS_SLOT_DOC_TYPES, true);
        if ($isGpsSlot && $loadId === null) {
            throw new HttpError('Choose a lorry before uploading GPS yard evidence.', 422);
        }
        $loadRow = null;
        if ($isGpsSlot) {
            $loadRow = DB::one('SELECT id, po_id, vehicle_no, evidence_started_at, status FROM loads WHERE id = ?', [$loadId])
                ?? throw new HttpError('Lorry not found', 404);
            $poId = (int)$loadRow['po_id'];
        }
        [$mime, $bytes] = self::validateUpload($file, $docType === 'gps_clean_area');
        if ($category === 'bank_statement') {
            self::bankAccess($category);
            if (str_starts_with($mime, 'audio/') || str_starts_with($mime, 'video/')) {
                throw new HttpError('Choose a PDF, JPG, PNG or WebP statement.', 422);
            }
        }
        if (!in_array($source, ['upload', 'share', 'camera', 'email', 'agent'], true)) throw new HttpError('Upload this file again from the Documents screen.', 422);
        $audio = str_starts_with($mime, 'audio/');
        $video = str_starts_with($mime, 'video/');
        if ($video && $docType !== 'gps_clean_area') {
            throw new HttpError('Videos can only be uploaded for Clean swept area GPS evidence.', 422);
        }
        if (!Auth::seesMoney() && ($audio || in_array($category, self::COMMERCIAL_CATEGORIES, true))) {
            throw new HttpError('Ask the accounts team to upload this file.', 403);
        }
        if ($liveConversationId !== null && ($audio || $video || !in_array($category, ['general', 'rc', 'store_only'], true))) {
            throw new HttpError('Choose a supplier or lorry photo or PDF for Live Talk.', 422);
        }
        $category = ($audio || $video) ? null : self::uploadCategory($category);
        $gpsFields = $isGpsSlot ? self::buildGpsFields($loadRow, $docType, $video, $meta) : null;
        $sha = hash_file('sha256', $file['tmp_name']);
        [$id, $duplicate] = DB::tx(function () use ($file, $loadId, $poId, $source, $category, $audio, $video, $mime, $bytes, $sha, $liveConversationId, $docType, $isGpsSlot, $gpsFields) {
            DB::value('SELECT pg_advisory_xact_lock(hashtext(?))', ["document-upload:$sha"]);
            $existing = DB::value('SELECT id FROM documents WHERE sha256 = ? AND page_no IS NULL', [$sha]);
            if ($existing) {
                if ($liveConversationId !== null) self::bindLiveUpload((int)$existing, $liveConversationId);
                return [(int)$existing, true];
            }
            $rel = 'docs/' . date('Y/m') . "/$sha." . self::TYPES[$mime];
            $abs = storage_path($rel);
            $dir = dirname($abs);
            if (!is_dir($dir) && !@mkdir($dir, 0750, true) && !is_dir($dir)) {
                throw new HttpError('Could not prepare document storage. Try uploading again.', 500);
            }
            if (!move_uploaded_file($file['tmp_name'], $abs) && !(PHP_SAPI === 'cli' && rename($file['tmp_name'], $abs))) {
                throw new HttpError('Could not store the file. Try uploading it again.', 500);
            }
            try {
                $row = ['load_id' => $loadId, 'po_id' => $poId, 'file_path' => $rel,
                    'original_name' => mb_substr((string)$file['name'], 0, 200), 'mime' => $mime, 'size_bytes' => $bytes, 'sha256' => $sha,
                    'source' => $source, 'uploaded_by' => Auth::id(), 'upload_category' => $category, 'live_conversation_id' => $liveConversationId,
                    'doc_type' => $isGpsSlot ? $docType : ($audio ? 'voice_note' : (in_array($category, ['bank_page', 'rc', 'purchase_register', 'bank_statement'], true) ? $category : 'unknown'))];
                if ($isGpsSlot) {
                    $row['status'] = 'read';
                    $row['confidence'] = 1.0;
                    $row['fields'] = json_encode($gpsFields, JSON_THROW_ON_ERROR);
                    $row['match_status'] = 'matched';
                    $row['match_reason'] = 'GPS yard slot upload';
                }
                $id = DB::insert('documents', $row);
                Audit::log('upload', 'document', $id, null, ['name' => $file['name'], 'mime' => $mime, 'doc_type' => $row['doc_type']]);
                return [$id, false];
            } catch (\Throwable $e) {
                @unlink($abs);
                throw $e;
            }
        });
        if ($isGpsSlot && !$duplicate) {
            if ($loadRow['evidence_started_at'] && in_array($loadRow['status'], Loads::CHECKABLE, true)) {
                Loads::crossCheck($loadId, false);
            }
            StaffKpi::evaluateLoad($loadId);
            return self::get($id);
        }
        if ($duplicate) {
            $existing = self::get($id);
            if ($loadId !== null && $existing['load_id'] !== null && (int)$existing['load_id'] !== $loadId) {
                throw new HttpError('This file is already attached to another lorry. Check the lorry and choose the correct file.', 409);
            }
            if ($isGpsSlot) {
                DB::update('documents', $id, [
                    'load_id' => $loadId,
                    'po_id' => $poId,
                    'doc_type' => $docType,
                    'status' => 'read',
                    'confidence' => 1.0,
                    'fields' => json_encode($gpsFields, JSON_THROW_ON_ERROR),
                    'match_status' => 'matched',
                    'match_reason' => 'GPS yard slot upload',
                ]);
                if ($loadRow['evidence_started_at'] && in_array($loadRow['status'], Loads::CHECKABLE, true)) {
                    Loads::crossCheck($loadId, false);
                }
                StaffKpi::evaluateLoad($loadId);
                return ['duplicate' => true] + self::get($id);
            }
            if ($loadId !== null && $existing['load_id'] === null && $existing['match_status'] === 'unmatched') {
                $po = (int)DB::value('SELECT po_id FROM loads WHERE id = ?', [$loadId]);
                $existing = self::assign($id, $po, $loadId);
            }
            if ($category === 'bank_statement') {
                if ($existing['doc_type'] !== 'bank_statement') {
                    throw new HttpError('This file is already stored with the purchase documents. Choose the bank statement file.', 409);
                }
                return ['duplicate' => true] + ($existing['status'] !== 'read' ? self::read($id, null, $sendOnce) : $existing);
            }
            if ($category && $category !== 'store_only' && ($existing['status'] !== 'read'
                || ($category === 'purchase_register' && $existing['doc_type'] !== 'purchase_register'))) {
                return ['duplicate' => true] + self::read($id, $category, $sendOnce, $manualMode);
            }
            if ($audio && ($existing['status'] !== 'read' || empty($existing['fields']['transcript']))) {
                return ['duplicate' => true] + self::transcribe($id);
            }
            if ($audio && $source === 'agent' && DocumentPrivacy::settings()['mode'] === 'off') {
                $existing['fields'] = null;
                $existing['error'] = 'Reading documents with AI is off. The recording is stored on the server.';
            }
            return ['duplicate' => true] + $existing;
        }
        if ($video || ($category === null && !$audio) || $category === 'store_only') return self::get($id);
        return $audio ? self::transcribe($id) : self::read($id, $category, $sendOnce, $manualMode);
    }

    private static function buildGpsFields(array $load, string $docType, bool $isVideo, array $meta): array
    {
        $lat = isset($meta['lat']) && is_numeric($meta['lat']) ? round((float)$meta['lat'], 7) : null;
        $lng = isset($meta['lng']) && is_numeric($meta['lng']) ? round((float)$meta['lng'], 7) : null;
        $capturedAt = !empty($meta['captured_at']) && is_string($meta['captured_at']) ? trim($meta['captured_at']) : date('c');
        $place = !empty($meta['place']) && is_string($meta['place']) ? trim($meta['place']) : null;
        if ($place === null && $docType === 'gps_unloading' && (!is_numeric(Rules::get('mill_lat', '')) || !is_numeric(Rules::get('mill_lng', '')))) {
            $place = 'Theni';
        }
        $plate = !empty($meta['plate']) && is_string($meta['plate']) ? (V::vehicle($meta['plate']) ?? $load['vehicle_no']) : $load['vehicle_no'];
        return array_filter([
            'media' => $isVideo ? 'video' : 'photo',
            'plate' => $plate,
            'at' => $capturedAt,
            'captured_at' => $capturedAt,
            'lat' => $lat,
            'lng' => $lng,
            'place' => $place,
        ], fn($v) => $v !== null);
    }

    private static function bindLiveUpload(int $id, int $cid): void
    {
        $doc = DB::one('SELECT uploaded_by, live_conversation_id, doc_type, upload_category, evidence_superseded_at
            FROM documents WHERE id = ? FOR UPDATE', [$id]);
        if ((int)$doc['uploaded_by'] !== Auth::id() || $doc['evidence_superseded_at'] !== null
            || in_array($doc['doc_type'], ['bank_page', 'bank_statement', 'purchase_register'], true)
            || in_array($doc['upload_category'], ['bank_page', 'bank_statement', 'purchase_register'], true)
            || (!Auth::seesMoney() && DB::value("SELECT 1 FROM documents WHERE (id = ? OR parent_id = ?) AND doc_type = 'supplier_payment_voucher'", [$id, $id]))) {
            throw new HttpError('This file is unavailable for Live Talk evidence.', 404);
        }
        if ($doc['live_conversation_id'] !== null && (int)$doc['live_conversation_id'] === $cid) return;
        if ($doc['live_conversation_id'] !== null || DB::value("SELECT 1 FROM ai_messages m JOIN documents d ON d.id = ANY(m.attachments)
                JOIN ai_conversations c ON c.id = m.conversation_id
                WHERE m.role = 'user' AND c.user_id = ? AND m.conversation_id <> ? AND (d.id = ? OR d.parent_id = ?) LIMIT 1",
                [Auth::id(), $cid, $id, $id])) {
            throw new HttpError('This file is already attached to another conversation.', 409);
        }
        DB::update('documents', $id, ['live_conversation_id' => $cid]);
    }

    public static function validateUpload(array $file, bool $allowVideo = false): array
    {
        $error = $file['error'] ?? UPLOAD_ERR_NO_FILE;
        if (in_array($error, [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)) {
            throw new HttpError('Choose audio up to 100 MB, video up to 25 MB, or a photo or PDF up to 15 MB.', 413);
        }
        if ($error !== UPLOAD_ERR_OK) throw new HttpError('The upload failed. Choose the file again.', 422);
        $clientMime = is_string($file['type'] ?? null) ? strtolower(trim($file['type'])) : null;
        if ($clientMime && str_starts_with($clientMime, 'video/') && !$allowVideo) {
            throw new HttpError('Videos can only be uploaded for Clean swept area GPS evidence.', 422);
        }
        $mime = self::sniff($file['tmp_name'], $clientMime, is_string($file['name'] ?? null) ? $file['name'] : null);
        if ($allowVideo && $mime === 'audio/mp4') {
            $h = (string)file_get_contents($file['tmp_name'], false, null, 0, 16);
            $brand = substr($h, 8, 4);
            $mime = ($brand === 'qt  ' || $clientMime === 'video/quicktime') ? 'video/quicktime' : 'video/mp4';
        } elseif ($allowVideo && $mime === 'audio/webm') {
            $mime = 'video/webm';
        }
        if (!isset(self::TYPES[$mime])) {
            throw new HttpError('Choose a JPG, PNG, WebP, PDF, MP4, WebM, MOV, OGG, OPUS, M4A, MP3 or WAV file.', 422);
        }
        $bytes = filesize($file['tmp_name']);
        $audio = str_starts_with($mime, 'audio/');
        $video = str_starts_with($mime, 'video/');
        $max = $audio ? self::MAX_AUDIO_BYTES : ($video ? self::MAX_VIDEO_BYTES : self::MAX_DOCUMENT_BYTES);
        if (!$bytes || $bytes > $max) {
            throw new HttpError(
                $audio ? 'Choose an audio recording up to 100 MB.'
                    : ($video ? 'Choose a cleaning video up to 25 MB.' : 'Choose a photo or PDF up to 15 MB.'),
                413
            );
        }
        return [$mime, $bytes];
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
        if (!Auth::seesMoney()) throw new HttpError('Ask the accounts team to transcribe this recording.', 403);
        $doc = DB::one('SELECT * FROM documents WHERE id = ?', [$id]) ?? throw new HttpError('Not found', 404);
        self::bankAccess($doc['doc_type']);
        if (!str_starts_with((string)$doc['mime'], 'audio/')) throw new HttpError('Not a voice note', 422);
        if ($doc['status'] === 'read' && !empty(json_decode($doc['fields'] ?? 'null', true)['transcript'])) return self::get($id);
        if (!self::startReading($id, $doc['status'])) return self::get($id);
        try {
            $path = storage_path($doc['file_path']);
            $bytes = @filesize($path);
            if (!$bytes) throw new HttpError('The recording is missing. Upload it again.', 404);
            $res = ModelRouter::call('voice_transcribe', [
                'system' => [['text' => self::VOICE_PROMPT, 'cache' => true]],
                'messages' => [['role' => 'user', 'parts' => [
                    ['audio' => ['mime' => $doc['mime'], 'path' => $path, 'bytes' => $bytes]],
                    ['text' => 'Transcribe the full recording.'],
                ]]],
                'long_audio' => $bytes > GeminiProvider::INLINE_AUDIO_BYTES,
            ], ['audio' => true], null, Auth::id());
            if (trim($res['text']) === '') throw new HttpError('No transcript was returned. Check the recording and the connected audio model.', 422);
        } catch (HttpError $e) {
            DB::exec("UPDATE documents SET status = 'failed', error = ? WHERE id = ?", [$e->getMessage(), $id]);
            return self::get($id);
        }
        $text = trim((string)$res['text']);
        $deal = null;
        if (preg_match('/^[\s*_#>-]*DEAL[\s*_]*:[\s*_]*(.+)$/mi', $text, $m)) { $deal = trim($m[1], " *_	"); $text = trim(preg_replace('/^[\s*_#>-]*DEAL[\s*_]*:.*$/mi', '', $text)); }
        if (strtolower((string)$deal) === 'none') $deal = null;
        DB::exec("UPDATE documents SET status = 'read', error = NULL, fields = ? WHERE id = ?",
            [json_encode(self::redact(['transcript' => $text, 'deal' => $deal, 'model' => $res['model']['label'] ?? null]), JSON_UNESCAPED_UNICODE), $id]);
        return self::get($id);
    }

    /** File type from its first bytes (never trust the name or the browser except to disambiguate video containers). */
    public static function sniff(string $path, ?string $clientMime = null, ?string $filename = null): string
    {
        $h = (string)file_get_contents($path, false, null, 0, 16);
        $ext = $filename ? strtolower(pathinfo($filename, PATHINFO_EXTENSION)) : '';
        if (substr($h, 4, 4) === 'ftyp') {
            $brand = substr($h, 8, 4);
            if ($brand === 'qt  ' || $clientMime === 'video/quicktime' || $ext === 'mov') return 'video/quicktime';
            if ($clientMime === 'video/mp4' || $ext === 'mp4') return 'video/mp4';
            return 'audio/mp4';
        }
        if (str_starts_with($h, "\x1A\x45\xDF\xA3")) {
            return $clientMime === 'video/webm' ? 'video/webm' : 'audio/webm';
        }
        return match (true) {
            str_starts_with($h, "\xFF\xD8\xFF") => 'image/jpeg',
            str_starts_with($h, "\x89PNG\r\n\x1A\n") => 'image/png',
            str_starts_with($h, 'RIFF') && substr($h, 8, 4) === 'WEBP' => 'image/webp',
            str_starts_with($h, '%PDF-') => 'application/pdf',
            str_starts_with($h, 'OggS') => 'audio/ogg',                                   // WhatsApp voice notes (.ogg/.opus)
            str_starts_with($h, 'ID3') || (ord($h[0] ?? "\0") === 0xFF && (ord($h[1] ?? "\0") & 0xE0) === 0xE0) => 'audio/mpeg',
            str_starts_with($h, 'RIFF') && substr($h, 8, 4) === 'WAVE' => 'audio/wav',
            default => '',
        };
    }

    public static function isCommercialRow(array $d): bool
    {
        return in_array($d['doc_type'] ?? null, self::COMMERCIAL_TYPES, true)
            || in_array($d['upload_category'] ?? null, self::COMMERCIAL_CATEGORIES, true);
    }

    public static function hasCommercialAccessRestriction(array $d): bool
    {
        if (Auth::seesMoney()) return false;
        if (self::isCommercialRow($d)) return true;
        $root = (int)($d['parent_id'] ?? $d['id']);
        return (bool)DB::value(
            'SELECT 1 FROM documents
             WHERE (id = ? OR parent_id = ? OR (sha256 = ? AND file_path = ?))
               AND (doc_type = ANY(?::text[]) OR upload_category = ANY(?::text[]))
             LIMIT 1',
            [$root, $root, (string)$d['sha256'], (string)$d['file_path'], DB::arr(self::COMMERCIAL_TYPES), DB::arr(self::COMMERCIAL_CATEGORIES)]
        );
    }

    public static function get(int $id, bool $strictCommercial = false): array
    {
        $d = DB::one('SELECT id, po_id, load_id, doc_type, original_name, mime, status, fields, confidence, error, page_no, parent_id, created_at,
            match_status, match_reason, upload_category, file_path, sha256 FROM documents WHERE id = ?', [$id])
            ?? throw new HttpError('Document not found', 404);
        if (!Auth::seesMoney()) {
            if ($strictCommercial ? self::hasCommercialAccessRestriction($d)
                : (in_array($d['doc_type'], self::PRIVATE_COMMERCIAL_TYPES, true)
                    || in_array($d['upload_category'], self::COMMERCIAL_CATEGORIES, true))) {
                throw new HttpError('Ask the accounts team to open this document.', 403);
            }
        }
        unset($d['file_path'], $d['sha256']);
        $d['fields'] = $d['fields'] ? json_decode($d['fields'], true) : null;
        if ($d['doc_type'] === 'other') {
            $d['children'] = Auth::seesMoney()
                ? DB::all('SELECT id, doc_type, page_no, item_no, load_id FROM documents WHERE parent_id = ? ORDER BY page_no, item_no, id', [$id])
                : DB::all('SELECT id, doc_type, page_no, item_no, load_id FROM documents
                    WHERE parent_id = ? AND NOT (doc_type = ANY(?::text[]))
                      AND (upload_category IS NULL OR NOT (upload_category = ANY(?::text[])))
                    ORDER BY page_no, item_no, id', [$id, DB::arr(self::COMMERCIAL_TYPES), DB::arr(self::COMMERCIAL_CATEGORIES)]);
        }
        return Auth::seesMoney() ? $d : Purchase::withoutMoney($d);
    }

    public static function path(int $id): array
    {
        $d = DB::one('SELECT id, parent_id, file_path, sha256, mime, original_name, doc_type, upload_category FROM documents WHERE id = ?', [$id])
            ?? throw new HttpError('Document not found', 404);
        if (self::hasCommercialAccessRestriction($d)) {
            throw new HttpError('Ask the accounts team to open this file.', 403);
        }
        return [storage_path($d['file_path']), $d['mime'], $d['original_name']];
    }

    /** OCR one stored file (a PDF bundle becomes one child document per page). */
    public static function read(int $id, ?string $category = null, bool $sendOnce = false, bool $manualMode = false): array
    {
        $doc = DB::one('SELECT * FROM documents WHERE id = ?', [$id]) ?? throw new HttpError('Document not found', 404);
        if (!Auth::seesMoney() && (self::hasCommercialAccessRestriction($doc)
            || in_array($doc['doc_type'], self::COMMERCIAL_TYPES, true)
            || in_array($doc['upload_category'], self::COMMERCIAL_CATEGORIES, true)
            || in_array($category, self::COMMERCIAL_CATEGORIES, true))) {
            throw new HttpError('Ask the accounts team to read this document.', 403);
        }
        self::bankAccess($doc['doc_type']);
        if ($doc['doc_type'] === 'bank_statement') return self::readBankStatement($doc, $sendOnce);
        if (str_starts_with((string)$doc['mime'], 'audio/')) return self::transcribe($id);
        $started = self::changeReadState($doc, fn() => self::startReading($id, $doc['status']));
        if (!$started) return self::get($id);
        $abs = storage_path($doc['file_path']);
        try {
            $declared = self::uploadCategory($category);
            $known = $doc['upload_category'];
            $root = (int)($doc['parent_id'] ?? $id);
            $bank = $known === 'bank_page' || $declared === 'bank_page' || (bool)DB::value(
                "SELECT 1 FROM documents WHERE (id = ? OR parent_id = ?)
                    AND (upload_category = 'bank_page' OR doc_type IN ('bank_page', 'bank_statement')) LIMIT 1", [$root, $root]);
            $rc = $known === 'rc' || $declared === 'rc' || (bool)DB::value(
                "SELECT 1 FROM documents WHERE (id = ? OR parent_id = ?) AND doc_type = 'rc' LIMIT 1", [$root, $root]);
            $category = $bank ? 'bank_page' : ($rc ? 'rc' : ($declared ?? $known));
            $policy = ['bank_page' => $bank, 'owner_send_once' => $sendOnce && Auth::is()];
            $privacy = DocumentPrivacy::forTask('ocr_document', $policy);
            if ($category === null || $category === 'store_only') {
                throw new HttpError('Choose the document type and confirm any personal details before reading this file.', 422);
            }
            if (($bank || $rc) && $category !== $known && $category !== $declared) {
                throw new HttpError('Choose the bank or registration document type and review the personal details notice before reading this file.', 422);
            }
            if ($known !== $category) DB::update('documents', $id, ['upload_category' => $category]);
            if ($bank && $privacy['mode'] === 'paid') Audit::log('allow AI reading', 'document', $id);
            $contents = @file_get_contents($abs);
            if ($contents === false) throw new HttpError('The document is missing. Upload it again.', 404);
            $res = ModelRouter::call('ocr_document', [
                'system' => [['text' => $category === 'purchase_register' ? self::REGISTER_PROMPT : self::PROMPT, 'cache' => true]],
                'messages' => [['role' => 'user', 'parts' => [
                    ['image' => ['mime' => $doc['mime'], 'b64' => base64_encode($contents)]],
                    ['text' => 'Read this document. Today is ' . date('Y-m-d') . '; a two-digit year such as 26 means 20' . date('y')
                        . ' unless the document says otherwise. Copy bill numbers and dates exactly as printed; never change a year.'],
                ]]],
                'json' => true,
                'meta' => ['file_name' => (string)$doc['original_name'], 'sha256' => $doc['sha256']],
            ] + $policy, ['vision' => true], null, Auth::id());
        } catch (HttpError $e) {
            self::failRead($doc, $e->getMessage());
            return self::get($id);
        }
        $json = json_decode(preg_match('/\{.*\}/s', $res['text'], $m) ? $m[0] : $res['text'], true);
        $docs = array_values(array_filter((array)($json['documents'] ?? (isset($json['doc_type']) ? [$json] : [])), 'is_array'));
        if ($category === 'purchase_register') {
            $docs = array_values(array_filter($docs, fn($d) => ($d['doc_type'] ?? '') === 'purchase_register'));
        }
        if (!$docs) {
            self::failRead($doc, 'Try a clearer file or enter the figures by hand.');
            return self::get($id);
        }
        if (($res['model']['kind'] ?? '') === 'scripted' && ($docs[0]['doc_type'] ?? '') === 'unknown') {
            self::failRead($doc, 'Ask the owner to connect AI for document reading, or enter the figures by hand.');
            return self::get($id);
        }
        return DB::tx(fn() => self::saveRead($doc, $docs, $res['model']['label'] ?? null, $manualMode));
    }

    private static function startReading(int $id, string $status): bool
    {
        // Reclaim interrupted processing after the PHP-FPM request timeout has passed.
        return DB::exec("UPDATE documents SET status = 'reading', reading_started_at = now(), error = NULL
            WHERE id = ? AND status = ? AND (status <> 'reading' OR reading_started_at IS NULL OR reading_started_at < now() - interval '6 minutes')",
            [$id, $status]) > 0;
    }

    private static function failRead(array $doc, string $reason): void
    {
        self::changeReadState($doc, fn() => DB::exec("UPDATE documents SET status = 'failed', error = ? WHERE id = ?", [$reason, $doc['id']]));
    }

    private static function changeReadState(array $doc, callable $change): mixed
    {
        return DB::tx(function () use ($doc, $change) {
            $id = (int)$doc['id'];
            $loadRows = DB::all("SELECT DISTINCT l.id, l.status, l.evidence_started_at
                FROM loads l
                WHERE l.id IN (SELECT load_id FROM documents WHERE (id = ? OR parent_id = ?) AND load_id IS NOT NULL)
                   OR EXISTS (SELECT 1 FROM load_evidence e JOIN documents d ON d.id = e.document_id
                       WHERE e.load_id = l.id AND (d.id = ? OR d.parent_id = ?))
                ORDER BY l.id", [$id, $id, $id, $id]);
            foreach ($loadRows as $row) Loads::lockDeal((int)$row['id']);
            // Re-read after deal lock to prevent concurrent posting or assignment races.
            $posted = DB::value("SELECT 1 FROM loads l
                WHERE (l.id IN (SELECT load_id FROM documents WHERE (id = ? OR parent_id = ?) AND load_id IS NOT NULL)
                    OR EXISTS (SELECT 1 FROM load_evidence e JOIN documents d ON d.id = e.document_id
                        WHERE e.load_id = l.id AND (d.id = ? OR d.parent_id = ?)))
                  AND l.status = 'posted' LIMIT 1", [$id, $id, $id, $id]);
            if ($posted) throw new HttpError('Cancel the posting before changing evidence used by this lorry.', 409);
            $changed = $change();
            if ($changed) {
                foreach ($loadRows as $row) {
                    if ($row['evidence_started_at']) Loads::crossCheck((int)$row['id'], false);
                }
            }
            return $changed;
        });
    }

    private static function uploadCategory(?string $category): ?string
    {
        if ($category !== null && !in_array($category, self::UPLOAD_CATEGORIES, true)) {
            throw new HttpError('Choose the type of document before uploading it.', 422);
        }
        return $category;
    }

    private static function bankAccess(?string $type): void
    {
        if (in_array($type, ['bank_statement','supplier_payment_voucher'], true) && !Auth::seesMoney()) {
            throw new HttpError('Document not found', 404);
        }
    }

    private static function readBankStatement(array $doc, bool $sendOnce = false): array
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
                // Bank statements follow the document privacy setting like bank pages, and never go to free models.
                'bank_page' => true, 'owner_send_once' => $sendOnce && Auth::is(),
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

    private static function saveRead(array $doc, array $docs, ?string $model, bool $forceManual = false): array
    {
        $id = (int)$doc['id'];
        // H12: Lock and validate every affected lorry (parent OR any individually assigned child) before mutating.
        $affectedLoads = array_map(fn($r) => (int)$r['load_id'], DB::all(
            'SELECT DISTINCT load_id FROM documents WHERE (id = ? OR parent_id = ?) AND load_id IS NOT NULL ORDER BY load_id', [$id, $id]
        ));
        foreach ($affectedLoads as $lid) Loads::lockDeal($lid);
        $posted = DB::value("SELECT 1 FROM loads l
            WHERE (l.id IN (SELECT load_id FROM documents WHERE (id = ? OR parent_id = ?) AND load_id IS NOT NULL)
                OR EXISTS (SELECT 1 FROM load_evidence e JOIN documents d ON d.id = e.document_id
                    WHERE e.load_id = l.id AND (d.id = ? OR d.parent_id = ?)))
              AND l.status = 'posted' LIMIT 1", [$id, $id, $id, $id]);
        if ($posted) throw new HttpError('Cancel the posting before changing evidence used by this lorry.', 409);

        $first = true;
        $pages = [];
        $seenOnPage = [];
        $hasChildren = (bool)DB::value('SELECT 1 FROM documents WHERE parent_id = ? LIMIT 1', [$id]);
        // H12: Supersede existing active children BEFORE inserting fresh versioned children so swapped OCR order
        // never mutates a child row in place under a different lorry's load_id.
        if ($hasChildren) {
            DB::exec('UPDATE documents SET evidence_superseded_at = now() WHERE parent_id = ? AND evidence_superseded_at IS NULL', [$id]);
        }
        foreach ($docs as $i => $d) {
            $type = in_array($d['doc_type'] ?? '', self::DOC_TYPES, true) ? $d['doc_type'] : 'other';
            $fields = self::redact($type === 'purchase_register'
                ? ['rows' => Drafts::registerRows((array)($d['fields']['rows'] ?? []))]
                : self::normalise((array)($d['fields'] ?? [])));
            if ($type !== 'purchase_register' && is_array($d['field_confidence'] ?? null)) {
                $fields['_field_confidence'] = array_filter(array_intersect_key($d['field_confidence'], $fields), 'is_numeric');
            }
            $confidence = is_numeric($d['confidence'] ?? null) && (float)$d['confidence'] >= 0 && (float)$d['confidence'] <= 1
                ? (float)$d['confidence'] : null;
            if ($first && count($docs) === 1 && !$hasChildren) {
                DB::exec("UPDATE documents SET doc_type = ?, fields = ?, confidence = ?, status = 'read', error = NULL WHERE id = ?",
                    [$type, json_encode($fields, JSON_UNESCAPED_UNICODE), $confidence, $id]);
                $targetId = $id;
            } else {
                if ($first) DB::exec("UPDATE documents SET status = 'read', doc_type = 'other', fields = NULL, error = NULL, match_status = NULL, match_reason = NULL WHERE id = ?", [$id]);
                $page = is_numeric($d['page'] ?? null) && (int)$d['page'] > 0 ? (int)$d['page'] : ($i + 1);
                $seenOnPage[$page] = ($seenOnPage[$page] ?? 0) + 1;
                $itemNo = $seenOnPage[$page];
                $row = ['doc_type' => $type, 'status' => 'read', 'fields' => $fields, 'confidence' => $confidence, 'error' => null, 'evidence_superseded_at' => null];
                $targetId = DB::insert('documents', $row + ['parent_id' => $id, 'load_id' => $doc['load_id'], 'po_id' => $doc['po_id'],
                    'file_path' => $doc['file_path'], 'original_name' => $doc['original_name'], 'mime' => $doc['mime'], 'sha256' => $doc['sha256'],
                    'page_no' => $page, 'item_no' => $itemNo, 'uploaded_by' => $doc['uploaded_by']]);
            }
            $first = false;
            $pages[] = ['id' => (int)$targetId, 'type' => $type, 'fields' => $fields];
        }
        // A bill can establish the lorry for other pages in the same upload.
        $priority = ['bill_of_supply' => 0, 'tax_invoice' => 0, 'proforma' => 1];
        usort($pages, fn($a, $b) => ($priority[$a['type']] ?? 2) <=> ($priority[$b['type']] ?? 2));
        $liveEvidence = self::isLiveEvidence([$id]);
        $manualMode = $forceManual || self::hasManualConversation([$id]);
        $touched = array_fill_keys($affectedLoads, true);
        foreach ($pages as $page) {
            if ($page['type'] === 'purchase_register') continue;
            $loadId = self::matchRead($page['id'], !$liveEvidence);
            if ($loadId) $touched[$loadId] = true;
            if ($page['type'] === 'material_report' && (!$liveEvidence || $loadId)) self::saveQuality($page['fields'], $loadId, $page['id']);
        }
        foreach (array_keys($touched) as $lid) {
            if ($manualMode) Loads::requireManualPost($lid, 'agent');
            Loads::crossCheck($lid, !$liveEvidence && !$manualMode);
        }
        return self::get($id) + ['children' => DB::all('SELECT id, doc_type, page_no, item_no, load_id FROM documents WHERE parent_id = ? AND evidence_superseded_at IS NULL ORDER BY page_no, item_no, id', [$id]),
                                 'loads' => array_keys($touched), 'model' => $model];
    }

    /** Assign the stored OCR result. The caller checks the affected lorries after processing all pages. */
    public static function matchRead(int $id, bool $allowAutoMatch = true): ?int
    {
        return DB::tx(function () use ($id, $allowAutoMatch) {
            $doc = DB::one('SELECT id, load_id, po_id, doc_type, fields, status FROM documents WHERE id = ? FOR UPDATE', [$id])
                ?? throw new HttpError('Document not found', 404);
            if ($doc['status'] !== 'read' || $doc['fields'] === null
                || in_array($doc['doc_type'], ['purchase_register','supplier_payment_voucher'], true)) return null;
            if ($doc['load_id']) {
                Loads::lockDeal((int)$doc['load_id']);
                $load = DB::one('SELECT id, po_id FROM loads WHERE id = ? FOR UPDATE', [$doc['load_id']]);
                self::link($id, (int)$load['po_id'], (int)$load['id'], 'auto');
                if (in_array($doc['doc_type'], ['proforma', 'tax_invoice', 'bill_of_supply'], true)) LoadEvidence::startFromRead((int)$load['id']);
                if (self::hasManualConversation([$id])) Loads::requireManualPost((int)$load['id'], 'agent');
                return (int)$load['id'];
            }
            if (!$allowAutoMatch) {
                DB::update('documents', $id, ['match_status' => 'unmatched', 'match_reason' => 'Confirm which lorry to attach this document to.']);
                return null;
            }
            $f = json_decode($doc['fields'], true) ?: [];
            [$loadId, $reason] = self::matchLoad($f, $doc['doc_type'], $doc['po_id'] === null ? null : (int)$doc['po_id']);
            if ($loadId) {
                Loads::lockDeal($loadId);
                $arrival = DB::one("SELECT po_id FROM loads WHERE id = ? AND status = ANY(?::text[]) FOR UPDATE",
                    [$loadId, DB::arr(Loads::CHECKABLE)]);
                if ($arrival) {
                    self::link($id, (int)$arrival['po_id'], $loadId, 'auto');
                    if (in_array($doc['doc_type'], ['proforma', 'tax_invoice', 'bill_of_supply'], true)) LoadEvidence::startFromRead($loadId);
                    if (self::hasManualConversation([$id])) Loads::requireManualPost($loadId, 'agent');
                    return $loadId;
                }
                $reason = 'This lorry closed while the document was being read. Review the purchase evidence.';
            }
            DB::update('documents', $id, ['match_status' => 'unmatched', 'match_reason' => $reason]);
            Audit::log('unmatched', 'document', $id, null, ['reason' => $reason], 'auto');
            return null;
        });
    }

    private static function matchLoad(array $f, string $type, ?int $dealHint): array
    {
        if ($type === 'declaration_194c' && is_array($f['vehicles'] ?? null) && !isset($f['vehicle_no'])) {
            $plates = array_values(array_filter(array_map(fn($p) => is_string($p) ? self::vehicle(['vehicle_no' => $p]) : null, $f['vehicles'])));
            $loads = $plates ? DB::all('SELECT id, po_id FROM loads WHERE vehicle_no = ANY(?::text[]) AND status = ANY(?::text[])
                AND (?::bigint IS NULL OR po_id = ?) ORDER BY id DESC', [DB::arr($plates), DB::arr(Loads::CHECKABLE), $dealHint, $dealHint]) : [];
            if (count($loads) === 1) return [(int)$loads[0]['id'], null];
            return [null, $loads ? 'The declaration lists more than one lorry being checked. Choose the lorry.' : 'No lorry on this declaration is being checked. Choose the lorry.'];
        }
        $v = self::vehicle($f);
        if ($v === null) return [null, 'Lorry number was not read. Choose the existing lorry for this document.'];
        DB::value('SELECT pg_advisory_xact_lock(hashtext(?))', ["document-lorry:$v"]);
        $loads = DB::all('SELECT id, po_id FROM loads WHERE vehicle_no = ? AND status = ANY(?::text[]) ORDER BY id DESC',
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
            if (round(abs((float)$po['rate_per_kg'] - $rate), 4) > $tolerance
                && !($rate < (float)$po['rate_per_kg'] && $kg > 0
                    && PurchaseAdjustments::matchingAdjustment((int)$po['id'], $rate, $kg))) continue;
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

    public static function assign(int $id, int $poId, ?int $loadId, bool $check = true): array
    {
        return DB::tx(function () use ($id, $poId, $loadId, $check) {
            $d = DB::one('SELECT load_id, doc_type, fields, match_status, status, evidence_superseded_at FROM documents WHERE id = ? FOR UPDATE', [$id])
                ?? throw new HttpError('Document not found', 404);
            if ($d['load_id'] || $d['match_status'] !== 'unmatched') throw new HttpError('Refresh the list and choose a document still waiting for a lorry', 409);
            $liveEvidence = self::isLiveEvidence([$id]);
            if ($liveEvidence && ($d['status'] !== 'read' || $d['evidence_superseded_at'] !== null)) {
                throw new HttpError('Choose the current readable document before attaching it.', 409);
            }
            if ($loadId === null) {
                $f = json_decode((string)$d['fields'], true) ?: [];
                $vehicle = self::vehicle($f) ?? throw new HttpError('Lorry number was not read. Choose an existing lorry.', 422);
                $load = Loads::create($poId, ['vehicle_no' => $vehicle]);
                $loadId = (int)$load['id'];
            } else {
                Loads::lockDeal($loadId);
                $load = DB::one('SELECT po_id, status FROM loads WHERE id = ? FOR UPDATE', [$loadId]);
                if (!$load || (int)$load['po_id'] !== $poId || !in_array($load['status'], Loads::CHECKABLE, true)) {
                    throw new HttpError('Choose a lorry that is still waiting on this deal', 409);
                }
            }
            self::link($id, $poId, $loadId, 'screen');
            if (in_array($d['doc_type'], ['proforma', 'tax_invoice', 'bill_of_supply'], true)) LoadEvidence::startFromRead($loadId);
            $manualMode = self::hasManualConversation([$id]);
            if ($manualMode) Loads::requireManualPost($loadId, 'agent');
            if ($liveEvidence && $d['doc_type'] === 'material_report') self::saveQuality(json_decode($d['fields'] ?? 'null', true) ?? [], $loadId, $id);
            if ($check) Loads::crossCheck($loadId, !$liveEvidence && !$manualMode);
            return self::get($id);
        });
    }

    public static function hasManualConversation(array $ids): bool
    {
        if (!$ids) return false;
        return (bool)DB::value("SELECT 1 FROM documents d LEFT JOIN documents root ON root.id = COALESCE(d.parent_id, d.id)
            WHERE d.id = ANY(?::bigint[]) AND (
                EXISTS (SELECT 1 FROM ai_conversations c WHERE c.id = root.live_conversation_id AND c.approval_mode = 'manual')
                OR EXISTS (SELECT 1 FROM ai_messages m JOIN ai_conversations c ON c.id = m.conversation_id
                    WHERE c.approval_mode = 'manual' AND (d.id = ANY(m.attachments) OR root.id = ANY(m.attachments)))
            ) LIMIT 1", [DB::arr($ids)]);
    }

    public static function isLiveEvidence(array $ids): bool
    {
        return (bool)DB::value('SELECT 1 FROM documents d JOIN documents root ON root.id = COALESCE(d.parent_id, d.id)
            WHERE d.id = ANY(?::bigint[]) AND root.live_conversation_id IS NOT NULL LIMIT 1', [DB::arr($ids)]);
    }

    public static function unmatched(): array
    {
        $rows = Auth::seesMoney()
            ? DB::all("SELECT id, po_id, doc_type, original_name, page_no, match_reason, fields FROM documents
                WHERE match_status = 'unmatched' ORDER BY id DESC LIMIT 100")
            : DB::all("SELECT id, po_id, doc_type, original_name, page_no, match_reason, fields FROM documents
                WHERE match_status = 'unmatched'
                  AND NOT (doc_type = ANY(?::text[]))
                  AND (upload_category IS NULL OR NOT (upload_category = ANY(?::text[])))
                ORDER BY id DESC LIMIT 100", [DB::arr(self::PRIVATE_COMMERCIAL_TYPES), DB::arr(self::COMMERCIAL_CATEGORIES)]);
        foreach ($rows as &$row) {
            $row['vehicle_no'] = self::vehicle(json_decode((string)$row['fields'], true) ?: []);
            unset($row['fields']);
        }
        return $rows;
    }

    private static function saveQuality(array $f, ?int $loadId, int $docId): void
    {
        $party = $loadId ? DB::value('SELECT p.party_ledger_id FROM loads ld JOIN purchase_orders p ON p.id = ld.po_id WHERE ld.id = ?', [$loadId]) : null;
        if ($loadId && !empty($f['quality_notes']) && !DB::value(
            'SELECT 1 FROM quality_checks WHERE document_id = ? AND load_id = ? AND quality_notes = ?', [$docId, $loadId, $f['quality_notes']])) {
            DB::exec("UPDATE loads SET quality_checked_by = NULL, quality_checked_at = NULL WHERE id = ?
                AND evidence_started_at IS NOT NULL AND status IN ('arriving','reading','needs_you','accepted')", [$loadId]);
        }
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
        foreach (['bags', 'kg', 'net', 'gross', 'tare', 'amount', 'rate_per_kg', 'freight', 'qty', 'rate', 'handwritten_kg', 'handwritten_amount', 'weight_ton', 'reported_weight', 'advance', 'taxable_amount', 'tax_amount', 'round_off', 'lat', 'lng'] as $k) {
            if (isset($f[$k]) && is_string($f[$k])) {
                $n = str_replace([',', '₹', ' '], '', $f[$k]);
                $f[$k] = is_numeric($n) ? (float)$n : ($k === 'reported_weight' && $n !== '' ? 'unknown' : null);
            }
        }
        if (!empty($f['vehicles']) && is_array($f['vehicles'])) $f['vehicles'] = array_map(fn($v) => strtoupper(preg_replace('/[^A-Za-z0-9]/', '', (string)$v)), $f['vehicles']);
        return $f;
    }

    /** Remove Aadhaar and PAN and mask bank account numbers in extracted fields. */
    private static function redact(array $f): array
    {
        foreach ($f as $key => &$value) {
            if (is_string($key) && preg_match('/aadhaar|aadhar|^pan(?:_|$)|_pan$/i', $key)) {
                unset($f[$key]);
            } elseif (is_string($key) && preg_match('/account_(?:no|number)|bank_account|acct_no/i', $key)) {
                $value = is_scalar($value) ? 'XXXX' . substr(preg_replace('/\D/', '', (string)$value), -4) : null;
            } elseif (is_array($value)) {
                $value = self::redact($value);
            } elseif (is_string($value)) {
                $value = preg_replace('/\b\d{4}[\s-]?\d{4}[\s-]?\d{4}\b|\b[A-Z]{5}\d{4}[A-Z]\b/i', '[redacted]', $value);
                $value = preg_replace('/\b((?:bank\s+)?account(?:\s+(?:number|no\.?))?|a\/c)\s*[:#-]?\s*(?:\d[ -]?){9,18}\b/i', '$1 [redacted]', $value);
            }
        }
        return $f;
    }

    private const DOC_TYPES = ['bill_of_supply', 'tax_invoice', 'proforma', 'origin_weighbridge', 'theni_weighbridge', 'lorry_receipt', 'declaration_194c',
        'rc', 'gps_photo', 'gps_arrival_tarpaulin', 'gps_unloading', 'gps_empty_lorry', 'gps_clean_area',
        'mill_voucher', 'bank_page', 'material_report', 'purchase_register', 'settlement_sheet', 'supplier_payment_voucher', 'other'];

    private const PROMPT = <<<TXT
You read purchase documents of Shri Amman Dhall Mill (Theni) for urad (black matpe) lorries. Photos may be rotated, faint, or show
several slips; a PDF may hold one document per page. Handwriting may be English or Tamil.
Return only JSON: {"documents":[{"page":1,"doc_type":"...","confidence":0.0-1.0,"fields":{...},"field_confidence":{...}}]}.
Use field_confidence to flag individual values when their reading is uncertain (map field name to confidence between 0 and 1).
doc_type and fields:
For bills and proformas, include seller, seller_gstin, broker, grade, and buyer's purchase Ref as po_ref only if shown.
- bill_of_supply / tax_invoice: bill_no, bill_date (YYYY-MM-DD), seller, seller_gstin, vehicle_no, item, hsn, bags, kg, rate_per_kg, amount, proforma_no, taxable_amount, tax_amount, round_off.
  For a bill of supply or tax invoice include is_original=true only if it explicitly says Original or Original for Recipient, false for copies, and omit if uncertain.
  Keep Bill of Supply and Tax Invoice as separate document types.
- proforma: proforma_no, date, vehicle_no (often in "Marks"), item, bags, qty, qty_unit (qtl|kg|mt), rate, rate_unit, amount, handwritten_kg, handwritten_amount
- origin_weighbridge (outside Theni, e.g. Chennai): vehicle_no, material, gross, tare, net, at (YYYY-MM-DD HH:MM), bags, bridge
- theni_weighbridge (Theni, e.g. Fores Bridges): vehicle_no, material, gross, tare, net, at, bags, bridge
- lorry_receipt: lr_no, date, vehicle_no, transporter, from, to, weight_ton, freight, advance. Use weight_ton for the goods weight at dispatch in metric tonnes, with an explicit unit. Omit gross, tare or other weighments.
- declaration_194c: declarant, transporter, signed_on (date the declaration was signed, YYYY-MM-DD), fy (YYYY-YY), vehicles (array)
- rc: vehicle_no, owner_name, regn_date
- gps_photo: plate, place, lat, lng, at
- mill_voucher: voucher_no, date, payee, vehicle_no, purpose, amount, lr_no. Read whether the purpose is freight, unloading labour or another charge.
  For freight, capture reported_weight as written, weight_unit (kg|tonne|qtl), and weight_basis (origin_net|origin_gross|origin_tare|receiving_net|receiving_gross|receiving_tare).
  Use only a stated number, unit and measurement basis. Never infer the place or net/gross/tare from the number, rates or other documents.
  If a weight entry is present but a part is unclear, use "unknown" for that part. Omit all three fields when there is no weight entry.
- supplier_payment_voucher: vendor, paid_on (YYYY-MM-DD), amount, reference (a voucher number or transfer ID, never an account number), purchase_ref, payment_kind (advance or final if explicit). Use only for a supplier payment; lorry freight and petty cash stay mill_voucher. Do not output any bank account number.
- bank_page: holder, bank, ifsc, account_no
- material_report: date, bill_no, party, material_from, vehicle_no, origin_kg, theni_kg, mesh6_g, mesh4_g, mesh_size_alt, moisture_pct, quality_notes, outturn_min, outturn_max
  Keep both sample weights. When the printed 4-mesh size is struck out or changed, put the size actually used (e.g. 5) in mesh_size_alt and keep that row's weight in mesh4_g.
- purchase_register: fields.rows, one row per handwritten entry, with date (YYYY-MM-DD), delivery_time, payment_time,
  party, commodity, grade, rate, rate_unit, qty, qty_unit, broker, cancelled (true for struck-through entries).
- settlement_sheet / other: key figures you can read
Numbers without commas. Never return Aadhaar numbers. Leave out what you cannot read; do not guess.
TXT;

    private const REGISTER_PROMPT = <<<TXT
Read the handwritten daily purchase register for a dal mill. The handwriting may be in English or Tamil.
Return only JSON with this shape: {"documents":[{"page":1,"doc_type":"purchase_register","confidence":0.0,
"fields":{"rows":[{"date":"YYYY-MM-DD","delivery_time":"","payment_time":"","party":"","commodity":"","grade":"",
"rate":null,"rate_unit":null,"qty":null,"qty_unit":null,"broker":"","cancelled":false}]}}]}.
Include each entry in row order, including struck-through entries. Mark cancelled true if the entry is struck through.
Use the date shown above a group for its entries. Copy the delivery and payment timing words as written.
For units use kg, qtl or mt for rates, and kg, qtl, ton, box or bag for quantities; preserve other units as written.
Keep the quantity and rate numbers as written. Omit unreadable fields and do not infer private identity numbers.
TXT;
}
