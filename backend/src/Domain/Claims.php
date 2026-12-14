<?php
declare(strict_types=1);

namespace App\Domain;

use App\Core\Audit;
use App\Core\Auth;
use App\Core\DB;
use App\Core\Fmt;
use App\Core\HttpError;
use App\Core\Mailer;
use App\Core\V;

final class Claims
{
    public const QUALITY = [
        'moisture' => 'Moisture', 'mesh_size' => 'Mesh / size', 'damaged' => 'Damaged or rain-hit',
        'foreign_matter' => 'Foreign matter', 'outturn' => 'Outturn below promise', 'inferior_quality' => 'Inferior quality', 'other' => 'Other quality issue',
    ];

    /** Acquire the deal lock before changing a claim that can affect settlement. */
    public static function lock(int $id): array
    {
        DB::value('SELECT p.id FROM exceptions e LEFT JOIN loads l ON l.id = e.load_id
                   JOIN purchase_orders p ON p.id = COALESCE(e.po_id, l.po_id) WHERE e.id = ? FOR UPDATE OF p', [$id]);
        return self::lockException($id);
    }

    public static function lockException(int $id): array
    {
        return DB::one('SELECT * FROM exceptions WHERE id = ? FOR UPDATE', [$id])
            ?? throw new HttpError('Claim not found.', 404);
    }

    public static function event(int $id, string $action, ?string $note, ?array $before = null, ?array $after = null): int
    {
        $eventId = DB::insert('exception_events', ['exception_id' => $id, 'by_user' => Auth::id(),
            'action' => $action, 'note' => $note, 'before' => $before, 'after' => $after]);
        $auditAfter = $after;
        if ($auditAfter) unset($auditAfter['pdf_hash']);
        Audit::log($action, 'exception', $id, $before, $auditAfter, 'screen', $note);
        return $eventId;
    }

    public static function board(array $base): array
    {
        if (!Auth::seesMoney()) return $base;
        $rows = DB::all("SELECT e.id AS exception_id, e.kind, e.amount, e.status, e.follow_up_on, e.follow_up_note,
                                e.load_id, p.ref_no, l.vehicle_no, s.name AS party, e.detail->>'reason_label' AS reason_label
                           FROM exceptions e LEFT JOIN loads l ON l.id = e.load_id
                           LEFT JOIN purchase_orders p ON p.id = COALESCE(e.po_id,l.po_id)
                           LEFT JOIN ledgers s ON s.id = p.party_ledger_id
                          WHERE e.status IN ('open','deferred','yes','no','alter')
                          ORDER BY e.follow_up_on NULLS LAST, e.id DESC");
        $byId = array_column($rows, null, 'exception_id');
        foreach ($base['items'] as &$item) {
            $extra = $byId[$item['exception_id'] ?? 0] ?? [];
            $item += $extra;
            if (!empty($extra['reason_label'])) $item['text'] = self::summary($extra);
        }
        unset($item);
        $groups = ['waiting' => [], 'decided' => []];
        foreach ($rows as $row) {
            if ($row['status'] === 'open') continue;
            $row['text'] = self::summary($row);
            $groups[$row['status'] === 'deferred' ? 'waiting' : 'decided'][] = $row;
        }
        return $base + $groups;
    }

    private static function summary(array $row): string
    {
        return implode(' · ', array_filter([$row['party'], $row['vehicle_no'], $row['reason_label']]));
    }

    public static function history(int $id): array
    {
        $ex = self::context($id);
        $events = DB::all("SELECT e.id, e.at, e.action, e.note, e.after - 'pdf_hash' AS after, u.name AS actor,
                                  o.status AS delivery_status
                             FROM exception_events e JOIN users u ON u.id = e.by_user
                             LEFT JOIN email_outbox o ON o.id::text = e.after->>'outbox_id'
                            WHERE e.exception_id = ? ORDER BY e.id", [$id]);
        foreach ($events as &$event) $event['after'] = json_decode((string)$event['after'], true);
        return ['id' => $id, 'status' => $ex['status'], 'amount' => $ex['amount'], 'kind' => $ex['kind'],
            'follow_up_on' => $ex['follow_up_on'], 'follow_up_note' => $ex['follow_up_note'],
            'voucher_id' => $ex['active_voucher'], 'can_letter' => (bool)$ex['vehicle_no'],
            'has_email' => (bool)trim((string)$ex['email']), 'supplier_email' => trim((string)$ex['email']) ?: null,
            'events' => $events];
    }

    public static function defer(int $id, string $date, string $note): array
    {
        return DB::tx(function () use ($id, $date, $note) {
            $before = self::lock($id);
            if (!in_array($before['status'], ['open', 'deferred'], true)) {
                throw new HttpError('Reopen this claim before setting a follow-up.', 409);
            }
            return self::change($before, 'defer', $note, ['status' => 'deferred',
                'follow_up_on' => V::date(['date' => $date], 'date'), 'follow_up_note' => V::str(['note' => $note], 'note')]);
        });
    }

    public static function reopen(int $id, string $reason): array
    {
        $reason = V::str(['reason' => $reason], 'reason');
        if (!Auth::is('owner')) throw new HttpError('Ask the owner to reopen this claim.', 403);
        return DB::tx(function () use ($id, $reason) {
            $before = self::lock($id);
            if (!in_array($before['status'], ['yes', 'no', 'alter', 'deferred'], true)) {
                throw new HttpError('Only a decided claim or one waiting for the supplier can be reopened.', 409);
            }
            $vouchers = DB::all("SELECT v.id FROM vouchers v WHERE v.status = 'active' AND
                    (v.id = ? OR v.id IN (SELECT dl.approval_voucher_id FROM deduction_lines dl JOIN deduction_charts c ON c.id = dl.chart_id
                        WHERE c.status = 'approved' AND dl.source_ref->>'exception_id' = ?))
                    ORDER BY v.id FOR UPDATE", [$before['voucher_id'], (string)$id]);
            foreach ($vouchers as $v) Books::cancel((int)$v['id'], $reason);
            $after = self::change($before, 'reopen', $reason, ['status' => 'open', 'voucher_id' => null, 'decided_by' => null,
                'decided_at' => null, 'decision_note' => null, 'alter_values' => null, 'follow_up_on' => null,
                'follow_up_note' => null, 'reopened_count' => (int)$before['reopened_count'] + 1]);
            $poId = (int)($before['po_id'] ?: ($before['load_id'] ? DB::value('SELECT po_id FROM loads WHERE id = ?', [$before['load_id']]) : 0));
            if ($poId) Purchase::recomputeStatus($poId, false);
            return $after;
        });
    }

    private static function change(array $before, string $action, string $note, array $patch): array
    {
        $id = (int)$before['id'];
        DB::update('exceptions', $id, $patch);
        $after = DB::one('SELECT * FROM exceptions WHERE id = ?', [$id]);
        self::event($id, $action, $note, $before, $after);
        return $after;
    }

    public static function reply(int $id, string $note): array
    {
        $note = V::str(['note' => $note], 'note', true, 3000);
        return DB::tx(function () use ($id, $note) {
            self::lockException($id);
            self::event($id, 'supplier_reply', $note);
            return self::history($id);
        });
    }

    public static function materialReport(int $loadId): ?array
    {
        return DB::one('SELECT check_date, origin_kg, theni_kg, mesh6_g, mesh4_g, mesh_size_alt, moisture_pct, quality_notes,
                              flour_note, outturn_min, outturn_max FROM quality_checks WHERE load_id = ? ORDER BY check_date DESC, id DESC LIMIT 1', [$loadId]);
    }

    public static function qualityFields(array $in, bool $allowUnpriced = false): array
    {
        $reason = V::oneOf($in, 'reason', array_keys(self::QUALITY));
        if (!$reason) throw new HttpError('Pick a reason for the quality claim.', 422);
        $note = V::str($in, 'note', true, 3000);
        $mode = V::oneOf($in, 'basis', ['amount', 'weight'], 'amount');
        $kg = $rate = null;
        if ($mode === 'weight') {
            $kg = V::num($in, 'kg', true, 0.001);
            $rate = V::num($in, 'rate', true, 0.0001);
            $amount = Settlement::money(['amount' => $kg * $rate], 'amount');
        } else {
            $amount = Settlement::money($in, 'amount', !$allowUnpriced);
        }
        if ($amount !== null && $amount <= 0) throw new HttpError('Enter a claim amount of at least one paisa.', 422);
        return ['reason' => $reason, 'note' => $note, 'basis' => $mode, 'amount' => $amount, 'kg' => $kg, 'rate' => $rate];
    }

    public static function raiseQuality(int $loadId, array $in, bool $allowUnpriced = false): array
    {
        ['reason' => $reason, 'note' => $note, 'basis' => $mode, 'amount' => $amount,
            'kg' => $kg, 'rate' => $rate] = self::qualityFields($in, $allowUnpriced);
        $basis = match (true) {
            $mode === 'weight' => "$kg kg × " . Fmt::inr($rate, 4) . ' / kg',
            $amount !== null => 'Fixed claim amount: ' . Fmt::inr($amount, 2),
            default => 'Amount to be agreed with supplier',
        };
        return DB::tx(function () use ($loadId, $reason, $note, $amount, $basis) {
            $load = DB::one('SELECT po_id, status FROM loads WHERE id = ?', [$loadId]) ?? throw new HttpError('Lorry not found.', 404);
            DB::value('SELECT id FROM purchase_orders WHERE id = ? FOR UPDATE', [$load['po_id']]);
            if ($load['status'] === 'rejected') throw new HttpError('Open a lorry that is still on the deal to raise a quality claim.', 409);
            $id = DB::insert('exceptions', ['load_id' => $loadId, 'po_id' => $load['po_id'], 'kind' => 'quality', 'amount' => $amount,
                'detail' => ['reason' => $reason, 'reason_label' => self::QUALITY[$reason], 'note' => $note,
                    'basis' => $basis, 'report' => self::materialReport($loadId)]]);
            $after = DB::one('SELECT * FROM exceptions WHERE id = ?', [$id]);
            self::event($id, 'raised', $note, null, $after);
            Purchase::recomputeStatus((int)$load['po_id'], false);
            return $after;
        });
    }

    /** Record the owner's arrival assessment separately from lab measurements. */
    public static function reviewArrival(int $loadId, array $in): array
    {
        if (!Auth::seesMoney()) throw new HttpError('Ask the owner or accounts staff to review this claim.', 403);
        $outcome = V::oneOf($in, 'outcome', ['no_dispute', 'claim']);
        if (!$outcome) throw new HttpError('Confirm whether there is a quality dispute.', 422);
        // Draft/download is always the default; supplier email requires explicit owner opt-in and is never implicit.
        $send = ($in['send_supplier_email'] ?? false) === true && ($in['email_report'] ?? null) !== 'download_only';
        if ($send && (!Auth::is('owner') || $outcome !== 'claim')) {
            throw new HttpError('Ask the owner to approve the supplier claim email.', 403);
        }
        $after = DB::tx(function () use ($loadId, $in, $outcome, $send) {
            $load = DB::one("SELECT l.*, p.party_ledger_id FROM loads l JOIN purchase_orders p ON p.id = l.po_id
                WHERE l.id = ? AND p.status NOT IN ('cancelled','settled') FOR UPDATE OF p", [$loadId]);
            if (!$load || $load['status'] === 'rejected') throw new HttpError('Choose an active arrival.', 409);
            $approvedEmail = V::str($in, 'expected_supplier_email', false, 254);
            if ($send && $approvedEmail !== null) {
                $email = trim((string)DB::value('SELECT email FROM ledgers WHERE id = ? FOR SHARE', [$load['party_ledger_id']]));
                if ($approvedEmail !== $email) throw new HttpError('The supplier email changed. Review the new recipient before sending the report.', 409);
            }
            if (DB::value("SELECT 1 FROM exceptions WHERE load_id = ? AND kind = 'quality' AND status IN ('open', 'deferred') LIMIT 1", [$loadId])) {
                throw new HttpError('Review or resolve the existing quality claim before opening another.', 409);
            }
            $claim = $outcome === 'claim' ? self::raiseQuality($loadId, $in, true) : null;
            $draft = null;
            $mail = null;
            if ($claim) {
                $draft = self::draftLetter((int)$claim['id']);
                if ($send) $mail = self::queueLetter((int)$claim['id'], (int)$draft['id'], $approvedEmail);
            }
            DB::update('loads', $loadId, ['quality_checked_by' => Auth::id(), 'quality_checked_at' => date('c')]);
            $after = [
                'load_id' => $loadId,
                'outcome' => $outcome,
                'claim_id' => $claim['id'] ?? null,
                'draft_id' => $draft['id'] ?? null,
                'outbox_id' => $mail['id'] ?? null,
                'delivery_mode' => $mail ? 'queued' : 'draft',
            ];
            $via = in_array($in['via'] ?? null, ['screen', 'agent', 'voice', 'auto'], true) ? (string)$in['via'] : 'screen';
            Audit::log('arrival quality review', 'load', $loadId, null, $after, $via);
            if ($load['evidence_started_at'] && in_array($load['status'], Loads::CHECKABLE, true)) Loads::crossCheck($loadId, false);
            return $after;
        });
        if ($after['outbox_id'] !== null && !DB::pdo()->inTransaction() && Mailer::configured()) {
            Mailer::deliver((int)$after['outbox_id']);
        }
        return $after;
    }

    public static function letterForApproval(int $id): array
    {
        if (!Auth::is('owner')) throw new HttpError('Ask the owner to approve this supplier email.', 403);
        $claim = self::context($id);
        if (empty($claim['email'])) throw new HttpError('Add a supplier email to send the letter, or download it from the claim.', 422);
        return ['claim' => $claim, 'draft' => self::latestLetter($id)];
    }

    public static function draftLetter(int $exceptionId, ?string $editedText = null): array
    {
        return DB::tx(function () use ($exceptionId, $editedText) {
            self::lockException($exceptionId);
            $c = self::context($exceptionId);
            if (!$c['vehicle_no']) throw new HttpError('Open the lorry claim to prepare a supplier letter.', 422);
            $latest = self::latestLetter($exceptionId);
            if ($editedText === null && $latest) return $latest + ['supplier_email' => trim((string)$c['email']) ?: null];
            if ($editedText !== null && !Auth::is('owner')) throw new HttpError('Ask the owner to edit and approve the letter.', 403);
            $text = $editedText === null ? self::letterText($c) : V::str(['letter' => $editedText], 'letter', true, 12000);
            $id = self::event($exceptionId, 'letter_drafted', null, $latest ? ['text' => $latest['text']] : null, ['text' => $text]);
            return ['id' => $id, 'text' => $text, 'supplier_email' => trim((string)$c['email']) ?: null];
        });
    }

    public static function sendLetter(int $id, int $draftId, ?string $approvedEmail = null): array
    {
        if (!Auth::is('owner')) throw new HttpError('Ask the owner to approve and send this letter.', 403);
        $mail = DB::tx(fn() => self::queueLetter($id, $draftId, $approvedEmail));
        // Deliver only after the outbox record is committed outside any active DB transaction.
        if (!DB::pdo()->inTransaction() && Mailer::configured()) {
            $mail['sent'] = Mailer::deliver((int)$mail['id']);
        }
        return $mail;
    }

    private static function queueLetter(int $id, int $draftId, ?string $approvedEmail = null): array
    {
        self::lockException($id);
        $c = self::context($id);
        $draft = self::latestLetter($id);
        if (!$draft || (int)$draft['id'] !== $draftId) throw new HttpError('Open the latest letter draft and approve it before sending.', 409);
        $email = trim((string)$c['email']);
        if ($approvedEmail !== null && $approvedEmail !== $email) {
            throw new HttpError('The supplier email changed. Review the new recipient before sending the report.', 409);
        }
        if (!$email || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new HttpError('This supplier has no email address. Print the saved letter, or add an email to the supplier ledger and try again.', 422);
        }
        $already = DB::value("SELECT 1 FROM exception_events WHERE exception_id = ? AND action = 'letter_sent' AND after->>'draft_id' = ?", [$id, (string)$draftId]);
        if ($already) throw new HttpError('This draft is already in the email outbox. Check its delivery in the claim history.', 409);
        $vid = $c['active_voucher'] ? (int)$c['active_voucher'] : null;
        $html = '<div style="white-space:pre-wrap;font-family:Arial,sans-serif">' . htmlspecialchars($draft['text'], ENT_QUOTES) . '</div>';
        $hash = null;
        if ($vid) {
            $token = bin2hex(random_bytes(32));
            $hash = hash('sha256', $token);
            $url = rtrim((string)env('PUBLIC_APP_URL', 'https://amman.kynetropo.com'), '/') . "/api/claim-debit-notes/$vid?token=$token";
            $html .= '<p><a href="' . htmlspecialchars($url, ENT_QUOTES) . '">Download the Debit Note (PDF)</a></p>';
        }
        $mail = Mailer::queue(
            $email,
            "Claim on Ref {$c['ref_no']} - {$c['vehicle_no']} - Shri Amman Dhall Mill",
            $html,
            'claim_letter',
            $vid,
            false,
            "claim-letter:{$id}:draft:{$draftId}"
        );
        self::event($id, 'letter_sent', null, null, ['draft_id' => $draftId, 'outbox_id' => $mail['id'],
            'voucher_id' => $vid, 'pdf_hash' => $hash]);
        return $mail;
    }

    /** A mailed link grants temporary access to just the Debit Note that was sent. */
    public static function debitNotePdf(int $voucherId, ?string $token): string
    {
        if ($token === null || !preg_match('/^[a-f0-9]{64}$/D', $token)) throw new HttpError('This Debit Note link is invalid or has expired.', 404);
        $v = DB::one("SELECT v.*, c.name AS company_name, c.gstin AS company_gstin, p.name AS party, l.vehicle_no,
                (SELECT e.detail->>'reason_label' FROM exceptions e WHERE e.voucher_id = v.id ORDER BY e.id DESC LIMIT 1) AS claim_reason,
                (SELECT e.detail->>'note' FROM exceptions e WHERE e.voucher_id = v.id ORDER BY e.id DESC LIMIT 1) AS claim_note
            FROM vouchers v JOIN voucher_types t ON t.id = v.voucher_type_id JOIN ledgers p ON p.id = v.party_ledger_id
            LEFT JOIN loads l ON l.id = v.load_id CROSS JOIN company c
            WHERE v.id = ? AND v.status = 'active' AND t.base_type = 'Debit Note' AND c.id = 1 AND EXISTS
              (SELECT 1 FROM exception_events e WHERE e.action = 'letter_sent' AND e.after->>'voucher_id' = v.id::text
                 AND e.after->>'pdf_hash' = ? AND e.at > now() - interval '30 days')", [$voucherId, hash('sha256', $token)]);
        if (!$v) throw new HttpError('This Debit Note link is invalid or has expired.', 404);
        $lines = [$v['company_name'], 'GSTIN ' . $v['company_gstin'], '', 'DEBIT NOTE ' . $v['voucher_no'],
            'Date: ' . $v['voucher_date'], 'To: ' . $v['party'], 'Lorry: ' . $v['vehicle_no'],
            'Supplier bill: ' . $v['supplier_inv_no'], '', 'We have debited your account as detailed below.', ''];
        foreach (DB::all('SELECT l.name, e.amount FROM voucher_entries e JOIN ledgers l ON l.id = e.ledger_id WHERE e.voucher_id = ? ORDER BY e.sort', [$voucherId]) as $entry) {
            $amount = (float)$entry['amount'];
            $lines[] = $entry['name'] . ($amount > 0 ? ' - Debit INR ' : ' - Credit INR ') . number_format(abs($amount), 2);
        }
        $lines[] = '';
        $lines[] = (string)$v['narration'];
        if (!empty($v['claim_reason']) || !empty($v['claim_note'])) {
            $lines[] = trim(($v['claim_reason'] ? $v['claim_reason'] . ': ' : '') . ($v['claim_note'] ?? ''));
        }
        return self::renderUnicodePdf($lines, 'Debit Note ' . $v['voucher_no']);
    }

    /** Downloadable Unicode PDF (with Tamil support) for any claim letter. */
    public static function letterPdf(int $exceptionId): string
    {
        $c = self::context($exceptionId);
        $draft = self::latestLetter($exceptionId);
        $text = $draft ? (string)$draft['text'] : self::letterText($c);
        return self::renderUnicodePdf(explode("\n", str_replace("\r\n", "\n", $text)), 'Claim Letter');
    }

    private static function renderUnicodePdf(array $lines, string $title = 'Shri Amman Dhall Mill'): string
    {
        $pdf = self::chromiumPdf($lines, $title);
        if ($pdf !== null) return $pdf;
        return self::trueTypeUnicodePdf($lines);
    }

    private static function chromiumPdf(array $lines, string $title): ?string
    {
        $bin = null;
        foreach (['/usr/bin/google-chrome', '/usr/bin/chromium', '/usr/bin/chromium-browser'] as $candidate) {
            if (is_executable($candidate)) {
                $bin = $candidate;
                break;
            }
        }
        if ($bin === null) return null;
        $tmp = sys_get_temp_dir() . '/amman-pdf-' . bin2hex(random_bytes(8));
        if (!@mkdir($tmp, 0700, true)) return null;
        $htmlPath = $tmp . '/doc.html';
        $pdfPath = $tmp . '/doc.pdf';
        $profDir = $tmp . '/prof';
        $body = implode("\n", array_map(
            fn($l) => $l === '' ? '<div class="spacer"></div>' : '<p>' . htmlspecialchars((string)$l, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</p>',
            $lines
        ));
        $html = '<!doctype html><html><head><meta charset="utf-8"><title>' . htmlspecialchars($title, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</title>'
            . '<style>@page{size:A4;margin:18mm;}body{font-family:"Noto Sans","Noto Sans Tamil","FreeSans",sans-serif;font-size:11pt;line-height:1.45;color:#111;}'
            . 'p{margin:0 0 3px 0;white-space:pre-wrap;word-break:break-word;}.spacer{height:8px;}</style></head><body>'
            . $body . '</body></html>';
        try {
            file_put_contents($htmlPath, $html);
            $cmd = [$bin, '--headless', '--no-sandbox', '--disable-gpu', '--disable-dev-shm-usage',
                '--no-pdf-header-footer', '--user-data-dir=' . $profDir, '--print-to-pdf=' . $pdfPath, 'file://' . $htmlPath];
            $proc = @proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $tmp,
                ['HOME' => $tmp, 'PATH' => getenv('PATH') ?: '/usr/local/bin:/usr/bin:/bin', 'LANG' => 'C.UTF-8']);
            if (!is_resource($proc)) return null;
            fclose($pipes[0]);
            stream_set_blocking($pipes[1], false);
            stream_set_blocking($pipes[2], false);
            $deadline = microtime(true) + 15.0;
            $timedOut = false;
            while (true) {
                $status = proc_get_status($proc);
                @fread($pipes[1], 8192);
                @fread($pipes[2], 8192);
                if (!$status['running']) break;
                if (microtime(true) >= $deadline) {
                    $timedOut = true;
                    @proc_terminate($proc, 9);
                    break;
                }
                usleep(50000);
            }
            @stream_get_contents($pipes[1]);
            @stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $code = proc_close($proc);
            if ($timedOut || $code !== 0 || !is_file($pdfPath) || filesize($pdfPath) < 100) return null;
            $bytes = file_get_contents($pdfPath);
            return ($bytes !== false && str_starts_with($bytes, '%PDF-')) ? $bytes : null;
        } finally {
            self::removeDir($tmp);
        }
    }

    private static function removeDir(string $dir): void
    {
        if (!is_dir($dir)) return;
        foreach (scandir($dir) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') continue;
            $p = $dir . '/' . $entry;
            is_dir($p) ? self::removeDir($p) : @unlink($p);
        }
        @rmdir($dir);
    }

    private static function findUnicodeFont(bool $needsTamil = true): ?string
    {
        $candidates = [
            '/usr/share/fonts/truetype/freefont/FreeSans.ttf',
            '/usr/share/fonts/truetype/freefont/FreeSerif.ttf',
            '/usr/share/fonts/truetype/noto/NotoSansTamil-Regular.ttf',
            '/usr/share/fonts/truetype/dejavu/DejaVuSans.ttf',
        ];
        $fallback = null;
        foreach ($candidates as $path) {
            if (!is_file($path) || !is_readable($path)) continue;
            $ttf = @file_get_contents($path);
            if ($ttf === false || strlen($ttf) < 64) continue;
            $hasLatin = self::fontHasCodepoint($ttf, 0x0041);
            $hasTamil = self::fontHasCodepoint($ttf, 0x0B85);
            if ($hasLatin && (!$needsTamil || $hasTamil)) return $path;
            if ($fallback === null && ($hasLatin || $hasTamil)) $fallback = $path;
        }
        return $fallback;
    }

    private static function fontHasCodepoint(string $ttf, int $cp): bool
    {
        $len = strlen($ttf);
        if ($len < 12) return false;
        $u16 = static fn(int $o): int => unpack('n', substr($ttf, $o, 2))[1];
        $s16 = static function (int $o) use ($u16): int { $v = $u16($o); return $v >= 0x8000 ? $v - 0x10000 : $v; };
        $u32 = static fn(int $o): int => unpack('N', substr($ttf, $o, 4))[1];
        $numTables = $u16(4);
        $cmapOff = null;
        for ($i = 0; $i < $numTables && 12 + $i * 16 + 16 <= $len; $i++) {
            $off = 12 + $i * 16;
            if (substr($ttf, $off, 4) === 'cmap') {
                $cmapOff = $u32($off + 8);
                break;
            }
        }
        if ($cmapOff === null || $cmapOff + 4 > $len) return false;
        $numSub = $u16($cmapOff + 2);
        $subOff = null;
        for ($i = 0; $i < $numSub; $i++) {
            $entry = $cmapOff + 4 + $i * 8;
            if ($entry + 8 > $len) break;
            $p = $u16($entry);
            $e = $u16($entry + 2);
            $o = $u32($entry + 4);
            if ((($p === 3 && $e === 1) || ($p === 0 && $e === 3)) && $cmapOff + $o + 14 <= $len && $u16($cmapOff + $o) === 4) {
                $subOff = $cmapOff + $o;
                break;
            }
        }
        if ($subOff === null) return false;
        $segCount = intdiv($u16($subOff + 6), 2);
        $endOff = $subOff + 14;
        $startOff = $endOff + 2 + 2 * $segCount;
        $deltaOff = $startOff + 2 * $segCount;
        $rangeOff = $deltaOff + 2 * $segCount;
        for ($j = 0; $j < $segCount; $j++) {
            $end = $u16($endOff + 2 * $j);
            if ($cp > $end) continue;
            $start = $u16($startOff + 2 * $j);
            if ($cp < $start) return false;
            $ro = $u16($rangeOff + 2 * $j);
            $d = $s16($deltaOff + 2 * $j);
            $g = $ro === 0 ? (($cp + $d) & 0xFFFF) : (($u16($rangeOff + 2 * $j + $ro + 2 * ($cp - $start)) ?: 0) ? (($u16($rangeOff + 2 * $j + $ro + 2 * ($cp - $start)) + $d) & 0xFFFF) : 0);
            return $g > 0;
        }
        return false;
    }

    /** Pure-PHP TrueType Unicode Type0/CIDFont PDF builder (works without any external binary). */
    private static function trueTypeUnicodePdf(array $lines): string
    {
        $needsTamil = (bool)preg_match('/[\x{0B80}-\x{0BFF}]/u', implode("\n", $lines));
        $fontPath = self::findUnicodeFont($needsTamil) ?? throw new HttpError('No Unicode Tamil TrueType font is available for PDF generation.', 500);
        $ttf = file_get_contents($fontPath);
        if ($ttf === false || strlen($ttf) < 64) throw new HttpError('Failed to read TrueType font.', 500);

        $u16 = static fn(int $o): int => unpack('n', substr($ttf, $o, 2))[1];
        $s16 = static function (int $o) use ($u16): int { $v = $u16($o); return $v >= 0x8000 ? $v - 0x10000 : $v; };
        $u32 = static fn(int $o): int => unpack('N', substr($ttf, $o, 4))[1];

        $numTables = $u16(4);
        $tables = [];
        for ($i = 0; $i < $numTables; $i++) {
            $off = 12 + $i * 16;
            $tag = substr($ttf, $off, 4);
            $tables[$tag] = ['offset' => $u32($off + 8), 'length' => $u32($off + 12)];
        }
        foreach (['head', 'hhea', 'maxp', 'hmtx', 'cmap'] as $req) {
            if (!isset($tables[$req])) throw new HttpError("Font missing required TrueType table $req.", 500);
        }
        $headOff = $tables['head']['offset'];
        $unitsPerEm = $u16($headOff + 18) ?: 1000;
        $bbox = [
            (int)round($s16($headOff + 36) * 1000 / $unitsPerEm),
            (int)round($s16($headOff + 38) * 1000 / $unitsPerEm),
            (int)round($s16($headOff + 40) * 1000 / $unitsPerEm),
            (int)round($s16($headOff + 42) * 1000 / $unitsPerEm),
        ];
        $hheaOff = $tables['hhea']['offset'];
        $ascent = (int)round($s16($hheaOff + 4) * 1000 / $unitsPerEm);
        $descent = (int)round($s16($hheaOff + 6) * 1000 / $unitsPerEm);
        $numHMetrics = $u16($hheaOff + 34);
        $numGlyphs = $u16($tables['maxp']['offset'] + 4);
        $hmtxOff = $tables['hmtx']['offset'];
        $widths = [];
        for ($g = 0; $g < $numGlyphs; $g++) {
            $idx = $g < $numHMetrics ? $g : $numHMetrics - 1;
            $widths[$g] = (int)round($u16($hmtxOff + $idx * 4) * 1000 / $unitsPerEm);
        }
        $cmapOff = $tables['cmap']['offset'];
        $numSub = $u16($cmapOff + 2);
        $subOff = null;
        for ($i = 0; $i < $numSub; $i++) {
            $p = $u16($cmapOff + 4 + $i * 8);
            $e = $u16($cmapOff + 6 + $i * 8);
            $o = $u32($cmapOff + 8 + $i * 8);
            if ((($p === 3 && $e === 1) || ($p === 0 && $e === 3)) && $u16($cmapOff + $o) === 4) {
                $subOff = $cmapOff + $o;
                break;
            }
        }
        if ($subOff === null) throw new HttpError('Font missing Unicode BMP cmap subtable.', 500);
        $segCount = intdiv($u16($subOff + 6), 2);
        $endOff = $subOff + 14;
        $startOff = $endOff + 2 + 2 * $segCount;
        $deltaOff = $startOff + 2 * $segCount;
        $rangeOff = $deltaOff + 2 * $segCount;
        $gidFor = static function (int $cp) use ($segCount, $endOff, $startOff, $deltaOff, $rangeOff, $u16, $s16): int {
            for ($j = 0; $j < $segCount; $j++) {
                $end = $u16($endOff + 2 * $j);
                if ($cp > $end) continue;
                $start = $u16($startOff + 2 * $j);
                if ($cp < $start) return 0;
                $ro = $u16($rangeOff + 2 * $j);
                $d = $s16($deltaOff + 2 * $j);
                if ($ro === 0) return ($cp + $d) & 0xFFFF;
                $g = $u16($rangeOff + 2 * $j + $ro + 2 * ($cp - $start));
                return $g ? (($g + $d) & 0xFFFF) : 0;
            }
            return 0;
        };

        $wrapped = [];
        foreach ($lines as $rawLine) {
            $clean = str_replace(["\r", "\t"], ['', '  '], (string)$rawLine);
            if ($clean === '') {
                $wrapped[] = '';
                continue;
            }
            preg_match_all('/\X/u', $clean, $clusters);
            $units = $clusters[0] ?: [''];
            $cur = '';
            $curLen = 0;
            foreach ($units as $u) {
                if ($curLen >= 76) {
                    $wrapped[] = $cur;
                    $cur = $u;
                    $curLen = 1;
                } else {
                    $cur .= $u;
                    $curLen++;
                }
            }
            if ($cur !== '' || $curLen === 0) $wrapped[] = $cur;
        }
        if (!$wrapped) $wrapped = [''];

        $used = [];
        $pageStreams = [];
        foreach (array_chunk($wrapped, 46) as $pageLines) {
            $stream = "BT /F1 11 Tf 15 TL 48 790 Td\n";
            foreach ($pageLines as $line) {
                if ($line === '') {
                    $stream .= "T*\n";
                    continue;
                }
                $chars = preg_split('//u', $line, -1, PREG_SPLIT_NO_EMPTY) ?: [];
                $hex = '';
                foreach ($chars as $ch) {
                    $u16be = @iconv('UTF-8', 'UTF-16BE//IGNORE', $ch);
                    if ($u16be === false || strlen($u16be) < 2) continue;
                    $cp = unpack('n', $u16be)[1];
                    $g = $gidFor($cp);
                    if ($g > 0 && !isset($used[$g])) $used[$g] = strtoupper(bin2hex(substr($u16be, 0, 2)));
                    $hex .= sprintf('%04X', $g);
                }
                $stream .= "<$hex> Tj T*\n";
            }
            $stream .= 'ET';
            $pageStreams[] = $stream;
        }

        ksort($used);
        $wEntries = '';
        foreach ($used as $g => $uHex) {
            $wEntries .= "$g [" . ($widths[$g] ?? 500) . '] ';
        }
        $bfSections = '';
        foreach (array_chunk($used, 100, true) as $chunk) {
            $bfSections .= count($chunk) . " beginbfchar\n";
            foreach ($chunk as $g => $uHex) $bfSections .= sprintf("<%04X> <%s>\n", $g, $uHex);
            $bfSections .= "endbfchar\n";
        }
        $cmapStream = "/CIDInit /ProcSet findresource begin\n12 dict begin\nbegincmap\n"
            . "/CIDSystemInfo << /Registry (Adobe) /Ordering (UCS) /Supplement 0 >> def\n"
            . "/CMapName /Adobe-Identity-UCS def\n/CMapType 2 def\n"
            . "1 begincodespacerange\n<0000> <FFFF>\nendcodespacerange\n"
            . $bfSections
            . "endcmap\nCMapName currentdict /CMap defineresource pop\nend\nend";

        $gzFont = gzcompress($ttf, 6);
        $pageCount = count($pageStreams);
        // Object layout: 1=Catalog, 2=Pages, 3=Type0 Font, 4=CIDFont, 5=FontDescriptor, 6=ToUnicode, 7=FontFile2,
        // then pairs of (Page, Content) starting at obj 8.
        $kids = [];
        $pageObjs = [];
        $nextId = 8;
        foreach ($pageStreams as $ps) {
            $pageId = $nextId++;
            $contentId = $nextId++;
            $kids[] = "$pageId 0 R";
            $pageObjs[] = "<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] /Resources << /Font << /F1 3 0 R >> >> /Contents $contentId 0 R >>";
            $pageObjs[] = '<< /Length ' . strlen($ps) . " >>\nstream\n$ps\nendstream";
        }
        $fontName = 'AmmanUnicode';
        $objects = [
            '<< /Type /Catalog /Pages 2 0 R >>',
            '<< /Type /Pages /Kids [' . implode(' ', $kids) . "] /Count $pageCount >>",
            "<< /Type /Font /Subtype /Type0 /BaseFont /$fontName /Encoding /Identity-H /DescendantFonts [4 0 R] /ToUnicode 6 0 R >>",
            "<< /Type /Font /Subtype /CIDFontType2 /BaseFont /$fontName /CIDSystemInfo << /Registry (Adobe) /Ordering (Identity) /Supplement 0 >> /FontDescriptor 5 0 R /DW 500 /W [$wEntries] /CIDToGIDMap /Identity >>",
            sprintf('<< /Type /FontDescriptor /FontName /%s /Flags 32 /FontBBox [%d %d %d %d] /ItalicAngle 0 /Ascent %d /Descent %d /CapHeight %d /StemV 80 /FontFile2 7 0 R >>',
                $fontName, $bbox[0], $bbox[1], $bbox[2], $bbox[3], $ascent, $descent, (int)round($ascent * 0.7)),
            '<< /Length ' . strlen($cmapStream) . " >>\nstream\n$cmapStream\nendstream",
            '<< /Length ' . strlen($gzFont) . ' /Length1 ' . strlen($ttf) . " /Filter /FlateDecode >>\nstream\n$gzFont\nendstream",
            ...$pageObjs,
        ];
        $pdf = "%PDF-1.4\n";
        $xref = "0000000000 65535 f \n";
        foreach ($objects as $i => $object) {
            $xref .= sprintf("%010d 00000 n \n", strlen($pdf));
            $pdf .= ($i + 1) . " 0 obj\n$object\nendobj\n";
        }
        $start = strlen($pdf);
        $size = count($objects) + 1;
        return $pdf . "xref\n0 $size\n{$xref}trailer\n<< /Size $size /Root 1 0 R >>\nstartxref\n$start\n%%EOF\n";
    }

    private static function latestLetter(int $id): ?array
    {
        return DB::one("SELECT id, after->>'text' AS text FROM exception_events
                         WHERE exception_id = ? AND action = 'letter_drafted' ORDER BY id DESC LIMIT 1", [$id]);
    }

    private static function context(int $id): array
    {
        return DB::one("SELECT e.*, l.vehicle_no, l.bill_no, l.bill_date, p.ref_no, s.name AS party, s.email, v.id AS active_voucher
            FROM exceptions e LEFT JOIN loads l ON l.id = e.load_id LEFT JOIN purchase_orders p ON p.id = COALESCE(e.po_id,l.po_id)
            LEFT JOIN ledgers s ON s.id = p.party_ledger_id LEFT JOIN vouchers v ON v.id = e.voucher_id AND v.status = 'active'
            WHERE e.id = ?", [$id]) ?? throw new HttpError('Claim not found.', 404);
    }

    private static function letterText(array $c): string
    {
        $d = json_decode((string)$c['detail'], true) ?: [];
        $issue = $d['reason_label'] ?? match ($c['kind']) {
            'weight_shortage' => 'Weight shortage', 'rate_difference' => 'Rate difference', 'quality' => 'Quality issue', default => 'Delivery discrepancy',
        };
        $figures = array_filter([$d['basis'] ?? null,
            isset($d['short_kg']) ? "Weight short: {$d['short_kg']} kg" : null,
            isset($d['agreed'], $d['billed']) ? 'Agreed rate: ' . Fmt::inr((float)$d['agreed'], 2) . ' / kg. Billed rate: ' . Fmt::inr((float)$d['billed'], 2) . ' / kg.' : null]);
        $report = $d['report'] ?? self::materialReport((int)$c['load_id']) ?? [];
        foreach (['origin_kg' => ['Origin weight', ' kg'], 'theni_kg' => ['Theni weight', ' kg'], 'moisture_pct' => ['Moisture', '%'],
            'mesh6_g' => ['6-mesh sample', ' g/kg'], 'mesh4_g' => [($report['mesh_size_alt'] ?? 4) . '-mesh sample', ' g/kg'],
            'outturn_min' => ['Outturn from', '%'], 'outturn_max' => ['Outturn to', '%']] as $key => [$label, $unit]) {
            if (isset($report[$key])) $figures[] = "$label: {$report[$key]}$unit";
        }
        $bill = $c['bill_no'] ?: 'Pending';
        if ($c['bill_date']) $bill .= ' dated ' . $c['bill_date'];
        return date('d M Y') . "\nTo: {$c['party']}\n\nSubject: Claim on Ref {$c['ref_no']}\nLorry: {$c['vehicle_no']}\nSupplier bill: $bill\n\n"
            . "Dear Supplier,\n\nWe found the following issue on this delivery: $issue.\n"
            . (isset($d['note']) ? $d['note'] . "\n" : '') . ($figures ? implode("\n", $figures) . "\n" : '')
            . 'Amount claimed: ' . ($c['amount'] === null ? 'To be agreed' : Fmt::inr((float)$c['amount'], 2))
            . "\n\nPlease confirm the claim and let us know how you propose to settle it.\n\nRegards,\nShri Amman Dhall Mill";
    }
}
