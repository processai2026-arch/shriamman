<?php
declare(strict_types=1);

namespace App\Ai;

use App\Core\Fmt;
use App\Core\Auth;
use App\Core\DB;
use App\Core\HttpError;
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
    public const ACTIONS = [
        'record_purchase_payment' => ['manager', 'accountant'],
        'save_purchase_plan' => ['manager', 'accountant', 'mill', 'store'],
        'review_arrival_quality' => ['manager', 'accountant'],
        'send_supplier_claim' => ['owner'],
        'create_purchase_rule' => ['owner'],
        'waive_load_evidence' => ['owner'],
        'assign_load_documents' => ['manager', 'accountant', 'mill', 'store'],
        'post_lorry' => ['manager', 'accountant'],
        'decide_exception' => ['manager', 'accountant'],
    ];

    public const PHRASES = [
        'record_purchase_payment' => 'confirm payment',
        'save_purchase_plan' => 'confirm material plan',
        'review_arrival_quality' => 'confirm quality review',
        'send_supplier_claim' => 'confirm send claim',
        'create_purchase_rule' => 'confirm purchase rule',
        'waive_load_evidence' => 'confirm evidence waiver',
        'assign_load_documents' => 'confirm lorry documents',
        'post_lorry' => 'confirm lorry posting',
        'decide_exception' => 'confirm claim decision',
    ];

    public const TO_ACTION = [
        'draft_purchase_payment' => 'record_purchase_payment',
        'draft_purchase_plan' => 'save_purchase_plan',
        'draft_arrival_quality' => 'review_arrival_quality',
        'draft_supplier_claim_email' => 'send_supplier_claim',
        'draft_purchase_rule' => 'create_purchase_rule',
        'draft_evidence_waiver' => 'waive_load_evidence',
        'draft_attach_lorry_documents' => 'assign_load_documents',
        'post_lorry' => 'post_lorry',
        'decide_exception' => 'decide_exception',
    ];

    public const INSTRUCTIONS = <<<'TXT'
For purchase work, first identify the current step and call purchase_step once when the step changes to read any matching instructions. Follow those instructions within your permissions. Use database lookups and ask one short question when more information is needed. An explicit user confirmation is required for action cards. For lorry evidence, read the lorry checklist with find_lorry. Show the existing checks and counts, distinguish unreadable from missing, and explain any hold. If a document is unlinked, ask which lorry before proposing to attach it. Ask whether a received load has a quality dispute, and whether it is planned for production or storage. Use the actual load ID from the ERP. Ask for the date or when to check the plan. A plan never moves stock. Keep a shortage or quality dispute open while the owner negotiates. For a quality claim, tell the owner when approval will send the report and ask them to check the recipient displayed on the card. Use email_report=download_only if the owner wants to keep the report for download without emailing it. When given a supplier payment voucher, ask which purchase it belongs to using the supplier and amount, show the existing balance, separate advance and final payments, and ask for the source ledger, date and reference if unknown. When asking whether cash cutting applies, use cash_discount_decision=stop for an explicit No or do not ask again, and use skip only if the user says it is for this payment only. Never infer this decision from another question. Record only a payment the user says was made. The ERP does not transfer funds. For pending purchase tasks use purchase_checklist, and for seasonal demand, overpayments and historical stock discrepancies use purchase_insights.
TXT;

    public static function tools(): array
    {
        $s = ['type' => 'string'];
        $i = ['type' => 'integer'];
        $n = ['type' => 'number'];
        $choice = fn(array $values) => ['type' => 'string', 'enum' => $values];
        return [
            self::tool('purchase_step', 'Read owner rules for the current purchase step. Call it once on entering a purchase step.', ['stage' => $choice(PurchaseRules::STAGES)], ['stage']),
            self::tool('draft_purchase_payment', 'Find an open purchase by vendor/ref and amount, or prepare confirmation for a payment already made. Include the transaction date and voucher or bank reference. Ask whether advance or final.', [
                'vendor' => $s, 'ref_no' => $i, 'amount' => $n, 'bank_ledger_id' => $i, 'voucher_date' => $s, 'document_id' => $i,
                'payment_reference' => $s, 'payment_kind' => $choice(['advance','final']), 'override_reason' => $s,
                'cash_discount_decision' => $choice(['apply','skip','stop']), 'cash_discount_basis' => $n,
            ]),
            self::tool('draft_purchase_plan', 'Propose a material plan for a received lorry. Ask if moving to production or holding, and when to move or review. Date may be explicitly unknown.', [
                'load_id' => $i, 'disposition' => $choice(['production','storage']), 'planned_on' => $s, 'notes' => $s,
            ], ['load_id','disposition']),
            self::tool('draft_arrival_quality', 'Propose recording no quality dispute, or raise one with the actual type and source/description in note and an estimated amount. The claim does not book a deduction.', [
                'load_id' => $i, 'outcome' => $choice(['no_dispute','claim']), 'reason' => $choice(array_keys(Claims::QUALITY)),
                'note' => $s, 'amount' => $n, 'basis' => $choice(['amount','weight']), 'kg' => $n, 'rate' => $n,
                'email_report' => $choice(['send_after_confirmation','download_only']),
            ], ['load_id','outcome']),
            self::tool('draft_supplier_claim_email', 'Show a saved supplier letter and propose emailing it after the owner approves.', ['claim_id' => $i], ['claim_id']),
            self::tool('draft_purchase_rule', 'Prepare an owner-requested purchase rule for confirmation. It can guide questions, approvals or tasks in its own stage.', [
                'stage' => $choice(PurchaseRules::STAGES), 'category' => $choice(PurchaseRules::CATEGORIES), 'instruction' => $s,
            ], ['stage','category','instruction']),
            self::tool('draft_evidence_waiver', 'Prepare an owner-requested waiver of a missing item explicitly marked can_waive. Ask the owner for the reason.', [
                'load_id' => $i, 'kind' => $choice(['gps_photo','mill_voucher','rc']), 'reason' => $s,
            ], ['load_id','kind','reason']),
            self::tool('draft_attach_lorry_documents', 'Propose linking unassigned documents from the current conversation to one identified lorry.', [
                'load_id' => $i, 'document_ids' => ['type' => 'array', 'items' => $i],
            ], ['load_id','document_ids']),
        ];
    }

    private static function tool(string $name, string $description, array $props, array $required = []): array
    {
        return ['name' => $name, 'description' => $description,
            'schema' => ['type' => 'object', 'properties' => $props, 'required' => $required]];
    }

    public static function propose(string $name, array $a, int $cid): array
    {
        $action = self::TO_ACTION[$name] ?? throw new HttpError('Unknown purchase action.', 422);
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
                'expected_supplier_email' => $letter['claim']['email']], $cid,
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
            $docs = array_column(self::attachments($cid, $ids), null, 'id');
            $lines = $context;
            foreach ($ids as $id) {
                $doc = $docs[$id] ?? null;
                if (!$doc || $doc['status'] !== 'read' || $doc['load_id'] !== null || $doc['match_status'] !== 'unmatched'
                    || !in_array($doc['type'], ['lorry_receipt','mill_voucher','origin_weighbridge','theni_weighbridge','proforma',
                        'gps_photo','declaration_194c','tax_invoice','bill_of_supply','rc','material_report'], true)) {
                    throw new HttpError('Choose a readable lorry document from this chat that is still waiting for a match.', 422);
                }
                $lines[] = ['Document', ucfirst(str_replace('_', ' ', $doc['type'])) . " #$id"];
            }
            return self::card($action, ['load_id' => (int)$load['id'], 'po_id' => (int)$load['po_id'], 'document_ids' => $ids], $cid,
                'Attach documents to lorry', $lines, 'Attach documents');
        }
        if ($action === 'waive_load_evidence') {
            $kind = V::oneOf($a, 'kind', ['gps_photo','mill_voucher','rc']);
            $item = array_column($load['evidence']['items'] ?? [], null, 'kind')[$kind] ?? null;
            if (!$item || !$item['can_waive']) throw new HttpError('This evidence cannot be waived. Review the lorry checklist.', 422);
            $reason = V::str($a, 'reason', true, 500);
            return self::card($action, ['load_id' => (int)$load['id'], 'kind' => $kind, 'reason' => $reason], $cid,
                'Waive missing evidence', [...$context, ['Document', $item['label']], ['Reason', $reason]]);
        }
        if ($action === 'save_purchase_plan') {
            $fields = PurchasePlanning::fields($a) + ['load_id' => (int)$load['id']];
            $disposition = $fields['disposition'] === 'production' ? 'Move into production' : 'Hold in inventory';
            return self::card($action, $fields, $cid, 'Save material plan',
                [...$context, ['Plan', $disposition], ['Planned or review date', $fields['planned_on'] ?? 'To be decided'], ['Notes', $fields['notes'] ?? 'None']]);
        }
        $outcome = V::oneOf($a, 'outcome', ['no_dispute','claim']);
        if (!$outcome) return [['missing' => ['Whether there is a quality dispute']], null, false];
        $fields = ['load_id' => (int)$load['id'], 'outcome' => $outcome];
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
            if (Auth::is('owner') && $emailChoice !== 'download_only') {
                $email = trim((string)DB::value('SELECT email FROM ledgers WHERE id = ?', [$load['party_ledger_id']]));
                if (filter_var($email, FILTER_VALIDATE_EMAIL)) {
                    $fields['send_supplier_email'] = true;
                    $fields['expected_supplier_email'] = $email;
                    $lines[] = ['Email report after approval', $email];
                } elseif ($emailChoice === 'send_after_confirmation') {
                    throw new HttpError('Add the supplier email or save the report for download.', 422);
                }
            }
        }
        return self::card($action, $fields, $cid, 'Record arrival quality', $lines);
    }

    public static function attachments(int $cid, array $ids = []): array
    {
        if (!Auth::is('manager', 'accountant', 'mill', 'store')) return [];
        return DB::all("SELECT DISTINCT d.id, d.doc_type AS type, d.status, d.load_id, d.match_status,
            l.vehicle_no, p.ref_no
            FROM ai_messages m JOIN documents d ON d.id = ANY(m.attachments) OR d.parent_id = ANY(m.attachments)
            JOIN documents root ON root.id = COALESCE(d.parent_id, d.id)
            LEFT JOIN loads l ON l.id = d.load_id LEFT JOIN purchase_orders p ON p.id = COALESCE(d.po_id, l.po_id)
            WHERE m.conversation_id = ? AND m.role = 'user' AND d.uploaded_by = ?
              AND (root.live_conversation_id IS NULL OR root.live_conversation_id = m.conversation_id)
              AND d.evidence_superseded_at IS NULL AND d.doc_type NOT IN ('voice_note','bank_statement','bank_page')
              AND (?::boolean OR d.doc_type <> 'supplier_payment_voucher')
              AND (cardinality(?::bigint[]) = 0 OR d.id = ANY(?::bigint[]))
            ORDER BY d.id DESC LIMIT 20", [$cid, Auth::id(), Auth::seesMoney() ? 'true' : 'false', DB::arr($ids), DB::arr($ids)]);
    }

    private static function payment(array $a, int $cid): array
    {
        $document = V::int($a, 'document_id', false);
        if ($document !== null) $a += self::readPaymentDocument($cid, $document);
        $matches = PurchasePayment::options($a);
        if (count($matches) !== 1) return [[
            'missing' => [count($matches) > 1 ? 'Choose a purchase Ref' : 'Supplier or open purchase Ref'],
            'matching_deals' => $matches,
        ], null, false];
        $deal = $matches[0];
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
        if ($missing) return [['missing' => $missing, 'deal' => $deal, 'payment_ledgers' => $accountId ? [] : PurchasePayment::accounts()], null, false];
        $account = PurchasePayment::account($accountId);
        if ($kind === 'final' && !$deal['settlement_approved']) return [['missing' => ['Owner approval of the settlement'], 'deal' => $deal], null, false];
        $review = Settlement::paymentReview((int)$deal['id'], $a + ['date' => $date]);
        $cut = $review['cash_discount'];
        if ($cut['ask']) return [['missing' => ['Does this immediate payment get cash cutting?'], 'deal' => $deal,
            'rate_percent' => $cut['percent'], 'basis_before_cutting' => $cut['basis'],
            'choices' => ['Apply the agreed rate', 'Skip this payment', 'Do not ask again for this deal']], null, false];
        $limit = $review['available'];
        $reason = V::str($a, 'override_reason', false, 500);
        $applied = round($amount + $cut['amount'], 2);
        if ($applied > $limit && !$reason) return [['missing' => ['Owner reason for paying more than the available amount'],
            'proposed_amount' => $applied, 'available_amount' => $limit, 'deal' => $deal], null, false];
        $fields = ['po_id' => (int)$deal['id'], 'party_ledger_id' => $deal['party_ledger_id'], 'amount' => $amount,
            'bank_ledger_id' => $accountId, 'voucher_date' => $date, 'payment_reference' => $reference, 'payment_kind' => $kind,
            'override_reason' => $reason, 'document_id' => $document, 'cash_discount_decision' => $cut['decision'],
            'cash_discount_basis' => $cut['basis'], 'expected_cash_cutting' => $cut['amount']];
        $lines = [['Supplier', $deal['party']], ['Purchase Ref', (string)$deal['ref_no']], ['Paid from', $account['name']],
            ['Date', $date], ['Reference', $reference], ['Payment', Fmt::inr($amount, 2) . ' · ' . ucfirst($kind)],
            ['Current booked balance', Fmt::inr((float)$deal['balance'], 2)]];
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
        if ($reason) $lines[] = ['Reason for additional payment', $reason];
        if ($document !== null) $lines[] = ['Evidence', "Supplier payment voucher #$document"];
        return self::card('record_purchase_payment', $fields, $cid, 'Record supplier payment', $lines);
    }

    private static function readPaymentDocument(int $cid, int $id): array
    {
        $doc = self::attachments($cid, [$id])[0] ?? null;
        if (!$doc || $doc['type'] !== 'supplier_payment_voucher' || $doc['status'] !== 'read') {
            throw new HttpError('Select the supplier payment voucher from this conversation.', 422);
        }
        $reading = Documents::get($id);
        if ((float)$reading['confidence'] < Rules::num('ocr_min_confidence', 0.7)) return [];
        $fields = $reading['fields'] ?? [];
        $min = Rules::num('ocr_min_confidence', 0.7);
        $out = [];
        $map = ['vendor' => 'vendor', 'paid_on' => 'voucher_date', 'amount' => 'amount', 'reference' => 'payment_reference',
            'payment_kind' => 'payment_kind', 'purchase_ref' => 'ref_no'];
        foreach ($map as $source => $key) {
            if (isset($fields[$source]) && is_scalar($fields[$source]) && (float)($fields['_field_confidence'][$source] ?? 1) >= $min) {
                $out[$key] = $fields[$source];
            }
        }
        return $out;
    }

    public static function card(string $action, array $fields, int $cid, string $title, array $lines, string $button = 'Yes'): array
    {
        $token = Agent::mint($action, $fields, $cid);
        return [['prepared' => true, 'details' => $lines], ['type' => 'confirm', 'token' => $token,
            'title' => $title, 'lines' => $lines, 'button' => $button, 'decline' => true], true];
    }

    public static function execute(string $action, array $payload): array
    {
        switch ($action) {
            case 'record_purchase_payment':
                $payment = PurchasePayment::post($payload);
                return ['text' => "Payment voucher {$payment['voucher_no']} saved.", 'voucher_id' => $payment['id']];
            case 'save_purchase_plan':
                PurchasePlanning::save((int)$payload['load_id'], $payload, 'agent');
                return ['text' => 'Material plan saved. It will appear in the purchase checklist.'];
            case 'review_arrival_quality':
                $review = Claims::reviewArrival((int)$payload['load_id'], $payload);
                return ['text' => $review['claim_id']
                    ? "Quality claim {$review['claim_id']} saved. " . ($review['outbox_id'] ? 'The approved report was queued for email.' : 'The supplier letter is ready to review.')
                    : 'Arrival quality review saved. No dispute was recorded.'];
            case 'send_supplier_claim':
                $mail = Claims::sendLetter((int)$payload['claim_id'], (int)$payload['draft_id'], $payload['expected_supplier_email'] ?? null);
                return ['text' => 'The approved supplier letter was queued for email.', 'outbox_id' => $mail['id']];
            case 'create_purchase_rule':
                $rule = PurchaseRules::save($payload, via: 'agent');
                return ['text' => 'Purchase rule saved.', 'rule_id' => $rule['id']];
            case 'waive_load_evidence':
                $load = LoadEvidence::change((int)$payload['load_id'], ['action' => 'waive', 'kind' => $payload['kind'], 'reason' => $payload['reason']]);
                return ['text' => 'Evidence waiver saved.', 'card' => ['type' => 'lorry', 'load' => Agent::lorryCard($load)]];
            case 'assign_load_documents':
                $loadId = (int)$payload['load_id'];
                foreach ($payload['document_ids'] as $id) Documents::assign((int)$id, (int)$payload['po_id'], $loadId, false);
                $load = Loads::crossCheck($loadId, !Documents::isLiveEvidence($payload['document_ids']));
                return ['text' => 'Documents attached and the lorry checklist updated.', 'card' => ['type' => 'lorry', 'load' => Agent::lorryCard($load)]];
            case 'post_lorry':
                $load = Loads::post((int)$payload['load_id'], 'agent');
                $tds = isset($load['tds']['tds']) ? ' TDS ' . Fmt::inr($load['tds']['tds']) . ' was booked.' : '';
                return ['text' => 'Purchase voucher and stock receipt posted.' . $tds, 'card' => ['type' => 'lorry', 'load' => Agent::lorryCard($load)]];
            case 'decide_exception':
                $alter = $payload['decision'] === 'alter' ? ['amount' => $payload['amount']] : null;
                $result = Loads::decide((int)$payload['exception_id'], $payload['decision'], $alter, $payload['note'] ?? null);
                return ['text' => 'Claim decision saved.', 'claim_id' => (int)$result['id']];
            default:
                throw new HttpError('Unknown purchase action.', 422);
        }
    }
}
