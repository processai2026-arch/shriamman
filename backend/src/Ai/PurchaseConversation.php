<?php
declare(strict_types=1);

namespace App\Ai;

use App\Core\Auth;
use App\Core\DB;
use App\Core\Fmt;
use App\Core\HttpError;
use App\Core\Rules;
use App\Core\V;
use App\Domain\Ledgers;
use App\Domain\Loads;
use App\Domain\Purchase;
use App\Domain\PurchaseDeliverySchedule;

/** The pending terms live in the chat, independently of model context and Live session lifetime. */
final class PurchaseConversation
{
    private const MARKER = 'purchase-conversation ';
    public const VENDOR_POSTAL_REPLY_MASK = '[Supplier postal details provided.]';
    public const VENDOR_PHONE_REPLY_MASK = '[Supplier phone number provided.]';
    private const PAY = ['advance' => 'Advance', 'against_lr' => 'Against LR', 'cad' => 'Cash against documents', 'credit' => 'Credit'];

    /** The four conversational workflows, generated from Metadata/workflows.json. */
    public static function tools(): array
    {
        return Meta::tools('conversation');
    }

    /** @return string[] fields of a workflow that the user should not see repeated back in plain text */
    private static function privateFields(string $tool): array
    {
        return array_keys(array_filter(Meta::workflow($tool)['fields'] ?? [], fn($f) => !empty($f['private'])));
    }

    /** Lock order for preparation and approval is conversation, then token, then business rows. */
    public static function lock(int $cid): void
    {
        if (!DB::value('SELECT id FROM ai_conversations WHERE id = ? AND user_id = ? AND NOT archived FOR UPDATE', [$cid, Auth::id()])) {
            throw new HttpError('Open one of your own chats first.', 404);
        }
    }

    public static function state(int $cid): array
    {
        $content = DB::value("SELECT content FROM ai_messages WHERE conversation_id = ? AND role = 'tool'
            AND left(content, ?) = ? ORDER BY id DESC LIMIT 1", [$cid, strlen(self::MARKER), self::MARKER]);
        return $content ? json_decode(substr($content, strlen(self::MARKER)), true, flags: JSON_THROW_ON_ERROR) : [];
    }

    private static function save(int $cid, array $state): void
    {
        DB::insert('ai_messages', ['conversation_id' => $cid, 'role' => 'tool',
            'content' => self::MARKER . json_encode($state, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)]);
    }

    /** Remembers the order this conversation is working on (PurchaseOrderResolver::selected), leaving every draft as it is. */
    public static function rememberSelectedPo(int $cid, int $poId, int $refNo): void
    {
        $state = self::state($cid);
        $next = self::withSelectedPo($state, $poId, $refNo);
        if ($next !== $state) self::save($cid, $next);
    }

    private static function withSelectedPo(array $state, int $poId, int $refNo): array
    {
        $state['selected_po_id'] = $poId;
        $state['last_po_ref'] = $refNo;
        return $state;
    }

    public static function activate(int $cid, string $tool, ?string $token, ?array $card = null): void
    {
        $state = self::state($cid);
        if ($previous = $state['active'] ?? null) unset($state[$previous]['token']);
        if ($token === null) unset($state['active'], $state[$tool]);
        else {
            $state['active'] = $tool;
            $state[$tool] = ['token' => $token, 'card' => $card];
        }
        self::save($cid, $state);
    }

    /**
     * The user closed the pinned step to move on. An open draft keeps what was entered (calling its tool again resumes
     * it) but stops being the current step; a lorry follow-up goes back to the purchase checklist, which keeps
     * reminding. Returns the name of what was closed, or null when nothing was open.
     */
    public static function setAside(int $cid): ?string
    {
        return DB::tx(function () use ($cid) {
            self::lock($cid);
            $state = self::state($cid);
            $tool = $state['active'] ?? null;
            if ($tool !== null && isset($state[$tool])) {
                $name = $tool === Meta::ACTION_TOOL ? ($state[$tool]['card']['workflow'] ?? $state[$tool]['card']['title'] ?? 'ERP entry')
                    : (Meta::workflow($tool)['label'] ?? $tool);
                if ($tool === Meta::ACTION_TOOL) {
                    unset($state[$tool]);
                } else {
                    unset($state[$tool]['token'], $state[$tool]['card']);
                    $state['set_aside'] = $tool;
                }
                unset($state['active']);
                if ($tool === 'draft_purchase_payment' && isset($state['pending_payment_load'])) {
                    $state['arrival_question'] ??= ['load_id' => (int)$state['pending_payment_load']];
                    unset($state['pending_payment_load']);
                }
            } elseif (isset($state['arrival_question']) || isset($state['pending_payment_load'])) {
                if (!isset($state['arrival_question']) && isset($state['pending_payment_load'])) {
                    $state['arrival_question'] = ['load_id' => (int)$state['pending_payment_load']];
                } else {
                    unset($state['arrival_question']);
                }
                unset($state['pending_payment_load']);
                $name = 'Lorry follow-up';
            } else {
                return null;
            }
            self::save($cid, $state);
            return $name;
        });
    }

    public static function currentCard(int $cid): ?array
    {
        $state = self::state($cid);
        $draft = $state[$state['active'] ?? ''] ?? [];
        if (isset($draft['card'])) return $draft['card'];
        // Older conversations already have a question or approval stored in their history.
        // Strictly read-only: never mutate conversation state on GET reads.
        if (!$draft) return isset($state['arrival_question']) ? (self::followUp($cid, false)['card'] ?? null) : null;
        $rows = DB::all("SELECT cards FROM ai_messages WHERE conversation_id = ? AND role = 'assistant'
            AND cards IS NOT NULL ORDER BY id DESC LIMIT 25", [$cid]);
        foreach ($rows as $row) {
            foreach (json_decode($row['cards'], true) ?? [] as $card) {
                if (isset($draft['token']) && ($card['token'] ?? null) === $draft['token']) return $card;
                if (isset($draft['question']) && ($card['type'] ?? null) === 'purchase_question'
                    && ($card['field'] ?? null) === $draft['question']) return $card;
            }
        }
        return isset($state['arrival_question']) ? (self::followUp($cid, false)['card'] ?? null) : null;
    }

    /**
     * The next arrival follow-up for this conversation's lorry, one source for Chat and Live Talk: the quality review
     * (owner, manager, accountant), then production or storage, then its date. The card is kept in the conversation state
     * with a stable step id, so an answer to an older question is refused.
     * @return array{load_id: int, stage: string, step: string, card: array}|null
     */
    /** Internal tool for a follow-up answer that needs no ERP card ("Later" on the payment question). */
    public const FOLLOW_UP_TOOL = 'arrival_follow_up';

    public static function followUp(int $cid, bool $persist = true): ?array
    {
        $state = self::state($cid);
        $follow = $state['arrival_question'] ?? null;
        $id = (int)($follow['load_id'] ?? (empty($state['active']) ? ($state['pending_payment_load'] ?? 0) : 0));
        $load = $id ? DB::one("SELECT ld.id, ld.status, ld.quality_checked_at, ld.vehicle_no, ld.po_id, p.ref_no, s.name AS party
            FROM loads ld JOIN purchase_orders p ON p.id = ld.po_id JOIN ledgers s ON s.id = p.party_ledger_id
            WHERE ld.id = ? AND ld.status <> 'rejected'", [$id]) : null;
        $posted = ($load['status'] ?? null) === 'posted';
        $next = null;
        $paymentPaused = ($follow === null && !empty($state['pending_payment_load']) && (int)$state['pending_payment_load'] === $id);
        if ($load && !$posted && Auth::seesMoney() && !\App\Domain\LoadEvidence::qualityRecorded($load)) {
            $next = ['quality', 'Quality', Meta::ask('draft_arrival_quality', 'outcome'), ['No dispute'], 'Arrival quality'];
        } elseif ($load && $posted && !$paymentPaused && !in_array($id, $state['payments_offered'] ?? [], true) && Auth::seesMoney()
            && ($breakdown = \App\Domain\Settlement::breakdown((int)$load['po_id']))['balance'] > 0) {
            // Every document is verified and the purchase is booked: offer to record the supplier payment, showing how the
            // balance is made up (TDS, freight, claims, cash cutting) and what is still open.
            $pay = Meta::agent()['payment_follow_up'];
            $made = implode(', ', array_map(fn($l) => "{$l[0]} {$l[1]}", array_slice($breakdown['lines'], 0, -1)));
            $text = strtr($pay['question'], ['{vehicle}' => $load['vehicle_no'], '{party}' => $load['party'], '{ref}' => $load['ref_no']])
                . rtrim(strtr($pay['balance'], ['{amount}' => \App\Core\Fmt::inr($breakdown['balance'], 2)]), '.') . " ($made)."
                . ($breakdown['open'] ? ' Not settled yet: ' . implode('; ', array_map(fn($l) => "{$l[0]} {$l[1]}", $breakdown['open'])) . '.' : '');
            $next = ['payment', 'Payment', $text, $pay['choices'], 'Supplier payment'];
        } elseif ($load && !\App\Domain\PurchaseChecklist::plan($id)) {
            if (isset($follow['disposition'])) {
                $planChoices = $follow['disposition'] === 'production'
                    ? ['Process immediately', 'Wait 1 day', 'Wait 2 days', 'Date undecided']
                    : ['Date undecided'];
                $next = ['planning', 'Plan date', Meta::ask('draft_purchase_plan', 'planned_on', [], $follow['disposition'] === 'storage' ? 'storage' : null), $planChoices, 'Material plan'];
            } elseif ($posted) {
                $next = ['planning', 'Material plan', 'When will you process this material?',
                    ['Process immediately', 'Wait 1 day', 'Wait 2 days', 'Storage (choose date)'], 'Material plan'];
            } else {
                $next = ['planning', 'Material plan', Meta::ask('draft_purchase_plan', 'disposition'), ['Production', 'Storage'], 'Material plan'];
            }
        }
        if ($next === null) {
            if ($persist && $follow !== null) {
                unset($state['arrival_question']);
                self::save($cid, $state);
            }
            return null;
        }
        [$step, $field, $text, $choices, $workflow] = $next;
        $card = $follow['card'] ?? null;
        if (($card['field'] ?? null) !== $field || ($card['text'] ?? null) !== $text) {
            $card = self::question($field, $text, $choices)['card'];
            $card['reply_label'] = $field;
            $card['workflow'] = $workflow;
            // Deterministic step_id from logical card state so read-only currentCard() and assertStep() always agree without DB writes.
            $card['step_id'] = 'f-' . substr(sha1(json_encode([$cid, $id, $step, $field, $text], JSON_UNESCAPED_UNICODE)), 0, 22);
            if ($persist) {
                $state['arrival_question'] = ['load_id' => $id, 'step' => $step, 'card' => $card] + array_intersect_key($follow ?? [], ['disposition' => true]);
                self::save($cid, $state);
            }
        }
        return ['load_id' => $id, 'stage' => match ($step) { 'quality' => 'evidence', 'payment' => 'payment', default => 'planning' },
            'step' => $step, 'card' => $card, 'party' => $load['party'], 'ref_no' => (int)$load['ref_no']];
    }

    /** Opening payment entry pauses the follow-up card without permanently marking payment offered until saved or declined. */
    private static function paymentStart(int $cid, int $loadId): void
    {
        $state = self::state($cid);
        $state['pending_payment_load'] = $loadId;
        unset($state['arrival_question']);
        self::save($cid, $state);
    }

    /** The payment question was answered ("Later" or saved): never ask it again in this chat, and close the follow-up. */
    private static function paymentOffered(int $cid, int $loadId): void
    {
        $state = self::state($cid);
        $state['payments_offered'] = array_values(array_unique([...($state['payments_offered'] ?? []), $loadId]));
        $state['arrival_question'] = ['load_id' => $loadId];
        if (($state['pending_payment_load'] ?? null) === $loadId) unset($state['pending_payment_load']);
        self::save($cid, $state);
    }

    /**
     * Documents uploaded in this conversation that were read, unattached, and plausibly match this lorry (vehicle, Ref,
     * proforma, supplier, or uploaded after any prior closed arrival in the thread). Conflicts are excluded and reported.
     * @return array{load_id: int, document_ids: int[], count: int, total_matching?: int, conflicts?: string[]}|null
     */
    public static function waitingDocuments(int $cid, int $loadId): ?array
    {
        [$matched, $conflicts] = self::classifyWaitingDocuments($cid, $loadId);
        if (!$matched) return null;
        $capped = array_slice($matched, 0, 12);
        return ['load_id' => $loadId, 'document_ids' => $capped, 'count' => count($capped),
            'total_matching' => count($matched), 'conflicts' => $conflicts];
    }

    /** @return array{0: int[], 1: string[]} [matching doc ids prioritized first, conflict descriptions] */
    private static function classifyWaitingDocuments(int $cid, int $loadId): array
    {
        $load = $loadId ? DB::one('SELECT ld.id, ld.po_id, ld.vehicle_no, ld.proforma_no, p.ref_no, s.name AS party, s.party_name
            FROM loads ld JOIN purchase_orders p ON p.id = ld.po_id JOIN ledgers s ON s.id = p.party_ledger_id
            WHERE ld.id = ?', [$loadId]) : null;
        $prevArrivalAt = $load ? DB::value("SELECT max(used_at) FROM ai_confirm_tokens
            WHERE conversation_id = ? AND action = 'record_lorry_arrival' AND used_at IS NOT NULL
              AND COALESCE((result->'card'->'load'->>'id')::bigint, 0) <> ?", [$cid, $loadId]) : null;
        $earlierOffered = $prevArrivalAt ? array_flip(array_map('intval', DB::all(
            "SELECT DISTINCT (jsonb_array_elements_text(payload->'document_ids'))::bigint AS id
             FROM ai_confirm_tokens WHERE conversation_id = ? AND action = 'assign_load_documents'
               AND COALESCE((payload->>'load_id')::bigint, 0) <> ?", [$cid, $loadId]
        ) ? array_column(DB::all(
            "SELECT DISTINCT (jsonb_array_elements_text(payload->'document_ids'))::bigint AS id
             FROM ai_confirm_tokens WHERE conversation_id = ? AND action = 'assign_load_documents'
               AND COALESCE((payload->>'load_id')::bigint, 0) <> ?", [$cid, $loadId]
        ), 'id') : [])) : [];
        $norm = static fn(?string $v): string => strtoupper(preg_replace('/[^A-Za-z0-9]/', '', (string)$v));
        $exactIds = [];
        $recentIds = [];
        $conflicts = [];
        $seen = [];
        foreach (PurchaseAssistant::attachmentDetails($cid) as $doc) {
            if (!PurchaseAssistant::attachable($doc)) continue;
            $docId = (int)$doc['id'];
            if (isset($seen[$docId])) continue;
            $seen[$docId] = true;
            if (!$load) {
                $recentIds[] = $docId;
                continue;
            }
            if ($conflict = PurchaseAssistant::conflictReason($doc, $load)) {
                $conflicts[] = ucfirst(str_replace('_', ' ', $doc['type'])) . " #$docId ($conflict)";
                continue;
            }
            $f = is_array($doc['doc_fields'] ?? null) ? $doc['doc_fields'] : [];
            $isExactMatch = ($norm($f['vehicle_no'] ?? $f['plate'] ?? null) !== '' && $norm($f['vehicle_no'] ?? $f['plate'] ?? null) === $norm($load['vehicle_no'] ?? null))
                || (is_numeric($f['purchase_ref'] ?? $f['ref_no'] ?? null) && (int)($f['purchase_ref'] ?? $f['ref_no']) === (int)$load['ref_no'])
                || ((int)($doc['doc_po_id'] ?? 0) > 0 && (int)$doc['doc_po_id'] === (int)$load['po_id'])
                || ($norm($f['proforma_no'] ?? null) !== '' && $norm($f['proforma_no'] ?? null) === $norm($load['proforma_no'] ?? null));
            if (!$isExactMatch && $prevArrivalAt && (isset($earlierOffered[$docId]) || (isset($doc['doc_created_at']) && $doc['doc_created_at'] < $prevArrivalAt))) {
                $conflicts[] = ucfirst(str_replace('_', ' ', $doc['type'])) . " #$docId (belongs to an earlier arrival batch)";
                continue;
            }
            if ($isExactMatch) $exactIds[] = $docId;
            else $recentIds[] = $docId;
        }
        return [array_values(array_unique([...$exactIds, ...$recentIds])), $conflicts];
    }

    /** "Later" on the payment question: stop asking for this lorry; the checklist keeps the balance to pay. */
    public static function paymentLater(int $cid): string
    {
        $next = self::followUp($cid);
        if (($next['step'] ?? null) !== 'payment') return 'There is no payment question open.';
        self::paymentOffered($cid, $next['load_id']);
        return strtr(Meta::agent()['payment_follow_up']['later'], ['{ref}' => $next['ref_no']]);
    }

    /** Starts the follow-up for a lorry, or records the production or storage choice that leads to the date question. */
    public static function setFollowUp(int $cid, array $follow): void
    {
        $state = self::state($cid);
        $current = $state['arrival_question'] ?? [];
        $state['arrival_question'] = isset($follow['load_id']) && ($current['load_id'] ?? null) !== $follow['load_id']
            ? ['load_id' => (int)$follow['load_id']]
            : array_replace($current, $follow);
        self::save($cid, $state);
    }

    /** Carry the next arrival decision into the result of both clicked and spoken approval. */
    public static function advanceArrivalQuestions(int $cid, string $action, array $payload, array $result): array
    {
        if ($action === 'record_purchase_payment') {
            $state = self::state($cid);
            $pendingLoadId = (int)($state['pending_payment_load'] ?? 0);
            if ($pendingLoadId) {
                $pendingPo = (int)(DB::value('SELECT po_id FROM loads WHERE id = ?', [$pendingLoadId]) ?? 0);
                if ($pendingPo && $pendingPo === (int)($payload['po_id'] ?? 0)) {
                    self::paymentOffered($cid, $pendingLoadId);
                    self::setFollowUp($cid, ['load_id' => $pendingLoadId]);
                    $next = self::followUp($cid);
                    if ($next && $next['load_id'] === $pendingLoadId) {
                        $result['text'] = trim(($result['text'] ?? '') . ' ' . $next['card']['text']);
                        $result['follow_up'] = ['load_id' => $pendingLoadId, 'stage' => $next['stage'], 'card' => $next['card']];
                        $result['card'] ??= $next['card'];
                    }
                }
            }
            return $result;
        }
        $load = $result['card']['load'] ?? null;
        $id = (int)($payload['load_id'] ?? $load['id'] ?? 0);
        $posting = ['assign_load_documents', 'waive_load_evidence', 'post_lorry', 'review_arrival_quality'];
        if (!$id || !in_array($action, ['record_lorry_arrival', 'save_purchase_plan', ...$posting], true)) return $result;
        if ($action === 'record_lorry_arrival') {
            if (!$load || in_array($load['status'], ['posted', 'rejected'], true)) return $result;
            self::setFollowUp($cid, ['load_id' => $id]);
            // Photos uploaded earlier in this conversation, before the lorry existed: offer matching ones in one attach card.
            if ($waiting = self::waitingDocuments($cid, $id)) {
                // The arrival is already saved in this transaction: preparing the attach card must never undo it.
                try {
                    [, $attach] = Agent::runTool('draft_attach_lorry_documents', ['load_id' => $id, 'document_ids' => $waiting['document_ids']], $cid);
                } catch (HttpError $e) {
                    error_log('[agent] attach card after arrival not prepared: ' . $e->getMessage());
                    $attach = null;
                }
                if (!empty($attach['token'])) {
                    $moreNote = ($waiting['total_matching'] ?? $waiting['count']) > $waiting['count']
                        ? " (showing the latest {$waiting['count']} of {$waiting['total_matching']})"
                        : '';
                    $conflictNote = !empty($waiting['conflicts'])
                        ? ' Unrelated earlier documents from another lorry were kept separate (' . count($waiting['conflicts']) . ').'
                        : '';
                    $result['text'] = "Arrival recorded for {$load['vehicle_no']} on Ref {$load['ref_no']}. You uploaded {$waiting['count']} matching document(s) earlier in this chat{$moreNote}. "
                        . 'Confirm the card to attach them to this lorry so they are checked against each other.' . $conflictNote;
                    $result['arrival_card'] = $result['card'] ?? null;
                    $result['card'] = $attach;
                    $result['attach'] = $waiting;
                    return $result;
                }
            } elseif ([, $conflicts] = self::classifyWaitingDocuments($cid, $id)) {
                if ($conflicts) {
                    $result['document_conflicts'] = $conflicts;
                }
            }
        }
        // The last verified document posts the lorry: then ask about the supplier payment.
        if (in_array($action, $posting, true) && DB::value('SELECT status FROM loads WHERE id = ?', [$id]) === 'posted') {
            self::setFollowUp($cid, ['load_id' => $id]);
        }
        $next = self::followUp($cid);
        // While the arrival steps move on, say which documents are still outstanding; the checklist keeps reminding.
        $status = DB::value('SELECT status FROM loads WHERE id = ?', [$id]);
        $pending = $status !== null && !in_array($status, ['posted', 'rejected'], true) && $action !== 'record_lorry_arrival'
            ? \App\Domain\LoadEvidence::pendingText($id) : '';
        $waitingNow = $status !== null && !in_array($status, ['posted', 'rejected'], true) ? self::waitingDocuments($cid, $id) : null;
        if ($waitingNow) {
            // Named, not offered as a card: the open arrival question stays the card on screen. Asking "attach them" offers it.
            $pending = "{$waitingNow['count']} uploaded documents are waiting to be attached (ask me to attach them)" . ($pending !== '' ? "; $pending" : '');
        }
        if ($pending !== '') {
            $vehicle = (string)DB::value('SELECT vehicle_no FROM loads WHERE id = ?', [$id]);
            $result['text'] = trim(($result['text'] ?? '') . ' ' . strtr(Meta::agent()['documents_pending'], ['{vehicle}' => $vehicle, '{list}' => $pending]));
            $result['documents_pending'] = \App\Domain\LoadEvidence::pending($id);
        }
        if (!$next || $next['load_id'] !== $id) return $result;
        if ($action === 'record_lorry_arrival') {
            $conflictNote = !empty($result['document_conflicts'])
                ? ' Note: ' . count($result['document_conflicts']) . ' earlier document(s) looked unrelated to this lorry and were not attached.'
                : '';
            $result['text'] = "Arrival recorded for {$load['vehicle_no']} on Ref {$load['ref_no']}. Upload the receipt documents for cross-checking.$conflictNote";
        }
        $result['text'] .= ' ' . $next['card']['text'];
        $result['follow_up'] = ['load_id' => $id, 'stage' => $next['stage'], 'card' => $next['card']];
        $result['card'] ??= $next['card'];
        return $result;
    }

    /** Before a material plan is proposed: review quality first, then ask production or storage and the date. */
    public static function planningQuestion(int $cid, array $fields, string $words = ''): ?array
    {
        $next = self::followUp($cid);
        $ambig = $fields['ambiguous_date'] ?? null;
        if (!$ambig && !empty($fields['planned_on']) && $words !== '') {
            $spokenInfo = Meta::spokenDateInfo($words);
            if ($spokenInfo && !empty($spokenInfo['ambiguous']) && $fields['planned_on'] === ($spokenInfo['past_date'] ?? null)) {
                $ambig = $spokenInfo;
            }
        }
        if ($ambig && !empty($ambig['ambiguous']) && !empty($ambig['next_year_date'])) {
            $loadId = (int)($fields['load_id'] ?? ($next['load_id'] ?? 0));
            if ($next && $next['load_id'] === $loadId && $next['step'] === 'planning') {
                $card = $next['card'];
                $nextY = $ambig['next_year_date'];
                $pastY = $ambig['past_date'] ?? '';
                $card['text'] = $pastY
                    ? "That date ($pastY) is in the past. Did you mean $nextY? Confirm the full date with year."
                    : "Did you mean $nextY? Confirm the full date with year.";
                $card['choices'] = [$nextY, 'Date undecided'];
                $card['step_id'] = bin2hex(random_bytes(12));
                $state = self::state($cid);
                if (isset($state['arrival_question'])) {
                    $state['arrival_question']['card'] = $card;
                    self::save($cid, $state);
                }
                return ['card' => $card, 'result' => ['question' => $card['text'], 'choices' => $card['choices'],
                    'load_id' => $loadId, 'ambiguous_date' => $ambig]];
            }
        }
        if (($next['load_id'] ?? null) !== (int)($fields['load_id'] ?? 0)) return null;
        if ($next['step'] === 'quality') {
            $card = ['text' => 'Review the arrival quality first. ' . $next['card']['text']] + $next['card'];
            return ['card' => $card, 'result' => ['question' => $card['text'], 'choices' => $card['choices'], 'load_id' => $next['load_id']]];
        }
        $mode = V::oneOf($fields, 'mode', ['immediate', 'wait', 'storage']);
        $actionField = V::oneOf($fields, 'action', ['production', 'storage', 'immediate', 'wait']);
        if ($mode === 'immediate' || $mode === 'wait' || $actionField === 'immediate' || $actionField === 'wait'
            || (!empty($fields['planned_on']) && empty($fields['ambiguous_date']))) {
            return null;
        }
        $disposition = V::oneOf($fields, 'disposition', ['production', 'storage']);
        if ($disposition) {
            self::setFollowUp($cid, ['disposition' => $disposition]);
            $next = self::followUp($cid);
        }
        return ['card' => $next['card'], 'result' => ['question' => $next['card']['text'], 'choices' => $next['card']['choices'],
            'load_id' => $next['load_id']] + ($disposition ? ['disposition' => $disposition] : [])];
    }

    public static function prepare(string $name, array $a, int $cid, string $source, string $words): array
    {
        return DB::tx(function () use ($name, $a, $cid, $source, $words) {
            self::lock($cid);
            $state = self::state($cid);
            $previous = $state[$name] ?? [];
            $draft = ($a['start_new'] ?? null) === 'yes' ? [] : $previous;
            $fields = $draft['fields'] ?? [];
            $provided = array_intersect_key($a, array_column(self::tools(), 'schema', 'name')[$name]['properties']);
            unset($provided['text'], $provided['skip'], $provided['start_new']);
            $provided = array_filter($provided, fn($v) => is_scalar($v) && $v !== '' && $v !== null);
            if ($name === 'draft_purchase_order' && array_key_exists('delivery_plans', $a)) $provided['delivery_plans'] = $a['delivery_plans'];
            // Reject hallucinated/ungrounded grade values that do not appear in the user's words.
            if (isset($provided['grade']) && $words !== '') {
                $gradeWord = trim(mb_strtolower((string)$provided['grade']));
                if ($gradeWord === '' || !preg_match('/(?<![\pL\pN])' . preg_quote($gradeWord, '/') . '(?![\pL\pN])/u', mb_strtolower($words))) {
                    unset($provided['grade']);
                }
            }
            $provided = self::dropImpossible($provided);
            $notHeard = [];
            if ($name === 'draft_vendor') {
                // A private value must come from the user, not the model. Spoken digits and spelled codes count.
                foreach (self::privateFields($name) as $key) {
                    if (!isset($provided[$key]) || ($words !== '' && Meta::heard((string)$provided[$key], $words))) continue;
                    unset($provided[$key]);
                    $notHeard[] = Meta::label($name, $key);
                }
            }
            $phoneDecision = null;
            if ($name === 'draft_vendor' && ($state['active'] ?? null) === $name && ($draft['question'] ?? null) === 'phone') {
                $latest = (string)array_slice(explode("\n", trim($words)), -1)[0];
                $pending = $draft['phone_review'] ?? null;
                $phoneDecision = $pending ? self::phoneDecision($latest) : null;
                if ($phoneDecision !== null) {
                    // Apply exactly the number on the card. Model arguments cannot supply a replacement on Yes.
                    unset($draft['phone_review'], $provided['phone']);
                    if ($phoneDecision === 'yes') $provided['phone'] = $pending;
                } elseif ($source === 'voice' && isset($provided['phone']) && !preg_match('/^\s*(?:phone|mobile)(?:\s+number)?\s*:/i', $latest)) {
                    // A dictated number (already checked against the user's words) waits on the card for the user to confirm.
                    $draft['phone_review'] = self::phoneNumber($latest) ?? (string)$provided['phone'];
                    unset($provided['phone']);
                } elseif (isset($provided['phone'])) {
                    unset($draft['phone_review']);
                }
            }
            if ($name === 'draft_purchase_order' && !empty($a['text'])) {
                // Terms in a sentence come from the latest message only, never from an older one.
                $latest = $words === '' ? '' : (string)array_slice(explode("\n", trim($words)), -1)[0];
                $provided += self::purchaseText($latest ?: (string)$a['text']);
            }
            if (in_array($name, ['draft_purchase_order', 'draft_purchase_revision', 'draft_lorry_arrival'], true) && $words !== '') {
                $latest = (string)array_slice(explode("\n", trim($words)), -1)[0];
                $spokenLatest = Meta::spoken($latest);
                if (self::stripNegatedNumbers($spokenLatest) !== trim(preg_replace('/\s+/u', ' ', $spokenLatest))) {
                    $corrected = self::purchaseText($latest);
                    if ($name === 'draft_lorry_arrival') {
                        if (isset($corrected['qty_input'])) {
                            $unit = (string)($corrected['qty_unit'] ?? 'kg');
                            $factor = match ($unit) { 't' => 1000.0, 'qtl' => 100.0, default => 1.0 };
                            $provided['theni_net_kg'] = round((float)$corrected['qty_input'] * $factor, 3);
                        }
                    } else {
                        if (isset($corrected['qty_input'])) {
                            $provided['qty_input'] = $corrected['qty_input'];
                            if (isset($corrected['qty_unit'])) $provided['qty_unit'] = $corrected['qty_unit'];
                            unset($provided['qty_kg']);
                        }
                        if (isset($corrected['rate_input'])) {
                            $provided['rate_input'] = $corrected['rate_input'];
                            if (isset($corrected['rate_unit'])) $provided['rate_unit'] = $corrected['rate_unit'];
                        }
                    }
                }
            }
            if ($name === 'draft_purchase_order' && $source === 'voice') {
                // Strip bare/redundant advance_terms before $before snapshot so it never triggers a false "Not heard: Advance terms."
                if (isset($provided['advance_terms'])) {
                    $spokenPayment = $words !== '' ? self::statedPayment($words) : null;
                    $effectivePayment = $spokenPayment ?? $provided['payment_terms'] ?? $fields['payment_terms'] ?? null;
                    if ($effectivePayment === 'advance' && self::bareAdvance((string)$provided['advance_terms'])) unset($provided['advance_terms']);
                }
                $before = $provided;
                $provided = self::spokenPurchaseTerms($provided, $words, $draft['question'] ?? null, $fields);
                foreach (array_diff_key($before, $provided) as $key => $_) $notHeard[] = Meta::label($name, $key);
            }
            if ($name === 'draft_purchase_revision') {
                // "advance" is the payment term itself, never an amount or timing.
                if (isset($provided['advance_terms']) && self::bareAdvance((string)$provided['advance_terms'])) unset($provided['advance_terms']);
                if ($source === 'voice' && $words !== '') {
                    $before = $provided;
                    $provided = self::spokenRevisionTerms($provided, $words, $draft['question'] ?? null, $fields);
                    foreach (array_diff_key($before, $provided) as $key => $_) $notHeard[] = Meta::label($name, $key);
                }
                // Terms said in this turn, for when the tool call leaves them out. revision() uses them only if nothing else changes.
                if ($said = self::revisionTermsSaid((string)array_slice(explode("\n", trim($words)), -1)[0])) $draft['said_terms'] = $said;
            }
            // Ground proforma_no on draft_lorry_arrival: never accept an invented unheard proforma number unless heard in
            // words, already on this draft, read from a matching doc in this conversation, or on the matched PO/lorry.
            $arrivalPreScope = [];
            if ($name === 'draft_lorry_arrival') {
                $scopeRef = isset($provided['ref_no']) ? (int)$provided['ref_no'] : (isset($fields['ref_no']) ? (int)$fields['ref_no'] : null);
                $scopePoId = $draft['po_id'] ?? ($scopeRef ? (int)(DB::value('SELECT id FROM purchase_orders WHERE ref_no = ?', [$scopeRef]) ?: 0) : null);
                $scopeVehicle = V::vehicle(V::str($provided, 'vehicle_no', false, 30) ?? V::str($fields, 'vehicle_no', false, 30));
                $arrivalPreScope = array_filter([
                    'po_id' => $scopePoId ?: null,
                    'ref_no' => $scopeRef ?: null,
                    'vehicle_no' => $scopeVehicle,
                ], fn($v) => $v !== null);
            }
            if ($name === 'draft_lorry_arrival' && isset($provided['proforma_no'])) {
                $pf = trim((string)$provided['proforma_no']);
                if (!self::proformaGrounded($pf, $cid, $words, $fields['proforma_no'] ?? null, $arrivalPreScope['po_id'] ?? null, $arrivalPreScope['vehicle_no'] ?? null)) {
                    unset($provided['proforma_no']);
                    $notHeard[] = Meta::label($name, 'proforma_no');
                }
            }
            // Quantity, rate and weight are never refused for not being heard (the figure may still be right), but one
            // that is not in the user's own words stays highlighted on the card until it is said or typed.
            $checkLines = self::CHECK_LINES[$name] ?? [];
            if ($source === 'voice' && $checkLines) {
                $qtyUnit = (string)($provided['qty_unit'] ?? $fields['qty_unit'] ?? 'kg');
                $rateUnit = (string)($provided['rate_unit'] ?? $fields['rate_unit'] ?? 'kg');
                $docTheniKg = $name === 'draft_lorry_arrival' && isset($provided['theni_net_kg'])
                    ? (self::extractFromUploadedDocs($cid, $arrivalPreScope, false)['theni_net_kg'] ?? null)
                    : null;
                foreach ($checkLines as $key => $_) {
                    if (!isset($provided[$key])) continue;
                    $expUnit = match ($key) {
                        'qty_input' => $qtyUnit,
                        'qty_kg', 'theni_net_kg' => 'kg',
                        'rate_input' => $rateUnit,
                        default => null,
                    };
                    $matchesDocWeight = $key === 'theni_net_kg' && $docTheniKg !== null && abs((float)$provided[$key] - $docTheniKg) < 0.001;
                    if ($matchesDocWeight || ($words !== '' && self::heardNumber((float)$provided[$key], $words, $expUnit, $key))) unset($draft['unheard'][$key]);
                    else $draft['unheard'][$key] = true;
                }
                foreach (['qty_input' => 'qty_kg', 'qty_kg' => 'qty_input'] as $key => $other) {
                    if (isset($provided[$key])) unset($draft['unheard'][$other]);
                }
            }
            if (isset($provided['qty_input'])) unset($fields['qty_kg']);
            if (isset($provided['qty_kg'])) unset($fields['qty_input'], $fields['qty_unit']);
            if ($name === 'draft_lorry_arrival') {
                if (isset($provided['ref_no'])) $fields = array_diff_key($fields, array_flip(array_diff(self::ORDER_WORDS, array_keys($provided))));
                $plate = fn($value) => strtoupper(preg_replace('/[^A-Za-z0-9]/', '', (string)$value));
                if (isset($fields['vehicle_no'], $provided['vehicle_no']) && $plate($fields['vehicle_no']) !== $plate($provided['vehicle_no'])) {
                    unset($fields['delivery_place']);
                }
                foreach (['proforma_no', 'delivery_plan_no'] as $identity) {
                    if (isset($fields[$identity], $provided[$identity])
                        && strcasecmp((string)$fields[$identity], (string)$provided[$identity]) !== 0) {
                        unset($fields['delivery_place']);
                    }
                }
                $hasVehicle = isset($provided['vehicle_no']) || isset($fields['vehicle_no'])
                    || (isset($provided['delivery_place']) && isset(self::extractFromUploadedDocs($cid, $arrivalPreScope, false)['vehicle_no']));
                if (!$hasVehicle || ($provided['delivery_place'] ?? null) !== self::statedArrivalDelivery($words)) {
                    unset($provided['delivery_place']);
                }
                if (!empty($draft['doc_extracted'])) {
                    foreach (array_keys($provided) as $k) unset($draft['doc_extracted'][$k]);
                }
            }
            if (isset($provided['rate_input']) && (float)($fields['rate_input'] ?? -1) !== (float)$provided['rate_input']
                && !isset($provided['rate_unit'])) unset($fields['rate_unit']);
            if ($words !== '') {
                $latestLow = mb_strtolower(trim((string)array_slice(explode("\n", trim($words)), -1)[0]));
                if ($name === 'draft_purchase_order' && isset($provided['commodity'], $fields['commodity'])) {
                    $prevItems = self::matchRawItems((string)$fields['commodity'], null);
                    if (count($prevItems) === 1 && strcasecmp((string)$provided['commodity'], (string)$prevItems[0]['name']) !== 0) {
                        $nextItems = self::matchRawItems((string)$provided['commodity'], $provided['grade'] ?? null, $words);
                        $commWords = [...array_merge(...array_values(Meta::glossary()['commodities'])), ...Meta::words('grades')];
                        $hasSpokenCommodity = preg_match('/(?<![\pL\pN])(?:' . Meta::alternation($commWords) . ')(?![\pL\pN])/iu', $latestLow) === 1;
                        if (!$hasSpokenCommodity && count($nextItems) > 1
                            && in_array((int)$prevItems[0]['id'], array_column($nextItems, 'id'), true)) {
                            unset($provided['commodity']);
                        }
                    }
                }
                if (isset($fields['grade'])
                    && preg_match_all('/(?<![\pL\pN])(' . Meta::alternation(Meta::words('grades')) . ')(?![\pL\pN])/iu', $latestLow, $gm)) {
                    $spokenGrades = array_map('mb_strtolower', $gm[1]);
                    $prevGrade = mb_strtolower(trim((string)$fields['grade']));
                    if ($prevGrade !== '' && !in_array($prevGrade, $spokenGrades, true)) {
                        unset($fields['grade']);
                    }
                }
            }
            if (isset($provided['commodity']) && strcasecmp((string)($fields['commodity'] ?? ''), (string)$provided['commodity']) !== 0) unset($fields['grade']);
            if (($provided['eta'] ?? null) === 'unknown') unset($fields['delivery_from'], $fields['delivery_to']);
            if (($provided['eta'] ?? null) === 'window' && isset($provided['delivery_from']) && !isset($provided['delivery_to'])) unset($fields['delivery_to']);
            if (isset($provided['delivery_from']) || isset($provided['delivery_to'])) {
                if (($fields['eta'] ?? '') === 'unknown') unset($fields['eta']);
            }
            if ($name === 'draft_purchase_revision' && isset($provided['ref_no'], $fields['ref_no']) && (int)$provided['ref_no'] !== (int)$fields['ref_no']) {
                $fields = [];
            }
            $orderWords = array_intersect_key($provided, array_flip(self::ORDER_WORDS));
            if ($orderWords || isset($provided['ref_no'])) unset($draft['list_orders']);
            // Saying the same supplier or item again keeps the chosen order; another supplier or item drops it and its Ref.
            $keepOrder = isset($draft['po_id']) && $orderWords && !isset($provided['ref_no'])
                && PurchaseOrderResolver::find(['po_id' => (int)$draft['po_id'], 'words' => $words] + $orderWords, self::orderStatuses($name), 1);
            if ($keepOrder) {
                if ($name === 'draft_purchase_revision') $provided = array_diff_key($provided, $orderWords);
            } elseif (isset($draft['po_id']) && $orderWords && !isset($provided['ref_no'])) {
                // Changes noted for one order never move to another.
                $fields = $name === 'draft_purchase_revision' ? [] : array_diff_key($fields, ['ref_no' => true]);
            }
            foreach ($keepOrder ? [] : [...self::ORDER_WORDS, 'ref_no'] as $selector) {
                if (isset($provided[$selector]) && (string)$provided[$selector] !== (string)($fields[$selector] ?? '')) {
                    if ($name === 'draft_lorry_arrival' && isset($draft['po_id'])) unset($fields['delivery_place']);
                    unset($draft['po_id'], $draft['mapped']);
                    if (!isset($provided['delivery_plan_no'])) unset($fields['delivery_plan_no']);
                }
            }
            if (($previous['question'] ?? null) !== 'party' && isset($provided['party'])
                && strcasecmp((string)$provided['party'], (string)($fields['party'] ?? '')) !== 0) {
                unset($draft['said']['party']);
            }
            if (($previous['question'] ?? null) !== 'vendor' && isset($provided['vendor'])
                && strcasecmp((string)$provided['vendor'], (string)($fields['vendor'] ?? '')) !== 0) {
                unset($draft['said']['vendor']);
            }
            if (($previous['question'] ?? null) !== 'broker' && isset($provided['broker'])
                && strcasecmp((string)$provided['broker'], (string)($fields['broker'] ?? '')) !== 0) {
                unset($draft['said']['broker']);
            }
            $kept = array_replace($fields, array_intersect_key($provided, array_flip([...self::ORDER_WORDS, 'ref_no'])));
            $fields = array_replace($fields, $provided);
            $draft['fields'] = $fields;
            $draft['_turn'] = ['previous_question' => $previous['question'] ?? null, 'words' => $words];
            $skip = array_fill_keys($draft['skip'] ?? [], true);
            $optional = self::optionalFields($name);
            $requested = is_array($a['skip'] ?? null) ? implode(',', array_filter($a['skip'], 'is_string')) : (string)($a['skip'] ?? '');
            $explicitSkips = $phoneDecision === null
                ? self::explicitSkips($name, $requested, $words, $previous['question'] ?? null, $optional, $draft, !empty($provided))
                : [];
            foreach ($explicitSkips as $key) {
                if (in_array($key, $optional, true) && !isset($provided[$key])) {
                    unset($fields[$key]);
                    $skip[$key] = true;
                    if ($key === 'phone') unset($draft['phone_review']);
                }
            }
            $draft['skip'] = array_keys(array_diff_key($skip, $provided));
            $draft['fields'] = $fields;
            $draft['source'] ??= $source;
            $draft['cid'] = $cid;
            try {
                $proposal = match ($name) {
                    'draft_purchase_order' => self::purchase($draft),
                    'draft_vendor' => isset($draft['phone_review']) ? self::phoneQuestion($draft['phone_review']) : self::vendor($draft),
                    'draft_purchase_revision' => self::revision($draft),
                    'draft_lorry_arrival' => self::arrival($draft),
                };
            } catch (HttpError $e) {
                // A value the order cannot take is not kept, so it does not stop the next change.
                $revising = $name === 'draft_purchase_revision';
                if ($revising) $draft['fields'] = $kept;
                $proposal = self::question($revising ? 'change' : ($previous['question'] ?? ''), $e->getMessage(), $revising ? array_keys(self::CHANGE_TERMS) : []);
            }
            if ($name === 'draft_purchase_order' && isset($draft['supplier'])) {
                $proposal['result']['supplier'] = $draft['supplier'];
            }
            if ($phoneDecision === 'yes') $proposal['result']['draft_field_confirmed'] = 'Phone';
            $action = $proposal['action'] ?? Meta::action($name);
            $payload = $proposal['payload'] ?? null;
            if ($notHeard) {
                $proposal['result']['not_heard'] = $notHeard;
                $proposal['result']['say'] = 'I did not catch ' . implode(' and ', $notHeard) . ' in what you said. Please say it again.';
            } elseif ($requested !== '' && !$explicitSkips && ($proposal['card']['type'] ?? null) === 'purchase_question' && !empty($proposal['card']['skip'])) {
                $proposal['result']['say'] = 'That optional field was not skipped automatically. Ask the user to say "skip" or tap Skip on screen.';
            }
            $check = array_values(array_unique(array_intersect_key($checkLines, $draft['unheard'] ?? [])));
            if ($check && ($proposal['card']['type'] ?? null) === 'confirm') {
                $proposal['result']['check_values'] = $check;
                $proposal['result']['say'] = trim(($proposal['result']['say'] ?? '') . ' Read back ' . implode(' and ', $check)
                    . ' from the card and ask the user to check it: that figure is not in their own words.');
            }
            $card = $proposal['card'];
            $draft['question'] = $card['field'] ?? null;
            $draft['token'] = null;
            if ($payload !== null) {
                $prior = isset($previous['token']) ? DB::one('SELECT payload FROM ai_confirm_tokens WHERE token = ?
                    AND used_at IS NULL AND expires_at > clock_timestamp()', [$previous['token']]) : null;
                $draft['token'] = $prior && json_decode($prior['payload'], true) == $payload && !isset($a['start_new'])
                    ? $previous['token'] : Agent::mint($action, $payload, $cid);
                $card['token'] = $draft['token'];
            }
            $card['workflow'] = Meta::workflow($name)['label'];
            if ($notHeard) {
                $card['note'] = $card['type'] === 'purchase_question' ? 'Not heard: ' . implode(', ', $notHeard) . '.'
                    : 'Not added because I did not hear it: ' . implode(', ', $notHeard) . '.';
            }
            if ($name === 'draft_lorry_arrival' && !empty($draft['doc_extracted'])) {
                $fromDocMap = [];
                $fromDocSummary = [];
                foreach (['ref_no', 'vendor', 'vehicle_no', 'proforma_no', 'theni_net_kg'] as $docKey) {
                    if (empty($draft['doc_extracted'][$docKey]) || !isset($draft['fields'][$docKey])) continue;
                    $val = $draft['fields'][$docKey];
                    $fromDocMap[$docKey] = $val;
                    $fromDocSummary[] = match ($docKey) {
                        'ref_no' => "Ref $val",
                        'vendor' => "Supplier $val",
                        'vehicle_no' => "Lorry $val",
                        'proforma_no' => "Proforma $val",
                        'theni_net_kg' => 'Actual net weight ' . self::weight((float)$val),
                    };
                }
                if ($fromDocSummary) {
                    $proposal['result']['from_documents'] = $fromDocMap;
                    if ($card['type'] === 'confirm') {
                        $docNote = 'Read from uploaded document(s): ' . implode(', ', $fromDocSummary) . ' — verify before confirming.';
                        $card['note'] = isset($card['note']) ? $card['note'] . ' ' . $docNote : $docNote;
                    }
                }
            }
            if ($check && $card['type'] === 'confirm') $card['check'] = $check;
            if ($card['type'] === 'purchase_question') {
                $card['draft_lines'] = self::draftLines($name, $draft);
                $card['skipped'] = array_map([self::class, 'replyLabel'], $draft['skip']);
                $currentField = (string)($card['field'] ?? '');
                $card['workflow_steps'] = self::workflowSteps($name, $draft, $currentField);
                $card['remaining_optional_count'] = count(self::remainingOptionalFields($name, $draft, $currentField));
                if ($phoneDecision === 'yes') $card['draft_feedback'] = 'Phone confirmed in this draft.';
                elseif (!empty($fromDocSummary)) $card['draft_feedback'] = 'Read from uploaded document(s): ' . implode(', ', $fromDocSummary) . '.';
                $prior = $previous['card'] ?? [];
                $step = $prior['step_id'] ?? null;
                unset($prior['step_id']);
                $card['step_id'] = $step && $prior === $card ? $step : bin2hex(random_bytes(12));
            }
            // A follow-up or a switch of task supersedes the previous approval, even when it needs more details.
            if (($old = $state['active'] ?? null) && $old !== $name) unset($state[$old]['token']);
            $state['active'] = $name;
            if (isset($draft['remember'])) $state = self::withSelectedPo($state, ...$draft['remember']);
            unset($draft['_turn'], $draft['remember']);
            $draft['card'] = $card;
            $state[$name] = $draft;
            self::save($cid, $state);
            $result = $proposal['result'];
            return [$result, $card, $payload !== null];
        });
    }

    /** Figures checked against the user's own words, by the card line that shows them. */
    private const CHECK_LINES = [
        'draft_purchase_order' => ['qty_input' => 'Order quantity', 'qty_kg' => 'Order quantity', 'rate_input' => 'Rate'],
        'draft_purchase_revision' => ['qty_input' => 'Quantity', 'qty_kg' => 'Quantity', 'rate_input' => 'Rate'],
        'draft_lorry_arrival' => ['theni_net_kg' => 'Received on this lorry'],
    ];

    /** What names an order besides its Ref. */
    private const ORDER_WORDS = ['vendor', 'commodity', 'grade'];

    /** @return string[] order statuses a workflow can work on */
    private static function orderStatuses(string $tool): array
    {
        return $tool === 'draft_purchase_revision' ? PurchaseOrderResolver::UNSETTLED : ['open'];
    }

    /** Leaves out numbers no order can have: a model filling a required-looking field with -1 or 0 must not spoil the draft. */
    private static function dropImpossible(array $provided): array
    {
        $bad = fn(string $key, bool $zero) => is_numeric($provided[$key] ?? null) && ($zero ? (float)$provided[$key] <= 0 : (float)$provided[$key] < 0);
        foreach (['qty_input' => 'qty_unit', 'rate_input' => 'rate_unit', 'qty_kg' => null, 'theni_net_kg' => null] as $key => $unit) {
            if ($bad($key, true)) unset($provided[$key], $provided[(string)$unit]);
        }
        foreach (['credit_days', 'cd_percent'] as $key) if ($bad($key, false)) unset($provided[$key]);
        return $provided;
    }

    /** "advance" or "payment terms advance" said as an advance amount: it only repeats the payment term. */
    private static function bareAdvance(string $terms): bool
    {
        return (bool)preg_match('/^(?:advance(?:\s+(?:payment|terms))?|payment\s+terms(?:\s+is|\s*:)?\s*advance|munpanam|அட்வான்ஸ்)$/iu',
            trim($terms, " \t\r\n.!?"));
    }

    /** Unit-aware & negation-aware heard check: "25 kg" never passes for 25,000 kg, and negated/dropped-decimal numbers never count. */
    private static function heardNumber(float $value, string $words, ?string $expectedUnit = null, string $fieldKey = ''): bool
    {
        $spoken = Meta::spoken($words);
        $negated = self::extractNegatedValues($spoken);
        $clean = self::stripNegatedNumbers($spoken);
        $unitWeight = ['kg' => 1.0, 'kgs' => 1.0, 'kilo' => 1.0, 'kilos' => 1.0, 'kilogram' => 1.0, 'kilograms' => 1.0, 'கிலோ' => 1.0,
            'qtl' => 100.0, 'quintal' => 100.0, 'quintals' => 100.0, 'குவிண்டால்' => 100.0,
            't' => 1000.0, 'ton' => 1000.0, 'tons' => 1000.0, 'tonne' => 1000.0, 'tonnes' => 1000.0, 'mt' => 1000.0, 'டன்' => 1000.0];
        $unitScale = ['thousand' => 1000.0, 'k' => 1000.0, 'aayiram' => 1000.0, 'ayiram' => 1000.0, 'ஆயிரம்' => 1000.0,
            'lakh' => 100000.0, 'lakhs' => 100000.0, 'lac' => 100000.0, 'lacs' => 100000.0, 'laksham' => 100000.0, 'latcham' => 100000.0, 'லட்சம்' => 100000.0, 'இலட்சம்' => 100000.0,
            'crore' => 10000000.0, 'crores' => 10000000.0, 'kodi' => 10000000.0, 'கோடி' => 10000000.0];
        $rateScale = ['kg' => 1.0, 'kilo' => 1.0, 'qtl' => 100.0, 'quintal' => 100.0, 'quintals' => 100.0, 'mt' => 1000.0, 'ton' => 1000.0, 'tonne' => 1000.0, 'tonnes' => 1000.0];

        $pattern = '/(\d[\d,]*(?:\.\d+)?)(?:\s*(per|\/)\s*)?(?:\s*(kg|kgs|kilo|kilos|kilogram|kilograms|கிலோ|qtl|quintal|quintals|குவிண்டால்|t|ton|tons|tonne|tonnes|mt|டன்|bag|bags|மூட்டை|mootai|moottai|lakh|lakhs|lac|lacs|laksham|latcham|லட்சம்|இலட்சம்|thousand|k|aayiram|ayiram|ஆயிரம்|crore|crores|kodi|கோடி)(?![\pL\pM\pN]))?/iu';
        if (!preg_match_all($pattern, $clean, $matches, PREG_SET_ORDER)) return false;

        $isRate = $fieldKey === 'rate_input';
        $isMass = in_array($fieldKey, ['qty_input', 'qty_kg', 'theni_net_kg'], true);
        $expMassUnit = $fieldKey === 'qty_input' ? ($expectedUnit ?? 'kg') : 'kg';
        $expMassFactor = $unitWeight[$expMassUnit] ?? null;

        foreach ($matches as $m) {
            $n = (float)str_replace(',', '', $m[1]);
            // If a later turn explicitly negated this exact figure ("25 ton\n25 ton illa 20 ton"), do not count earlier mentions.
            if ($negated && in_array(round($n, 4), $negated, true)) continue;
            $isPer = trim($m[2] ?? '') !== '';
            $u = mb_strtolower(trim($m[3] ?? ''));
            if ($isRate) {
                if ($isPer && isset($rateScale[$u])) {
                    $expRateFactor = $rateScale[$expectedUnit ?? 'kg'] ?? 1.0;
                    if (abs(($n / $rateScale[$u]) - ($value / $expRateFactor)) < 0.0005) return true;
                    continue;
                }
                if (isset($unitWeight[$u])) continue; // Do not match quantity weight figures against rate.
                if (isset($unitScale[$u])) {
                    if (abs($n * $unitScale[$u] - $value) < 0.0005) return true;
                    continue;
                }
                if (abs($n - $value) < 0.0005) return true;
                continue;
            }
            if ($isMass) {
                if ($isPer) continue; // Do not match rate figures against quantity/weight.
                if (isset($unitWeight[$u])) {
                    if ($expMassFactor !== null && abs(($n * $unitWeight[$u]) - ($value * $expMassFactor)) < 0.0005) return true;
                    continue;
                }
                if (in_array($u, ['bag', 'bags', 'மூட்டை', 'mootai', 'moottai'], true)) {
                    if ($expMassUnit === 'bag' && abs($n - $value) < 0.0005) return true;
                    continue;
                }
                if (isset($unitScale[$u])) {
                    if (abs($n * $unitScale[$u] - $value) < 0.0005) return true;
                    continue;
                }
                // Bare unitless spoken numbers only match exact value (never a hidden x1000).
                if (abs($n - $value) < 0.0005) return true;
                continue;
            }
            if (isset($unitScale[$u])) {
                if (abs($n * $unitScale[$u] - $value) < 0.0005) return true;
            } elseif (abs($n - $value) < 0.0005) {
                return true;
            }
        }
        return false;
    }

    /** True only when a lorry proforma number is spoken/typed by the user, on this draft, from a non-conflicting doc in chat, or on this PO/lorry. */
    private static function proformaGrounded(string $pf, int $cid, string $words, ?string $draftPf, ?int $poId = null, ?string $vehicleNo = null): bool
    {
        if ($pf === '') return false;
        if ($draftPf !== null && strcasecmp($pf, trim($draftPf)) === 0) return true;
        if ($words !== '' && Meta::heard($pf, $words)) return true;
        $code = Meta::code($pf);
        if ($code === '') return false;
        $scopeLoad = array_filter(['po_id' => $poId, 'vehicle_no' => $vehicleNo], fn($v) => $v !== null);
        foreach (PurchaseAssistant::attachmentDetails($cid) as $doc) {
            if ($scopeLoad && PurchaseAssistant::conflictReason($doc, $scopeLoad) !== null) continue;
            $docPf = (string)($doc['doc_fields']['proforma_no'] ?? ($doc['type'] === 'proforma' ? ($doc['doc_fields']['bill_no'] ?? '') : ''));
            if ($docPf !== '' && Meta::code($docPf) === $code) return true;
        }
        if ($poId === null && $vehicleNo === null) return false;
        return (bool)DB::value("SELECT 1 FROM loads WHERE status <> 'rejected' AND proforma_no IS NOT NULL
            AND (?::bigint IS NULL OR po_id = ?) AND (?::text IS NULL OR vehicle_no = ?)
            AND upper(regexp_replace(proforma_no, '[^A-Za-z0-9]', '', 'g')) = ?",
            [$poId, $poId, $vehicleNo, $vehicleNo, $code]);
    }

    private static function spokenPurchaseTerms(array $provided, string $words, ?string $question, array $existing = []): array
    {
        $latest = $words === '' ? '' : trim((string)array_slice(explode("\n", trim($words)), -1)[0]);
        $delivery = ($latest !== '' ? self::statedArrivalDelivery($latest) : null) ?? self::statedArrivalDelivery($words);
        if ($delivery === null && $question === 'delivery_place' && $latest !== '') {
            $delivery = self::answer('delivery_place', $latest, false, 'draft_purchase_order')['delivery_place'] ?? null;
        }
        $payment = ($latest !== '' ? self::statedPayment($latest) : null) ?? self::statedPayment($words);
        if ($delivery !== ($provided['delivery_place'] ?? null)) unset($provided['delivery_place']);
        if ($payment !== ($provided['payment_terms'] ?? null)) unset($provided['payment_terms']);
        if ($delivery !== null && ($question === 'delivery_place' || (!isset($provided['delivery_place']) && !isset($existing['delivery_place'])))) {
            $provided['delivery_place'] = $delivery;
        }
        if ($payment !== null && ($question === 'payment_terms' || (!isset($provided['payment_terms']) && !isset($existing['payment_terms'])))) {
            $provided['payment_terms'] = $payment;
        }
        if (isset($provided['rate_unit'])) {
            $rateUnit = ($latest !== '' ? (self::purchaseText($latest, 'rate')['rate_unit'] ?? null) : null)
                ?? (self::purchaseText($words, 'rate')['rate_unit'] ?? null);
            if ($rateUnit === null && in_array($question, ['rate', 'rate_unit'], true)) {
                $rateUnit = self::answer($question, $latest !== '' ? $latest : $words, false, 'draft_purchase_order')['rate_unit'] ?? null;
            }
            if ($rateUnit !== $provided['rate_unit']) unset($provided['rate_unit']);
        }
        return self::spokenDealTerms($provided, $words, $question, $existing);
    }

    /**
     * A revision often names the old term with the new one ("credit-lerundhu advance-ku"), so a payment term or delivery
     * place from the model stands when the user mentioned it at all; the card shows old and new to approve.
     */
    private static function spokenRevisionTerms(array $provided, string $words, ?string $question, array $existing): array
    {
        $low = mb_strtolower($words);
        $new = fn(string $key) => isset($provided[$key]) && $provided[$key] !== ($existing[$key] ?? null);
        if ($new('payment_terms') && !in_array($provided['payment_terms'], self::paymentsSaid($words), true)) unset($provided['payment_terms']);
        if ($new('delivery_place')) {
            $place = Meta::words('delivery', (string)$provided['delivery_place']);
            if (!$place || !preg_match('/' . Meta::termPattern($place) . '/u', $low) || Meta::negated($place, $low)) unset($provided['delivery_place']);
        }
        // "broker vendam": taking the broker or note off the order is a change too.
        $removed = array_filter(array_intersect_key($provided, ['broker' => true, 'note' => true]), fn($v) => self::isRemoval((string)$v));
        if (!Meta::says('none', $words) && !preg_match('/\b(?:remove|clear|delete|eduthu\w*|eduththu\w*)\b/iu', $low)) {
            [$provided, $removed] = [array_diff_key($provided, $removed), []];
        }
        return self::spokenDealTerms(array_diff_key($provided, $removed), $words, $question, $existing) + $removed;
    }

    private static function isRemoval(string $value): bool
    {
        return in_array(mb_strtolower(trim($value, " \t\r\n.!?")), ['none', 'no', 'nil', 'no broker', 'no note', 'remove', 'clear', 'direct'], true);
    }

    /** Deal terms the model sent that are in the user's own words: places, names, notes, credit days, cash cutting, unknown ETA. */
    private static function spokenDealTerms(array $provided, string $words, ?string $question, array $existing): array
    {
        $spoken = mb_strtolower(trim(Meta::spoken($words)));
        foreach (['spot_location', 'advance_terms', 'broker', 'note'] as $field) {
            if (!isset($provided[$field])) continue;
            $value = mb_strtolower(trim((string)($provided[$field] ?? ''), " \t\r\n.!?"));
            $already = mb_strtolower(trim((string)($existing[$field] ?? ''), " \t\r\n.!?"));
            if ($value !== '' && $already !== '' && $value === $already) continue;
            if ($value === '' || $value === 'n/a' || Meta::isSkip($value) || !Meta::heard($value, $words)) {
                unset($provided[$field]);
            }
        }
        foreach (['credit_days' => 'days?|naal|நாள்|நாட்கள்|நாளைக்கு', 'cd_percent' => '%|percent|சதவீதம்'] as $field => $unit) {
            if (!isset($provided[$field])) continue;
            $value = preg_quote((string)$provided[$field], '/');
            if (!preg_match('/(?<![\d.,])' . $value . '\s*(?:' . $unit . ')(?!\w)/iu', $spoken)
                && !($field === 'credit_days' && preg_match('/(?<!\w)(?:credit|கிரெடிட்)\s+(?:days?\s+)?(?:to\s+|is\s+)?' . $value . '(?![\d.,])(?!\s*(?:ton|kg|qtl|%))/iu', $spoken))
                && !((float)$provided[$field] == 0.0 && Meta::says('none', $words))
                && !($question === $field && (self::answer($field, $words, false, 'draft_purchase_order')[$field] ?? null) == $provided[$field])) {
                unset($provided[$field]);
            }
        }
        if (($provided['eta'] ?? null) === 'unknown' && !Meta::says('unknown', $words)) {
            unset($provided['eta']);
        }
        return $provided;
    }

    /** @return string[] payment terms the words mention (glossary.payment_terms), leaving out a cancelled one ("no advance", "advance illa") */
    private static function paymentsSaid(string $words): array
    {
        $text = str_replace('.', '', mb_strtolower($words));
        return array_keys(array_filter(Meta::glossary()['payment_terms'],
            fn($list) => preg_match('/' . Meta::termPattern($list) . '/u', $text) && !Meta::negated($list, $text)));
    }

    /** The one payment term the words state, or null when none or several. "creditla" and "credit-la" still say credit. */
    private static function statedPayment(string $words): ?string
    {
        $rawLower = mb_strtolower(trim($words, " \t\r\n.!?"));
        if ($rawLower === '') return null;
        $matches = self::paymentsSaid($rawLower);
        if (count($matches) <= 1) {
            return count($matches) === 1 ? $matches[0] : null;
        }
        // Keep sentence boundaries intact while joining dotted abbreviations like "L.R." into "lr".
        $sentenceText = (string)preg_replace('/(?<=[\pL])(?<![\pL]{2})\.(?=[\pL](?![\pL]))/u', '', $rawLower);
        $cueRx = '/(?<![\pL\pN\pM])(?:optional|skip|theriyadhu|theriyala|theriyathu|vendam|venda|vendaa|venam|venaam|illa|illai|mattha|matha|maththa|micha|meedhi|baki|baaki|don\'?t\s+know|nothing\s+else)(?![\pL\pN\pM])'
            . '|(?<![\pL\pN\pM])(?:மத்த|மற்ற|மீதி|பாக்கி|தெரியாது|தெரியல|ஸ்கிப்|வேண்டாம்|வேணாம்|இல்ல|இல்லை)(?![\pL\pN\pM])/iu';
        $scanPositive = static function (string $splitRx) use ($sentenceText, $cueRx): array {
            $positive = [];
            foreach (preg_split($splitRx, $sentenceText, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $chunk) {
                $chunk = trim(str_replace('.', '', $chunk));
                if ($chunk === '' || preg_match($cueRx, $chunk)) continue;
                foreach (self::paymentsSaid($chunk) as $term) $positive[$term] = true;
            }
            return array_keys($positive);
        };
        $positive = $scanPositive('/[.!?\n]+/u');
        if (!$positive) $positive = $scanPositive('/[.!?\n,;]+/u');
        return count($positive) === 1 ? $positive[0] : null;
    }

    /** True when the user unambiguously asks to skip all other/remaining/optional fields (never single-field, counted, or negated skips). */
    public static function hasExplicitSkipAll(string $words): bool
    {
        $trimmed = trim($words);
        if ($trimmed === '' || str_contains($trimmed, '?') || str_contains($trimmed, '？') || Meta::isInterrogative($trimmed)) {
            return false;
        }
        $negSkipRx = '/(?<![\pL\pN\pM])(?:don\'?t|do\s+not|never|not\s+to)\s+(?:skip|omit|leave)(?![\pL\pN\pM])'
            . '|(?<![\pL\pN\pM])(?:skip|omit|leave|ஸ்கிப்)\s*(?:pannadha|pannadhe|pannathe|pannadhinga|pannathinga|panna\s+vendam|panna\s+koodadhu|vendam|venda|vendaa|venam|venaam|பண்ணாத|பண்ணாதே|பண்ணாதீங்க|பண்ண\s*வேண்டாம்|வேண்டாம்)(?![\pL\pN\pM])/iu';
        if (preg_match($negSkipRx, $trimmed)) {
            return false;
        }

        $prefix = '(?:(?:no|illa|illai|theriyadhu|theriyala|theriyathu|sari|seri|ok|okay|please|இல்ல|இல்லை|தெரியாது|தெரியல|சரி)(?:\s*,\s*|\s+))*';
        $pannuTail = '(?:pannru|panniru|pannidunga|pannunga|pannu|panu|panni|panniko|pannirunga|pannidalam)';
        $tamilPannu = '(?:பண்ணுங்க|பண்ணிரு|பண்ணு|பண்ணிடு|பண்ணிடுங்க|பண்ணிக்கோ|பண்ணி)';
        $politeEnd = '(?:\s+(?:please|sir|ji|for\s+now))?';
        $nouns = '(?:fields?|options?|details?|steps?|questions?)';

        // 1. English verb-first: require an explicit all/other/remaining/rest/optional/everything quantifier.
        $engVerbRx = '/^' . $prefix . '(?:skip|omit|leave)\s+'
            . '(?:'
            .   'all(?:\s+of)?(?:\s+(?:the|other|others|remaining|rest|optional))*(?:\s+(?:' . $nouns . '|it|them|these|those))?'
            .   '|(?:the\s+)?(?:remaining|rest(?:\s+of(?:\s+the)?)?|other|optional)\s+(?:(?:the|other|all|remaining|optional)\s+)*(?:' . $nouns . '|all|optional|remaining|rest|others)'
            .   '|(?:the\s+)?(?:rest|remaining|others|optional|everything(?:\s+else)?)(?:\s+of\s+(?:the\s+)?' . $nouns . '|\s+of\s+(?:it|them|these|those))?'
            . ')'
            . '(?:\s+' . $pannuTail . ')?' . $politeEnd . '$/u';

        // 2. English / Indian-English noun-first: "other all fields skip", "all other fields skip", "all fields skip", etc.
        $nounUm = '(?:fields?(?:(?:-|\s+)?um)?|options?(?:(?:-|\s+)?um)?|details?(?:(?:-|\s+)?um)?|steps?(?:(?:-|\s+)?um)?|questions?(?:(?:-|\s+)?um)?)';
        $engNounRx = '/^' . $prefix . '(?:the\s+)?'
            . '(?:(?:all|remaining|rest|optional|everything)\s+|other\s+(?:(?:all|remaining|rest|optional|ellam|ella)\s+|(?:' . $nounUm . '\s+)))'
            . '(?:(?:the|other|all|remaining|optional|else|ellam|ella)\s+)*'
            . '(?:' . $nounUm . '\s+)?'
            . '(?:skip|omit)(?:\s+' . $pannuTail . ')?' . $politeEnd . '$/u';

        // 3. Tanglish: "mattha ella fields-um skip pannru", "mattha edhume theriyadhu", "ellame skip", "vera edhuvum illa", etc.
        $tanHeadAll = '(?:mattha|matha|maththa|matthadhu|matthadhum|matthadhulam|matthadhellam|micha|micham|meedhi|meedhiyum|medi|baki|baaki|ella|ellam|ellaam|ellame|ellaame|ellathaiyum|ellathayum|ellathaiyume|ellathayume|ellathukum)';
        $tanHeadRel = '(?:vera|balance)';
        $tanMid = '(?:ella|ellam|ellaam|ellame|ellaame|all|other|others|remaining|rest|optional|' . $nounUm . '|optional(?:(?:-|\s+)?um)?|edhume|edhuvum|edhuvume|ethume|ethuvum|ethuvume|onnum|onnume|ondrum|ondrume|yedhum|yedhume|yedhuvum|yaedhum|yaedhume)';
        $tanClose = '(?:skip(?:\s+' . $pannuTail . ')?|omit|vendam|venda|vendaa|venam|venaam|illa|illai|theriyadhu|theriyathu|theriyala|podhum|pothum)';
        $tanglishRx = '/^' . $prefix
            . '(?:' . $tanHeadAll . '(?:\s+' . $tanMid . ')*|' . $tanHeadRel . '(?:\s+' . $tanMid . ')+)'
            . '\s+' . $tanClose . $politeEnd . '$/u';

        // 4. Tamil script (plus mixed Tamil-English STT): "மத்த எல்லா பீல்டும் ஸ்கிப் பண்ணு", "மத்த எதுவும் தெரியாது", etc.
        $tamHeadAll = '(?:மத்த|மற்ற|மத்தது|மத்ததும்|மத்ததெல்லாம்|மீதி|எல்லா|எல்லாம்|எல்லாமே|எல்லாத்தையும்|எல்லாவற்றையும்)';
        $tamHeadRel = '(?:பாக்கி|வேற)';
        $tamMid = '(?:எல்லா|எல்லாம்|எல்லாமே|பீல்டும்|பீல்டு|பீல்ட்|பீல்டுகளும்|ஃபீல்டும்|ஃபீல்டு|ஃபீல்ட்|ஃபீல்டுகளும்|பீல்ட்ஸ்|பீல்ட்ஸும்|ஆப்ஷனும்|ஆப்ஷன்|ஆப்ஷன்கள்|ஆப்ஷன்களும்|விவரங்களும்|விவரமும்|ஸ்டெப்ஸ்|ஸ்டெப்பும்|எதுவும்|எதுவுமே|ஒன்னும்|ஒன்றும்|fields?(?:(?:-|\s+)?(?:um|உம்|ம்))?|options?(?:(?:-|\s+)?(?:um|உம்|ம்))?|details?(?:(?:-|\s+)?(?:um|உம்|ம்))?|optional|all|other|remaining)';
        $tamClose = '(?:ஸ்கிப்(?:\s*' . $tamilPannu . '|\s+' . $pannuTail . ')?|skip(?:\s+' . $pannuTail . '|\s*' . $tamilPannu . ')?|வேண்டாம்|வேண்டா|வேணாம்|இல்ல|இல்லை|தெரியாது|தெரியல|போதும்)';
        $tamilRx = '/^' . $prefix
            . '(?:' . $tamHeadAll . '(?:\s+' . $tamMid . ')*|' . $tamHeadRel . '(?:\s+' . $tamMid . ')+)'
            . '\s+' . $tamClose . $politeEnd . '$/u';

        $matchesCandidate = static function (string $part) use ($engVerbRx, $engNounRx, $tanglishRx, $tamilRx): bool {
            $clean = mb_strtolower(trim((string)preg_replace('/\s+/u', ' ', $part), " \t\r\n.!?,;:-–—\"'"));
            if ($clean === '') return false;
            return (bool)(preg_match($engVerbRx, $clean)
                || preg_match($engNounRx, $clean)
                || preg_match($tanglishRx, $clean)
                || preg_match($tamilRx, $clean));
        };

        $norm = trim((string)preg_replace('/[ \t\r]+/u', ' ', $trimmed));
        $lines = array_values(array_filter(array_map('trim', explode("\n", $norm)), static fn($l) => $l !== ''));
        $latest = $lines ? (string)end($lines) : $norm;
        $sentences = preg_split('/[.!?\n]+/u', $norm, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        if ($latest !== '' && !in_array($latest, $sentences, true)) {
            array_unshift($sentences, $latest);
        }
        foreach ($sentences as $sentence) {
            $s = trim($sentence, " \t\r\n.!?,;:-–—\"'");
            if ($s === '' || Meta::isInterrogative($s) || preg_match($negSkipRx, $s)) continue;
            if ($matchesCandidate($s)) return true;
            foreach (preg_split('/[,;]+/u', $s, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $clause) {
                $c = trim($clause, " \t\r\n.!?,;:-–—\"'");
                if ($c !== '' && !Meta::isInterrogative($c) && $matchesCandidate($c)) return true;
            }
        }
        return false;
    }

    /** True when the user wants to skip any remaining optional fields and move straight to the confirmation card. */
    public static function isFinishOptional(string $words): bool
    {
        if (self::hasExplicitSkipAll($words)) return true;
        $trimmed = trim($words);
        if ($trimmed === '' || str_contains($trimmed, '?') || str_contains($trimmed, '？') || Meta::isInterrogative($trimmed)) return false;
        $rx = '/^(?:(?:please\s+)?(?:skip|omit)\s+(?:all\s+)?(?:the\s+)?(?:optional(?:\s+(?:fields|details))?|remaining|rest|others?)'
            . '|(?:(?:no|illa|illai|இல்ல|இல்லை)[,\s]+)?(?:nothing else|no more|vera (?:edhuvum|ethuvum|onnum) illa(?:i)?|வேற (?:எதுவும்|ஒன்னும்) இல்ல(?:ை)?)'
            . '|(?:(?:no|illa|illai|இல்ல|இல்லை|sari|seri|ok|okay|சரி)[,\s]+)*(?:generate pannalam|generate pannu|create pannu|create pannunga|complete panniko|complete pannu|complete pannunga|கம்ப்ளீட் பண்ணிக்கோ|கம்ப்ளீட் பண்ணு|கம்ப்ளீட் பண்ணுங்க|proceed to confirm|show confirm(?:ation)?|ready to confirm))$/u';
        $normalize = static fn(string $s): string => trim(mb_strtolower((string)preg_replace('/\s+/u', ' ', $s)), " \t\r\n.!?,");
        $clean = $normalize($trimmed);
        if ($clean !== '' && preg_match($rx, $clean)) return true;
        $latest = trim((string)array_slice(explode("\n", $trimmed), -1)[0]);
        $cleanLatest = $normalize($latest);
        return $cleanLatest !== '' && $cleanLatest !== $clean && (bool)preg_match($rx, $cleanLatest);
    }

    /** Count how many consecutive optional steps to skip (e.g. "skip 2 steps", "skip skip", "next next", "rendu step skip pannu"). */
    public static function skipCount(string $words): int
    {
        $clean = mb_strtolower(trim((string)preg_replace('/\s+/u', ' ', $words)), 'UTF-8');
        $clean = trim($clean, " \t\r\n.!?,;:");
        if ($clean === '' || str_contains($words, '?') || Meta::isInterrogative($words) || self::isFinishOptional($words)) {
            return 0;
        }
        $wordNums = [
            'one' => 1, 'oru' => 1, 'onnu' => 1, 'ஒரு' => 1, 'ஒன்று' => 1, 'ஒண்ணு' => 1,
            'two' => 2, 'rendu' => 2, 'irandu' => 2, 'ரெண்டு' => 2, 'இரண்டு' => 2,
            'three' => 3, 'moonu' => 3, 'moondru' => 3, 'மூணு' => 3, 'மூன்று' => 3,
            'four' => 4, 'naalu' => 4, 'naangu' => 4, 'nanku' => 4, 'நாலு' => 4, 'நான்கு' => 4,
            'five' => 5, 'anju' => 5, 'aindhu' => 5, 'ainthu' => 5, 'அஞ்சு' => 5, 'ஐந்து' => 5,
            'six' => 6, 'aaru' => 6, 'ஆறு' => 6,
            'seven' => 7, 'ezhu' => 7, 'yezhu' => 7, 'ஏழு' => 7,
            'eight' => 8, 'ettu' => 8, 'எட்டு' => 8,
            'nine' => 9, 'onbadhu' => 9, 'ombodhu' => 9, 'ஒன்பது' => 9,
            'ten' => 10, 'paththu' => 10, 'pathu' => 10, 'பத்து' => 10,
        ];
        $numPat = '\d{1,2}|' . Meta::alternation(array_keys($wordNums));
        $parseNum = static function (string $tok) use ($wordNums): int {
            if (ctype_digit($tok)) return (int)$tok > 0 ? min(10, (int)$tok) : 0;
            return $wordNums[$tok] ?? 0;
        };
        $skipVerbs = Meta::alternation([
            'skip pannidunga', 'skip pannunga', 'skip panniru', 'skip pannu', 'skip panu',
            'ஸ்கிப் பண்ணுங்க', 'ஸ்கிப் பண்ணிரு', 'ஸ்கிப் பண்ணு',
            'skip', 'next', 'pass', 'leave', 'omit', 'ஸ்கிப்', 'தவிர்', 'அடுத்து',
        ]);
        $nouns = 'steps?|questions?|fields?|items?|கேள்விகள்|கேள்வி|ஸ்டெப்';
        $tailPannu = 'pannidunga|pannunga|panniru|pannu|panu|பண்ணுங்க|பண்ணிரு|பண்ணு';

        if (preg_match('/^(?:please\s+)?(?:' . $skipVerbs . ')(?:\s+(?:the\s+)?next)?\s+(' . $numPat . ')(?:\s+(?:' . $nouns . '))?(?:\s+(?:' . $tailPannu . '|please|sir))?$/u', $clean, $m)
            || preg_match('/^(?:please\s+)?(' . $numPat . ')(?:\s+(?:' . $nouns . '))?\s+(?:' . $skipVerbs . ')(?:\s+(?:please|sir))?$/u', $clean, $m)) {
            return $parseNum($m[1]);
        }

        // Repeated skip/next units ("skip skip", "skip, skip, skip", "skip pannu skip pannu", "next next next", "vendam vendam").
        $unit = Meta::alternation([
            'skip pannunga', 'skip panniru', 'skip pannu', 'skip panu',
            'ஸ்கிப் பண்ணுங்க', 'ஸ்கிப் பண்ணிரு', 'ஸ்கிப் பண்ணு',
            'skip', 'next', 'pass', 'leave', 'vendam', 'venda', 'vendaa',
            'தவிர்', 'வேண்டாம்', 'அடுத்து', 'ஸ்கிப்',
        ]);
        $seq = trim((string)preg_replace('/^(?:please\s+)+|(?:\s+(?:please|sir))+$/u', '', $clean));
        if ($seq !== '' && preg_match('/^(?:' . $unit . ')(?:(?:\s*[,;]+\s*|\s+)(?:' . $unit . '))*$/u', $seq)) {
            preg_match_all('/(?<![\pL\pN])(?:' . $unit . ')(?![\pL\pN])/u', $seq, $um);
            if (!empty($um[0])) return min(10, count($um[0]));
        }

        return Meta::isSkip($words) ? 1 : 0;
    }

    /** Ordered list of currently applicable unfilled/unskipped optional fields from $startField (inclusive); [] if $startField is required. */
    public static function remainingOptionalFields(string $tool, array $draft, ?string $startField = null): array
    {
        $f = $draft['fields'] ?? [];
        $applicable = self::applicableOptionalFields($tool, $f);
        if (!$applicable) return [];
        if ($startField !== null) {
            $idx = array_search($startField, $applicable, true);
            if ($idx === false) return [];
            $applicable = array_slice($applicable, $idx);
        }
        $skip = array_flip($draft['skip'] ?? []);
        return array_values(array_filter($applicable, fn(string $key) => !isset($skip[$key]) && self::stepValue($tool, $key, $draft) === null));
    }

    private static function applicableOptionalFields(string $tool, array $f): array
    {
        if ($tool === 'draft_purchase_order') {
            $out = [];
            if (($f['delivery_place'] ?? null) === 'spot') $out[] = 'spot_location';
            if (($f['payment_terms'] ?? null) === 'credit') $out[] = 'credit_days';
            $out[] = 'advance_terms';
            if (($f['payment_terms'] ?? null) !== 'credit') $out[] = 'cd_percent';
            $out[] = 'broker';
            $out[] = 'note';
            return $out;
        }
        if ($tool === 'draft_vendor') {
            return ['pan', 'phone', 'email', 'address', 'state_name', 'opening_balance'];
        }
        return [];
    }

    /** Ordered workflow progress checklist attached to every purchase_question card. */
    private static function workflowSteps(string $tool, array $draft, string $currentField): array
    {
        $f = $draft['fields'] ?? [];
        $skip = array_flip($draft['skip'] ?? []);
        $defs = match ($tool) {
            'draft_purchase_order' => array_values(array_filter([
                ['party', 'Supplier', true, ['party']],
                ['commodity', 'Commodity', true, ['commodity']],
                ['quantity', 'Quantity', true, ['quantity']],
                ['rate', 'Rate', true, ['rate', 'rate_unit']],
                ['delivery_place', 'Delivery', true, ['delivery_place']],
                ($f['delivery_place'] ?? null) === 'spot' ? ['spot_location', 'Spot place', false, ['spot_location']] : null,
                ['eta', 'ETA', true, ['eta']],
                ['payment_terms', 'Payment', true, ['payment_terms']],
                ($f['payment_terms'] ?? null) === 'credit' ? ['credit_days', 'Credit days', false, ['credit_days']] : null,
                ['advance_terms', 'Advance', false, ['advance_terms']],
                ($f['payment_terms'] ?? null) !== 'credit' ? ['cd_percent', 'Cash cutting', false, ['cd_percent']] : null,
                ['broker', 'Broker', false, ['broker']],
                ['note', 'Note', false, ['note']],
            ])),
            'draft_vendor' => array_values(array_filter([
                ['name', 'Business name', true, ['name']],
                ['place', 'Town', true, ['place']],
                ['gst_status', 'GST status', true, ['gst_status']],
                ($f['gst_status'] ?? null) === 'registered' ? ['gstin', 'GSTIN', true, ['gstin']] : null,
                ['pan', 'PAN', false, ['pan']],
                ['phone', 'Phone', false, ['phone']],
                ['email', 'Email', false, ['email']],
                ['address', 'Address', false, ['address']],
                ['state_name', 'State', false, ['state_name']],
                ['opening_balance', 'Opening balance', false, ['opening_balance', 'opening_side']],
            ])),
            'draft_lorry_arrival' => [
                ['commodity', 'Purchase / Item', true, ['commodity', 'vendor', 'ref_no']],
                ['vehicle_no', 'Lorry no', true, ['vehicle_no']],
                ['proforma_no', 'Proforma', true, ['proforma_no']],
                ['theni_net_kg', 'Actual net wt', true, ['theni_net_kg']],
                ['delivery_place', 'Delivery terms', true, ['delivery_place']],
            ],
            'draft_purchase_revision' => [
                ['ref_no', 'Purchase Ref', true, ['ref_no']],
                ['change', 'What changes', true, ['change', 'quantity', 'rate', 'rate_unit', 'payment_terms', 'credit_days', 'cd_percent',
                    'delivery_place', 'eta', 'broker']],
                ['reason', 'Reason', false, ['reason']],
            ],
            default => [],
        };

        $steps = [];
        foreach ($defs as [$key, $label, $required, $currentKeys]) {
            if (in_array($currentField, $currentKeys, true)) {
                $status = 'current';
                $value = null;
            } elseif (!$required && isset($skip[$key])) {
                $status = 'skipped';
                $value = null;
            } elseif (($val = self::stepValue($tool, $key, $draft)) !== null) {
                $status = 'done';
                $value = $val;
            } else {
                $status = 'pending';
                $value = null;
            }
            $steps[] = [
                'key' => $key,
                'label' => $label,
                'required' => $required,
                'status' => $status,
                'value' => $value,
            ];
        }
        return $steps;
    }

    private static function stepValue(string $tool, string $key, array $draft): ?string
    {
        $f = $draft['fields'] ?? [];
        if ($tool === 'draft_purchase_order') {
            return match ($key) {
                'party' => (($p = V::str($f, 'party', false, 120)) !== null && (isset($draft['supplier']) || count(self::parties($p)) === 1))
                    ? (string)($draft['supplier']['name'] ?? $p) : null,
                'commodity' => ((V::str($f, 'commodity', false, 120) !== null || V::str($f, 'grade', false, 120) !== null)
                    && count($items = self::matchRawItems(V::str($f, 'commodity', false, 120), V::str($f, 'grade', false, 120), (string)($draft['_turn']['words'] ?? ''))) === 1)
                    ? (string)$items[0]['name'] : null,
                'quantity' => self::stepQtyValue($f),
                'rate' => self::stepRateValue($f),
                'delivery_place' => match (V::oneOf($f, 'delivery_place', ['theni', 'spot'])) {
                    'spot' => 'Spot', 'theni' => 'Theni', default => null,
                },
                'spot_location' => V::str($f, 'spot_location', false, 120),
                'eta' => self::stepEtaValue($f),
                'payment_terms' => ($p = V::oneOf($f, 'payment_terms', array_keys(self::PAY))) !== null ? self::PAY[$p] : null,
                'credit_days' => (($d = V::num($f, 'credit_days', false, 0)) !== null && $d == floor($d) && $d <= 36500) ? ((int)$d . ' days') : null,
                'advance_terms' => V::str($f, 'advance_terms', false, 200),
                'cd_percent' => ($cd = self::safeNumber($f, 'cd_percent', 0, 10, 2)) !== null ? self::decimal($cd, 2) . '%' : null,
                'broker' => (($b = V::str($f, 'broker', false, 120)) !== null && count(self::parties($b, true)) === 1) ? $b : null,
                'note' => ($n = V::str($f, 'note', false)) !== null ? (mb_strlen($n) > 40 ? mb_substr($n, 0, 39) . '…' : $n) : null,
                default => null,
            };
        }
        if ($tool === 'draft_vendor') {
            $postal = null;
            if (in_array($key, ['address', 'state_name'], true)) {
                try {
                    $postal = Ledgers::postalFields($f);
                } catch (HttpError) {
                    $postal = ['address' => null, 'state_name' => null];
                }
            }
            return match ($key) {
                'name' => (($v = V::str($f, 'name', false, 120)) !== null && Meta::problem($tool, 'name', $v) === null) ? $v : null,
                'place' => (($v = V::str($f, 'place', false, 120)) !== null && Meta::problem($tool, 'place', $v) === null && !str_contains($v, ' - ')) ? $v : null,
                'gst_status' => ($v = V::oneOf($f, 'gst_status', ['registered', 'unregistered'])) !== null ? ucfirst($v) : null,
                'gstin' => (($v = V::str($f, 'gstin', false, 120)) !== null && Meta::problem($tool, 'gstin', Meta::code($v)) === null) ? 'Entered' : null,
                'pan' => (($v = V::str($f, 'pan', false, 120)) !== null && Meta::problem($tool, 'pan', Meta::code($v)) === null) ? 'Entered' : null,
                'phone' => (empty($draft['phone_review']) && ($v = V::str($f, 'phone', false, 120)) !== null
                    && Meta::problem($tool, 'phone', $v) === null && strlen(preg_replace('/\D/', '', $v)) >= 7)
                    ? 'Entered · ending in ' . substr(preg_replace('/\D/', '', $v), -4) : null,
                'email' => (($v = V::str($f, 'email', false, 254)) !== null && Meta::problem($tool, 'email', $v) === null && filter_var($v, FILTER_VALIDATE_EMAIL))
                    ? 'Entered' : null,
                'address' => ($postal['address'] ?? null) !== null ? 'Entered' : null,
                'state_name' => ($postal['state_name'] ?? null) !== null ? 'Entered' : null,
                'opening_balance' => self::stepOpeningValue($f),
                default => null,
            };
        }
        if ($tool === 'draft_lorry_arrival') {
            return match ($key) {
                'commodity' => !empty($f['ref_no'])
                    ? 'Ref ' . (int)$f['ref_no']
                    : (!empty($draft['po_id'])
                        ? (($ref = DB::value('SELECT ref_no FROM purchase_orders WHERE id = ?', [(int)$draft['po_id']])) ? "Ref $ref" : 'Matched PO')
                        : ((V::str($f, 'commodity', false, 120) !== null && V::str($f, 'vendor', false, 120) !== null)
                            ? trim((string)$f['commodity']) . ' · ' . trim((string)$f['vendor']) : null)),
                'vehicle_no' => (($raw = V::str($f, 'vehicle_no', false, 30)) !== null
                    && preg_match('/^[A-Z]{2}\d{1,2}[A-Z]{0,3}\d{1,4}$/', $veh = strtoupper((string)preg_replace('/[^A-Za-z0-9]/', '', $raw))))
                    ? $veh : null,
                'proforma_no' => V::str($f, 'proforma_no', false, 120) ?? (($f['evidence'] ?? null) === 'await' ? 'Awaiting' : null),
                'theni_net_kg' => ($kg = self::safeNumber($f, 'theni_net_kg', 0.001, 99999999999.999)) !== null
                    ? self::weight($kg) : (($f['evidence'] ?? null) === 'await' ? 'Awaiting' : null),
                'delivery_place' => match (V::oneOf($f, 'delivery_place', ['theni', 'spot'])) {
                    'spot' => 'Spot', 'theni' => 'Theni', default => null,
                },
                default => null,
            };
        }
        if ($tool === 'draft_purchase_revision') {
            return match ($key) {
                'ref_no' => ($ref = V::int($f, 'ref_no', false)) ? "Ref $ref" : null,
                'change' => implode(' · ', array_filter([self::stepQtyValue($f), self::stepRateValue($f),
                    self::PAY[$f['payment_terms'] ?? ''] ?? null, isset($f['credit_days']) ? "{$f['credit_days']} days" : null,
                    match ($f['delivery_place'] ?? null) { 'spot' => 'Spot delivery', 'theni' => 'Theni delivery', default => null },
                    ($eta = self::stepEtaValue($f)) !== null ? "ETA $eta" : null, isset($f['cd_percent']) ? "Cash cutting {$f['cd_percent']}%" : null,
                    isset($f['advance_terms']) ? 'Advance terms' : null, isset($f['broker']) ? 'Broker' : null, isset($f['note']) ? 'Note' : null])) ?: null,
                'reason' => ($r = V::str($f, 'reason', false)) !== null ? (mb_strlen($r) > 40 ? mb_substr($r, 0, 39) . '…' : $r) : null,
                default => null,
            };
        }
        return null;
    }

    private static function stepQtyValue(array $f): ?string
    {
        if (isset($f['qty_kg']) && is_numeric($f['qty_kg']) && (float)$f['qty_kg'] >= 1) {
            return self::decimal((float)$f['qty_kg']) . ' kg';
        }
        if (isset($f['qty_input'], $f['qty_unit']) && is_numeric($f['qty_input']) && (float)$f['qty_input'] > 0
            && in_array($f['qty_unit'], ['kg', 'ton', 'qtl', 'bag'], true)) {
            return self::decimal((float)$f['qty_input']) . ' ' . $f['qty_unit'];
        }
        return null;
    }

    private static function stepRateValue(array $f): ?string
    {
        $rate = self::safeNumber($f, 'rate_input', 0.01, 9999999999.9999, 4);
        $unit = V::oneOf($f, 'rate_unit', ['kg', 'qtl', 'mt']);
        if ($rate === null || $unit === null) return null;
        $price = abs($rate - round($rate, 2)) >= 0.00005 ? Fmt::inr($rate, 4) : Fmt::rupees($rate);
        return "$price / $unit";
    }

    private static function stepEtaValue(array $f): ?string
    {
        try {
            $plans = PurchaseDeliverySchedule::validatePlans($f['delivery_plans'] ?? [], null);
        } catch (HttpError) {
            $plans = [];
        }
        if ($plans) return count($plans) . ' planned lorr' . (count($plans) === 1 ? 'y' : 'ies');
        $eta = V::oneOf($f, 'eta', ['window', 'unknown', 'multiple_lorries']);
        $from = V::date($f, 'delivery_from', false);
        $to = V::date($f, 'delivery_to', false);
        if ($from && $to && $from > $to) return null;
        if ($eta === 'multiple_lorries') {
            $dates = implode(' to ', array_unique(array_filter([$from, $to])));
            return 'Multiple lorries' . ($dates ? ", $dates" : '');
        }
        if ($eta === 'unknown') return 'Unknown';
        if ($from || $to) return implode(' to ', array_unique(array_filter([$from, $to])));
        return null;
    }

    private static function stepOpeningValue(array $f): ?string
    {
        $ob = self::safeNumber($f, 'opening_balance', 0, 99999999999999.99, 2);
        if ($ob === null) return null;
        if ($ob == 0.0) return '₹0';
        $side = V::oneOf($f, 'opening_side', ['dr', 'cr']);
        return Fmt::rupees($ob) . ($side ? ' ' . strtoupper($side) : '');
    }

    private static function safeNumber(array $f, string $key, float $min, float $max, int $precision = 3): ?float
    {
        try {
            return self::number($f, $key, $min, $max, $precision);
        } catch (HttpError) {
            return null;
        }
    }

    /** Optional fields the user explicitly skipped: by name, the question on screen, or a skip the model sent with skip words. */
    private static function explicitSkips(string $tool, string $requested, string $words, ?string $question, array $optional, array $draft = [], bool $hasProvided = false): array
    {
        $lower = mb_strtolower($words);
        $latest = trim((string)array_slice(explode("\n", trim($words)), -1)[0]);
        $skip = Meta::alternation([...Meta::words('skip'), 'no', 'unknown', 'leave out']);
        $remaining = static fn(): array => array_values(array_filter(
            $optional,
            static fn(string $k): bool => $k === $question || !isset($draft['fields'][$k])
        ));
        if ($tool === 'draft_purchase_revision' && $question === 'reason' && Meta::approval($latest) === 'yes') return ['reason'];
        if (preg_match('/(?:skip|omit)\s+(?:all\s+)?(?:the\s+)?optional/u', $lower)) return $remaining();
        if (self::hasExplicitSkipAll($latest) && ($question === null || in_array($question, $optional, true) || $hasProvided)) return $remaining();
        if ($question !== null && in_array($question, $optional, true) && self::isFinishOptional($latest)) return $remaining();
        if ($question !== null && in_array($question, $optional, true) && ($n = self::skipCount($latest)) >= 1) {
            return array_slice(self::remainingOptionalFields($tool, $draft, $question), 0, $n);
        }
        if ($question !== null && in_array($question, $optional, true) && Meta::isSkip($words)) return [$question];
        $named = self::namedSkip($tool, $words, $optional);
        if ($named !== null) return [$named];
        if ($requested === '') return [];
        if (!preg_match('/(?<![\p{L}\p{N}])(?:' . $skip . ')(?![\p{L}\p{N}])/u', $lower)) return [];
        $keys = array_map('trim', explode(',', $requested));
        return array_values(array_filter($keys, fn($key) => $key === $question
            || (in_array($key, $optional, true) && Meta::namedField($tool, $lower, [$key]) === $key)));
    }

    private static function optionalFields(string $tool): array
    {
        return Meta::isConversation($tool) ? Meta::optional($tool) : [];
    }

    /** "Skip the PAN", "PAN: skip", "pan vendam": a skip of one optional field named by its label or synonym. */
    private static function namedSkip(string $tool, string $words, array $optional): ?string
    {
        $words = trim(mb_strtolower($words), " \t\r\n.!?,");
        $skip = Meta::alternation([...Meta::words('skip'), 'leave out']);
        foreach ($optional as $key) {
            $f = Meta::field($tool, $key) ?? [];
            $names = Meta::alternation([mb_strtolower($f['label'] ?? $key), str_replace('_', ' ', $key),
                ...array_map('mb_strtolower', array_is_list($f['synonyms'] ?? []) ? ($f['synonyms'] ?? []) : [])]);
            if (preg_match('/^(?:(?:please\s+)?(?:' . $skip . ')\s+(?:the\s+)?(?:' . $names . ')(?:\s+(?:please|for now))?'
                . '|(?:' . $names . ')\s*(?::\s*)?(?:' . $skip . '))$/u', $words)) return $key;
        }
        return null;
    }

    private static function draftLines(string $name, array $draft): array
    {
        $fields = $draft['fields'];
        $keys = match ($name) {
            'draft_vendor' => ['name', 'place', 'gst_status', 'gstin', 'pan', 'phone', 'email', 'address', 'state_name', 'opening_balance'],
            'draft_lorry_arrival' => ['ref_no', 'vendor', 'commodity', 'grade', 'theni_net_kg', 'vehicle_no', 'proforma_no', 'delivery_place', 'delivery_plan_no'],
            'draft_purchase_order' => ['ref_no', 'party', 'commodity', 'grade', 'qty_kg', 'qty_input', 'qty_unit',
                'rate_input', 'rate_unit', 'delivery_place', 'delivery_from', 'delivery_to', 'payment_terms', 'credit_days', 'broker'],
            'draft_purchase_revision' => ['ref_no', 'vendor', 'commodity', 'grade', 'qty_kg', 'qty_input', 'qty_unit', 'rate_input', 'rate_unit',
                'payment_terms', 'credit_days', 'advance_terms', 'cd_percent', 'delivery_place', 'spot_location', 'eta', 'delivery_from',
                'delivery_to', 'broker', 'note'],
        };
        $private = self::privateFields($name);
        $lines = [];
        foreach ($keys as $key) {
            if (!isset($fields[$key])) continue;
            $value = in_array($key, $private, true) ? 'Entered' : (string)$fields[$key];
            if ($key === 'phone') $value = 'Entered · ending in ' . substr(preg_replace('/\D/', '', (string)$fields[$key]), -4);
            $lines[] = [Meta::label($name, $key), $value];
        }
        return $lines;
    }

    private static function question(string $field, string $prompt, array $choices = [], bool $skip = false, array $extra = []): array
    {
        $uiOnly = ['narrow_choices', 'secondary_picker', 'secondary_picker_label', 'secondary_submit_prefix', 'suggested_new'];
        $resultExtra = array_diff_key($extra, array_flip($uiOnly));
        $card = ['type' => 'purchase_question', 'field' => $field, 'reply_label' => self::replyLabel($field),
            'text' => $prompt, 'choices' => array_values($choices), 'skip' => $skip]
            + self::uiHints($field, $extra);
        if (isset($extra['lorry_id'])) $card['link'] = '/purchase/lorries/' . $extra['lorry_id'];
        return ['card' => $card, 'result' => ['question' => $prompt, 'choices' => array_values($choices), 'can_skip' => $skip] + $resultExtra];
    }

    /** Rich interactive input hints for workflow question cards (picker, quantity, rate, segmented options, date/ETA, presets). */
    private static function uiHints(string $field, array $extra = []): array
    {
        $hints = match ($field) {
            'party', 'vendor' => [
                'input_kind' => 'picker',
                'picker' => 'suppliers',
                'picker_label' => 'List suppliers',
                'placeholder' => 'Type supplier name…',
                'allow_add_new' => true,
                'add_new_label' => 'Add new supplier',
                'add_new_prompt' => 'Add a new supplier',
            ],
            'broker' => [
                'input_kind' => 'picker',
                'picker' => 'brokers',
                'picker_label' => 'List brokers',
                'placeholder' => 'Type broker name…',
                'allow_add_new' => true,
                'add_new_label' => 'Add new broker',
                'add_new_prompt' => 'Add a new broker',
            ],
            'commodity' => [
                'input_kind' => 'picker',
                'picker' => 'commodities',
                'picker_label' => 'List items',
                'placeholder' => 'Type stock item or grade…',
            ],
            'ref_no' => [
                'input_kind' => 'picker',
                'picker' => 'open_pos',
                'picker_label' => 'List open POs',
                'placeholder' => 'Enter Ref number…',
            ],
            'state_name' => [
                'input_kind' => 'picker',
                'picker' => 'states',
                'picker_label' => 'List states',
                'placeholder' => 'Type state name…',
            ],
            'quantity' => [
                'input_kind' => 'quantity',
                'units' => ['ton', 'qtl', 'kg', 'bag'],
                'default_unit' => 'ton',
                'presets' => ['10 ton', '25 ton', '30 ton', '50 ton', '120 ton'],
                'placeholder' => 'e.g. 30',
            ],
            'theni_net_kg' => [
                'input_kind' => 'quantity',
                'units' => ['kg', 'ton', 'qtl'],
                'default_unit' => 'kg',
                'presets' => ['10 ton', '25 ton', '30 ton'],
                'placeholder' => 'e.g. 29850',
            ],
            'rate' => [
                'input_kind' => 'rate',
                'units' => [
                    ['value' => 'kg', 'label' => '/ kg'],
                    ['value' => 'qtl', 'label' => '/ qtl'],
                    ['value' => 'mt', 'label' => '/ ton'],
                ],
                'default_unit' => 'kg',
                'placeholder' => 'e.g. 90',
            ],
            'rate_unit' => [
                'input_kind' => 'segmented',
                'option_meta' => [
                    'kg' => ['label' => 'Per kg', 'hint' => '₹ per kilogram'],
                    'qtl' => ['label' => 'Per quintal', 'hint' => '₹ per 100 kg'],
                    'mt' => ['label' => 'Per tonne', 'hint' => '₹ per 1,000 kg'],
                ],
            ],
            'delivery_place' => [
                'input_kind' => 'segmented',
                'option_meta' => [
                    'theni' => ['label' => 'Theni delivery', 'hint' => 'Supplier pays freight'],
                    'Theni delivery' => ['label' => 'Theni delivery', 'hint' => 'Supplier pays freight'],
                    'spot' => ['label' => 'Spot / Camp', 'hint' => 'Mill pays freight'],
                    'Spot delivery' => ['label' => 'Spot / Camp', 'hint' => 'Mill pays freight'],
                ],
            ],
            'payment_terms' => [
                'input_kind' => 'segmented',
                'option_meta' => [
                    'Advance' => ['label' => 'Advance', 'hint' => 'Paid before dispatch'],
                    'Against LR' => ['label' => 'Against LR', 'hint' => 'Paid on lorry receipt'],
                    'Cash against documents' => ['label' => 'Cash against docs', 'hint' => 'CAD on bill & LR'],
                    'Credit' => ['label' => 'Credit', 'hint' => 'Pay after credit days'],
                ],
            ],
            'gst_status' => [
                'input_kind' => 'segmented',
                'option_meta' => [
                    'registered' => ['label' => 'GST registered', 'hint' => 'Has 15-char GSTIN'],
                    'unregistered' => ['label' => 'Unregistered', 'hint' => 'No GSTIN'],
                ],
            ],
            'opening_side' => [
                'input_kind' => 'segmented',
                'option_meta' => [
                    'cr' => ['label' => 'Cr (Payable)', 'hint' => 'Mill owes supplier'],
                    'dr' => ['label' => 'Dr (Receivable)', 'hint' => 'Supplier owes mill'],
                ],
            ],
            'eta' => [
                'input_kind' => 'eta',
                'placeholder' => 'YYYY-MM-DD',
            ],
            'Plan date' => [
                'input_kind' => 'date',
                'placeholder' => 'YYYY-MM-DD',
            ],
            'credit_days' => [
                'input_kind' => 'number_presets',
                'unit_suffix' => 'days',
                'presets' => ['7 days', '15 days', '30 days', '45 days'],
                'placeholder' => 'e.g. 15',
            ],
            'cd_percent' => [
                'input_kind' => 'number_presets',
                'unit_suffix' => '%',
                'presets' => ['0%', '1%', '2%', '3%'],
                'placeholder' => 'e.g. 2',
            ],
            'opening_balance' => [
                'input_kind' => 'opening_balance',
                'placeholder' => 'e.g. 50000',
            ],
            'advance_terms' => [
                'input_kind' => 'text_presets',
                'presets' => ['100% advance', '50% advance', '25% advance'],
                'placeholder' => 'e.g. 50% advance before loading',
            ],
            'vehicle_no' => [
                'input_kind' => 'vehicle',
                'placeholder' => 'e.g. TN 30 BS 3659',
            ],
            'change' => [
                'input_kind' => 'text',
                'placeholder' => 'e.g. 50 ton, ₹92 per kg or advance payment',
            ],
            default => [],
        };
        if (!empty($extra['narrow_choices'])) $hints['narrow_choices'] = true;
        if (is_array($extra['change_term'] ?? null)) $hints['change_term'] = $extra['change_term'];
        if (!empty($extra['new_party']) && is_string($extra['new_party'])) $hints['suggested_new'] = $extra['new_party'];
        if (!empty($extra['suggested_new']) && is_string($extra['suggested_new'])) $hints['suggested_new'] = $extra['suggested_new'];
        if (!empty($extra['secondary_picker'])) {
            $hints['secondary_picker'] = $extra['secondary_picker'];
            $hints['secondary_picker_label'] = $extra['secondary_picker_label'] ?? 'List options';
            if (!empty($extra['secondary_submit_prefix'])) {
                $hints['secondary_submit_prefix'] = $extra['secondary_submit_prefix'];
            }
        }
        return $hints;
    }

    /** Role-safe, zero-PII, zero-money record lists backing the interactive picker button on agent question cards. */
    public static function pickerOptions(string $kind): array
    {
        if (in_array($kind, ['suppliers', 'commodities', 'open_pos'], true)) {
            if (!Auth::is('manager', 'accountant', 'mill', 'store')) {
                throw new HttpError('Not allowed for your role.', 403);
            }
        } elseif ($kind === 'brokers') {
            if (!Auth::seesMoney()) {
                throw new HttpError('Not allowed for your role.', 403);
            }
        } elseif ($kind === 'states') {
            if (!Auth::is('manager', 'accountant', 'mill', 'store', 'qc')) {
                throw new HttpError('Not allowed for your role.', 403);
            }
        } else {
            throw new HttpError('Unknown picker list.', 404);
        }

        if ($kind === 'suppliers' || $kind === 'brokers') {
            $rows = Ledgers::findParties($kind === 'brokers' ? 'broker' : 'supplier');
            $items = array_map(static function (array $r): array {
                $label = trim((string)($r['party_name'] ?: $r['name']));
                $place = trim((string)($r['place'] ?? ''));
                $sub = $place !== '' ? $place : ($label !== $r['name'] ? (string)$r['name'] : '');
                return ['value' => (string)$r['name'], 'label' => $label, 'sub' => $sub];
            }, $rows);
            return ['kind' => $kind, 'items' => array_values($items)];
        }

        if ($kind === 'commodities') {
            $rows = DB::all("SELECT name, grade, pack_kg FROM stock_items WHERE kind = 'raw' AND is_active ORDER BY name");
            $items = array_map(static function (array $r): array {
                $parts = [];
                if (!empty($r['grade'])) $parts[] = (string)$r['grade'];
                if (!empty($r['pack_kg'])) $parts[] = self::decimal((float)$r['pack_kg'], 2) . ' kg bag';
                return ['value' => (string)$r['name'], 'label' => (string)$r['name'], 'sub' => implode(' · ', $parts)];
            }, $rows);
            return ['kind' => $kind, 'items' => array_values($items)];
        }

        if ($kind === 'open_pos') {
            $rows = DB::all("SELECT p.ref_no, p.qty_kg, l.name AS party, l.party_name, i.name AS item,
                    GREATEST(0, p.qty_kg - COALESCE((
                        SELECT SUM(COALESCE(NULLIF(ld.origin_net_kg, 0), ld.theni_net_kg))
                        FROM loads ld WHERE ld.po_id = p.id AND ld.status <> 'rejected'
                    ), 0)) AS remaining_kg
                FROM purchase_orders p
                JOIN ledgers l ON l.id = p.party_ledger_id
                JOIN stock_items i ON i.id = p.item_id
                WHERE p.status = 'open'
                ORDER BY p.ref_no DESC
                LIMIT 60");
            $items = array_map(static function (array $r): array {
                $partyLabel = trim((string)($r['party_name'] ?: $r['party']));
                return [
                    'value' => (string)$r['ref_no'],
                    'label' => 'Ref ' . $r['ref_no'] . ' · ' . $partyLabel,
                    'sub' => $r['item'] . ' · ' . self::weight((float)$r['remaining_kg']) . ' left of ' . self::weight((float)$r['qty_kg']),
                ];
            }, $rows);
            return ['kind' => $kind, 'items' => array_values($items)];
        }

        $states = [
            'Tamil Nadu', 'Karnataka', 'Kerala', 'Andhra Pradesh', 'Telangana', 'Maharashtra', 'Gujarat',
            'Madhya Pradesh', 'Rajasthan', 'Uttar Pradesh', 'Puducherry', 'Delhi', 'West Bengal', 'Odisha',
            'Punjab', 'Haryana', 'Bihar', 'Chhattisgarh', 'Jharkhand', 'Assam', 'Goa', 'Himachal Pradesh',
            'Uttarakhand', 'Jammu and Kashmir', 'Chandigarh', 'Tripura', 'Meghalaya', 'Manipur', 'Nagaland',
            'Arunachal Pradesh', 'Mizoram', 'Sikkim', 'Ladakh', 'Andaman and Nicobar Islands',
            'Dadra and Nagar Haveli and Daman and Diu', 'Lakshadweep',
        ];
        return ['kind' => $kind, 'items' => array_map(static fn(string $s): array => ['value' => $s, 'label' => $s, 'sub' => ''], $states)];
    }

    private static function replyLabel(string $field): string
    {
        foreach (Meta::workflows() as $tool => $w) {
            if ($w['kind'] === 'conversation' && isset($w['fields'][$field])) return $w['fields'][$field]['label'];
        }
        return match ($field) {
            'party', 'vendor' => 'Supplier',
            'ref_no' => 'Purchase Ref',
            'cd_percent' => 'Cash cutting',
            'delivery_plan_no' => 'Planned lorry',
            'theni_net_kg' => 'Actual net weight',
            'vehicle_no' => 'Lorry registration',
            'proforma_no' => 'Proforma invoice',
            'eta' => 'ETA',
            'pan' => 'PAN',
            'gstin' => 'GSTIN',
            'gst_status' => 'GST registration',
            'address' => 'Postal address',
            'state_name' => 'State',
            default => ucfirst(str_replace('_', ' ', $field)),
        };
    }

    private static function approval(string $title, array $lines, array $payload, ?array $spokenLines = null): array
    {
        return ['card' => ['type' => 'confirm', 'title' => $title, 'lines' => $lines, 'button' => 'Yes', 'decline' => true],
            'result' => ['prepared' => true, 'review' => $spokenLines ?? $lines], 'payload' => $payload];
    }

    public static function weight(float $kg): string
    {
        return $kg >= 1000 ? self::decimal($kg / 1000, 6) . ' t' : self::decimal($kg, 3) . ' kg';
    }

    private static function decimal(float $number, int $precision = 3): string
    {
        return rtrim(rtrim(number_format($number, $precision, '.', ''), '0'), '.');
    }

    private static function number(array $f, string $key, float $min, float $max, int $precision = 3): ?float
    {
        $n = V::num($f, $key, false, $min);
        if ($n === null) return null;
        if (!is_finite($n) || $n > $max) throw new HttpError('Enter a valid value for ' . str_replace('_', ' ', $key) . '.', 422);
        return round($n, $precision);
    }

    /**
     * Learn an alias ONLY when the user explicitly confirmed a "did you mean" candidate selection for that field,
     * never silently when they switched suppliers or abandoned/restarted a draft.
     */
    private static function learnSaid(array &$draft, string $field, array $party): void
    {
        $pending = $draft['said'][$field] ?? null;
        unset($draft['said'][$field]);
        if (!is_array($pending)) return;
        $said = trim((string)($pending['said'] ?? ''));
        $candidates = array_map('intval', $pending['candidates'] ?? []);
        $turn = $draft['_turn'] ?? [];
        if ($said === '' || strcasecmp($said, $party['name']) === 0) return;
        if (($turn['previous_question'] ?? null) !== $field) return;
        if (!in_array((int)$party['id'], $candidates, true)) return;
        Ledgers::learnAlias((int)$party['id'], $said, 'did_you_mean');
    }

    private static function parties(?string $name, bool $broker = false): array
    {
        return Ledgers::findParties($broker ? 'broker' : 'supplier', $name);
    }

    /**
     * Zero-LLM fast-path for unambiguous bare voice start requests ("Enakku oru pudhu purchase order create pannu",
     * "Add new supplier", "Record lorry arrival", "Revise purchase order") when no workflow is currently open and
     * no numbers/entity terms are embedded. Cuts opening a blank workflow card from 7-20 s down to ~15 ms.
     */
    public static function voiceFastStart(int $cid, string $text): ?array
    {
        $state = self::state($cid);
        if (!empty($state['active']) || !empty($state['arrival_question']['card'])) return null;
        $clean = trim(preg_replace('/[^\p{L}\p{N}\s]+/u', ' ', mb_strtolower($text)));
        $clean = trim(preg_replace('/\s+/u', ' ', $clean));
        if ($clean === '' || mb_strlen($clean) > 80 || preg_match('/\d/', $clean)) return null;
        if (preg_match('/^(?:(?:please|hi|hello|vanakkam|wait\s+pannu|oru\s+nimisham|enakku|enaku|naan|i\s+want\s+to|let\s*s|oru|a|an|one|new|pudhu|puthu|புது|எனக்கு|ஒரு)\s+)*(?:(?:create|start|make|open|add|draft)\s+(?:a\s+|an\s+|one\s+|oru\s+)?(?:new\s+|pudhu\s+|puthu\s+)?)?(?:purchase\s+order|po|p\s+o|purchase\s+deal|பர்ச்சேஸ்\s+ஆர்டர்)(?:\s+(?:create|start|make|open|add|draft|podu|podunga|podanum|pannu|pannunga|pannanum|venum|போடு|போடுங்க|பண்ணு|பண்ணுங்க|வேண்டும்))*(?:\s+(?:please|sir|now|ippo|இப்போ))*$/iu', $clean)
            && preg_match('/\b(create|start|make|open|add|draft|new|pudhu|puthu|podu|podunga|podanum|pannu|pannunga|pannanum|venum)\b|புது|போடு|பண்ணு|வேண்டும்/iu', $clean)) {
            return ['draft_purchase_order', []];
        }
        if (preg_match('/^(?:(?:please|enakku|enaku|naan|i\s+want\s+to|oru|a|an|one|new|pudhu|puthu|புது|எனக்கு|ஒரு)\s+)*(?:(?:create|add|start|open)\s+(?:a\s+|an\s+|one\s+|oru\s+)?(?:new\s+|pudhu\s+|puthu\s+)?)?(?:supplier|vendor)(?:\s+ledger)?(?:\s+(?:create|add|start|open|podu|podunga|podanum|pannu|pannunga|pannanum|சேர்|சேர்க்கணும்))*(?:\s+(?:please|sir|now|ippo))*$/iu', $clean)
            && preg_match('/\b(create|add|start|open|new|pudhu|puthu|podu|podunga|podanum|pannu|pannunga|pannanum)\b|புது|சேர்/iu', $clean)) {
            return ['draft_vendor', []];
        }
        if (preg_match('/^(?:(?:please|enakku|enaku|naan|oru|a|an|one|new|pudhu|puthu)\s+)*(?:(?:record|add|create|start|log)\s+(?:a\s+|an\s+|one\s+|oru\s+)?(?:new\s+|pudhu\s+|puthu\s+)?)?(?:lorry\s+arrival|arrival)(?:\s+(?:record|add|create|podu|podunga|podanum|pannu|pannunga|pannanum))*(?:\s+(?:please|sir|now|ippo))*$/iu', $clean)
            && preg_match('/\b(record|add|create|start|log|new|pudhu|puthu|podu|podunga|podanum|pannu|pannunga|pannanum)\b/iu', $clean)) {
            return ['draft_lorry_arrival', []];
        }
        if (preg_match('/^(?:(?:please|enakku|enaku|naan|i\s+want\s+to)\s+)*(?:revise|change|edit|modify)\s+(?:a\s+|an\s+|existing\s+|oru\s+)?(?:purchase\s+order|po|purchase\s+deal)(?:\s+(?:please|sir|now|ippo))*$/iu', $clean)) {
            return ['draft_purchase_revision', []];
        }
        return null;
    }

    /** Active raw items for a commodity and grade as said; the words tell apart items that share both. Also used by PurchaseOrderResolver. */
    public static function matchRawItems(?string $commodity, ?string $grade, string $words = ''): array
    {
        $rows = DB::all("SELECT id, name, commodity, grade, pack_kg FROM stock_items WHERE kind = 'raw' AND is_active ORDER BY name");
        if (!$commodity && !$grade) return [];
        if ($commodity) {
            $exact = array_values(array_filter($rows, fn($r) => strcasecmp($r['name'], $commodity) === 0));
            if ($exact && (!$grade || strcasecmp($exact[0]['grade'] ?? '', $grade) === 0)) return $exact;
        }
        $said = mb_strtolower(trim(($commodity ?? '') . ' ' . ($grade ?? '')));
        $canonicalMatched = false;
        $normalized = mb_strtolower(trim($commodity ?? ''));
        foreach (Meta::glossary()['commodities'] as $canonical => $names) {
            if (preg_match('/(?<!\pL)(?:' . Meta::alternation($names) . ')(?!\pL)/u', $said)) {
                $normalized = $canonical;
                $canonicalMatched = true;
                break;
            }
        }
        $matchedGrade = preg_match('/(?<!\pL)(' . Meta::alternation(Meta::words('grades')) . ')(?!\pL)/u', $said, $m)
            ? mb_strtolower($m[1])
            : mb_strtolower(trim($grade ?? ''));
        // If a known grade (e.g. "FAQ", "Nadu") was spoken but STT distorted the commodity word ("urad" -> "read"/"rate"),
        // match by grade instead of failing on the garbled commodity token.
        $commodityFilter = $canonicalMatched ? $normalized : ($matchedGrade !== '' ? '' : $normalized);
        $matches = array_values(array_filter($rows, function ($r) use ($commodityFilter, $matchedGrade) {
            return ($commodityFilter === '' || mb_strtolower($r['commodity'] ?? '') === $commodityFilter)
                && ($matchedGrade === '' || mb_strtolower($r['grade'] ?? '') === $matchedGrade
                    || preg_match('/(?<!\pL)' . preg_quote($matchedGrade, '/') . '(?!\pL)/iu', $r['name']));
        }));
        if (count($matches) <= 1) return $matches;

        // Disambiguate multiple matches (e.g. "50kgs Faq Orid" vs "FAQ Normal Urad") using distinctive tokens from
        // both the tool args ($said) and the latest line of the user's spoken words ($words).
        $latestWords = $words === '' ? '' : mb_strtolower(trim((string)array_slice(explode("\n", trim($words)), -1)[0]));
        if ($matchedGrade === '' && $latestWords !== ''
            && preg_match_all('/(?<!\pL)(' . Meta::alternation(Meta::words('grades')) . ')(?!\pL)/u', $latestWords, $gm)) {
            $spokenGrades = array_values(array_unique(array_map('mb_strtolower', $gm[1])));
            if (count($spokenGrades) === 1 && !Meta::negated([$spokenGrades[0]], $latestWords)) {
                $gWord = $spokenGrades[0];
                $byGrade = array_values(array_filter($matches, fn($r) => mb_strtolower($r['grade'] ?? '') === $gWord
                    || preg_match('/(?<!\pL)' . preg_quote($gWord, '/') . '(?!\pL)/iu', $r['name'])));
                if ($byGrade) {
                    $matches = $byGrade;
                    if (count($matches) === 1) return $matches;
                }
            }
        }

        $disambigText = trim($said . ' ' . $latestWords);
        $saidTokens = preg_split('/[^\pL\pN]+/u', $disambigText, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $generic = array_flip([
            'kg', 'kgs', 'kilogram', 'kilograms', 'kilo', 'kilos', 'bag', 'bags',
            'ton', 'tons', 'tonne', 'tonnes', 'qtl', 'quintal', 'quintals',
            'raw', 'urad', 'orid', 'orad', 'oraid', 'urid', 'urud', 'dal', 'dhall',
            'ulundu', 'ulundhu', 'ulunthu', 'toor', 'tur', 'moong', 'pasi',
            'read', 'rate', 'order', 'purchase', 'rupee', 'rupees', 'per', 'for', 'the', 'and', 'with', 'from', 'la', 'in', 'of',
        ]);
        $gradeWords = array_flip(array_map('mb_strtolower', Meta::words('grades')));
        $alphaExtra = [];
        $packWanted = preg_match('/\b(\d{1,3})\s*k?g?s?\b/i', $said, $pm)
            ? (float)$pm[1]
            : ($latestWords !== '' && preg_match('/(?<!per\s)(?<!\/)(?<![\pL\pN.])(\d{1,3})\s*(?:kgs?|kilos?|kilograms?)(?![\pL\pN])/iu', $latestWords, $pm)
                ? (float)$pm[1] : null);
        foreach ($saidTokens as $tok) {
            if (mb_strlen($tok) < 3 || is_numeric($tok) || isset($generic[$tok]) || isset($gradeWords[$tok])) continue;
            if (preg_match('/^\d+k?g?s?$/i', $tok)) continue;
            $alphaExtra[] = $tok;
        }
        $alphaExtra = array_values(array_unique($alphaExtra));
        if ($alphaExtra) {
            $byWord = array_values(array_filter($matches, function ($r) use ($alphaExtra) {
                $nameLow = mb_strtolower($r['name']);
                foreach ($alphaExtra as $w) {
                    if (preg_match('/(?<!\pL)' . preg_quote($w, '/') . '(?!\pL)/u', $nameLow)) return true;
                }
                return false;
            }));
            if (count($byWord) === 1) return $byWord;
        }
        if ($packWanted !== null) {
            $byPack = array_values(array_filter($matches, fn($r) => $r['pack_kg'] !== null && abs((float)$r['pack_kg'] - $packWanted) < 0.01));
            if (count($byPack) === 1) return $byPack;
        }
        return $matches;
    }

    private static function choices(array $rows, string $key = 'name'): array
    {
        return array_slice(array_column($rows, $key), 0, 20);
    }

    private static function purchase(array &$draft): array
    {
        $f = $draft['fields'];
        $skip = array_flip($draft['skip']);
        $party = V::str($f, 'party', false, 120);
        $parties = self::parties($party);
        unset($draft['supplier']);
        if ($party !== null && !$parties && ($near = Ledgers::candidates('supplier', $party))) {
            // A name that sounds like one in the books: ask, never pick it. Explicit candidate pick teaches learnAlias.
            $draft['said']['party'] = ['said' => $party, 'candidates' => array_column($near, 'id')];
            return self::question('party', "I couldn’t find $party exactly. Did you mean one of these? If not, ask to add a supplier.",
                self::choices($near), false, ['new_party' => $party, 'narrow_choices' => true]);
        }
        if ($party === null || count($parties) !== 1) {
            $prompt = $party === null ? Meta::ask('draft_purchase_order', 'party') : ($parties
                ? 'Which of these supplier ledgers should I use?' : "I couldn’t find $party in the active supplier master. Check the ledger name and its Sundry Creditors group, or ask to add a supplier.");
            return self::question('party', $prompt, self::choices($parties), false,
                ['new_party' => $parties ? null : $party] + ($party !== null && $parties ? ['narrow_choices' => true] : []));
        }
        self::learnSaid($draft, 'party', $parties[0]);
        $draft['fields']['party'] = $parties[0]['name'];
        $draft['supplier'] = ['id' => (int)$parties[0]['id'], 'name' => $parties[0]['name']];
        $items = self::matchRawItems(V::str($f, 'commodity', false, 120), V::str($f, 'grade', false, 120), (string)($draft['_turn']['words'] ?? ''));
        if (count($items) !== 1) return self::question('commodity', $items ? 'Which stock item and grade?' : Meta::ask('draft_purchase_order', 'commodity'),
            self::choices($items), false, $items ? ['narrow_choices' => true] : []);
        $item = $items[0];
        $draft['fields']['commodity'] = $item['name'];
        $qty = self::quantity($f, $item);
        if ($qty === null) return self::question('quantity', Meta::ask('draft_purchase_order', 'qty_input'));
        $rate = self::number($f, 'rate_input', 0.01, 9999999999.9999, 4);
        $unit = V::oneOf($f, 'rate_unit', ['kg', 'qtl', 'mt']);
        if ($rate === null || !$unit) return self::question($rate === null ? 'rate' : 'rate_unit', $rate === null
            ? Meta::ask('draft_purchase_order', 'rate_input')
            : Meta::ask('draft_purchase_order', 'rate_unit'), $rate === null ? [] : Meta::field('draft_purchase_order', 'rate_unit')['enum']);
        self::validateRate($rate, $unit);
        $delivery = V::oneOf($f, 'delivery_place', ['theni', 'spot']);
        $mode = V::oneOf($f, 'delivery_mode', ['break_bulk', 'container', 'direct_godown']);
        if (!$delivery) return self::question('delivery_place', Meta::ask('draft_purchase_order', 'delivery_place'), Meta::field('draft_purchase_order', 'delivery_place')['enum']);
        $spot = $delivery === 'spot' ? V::str($f, 'spot_location', false, 120) : null;
        if ($delivery === 'spot' && !$spot && !isset($skip['spot_location'])) return self::question('spot_location', Meta::ask('draft_purchase_order', 'spot_location'), [], true);
        $eta = V::oneOf($f, 'eta', ['window', 'unknown', 'multiple_lorries']);
        $from = V::date($f, 'delivery_from', false);
        $to = V::date($f, 'delivery_to', false);
        $plans = PurchaseDeliverySchedule::validatePlans($f['delivery_plans'] ?? [], $qty);
        if (!$plans && ((!$from && !$to && !in_array($eta, ['unknown', 'multiple_lorries'], true)) || (!$from && $eta === 'window'))) {
            return self::question('eta', Meta::ask('draft_purchase_order', 'eta'), ['unknown', 'multiple lorries']);
        }
        if ($from && $to && $from > $to) return self::question('eta', 'Give an ETA end date on or after the start date.');
        $payment = V::oneOf($f, 'payment_terms', array_keys(self::PAY));
        if (!$payment) return self::question('payment_terms', Meta::ask('draft_purchase_order', 'payment_terms'), array_values(self::PAY));
        $days = $payment === 'credit' ? V::num($f, 'credit_days', false, 0) : null;
        if ($days !== null && ($days !== floor($days) || $days > 36500)) return self::question('credit_days', 'Enter a whole number of credit days.', [], true);
        if ($payment === 'credit' && $days === null && !isset($skip['credit_days'])) return self::question('credit_days', Meta::ask('draft_purchase_order', 'credit_days'), [], true);
        $advance = V::str($f, 'advance_terms', false, 200);
        if (!$advance && !isset($skip['advance_terms'])) {
            return self::question('advance_terms', Meta::ask('draft_purchase_order', 'advance_terms'), [], true);
        }
        $cd = $payment === 'credit' ? 0.0 : self::number($f, 'cd_percent', 0, 10, 2);
        if ($cd === null && !isset($skip['cd_percent'])) {
            return self::question('cd_percent', Meta::ask('draft_purchase_order', 'cd_percent', ['default_cd_percent' => Rules::num('default_cd_percent', 3)]), [], true);
        }
        $broker = V::str($f, 'broker', false, 120);
        $brokers = $broker ? self::parties($broker, true) : [];
        if ($broker && !$brokers && !isset($skip['broker']) && ($near = Ledgers::candidates('broker', $broker))) {
            unset($draft['fields']['broker']);
            $draft['said']['broker'] = ['said' => $broker, 'candidates' => array_column($near, 'id')];
            return self::question('broker', "I couldn’t find the broker $broker exactly. Did you mean one of these? You can skip this.",
                self::choices($near), true, ['narrow_choices' => true, 'suggested_new' => $broker]);
        }
        if ($broker && !$brokers && !isset($skip['broker'])) {
            unset($draft['fields']['broker']);
            $activeBrokers = DB::all("SELECT l.id, l.name FROM ledgers l
                WHERE l.is_broker AND l.is_active ORDER BY l.name LIMIT 8");
            $hint = $activeBrokers
                ? " Pick an active broker below, say \"create broker $broker\" to add them, or say \"skip\" to leave broker blank."
                : " No active broker ledgers are set up yet — say \"create broker $broker\" to add them, or say \"skip\" to continue without a broker.";
            return self::question('broker', "I could not find an active broker ledger named \"$broker\".$hint",
                self::choices($activeBrokers), true, ['suggested_new' => $broker]);
        }
        if (count($brokers) !== 1 && !isset($skip['broker'])) return self::question('broker', $broker
            ? 'Which active broker ledger should I use? You can skip this.' : Meta::ask('draft_purchase_order', 'broker'),
            self::choices($brokers), true, $brokers ? ['narrow_choices' => true] : []);
        if ($brokers) self::learnSaid($draft, 'broker', $brokers[0]);
        $note = V::str($f, 'note', false);
        if (!$note && !isset($skip['note'])) return self::question('note', Meta::ask('draft_purchase_order', 'note'), [], true);

        $date = V::date($f, 'order_date', false) ?? date('Y-m-d');
        $etaLabel = implode(' to ', array_unique(array_filter([$from, $to])));
        if ($eta === 'multiple_lorries') $etaLabel = 'Multiple lorries' . ($etaLabel ? ", $etaLabel" : ', dates pending');
        if ($plans) $etaLabel = count($plans) . ' planned lorr' . (count($plans) === 1 ? 'y' : 'ies');
        elseif ($eta === 'unknown') $etaLabel = 'Unknown';
        $planLines = [];
        foreach ($plans as $i => $plan) {
            $window = $plan['expected_from'] ? implode(' to ', array_unique(array_filter([$plan['expected_from'], $plan['expected_to']]))) : 'Date pending';
            $planLines[] = ['Planned lorry ' . ($i + 1), $window . ($plan['qty_kg'] === null ? '' : ' · ' . self::weight($plan['qty_kg']))];
        }
        $notes = self::dealNote(['note' => $note, 'advance' => $advance,
            'eta' => in_array($eta, ['unknown', 'multiple_lorries'], true) ? $etaLabel : null]);
        $po = ['party_ledger_id' => (int)$parties[0]['id'], 'item_id' => (int)$item['id'], 'qty_kg' => $qty,
            'rate_input' => $rate, 'rate_unit' => $unit, 'delivery_place' => $delivery, 'spot_location' => $spot,
            'delivery_from' => $from, 'delivery_to' => $to, 'delivery_mode' => $mode, 'payment_terms' => $payment, 'credit_days' => $days,
            'cd_percent' => $cd ?? 0, 'cash_discount_mode' => ($cd ?? 0) > 0 ? 'payment' : 'off',
            'delivery_plans' => $plans,
            'broker_ledger_id' => $brokers ? (int)$brokers[0]['id'] : null,
            'order_date' => $date, 'note' => $notes, 'source' => $draft['source']];
        Purchase::clean($po);
        return self::approval('Save purchase order?', [['Supplier', $parties[0]['name']], ['Commodity', $item['name']],
            ['Deal date', $date], ['Order quantity', self::weight($qty)], ['Rate', self::rateLabel($rate, $unit)],
            ['Delivery', $delivery === 'theni' ? 'Theni' : 'Spot' . ($spot ? " · $spot" : '')],
            ['Lorry freight', $delivery === 'theni' ? 'Supplier pays' : 'Mill pays'],
            ...($mode ? [['Delivery mode', ucfirst(str_replace('_', ' ', $mode))]] : []), ['ETA', $etaLabel], ...$planLines,
            ['Payment', self::PAY[$payment] . ($days !== null ? " · $days days" : '')], ['Advance terms', $advance ?? '—'],
            ['Cash cutting', $cd ? "$cd% on confirmed immediate payments" : 'None (0%)'], ['Broker', $brokers[0]['name'] ?? '—'],
            ['Note', $note ?? '—']], $po);
    }

    private static function validateRate(float $rate, string $unit): void
    {
        $normalized = round(Fmt::ratePerKg($rate, $unit), 4);
        if ($normalized <= 0 || $normalized >= 100000000) throw new HttpError('Enter a rate within the supported range.', 422);
    }

    private static function rateLabel(float $rate, string $unit): string
    {
        return Fmt::inr($rate, abs($rate - round($rate, 2)) >= 0.00005 ? 4 : 2) . " / $unit";
    }

    private static function quantity(array $f, ?array $item = null): ?float
    {
        if (isset($f['qty_kg'])) return self::number($f, 'qty_kg', 1, 99999999999.999);
        if (!isset($f['qty_input'], $f['qty_unit'])) return null;
        if ($f['qty_unit'] === 'bag' && empty($item['pack_kg'])) throw new HttpError('Give the quantity in kg or tonnes, or specify the weight per bag.', 422);
        // A box has a legacy capture conversion. Conversational orders require its actual weight.
        if ($f['qty_unit'] === 'box') throw new HttpError('What total weight do those boxes represent in kg or tonnes?', 422);
        $kg = Drafts::quantityKg($f, $item) ?? 0;
        return self::number(['qty_kg' => $kg], 'qty_kg', 1, 99999999999.999);
    }

    /** Supplier questions in the order, wording and formats of workflows.json; address and state use the ledger's own check. */
    private static function vendor(array $draft): array
    {
        $tool = 'draft_vendor';
        $f = $draft['fields'];
        $skip = array_flip($draft['skip']);
        $postal = Ledgers::postalFields($f);
        $v = [];
        foreach (Meta::workflow($tool)['fields'] as $key => $def) {
            foreach ($def['when'] ?? [] as $other => $want) if (($v[$other] ?? null) !== $want) continue 2;
            if ($key === 'opening_side' && !($v['opening_balance'] ?? null)) continue;
            $value = match ($key) {
                'gst_status', 'opening_side' => V::oneOf($f, $key, $def['enum']),
                'address', 'state_name' => $postal[$key],
                'opening_balance' => self::number($f, $key, 0, 99999999999999.99, 2),
                default => V::str($f, $key, false, $key === 'email' ? 254 : 120),
            };
            if ($value !== null && !empty($def['code'])) $value = Meta::code($value);
            $problem = Meta::problem($tool, $key, $value);
            if ($key === 'phone' && $value !== null && $problem === null && strlen(preg_replace('/\D/', '', $value)) < 7) {
                $problem = 'Give a phone number with at least 7 digits.';
            }
            if ($key === 'email' && $value !== null && $problem === null && !filter_var($value, FILTER_VALIDATE_EMAIL)) {
                $problem = 'That does not look like a valid email address.';
            }
            if ($value === null || $problem !== null) {
                if (!empty($def['optional']) && isset($skip[$key])) {
                    $v[$key] = null;
                    continue;
                }
                return self::question($key, $problem ?? Meta::ask($tool, $key), $def['enum'] ?? [], !empty($def['optional']));
            }
            $v[$key] = $value;
            if ($key === 'place' && (str_contains($value, ' - ') || mb_strlen("$value - {$v['name']}") > 120)) {
                return self::question('place', 'Enter a town and business name that fit the supplier ledger.');
            }
        }
        ['name' => $party, 'place' => $place, 'gst_status' => $status] = $v;
        $gstin = $v['gstin'] ?? null;
        $pan = $v['pan'] ?? null;
        $phone = $v['phone'] ?? null;
        $email = $v['email'] ?? null;
        $address = $v['address'] ?? null;
        $state = $v['state_name'] ?? null;
        $opening = $v['opening_balance'] ?? null;
        $side = $v['opening_side'] ?? null;
        $vendor = ['name' => "$place - $party", 'group' => 'Sundry Creditors', 'gstin' => $gstin ? strtoupper($gstin) : null,
            'pan' => $pan ? strtoupper($pan) : null, 'phone' => $phone, 'email' => $email, 'address' => $address, 'state_name' => $state,
            'opening_balance' => ($opening ?? 0) * ($side === 'cr' ? -1 : 1)];
        $existing = self::vendorDuplicate($vendor);
        if ($existing) return self::question('name', 'A ledger already uses that name or GSTIN. Use the existing supplier ledger.');
        $lines = [['Ledger', $vendor['name']], ['Group', $vendor['group']], ['GST registration', ucfirst($status)],
            ['Opening balance', Fmt::inr($opening ?? 0, 2) . ($opening ? ' ' . strtoupper($side) : '')]];
        return self::approval('Create supplier ledger?', [...$lines, ['GSTIN', $vendor['gstin'] ?? '—'], ['PAN', $vendor['pan'] ?? 'Skipped'],
            ['Phone', $vendor['phone'] ?? 'Skipped'], ['Email', $vendor['email'] ?? 'Skipped'],
            ['Postal address', $address ?? 'Skipped'], ['State', $state ?? 'Skipped']], $vendor, $lines);
    }

    private static function vendorDuplicate(array $vendor): bool
    {
        return (bool)DB::value('SELECT id FROM ledgers WHERE lower(name) = lower(?) OR upper(gstin) = ? LIMIT 1', [$vendor['name'], $vendor['gstin']]);
    }

    private static function assignedKg(int $poId, ?int $exclude = null): float
    {
        return (float)DB::value("SELECT COALESCE(SUM(COALESCE(NULLIF(origin_net_kg, 0), theni_net_kg)), 0)
            FROM loads WHERE po_id = ? AND status <> 'rejected' AND id IS DISTINCT FROM ?", [$poId, $exclude]);
    }

    /** The order's columns a revision may change, with what identifies it; the approval is refused if any moved since the review. */
    private const REVISION_COLUMNS = ['status', 'party_ledger_id', 'item_id', 'qty_kg', 'rate_input', 'rate_unit', 'rate_per_kg', 'payment_terms',
        'credit_days', 'cd_percent', 'delivery_place', 'spot_location', 'delivery_from', 'delivery_to', 'broker_ledger_id', 'note'];

    private static function revision(array &$draft): array
    {
        // "Payment terms mattum maathanum": the term is remembered while the order is being picked, then asked for by name.
        if ($term = self::changeTerm((string)($draft['_turn']['words'] ?? ''))) $draft['change_term'] = $term;
        [$po, $ask] = self::revisionOrder($draft);
        if ($ask !== null) return $ask;
        [$changes, $lines, $ask] = self::revisionChanges($po, $draft);
        if (!$changes && in_array($ask['card']['field'] ?? null, [null, 'payment_terms'], true) && ($said = $draft['said_terms'] ?? null)) {
            // "credit-lerundhu advance-ku": of the terms said, the new one is the one the order does not have yet.
            $new = array_values(array_diff($said['payment_terms'] ?? [], [$po['payment_terms']]));
            $said = ['payment_terms' => count($new) === 1 ? $new[0] : null] + $said;
            $draft['fields'] = array_replace($draft['fields'], array_filter($said, fn($v) => $v !== null));
            [$changes, $lines, $ask] = self::revisionChanges($po, $draft);
        }
        unset($draft['said_terms']);
        if ($ask !== null) return $ask;
        if (!$changes) {
            $same = array_diff_key($draft['fields'], array_flip(['ref_no', 'reason', ...self::ORDER_WORDS]));
            $already = $same ? "Ref {$po['ref_no']} already has that. " : '';
            if (isset($draft['change_term'])) return self::termQuestion($draft['change_term'], $po, $already);
            return self::question('change', $already
                . "What would you like to change on Ref {$po['ref_no']}? (Quantity, rate, payment terms, delivery terms, ETA, broker, or note)",
                array_keys(self::CHANGE_TERMS));
        }
        unset($draft['change_term']);
        Purchase::clean($changes, true);
        $reason = V::str($draft['fields'], 'reason', false);
        if (!$reason && !in_array('reason', $draft['skip'] ?? [], true)) {
            return self::question('reason', Meta::ask('draft_purchase_revision', 'reason'), self::CHANGE_REASONS, true);
        }
        return self::approval("Save change to Ref {$po['ref_no']}?", [['Supplier', $po['party']], ...$lines, ['Reason', $reason ?? 'Not given']],
            ['po_id' => (int)$po['id'], 'changes' => $changes, 'reason' => $reason, 'before' => self::revisionBase($po)]);
    }

    /** The terms a revision offers as buttons, and the question each one leads to. */
    private const CHANGE_TERMS = ['Payment terms' => 'payment_terms', 'Quantity' => 'quantity', 'Rate' => 'rate', 'Delivery' => 'delivery_place',
        'ETA' => 'eta', 'Credit days' => 'credit_days', 'Cash cutting' => 'cd_percent', 'Broker' => 'broker', 'Note' => 'note'];
    private const CHANGE_REASONS = ['Supplier asked for it', 'Agreed on the phone', 'Entered wrongly'];

    /**
     * The one deal term the user's latest line names without ruling it out: "quantity illa, payment terms mattum" is
     * payment_terms; "same price, same quantity", a question, or two terms is null (glossary.json deal_terms).
     */
    private static function changeTerm(string $words): ?string
    {
        $line = mb_strtolower(trim((string)array_slice(explode("\n", trim($words)), -1)[0]));
        if ($line === '' || Meta::isInterrogative($line)) return null;
        $names = array_diff_key(Meta::glossary()['deal_terms'], array_flip(['about', 'only', 'same']));
        $phrases = [];
        foreach ($names as $field => $list) foreach ($list as $phrase) $phrases[$phrase] = $field;
        uksort($phrases, fn($a, $b) => mb_strlen($b) <=> mb_strlen($a)); // "delivery date" before "delivery"
        $line = preg_replace_callback('/' . Meta::termPattern(array_keys($phrases)) . '/u', function (array $m) use ($phrases): string {
            foreach ($phrases as $phrase => $field) if (str_starts_with($m[0], $phrase)) return "<$field>";
            return $m[0];
        }, $line);
        $only = Meta::alternation(Meta::glossary()['deal_terms']['only']);
        $n = Meta::glossary()['negation'];
        $run = '<[a-z_]+>(?:[\s,]*(?:(?:and|um|matrum|illa|மற்றும்)\s+)?<[a-z_]+>)*';
        $picked = preg_match_all('/<([a-z_]+)>\s*(?:' . $only . ')(?![\pL\pM\pN])|(?<![\pL\pM\pN])(?:' . $only . ')\s+<([a-z_]+)>/u', $line, $m)
            ? array_unique(array_filter([...$m[1], ...$m[2]])) : [];
        if (count($picked) === 1) return reset($picked);
        // Terms ruled out together go together: "quantity rate kidaiyaathu", "no quantity", "same price".
        $line = preg_replace(['/' . $run . '\s*(?:' . Meta::alternation($n['after']) . ')(?![\pL\pM\pN])/u',
            '/(?<![\pL\pM\pN])(?:' . Meta::alternation([...$n['before'], ...Meta::glossary()['deal_terms']['same']]) . ')\s+(?:the\s+)?' . $run . '/u'], ' ', $line);
        preg_match_all('/<([a-z_]+)>/', $line, $m);
        $left = array_unique($m[1]);
        return count($left) === 1 ? reset($left) : null;
    }

    /** True when these words alone answer the open revision question: its value, a named term, or Yes to the optional reason. */
    public static function answersRevision(int $cid, string $text): bool
    {
        $state = self::state($cid);
        $field = $state['draft_purchase_revision']['question'] ?? null;
        if (($state['active'] ?? null) !== 'draft_purchase_revision' || !is_string($field) || Meta::isInterrogative($text)) return false;
        if (!in_array($field, ['change', 'reason', 'rate_unit', ...self::CHANGE_TERMS], true)) return false;
        // Names and free text (a broker, a note, a reason) are the model's to read; terms and figures are not.
        if ($field !== 'reason' && !self::onlyDealTerms($text)) return false;
        return self::input($cid, $text) !== null;
    }

    /** Asks for the new value of the one term the user named, showing what the order has now. */
    private static function termQuestion(string $term, array $po, string $already = ''): array
    {
        $now = match ($term) {
            'payment_terms' => (self::PAY[$po['payment_terms'] ?? ''] ?? null)
                . ($po['payment_terms'] === 'credit' && $po['credit_days'] !== null ? ", {$po['credit_days']} days" : ''),
            'quantity' => self::weight((float)$po['qty_kg']),
            'rate' => $po['rate_input'] === null ? self::rateLabel((float)$po['rate_per_kg'], 'kg') : self::rateLabel((float)$po['rate_input'], $po['rate_unit']),
            'credit_days' => $po['credit_days'] === null ? null : "{$po['credit_days']} days",
            'cd_percent' => $po['cd_percent'] === null ? null : self::decimal((float)$po['cd_percent'], 2) . '%',
            'delivery_place' => $po['delivery_place'] === null ? null : self::deliveryLabel($po['delivery_place']),
            'eta' => implode(' to ', array_unique(array_filter([$po['delivery_from'], $po['delivery_to']]))) ?: self::dealNoteParts($po['note'])['eta'],
            'broker' => $po['broker'] ?? null,
            default => null,
        } ?: 'not set';
        $label = array_search($term, self::CHANGE_TERMS, true);
        $choices = match ($term) {
            'payment_terms' => array_values(array_diff_key(self::PAY, [$po['payment_terms'] ?? '' => true])),
            'delivery_place' => array_values(array_diff(['theni', 'spot'], [$po['delivery_place']])),
            'eta' => ['unknown'],
            default => [],
        };
        $name = $term === 'eta' || $term === 'delivery_place' ? $label : mb_strtolower($label);
        return self::question($term, "{$already}What should the new $name be for Ref {$po['ref_no']}? Now: $now.", $choices, false,
            ['change_term' => ['ref' => (int)$po['ref_no'], 'term' => $label, 'now' => $now]]);
    }

    /**
     * The order being revised: the one already chosen, an exact Ref, or the one match for what the user said or last worked
     * on, which is confirmed first. @return array{0: ?array, 1: ?array} the order, or the question to ask
     */
    private static function revisionOrder(array &$draft): array
    {
        $tool = 'draft_purchase_revision';
        $f = $draft['fields'];
        $title = 'Use this purchase order for the revision?';
        $ask = fn(string $text, array $orders) => [null, self::orderQuestion($text, $orders)];
        $ref = V::int($f, 'ref_no', false);
        if (isset($draft['po_id']) || $ref) {
            $po = DB::one('SELECT p.*, l.name AS party, b.name AS broker, i.pack_kg FROM purchase_orders p JOIN ledgers l ON l.id = p.party_ledger_id
                JOIN stock_items i ON i.id = p.item_id LEFT JOIN ledgers b ON b.id = p.broker_ledger_id
                WHERE p.status = ANY(?::text[]) AND ' . (isset($draft['po_id']) ? 'p.id = ?' : 'p.ref_no = ?'),
                [DB::arr(PurchaseOrderResolver::UNSETTLED), $draft['po_id'] ?? $ref]);
            if ($po) {
                $draft['po_id'] = (int)$po['id'];
                $draft['fields']['ref_no'] = (int)$po['ref_no'];
                $draft['remember'] = [(int)$po['id'], (int)$po['ref_no']];
                return [$po, null];
            }
            unset($draft['po_id'], $draft['fields']['ref_no']);
            return $ask('Choose an existing, unsettled purchase Ref.', PurchaseOrderResolver::find([], PurchaseOrderResolver::UNSETTLED, 21));
        }
        if ($said = array_intersect_key($f, array_flip(self::ORDER_WORDS))) {
            $orders = PurchaseOrderResolver::find($said + ['words' => (string)($draft['_turn']['words'] ?? '')], PurchaseOrderResolver::UNSETTLED, 21);
            if (count($orders) === 1) return [null, self::orderCard($tool, $orders[0], $title, [], $said['vendor'] ?? null)];
            if ($orders) return $ask('Which purchase order are you changing?', $orders);
            $draft['fields'] = array_diff_key($f, $said);
            $orders = PurchaseOrderResolver::find([], PurchaseOrderResolver::UNSETTLED, 21);
            return $ask($orders ? 'No purchase order matched that name. Which purchase order are you changing?' : 'There are no open purchase orders to revise.', $orders);
        }
        $listed = !empty($draft['list_orders']);
        $last = $listed ? null : PurchaseOrderResolver::selected((int)$draft['cid'], PurchaseOrderResolver::UNSETTLED);
        if ($last) return [null, self::orderCard($tool, $last, $title)];
        $orders = PurchaseOrderResolver::find([], PurchaseOrderResolver::UNSETTLED, 21);
        if (count($orders) === 1 && !$listed) return [null, self::orderCard($tool, $orders[0], $title)];
        return $ask($orders ? Meta::ask($tool, 'ref_no') : 'There are no open purchase orders to revise.', $orders);
    }

    /** Which order, with a button for each while they fit on a card; the open-order picker has the rest. */
    private static function orderQuestion(string $text, array $orders, string $field = 'ref_no', array $extra = []): array
    {
        return self::question($field, $text, self::choices($orders, 'label'), false, $extra + ($orders && count($orders) <= 8 ? ['narrow_choices' => true] : []));
    }

    /** "Use this purchase order?": Yes picks it for the workflow, No lists the others (chooseOrder). Nothing is saved. */
    private static function orderCard(string $tool, array $po, string $title, array $lines = [], ?string $said = null): array
    {
        $proposal = self::approval($title, $lines ?: PurchaseOrderResolver::confirmLines($po), ['po_id' => $po['id'], 'ref_no' => $po['ref_no'],
            // A supplier recognised only by sound: Yes teaches the ERP that name.
            'said' => $po['fuzzy'] && $po['matched_by'] === 'vendor' ? $said : null]);
        $proposal['card']['button'] = $tool === 'draft_purchase_revision' ? 'Yes, revise this order' : 'Yes, use this order';
        $proposal['card']['order'] = ['ref_no' => $po['ref_no'], 'party' => $po['party']];
        return $proposal + ['action' => Meta::selectionAction($tool)];
    }

    /** The answer to "Use this purchase order?": keeps or drops the order and returns the workflow's next card. */
    public static function chooseOrder(int $cid, string $tool, array $payload, bool $decline): array
    {
        $po = DB::one('SELECT p.ref_no, p.party_ledger_id, l.name AS party FROM purchase_orders p JOIN ledgers l ON l.id = p.party_ledger_id
            WHERE p.id = ?', [(int)$payload['po_id']]) ?? throw new HttpError('That purchase order is unavailable.', 409);
        $state = self::state($cid);
        $draft = array_diff_key($state[$tool] ?? [], array_flip(['token', 'card', 'question', 'list_orders', 'po_id', 'mapped']));
        $draft['fields'] = array_diff_key($draft['fields'] ?? [], array_flip([...self::ORDER_WORDS, 'ref_no']));
        if ($decline) {
            $draft['list_orders'] = true;
        } else {
            $draft['po_id'] = (int)$payload['po_id'];
            $draft['mapped'] = true;
            $draft['fields']['ref_no'] = (int)$po['ref_no'];
            $state = self::withSelectedPo($state, (int)$payload['po_id'], (int)$po['ref_no']);
            if (!empty($payload['said'])) Ledgers::learnAlias((int)$po['party_ledger_id'], (string)$payload['said']);
        }
        $state['active'] = $tool;
        $state[$tool] = $draft;
        self::save($cid, $state);
        [, $card] = self::prepare($tool, [], $cid, (string)($draft['source'] ?? 'agent'), '');
        return ['text' => $decline ? "Not Ref {$po['ref_no']}. Nothing was changed." : "Ref {$po['ref_no']} · {$po['party']} selected.",
            'order_selected' => true, 'card' => $card] + ($decline ? ['declined' => true] : []);
    }

    /**
     * What differs from the order, as columns to update and "old → new" lines.
     * @return array{0: array, 1: array, 2: ?array} changes, lines, and a question when a value needs one first
     */
    private static function revisionChanges(array $po, array &$draft): array
    {
        $f = $draft['fields'];
        $ref = $po['ref_no'];
        $changes = [];
        $lines = [];
        $ask = fn(string $field, string $text, array $choices = []) => [[], [], self::question($field, $text, $choices)];
        $show = fn(string $label, ?string $old, ?string $new) => [$label, ($old ?? '—') . ' → ' . ($new ?? '—')];

        $qty = self::quantity($f, $po);
        $rate = self::number($f, 'rate_input', 0.01, 9999999999.9999, 4);
        $unit = V::oneOf($f, 'rate_unit', ['kg', 'qtl', 'mt']);
        if (isset($f['qty_input']) && $qty === null) return $ask('quantity', 'What unit is the new quantity in?');
        if ($rate !== null && !$unit) return $ask('rate_unit', 'Is the new price per kg, per quintal or per tonne?', ['kg', 'qtl', 'mt']);
        if ($qty !== null && $qty !== (float)$po['qty_kg']) {
            if ($qty < self::assignedKg((int)$po['id'])) {
                $draft['fields'] = array_diff_key($f, array_flip(['qty_input', 'qty_unit', 'qty_kg']));
                return $ask('quantity', 'The new quantity is below the weight already assigned to lorries. What quantity should the revised order cover?');
            }
            $changes['qty_kg'] = $qty;
            $lines[] = $show('Quantity', self::weight((float)$po['qty_kg']), self::weight($qty));
        }
        if ($rate !== null) self::validateRate($rate, $unit);
        if ($rate !== null && ($rate !== (float)$po['rate_input'] || $unit !== $po['rate_unit'])) {
            $changes += ['rate_input' => $rate, 'rate_unit' => $unit];
            $lines[] = $show('Rate', $po['rate_input'] === null ? self::rateLabel((float)$po['rate_per_kg'], 'kg')
                : self::rateLabel((float)$po['rate_input'], $po['rate_unit']), self::rateLabel($rate, $unit));
        }

        $payment = V::oneOf($f, 'payment_terms', array_keys(self::PAY)) ?? $po['payment_terms'];
        $days = self::number($f, 'credit_days', 0, 36500);
        $cut = self::number($f, 'cd_percent', 0, 10, 2);
        $oldDays = $po['credit_days'] === null ? null : (int)$po['credit_days'];
        $oldCut = $po['cd_percent'] === null ? null : (float)$po['cd_percent'];
        if ($payment !== $po['payment_terms']) {
            $changes['payment_terms'] = $payment;
            $lines[] = $show('Payment terms', self::PAY[$po['payment_terms'] ?? ''] ?? null, self::PAY[$payment]);
        }
        if ($payment !== 'credit') {
            if ($days !== null && !isset($f['payment_terms'])) {
                return $ask('payment_terms', "Credit days need credit terms, and Ref $ref is on " . (self::PAY[$payment ?? ''] ?? 'no payment terms yet')
                    . '. What should the new payment terms be?', array_values(self::PAY));
            }
            $days = null;
        } else {
            if ($days !== null && $days !== floor($days)) return $ask('credit_days', 'Enter a whole number of credit days.');
            $days ??= $oldDays;
            if ($cut !== null && $cut > 0 && !isset($f['payment_terms'])) {
                throw new HttpError("Cash cutting does not apply to credit, and Ref $ref is on credit. Change the payment terms first.", 422);
            }
            // Credit never carries cash cutting (Purchase::create does the same).
            $cut = isset($changes['payment_terms']) ? 0.0 : null;
        }
        if (($days === null ? null : (int)$days) !== $oldDays) {
            $changes['credit_days'] = $days === null ? null : (int)$days;
            $lines[] = $show('Credit days', $oldDays === null ? null : (string)$oldDays, $days === null ? null : (string)(int)$days);
        }
        if ($cut !== null && $cut !== $oldCut) {
            $changes['cd_percent'] = $cut;
            $lines[] = $show('Cash cutting', $oldCut === null ? null : self::decimal($oldCut, 2) . '%', self::decimal($cut, 2) . '%');
        }

        $place = V::oneOf($f, 'delivery_place', ['theni', 'spot']) ?? $po['delivery_place'];
        $spot = V::str($f, 'spot_location', false, 120);
        if ($place !== 'spot') {
            if ($spot !== null && !isset($f['delivery_place'])) {
                return $ask('delivery_place', "Ref $ref is not a spot purchase. " . Meta::ask('draft_purchase_revision', 'delivery_place'), ['theni', 'spot']);
            }
            $spot = null;
        } else {
            $spot ??= $po['spot_location'];
        }
        if ($place !== $po['delivery_place']) {
            $changes['delivery_place'] = $place;
            $lines[] = $show('Delivery', $po['delivery_place'] === null ? null : self::deliveryLabel($po['delivery_place']), self::deliveryLabel($place));
            $lines[] = ['Lorry freight', $place === 'theni' ? 'Supplier pays' : 'Mill pays'];
        }
        if ($spot !== $po['spot_location']) {
            $changes['spot_location'] = $spot;
            $lines[] = $show('Spot location', $po['spot_location'], $spot);
        }

        $old = self::dealNoteParts($po['note']);
        $note = $old;
        $from = V::date($f, 'delivery_from', false);
        $to = V::date($f, 'delivery_to', false);
        $eta = V::oneOf($f, 'eta', ['window', 'unknown']);
        if ($from !== null || $to !== null) {
            if ($from !== null && $to !== null && $from > $to) return $ask('eta', 'Give an ETA end date on or after the start date.');
            // One date alone is the whole ETA; an end date alone keeps the start the order has.
            $from ??= $po['delivery_from'] !== null && $po['delivery_from'] <= $to ? $po['delivery_from'] : $to;
            $to ??= $from;
            $note['eta'] = null;
        } elseif ($eta === 'window') {
            return $ask('eta', 'What date or date window should we expect now?', ['unknown']);
        } elseif ($eta === 'unknown') {
            $note['eta'] = 'Unknown';
        } else {
            [$from, $to] = [$po['delivery_from'], $po['delivery_to']];
        }
        if ($from !== $po['delivery_from'] || $to !== $po['delivery_to'] || $note['eta'] !== $old['eta']) {
            if ($from !== $po['delivery_from']) $changes['delivery_from'] = $from;
            if ($to !== $po['delivery_to']) $changes['delivery_to'] = $to;
            $window = fn(?string $a, ?string $b, ?string $noted) => implode(' to ', array_unique(array_filter([$a, $b]))) ?: $noted;
            $lines[] = $show('ETA', $window($po['delivery_from'], $po['delivery_to'], $old['eta']), $window($from, $to, $note['eta']));
        }

        $broker = V::str($f, 'broker', false, 120);
        if ($broker !== null) {
            $found = self::isRemoval($broker) ? [] : self::parties($broker, true);
            if (!self::isRemoval($broker) && count($found) !== 1) {
                unset($draft['fields']['broker']);
                $near = $found ?: Ledgers::candidates('broker', $broker);
                if (!$found && $near) $draft['said']['broker'] = ['said' => $broker, 'candidates' => array_column($near, 'id')];
                return [[], [], self::question('broker', match (true) {
                    (bool)$found => 'Which active broker ledger should I use?',
                    (bool)$near => "I couldn’t find the broker $broker exactly. Did you mean one of these?",
                    default => "I could not find an active broker ledger named \"$broker\". Give the broker ledger name.",
                }, self::choices($near), false, $near ? ['narrow_choices' => true] : [])];
            }
            if ($found) self::learnSaid($draft, 'broker', $found[0]);
            $id = $found ? (int)$found[0]['id'] : null;
            if ($id !== ($po['broker_ledger_id'] === null ? null : (int)$po['broker_ledger_id'])) {
                $changes['broker_ledger_id'] = $id;
                $lines[] = $show('Broker', $po['broker'], $found[0]['name'] ?? null);
            }
        }

        foreach (['advance_terms' => ['advance', 'Advance terms', 200], 'note' => ['note', 'Note', 500]] as $key => [$part, $label, $max]) {
            $text = V::str($f, $key, false, $max);
            if ($text === null) continue;
            $note[$part] = self::isRemoval($text) ? null : $text;
            if ($note[$part] !== $old[$part]) $lines[] = $show($label, $old[$part], $note[$part]);
        }
        if ($note !== $old) $changes['note'] = self::dealNote($note);
        return [$changes, $lines, null];
    }

    /** The deal note as the purchase screen shows it: the user's note, then advance terms and an open ETA on lines of their own. */
    private static function dealNote(array $parts): ?string
    {
        return implode("\n", array_filter([$parts['note'], $parts['advance'] ? "Advance terms: {$parts['advance']}" : null,
            $parts['eta'] ? "ETA: {$parts['eta']}" : null])) ?: null;
    }

    /** @return array{note: ?string, advance: ?string, eta: ?string} */
    private static function dealNoteParts(?string $note): array
    {
        $parts = ['note' => null, 'advance' => null, 'eta' => null];
        $free = [];
        foreach (explode("\n", (string)$note) as $line) {
            if (preg_match('/^(Advance terms|ETA): (.+)$/u', trim($line), $m)) $parts[$m[1] === 'ETA' ? 'eta' : 'advance'] = $m[2];
            else $free[] = $line;
        }
        $parts['note'] = trim(implode("\n", $free)) ?: null;
        return $parts;
    }

    /** Terms the words plainly state, for a revision whose tool call left them out. Questions state nothing. */
    private static function revisionTermsSaid(string $words): array
    {
        if (trim($words) === '' || Meta::isInterrogative($words)) return [];
        return array_filter(['payment_terms' => self::paymentsSaid($words)] + array_intersect_key(self::revisionText($words),
            array_flip(['delivery_place', 'credit_days', 'cd_percent', 'eta', 'delivery_from', 'delivery_to'])), fn($v) => $v !== []);
    }

    /** True when nothing is left of a reply once its deal terms, their figures and words like "change" and "please" are taken out. */
    private static function onlyDealTerms(string $words): bool
    {
        $g = Meta::glossary();
        $flat = fn(array $lists) => array_merge(...array_values($lists));
        $units = Meta::alternation([...$flat($g['units']['quantity']), ...$flat($g['units']['rate']), 'days', 'day', 'naal', 'நாள்', 'நாட்கள்', '%', 'percent', 'சதவீதம்']);
        $months = Meta::alternation($flat($g['spoken_dates']['months']));
        $rest = preg_replace(['/\d{4}-\d{2}-\d{2}/', '/(?:' . $months . ')\s*\d{1,2}(?!\d)|(?<!\d)\d{1,2}\s*(?:' . $months . ')/u',
            '/(?:₹\s*|\brs\.?\s*|\b(?:rate|price|vilai)\s+(?:to\s+|is\s+)?)\d[\d,.]*/u',
            '/(?<![\d.,])\d[\d,.]*\s*(?:(?:rupees?|rubai|ரூபாய்)\s*)?(?:per\s+|\/\s*)?(?:' . $units . ')(?![\pL\pM\pN])/u',
            '/(?<=credit\s)(?:days?\s+)?(?:to\s+|is\s+)?\d{1,3}(?![\d.,])/u', '/(?<=cutting\s|discount\s|\bcd\s)\d{1,2}(?:\.\d+)?(?![\d,])/u'], ' ', Meta::spoken($words));
        $known = [...$flat($g['payment_terms']), ...$flat($g['delivery']), ...$flat($g['units']['rate']), ...$flat($g['spoken_dates']['relative']), ...$g['unknown'],
            'payment', 'terms', 'term', 'credit days', 'days', 'cash cutting', 'cash discount', 'cd', 'eta', 'delivery', 'date', 'place', 'rate', 'price', 'vilai',
            'qty', 'quantity', 'rupees', 'per', 'to', 'from', 'is', 'at', 'on', 'the', 'a', 'it', 'and', 'make', 'set', 'new', 'change', 'only', 'instead', 'of', 'please', 'sir',
            'mattum', 'maathu', 'maathunga', 'maathanum', 'maathidunga', 'pannu', 'pannunga', 'podu', 'podunga', 'venum', 'aakku', 'aakunga', 'lerundhu', 'irundhu',
            'டெலிவரி', 'மட்டும்', 'மாத்து', 'மாத்துங்க', 'மாத்தணும்', 'பண்ணு', 'பண்ணுங்க', 'போடு', 'போடுங்க', 'வேணும்',
            ...$flat(array_diff_key($g['deal_terms'], ['about' => true])), ...$g['negation']['before'], ...$g['negation']['after'],
            'purchase', 'enakku', 'matrum', 'um', 'my', 'i', 'want', 'எனக்கு', 'பர்சேஸ்', 'பர்ச்சேஸ்', 'டேர்ம்ஸ்', 'மற்றும்'];
        return !preg_match('/[\pL\pN]/u', preg_replace('/' . Meta::termPattern($known) . '/u', ' ', mb_strtolower($rest)));
    }

    /** New terms typed or said in one reply: "payment advance", "credit 30 days", "spot delivery", "50 ton", "ETA 2026-12-25". */
    private static function revisionText(string $words): array
    {
        $fields = array_diff_key(self::purchaseText($words), ['commodity' => true, 'party' => true]);
        if (($fields['eta'] ?? null) === 'multiple_lorries') unset($fields['eta']);
        if (!isset($fields['credit_days']) && preg_match('/\bcredit\s+(?:days?\s*)?(?:to\s+|is\s+|:\s*)?(\d{1,3})(?![\d.,])(?!\s*(?:ton|kg|qtl|%))/iu', $words, $m)) {
            $fields['credit_days'] = (int)$m[1];
        }
        if (!isset($fields['eta']) && preg_match('/^.*?(?:\beta\b|\bdelivery\s+date\b|\barriv\w*|டெலிவரி\s+தேதி)\s*(?:is|to|on|:)?\s*(.+)$/iu', $words, $m)
            && ($date = Meta::spokenDate($m[1])) !== null) {
            $fields += ['eta' => 'window', 'delivery_from' => $date, 'delivery_to' => $date];
        }
        foreach (['broker', 'note'] as $key) {
            if (preg_match('/^' . $key . '\s*(?:is\s|to\s|:|-)\s*(.+)$/iu', trim($words, " \t\r\n.!?"), $m)) $fields[$key] = trim($m[1]);
        }
        return $fields;
    }

    private static function revisionBase(array $po): array
    {
        return array_intersect_key($po, array_flip(self::REVISION_COLUMNS));
    }

    /**
     * Extract unambiguous lorry arrival fields (vehicle_no, proforma_no, theni_net_kg, and optionally open ref_no / vendor)
     * from read, unattached lorry documents uploaded in this conversation. Only fills a field when all eligible matching
     * documents agree on a single normalized value — never guesses across ambiguous multi-lorry uploads.
     */
    private static function extractFromUploadedDocs(int $cid, array $scope = [], bool $includeOrderSelectors = false): array
    {
        if ($cid <= 0) return [];
        $docs = PurchaseAssistant::attachmentDetails($cid);
        if (!$docs) return [];
        $prevArrivalAt = DB::value("SELECT max(used_at) FROM ai_confirm_tokens
            WHERE conversation_id = ? AND action = 'record_lorry_arrival' AND used_at IS NOT NULL", [$cid]);
        $earlierOffered = [];
        if ($prevArrivalAt) {
            $offeredRows = DB::all(
                "SELECT DISTINCT (jsonb_array_elements_text(payload->'document_ids'))::bigint AS id
                 FROM ai_confirm_tokens WHERE conversation_id = ? AND action = 'assign_load_documents'",
                [$cid]
            );
            $earlierOffered = array_flip(array_map('intval', array_column($offeredRows, 'id')));
        }
        $norm = static fn(?string $v): string => strtoupper(preg_replace('/[^A-Za-z0-9]/', '', (string)$v));
        $vehicles = [];
        $proformas = [];
        $proformaPreferred = [];
        $theniWeights = [];
        $refs = [];
        $vendors = [];
        $seen = [];
        foreach ($docs as $doc) {
            if (!PurchaseAssistant::attachable($doc)) continue;
            $docId = (int)$doc['id'];
            if (isset($seen[$docId])) continue;
            $seen[$docId] = true;
            if ($scope && PurchaseAssistant::conflictReason($doc, $scope) !== null) continue;
            $df = is_array($doc['doc_fields'] ?? null) ? $doc['doc_fields'] : [];
            $isExactMatch = ($norm($scope['vehicle_no'] ?? null) !== '' && $norm($df['vehicle_no'] ?? $df['plate'] ?? null) === $norm($scope['vehicle_no']))
                || (!empty($scope['ref_no']) && is_numeric($df['purchase_ref'] ?? $df['ref_no'] ?? null) && (int)($df['purchase_ref'] ?? $df['ref_no']) === (int)$scope['ref_no'])
                || (!empty($scope['po_id']) && (int)($doc['doc_po_id'] ?? 0) === (int)$scope['po_id'])
                || ($norm($scope['proforma_no'] ?? null) !== '' && $norm($df['proforma_no'] ?? ($doc['type'] === 'proforma' ? ($df['bill_no'] ?? null) : null)) === $norm($scope['proforma_no']));
            if (!$isExactMatch && $prevArrivalAt && (isset($earlierOffered[$docId]) || (isset($doc['doc_created_at']) && $doc['doc_created_at'] < $prevArrivalAt))) {
                continue;
            }
            $rawPlate = trim((string)($df['vehicle_no'] ?? $df['plate'] ?? ''));
            if ($rawPlate !== '' && ($validPlate = V::vehicle($rawPlate))) {
                $vehicles[$norm($validPlate)] = $validPlate;
            }
            $rawPf = trim((string)($df['proforma_no'] ?? ($doc['type'] === 'proforma' ? ($df['bill_no'] ?? $df['invoice_no'] ?? '') : '')));
            if ($rawPf !== '' && mb_strlen($rawPf) <= 120 && ($pfCode = Meta::code($rawPf)) !== '') {
                if (!isset($proformas[$pfCode]) || ($doc['type'] === 'proforma' && empty($proformaPreferred[$pfCode]))) {
                    $proformas[$pfCode] = $rawPf;
                    if ($doc['type'] === 'proforma') $proformaPreferred[$pfCode] = true;
                }
            }
            $rawKg = match ($doc['type']) {
                'theni_weighbridge' => $df['net'] ?? null,
                'material_report' => $df['theni_kg'] ?? null,
                default => null,
            };
            if ($rawKg !== null && $rawKg !== '') {
                $cleanKg = is_string($rawKg) ? str_replace(',', '', trim($rawKg)) : $rawKg;
                if (is_numeric($cleanKg) && (float)$cleanKg > 0 && (float)$cleanKg <= 99999999999.999) {
                    $valKg = round((float)$cleanKg, 3);
                    $theniWeights[number_format($valKg, 3, '.', '')] = $valKg;
                }
            }
            if ($includeOrderSelectors) {
                $rawRef = $doc['ref_no'] ?? $df['purchase_ref'] ?? $df['ref_no'] ?? null;
                if (is_numeric($rawRef) && (int)$rawRef > 0) {
                    $refs[(int)$rawRef] = (int)$rawRef;
                }
                $rawSeller = trim((string)($df['seller'] ?? $df['vendor'] ?? $df['supplier'] ?? ($doc['type'] === 'material_report' ? ($df['party'] ?? '') : '')));
                if ($rawSeller !== '') {
                    $matched = self::parties($rawSeller);
                    if (count($matched) === 1) {
                        $vendors[(int)$matched[0]['id']] = (string)$matched[0]['name'];
                    }
                }
            }
        }
        $out = [];
        if (count($vehicles) === 1) $out['vehicle_no'] = reset($vehicles);
        if (count($proformas) === 1) $out['proforma_no'] = reset($proformas);
        if (count($theniWeights) === 1) $out['theni_net_kg'] = reset($theniWeights);
        if ($includeOrderSelectors) {
            if (count($refs) === 1) {
                $candRef = reset($refs);
                if (DB::value("SELECT 1 FROM purchase_orders WHERE ref_no = ? AND status = 'open'", [$candRef])) {
                    $out['ref_no'] = $candRef;
                }
            }
            if (!isset($out['ref_no']) && count($vendors) === 1) {
                $out['vendor'] = reset($vendors);
            }
        }
        return $out;
    }

    private static function arrival(array &$draft): array
    {
        $f = $draft['fields'];
        $cid = (int)($draft['cid'] ?? 0);
        $ref = V::int($f, 'ref_no', false);
        $commodity = V::str($f, 'commodity', false, 120);
        $grade = V::str($f, 'grade', false, 120);
        $words = (string)($draft['_turn']['words'] ?? '');
        $items = self::matchRawItems($commodity, $grade, $words);
        $vendor = V::str($f, 'vendor', false, 120);
        $parties = $vendor ? self::parties($vendor) : [];
        $vehicle = V::vehicle(V::str($f, 'vehicle_no', false, 30));
        $proforma = V::str($f, 'proforma_no', false, 120);
        $kg = self::number($f, 'theni_net_kg', 0.001, 99999999999.999);
        $await = ($f['evidence'] ?? null) === 'await';

        // Pass 1: Auto-fill missing arrival fields directly from unattached uploaded documents when unambiguous.
        if ($cid > 0 && (!$vehicle || !$proforma || $kg === null || (!$ref && !$vendor && !isset($draft['po_id'])))) {
            $preScope = array_filter([
                'po_id' => $draft['po_id'] ?? null,
                'ref_no' => $ref,
                'vehicle_no' => $vehicle,
                'proforma_no' => $proforma,
                'party' => count($parties) === 1 ? $parties[0]['name'] : null,
                'party_name' => count($parties) === 1 ? ($parties[0]['party_name'] ?? null) : null,
            ], fn($v) => $v !== null && $v !== '');
            $docVals = self::extractFromUploadedDocs($cid, $preScope, !$ref && !$vendor && !isset($draft['po_id']));
            foreach ($docVals as $key => $val) {
                if (isset($f[$key]) && $f[$key] !== '' && $f[$key] !== null) continue;
                $f[$key] = $val;
                $draft['fields'][$key] = $val;
                $draft['doc_extracted'][$key] = true;
            }
            if (isset($docVals['ref_no']) && !$ref) $ref = (int)$docVals['ref_no'];
            if (isset($docVals['vendor']) && !$vendor) {
                $vendor = (string)$docVals['vendor'];
                $parties = self::parties($vendor);
            }
            if (isset($docVals['vehicle_no']) && !$vehicle) $vehicle = V::vehicle((string)$docVals['vehicle_no']);
            if (isset($docVals['proforma_no']) && !$proforma) $proforma = (string)$docVals['proforma_no'];
            if (isset($docVals['theni_net_kg']) && $kg === null) $kg = (float)$docVals['theni_net_kg'];
        }

        if (($commodity || $grade) && !$items) return self::question('commodity', 'Which raw stock item and grade are you receiving? I couldn’t match the item you gave.');
        if ($parties && count($parties) === 1) self::learnSaid($draft, 'vendor', $parties[0]);
        $locked = isset($draft['po_id']);
        // Nothing names an order: offer the one this conversation last worked on, or the open ones.
        $hasRoom = fn(array $po) => $po['remaining_kg'] > 0 && ($kg ?? 0) <= $po['remaining_kg'];
        $openOrders = fn() => array_filter(PurchaseOrderResolver::find([], ['open'], 60), $hasRoom);
        $unnamed = !$items && !$ref && !$vendor && !$locked;
        $recalled = $unnamed && empty($draft['list_orders']) ? PurchaseOrderResolver::selected($cid, ['open']) : null;
        if ($recalled && !$hasRoom($recalled)) $recalled = null;
        if ($unnamed && !$recalled) {
            return self::orderQuestion('Which raw stock item and grade are you receiving, or what is the purchase Ref?', $openOrders(), 'commodity',
                ['secondary_picker' => 'open_pos', 'secondary_picker_label' => 'List open POs', 'secondary_submit_prefix' => 'Ref ']);
        }

        $criteria = match (true) {
            $locked => ['po_id' => (int)$draft['po_id']],
            $recalled !== null => ['po_id' => $recalled['id']],
            default => ['ref_no' => $ref, 'vendor' => $vendor, 'commodity' => $commodity, 'grade' => $grade, 'words' => $words],
        };
        $near = $vendor && !$parties && !$locked ? Ledgers::candidates('supplier', $vendor) : [];
        // Oldest order first: a supplier's lorries fill the earlier order before the next one.
        $orders = $near && !$ref ? [] : array_reverse(PurchaseOrderResolver::find($criteria, ['open'], 500));
        if (!$orders && $vendor && !$parties) {
            if ($near) $draft['said']['vendor'] = ['said' => $vendor, 'candidates' => array_column($near, 'id')];
            return self::question('vendor', $near ? "I couldn’t find $vendor exactly. Did you mean one of these? Or give the purchase Ref."
                : 'I couldn’t match that supplier. Give the supplier ledger name or the purchase Ref.', self::choices($near), false,
                ($near ? ['narrow_choices' => true] : []) + ['suggested_new' => $vendor]);
        }
        $candidates = [];
        foreach ($orders as $order) {
            $id = (int)$order['id'];
            $load = self::arrivalLoad($id, $vehicle, $proforma);
            // Include the identified lorry's previous reservation when reviewing a completion or retry.
            $remaining = round((float)$order['qty_kg'] - self::assignedKg($id, $load ? (int)$load['id'] : null), 3);
            if ($remaining <= 0 || ($kg !== null && $kg > $remaining)) continue;
            $candidates[] = ['remaining_kg' => $remaining, 'load' => $load] + $order;
        }
        if (!$candidates) {
            $prompt = 'No eligible open purchase has enough remaining quantity. Give a valid purchase Ref or check the item, supplier and weight.';
            if ($locked || $ref) $prompt = 'That purchase Ref is no longer eligible for this receipt. Check its remaining quantity or give another Ref.';
            return self::orderQuestion($prompt, $openOrders());
        }
        $eligibleParties = array_column($candidates, 'party', 'party_ledger_id');
        if (count($eligibleParties) > 1) {
            return self::question('vendor', 'Which supplier delivered this lorry?', $eligibleParties,
                false, ['received_kg' => $kg, 'narrow_choices' => true]);
        }
        $eligibleItems = array_column($candidates, 'item', 'item_id');
        if (count($eligibleItems) > 1) return self::question('commodity', 'Which stock item or grade is on this lorry?', $eligibleItems, false, ['narrow_choices' => true]);
        $order = $candidates[0];
        $id = (int)$order['id'];
        $ref = (int)$order['ref_no'];
        // An order remembered, or whose supplier was recognised only by sound, is confirmed before anything is filled in for it.
        $confirmFirst = empty($draft['mapped']) && ($recalled !== null || $order['fuzzy']);
        if (!$confirmFirst) $draft['po_id'] = $id;
        $load = $order['load'];
        $before = $order['remaining_kg'];
        // Pass 2: Now that the purchase order & supplier are uniquely resolved, re-scan uploaded documents scoped to this PO.
        if ($cid > 0 && !$confirmFirst && (!$vehicle || !$proforma || $kg === null)) {
            $orderScope = array_filter([
                'po_id' => $id,
                'ref_no' => $ref,
                'party' => $order['party'],
                'party_name' => $order['party_name'] ?? null,
                'vehicle_no' => $vehicle,
                'proforma_no' => $proforma,
            ], fn($v) => $v !== null && $v !== '');
            $docVals = self::extractFromUploadedDocs($cid, $orderScope, false);
            $changedIdentity = false;
            foreach (['vehicle_no', 'proforma_no', 'theni_net_kg'] as $key) {
                if (!isset($docVals[$key]) || (isset($f[$key]) && $f[$key] !== '' && $f[$key] !== null)) continue;
                $f[$key] = $docVals[$key];
                $draft['fields'][$key] = $docVals[$key];
                $draft['doc_extracted'][$key] = true;
                if ($key === 'vehicle_no') { $vehicle = V::vehicle((string)$docVals[$key]); $changedIdentity = true; }
                elseif ($key === 'proforma_no') { $proforma = (string)$docVals[$key]; $changedIdentity = true; }
                elseif ($key === 'theni_net_kg') { $kg = (float)$docVals[$key]; }
            }
            if ($changedIdentity) {
                $load = self::arrivalLoad($id, $vehicle, $proforma);
                $before = round((float)$order['qty_kg'] - self::assignedKg($id, $load ? (int)$load['id'] : null), 3);
            }
        }
        if ($confirmFirst || (!$vehicle && $kg !== null && empty($draft['mapped']))) {
            return self::orderCard('draft_lorry_arrival', $order, 'Use this purchase order for the arrival?', $kg === null ? []
                : [['Ref', (string)$ref], ['Supplier', $order['party']], ['Commodity', $order['item']],
                    ['Ordered', self::weight((float)$order['qty_kg'])], ['Remaining before this lorry', self::weight($before)],
                    ['Receiving', self::weight($kg)], ['Remaining after this lorry', self::weight($before - $kg)]], $vendor);
        }
        if (!$vehicle) return self::question('vehicle_no', "Ref $ref · {$order['party']}. What is the lorry registration, or attach the proforma, LR, or weighbridge slip so I can read it directly?");
        self::checkArrivalLoad($load, $vehicle, $proforma, $kg);
        $proforma ??= $load['proforma_no'] ?? null;
        $planId = null;
        $plan = null;
        if (Auth::seesMoney() && !$load) {
            $plans = array_values(array_filter(PurchaseDeliverySchedule::options($id)['plans'], fn($row) => $row['status'] === 'planned'));
            $requested = V::int($f, 'delivery_plan_no', false);
            $byNumber = array_column($plans, null, 'plan_no');
            if (($requested === null && count($plans) > 1) || ($requested && !isset($byNumber[$requested]))) {
                $choices = array_map(fn($row) => 'Plan ' . $row['plan_no'] . ($row['expected_from'] ? ' · ' . $row['expected_from'] : '')
                    . ($row['qty_kg'] !== null ? ' · ' . self::weight((float)$row['qty_kg']) : ''), $plans);
                return self::question('delivery_plan_no', 'Which planned lorry is this arrival for?', [...$choices, 'Unscheduled arrival']);
            }
            $plan = $requested === null && count($plans) === 1 ? $plans[0] : ($byNumber[$requested] ?? null);
            if ($plan) $planId = (int)$plan['id'];
        }
        if ($kg === null && isset($load['theni_net_kg'])) $kg = (float)$load['theni_net_kg'];
        $missing = !$proforma || $kg === null;
        if ($load && (($proforma !== null && $load['proforma_no'] === null) || ($kg !== null && $load['theni_net_kg'] === null))) {
            return self::question('evidence', "Lorry $vehicle is already on Ref $ref. Attach the new evidence on the lorry screen.", [], false,
                ['lorry_id' => (int)$load['id']]);
        }
        if ($missing && !$await) {
            return self::question(!$proforma ? 'proforma_no' : 'theni_net_kg',
                "Ref $ref · {$order['party']}. " . (!$proforma
                    ? 'What is the proforma invoice number, or attach the proforma so I can read it directly?'
                    : 'What actual net weight was received at Theni, or attach the Theni weighbridge slip so I can read it directly?')
                . ' You can also choose “Await evidence” to save this lorry against the order and supply the missing evidence later.', ['Await evidence']);
        }
        if ($kg !== null && $kg > $before) return self::question('theni_net_kg', "Check the actual weight against Ref $ref’s remaining quantity.");
        $recordedDelivery = $load['arrival_delivery_place'] ?? null;
        $delivery = V::oneOf($f, 'delivery_place', ['theni', 'spot']);
        if (!$delivery) {
            $default = $recordedDelivery ? 'This lorry has ' . self::deliveryLabel($recordedDelivery) . ' on record.'
                : "Ref $ref defaults to " . self::deliveryLabel($order['delivery_place']) . '.';
            return self::question('delivery_place', "$default For lorry $vehicle, confirm Theni delivery (supplier pays freight) or spot delivery (mill pays freight).",
                ['Theni delivery', 'Spot delivery']);
        }
        if (($load['status'] ?? null) === 'posted' && $delivery !== ($recordedDelivery ?? $order['delivery_place'])) {
            return self::question('delivery_place', "Lorry $vehicle is already posted with " . self::deliveryLabel($recordedDelivery ?? $order['delivery_place'])
                . '. Review the posted lorry before changing the terms.', [], false, ['lorry_id' => (int)$load['id']]);
        }
        $reserve = (float)($load['origin_net_kg'] ?? 0) ?: ($kg ?? 0);
        $lines = [['Ref', (string)$ref], ['Supplier', $order['party']], ['Commodity', $order['item']], ['Ordered', self::weight((float)$order['qty_kg'])],
            ['Remaining before this lorry', self::weight($before)], ['Received on this lorry', $kg !== null ? self::weight($kg) : 'Awaiting actual weight'],
            ['Remaining after this lorry', $kg !== null ? self::weight(max(0, $before - $reserve)) : 'Awaiting weight'],
            ['Lorry', $vehicle], ['Delivery for this lorry', self::deliveryLabel($delivery)], ['Proforma', $proforma ?? 'Awaiting proforma'],
            ['Status', 'Awaiting evidence and cross-checks']];
        if ($plan) $lines[] = ['Link planned lorry', (string)$plan['plan_no'] . ($plan['expected_from'] ? ' · ' . $plan['expected_from'] : '')];
        return self::approval($missing ? 'Save lorry awaiting evidence?' : 'Record lorry arrival?', $lines,
            ['po_id' => $id, 'vehicle_no' => $vehicle, 'proforma_no' => $proforma, 'theni_net_kg' => $kg,
                'load_id' => $load ? (int)$load['id'] : null, 'await' => $missing, 'remaining_kg' => $before,
                'ordered_kg' => (float)$order['qty_kg'], 'party_ledger_id' => (int)$order['party_ledger_id'], 'item_id' => (int)$order['item_id'], 'plan_id' => $planId,
                'arrival_delivery_place' => $delivery, 'expected_arrival_delivery_place' => $recordedDelivery,
                'conversation_id' => $draft['cid'] ?? null]);
    }

    private static function deliveryLabel(string $delivery): string
    {
        return $delivery === 'spot' ? 'Spot delivery' : 'Theni delivery';
    }

    /** Theni or spot when the words clearly state one (glossary.delivery), otherwise null. */
    private static function statedArrivalDelivery(string $words): ?string
    {
        $words = mb_strtolower(trim($words, " \t\n\r.!?"));
        $words = preg_replace('/^delivery[ _]place\s*:\s*/u', '', $words);
        $theniWords = Meta::words('delivery', 'theni');
        $spotWords = Meta::words('delivery', 'spot');
        if (in_array($words, $theniWords, true)) return 'theni';
        if (in_array($words, $spotWords, true)) return 'spot';
        $b = '(?<![\p{L}\p{N}])';
        $e = '(?![\p{L}\p{N}])';
        if (Meta::negated(['delivery', 'டெலிவரி'], $words)) return null;
        // A case ending or spoken filler is allowed ("thenila delivery", "delivery வந்து Thenni", "தேனியில் டெலிவரி").
        $said = fn(array $place) => preg_match('/' . Meta::termPattern($place) . "\s+(?:delivery(?:-?(?:la|ku|kku|ukku))?|டெலிவரி|pickup){$e}|{$b}(?:delivery|டெலிவரி)(?:\s+(?:place|terms))?(?:\s+(?:is|at|vandhu|vanthu|vandu|வந்து)){0,2}(?:\s*[:\-])?\s*(?:"
            . Meta::termPattern($place) . ')/u', $words);
        // "spot illa, theni delivery" cancels spot only.
        $theni = $said($theniWords) && !Meta::negated($theniWords, $words);
        $spot = $said($spotWords) && !Meta::negated($spotWords, $words);
        return $spot === $theni ? null : ($spot ? 'spot' : 'theni');
    }

    private static function arrivalLoad(int $id, ?string $vehicle, ?string $proforma): ?array
    {
        if (!$vehicle && !$proforma) return null;
        $rows = DB::all("SELECT id, vehicle_no, proforma_no, theni_net_kg, origin_net_kg, arrival_delivery_place, status FROM loads WHERE po_id = ?
            AND (lower(proforma_no) = lower(?) OR (vehicle_no = ? AND (proforma_no IS NULL OR ?::text IS NULL)
                AND status IN ('arriving','reading','needs_you','accepted'))) ORDER BY id", [$id, $proforma, $vehicle, $proforma]);
        if (count($rows) > 1) throw new HttpError('More than one lorry matches this evidence. Review the lorries on the purchase screen.', 409);
        return $rows[0] ?? null;
    }

    private static function checkArrivalLoad(?array $load, string $vehicle, ?string $proforma, ?float $kg): void
    {
        if ($load && ($load['vehicle_no'] !== $vehicle || $load['status'] === 'rejected'
            || ($proforma && $load['proforma_no'] && strcasecmp($load['proforma_no'], $proforma) !== 0)
            || ($kg !== null && $load['theni_net_kg'] !== null && abs((float)$load['theni_net_kg'] - $kg) >= 0.0005))) {
            throw new HttpError('This evidence conflicts with the lorry already on this purchase. Review that lorry on the purchase screen.', 409);
        }
    }

    public static function apply(string $action, array $payload): array
    {
        $id = (int)($payload['po_id'] ?? 0);
        if ($action === 'create_vendor') {
            DB::value("SELECT pg_advisory_xact_lock(hashtext('agent_create_vendor'))");
            if (self::vendorDuplicate($payload)) throw new HttpError('A ledger with this name or GSTIN already exists. Use the existing ledger.', 409);
            $vendor = Ledgers::create($payload, 'agent');
            return ['text' => "Supplier saved. {$vendor['name']}.", 'vendor_id' => (int)$vendor['id'], 'vendor' => $vendor['name']];
        }
        if ($action === 'create_purchase_order') {
            $party = DB::value("SELECT l.id FROM ledgers l JOIN ledger_groups g ON g.id = l.group_id
                WHERE l.id = ? AND l.is_active AND NOT l.is_broker AND g.name = 'Sundry Creditors' FOR SHARE OF l", [$payload['party_ledger_id']]);
            $item = DB::value("SELECT id FROM stock_items WHERE id = ? AND kind = 'raw' AND is_active FOR SHARE", [$payload['item_id']]);
            $broker = !$payload['broker_ledger_id'] || DB::value('SELECT id FROM ledgers WHERE id = ? AND is_active AND is_broker FOR SHARE', [$payload['broker_ledger_id']]);
            if (!$party || !$item || !$broker) throw new HttpError('A master record changed. Review the purchase again.', 409);
            $po = Purchase::create($payload, $payload['source'], 'agent');
            return self::savedPurchase($po, "Saved Ref {$po['ref_no']}. The purchase checklist is ready.");
        }

        $po = DB::one('SELECT * FROM purchase_orders WHERE id = ? FOR UPDATE', [$id]);
        if (!$po) throw new HttpError('That purchase order is unavailable.', 409);
        if ($action === 'revise_purchase_order') {
            if (self::revisionBase($po) != $payload['before']) throw new HttpError('The purchase changed after review. Ask for a fresh revision.', 409);
            if (isset($payload['changes']['qty_kg']) && $payload['changes']['qty_kg'] < self::assignedKg($id)) {
                throw new HttpError('The weight assigned to lorries has changed. Review the purchase again.', 409);
            }
            $po = Purchase::update($id, $payload['changes'], $payload['reason'], 'agent');
            return self::savedPurchase($po, "Saved the revision to Ref {$po['ref_no']}.");
        }
        return self::recordArrival($po, $payload);
    }

    private static function savedPurchase(array $po, string $text): array
    {
        return ['text' => $text, 'po' => $po, 'card' => ['type' => 'checklist',
            'title' => "Checklist · Ref {$po['ref_no']} · {$po['party']}", 'items' => $po['checklist'], 'link' => "/purchase/deals/{$po['id']}"]];
    }

    private static function recordArrival(array $po, array $p): array
    {
        $id = (int)$po['id'];
        if ($po['status'] !== 'open' || (int)$po['party_ledger_id'] !== $p['party_ledger_id']
            || (int)$po['item_id'] !== $p['item_id'] || (float)$po['qty_kg'] !== (float)$p['ordered_kg']) {
            throw new HttpError('The purchase changed after review. Check the receipt again.', 409);
        }
        if (!isset($p['arrival_delivery_place'])) {
            throw new HttpError('Confirm the delivery terms for this lorry on a fresh arrival card.', 409);
        }
        $existing = self::arrivalLoad($id, $p['vehicle_no'], $p['proforma_no']);
        if ($existing) {
            DB::one('SELECT id FROM loads WHERE id = ? FOR UPDATE', [$existing['id']]);
            $existing = self::arrivalLoad($id, $p['vehicle_no'], $p['proforma_no']);
        }
        self::checkArrivalLoad($existing, $p['vehicle_no'], $p['proforma_no'], $p['theni_net_kg']);
        $loadId = $existing ? (int)$existing['id'] : null;
        $identical = $existing && ($p['proforma_no'] === null || strcasecmp($p['proforma_no'], $existing['proforma_no'] ?? '') === 0)
            && ($p['theni_net_kg'] === null || ($existing['theni_net_kg'] !== null && abs((float)$existing['theni_net_kg'] - $p['theni_net_kg']) < 0.0005));
        if ($identical) {
            $load = Loads::recordArrival(['load_id' => $loadId] + $p);
        } else {
            $remaining = round((float)$po['qty_kg'] - self::assignedKg($id, $loadId), 3);
            if ($loadId !== ($p['load_id'] === null ? null : (int)$p['load_id'])
                || abs($remaining - $p['remaining_kg']) >= 0.0005 || $remaining <= 0
                || ($p['theni_net_kg'] !== null && $p['theni_net_kg'] > $remaining)) {
                throw new HttpError('The lorry or remaining quantity changed after review. Ask for a fresh arrival card.', 409);
            }
            $input = array_intersect_key($p, array_flip(['po_id', 'vehicle_no', 'proforma_no', 'theni_net_kg', 'arrival_delivery_place']));
            if ($existing) throw new HttpError('Attach the new evidence on the lorry screen.', 409);
            $load = Loads::create($id, $input, 'agent');
        }
        if (!empty($p['conversation_id']) && DB::value('SELECT approval_mode FROM ai_conversations WHERE id = ?', [(int)$p['conversation_id']]) === 'manual') {
            Loads::requireManualPost((int)$load['id'], 'agent');
            $load = Loads::get((int)$load['id']);
        }
        if (!empty($p['plan_id'])) PurchaseDeliverySchedule::link($id, (int)$p['plan_id'],
            ['actual_load_id' => (int)$load['id'], 'confirmed' => true], 'agent');
        return ['text' => "Arrival recorded for {$load['vehicle_no']} on Ref {$load['ref_no']}. "
            . ($load['status'] === 'posted' ? 'This lorry is already posted.'
                : 'Upload the receipt documents for cross-checking. Was there a quality dispute?'),
            'card' => ['type' => 'lorry', 'load' => Agent::lorryCard($load)], 'await_evidence' => $p['await']];
    }

    public static function resolved(int $cid, array $state, string $tool, array $result, bool $declined): void
    {
        unset($state[$tool]['token'], $state[$tool]['card'], $state['active']);
        // What the model may report as saved: the ERP's own receipt for the last confirmation.
        $state['last_saved'] = array_filter(['action' => $result['action'] ?? Meta::action($tool), 'saved' => !$declined, 'text' => $result['text'] ?? null,
            'ref_no' => $result['po']['ref_no'] ?? $result['card']['load']['ref_no'] ?? null, 'at' => date('c')], fn($v) => $v !== null);
        if (!$declined) {
            if ($tool === 'draft_vendor' && isset($state['draft_purchase_order'])) {
                $pending = &$state['draft_purchase_order'];
                $name = $pending['fields']['party'] ?? '';
                if ($name !== '' && strcasecmp($name, $state[$tool]['fields']['name'] ?? '') === 0) {
                    $pending['fields']['party'] = $result['vendor'];
                    $pending['question'] = null;
                    $state['active'] = 'draft_purchase_order';
                }
            }
            if (isset($result['po']['ref_no'])) $state['last_po_ref'] = (int)$result['po']['ref_no'];
            if ($tool === 'draft_lorry_arrival' && $result['await_evidence']) {
                $state['active'] = $tool;
            } else {
                unset($state[$tool]);
            }
        } elseif (!Meta::isSingleCard($tool)) {
            // "No" leaves the terms available for an alteration while consuming this approval.
            $state['active'] = $tool;
        } else {
            unset($state[$tool]);
        }
        self::save($cid, $state);
    }

    /** When an attachment-only message lands while a lorry arrival draft awaits missing fields, re-run the draft so OCR populates them directly. */
    public static function attachmentInput(int $cid, array $attachmentIds, string $text): ?array
    {
        if (!$attachmentIds || trim($text) !== '') return null;
        $state = self::state($cid);
        if (($state['active'] ?? null) !== 'draft_lorry_arrival' || !empty($state['draft_lorry_arrival']['token'])) return null;
        return ['draft_lorry_arrival', []];
    }

    /**
     * A reply to what the screen shows: the answer box or a choice on the current question card ("Label: value" or the
     * bare value), a skip of an optional field on the open draft, or the arrival follow-up. Anything else returns null
     * and the model reads it; there is no free-text intent guessing here.
     */
    public static function input(int $cid, string $text): ?array
    {
        $words = trim($text);
        $state = self::state($cid);
        $tool = $state['active'] ?? null;
        $field = $state[$tool]['question'] ?? null;
        if ($phone = self::phoneInput($cid, $words, $state)) return $phone;
        if ($skip = self::skipInput($cid, $words, $state)) return $skip;
        // The arrival follow-up card: a labelled answer from its buttons or box, or a bare answer when no draft is open.
        $next = (isset($state['arrival_question']) || (!empty($state['pending_payment_load']) && !$tool)) ? self::followUp($cid, false) : null;
        if ($next) {
            [$label, $value] = array_pad(explode(':', $words, 2), 2, null);
            $labelled = $value !== null && strcasecmp(trim($label), $next['card']['field']) === 0;
            if ($labelled || !$tool) {
                $answer = mb_strtolower(trim($labelled ? $value : $words), 'UTF-8');
                $load = $next['load_id'];
                if ($next['step'] === 'payment') {
                    $choices = array_map(fn($c) => mb_strtolower($c, 'UTF-8'), Meta::agent()['payment_follow_up']['choices']);
                    if ($answer === $choices[0] || Meta::approval($answer) === 'yes') {
                        DB::tx(function () use ($cid, $load) { self::lock($cid); self::paymentStart($cid, $load); });
                        return ['draft_purchase_payment', ['vendor' => $next['party'], 'ref_no' => $next['ref_no']]];
                    }
                    if ($answer === $choices[1] || Meta::approval($answer) === 'no') return [self::FOLLOW_UP_TOOL, ['load_id' => $load]];
                }
                if ($next['step'] === 'quality' && (Meta::approval($answer) === 'no' || preg_match('/^no (?:quality )?dispute[.!]?$/u', $answer))) {
                    return ['draft_arrival_quality', ['load_id' => $load, 'outcome' => 'no_dispute']];
                }
                if ($next['card']['field'] === 'Material plan') {
                    if ($intent = self::parseScheduleIntent($answer)) {
                        return ['draft_purchase_plan', ['load_id' => $load] + $intent];
                    }
                    if (in_array($answer, ['production', 'storage'], true)) {
                        return ['draft_purchase_plan', ['load_id' => $load, 'disposition' => $answer]];
                    }
                }
                $disposition = self::state($cid)['arrival_question']['disposition'] ?? null;
                if ($next['card']['field'] === 'Plan date' && $disposition === 'production' && ($intent = self::parseScheduleIntent($answer))) {
                    return ['draft_purchase_plan', ['load_id' => $load] + $intent];
                }
                $dateInfo = $next['card']['field'] === 'Plan date' ? Meta::spokenDateInfo($answer) : null;
                if ($next['card']['field'] === 'Plan date' && $disposition && ($answer === 'date undecided' || $dateInfo !== null)) {
                    if ($dateInfo && !empty($dateInfo['ambiguous'])) {
                        return ['draft_purchase_plan', ['load_id' => $load, 'disposition' => $disposition, 'ambiguous_date' => $dateInfo]];
                    }
                    return ['draft_purchase_plan', ['load_id' => $load, 'disposition' => $disposition,
                        'planned_on' => $answer === 'date undecided' ? 'unknown' : ($dateInfo['date'] ?? null)]];
                }
            }
        }
        if (!$tool) return null;
        $explicit = $field && preg_match('/^([a-z_ ]+)\s*:\s*(.+)$/isu', $words, $m)
            && (strcasecmp(trim($m[1]), $field) === 0 || strcasecmp(trim($m[1]), self::replyLabel($field)) === 0);
        if ($explicit) $words = trim($m[2]);
        if ($tool === 'draft_lorry_arrival' && preg_match('/^ref\b/i', $words) && ($ref = PurchaseOrderResolver::parseRefFromChoice($words))) {
            return [$tool, ['ref_no' => $ref]];
        }
        if (!$field) return null;
        // Single-candidate fuzzy did-you-mean ("Did you mean Chennai - Mach Impex?"): confirm deterministically on Yes.
        $card = $state[$tool]['card'] ?? self::currentCard($cid);
        $choices = array_values(array_filter($card['choices'] ?? [], fn($c) => is_string($c) && trim($c) !== ''));
        if (empty($state[$tool]['phone_review']) && empty($state[$tool]['token'])
            && ($card['type'] ?? null) === 'purchase_question' && ($card['field'] ?? null) === $field
            && in_array($field, ['party', 'vendor', 'ref_no'], true)
            && count($choices) === 1 && Meta::approval($words) === 'yes') {
            return [$tool, $field === 'ref_no' ? self::answer($field, $choices[0], false, $tool) : [$field => $choices[0]]];
        }
        if ($tool === 'draft_purchase_order' && !$explicit) {
            if ($field === 'commodity' && count(self::matchRawItems($words, null)) === 1) {
                return [$tool, ['commodity' => $words]];
            }
            $structured = ['party', 'commodity', 'quantity', 'rate', 'rate_unit', 'delivery_place', 'eta', 'payment_terms', 'credit_days', 'cd_percent'];
            if (in_array($field, $structured, true)) {
                $multi = self::purchaseText($words);
                $primary = self::answer($field, $words, false, $tool);
                if ($field === 'commodity' && isset($multi['commodity']) && self::matchRawItems($multi['commodity'], null)) {
                    $primary = ['commodity' => $multi['commodity']];
                }
                if ($primary) {
                    $merged = $multi + $primary;
                    if ($field === 'rate') unset($merged['qty_input'], $merged['qty_unit']);
                    return [$tool, $merged];
                }
            }
        }
        $answer = self::answer($field, $words, (bool)$explicit, $tool);
        if (!$answer && $tool === 'draft_purchase_revision' && !Meta::isInterrogative($words)) {
            // A term named without its value, or only words about the terms ("purchase terms mattum"): ask for it, or show the terms.
            if ($field === 'change' && ($explicit || self::onlyDealTerms($words))) return [$tool, []];
            // "Yes" or "Approve" to the optional reason means go ahead: it opens the review card, it saves nothing.
            if ($field === 'reason' && Meta::approval($words) === 'yes') return [$tool, ['skip' => 'reason']];
            // Another term named at a term's question moves to that one.
            if (in_array($field, self::CHANGE_TERMS, true) && ($term = self::changeTerm($words)) && $term !== $field && self::onlyDealTerms($words)) return [$tool, []];
        }
        return $answer ? [$tool, $answer] : null;
    }

    /** Parse English/Tanglish/Tamil immediate processing or wait-N-days schedule replies. */
    public static function parseScheduleIntent(string $answer): ?array
    {
        $t = mb_strtolower(trim(preg_replace('/\s+/u', ' ', $answer)), 'UTF-8');
        if ($t === '') return null;
        if (preg_match('/^(?:process\s+immediately|immediate|immediately|start\s+milling(?:\s+now)?|mill\s+now|process\s+now|ippo\s+process|udane(?:\s+process)?|உடனே)$/u', $t)) {
            return ['action' => 'immediate', 'disposition' => 'production', 'mode' => 'immediate'];
        }
        $wordNums = [
            'oru' => 1, 'one' => 1, 'a' => 1, 'ஒரு' => 1, 'ஒன்று' => 1,
            'rendu' => 2, 'two' => 2, 'இரண்டு' => 2, 'ரெண்டு' => 2,
            'moonu' => 3, 'three' => 3, 'மூன்று' => 3, 'மூணு' => 3,
            'naalu' => 4, 'nanku' => 4, 'four' => 4, 'நான்கு' => 4, 'நாலு' => 4,
            'anju' => 5, 'five' => 5, 'ஐந்து' => 5, 'அஞ்சு' => 5,
            'aaru' => 6, 'six' => 6, 'ஆறு' => 6,
            'ezhu' => 7, 'seven' => 7, 'ஏழு' => 7,
            'ettu' => 8, 'eight' => 8, 'எட்டு' => 8,
            'onbadhu' => 9, 'nine' => 9, 'ஒன்பது' => 9,
            'paththu' => 10, 'pathu' => 10, 'ten' => 10, 'பத்து' => 10,
        ];
        if (preg_match('/^(?:wait(?:\s+for)?\s+|after\s+|in\s+)?(\d{1,2})\s*(?:days?|naal|நாள்|நாட்கள்)(?:\s+wait)?$/u', $t, $m)) {
            $days = max(1, min(90, (int)$m[1]));
            return ['action' => 'wait', 'disposition' => 'production', 'mode' => 'wait', 'wait_days' => $days];
        }
        $wordPat = implode('|', array_map(fn($w) => preg_quote($w, '/'), array_keys($wordNums)));
        if (preg_match('/^(?:wait(?:\s+for)?\s+|after\s+|in\s+)?(' . $wordPat . ')\s*(?:days?|naal|நாள்|நாட்கள்)(?:\s+wait)?$/u', $t, $m)) {
            $days = $wordNums[$m[1]] ?? null;
            if ($days) {
                return ['action' => 'wait', 'disposition' => 'production', 'mode' => 'wait', 'wait_days' => $days];
            }
        }
        if (preg_match('/^storage(?:\s*\(\s*choose\s+date\s*\))?$/u', $t)) {
            return ['action' => 'storage', 'disposition' => 'storage'];
        }
        return null;
    }

    /** A typed reply to the supplier phone question on screen: a number, or Yes/No to the number awaiting confirmation. */
    public static function phoneInput(int $cid, string $words, ?array $state = null): ?array
    {
        $state ??= self::state($cid);
        $draft = $state['draft_vendor'] ?? [];
        if (($state['active'] ?? null) !== 'draft_vendor' || ($draft['question'] ?? null) !== 'phone') return null;
        if (isset($draft['phone_review']) && self::phoneDecision($words) !== null) return ['draft_vendor', []];
        $phone = self::phoneNumber($words);
        return $phone === null ? null : ['draft_vendor', ['phone' => $phone]];
    }

    /** Yes or No to the phone number on the card, in the glossary's approval and confirm words. */
    private static function phoneDecision(string $words): ?string
    {
        $words = Meta::approval(str_replace(',', ' ', preg_replace('/^\s*(?:phone|mobile)(?: number)?\s*:\s*/i', '', $words)));
        $answers = Meta::glossary()['confirm_answers'];
        return match (true) {
            $words === 'yes' || in_array($words, $answers['yes'], true) => 'yes',
            $words === 'no' || in_array($words, $answers['no'], true) => 'no',
            default => null,
        };
    }

    /** The phone number when the whole reply is one, said as digits or digit words in English, Tamil or Tanglish. */
    public static function phoneNumber(string $words): ?string
    {
        $words = trim(mb_strtolower($words), " \t\r\n.!?");
        $words = preg_replace('/^(?:(?:the|their|supplier(?:[’\x27]s)?)\s+)*(?:(?:phone|mobile|contact)(?:\s+(?:number|no\.?))?\s*(?:is\s+|:\s*)?|(?:போன்|தொலைபேசி)\s*(?:எண்\s*)?)/u', '', $words);
        $words = strtr($words, ['௦' => '0', '௧' => '1', '௨' => '2', '௩' => '3', '௪' => '4', '௫' => '5', '௬' => '6', '௭' => '7', '௮' => '8', '௯' => '9']);
        $plus = str_starts_with($words, '+') || str_starts_with($words, 'plus ');
        $words = preg_replace('/^(?:\+\s*|plus\s+)/', '', $words);
        $number = '';
        foreach (preg_split('/[\s,().\-]+/u', Meta::spoken($words), flags: PREG_SPLIT_NO_EMPTY) as $part) {
            if (!ctype_digit($part)) return null;
            $number .= $part;
        }
        return strlen($number) >= 7 && strlen($number) <= 15 ? ($plus ? '+' : '') . $number : null;
    }

    private static function phoneQuestion(string $phone): array
    {
        $question = self::question('phone', 'Use this phone number for the supplier draft?', ['Use this number', 'Enter a different number'], true);
        $question['card']['phone_review'] = $phone;
        $question['result']['phone_confirmation_pending'] = true;
        return $question;
    }

    public static function skipInput(int $cid, string $words, ?array $state = null): ?array
    {
        $state ??= self::state($cid);
        $tool = $state['active'] ?? null;
        if (!$tool || isset($state[$tool]['token'])) return null;
        $optional = self::optionalFields($tool);
        $field = $state[$tool]['question'] ?? null;
        if (!$field || !$optional) return null;
        if ($field === 'phone' && isset($state[$tool]['phone_review']) && self::phoneDecision($words) !== null) return null;
        $named = self::namedSkip($tool, $words, $optional);
        if ($named !== null) return [$tool, ['skip' => $named]];
        if (preg_match('/^(?:please\s+)?(?:skip|omit)\s+(?:all\s+)?(?:the\s+)?optional(?:\s+(?:fields|details))?[.!]?$/iD', trim($words))) {
            return [$tool, ['skip' => implode(',', $optional)]];
        }
        if (in_array($field, $optional, true) && self::isFinishOptional($words)) {
            return [$tool, ['skip' => implode(',', $optional)]];
        }
        $card = $state[$tool]['card'] ?? self::currentCard($cid);
        if (in_array($field, $optional, true) && ($card['skip'] ?? true) && ($n = self::skipCount($words)) >= 1) {
            $toSkip = array_slice(self::remainingOptionalFields($tool, $state[$tool] ?? [], $field), 0, $n);
            if ($toSkip) return [$tool, ['skip' => $toSkip]];
        }
        return null;
    }

    public static function assertStep(int $cid, ?string $step): void
    {
        if ($step !== null && (self::currentCard($cid)['step_id'] ?? null) !== $step) {
            throw new HttpError('The workflow moved to another question. Use the current question on screen.', 409);
        }
    }

    public static function maskVendorReply(int $cid, string $text): string
    {
        if (self::phoneNumber($text) !== null && self::phoneInput($cid, $text) !== null) {
            return self::VENDOR_PHONE_REPLY_MASK;
        }
        $state = self::state($cid);
        if (($state['active'] ?? null) === 'draft_vendor'
            && in_array($state['draft_vendor']['question'] ?? null, ['address', 'state_name'], true)
            && trim($text) !== '' && !Meta::isSkip($text)) {
            return self::VENDOR_POSTAL_REPLY_MASK;
        }
        if (!preg_match('/^\s*(?:postal address|address|state(?:[ _]name)?)\s*:/i', $text)) return $text;
        [$tool, $fields] = self::input($cid, $text) ?? [null, []];
        return $tool === 'draft_vendor' && (isset($fields['address']) || isset($fields['state_name']))
            ? self::VENDOR_POSTAL_REPLY_MASK : $text;
    }

    /** Extract numeric values explicitly negated ("not 25 ton", "25 ton illa") so earlier turns do not keep them heard. */
    private static function extractNegatedValues(string $text): array
    {
        $pre = '/(?<![\pL\pM\pN])(?:not|no|instead of|rather than)\s+(?:₹|rs\.?\s*)?(\d[\d,]*(?:\.\d+)?)/iu';
        $post = '/(?:₹|rs\.?\s*)?(\d[\d,]*(?:\.\d+)?)(?:\s*(?:%|kg|kgs|kilo|kilos|kilogram|kilograms|t|ton|tons|tonne|tonnes|mt|qtl|quintal|quintals|bag|bags|mootai|moottai|டன்|குவிண்டால்|கிலோ|மூட்டை|rupees?|rubai|ரூபாய்))?(?:\s*(?:per\s+|\/\s*)(?:kg|kilo|qtl|quintals?|mt|tonnes?|ton))?(?:\s*-?\s*(?:ku|kku|ukku|க்கு))?(?:\s*[-–,]?\s*(?:illa|illai|illae|alla|vendam|vendaam|venam|venaam|kidaiyathu|kidaiyadhu|kedayathu|இல்லை|வேண்டாம்|அல்ல|கிடையாது))(?![\pL\pM\pN])/iu';
        $vals = [];
        foreach ([$pre, $post] as $rx) {
            if (preg_match_all($rx, $text, $ms)) {
                foreach ($ms[1] as $raw) $vals[] = round((float)str_replace(',', '', $raw), 4);
            }
        }
        return array_values(array_unique($vals));
    }

    /** A figure and a quantity unit, in any of the glossary's unit words (kg, ton, quintal, bag, mootai, டன்…). */
    private static function qtyPattern(): string
    {
        $units = Meta::alternation(array_merge(...array_values(Meta::glossary()['units']['quantity'])));
        return '([\d,]+(?:\.\d+)?)\s*(' . $units . ')(?![\p{L}\p{M}\p{N}])';
    }

    /** Remove negated quantities/rates ("not 25 ton", "25 ton illa", "25 டன் இல்லை") before extracting active figures. */
    private static function stripNegatedNumbers(string $text): string
    {
        $pre = '/(?<![\pL\pM\pN])(?:not|no|instead of|rather than)\s+(?:₹|rs\.?\s*)?\d[\d,]*(?:\.\d+)?(?:\s*(?:%|kg|kgs|kilo|kilos|kilogram|kilograms|t|ton|tons|tonne|tonnes|mt|qtl|quintal|quintals|bag|bags|mootai|moottai|டன்|குவிண்டால்|கிலோ|மூட்டை|rupees?|rubai|ரூபாய்))?(?:\s*(?:per\s+|\/\s*)(?:kg|kilo|qtl|quintals?|mt|tonnes?|ton))?(?:\s*-?\s*(?:ku|kku|ukku|க்கு))?/iu';
        $post = '/(?:₹|rs\.?\s*)?\d[\d,]*(?:\.\d+)?(?:\s*(?:%|kg|kgs|kilo|kilos|kilogram|kilograms|t|ton|tons|tonne|tonnes|mt|qtl|quintal|quintals|bag|bags|mootai|moottai|டன்|குவிண்டால்|கிலோ|மூட்டை|rupees?|rubai|ரூபாய்))?(?:\s*(?:per\s+|\/\s*)(?:kg|kilo|qtl|quintals?|mt|tonnes?|ton))?(?:\s*-?\s*(?:ku|kku|ukku|க்கு))?(?:\s*[-–,]?\s*(?:illa|illai|illae|alla|vendam|vendaam|venam|venaam|kidaiyathu|kidaiyadhu|kedayathu|இல்லை|வேண்டாம்|அல்ல|கிடையாது))(?![\pL\pM\pN])/iu';
        return trim(preg_replace('/\s+/u', ' ', (string)preg_replace([$pre, $post], ' ', $text)));
    }

    private static function purchaseText(string $text, ?string $field = null): array
    {
        $fields = [];
        $original = $text;
        $rateUnits = Meta::alternation(array_merge(...array_values(Meta::glossary()['units']['rate'])));
        // Figures said in words ("muppathu ton", "இருபத்து ஐந்து டன்", "25 point anju ton") are read as digits first,
        // then explicitly negated clauses ("25 ton illa 20 ton") are stripped so corrections take precedence.
        $text = self::stripNegatedNumbers(Meta::spoken($text));
        if ($field !== 'rate' && $field !== 'price' && preg_match_all('/' . self::qtyPattern() . '/iu', $text, $qm, PREG_SET_ORDER)) {
            $q = end($qm);
            $fields += ['qty_input' => (float)str_replace(',', '', $q[1]), 'qty_unit' => Drafts::unit($q[2])];
        }
        if (($field === 'rate' || $field === 'price') && preg_match('/^\s*(?:₹|rs\.?\s*)?([\d,]+(?:\.\d+)?)/iu', $text, $r)) {
            $fields['rate_input'] = (float)str_replace(',', '', $r[1]);
        } elseif (!$field && preg_match_all('/(?:₹|\brs\.?\s*|\b(?:rate|price|vilai)(?:\s+is|\s*:)?\s+)([\d,]+(?:\.\d+)?)|([\d,]+(?:\.\d+)?)\s*(?:rupees?|rubai|ரூபாய்)/iu', $text, $rm, PREG_SET_ORDER)) {
            $r = end($rm);
            $fields['rate_input'] = (float)str_replace(',', '', $r[1] !== '' ? $r[1] : $r[2]);
        }
        if (!$field && !isset($fields['rate_input'])
            && preg_match_all('/(?<![\d.,])([\d,]+(?:\.\d+)?)\s*(?:rupees?|rs\.?|rubai|ரூபாய்)?\s*(?:per\s+|\/\s*)(?:' . $rateUnits . ')(?![\p{L}\p{M}\p{N}])/iu', $text, $rm, PREG_SET_ORDER)) {
            $r = end($rm);
            $fields['rate_input'] = (float)str_replace(',', '', $r[1]);
        }
        if ($field !== 'quantity' && $field !== 'qty') {
            if (preg_match_all('/(?:per\s+|\/\s*)(' . $rateUnits . ')(?![\p{L}\p{M}\p{N}])/iu', $text, $um) && $um[1]) {
                $fields['rate_unit'] = Drafts::unit(end($um[1]), true);
            } elseif (preg_match_all('/(?<![\p{L}\p{M}\p{N}])(' . $rateUnits . ')-?(?:ku|kku|ukku|க்கு)(?![\p{L}\p{M}\p{N}])/iu', $text, $um) && $um[1]) {
                $fields['rate_unit'] = Drafts::unit(end($um[1]), true);
            } elseif (in_array($field, ['rate', 'price'], true)
                && preg_match('/^\s*(?:₹|rs\.?\s*)?[\d,]+(?:\.\d+)?\s*(?:rupees?|rs\.?|rubai|ரூபாய்)?\s*(' . $rateUnits . ')(?![\p{L}\p{M}\p{N}])/iu', $text, $um)) {
                $fields['rate_unit'] = Drafts::unit($um[1], true);
            }
        }
        if ($field) return $fields;
        $text = $original;
        if (preg_match('/\b(?:FAQ|SQ|Nadu)(?:\s+Normal)?\s+(?:urad|orid|oraid|ulundu|ulundhu)\b|\b(?:urad|orid|oraid|ulundu|ulundhu|toor|moong)\b/iu', $text, $m)) {
            $fields['commodity'] = $m[0];
        }
        // The supplier is the words after "from", up to "at" (the price, in figures or words), "with", "for" or a comma.
        if (preg_match('/\bfrom\s+([^,;]+?)(?=\s+(?:at|with|for)\s+|[,;]|$)/iu', $text, $m)
            && !preg_match('/^\d{4}-\d{2}-\d{2}\b/', trim($m[1]))) {
            $fields['party'] = trim($m[1], " .");
        }
        if (($delivery = self::statedArrivalDelivery($text)) !== null) $fields['delivery_place'] = $delivery;
        if (($payment = self::statedPayment($text)) !== null) $fields['payment_terms'] = $payment;
        if (($fields['payment_terms'] ?? null) === 'credit'
            && preg_match('/(?<![\d.,])(\d{1,4})\s*(?:days?|naal|நாள்|நாட்கள்)(?![\p{L}\p{N}])/iu', $text, $cm)) {
            $fields['credit_days'] = (int)$cm[1];
        }
        if (preg_match('/(?<![\d.,])(\d+(?:\.\d+)?)\s*(?:%|percent|சதவீதம்)\s*(?:cash\s+(?:cutting|discount)|cd\b)|\b(?:cash\s+(?:cutting|discount)|cd)\s*(?:is\s+|of\s+|:\s*)?(\d+(?:\.\d+)?)\s*(?:%|percent|சதவீதம்)?/iu', $text, $cdm)) {
            $cdVal = (float)($cdm[1] !== '' ? $cdm[1] : ($cdm[2] ?? ''));
            if ($cdVal >= 0 && $cdVal <= 10) $fields['cd_percent'] = $cdVal;
        }
        if (!Meta::isInterrogative($text)) {
            if (preg_match('/(?:^|[,;])\s*unknown\s*(?:$|[,;])|\b(?:eta\s+(?:is\s+)?unknown|unknown\s+eta|delivery\s+date\s+(?:illa|unknown|not\s+fixed)|time\s+window\s+kidayathu)\b/iu', $text)) {
                $fields['eta'] = 'unknown';
            } elseif (preg_match('/\bmultiple\s+lorries\b/iu', $text)) {
                $fields['eta'] = 'multiple_lorries';
            } elseif (preg_match('/\b(\d{4}-\d{2}-\d{2})(?:\s+(?:to|through)\s+(\d{4}-\d{2}-\d{2}))?\b/i', $text, $dm)) {
                $fields += ['eta' => 'window', 'delivery_from' => $dm[1], 'delivery_to' => $dm[2] ?? $dm[1]];
            }
        }
        return $fields;
    }

    private static function answer(string $field, string $words, bool $explicit, string $tool): array
    {
        $lower = mb_strtolower(trim($words, " \t.!?"));
        if ($tool === 'draft_lorry_arrival' && $lower === 'await evidence') return ['evidence' => 'await'];
        if ($field === 'delivery_plan_no') {
            if (in_array($lower, ['unscheduled', 'unscheduled arrival', 'no plan'], true)) return [$field => 0];
            if (preg_match('/^(?:plan\s+)?(\d+)(?:\s*·.*)?$/u', $lower, $m)) return [$field => (int)$m[1]];
        }
        if (in_array($lower, ['skip', 'none', 'no broker', 'no note'], true)
            && in_array($field, self::optionalFields($tool), true)) {
            return ['skip' => $field];
        }
        if ($field === 'ref_no') {
            if ($ref = PurchaseOrderResolver::parseRefFromChoice($words)) return [$field => $ref];
            // A supplier or item instead of a Ref: the workflow finds the order by it.
            return !Meta::isInterrogative($words) && !in_array(Meta::approval($words), ['yes', 'no'], true)
                && PurchaseOrderResolver::find(['query' => $words], self::orderStatuses($tool), 1) ? ['vendor' => $words] : [];
        }
        if ($field === 'change') {
            // Anything said besides deal terms may be another task ("resale credit 5000", "advance 50000 kuduthen"): the model reads it.
            if (Meta::isInterrogative($words) || (!$explicit && !self::onlyDealTerms($words))) return [];
            return self::revisionText($words) ?: ($explicit ? self::purchaseText($words, 'rate') : []);
        }
        if (in_array($tool, ['draft_lorry_arrival', 'draft_purchase_order', 'draft_purchase_revision'], true) && $field === 'delivery_place') {
            $delivery = self::statedArrivalDelivery($words);
            if ($delivery === null && $tool !== 'draft_lorry_arrival' && !Meta::isInterrogative($words)) {
                $theniPat = Meta::alternation(Meta::words('delivery', 'theni'));
                $spotPat = Meta::alternation(Meta::words('delivery', 'spot'));
                if (preg_match('/^(?:' . $theniPat . ')(?:\s+delivery)?(?:\s*[,;]|$)/iu', $lower)) $delivery = 'theni';
                elseif (preg_match('/^(?:' . $spotPat . ')(?:\s+delivery)?(?:\s*[,;]|$)/iu', $lower)) $delivery = 'spot';
            }
            return $delivery ? [$field => $delivery] : [];
        }
        if (in_array($field, ['quantity', 'theni_net_kg'], true)) {
            $q = self::purchaseText($words, 'quantity');
            if ($field === 'quantity') return $q;
            $kg = in_array($q['qty_unit'] ?? null, ['kg', 'ton', 'qtl'], true) ? Drafts::quantityKg($q) : null;
            return $kg === null ? [] : [$field => $kg];
        }
        if ($field === 'rate') return self::purchaseText($words, 'rate');
        if ($field === 'rate_unit') {
            $unit = Drafts::unit(preg_replace('/^per\s+/i', '', $lower), true);
            if ($unit === null && !Meta::isInterrogative($words)) {
                $unit = self::purchaseText($words, 'rate')['rate_unit'] ?? null;
            }
            return $unit ? [$field => $unit] : [];
        }
        if ($field === 'eta' && !Meta::isInterrogative($words)) {
            if (preg_match('/^(unknown|multiple lorries)(?:\s*[,;]|$)/u', $lower, $em)
                && ($em[1] === 'unknown' || $tool !== 'draft_purchase_revision')) {
                return ['eta' => str_replace(' ', '_', $em[1])];
            }
            if (preg_match('/^(\d{4}-\d{2}-\d{2})(?:\s+(?:to|through)\s+(\d{4}-\d{2}-\d{2}))?(?:\s*[,;]|$)/i', $lower, $m)) {
                return ['eta' => 'window', 'delivery_from' => $m[1], 'delivery_to' => $m[2] ?? $m[1]];
            }
        }
        if ($field === 'payment_terms') {
            $payment = self::statedPayment($words);
            if ($payment !== null) return [$field => $payment];
        }
        if ($field === 'cd_percent' && in_array($lower, ['yes','yes please'], true)) {
            return [$field => Rules::num('default_cd_percent', 3)];
        }
        if (in_array($field, ['delivery_place', 'gst_status', 'opening_side'], true)) {
            $options = ['delivery_place' => ['theni', 'spot'], 'gst_status' => ['registered', 'unregistered'], 'opening_side' => ['dr', 'cr']];
            if (in_array($lower, $options[$field], true)) return [$field => $lower];
        }
        if (in_array($field, ['credit_days', 'cd_percent', 'opening_balance', 'delivery_plan_no'], true)
            && preg_match('/^(?:₹\s*)?([\d,]+(?:\.\d+)?)(?:\s*(%|days|dr|cr))?$/i', $lower, $m)) {
            return [$field => (float)str_replace(',', '', $m[1])] + (in_array($m[2] ?? '', ['dr', 'cr'], true) ? ['opening_side' => $m[2]] : []);
        }
        if ($field === 'vehicle_no' && preg_match('/^[A-Z]{2}\s*\d{1,2}\s*[A-Z]{0,3}\s*\d{1,4}$/i', $words)) return [$field => $words];
        if (in_array($field, ['party', 'vendor', 'broker'], true) && ($explicit || count(self::parties($words, $field === 'broker')) === 1)) return [$field => $words];
        if ($field === 'commodity' && ($explicit || self::matchRawItems($words, null))) return [$field => $words];
        if ($explicit && in_array($field, ['name', 'place', ...self::privateFields('draft_vendor'), 'spot_location',
            'advance_terms', 'note', 'reason', 'proforma_no'], true)) return [$field => $words];
        return [];
    }
}
