<?php
declare(strict_types=1);

namespace App\Ai;

use App\Core\Fmt;
use App\Core\Auth;
use App\Core\DB;
use App\Core\HttpError;
use App\Core\NameMatch;
use App\Core\Rules;
use App\Core\V;
use App\Domain\Claims;
use App\Domain\LoadEvidence;
use App\Domain\Loads;
use App\Domain\PurchasePayment;
use App\Domain\PurchasePlanning;
use App\Domain\PurchaseTax;
use App\Domain\Settlement;

final class PurchaseAssistant
{
    public const INSTRUCTIONS = <<<'TXT'
For a supplier balance, read party_balances by name or supplier_position by supplier id and give the position summary. Keep open claims separate. For a statement payment use needs_you, ask which PO and tranche the supplier payment covers, then use draft_erp_action allocate_bank_payment with the bank line and purchase Ref. Do not enter a separate payment. For resale credits use record_purchase_adjustment. For agreed disputes use record_supplier_dispute or settle_supplier_dispute. Convert tons to kg. All four are draft_erp_action cards.
For purchase work, follow the owner's rules listed in the ERP state for the current step, within your permissions. Use database lookups and ask one short question when more information is needed. An explicit user confirmation is required for action cards. For lorry evidence, read the lorry checklist with find_lorry. Show the existing checks and counts, distinguish unreadable from missing, and explain any hold. If a document is unlinked, ask which lorry before proposing to attach it. Ask whether a received load has a quality dispute, and whether it is planned for production or storage. Use the actual load ID from the ERP. Ask for the date or when to check the plan. A plan never moves stock. Keep a shortage or quality dispute open while the owner negotiates. For a quality claim, tell the owner when approval will send the report and ask them to check the recipient displayed on the card. Use email_report=download_only if the owner wants to keep the report for download without emailing it. When given a supplier payment voucher, ask which purchase it belongs to using the supplier and amount, show the existing balance, separate advance and final payments, and ask for the source ledger, date and reference if unknown. When asking whether cash cutting applies, use cash_discount_decision=stop for an explicit No or do not ask again, and use skip only if the user says it is for this payment only. Never infer this decision from another question. Record only a payment the user says was made. The ERP does not transfer funds. For pending purchase tasks use purchase_checklist, and for seasonal demand, overpayments and historical stock discrepancies use purchase_insights. When asked how much to pay a supplier or what to deduct, find the purchase order, read purchase_verification for it, and say: the shortage and quality claims still open, what is agreed but not booked, TDS, freight and cash cutting, the suggested deduction and the resulting amount to pay. Say it is a suggestion, point to the order's Verification tab chart, and propose nothing until the owner decides.
TXT;

    /** The purchase step tool and the single-card purchase actions, generated from Metadata/workflows.json. */
    public static function tools(): array
    {
        return [...Meta::tools('utility'), ...Meta::tools('action', 'purchase_assistant')];
    }

    public static function propose(string $name, array $a, int $cid): array
    {
        $action = Meta::isAssistant($name) ? Meta::action($name) : throw new HttpError('Unknown purchase action.', 422);
        if ($action === 'record_purchase_payment') return self::payment($a, $cid);
        if ($action === 'create_purchase_rule') {
            $fields = PurchaseRules::fields($a);
            return self::card($action, $fields, $cid, 'Save purchase rule',
                [['Step', $fields['stage']], ['Rule type', $fields['category']], ['Instruction', $fields['instruction']]]);
        }
        if ($action === 'send_supplier_claim') {
            $id = V::int($a, 'claim_id');
            $letter = Claims::letterForApproval($id);
            if (!$letter['draft']) return [['missing' => ['Saved supplier letter'], 'link' => "/needs-you?claim=$id"], null, false];
            return self::card($action, ['claim_id' => $id, 'draft_id' => (int)$letter['draft']['id'],
                'expected_supplier_email' => $letter['claim']['email'],
                'expected_claim_status' => $letter['claim']['status'] ?? null,
                'expected_claim_amount' => isset($letter['claim']['amount']) ? round((float)$letter['claim']['amount'], 2) : null], $cid,
                'Email supplier claim', [['Supplier', $letter['claim']['party']], ['Email', $letter['claim']['email']],
                ['Letter', $letter['draft']['text']]], 'Send supplier email');
        }
        $load = Loads::get(V::int($a, 'load_id'));
        if ($load['status'] === 'rejected') throw new HttpError('Choose an active arrival.', 409);
        $context = [['Purchase Ref', (string)$load['ref_no']], ['Lorry', $load['vehicle_no']]];
        if ($action === 'assign_load_documents') {
            $ids = array_values(array_unique(array_map('intval', (array)($a['document_ids'] ?? []))));
            sort($ids);
            if (!$ids || count($ids) > 12) throw new HttpError('Choose up to 12 lorry documents at a time.', 422);
            $docs = array_column(self::attachmentDetails($cid, $ids), null, 'id');
            $lines = $context;
            $expectedDocs = [];
            foreach ($ids as $id) {
                $doc = $docs[$id] ?? null;
                if (!$doc || !self::attachable($doc)) {
                    throw new HttpError('Choose a readable lorry document from this chat that is still waiting for a match.', 422);
                }
                if ($conflict = self::conflictReason($doc, $load)) {
                    throw new HttpError("Document #$id conflicts with lorry {$load['vehicle_no']} ($conflict). Review the document before attaching.", 409);
                }
                $expectedDocs[] = ['id' => $id, 'sha256' => $doc['sha256']];
                $lines[] = ['Document', ucfirst(str_replace('_', ' ', $doc['type'])) . " #$id"];
            }
            return self::card($action, ['load_id' => (int)$load['id'], 'po_id' => (int)$load['po_id'],
                'document_ids' => $ids, 'expected_docs' => $expectedDocs], $cid,
                'Attach documents to lorry', $lines, 'Attach documents');
        }
        if ($action === 'waive_load_evidence') {
            $kind = V::oneOf($a, 'kind', ['gps_photo', 'mill_voucher', 'rc', 'gps_arrival_tarpaulin', 'gps_unloading', 'gps_empty_lorry', 'gps_clean_area']);
            $item = array_column($load['evidence']['items'] ?? [], null, 'kind')[$kind]
                ?? array_column($load['yard_controls']['gps_slots'] ?? [], null, 'kind')[$kind]
                ?? null;
            if (!$item || !$item['can_waive']) throw new HttpError('This evidence cannot be waived. Review the lorry checklist.', 422);
            $reason = V::str($a, 'reason', true, 500);
            return self::card($action, ['load_id' => (int)$load['id'], 'kind' => $kind, 'reason' => $reason,
                'expected_load_status' => $load['status']], $cid,
                'Waive missing evidence', [...$context, ['Document', $item['label']], ['Reason', $reason]]);
        }
        if ($action === 'save_purchase_plan') {
            $fields = PurchasePlanning::fields($a) + ['load_id' => (int)$load['id'], 'expected_load_status' => $load['status']];
            $planLabel = match ($fields['mode']) {
                'immediate' => 'Process immediately (milling)',
                'wait' => "Wait {$fields['wait_days']} " . ($fields['wait_days'] === 1 ? 'day' : 'days') . ' before milling',
                default => $fields['disposition'] === 'production' ? 'Move into production' : 'Hold in inventory',
            };
            $dateLabel = match ($fields['mode']) {
                'immediate' => 'Today (' . ($fields['planned_on'] ?? date('Y-m-d')) . ')',
                'wait' => 'Remind on ' . ($fields['planned_on'] ?? ''),
                default => $fields['planned_on'] ?? 'To be decided',
            };
            return self::card($action, $fields, $cid, 'Save material plan',
                [...$context, ['Plan', $planLabel], ['Schedule', $dateLabel], ['Notes', $fields['notes'] ?? 'None']]);
        }
        $outcome = V::oneOf($a, 'outcome', ['no_dispute','claim']);
        if (!$outcome) return [['missing' => ['Whether there is a quality dispute']], null, false];
        $fields = ['load_id' => (int)$load['id'], 'outcome' => $outcome, 'expected_load_status' => $load['status']];
        $lines = [...$context, ['Quality', $outcome === 'claim' ? 'Dispute' : 'No dispute reported']];
        if ($outcome === 'claim') {
            $fields += Claims::qualityFields($a, true);
            $lines[] = ['Type', Claims::QUALITY[$fields['reason']]];
            $lines[] = ['Description', $fields['note']];
            $lines[] = ['Expected recovery', $fields['amount'] === null ? 'To be agreed' : Fmt::inr($fields['amount'], 2)];
            $emailChoice = V::oneOf($a, 'email_report', ['send_after_confirmation','download_only']);
            if ($emailChoice === 'send_after_confirmation' && !Auth::is('owner')) {
                throw new HttpError('Ask the owner to approve the supplier claim email.', 403);
            }
            // Default to download_only unless the owner explicitly chose send_after_confirmation.
            if (Auth::is('owner') && $emailChoice === 'send_after_confirmation') {
                $email = trim((string)DB::value('SELECT email FROM ledgers WHERE id = ?', [$load['party_ledger_id']]));
                if (filter_var($email, FILTER_VALIDATE_EMAIL)) {
                    $fields['send_supplier_email'] = true;
                    $fields['expected_supplier_email'] = $email;
                    $lines[] = ['Email report after approval', $email];
                } else {
                    throw new HttpError('Add the supplier email or save the report for download.', 422);
                }
            }
        }
        return self::card($action, $fields, $cid, 'Record arrival quality', $lines);
    }

    /** Lorry evidence types one attach card can link. A multi-page PDF is stored as type "other"; its pages are linked instead. */
    public const LORRY_DOCUMENT_TYPES = ['lorry_receipt','mill_voucher','origin_weighbridge','theni_weighbridge','proforma',
        'gps_photo','declaration_194c','tax_invoice','bill_of_supply','rc','material_report'];

    /** A document read in this chat, not on a lorry yet, still waiting for a match, of a lorry evidence type. */
    public static function attachable(array $doc): bool
    {
        return $doc['status'] === 'read' && $doc['load_id'] === null && $doc['match_status'] === 'unmatched'
            && in_array($doc['type'], self::LORRY_DOCUMENT_TYPES, true);
    }

    public static function attachments(int $cid, array $ids = []): array
    {
        return array_map(
            fn($row) => array_intersect_key($row, array_flip(['id', 'type', 'status', 'load_id', 'match_status', 'vehicle_no', 'ref_no'])),
            self::attachmentDetails($cid, $ids)
        );
    }

    /** Attachments together with OCR fields, root upload time, and sha256 revision for matching & conflict detection. */
    public static function attachmentDetails(int $cid, array $ids = []): array
    {
        if (!Auth::is('manager', 'accountant', 'mill', 'store')) return [];
        $rows = DB::all("SELECT DISTINCT d.id, d.doc_type AS type, d.status, d.load_id, d.match_status,
            l.vehicle_no, p.ref_no, d.fields AS doc_fields, d.po_id AS doc_po_id,
            COALESCE(root.created_at, d.created_at) AS doc_created_at, d.sha256
            FROM ai_messages m JOIN documents d ON d.id = ANY(m.attachments) OR d.parent_id = ANY(m.attachments)
            JOIN documents root ON root.id = COALESCE(d.parent_id, d.id)
            LEFT JOIN loads l ON l.id = d.load_id LEFT JOIN purchase_orders p ON p.id = COALESCE(d.po_id, l.po_id)
            WHERE m.conversation_id = ? AND m.role = 'user' AND d.uploaded_by = ?
              AND (root.live_conversation_id IS NULL OR root.live_conversation_id = m.conversation_id)
              AND d.evidence_superseded_at IS NULL AND d.doc_type NOT IN ('voice_note','bank_statement','bank_page')
              AND (?::boolean OR d.doc_type <> 'supplier_payment_voucher')
              AND (cardinality(?::bigint[]) = 0 OR d.id = ANY(?::bigint[]))
            ORDER BY d.id DESC LIMIT 50", [$cid, Auth::id(), Auth::seesMoney() ? 'true' : 'false', DB::arr($ids), DB::arr($ids)]);
        foreach ($rows as &$r) {
            $r['doc_fields'] = is_string($r['doc_fields'] ?? null) ? (json_decode($r['doc_fields'], true) ?: []) : ($r['doc_fields'] ?? []);
        }
        return $rows;
    }

    /** Returns a human-readable conflict reason if a waiting document's OCR/PO metadata contradicts the target lorry. */
    public static function conflictReason(array $doc, array $load): ?string
    {
        $normCode = static fn(?string $v): string => strtoupper(preg_replace('/[^A-Za-z0-9]/', '', (string)$v));
        $fields = is_array($doc['doc_fields'] ?? null) ? $doc['doc_fields'] : [];
        $docPlate = $normCode($fields['vehicle_no'] ?? $fields['plate'] ?? null);
        $loadPlate = $normCode($load['vehicle_no'] ?? null);
        if ($docPlate !== '' && $loadPlate !== '' && $docPlate !== $loadPlate) {
            return 'vehicle ' . trim((string)($fields['vehicle_no'] ?? $fields['plate'])) . ' does not match ' . $load['vehicle_no'];
        }
        $docPoId = isset($doc['doc_po_id']) ? (int)$doc['doc_po_id'] : 0;
        if ($docPoId > 0 && isset($load['po_id']) && $docPoId !== (int)$load['po_id']) {
            return 'linked to a different purchase order';
        }
        $docRef = $fields['purchase_ref'] ?? $fields['ref_no'] ?? null;
        if (is_numeric($docRef) && isset($load['ref_no']) && (int)$docRef !== (int)$load['ref_no']) {
            return "Ref #$docRef does not match Ref #{$load['ref_no']}";
        }
        $docPf = $normCode($fields['proforma_no'] ?? null);
        $loadPf = $normCode($load['proforma_no'] ?? null);
        if ($docPf !== '' && $loadPf !== '' && $docPf !== $loadPf) {
            return 'proforma ' . trim((string)$fields['proforma_no']) . ' does not match ' . $load['proforma_no'];
        }
        $docSeller = trim((string)($fields['seller'] ?? $fields['vendor'] ?? $fields['supplier'] ?? ''));
        $loadParty = trim((string)($load['party'] ?? ''));
        $loadPartyShort = trim((string)($load['party_name'] ?? ''));
        if ($docSeller !== '' && $loadParty !== '') {
            $matches = stripos($loadParty, $docSeller) !== false
                || stripos($docSeller, $loadParty) !== false
                || ($loadPartyShort !== '' && (stripos($loadPartyShort, $docSeller) !== false || stripos($docSeller, $loadPartyShort) !== false))
                || max(NameMatch::score($docSeller, $loadParty), NameMatch::score($docSeller, $loadPartyShort)) >= 0.45;
            if (!$matches) {
                return "supplier $docSeller does not match {$load['party']}";
            }
        }
        return null;
    }

    private static function payment(array $a, int $cid): array
    {
        $document = V::int($a, 'document_id', false);
        $docData = $document !== null ? self::readPaymentDocument($cid, $document) : null;
        $ocr = $docData['fields'] ?? [];
        $disagreements = [];
        if ($ocr) {
            if (isset($a['amount'], $ocr['amount']) && is_numeric($a['amount']) && abs((float)$a['amount'] - (float)$ocr['amount']) >= 0.01) {
                $disagreements['amount'] = 'Entered ' . Fmt::inr((float)$a['amount'], 2) . ', voucher reads ' . Fmt::inr((float)$ocr['amount'], 2);
            }
            if (isset($a['voucher_date'], $ocr['voucher_date']) && (string)$a['voucher_date'] !== (string)$ocr['voucher_date']) {
                $disagreements['voucher_date'] = "Entered {$a['voucher_date']}, voucher reads {$ocr['voucher_date']}";
            }
            if (isset($a['payment_reference'], $ocr['payment_reference'])
                && strcasecmp(preg_replace('/\s+/', '', (string)$a['payment_reference']), preg_replace('/\s+/', '', (string)$ocr['payment_reference'])) !== 0) {
                $disagreements['payment_reference'] = "Entered {$a['payment_reference']}, voucher reads {$ocr['payment_reference']}";
            }
            if (isset($a['ref_no'], $ocr['ref_no']) && (int)$a['ref_no'] !== (int)$ocr['ref_no']) {
                $disagreements['ref_no'] = "Entered Ref {$a['ref_no']}, voucher reads Ref {$ocr['ref_no']}";
            }
            if (isset($a['vendor'], $ocr['vendor'])) {
                $enteredVendor = trim((string)$a['vendor']);
                $ocrVendor = trim((string)$ocr['vendor']);
                if ($enteredVendor !== '' && $ocrVendor !== ''
                    && stripos($enteredVendor, $ocrVendor) === false && stripos($ocrVendor, $enteredVendor) === false
                    && NameMatch::score($enteredVendor, $ocrVendor) < 0.7) {
                    $disagreements['vendor'] = "Entered supplier $enteredVendor, voucher reads $ocrVendor";
                }
            }
            if (isset($a['payment_kind'], $ocr['payment_kind'])
                && strtolower(trim((string)$a['payment_kind'])) !== '' && strtolower(trim((string)$ocr['payment_kind'])) !== ''
                && strcasecmp(trim((string)$a['payment_kind']), trim((string)$ocr['payment_kind'])) !== 0) {
                $disagreements['payment_kind'] = "Entered {$a['payment_kind']}, voucher reads {$ocr['payment_kind']}";
            }
            // Only fill fields that the user/model did not supply; explicit disagreements are surfaced below.
            $a += $ocr;
        }
        $reason = V::str($a, 'override_reason', false, 500);
        $ocrReason = V::str($a, 'ocr_override_reason', false, 500);
        if ($disagreements && !$ocrReason && !$reason) {
            return [[
                'missing' => ['Confirm whether to use the voucher OCR figures or your entered values'],
                'ocr_disagreements' => $disagreements,
                'ocr_read' => $ocr,
                'entered' => array_intersect_key($a, $disagreements),
                'say' => 'Voucher #' . $document . ' disagrees with the entered payment details (' . implode('; ', $disagreements) . '). Ask the user which values are right.',
            ], null, false];
        }
        $named = array_filter(array_intersect_key($a, array_flip(['vendor', 'ref_no', 'commodity', 'grade'])), fn($v) => $v !== null && $v !== '');
        if (!$named && ($order = PurchaseOrderResolver::selected($cid, PurchaseOrderResolver::PAYABLE))) $a['ref_no'] = $order['ref_no'];
        $matches = PurchasePayment::options($a);
        if (count($matches) !== 1) {
            $choices = array_column($matches ?: PurchaseOrderResolver::find([], PurchaseOrderResolver::PAYABLE, 15), 'label');
            $say = match (true) {
                !$choices => 'There is no open purchase order to pay.',
                (bool)$matches => 'More than one purchase order matches. Which one is this payment for?',
                (bool)$named => 'No open purchase order matched that. Which purchase order is this payment for?',
                default => 'Which purchase order is this payment for? Give the supplier or the Ref.',
            };
            return [['missing' => [$matches ? 'Choose a purchase Ref' : 'Supplier or open purchase Ref'],
                'matching_deals' => $matches, 'choices' => $choices, 'say' => $say], null, false];
        }
        $deal = $matches[0];
        $heardAs = $deal['fuzzy'] ? "You said “{$a['vendor']}”. Check that {$deal['party']} is the right supplier." : null;
        $amount = V::num($a, 'amount', false, 0.01);
        $date = V::date($a, 'voucher_date', false);
        $reference = V::str($a, 'payment_reference', false, 100);
        $accountId = V::int($a, 'bank_ledger_id', false);
        $kind = V::oneOf($a, 'payment_kind', ['advance','final']);
        $missing = [];
        foreach (['Payment amount' => $amount, 'Date paid' => $date, 'Voucher or bank reference' => $reference,
            'Bank or cash ledger' => $accountId, 'Advance or final payment' => $kind] as $label => $value) {
            if ($value === null) $missing[] = $label;
        }
        // Bills less TDS, freight, claims, cash cutting and payments: the agent tells the owner this before asking the amount.
        $balance = Settlement::breakdown((int)$deal['id']);
        if ($missing) return [['missing' => $missing, 'deal' => $deal, 'balance' => $balance,
            'payment_ledgers' => $accountId ? [] : PurchasePayment::accounts()], null, false];
        $account = PurchasePayment::account($accountId);
        if ($kind === 'final' && !$deal['settlement_approved']) return [['missing' => ['Owner approval of the settlement'], 'deal' => $deal], null, false];
        $review = Settlement::paymentReview((int)$deal['id'], $a + ['date' => $date]);
        $cut = $review['cash_discount'];
        if ($cut['ask']) return [['missing' => ['Does this immediate payment get cash cutting?'], 'deal' => $deal,
            'rate_percent' => $cut['percent'], 'basis_before_cutting' => $cut['basis'],
            'choices' => ['Apply the agreed rate', 'Skip this payment', 'Do not ask again for this deal']], null, false];
        $limit = $review['available'];
        $applied = round($amount + $cut['amount'], 2);
        if ($applied > $limit && !$reason) return [['missing' => ['Owner reason for paying more than the available amount'],
            'proposed_amount' => $applied, 'available_amount' => $limit, 'deal' => $deal], null, false];
        $fields = ['po_id' => (int)$deal['id'], 'party_ledger_id' => $deal['party_ledger_id'], 'amount' => $amount,
            'bank_ledger_id' => $accountId, 'voucher_date' => $date, 'payment_reference' => $reference, 'payment_kind' => $kind,
            'override_reason' => $reason, 'document_id' => $document, 'cash_discount_decision' => $cut['decision'],
            'cash_discount_basis' => $cut['basis'], 'expected_cash_cutting' => $cut['amount'],
            'expected_po_status' => $deal['status'],
            'expected_settlement_approved' => (bool)$deal['settlement_approved'],
            'expected_balance' => round((float)$balance['balance'], 2),
            'expected_doc_revision' => $docData['revision'] ?? null];
        $lines = [['Supplier', $deal['party']], ['Purchase Ref', (string)$deal['ref_no']], ['Paid from', $account['name']],
            ['Date', $date], ['Reference', $reference], ['Payment', Fmt::inr($amount, 2) . ' · ' . ucfirst($kind)],
            ...$balance['lines'], ...array_map(fn($l) => ['Not settled yet · ' . $l[0], $l[1]], $balance['open'])];
        if ($cut['amount'] > 0) {
            $lines[] = ['Amount cleared', Fmt::inr($applied, 2)];
            $lines[] = ['Cash cutting', Fmt::inr($cut['amount'], 2) . ' at ' . $cut['percent'] . '%'];
        } elseif ($cut['decision'] === 'stop') {
            $lines[] = ['Cash cutting', 'Skip this and future payments on this deal'];
        } elseif ($cut['decision'] === 'skip') {
            $lines[] = ['Cash cutting', 'Skip for this payment'];
        }
        $tax = PurchaseTax::position($deal['party_ledger_id'], $date);
        if ($tax['applicable']) {
            $lines[] = ['Supplier purchases in FY ' . $tax['financial_year'], Fmt::inr($tax['purchase_total'], 2)];
            $lines[] = ['Purchase TDS threshold', Fmt::inr($tax['threshold'], 2) . ' · ' . $tax['rate'] . '% above the threshold'];
        }
        if ($disagreements) $lines[] = ['Voucher OCR override', implode('; ', $disagreements) . ($ocrReason ? " ($ocrReason)" : '')];
        if ($reason) $lines[] = ['Reason for additional payment', $reason];
        if ($document !== null) $lines[] = ['Evidence', "Supplier payment voucher #$document"];
        return self::card('record_purchase_payment', $fields, $cid, 'Record supplier payment', $lines, note: $heardAs,
            extraResult: $heardAs ? ['say' => $heardAs] : []);
    }

    private static function readPaymentDocument(int $cid, int $id): array
    {
        $doc = self::attachmentDetails($cid, [$id])[0] ?? null;
        if (!$doc || $doc['type'] !== 'supplier_payment_voucher' || $doc['status'] !== 'read') {
            throw new HttpError('Select the supplier payment voucher from this conversation.', 422);
        }
        $reading = Documents::get($id);
        $fields = $reading['fields'] ?? [];
        $revision = [
            'id' => $id,
            'sha256' => (string)($doc['sha256'] ?? $reading['sha256'] ?? ''),
            'fields_hash' => hash('sha256', json_encode($fields, JSON_UNESCAPED_UNICODE)),
        ];
        if ((float)$reading['confidence'] < Rules::num('ocr_min_confidence', 0.7)) {
            return ['fields' => [], 'revision' => $revision];
        }
        $min = Rules::num('ocr_min_confidence', 0.7);
        $out = [];
        $map = ['vendor' => 'vendor', 'paid_on' => 'voucher_date', 'amount' => 'amount', 'reference' => 'payment_reference',
            'payment_kind' => 'payment_kind', 'purchase_ref' => 'ref_no'];
        foreach ($map as $source => $key) {
            if (isset($fields[$source]) && is_scalar($fields[$source]) && (float)($fields['_field_confidence'][$source] ?? 1) >= $min) {
                $out[$key] = $fields[$source];
            }
        }
        return ['fields' => $out, 'revision' => $revision];
    }

    /** Prepare a concise lorry posting confirmation card including PO progress context. */
    public static function postLorryProposal(array $load, int $cid): array
    {
        if (!$load['can_post']) {
            return [['missing' => $load['posting_blocks'] ?: ['Complete the lorry checks']], ['type' => 'lorry', 'load' => Agent::lorryCard($load)], false];
        }
        $poRow = DB::one('SELECT rate_per_kg, status FROM purchase_orders WHERE id = ?', [(int)$load['po_id']]);
        $excRows = DB::all("SELECT id, kind, status, amount FROM exceptions WHERE load_id = ? AND status <> 'cleared' ORDER BY id", [(int)$load['id']]);
        $progress = Agent::poProgressForLoad($load);
        $fmtKg = static fn(float $kg): string => rtrim(rtrim(number_format($kg, 3), '0'), '.') . ' kg';
        $lines = [
            ['Bill', $load['bill_no']],
            ['Amount', Fmt::inr((float)$load['bill_amount'], 2)],
            ['Received at Theni', $fmtKg((float)$load['theni_net_kg'])],
        ];
        if ($progress) {
            $lines[] = ['Order progress', "Ordered {$fmtKg($progress['ordered_kg'])} · This lorry {$fmtKg($progress['this_lorry_kg'])} · Remaining after posting {$fmtKg($progress['remaining_kg'])}"];
        }
        $note = $progress ? "{$progress['summary']} — Confirm to post to books?" : 'Confirm to post to books?';
        $extra = $progress ? ['po_progress' => $progress, 'say' => "{$progress['summary']}. Confirm to post to books."] : [];
        return self::card('post_lorry', [
            'load_id' => (int)$load['id'],
            'expected_load_status' => $load['status'],
            'expected_theni_net_kg' => $load['theni_net_kg'] === null ? null : (float)$load['theni_net_kg'],
            'expected_origin_net_kg' => $load['origin_net_kg'] === null ? null : (float)$load['origin_net_kg'],
            'expected_bill_amount' => $load['bill_amount'] === null ? null : (float)$load['bill_amount'],
            'expected_exceptions_hash' => hash('sha256', json_encode($excRows, JSON_UNESCAPED_UNICODE)),
            'expected_rate_per_kg' => $poRow ? (float)$poRow['rate_per_kg'] : null,
            'expected_po_status' => $poRow['status'] ?? null,
        ], $cid, "Post lorry {$load['vehicle_no']} · Ref {$load['ref_no']}", $lines, 'Post to books', $note, $extra);
    }

    public static function card(string $action, array $fields, int $cid, string $title, array $lines, string $button = 'Yes', ?string $note = null, array $extraResult = []): array
    {
        $token = Agent::mint($action, $fields, $cid);
        $card = ['type' => 'confirm', 'token' => $token,
            'title' => $title, 'lines' => $lines, 'button' => $button, 'decline' => true];
        if ($note !== null && $note !== '') $card['note'] = $note;
        return [['prepared' => true, 'details' => $lines] + $extraResult, $card, true];
    }

    public static function execute(string $action, array $payload): array
    {
        $changed = 'Details changed since this card was prepared; review the updated values.';
        switch ($action) {
            case 'record_purchase_payment':
                $poId = (int)($payload['po_id'] ?? 0);
                $po = $poId ? DB::one('SELECT status FROM purchase_orders WHERE id = ? FOR UPDATE', [$poId]) : null;
                if (!$po || (isset($payload['expected_po_status']) && $po['status'] !== $payload['expected_po_status'])) {
                    throw new HttpError($changed, 409);
                }
                if (array_key_exists('expected_settlement_approved', $payload)) {
                    $chart = DB::value("SELECT 1 FROM deduction_charts WHERE po_id = ? AND status = 'approved' LIMIT 1", [$poId]);
                    if ($payload['expected_settlement_approved'] && !$chart) {
                        throw new HttpError($changed, 409);
                    }
                }
                if (isset($payload['expected_balance'])) {
                    $nowBalance = round((float)Settlement::breakdown($poId)['balance'], 2);
                    if (abs($nowBalance - (float)$payload['expected_balance']) >= 0.01) {
                        throw new HttpError($changed, 409);
                    }
                }
                if (!empty($payload['expected_doc_revision']['id'])) {
                    $rev = $payload['expected_doc_revision'];
                    $docRow = DB::one('SELECT sha256, fields, evidence_superseded_at, status FROM documents WHERE id = ? FOR UPDATE', [(int)$rev['id']]);
                    $fieldsHash = hash('sha256', json_encode(is_string($docRow['fields'] ?? null) ? (json_decode($docRow['fields'], true) ?: []) : ($docRow['fields'] ?? []), JSON_UNESCAPED_UNICODE));
                    if (!$docRow || $docRow['evidence_superseded_at'] !== null || $docRow['status'] !== 'read'
                        || (string)$docRow['sha256'] !== (string)($rev['sha256'] ?? '')
                        || $fieldsHash !== (string)($rev['fields_hash'] ?? '')) {
                        throw new HttpError($changed, 409);
                    }
                }
                $payment = PurchasePayment::post($payload + ['via' => 'agent']);
                return ['text' => "Payment voucher {$payment['voucher_no']} saved.", 'voucher_id' => $payment['id']];
            case 'save_purchase_plan':
                if (isset($payload['expected_load_status'])) {
                    $l = DB::one('SELECT status FROM loads WHERE id = ? FOR UPDATE', [(int)$payload['load_id']]);
                    if (!$l || $l['status'] === 'rejected' || $l['status'] !== $payload['expected_load_status']) throw new HttpError($changed, 409);
                }
                $plan = PurchasePlanning::save((int)$payload['load_id'], $payload, 'agent');
                $out = ['text' => $plan['noted_message'] ?? 'Material plan saved. It will appear in the purchase checklist.', 'plan' => $plan];
                if (!empty($plan['suggested_milling'])) $out['suggested_milling'] = $plan['suggested_milling'];
                return $out;
            case 'review_arrival_quality':
                if (isset($payload['expected_load_status'])) {
                    $l = DB::one('SELECT status FROM loads WHERE id = ? FOR UPDATE', [(int)$payload['load_id']]);
                    if (!$l || $l['status'] !== $payload['expected_load_status']) throw new HttpError($changed, 409);
                }
                $review = Claims::reviewArrival((int)$payload['load_id'], $payload + ['via' => 'agent']);
                return ['text' => $review['claim_id']
                    ? "Quality claim {$review['claim_id']} saved. " . ($review['outbox_id'] ? 'The approved report was queued for email.' : 'The supplier letter is ready to review.')
                    : 'Arrival quality review saved. No dispute was recorded.'];
            case 'send_supplier_claim':
                $claim = DB::one('SELECT status, amount FROM exceptions WHERE id = ? FOR UPDATE', [(int)$payload['claim_id']]);
                if (!$claim
                    || (isset($payload['expected_claim_status']) && $claim['status'] !== $payload['expected_claim_status'])
                    || (array_key_exists('expected_claim_amount', $payload)
                        && ((($claim['amount'] === null) !== ($payload['expected_claim_amount'] === null))
                            || ($claim['amount'] !== null && abs((float)$claim['amount'] - (float)$payload['expected_claim_amount']) >= 0.01)))) {
                    throw new HttpError($changed, 409);
                }
                $mail = Claims::sendLetter((int)$payload['claim_id'], (int)$payload['draft_id'], $payload['expected_supplier_email'] ?? null);
                return ['text' => 'The approved supplier letter was queued for email.', 'outbox_id' => $mail['id']];
            case 'create_purchase_rule':
                $rule = PurchaseRules::save($payload, via: 'agent');
                return ['text' => 'Purchase rule saved.', 'rule_id' => $rule['id']];
            case 'waive_load_evidence':
                if (isset($payload['expected_load_status'])) {
                    $l = DB::one('SELECT status FROM loads WHERE id = ? FOR UPDATE', [(int)$payload['load_id']]);
                    if (!$l || $l['status'] !== $payload['expected_load_status']) throw new HttpError($changed, 409);
                }
                $load = LoadEvidence::change((int)$payload['load_id'], ['action' => 'waive', 'kind' => $payload['kind'], 'reason' => $payload['reason']]);
                return ['text' => 'Evidence waiver saved.', 'card' => ['type' => 'lorry', 'load' => Agent::lorryCard($load)]];
            case 'assign_load_documents':
                $loadId = (int)$payload['load_id'];
                if (!empty($payload['expected_docs'])) {
                    foreach ($payload['expected_docs'] as $exp) {
                        $d = DB::one('SELECT status, load_id, match_status, sha256, evidence_superseded_at FROM documents WHERE id = ? FOR UPDATE', [(int)$exp['id']]);
                        if (!$d || $d['status'] !== 'read' || $d['load_id'] !== null || $d['match_status'] !== 'unmatched'
                            || $d['evidence_superseded_at'] !== null || (string)$d['sha256'] !== (string)$exp['sha256']) {
                            throw new HttpError($changed, 409);
                        }
                    }
                }
                foreach ($payload['document_ids'] as $id) Documents::assign((int)$id, (int)$payload['po_id'], $loadId, false);
                $load = Loads::crossCheck($loadId, !Documents::isLiveEvidence($payload['document_ids']));
                return ['text' => 'Documents attached and the lorry checklist updated.', 'card' => ['type' => 'lorry', 'load' => Agent::lorryCard($load)]];
            case 'post_lorry':
                $loadRow = DB::one('SELECT ld.status, ld.theni_net_kg, ld.origin_net_kg, ld.bill_amount, ld.arrival_delivery_place, p.rate_per_kg, p.status AS po_status
                    FROM loads ld JOIN purchase_orders p ON p.id = ld.po_id WHERE ld.id = ? FOR UPDATE', [(int)$payload['load_id']]);
                $excNow = DB::all("SELECT id, kind, status, amount FROM exceptions WHERE load_id = ? AND status <> 'cleared' ORDER BY id", [(int)$payload['load_id']]);
                $excHashNow = hash('sha256', json_encode($excNow, JSON_UNESCAPED_UNICODE));
                if (!$loadRow
                    || (isset($payload['expected_load_status']) && $loadRow['status'] !== $payload['expected_load_status'])
                    || (isset($payload['expected_rate_per_kg']) && abs((float)$loadRow['rate_per_kg'] - (float)$payload['expected_rate_per_kg']) >= 0.0001)
                    || (isset($payload['expected_theni_net_kg']) && abs((float)$loadRow['theni_net_kg'] - (float)$payload['expected_theni_net_kg']) >= 0.001)
                    || (array_key_exists('expected_origin_net_kg', $payload) && ((($loadRow['origin_net_kg'] === null) !== ($payload['expected_origin_net_kg'] === null))
                        || ($loadRow['origin_net_kg'] !== null && abs((float)$loadRow['origin_net_kg'] - (float)$payload['expected_origin_net_kg']) >= 0.001)))
                    || (array_key_exists('expected_bill_amount', $payload) && ((($loadRow['bill_amount'] === null) !== ($payload['expected_bill_amount'] === null))
                        || ($loadRow['bill_amount'] !== null && abs((float)$loadRow['bill_amount'] - (float)$payload['expected_bill_amount']) >= 0.01)))
                    || (isset($payload['expected_exceptions_hash']) && $excHashNow !== $payload['expected_exceptions_hash'])
                    || (isset($payload['expected_po_status']) && $loadRow['po_status'] !== $payload['expected_po_status'])) {
                    throw new HttpError($changed, 409);
                }
                $load = Loads::post((int)$payload['load_id'], 'agent');
                $tds = isset($load['tds']['tds']) ? ' TDS ' . Fmt::inr($load['tds']['tds']) . ' was booked.' : '';
                return ['text' => 'Purchase voucher and stock receipt posted.' . $tds, 'card' => ['type' => 'lorry', 'load' => Agent::lorryCard($load)]];
            case 'decide_exception':
                $exc = DB::one('SELECT status, amount, detail FROM exceptions WHERE id = ? FOR UPDATE', [(int)$payload['exception_id']]);
                if (!$exc
                    || (isset($payload['expected_status']) && $exc['status'] !== $payload['expected_status'])
                    || (array_key_exists('expected_amount', $payload)
                        && ((($exc['amount'] === null) !== ($payload['expected_amount'] === null))
                            || ($exc['amount'] !== null && abs((float)$exc['amount'] - (float)$payload['expected_amount']) >= 0.01)))
                    || (array_key_exists('expected_detail_hash', $payload)
                        && hash('sha256', (string)($exc['detail'] ?? '')) !== $payload['expected_detail_hash'])) {
                    throw new HttpError($changed, 409);
                }
                $alter = $payload['decision'] === 'alter' ? ['amount' => $payload['amount']] : null;
                $result = Loads::decide((int)$payload['exception_id'], $payload['decision'], $alter, $payload['note'] ?? null);
                return ['text' => 'Claim decision saved.', 'claim_id' => (int)$result['id']];
            default:
                throw new HttpError('Unknown purchase action.', 422);
        }
    }
}
