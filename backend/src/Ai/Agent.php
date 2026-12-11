<?php
declare(strict_types=1);

namespace App\Ai;

use App\Core\Audit;
use App\Core\Auth;
use App\Core\DB;
use App\Core\Fmt;
use App\Core\HttpError;
use App\Core\V;
use App\Domain\Ledgers;
use App\Domain\Loads;
use App\Domain\Purchase;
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
- To show data, call read_data. To create or change anything, call the matching action tool; it only prepares a
  card that the owner confirms. Never say something is saved.
- Ask only for what is missing. If a tool result already answers the question, reply in one or two sentences.
TXT;

    public static function liveInstruction(string $approvalMode): string
    {
        return self::SYSTEM . "\n\nLive voice: Speak briefly and say numbers clearly. Match the user's language and script in Tamil, English or Tanglish."
            . " Party and broker names may be provided in full and should be spoken as given. Never read privacy codes or private identifiers aloud."
            . " When a purchase draft reports a new party and the user asks to add it, use draft_vendor. Collect the business name and town, ask whether it is GST registered and collect GSTIN if registered. Ask for PAN, phone and email if available; accept an explicit skip for optional details. Never guess a missing value."
            . " A lorry arriving or goods being received is an arrival against an existing purchase, never a new purchase or a request to post. Ask for the purchase Ref or vendor if missing. If given a vendor, use draft_lorry_arrival to look up matching open Refs and ask which Ref if ambiguous. Ask for the proforma invoice number, vehicle registration and actual received weight if missing. Preserve details already given and convert tonnes to kg. Prepare the arrival and read back the Ref, proforma, lorry and received weight before asking for confirmation. After saving, ask for receipt documents for cross-checking."
            . " For a complete draft with a voice_confirmation, summarize the proposed record, then ask the user to say that exact phrase as a separate reply. The app handles this reply; never issue a tool call in response to the confirmation phrase itself. Wait for the ERP confirmation result before saying anything was saved. After the ERP confirms the vendor was saved, announce it and prepare the intended purchase again using the new ledger name and the already collected deal details."
            . " In $approvalMode approval mode, all other actions still require screen confirmation. Ask for missing details before requesting approval, including the price unit.";
    }

    public static function liveTools(): array
    {
        return [...self::tools(), ['name' => 'draft_lorry_arrival',
            'description' => 'Find open purchase references by vendor or prepare an actual lorry arrival against a selected Ref for approval.',
            'schema' => ['type' => 'object', 'properties' => [
                'vendor' => ['type' => 'string'], 'ref_no' => ['type' => 'integer'],
                'vehicle_no' => ['type' => 'string'], 'proforma_no' => ['type' => 'string'],
                'theni_net_kg' => ['type' => 'number']]]],
            ['name' => 'draft_vendor',
            'description' => 'Prepare a new supplier ledger for explicit approval. Collect business name, town, GST registration and GSTIN when registered. Ask for optional PAN, phone and email.',
            'schema' => ['type' => 'object', 'properties' => [
                'name' => ['type' => 'string'], 'place' => ['type' => 'string'],
                'gst_status' => ['type' => 'string', 'enum' => ['registered', 'unregistered']],
                'gstin' => ['type' => 'string'], 'pan' => ['type' => 'string'],
                'phone' => ['type' => 'string'], 'email' => ['type' => 'string']],
                'required' => ['name', 'place', 'gst_status']]]];
    }

    public static function tools(): array
    {
        // Deterministic order and wording: part of the cached prefix.
        return [
            ['name' => 'decide_exception', 'description' => 'Prepare the owner\'s decision on a mismatch (shortage, rate difference, GPS photo, quality): yes = accept as billed, no = reject, alter = new amount.',
             'schema' => ['type' => 'object', 'properties' => [
                 'exception_id' => ['type' => 'integer'], 'decision' => ['type' => 'string', 'enum' => ['yes', 'no', 'alter']],
                 'amount' => ['type' => 'number', 'description' => 'New amount for alter, in rupees'], 'note' => ['type' => 'string']],
                 'required' => ['exception_id', 'decision']]],
            ['name' => 'draft_purchase_order', 'description' => 'Turn a broker call, voice note or message into a draft purchase deal for the owner to check. Pass the user\'s words in text; add any fields you are sure of.',
             'schema' => ['type' => 'object', 'properties' => [
                 'text' => ['type' => 'string'], 'party' => ['type' => 'string'], 'commodity' => ['type' => 'string'], 'grade' => ['type' => 'string'],
                 'qty_kg' => ['type' => 'number'], 'rate_input' => ['type' => 'number'], 'rate_unit' => ['type' => 'string', 'enum' => ['kg', 'qtl', 'mt']],
                 'payment_terms' => ['type' => 'string', 'enum' => ['advance', 'against_lr', 'cad', 'credit']],
                 'delivery_place' => ['type' => 'string', 'enum' => ['theni', 'spot']], 'cd_percent' => ['type' => 'number'], 'broker' => ['type' => 'string']],
                 'required' => ['text']]],
            ['name' => 'find_lorry', 'description' => 'Open a lorry by its number: documents read, cross-check results and what needs the owner.',
             'schema' => ['type' => 'object', 'properties' => ['vehicle_no' => ['type' => 'string']], 'required' => ['vehicle_no']]],
            ['name' => 'post_lorry', 'description' => 'Prepare posting an accepted lorry into the books (purchase voucher, stock in, TDS, freight once).',
             'schema' => ['type' => 'object', 'properties' => ['load_id' => ['type' => 'integer']], 'required' => ['load_id']]],
            ['name' => 'read_data', 'description' => 'Read business data. Datasets: needs_you (everything waiting for the owner), open_deals, deal (filters.ref_no), stock, party_balances (filters.name), lorries_recent, unit_cost, buyer_dues (filters.name), sales_recent, bank_open (bank statement lines not yet in the books), books_summary (this year purchases, sales, profit with closing stock, TDS 194Q), monthly_review (buying, selling, rates and margins for filters.month in YYYY-MM format).',
             'schema' => ['type' => 'object', 'properties' => [
                 'dataset' => ['type' => 'string', 'enum' => ['bank_open', 'books_summary', 'buyer_dues', 'deal', 'lorries_recent', 'monthly_review', 'needs_you', 'open_deals', 'party_balances', 'sales_recent', 'stock', 'unit_cost']],
                 'filters' => ['type' => 'object', 'properties' => ['ref_no' => ['type' => 'integer'], 'name' => ['type' => 'string'], 'month' => ['type' => 'string']]]],
                 'required' => ['dataset']]],
            ['name' => 'start_milling', 'description' => 'Prepare starting a milling batch from raw stock.',
             'schema' => ['type' => 'object', 'properties' => ['input_kg' => ['type' => 'number'], 'item' => ['type' => 'string']], 'required' => ['input_kg']]],
        ];
    }

    public static function message(?int $conversationId, string $text, array $attachmentIds = [], ?string $screen = null): array
    {
        $uid = Auth::id();
        $conv = $conversationId ? DB::one('SELECT * FROM ai_conversations WHERE id = ? AND user_id = ?', [$conversationId, $uid]) : null;
        if (!$conv) {
            $cid = DB::insert('ai_conversations', ['user_id' => $uid, 'title' => mb_substr(trim($text) ?: 'New chat', 0, 60)]);
            $conv = DB::one('SELECT * FROM ai_conversations WHERE id = ?', [$cid]);
        }
        $cid = (int)$conv['id'];
        $masker = new Masker($cid);
        $masked = $masker->mask($text);
        DB::insert('ai_messages', ['conversation_id' => $cid, 'role' => 'user', 'content' => $text, 'masked_content' => $masked,
            'attachments' => DB::arr($attachmentIds)]);

        $steps = [];
        $cards = [];
        self::compactIfNeeded($conv, $steps);
        $history = self::history($cid, (int)($conv['compacted_upto'] ?? 0));
        $system = [
            ['text' => self::SYSTEM, 'cache' => true],
            ['text' => 'Today: ' . date('l, j M Y, g:i A') . '. User role: ' . Auth::user()['role'] . ($screen ? ". Screen open: $screen" : '') . '.'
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
            foreach ($res['tool_calls'] as $call) {
                $args = $masker->unmaskDeep($call['args'] ?? []);
                try {
                    [$result, $card, $isAction] = self::runTool($call['name'], $args, $cid);
                } catch (HttpError $e) {
                    [$result, $card, $isAction] = [['error' => $e->getMessage()], ['type' => 'notice', 'tone' => 'warn', 'text' => $e->getMessage()], false];
                }
                $steps[] = ['kind' => 'tool', 'label' => self::stepLabel($call['name'], $args)];
                if ($card) $cards[] = $card;
                if ($isAction) $stop = true;
                $results[] = ['tool_result' => ['id' => $call['id'], 'name' => $call['name'],
                    'content' => json_encode($masker->maskDeep($result), JSON_UNESCAPED_UNICODE)]];
            }
            $messages[] = ['role' => 'user', 'parts' => $results];
            if ($stop || $hop === self::MAX_HOPS - 1) {
                // An action card waits for the owner; or we ran out of hops: one short closing line.
                $reply = $res['text'] ?: ($stop ? 'Check the details and confirm.' : '');
                break;
            }
        }

        $shown = $masker->unmask($reply);
        if ($shown === '' && !$cards) $shown = 'Done.';
        $mid = DB::insert('ai_messages', ['conversation_id' => $cid, 'role' => 'assistant', 'content' => $shown, 'masked_content' => $reply,
            'cards' => $cards ?: null, 'steps' => $steps ?: null]);
        $tokens = (int)(strlen(json_encode($messages)) / 4);
        DB::exec('UPDATE ai_conversations SET updated_at = now(), tokens_in_context = ? WHERE id = ?', [$tokens, $cid]);
        return ['conversation_id' => $cid, 'message' => ['id' => $mid, 'role' => 'assistant', 'content' => $shown, 'cards' => $cards, 'steps' => $steps],
                'model' => $model, 'charge_inr' => round($charge, 4), 'context' => ['tokens' => $tokens, 'window' => $model['context_tokens'] ?? 0],
                'wallet' => Wallet::state()];
    }

    /** @return array{0: array, 1: ?array, 2: bool} result for the model, card for the user, is-action */
    public static function runTool(string $name, array $a, int $cid): array
    {
        $action = match ($name) {
            'draft_purchase_order' => 'create_purchase_order',
            'draft_vendor' => 'create_vendor',
            'draft_lorry_arrival' => 'record_lorry_arrival',
            default => $name,
        };
        if (isset(self::ACTION_ROLES[$action]) && !self::allowed($action)) {
            throw new HttpError('Your role cannot do this. Ask the owner or the accountant.', 403);
        }
        switch ($name) {
            case 'read_data':
                $data = DataSets::read((string)($a['dataset'] ?? ''), (array)($a['filters'] ?? []));
                return [$data['result'], $data['card'], false];

            case 'draft_purchase_order':
                $draft = Drafts::purchase($a, $cid);
                $token = self::mint('create_purchase_order', $draft['fields'], $cid);
                $card = ['type' => 'po_form', 'token' => $token, 'fields' => $draft['fields'], 'labels' => $draft['labels'], 'missing' => $draft['missing'],
                         'source' => $draft['source'], 'options' => $draft['options']];
                return [['draft' => $draft['labels'], 'missing' => $draft['missing'],
                    'new_party' => $draft['fields']['new_party'] ?? null], $card, true];

            case 'draft_lorry_arrival':
                $ref = V::int($a, 'ref_no', false);
                if ($ref === null) {
                    $vendor = V::str($a, 'vendor', true, 120);
                    $deals = DB::all("SELECT p.ref_no, l.name AS party, i.name AS item
                        FROM purchase_orders p JOIN ledgers l ON l.id = p.party_ledger_id
                        JOIN stock_items i ON i.id = p.item_id
                        WHERE p.status = 'open' AND strpos(lower(l.name), lower(?)) > 0
                        ORDER BY p.order_date, p.ref_no LIMIT 20", [$vendor]);
                    return [['matching_deals' => $deals, 'missing' => ['Purchase Ref']], null, false];
                }
                $deal = DB::one("SELECT p.id, l.name AS party FROM purchase_orders p
                    JOIN ledgers l ON l.id = p.party_ledger_id WHERE p.ref_no = ? AND p.status = 'open'", [$ref])
                    ?? throw new HttpError('Choose an open purchase Ref for this arrival.', 404);
                $vehicle = V::vehicle(V::str($a, 'vehicle_no', true));
                $proforma = V::str($a, 'proforma_no', true, 120);
                $weight = round(V::num($a, 'theni_net_kg', true, 0.001), 3);
                $token = self::mint('record_lorry_arrival', ['po_id' => (int)$deal['id'], 'vehicle_no' => $vehicle,
                    'proforma_no' => $proforma, 'theni_net_kg' => $weight], $cid);
                $lines = [['Purchase Ref', (string)$ref], ['Vendor', $deal['party']], ['Proforma', $proforma],
                    ['Lorry', $vehicle], ['Received', "$weight kg"]];
                return [['prepared' => true, 'arrival' => $lines], ['type' => 'confirm', 'token' => $token,
                    'title' => 'Record lorry arrival', 'lines' => $lines, 'button' => 'Record arrival'], true];

            case 'draft_vendor':
                $vendor = self::vendorFields($a);
                self::checkVendorDuplicate($vendor);
                $token = self::mint('create_vendor', $vendor, $cid);
                $lines = [['Ledger', $vendor['name']], ['Group', $vendor['group']],
                    ['GST registration', $a['gst_status'] === 'registered' ? 'Registered' : 'Unregistered']];
                foreach (['gstin' => 'GSTIN', 'pan' => 'PAN', 'phone' => 'Phone', 'email' => 'Email'] as $key => $label) {
                    if ($vendor[$key] !== null) $lines[] = [$label, $vendor[$key]];
                }
                return [['prepared' => true, 'vendor' => $vendor['name']], ['type' => 'confirm', 'token' => $token,
                    'title' => 'Create vendor', 'lines' => $lines, 'button' => 'Create vendor'], true];

            case 'find_lorry':
                $v = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', (string)($a['vehicle_no'] ?? '')));
                $id = DB::value('SELECT id FROM loads WHERE vehicle_no = ? ORDER BY id DESC LIMIT 1', [$v]);
                if (!$id) return [['found' => false, 'vehicle_no' => $v], ['type' => 'notice', 'text' => "No lorry $v on any open deal yet. Forward its documents and I'll match it to the right order."], false];
                $l = Loads::get((int)$id);
                return [['load_id' => $l['id'], 'ref_no' => $l['ref_no'], 'party' => $l['party'], 'status' => $l['status'], 'checks' => array_map(fn($c) => [$c['check_key'], $c['result'], $c['found']], $l['checks']),
                         'open_exceptions' => array_values(array_filter($l['exceptions'], fn($e) => $e['status'] === 'open'))],
                        ['type' => 'lorry', 'load' => self::lorryCard($l)], false];

            case 'post_lorry':
                $l = Loads::get((int)($a['load_id'] ?? 0));
                $token = self::mint('post_lorry', ['load_id' => (int)$l['id']], $cid);
                return [['prepared' => true], ['type' => 'confirm', 'token' => $token, 'title' => "Post lorry {$l['vehicle_no']} - Ref {$l['ref_no']}",
                    'lines' => [['Bill', $l['bill_no']], ['Amount', Fmt::inr((float)$l['bill_amount'], 2)], ['Received at Theni', number_format((float)$l['theni_net_kg']) . ' kg']],
                    'button' => 'Post to books'], true];

            case 'decide_exception':
                $ex = DB::one('SELECT * FROM exceptions WHERE id = ?', [(int)($a['exception_id'] ?? 0)]) ?? throw new HttpError('That item is not open any more', 404);
                $token = self::mint('decide_exception', ['exception_id' => (int)$ex['id'], 'decision' => $a['decision'], 'amount' => $a['amount'] ?? null, 'note' => $a['note'] ?? null], $cid);
                return [['prepared' => true], ['type' => 'confirm', 'token' => $token, 'title' => ucfirst((string)$a['decision']) . ' - ' . str_replace('_', ' ', $ex['kind']),
                    'lines' => array_filter([['Amount', isset($a['amount']) ? Fmt::inr((float)$a['amount'], 2) : ($ex['amount'] ? Fmt::inr((float)$ex['amount'], 2) : null)]], fn($l) => $l[1]),
                    'button' => 'Confirm'], true];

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

    public static function lorryCard(array $l): array
    {
        return ['id' => $l['id'], 'ref_no' => $l['ref_no'], 'load_no' => $l['load_no'], 'vehicle_no' => $l['vehicle_no'], 'party' => $l['party'], 'status' => $l['status'],
            'documents' => array_map(fn($d) => ['id' => $d['id'], 'type' => $d['doc_type'], 'status' => $d['status']], $l['documents']),
            'checks' => $l['checks'], 'exceptions' => array_values(array_filter($l['exceptions'], fn($e) => $e['status'] === 'open')),
            'origin_kg' => $l['origin_net_kg'], 'theni_kg' => $l['theni_net_kg'], 'short_kg' => $l['shortage_kg']]
            + array_intersect_key($l, ['bill_amount' => true]);
    }

    public static function stepLabel(string $tool, array $a): string
    {
        return match ($tool) {
            'read_data' => 'Read ' . str_replace('_', ' ', (string)($a['dataset'] ?? 'data')),
            'draft_purchase_order' => 'Drafted a purchase deal',
            'draft_vendor' => 'Prepared a vendor ledger',
            'draft_lorry_arrival' => 'Checked lorry arrival details',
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
        'post_lorry' => ['manager', 'accountant'],
        'decide_exception' => ['manager', 'accountant'],
        'start_milling' => ['manager', 'mill'],
    ];
    /** Fields a card's edit may never change: they say which record the card is about. */
    private const LOCKED = ['load_id', 'exception_id', 'po_id', 'id'];

    private static function allowed(string $action): bool
    {
        return isset(self::ACTION_ROLES[$action]) && Auth::is(...self::ACTION_ROLES[$action]);
    }

    private static function vendorFields(array $a): array
    {
        $place = V::str($a, 'place', true, 120);
        $party = V::str($a, 'name', true, 120);
        if (str_contains($place, ' - ') || mb_strlen("$place - $party") > 120) {
            throw new HttpError('Enter a town and business name that fit the supplier ledger.', 422);
        }
        $status = V::oneOf($a, 'gst_status', ['registered', 'unregistered']);
        if (!$status) throw new HttpError('Ask if the vendor is registered for GST.', 422);
        $gstin = V::str($a, 'gstin', $status === 'registered', 15);
        $pan = V::str($a, 'pan', false, 10);
        $email = V::str($a, 'email', false, 254);
        if ($gstin && ($status !== 'registered' || !preg_match('/^\d{2}[A-Z]{5}\d{4}[A-Z][1-9A-Z]Z[0-9A-Z]$/iD', $gstin))) {
            throw new HttpError('Check the vendor’s GST registration and 15-character GSTIN.', 422);
        }
        if ($pan && !preg_match('/^[A-Z]{5}\d{4}[A-Z]$/iD', $pan)) throw new HttpError('Check the vendor’s PAN.', 422);
        if ($email && !filter_var($email, FILTER_VALIDATE_EMAIL)) throw new HttpError('Check the vendor’s email address.', 422);
        return ['name' => "$place - $party", 'group' => 'Sundry Creditors',
            'gstin' => $gstin ? strtoupper($gstin) : null, 'pan' => $pan ? strtoupper($pan) : null,
            'phone' => V::str($a, 'phone', false, 20), 'email' => $email];
    }

    private static function checkVendorDuplicate(array $vendor): void
    {
        if (DB::value('SELECT id FROM ledgers WHERE lower(name) = lower(?) OR upper(gstin) = ? LIMIT 1',
            [$vendor['name'], $vendor['gstin']])) {
            throw new HttpError('A ledger with this name or GSTIN already exists. Use the existing ledger.', 409);
        }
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
        if ((int)$t['user_id'] !== Auth::id()) throw new HttpError('This card belongs to another user', 403);
        if ($t['used_at']) throw new HttpError('Already done', 409);
        if (strtotime($t['expires_at']) < time()) throw new HttpError('This card has expired. Ask again.', 410);
        if (!self::allowed((string)$t['action'])) throw new HttpError('Your role cannot do this. Ask the owner or the accountant.', 403);
        $payload = json_decode($t['payload'], true);
        if (!in_array($t['action'], ['create_vendor', 'record_lorry_arrival'], true)) $payload = array_merge($payload, array_diff_key($edits, array_flip(self::LOCKED)));
        $claimed = DB::exec('UPDATE ai_confirm_tokens SET used_at = now() WHERE token = ? AND used_at IS NULL', [$token]);
        if (!$claimed) throw new HttpError('Already done', 409);
        try {
            $result = match ($t['action']) {
                'create_vendor' => DB::tx(function () use ($payload) {
                    DB::value("SELECT pg_advisory_xact_lock(hashtext('agent_create_vendor'))");
                    self::checkVendorDuplicate($payload);
                    $vendor = Ledgers::create($payload, 'agent');
                    return ['text' => "Vendor saved: {$vendor['name']}.", 'vendor_id' => (int)$vendor['id']];
                }),
                'create_purchase_order' => (function () use ($payload) {
                    $missing = Purchase::missing($payload);
                    if ($missing) throw new HttpError('Still missing: ' . implode(', ', $missing), 422);
                    $po = Purchase::create($payload, $payload['source'] ?? 'agent', 'agent');
                    return ['text' => "Saved - Ref {$po['ref_no']}. Your permanent checklist is now attached to this deal.", 'po' => $po,
                            'card' => ['type' => 'checklist', 'title' => "Checklist - Ref {$po['ref_no']} - {$po['party']}", 'items' => $po['checklist'], 'link' => "/purchase/deals/{$po['id']}"]];
                })(),
                'record_lorry_arrival' => (function () use ($payload) {
                    $load = Loads::recordArrival($payload);
                    return ['text' => "Arrival recorded for {$load['vehicle_no']} on Ref {$load['ref_no']}. Upload the lorry documents for cross-checking.",
                        'card' => ['type' => 'lorry', 'load' => self::lorryCard($load)]];
                })(),
                'post_lorry' => (function () use ($payload) {
                    $r = Loads::post((int)$payload['load_id'], 'agent');
                    return ['text' => "Posted. Purchase voucher saved" . ($r['tds'] ? ', TDS ' . Fmt::inr($r['tds']['tds'], 0) . ' journal added' : '') . '.', 'load' => self::lorryCard($r)];
                })(),
                'decide_exception' => (function () use ($payload) {
                    $alter = $payload['decision'] === 'alter' ? ['amount' => $payload['amount']] : null;
                    $e = Loads::decide((int)$payload['exception_id'], (string)$payload['decision'], $alter, $payload['note'] ?? null);
                    return ['text' => 'Saved: ' . $e['status'] . ($e['amount'] ? ' - ' . Fmt::inr((float)$e['amount'], 2) : '') . '.'];
                })(),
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
