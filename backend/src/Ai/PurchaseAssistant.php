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
    public const INSTRUCTIONS = <<<'TXT'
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
                if (!$doc || !self::attachable($doc)) {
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
