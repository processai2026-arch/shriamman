<?php
declare(strict_types=1);

namespace App\Ai;

use App\Core\Audit;
use App\Core\Auth;
use App\Core\DB;
use App\Core\Fmt;
use App\Core\HttpError;
use App\Core\V;
use App\Domain\Loads;
use App\Domain\Stock;

/**
 * Kynetropo Agent - Personal Secretary.
 * The model only reads (fixed datasets) and proposes; every save becomes a confirm card with a single-use token.
 * Cards (checklists, cross-checks, forms) are built here from real rows, never from model text.
 */
final class Agent
{
    private const MAX_HOPS = 3;
    private const HISTORY_TURNS = 16;
    private const COMPACT_AT = 0.7;          // of the routed model's window
    private const SOFT_BUDGET_TOKENS = 24000; // keep calls cheap even on 1M-token models

    /** Stable prefix: identical bytes on every call so providers can cache it. Never put dates or ids here. */
    private const SYSTEM = <<<TXT
You are "Kynetropo Agent", the personal secretary of Shri Amman Dhall Mill, an urad dal mill in Theni, Tamil Nadu.
Speak like a careful accountant: short, plain sentences. Match the user's language AND script: Tanglish (Tamil words in English letters) gets a Tanglish reply in English letters; Tamil script gets Tamil script; English gets English. Keep numbers, ₹ amounts, lorry numbers and Ref numbers in digits. Write rupees in Indian grouping (₹1,39,73,274, ₹4,87,376) and weights in kg or tonnes.

How the mill works:
- Brokers phone in deals: party, commodity (FAQ urad, SQ, Nadu), quantity (tons, boxes, bags), rate per kg or per quintal,
  payment (advance / against LR / credit), delivery (Theni delivery = supplier pays freight; Spot / camp = freight is our cost),
  cash discount (CD %). Each deal gets a Ref number and a permanent 12-point checklist.
- Each lorry brings: final bill (Bill of Supply), proforma, origin weighbridge slip, lorry receipt, Theni weighbridge slip,
  194C declaration, RC, GPS unloading photo. The system cross-checks them; you only speak about mismatches.
- Billing is on origin net weight; shortage = origin net - Theni net, valued at the bill rate.
- Owner decisions on a shortage, rate difference or quality cut: Yes = recover it from the supplier (a Debit Note against
  that bill is booked once the lorry is posted), No = let it go, Alter = recover a different amount (e.g. half).
- Milling: raw urad -> dal (about 76 %), split, husk, kurunai, dust, loss.
- Words: use Tally terms (Ledger, Voucher, Stock Item, Godown, Debit Note).

Rules:
- Names, GSTIN, phone and bank numbers reach you as codes like PARTY_07; use the codes as given, never guess real names.
- Never invent a figure. Every rupee or kg you state must come from a tool result.
- To find a named ERP record, call find_records. Use read_data for summaries and balances. To create or change anything, call the matching action tool; it only prepares a
  card that the owner confirms. A question, a filled field and a skipped field only update a draft. Only an ERP
  confirmation receipt can say a record was saved. If a tool returns an error, report the error and the next available step.
- Ask only for what is missing. If a tool result already answers the question, reply in one or two sentences.
TXT;

    private const PURCHASE_INSTRUCTION = <<<'TXT'
For a new purchase, call draft_purchase_order with the supplier name the user gave on the first turn. It checks the supplier master, including suppliers with no deals or balances. If the request is to find a supplier, use find_records with kind=suppliers. Open deals and balances cannot establish whether a supplier exists. For every follow-up call the same draft tool with the newly supplied terms. Never infer the item, party, units, or missing terms. Dates must be YYYY-MM-DD; use the current date to interpret relative dates. Ask for each planned lorry's expected date or window and weight if the user knows them. Supply the complete delivery_plans list when setting or changing the schedule. Use eta=unknown or eta=multiple_lorries without dates only when stated. Capture credit days, advance details and cash cutting separately. Cash cutting applies to a confirmed immediate payment, and never to credit. When the user asks to add a supplier, use draft_vendor. Supply the user's own values only and send skip only for specifically skipped fields. The group is Sundry Creditors.
For Alter quantity or price on the unsaved purchase, use draft_purchase_order. For an existing record use draft_purchase_revision; collect the Ref and reason. Start a new workflow with start_new=yes only when the user explicitly starts another deal, supplier, revision or lorry.
For an arrival or receipt, use draft_lorry_arrival, never draft_purchase_order or post_lorry. Begin with the commodity/grade and actual net weight the user reports (convert tonnes to kg), even without supplier or Ref. Ask the question returned by the ERP and use its candidates. Reuse the details the ERP retained. Collect registration, proforma and actual net weight. Use evidence=await only at the user's explicit request. Never claim the arrival was posted.
If the ERP returns a question, ask that question in the user's language. Review the ERP's returned details before approval. A proposal is never a save.
TXT;

    public static function liveInstruction(string $approvalMode, string $pending = ''): string
    {
        return self::SYSTEM . "\n\n" . self::PURCHASE_INSTRUCTION . "\n\n" . PurchaseAssistant::INSTRUCTIONS
            . "\n\nLive voice: Speak briefly and say numbers clearly. Match the user's language and script in Tamil, English or Tanglish."
            . " Party and broker names may be provided in full and should be spoken as given. Never read privacy codes or private identifiers aloud."
            . " For a complete draft with a voice_confirmation, read back the ERP review and ask for Yes or No as a separate reply. The user may also say the displayed confirmation phrase. The app handles the reply. Never call a tool to confirm or decline. Wait for the ERP confirmation result."
            . " For supplier phone, only ask the user to confirm when the ERP returns phone_confirmation_pending. Wait for the ERP to report draft_field_confirmed before moving past Phone. Do not read the number aloud."
            . " After a supplier is saved, use draft_purchase_order to resume an existing pending deal. After recording an arrival, ask for receipt documents, quality and the material plan."
            . " In $approvalMode approval mode, other actions still require screen confirmation."
            . " Today is " . date('Y-m-d') . ($pending ? ". $pending" : '.');
    }

    public static function liveTools(): array
    {
        return self::tools();
    }

    public static function tools(): array
    {
        // Deterministic order and wording: part of the cached prefix.
        return [...PurchaseConversation::tools(), ...PurchaseAssistant::tools(), RecordFinder::tool(),
            ['name' => 'decide_exception', 'description' => 'Prepare the owner\'s decision on a claim. Yes recovers the stated amount, No waives it, and Alter records the negotiated recovery amount.',
             'schema' => ['type' => 'object', 'properties' => [
                 'exception_id' => ['type' => 'integer'], 'decision' => ['type' => 'string', 'enum' => ['yes', 'no', 'alter']],
                 'amount' => ['type' => 'number', 'description' => 'New amount for alter, in rupees'], 'note' => ['type' => 'string']],
                 'required' => ['exception_id', 'decision']]],
            ['name' => 'find_lorry', 'description' => 'Open a lorry by its number: documents read, cross-check results and what needs the owner.',
             'schema' => ['type' => 'object', 'properties' => ['vehicle_no' => ['type' => 'string']], 'required' => ['vehicle_no']]],
            ['name' => 'post_lorry', 'description' => 'Prepare posting an accepted lorry into the books (purchase voucher, stock in, TDS, freight once).',
             'schema' => ['type' => 'object', 'properties' => ['load_id' => ['type' => 'integer']], 'required' => ['load_id']]],
            ['name' => 'read_data', 'description' => 'Read business data. Use purchase_checklist for progress, clearance and tasks, optionally with filters.ref_no. Use purchase_insights for seasonal planning and historical stock exceptions, optionally with filters.month (YYYY-MM). Other datasets include needs_you, open_deals, deal (filters.ref_no), stock, party_balances, lorries_recent, unit_cost, buyer_dues, sales_recent, bank_open, books_summary and monthly_review.',
             'schema' => ['type' => 'object', 'properties' => [
                 'dataset' => ['type' => 'string', 'enum' => ['bank_open', 'books_summary', 'buyer_dues', 'deal', 'lorries_recent', 'monthly_review', 'needs_you', 'open_deals', 'party_balances', 'purchase_checklist', 'purchase_insights', 'sales_recent', 'stock', 'unit_cost']],
                 'filters' => ['type' => 'object', 'properties' => ['ref_no' => ['type' => 'integer'], 'name' => ['type' => 'string'], 'month' => ['type' => 'string']]]],
                 'required' => ['dataset']]],
            ['name' => 'start_milling', 'description' => 'Prepare starting a milling batch from raw stock.',
             'schema' => ['type' => 'object', 'properties' => ['input_kg' => ['type' => 'number'], 'item' => ['type' => 'string']], 'required' => ['input_kg']]],
        ];
    }

    public static function message(?int $conversationId, string $text, array $attachmentIds = [], ?string $screen = null, ?string $questionStep = null): array
    {
        $uid = Auth::id();
        $conv = $conversationId ? DB::one('SELECT * FROM ai_conversations WHERE id = ? AND user_id = ?', [$conversationId, $uid]) : null;
        if (!$conv) {
            $cid = DB::insert('ai_conversations', ['user_id' => $uid, 'title' => mb_substr(trim($text) ?: 'New chat', 0, 60)]);
            $conv = DB::one('SELECT * FROM ai_conversations WHERE id = ?', [$cid]);
        }
        $cid = (int)$conv['id'];
        if ($questionStep !== null) {
            return DB::tx(function () use ($cid, $text, $attachmentIds, $screen, $questionStep) {
                PurchaseConversation::lock($cid);
                PurchaseConversation::assertStep($cid, $questionStep);
                return self::message($cid, $text, $attachmentIds, $screen);
            });
        }
        $masker = new Masker($cid);
        $masked = $masker->mask(PurchaseConversation::maskVendorReply($cid, $text));
        DB::insert('ai_messages', ['conversation_id' => $cid, 'role' => 'user', 'content' => $text, 'masked_content' => $masked,
            'attachments' => DB::arr($attachmentIds)]);

        $steps = [];
        $cards = [];
        $skip = PurchaseConversation::skipInput($cid, $text);
        $phone = PurchaseConversation::phoneInput($cid, $text, false);
        $newOrder = $attachmentIds ? null : PurchaseConversation::newOrderInput($text);
        $input = $phone ?? $skip ?? $newOrder ?? PurchaseConversation::input($cid, $text);
        $step = PurchaseRules::stageFor($input[0] ?? (PurchaseConversation::state($cid)['active'] ?? null));
        $rules = $step ? PurchaseRules::forStage($step) : [];
        $direct = self::purchaseReply($cid, $text, $phone ?? $skip ?? $newOrder ?? ($rules ? null : $input));
        if ($direct !== null) {
            [$reply, $card, $destination] = $direct + [2 => null];
            return self::reply($cid, $reply, $masker, $card ? [$card] : [], [], null, 0.0, (int)$conv['tokens_in_context']) + ($destination ? ['destination' => $destination] : []);
        }
        if (!$attachmentIds && preg_match('/^(?:please\s+)?(?:find|look up|search for)\s+(?:the\s+)?(supplier|vendor|broker|customer)\s+(.+?)[.!?]?$/iuD', trim($text), $match)) {
            $kind = match (mb_strtolower($match[1])) { 'supplier', 'vendor' => 'suppliers', 'broker' => 'brokers', 'customer' => 'customers' };
            $data = RecordFinder::search(['kind' => $kind, 'query' => $match[2]]);
            $steps[] = ['kind' => 'tool', 'label' => 'Searched ERP records'];
            return self::reply($cid, '', $masker, [$data['card']], $steps, null, 0.0, (int)$conv['tokens_in_context']);
        }
        self::compactIfNeeded($conv, $steps);
        $history = self::history($cid, (int)($conv['compacted_upto'] ?? 0));
        $documents = PurchaseAssistant::attachments($cid);
        $system = [
            ['text' => self::SYSTEM . "\n\n" . self::PURCHASE_INSTRUCTION . "\n\n" . PurchaseAssistant::INSTRUCTIONS, 'cache' => true],
            ['text' => 'Today: ' . date('l, j M Y, g:i A') . '. User role: ' . Auth::user()['role'] . ($screen ? ". Screen open: $screen" : '') . '.'
                . "\n" . PurchaseConversation::hint($cid)
                . ($rules ? "\nEnabled rules for this purchase step: " . json_encode($masker->maskDeep($rules), JSON_UNESCAPED_UNICODE)
                    . "\nAsk any required question from these rules before proposing a change." : '')
                . ($documents ? "\nDocument status for files in this conversation: " . json_encode($masker->maskDeep($documents), JSON_UNESCAPED_UNICODE) : '')
                . ($conv['pinned_memory'] ? "\n\nEarlier in this chat (summary):\n" . $conv['pinned_memory'] : ''), 'cache' => false],
        ];
        $messages = $history;
        $reply = '';
        $model = null;
        $charge = 0.0;

        for ($hop = 0; $hop < self::MAX_HOPS; $hop++) {
            $res = ModelRouter::call('agent_chat', ['system' => $system, 'messages' => $messages, 'tools' => self::tools()], [], $cid, $uid);
            $model = $res['model'];
            $charge += $res['charge_inr'];
            if ($res['fallback_notes']) $steps[] = ['kind' => 'route', 'label' => 'Answered by ' . $model['label']];
            if (!$res['tool_calls']) { $reply = $res['text']; break; }

            $messages[] = ['role' => 'assistant', 'parts' => array_merge($res['text'] !== '' ? [['text' => $res['text']]] : [],
                array_map(fn($c) => ['tool_call' => $c], $res['tool_calls']))];
            $results = [];
            $stop = false;
            $purchaseReply = false;
            foreach ($res['tool_calls'] as $call) {
                $args = $masker->unmaskDeep($call['args'] ?? []);
                try {
                    [$result, $card, $isAction] = self::runTool($call['name'], $args, $cid, 'agent', $text);
                } catch (HttpError $e) {
                    [$result, $card, $isAction] = [['error' => $e->getMessage()], ['type' => 'notice', 'tone' => 'warn', 'text' => $e->getMessage()], false];
                }
                $steps[] = ['kind' => 'tool', 'label' => self::stepLabel($call['name'], $args)];
                if ($card) $cards[] = $card;
                if ($isAction) $stop = true;
                if (isset(PurchaseConversation::ACTIONS[$call['name']]) && $card) {
                    $purchaseReply = true;
                    break;
                }
                $results[] = ['tool_result' => ['id' => $call['id'], 'name' => $call['name'],
                    'content' => json_encode($masker->maskDeep($result), JSON_UNESCAPED_UNICODE)]];
            }
            $messages[] = ['role' => 'user', 'parts' => $results];
            if ($purchaseReply) {
                $reply = '';
                break;
            }
            if ($stop || $hop === self::MAX_HOPS - 1) {
                // An action card waits for the owner; or we ran out of hops: one short closing line.
                $reply = $stop ? 'Review the details and confirm on screen.' : $res['text'];
                break;
            }
        }

        return self::reply($cid, $reply, $masker, $cards, $steps, $model, $charge, (int)(strlen(json_encode($messages)) / 4));
    }

    private static function purchaseReply(int $cid, string $text, ?array $input): ?array
    {
        $words = self::approvalWords($text);
        if (in_array($words, ['yes', 'no', ...PurchaseConversation::PHRASES], true)) {
            $state = PurchaseConversation::state($cid);
            $tool = $state['active'] ?? null;
            $token = $state[$tool]['token'] ?? null;
            if ($token && $token === (PurchaseConversation::currentCard($cid)['token'] ?? null) && (in_array($words, ['yes', 'no'], true)
                || $words === PurchaseConversation::PHRASES[PurchaseConversation::ACTIONS[$tool]])) {
                try {
                    $result = self::execute($token, ['decline' => $words === 'no']);
                    return [$result['text'], $result['card'] ?? null, $result['destination'] ?? null];
                } catch (HttpError $e) {
                    return [$e->getMessage(), null];
                }
            }
        }
        if (!$input) return null;
        try {
            [, $card] = self::runTool($input[0], $input[1], $cid, 'agent', $text);
            return ['', $card];
        } catch (HttpError $e) {
            return [$e->getMessage(), null];
        }
    }

    public static function approvalWords(string $words): string
    {
        $words = strtolower(trim(rtrim(trim(preg_replace('/\s+/u', ' ', $words)), '.!?,')));
        return match ($words) {
            'ஆம்', 'ஆமாம்', 'ஆமா', 'aam', 'aama', 'aamaa', 'aamam', 'aamaam' => 'yes',
            'இல்லை', 'இல்ல', 'வேண்டாம்', 'வேணாம்', 'illai', 'illa', 'vendam', 'vendaam', 'venam', 'venaam' => 'no',
            default => $words,
        };
    }

    private static function reply(int $cid, string $reply, Masker $masker, array $cards, array $steps, ?array $model, float $charge, int $tokens): array
    {
        $shown = $masker->unmask($reply);
        if ($shown === '' && !$cards) $shown = 'No ERP action was completed. Tell me what to check or change.';
        $mid = DB::insert('ai_messages', ['conversation_id' => $cid, 'role' => 'assistant', 'content' => $shown, 'masked_content' => $masker->mask($shown),
            'cards' => $cards ?: null, 'steps' => $steps ?: null]);
        DB::exec('UPDATE ai_conversations SET updated_at = now(), tokens_in_context = ? WHERE id = ?', [$tokens, $cid]);
        return ['conversation_id' => $cid, 'message' => ['id' => $mid, 'role' => 'assistant', 'content' => $shown, 'cards' => $cards, 'steps' => $steps],
                'model' => $model, 'charge_inr' => round($charge, 4), 'context' => ['tokens' => $tokens, 'window' => $model['context_tokens'] ?? 0],
                'wallet' => Wallet::state(), 'workflow_card' => PurchaseConversation::currentCard($cid)];
    }

    /** @return array{0: array, 1: ?array, 2: bool} result for the model, card for the user, is-action */
    public static function runTool(string $name, array $a, int $cid, string $source = 'agent', string $words = ''): array
    {
        $action = PurchaseConversation::ACTIONS[$name] ?? $name;
        if (isset(self::ACTION_ROLES[$action]) && !self::allowed($action)) {
            throw new HttpError('Your role cannot do this. Ask the owner or the accountant.', 403);
        }
        if ($name === 'purchase_step') return [['rules' => PurchaseRules::forStage((string)($a['stage'] ?? ''))], null, false];
        if (isset(PurchaseAssistant::TO_ACTION[$name])) {
            return DB::tx(function () use ($name, $a, $cid, $source) {
                PurchaseConversation::lock($cid);
                $question = $name === 'draft_purchase_plan' && $source !== 'voice' ? PurchaseConversation::planningQuestion($cid, $a) : null;
                if (($a['planned_on'] ?? null) === 'unknown') unset($a['planned_on']);
                $proposal = $question ? [$question['result'], $question['card'], false] : self::preparePurchaseAction($name, $a, $cid);
                if (isset($proposal[1]['token'])) $proposal[1]['workflow'] = 'Purchase workflow';
                PurchaseConversation::activate($cid, $name, $proposal[1]['token'] ?? null, $proposal[1]);
                return $proposal;
            });
        }
        if (isset(PurchaseConversation::ACTIONS[$name])) {
            return PurchaseConversation::prepare($name, $a, $cid, $source, $words);
        }
        switch ($name) {
            case 'find_records':
                $data = RecordFinder::search($a);
                return [$data['result'], $data['card'], false];

            case 'read_data':
                $data = DataSets::read((string)($a['dataset'] ?? ''), (array)($a['filters'] ?? []));
                return [$data['result'], $data['card'], false];

            case 'find_lorry':
                $v = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', (string)($a['vehicle_no'] ?? '')));
                $id = DB::value('SELECT id FROM loads WHERE vehicle_no = ? ORDER BY id DESC LIMIT 1', [$v]);
                if (!$id) return [['found' => false, 'vehicle_no' => $v], ['type' => 'notice', 'text' => "No lorry $v on any open deal yet. Forward its documents and I'll match it to the right order."], false];
                $l = Loads::get((int)$id);
                $evidence = $l['evidence'] ?? null;
                return [['load_id' => $l['id'], 'ref_no' => $l['ref_no'], 'party' => $l['party'], 'status' => $l['status'],
                    'checks' => array_map(fn($c) => [$c['check_key'], $c['result'], $c['found']], $l['checks']),
                    'evidence' => $evidence ? ['stage' => $evidence['stage'], 'counts' => $evidence['counts'], 'quality_recorded' => $evidence['quality_recorded'],
                        'items' => array_map(fn($item) => array_intersect_key($item, array_flip(['kind','label','status','issues','can_waive'])), $evidence['items'])] : null,
                    'open_exceptions' => array_values(array_filter($l['exceptions'], fn($e) => in_array($e['status'], ['open','deferred'], true)))],
                        ['type' => 'lorry', 'load' => self::lorryCard($l)], false];

            case 'start_milling':
                $item = DB::one("SELECT id, name FROM stock_items WHERE kind = 'raw' AND (? = '' OR name ILIKE '%' || ? || '%') ORDER BY id LIMIT 1", [(string)($a['item'] ?? ''), (string)($a['item'] ?? '')]);
                if (!$item) throw new HttpError('No raw stock item found');
                $token = self::mint('start_milling', ['input_item_id' => (int)$item['id'], 'input_kg' => (float)$a['input_kg']], $cid);
                $have = Stock::available((int)$item['id'], null, 'raw');
                return [['prepared' => true, 'raw_available_kg' => (float)$have['kg']], ['type' => 'confirm', 'token' => $token, 'title' => 'Start milling',
                    'lines' => [['Input', $item['name']], ['Quantity', number_format((float)$a['input_kg']) . ' kg'], ['Raw in stock', number_format((float)$have['kg']) . ' kg']],
                    'button' => 'Start batch'], true];
        }
        throw new HttpError("Unknown tool $name");
    }

    private static function preparePurchaseAction(string $name, array $a, int $cid): array
    {
        if ($name === 'post_lorry') {
            $load = Loads::get(V::int($a, 'load_id'));
            if (!$load['can_post']) return [['missing' => $load['posting_blocks'] ?: ['Complete the lorry checks']], ['type' => 'lorry', 'load' => self::lorryCard($load)], false];
            return PurchaseAssistant::card($name, ['load_id' => (int)$load['id']], $cid, "Post lorry {$load['vehicle_no']} · Ref {$load['ref_no']}",
                [['Bill', $load['bill_no']], ['Amount', Fmt::inr((float)$load['bill_amount'], 2)],
                    ['Received at Theni', number_format((float)$load['theni_net_kg']) . ' kg']], 'Post to books');
        }
        if ($name !== 'decide_exception') return PurchaseAssistant::propose($name, $a, $cid);
        $ex = DB::one("SELECT id, kind, amount FROM exceptions WHERE id = ? AND status IN ('open','deferred')",
            [V::int($a, 'exception_id')]) ?? throw new HttpError('That claim is no longer open.', 404);
        $decision = V::oneOf($a, 'decision', ['yes','no','alter']) ?? throw new HttpError('Choose recover, waive or change the amount.', 422);
        $amount = $decision === 'alter' ? V::num($a, 'amount', true, 0) : $ex['amount'];
        if ($decision === 'yes' && $amount === null) return [['missing' => ['Agreed recovery amount']], null, false];
        $label = match ($decision) { 'yes' => 'Recover', 'no' => 'Waive', 'alter' => 'Change recovery for' };
        $lines = [['Claim', str_replace('_', ' ', $ex['kind'])]];
        if ($amount !== null && $decision !== 'no') $lines[] = ['Recovery', Fmt::inr((float)$amount, 2)];
        return PurchaseAssistant::card($name, ['exception_id' => (int)$ex['id'], 'decision' => $decision,
            'amount' => $amount, 'note' => V::str($a, 'note', false)], $cid, "$label claim", $lines);
    }

    public static function lorryCard(array $l): array
    {
        return ['id' => $l['id'], 'ref_no' => $l['ref_no'], 'load_no' => $l['load_no'], 'vehicle_no' => $l['vehicle_no'], 'party' => $l['party'], 'status' => $l['status'],
            'documents' => array_map(fn($d) => ['id' => $d['id'], 'type' => $d['doc_type'], 'status' => $d['status']], $l['documents']),
            'checks' => $l['checks'], 'exceptions' => array_values(array_filter($l['exceptions'], fn($e) => $e['status'] === 'open')),
            'origin_kg' => $l['origin_net_kg'], 'theni_kg' => $l['theni_net_kg'], 'short_kg' => $l['shortage_kg'],
            'can_post' => $l['can_post'] ?? false]
            + array_intersect_key($l, ['bill_amount' => true]);
    }

    public static function stepLabel(string $tool, array $a): string
    {
        return match ($tool) {
            'find_records' => 'Searched ERP records',
            'read_data' => 'Read ' . str_replace('_', ' ', (string)($a['dataset'] ?? 'data')),
            'draft_purchase_order' => 'Drafted a purchase deal',
            'draft_vendor' => 'Checked supplier master details',
            'draft_purchase_revision' => 'Reviewed a purchase change',
            'draft_lorry_arrival' => 'Checked lorry arrival details',
            'purchase_step' => 'Checked rules for this purchase step',
            'draft_purchase_payment' => 'Reviewed supplier payment details',
            'draft_purchase_plan' => 'Prepared material plan',
            'draft_arrival_quality' => 'Prepared arrival quality review',
            'draft_supplier_claim_email' => 'Prepared supplier claim email',
            'draft_purchase_rule' => 'Prepared purchase rule',
            'draft_evidence_waiver' => 'Reviewed missing evidence',
            'draft_attach_lorry_documents' => 'Prepared to link lorry documents',
            'find_lorry' => 'Opened lorry ' . ($a['vehicle_no'] ?? ''),
            'post_lorry' => 'Prepared posting',
            'decide_exception' => 'Prepared your decision',
            'start_milling' => 'Prepared milling batch',
            default => $tool,
        };
    }

    /** Who may confirm each card: the same roles as the screen that does the same thing (owner and super_admin always). */
    private const ACTION_ROLES = [
        'create_vendor' => ['manager', 'accountant'],
        'record_lorry_arrival' => ['manager', 'accountant', 'mill', 'store'],
        'create_purchase_order' => ['manager', 'accountant'],
        'revise_purchase_order' => ['manager', 'accountant'],
        ...PurchaseAssistant::ACTIONS,
        'start_milling' => ['manager', 'mill'],
    ];
    /** Fields a card's edit may never change: they say which record the card is about. */
    private const LOCKED = ['load_id', 'exception_id', 'po_id', 'id'];

    private static function allowed(string $action): bool
    {
        return isset(self::ACTION_ROLES[$action]) && Auth::is(...self::ACTION_ROLES[$action]);
    }

    public static function mint(string $action, array $payload, ?int $cid, string $risk = 'normal'): string
    {
        if (!self::allowed($action)) throw new HttpError('Your role cannot do this. Ask the owner or the accountant.', 403);
        $token = bin2hex(random_bytes(16));
        DB::insert('ai_confirm_tokens', ['token' => $token, 'user_id' => Auth::id(), 'conversation_id' => $cid, 'action' => $action,
            'payload' => $payload, 'risk' => $risk, 'expires_at' => date('c', time() + 2 * 3600)], false);
        return $token;
    }

    /** The owner pressed the card's button. The token must be theirs, unused, unexpired. Edited fields are re-validated by the domain code. */
    public static function execute(string $token, array $edits = []): array
    {
        $t = DB::one('SELECT * FROM ai_confirm_tokens WHERE token = ?', [$token]) ?? throw new HttpError('This card has expired. Ask again.', 410);
        if (isset(PurchaseConversation::PHRASES[$t['action']])) {
            return self::executePurchase($token, $t, ($edits['decline'] ?? false) === true);
        }
        if ((int)$t['user_id'] !== Auth::id()) throw new HttpError('This card belongs to another user', 403);
        if ($t['used_at']) throw new HttpError('Already done', 409);
        if (strtotime($t['expires_at']) < time()) throw new HttpError('This card has expired. Ask again.', 410);
        if (!self::allowed((string)$t['action'])) throw new HttpError('Your role cannot do this. Ask the owner or the accountant.', 403);
        $payload = json_decode($t['payload'], true);
        $payload = array_merge($payload, array_diff_key($edits, array_flip(self::LOCKED)));
        $claimed = DB::exec('UPDATE ai_confirm_tokens SET used_at = now() WHERE token = ? AND used_at IS NULL', [$token]);
        if (!$claimed) throw new HttpError('Already done', 409);
        try {
            $result = match ($t['action']) {
                'start_milling' => (function () use ($payload) {
                    $b = Stock::startMilling($payload, 'agent');
                    return ['text' => "Batch {$b['batch_no']} started - " . number_format((float)$b['input_kg']) . ' kg issued. Expected output in 2-3 days.'];
                })(),
                default => throw new HttpError('Unknown action', 400),
            };
        } catch (\Throwable $e) {
            if (!$e instanceof \PDOException || !DB::pdo()->inTransaction()) {
                DB::exec('UPDATE ai_confirm_tokens SET used_at = NULL WHERE token = ?', [$token]);
            }
            if ($e instanceof \PDOException && ($msg = DB::friendly($e))) throw new HttpError($msg, 422);
            throw $e;
        }
        DB::exec('UPDATE ai_confirm_tokens SET result = ? WHERE token = ?', [json_encode($result, JSON_UNESCAPED_UNICODE), $token]);
        if ($t['conversation_id']) {
            DB::insert('ai_messages', ['conversation_id' => $t['conversation_id'], 'role' => 'assistant', 'content' => $result['text'],
                'cards' => isset($result['card']) ? [$result['card']] : null]);
        }
        Audit::log('agent_execute', $t['action'], null, null, $payload, 'agent');
        return $result;
    }

    private static function executePurchase(string $token, array $first, bool $decline): array
    {
        if ((int)$first['user_id'] !== Auth::id()) throw new HttpError('This card belongs to another user', 403);
        if (!self::allowed($first['action'])) throw new HttpError('Your role cannot do this. Ask the owner or the accountant.', 403);
        try {
            return DB::tx(function () use ($token, $first, $decline) {
                $cid = (int)$first['conversation_id'];
                PurchaseConversation::lock($cid);
                $t = DB::one('SELECT *, expires_at <= clock_timestamp() AS expired FROM ai_confirm_tokens WHERE token = ? FOR UPDATE', [$token]);
                if (!$t || $t['expired']) throw new HttpError('This card has expired. Ask again.', 410);
                if ($t['used_at']) {
                    $result = json_decode($t['result'] ?? 'null', true);
                    if ($result && (bool)($result['declined'] ?? false) === $decline) return $result;
                    throw new HttpError('This card has already been decided.', 409);
                }
                $state = PurchaseConversation::state($cid);
                $tool = array_search($t['action'], PurchaseConversation::ACTIONS, true);
                if (($state['active'] ?? null) !== $tool || ($state[$tool]['token'] ?? null) !== $token) {
                    throw new HttpError('Review the latest draft before confirming.', 409);
                }
                $payload = json_decode($t['payload'], true, flags: JSON_THROW_ON_ERROR);
                if ($decline) $result = ['text' => 'Declined. You can ask to change the draft.', 'declined' => true];
                elseif (isset(PurchaseAssistant::ACTIONS[$t['action']])) $result = PurchaseAssistant::execute($t['action'], $payload);
                else $result = PurchaseConversation::apply($t['action'], $payload);
                PurchaseConversation::resolved($cid, $state, $tool, $result, $decline);
                if (!$decline && $tool === 'draft_vendor' && (PurchaseConversation::state($cid)['active'] ?? null) === 'draft_purchase_order') {
                    [, $next] = self::runTool('draft_purchase_order', [], $cid);
                    $result['card'] = $next;
                    $result['resume_purchase'] = true;
                }
                if (!$decline) {
                    $destination = self::purchaseDestination($t['action'], $payload, $result);
                    if ($destination !== null) $result['destination'] = $destination;
                    $result = PurchaseConversation::advanceArrivalQuestions($cid, $t['action'], $payload, $result);
                }
                $result['workflow_card'] = PurchaseConversation::currentCard($cid);
                DB::exec('UPDATE ai_confirm_tokens SET used_at = now(), result = ? WHERE token = ?',
                    [json_encode($result, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), $token]);
                $masker = new Masker($cid);
                DB::insert('ai_messages', ['conversation_id' => $cid, 'role' => 'assistant', 'content' => $result['text'],
                    'masked_content' => $masker->mask($result['text']), 'cards' => isset($result['card']) ? [$result['card']] : null]);
                Audit::log($decline ? 'agent_decline' : 'agent_execute', $t['action'], null, null, null, 'agent');
                return $result;
            });
        } catch (\PDOException $e) {
            if ($message = DB::friendly($e)) throw new HttpError($message, 422);
            throw $e;
        }
    }

    private static function purchaseDestination(string $action, array $payload, array $result): ?string
    {
        return match ($action) {
            'create_vendor' => '/purchase/suppliers/' . $result['vendor_id'],
            'create_purchase_order', 'revise_purchase_order' => '/purchase/deals/' . $result['po']['id'],
            'record_lorry_arrival' => isset($result['card']['load']['id'])
                ? '/purchase/lorries/' . $result['card']['load']['id'] : null,
            'save_purchase_plan', 'review_arrival_quality', 'waive_load_evidence', 'assign_load_documents', 'post_lorry'
                => '/purchase/lorries/' . $payload['load_id'],
            'record_purchase_payment' => '/vouchers/' . $result['voucher_id'],
            'create_purchase_rule' => '/settings/purchase-rules',
            'send_supplier_claim', 'decide_exception' => '/needs-you?claim=' . ($payload['claim_id'] ?? $payload['exception_id']),
            default => null,
        };
    }

    private static function history(int $cid, int $after): array
    {
        $rows = DB::all('SELECT role, masked_content, cards FROM ai_messages WHERE conversation_id = ? AND id > ? AND role IN (\'user\',\'assistant\') ORDER BY id DESC LIMIT ' . self::HISTORY_TURNS, [$cid, $after]);
        $out = [];
        foreach (array_reverse($rows) as $r) {
            $txt = (string)($r['masked_content'] ?? '');
            if ($txt === '' && $r['cards']) $txt = '[showed ' . implode(', ', array_column(json_decode($r['cards'], true) ?: [], 'type')) . ' card]';
            if ($txt === '') continue;
            $out[] = ['role' => $r['role'], 'parts' => [['text' => $txt]]];
        }
        while ($out && $out[0]['role'] !== 'user') array_shift($out);
        return $out;
    }

    /** Folds older turns into a pinned summary when the chat grows past ~70 % of the window (or the soft budget). */
    public static function compactIfNeeded(array $conv, array &$steps, bool $force = false): void
    {
        $cid = (int)$conv['id'];
        $rows = DB::all('SELECT id, role, masked_content FROM ai_messages WHERE conversation_id = ? AND id > ? ORDER BY id', [$cid, (int)($conv['compacted_upto'] ?? 0)]);
        $tokens = (int)(array_sum(array_map(fn($r) => strlen((string)$r['masked_content']), $rows)) / 4);
        $window = (int)DB::value('SELECT m.context_tokens FROM ai_routes r JOIN ai_models m ON m.id = r.model_ids[1] WHERE r.task = \'agent_chat\'') ?: 32000;
        $limit = min((int)($window * self::COMPACT_AT), self::SOFT_BUDGET_TOKENS);
        if (!$force && ($tokens < $limit || count($rows) < 8)) return;
        $keep = 4;
        $old = array_slice($rows, 0, max(0, count($rows) - $keep));
        if (!$old) return;
        $transcript = implode("\n", array_map(fn($r) => strtoupper($r['role']) . ': ' . $r['masked_content'], $old));
        $prompt = "Summarise this chat for later turns. Keep verbatim: Ref numbers, lorry numbers, amounts, decisions taken, anything still waiting for the owner. Max 12 lines.\n\n"
            . ($conv['pinned_memory'] ? "Earlier summary:\n{$conv['pinned_memory']}\n\n" : '') . $transcript;
        $res = ModelRouter::call('compact', ['system' => [['text' => 'You write short factual summaries.', 'cache' => true]], 'messages' => [['role' => 'user', 'parts' => [['text' => $prompt]]]]], [], $cid, Auth::id());
        $last = end($old)['id'];
        DB::exec('UPDATE ai_conversations SET pinned_memory = ?, compacted_upto = ? WHERE id = ?', [trim($res['text']), $last, $cid]);
        $steps[] = ['kind' => 'compact', 'label' => 'Compacted ' . count($old) . ' older messages'];
    }
}
