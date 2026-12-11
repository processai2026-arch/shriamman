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
    public const ACTIONS = [
        'draft_purchase_order' => 'create_purchase_order',
        'draft_vendor' => 'create_vendor',
        'draft_purchase_revision' => 'revise_purchase_order',
        'draft_lorry_arrival' => 'record_lorry_arrival',
        ...PurchaseAssistant::TO_ACTION,
    ];
    public const PHRASES = [
        'create_purchase_order' => 'confirm purchase order',
        'create_vendor' => 'confirm vendor',
        'revise_purchase_order' => 'confirm purchase change',
        'record_lorry_arrival' => 'confirm arrival',
        ...PurchaseAssistant::PHRASES,
    ];
    private const MARKER = 'purchase-conversation ';
    private const PRIVATE_FIELDS = ['gstin', 'pan', 'phone', 'email', 'address', 'state_name'];
    private const OPTIONAL_VENDOR_FIELDS = ['pan', 'phone', 'email', 'address', 'state_name', 'opening_balance'];
    public const VENDOR_POSTAL_REPLY_MASK = '[Supplier postal details provided.]';
    public const VENDOR_PHONE_REPLY_MASK = '[Supplier phone number provided.]';
    private const PAY = ['advance' => 'Advance', 'against_lr' => 'Against LR', 'cad' => 'Cash against documents', 'credit' => 'Credit'];

    public static function tools(): array
    {
        $enum = fn(string ...$values) => ['type' => 'string', 'enum' => $values];
        $str = ['type' => 'string'];
        $num = ['type' => 'number'];
        $ref = ['type' => 'integer'];
        $trade = ['qty_kg' => $num, 'qty_input' => $num, 'qty_unit' => $enum('kg', 'ton', 'qtl', 'bag', 'box'),
            'rate_input' => $num, 'rate_unit' => $enum('kg', 'qtl', 'mt')];
        $tools = [
            'draft_purchase_order' => ['Collect a new deal or change the quantity or price on its unsaved draft.',
                $trade + ['text' => $str, 'party' => $str, 'commodity' => $str, 'grade' => $str,
                    'delivery_place' => $enum('theni', 'spot'), 'spot_location' => $str, 'order_date' => $str,
                    'delivery_mode' => $enum('break_bulk', 'container', 'direct_godown'),
                    'eta' => $enum('window', 'unknown', 'multiple_lorries'), 'delivery_from' => $str, 'delivery_to' => $str,
                    'delivery_plans' => PurchaseDeliverySchedule::planListSchema(),
                    'payment_terms' => $enum(...array_keys(self::PAY)), 'credit_days' => $ref, 'advance_terms' => $str,
                    'cd_percent' => $num, 'broker' => $str, 'note' => $str]],
            'draft_vendor' => ['Collect a new Sundry Creditor only when the user asks to add one. Ask every missing field and use skip for optional entries.',
                ['name' => $str, 'place' => $str, 'gst_status' => $enum('registered', 'unregistered'),
                    'gstin' => $str, 'pan' => $str, 'phone' => $str, 'email' => $str, 'address' => $str, 'state_name' => $str, 'opening_balance' => $num,
                    'opening_side' => $enum('dr', 'cr')]],
            'draft_purchase_revision' => ['Change quantity or price on an existing purchase, with the purchase Ref and the user’s reason.',
                $trade + ['ref_no' => $ref, 'reason' => $str]],
            'draft_lorry_arrival' => ['Resolve a receipt against an existing order. Use commodity and actual kg first, or the supplied Ref or vendor. Wait for evidence when the user explicitly requests it.',
                ['commodity' => $str, 'grade' => $str, 'vendor' => $str, 'ref_no' => $ref,
                    'theni_net_kg' => $num, 'vehicle_no' => $str, 'proforma_no' => $str,
                    'delivery_place' => $enum('theni', 'spot') + ['description' => 'Terms explicitly stated by the user for this physical lorry. Ask even if the order has default terms.'],
                    'delivery_plan_no' => $ref + ['description' => 'Planned lorry number, or 0 if the user says this arrival is unscheduled.'],
                    'evidence' => $enum('await')]],
        ];
        $out = [];
        foreach ($tools as $name => [$description, $properties]) {
            $out[] = ['name' => $name, 'description' => $description . ' Send only terms the user stated. For optional fields they explicitly skip, send skip as comma-separated field names.',
                'schema' => ['type' => 'object', 'properties' => $properties + ['skip' => $str, 'start_new' => $enum('yes')]]];
        }
        return $out;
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

    public static function currentCard(int $cid): ?array
    {
        $state = self::state($cid);
        $draft = $state[$state['active'] ?? ''] ?? [];
        if (isset($draft['card'])) return $draft['card'];
        // Older conversations already have a question or approval stored in their history.
        if (!$draft) return $state['arrival_question']['card'] ?? null;
        $rows = DB::all("SELECT cards FROM ai_messages WHERE conversation_id = ? AND role = 'assistant'
            AND cards IS NOT NULL ORDER BY id DESC LIMIT 25", [$cid]);
        foreach ($rows as $row) {
            foreach (json_decode($row['cards'], true) ?? [] as $card) {
                if (isset($draft['token']) && ($card['token'] ?? null) === $draft['token']) return $card;
                if (isset($draft['question']) && ($card['type'] ?? null) === 'purchase_question'
                    && ($card['field'] ?? null) === $draft['question']) return $card;
            }
        }
        return $state['arrival_question']['card'] ?? null;
    }

    public static function hint(int $cid): string
    {
        $state = self::state($cid);
        $name = $state['active'] ?? null;
        $draft = $state[$name] ?? [];
        $hint = $name ? 'Pending purchase workflow tool: ' . $name . '. Pending question: ' . ($draft['question'] ?? 'review approval') . '.' : '';
        $follow = $state['arrival_question'] ?? null;
        if ($follow) $hint .= " Continue the arrival for lorry ID {$follow['load_id']}. " . ($follow['step'] === 'quality'
            ? 'Ask about a quality dispute, then use draft_arrival_quality with its reason, source and estimate.'
            : 'Ask for the production or storage plan and its date, then use draft_purchase_plan.');
        return $hint;
    }

    /** Carry the next arrival decision into the result of both clicked and spoken approval. */
    public static function advanceArrivalQuestions(int $cid, string $action, array $payload, array $result): array
    {
        $state = self::state($cid);
        $load = $result['card']['load'] ?? null;
        $id = (int)($payload['load_id'] ?? $load['id'] ?? 0);
        if (!$id) return $result;
        if ($action === 'save_purchase_plan') {
            if (($state['arrival_question']['load_id'] ?? null) === $id) {
                unset($state['arrival_question']);
                self::save($cid, $state);
            }
            return $result;
        }
        if ($action === 'record_lorry_arrival' && $load && !in_array($load['status'], ['posted', 'rejected'], true)) {
            $review = DB::one('SELECT id, quality_checked_at FROM loads WHERE id = ?', [$id]);
            $step = Auth::seesMoney() && !\App\Domain\LoadEvidence::qualityRecorded($review) ? 'quality' : 'planning';
        } elseif ($action === 'review_arrival_quality') {
            $step = 'planning';
        } else {
            return $result;
        }
        if ($step === 'planning' && \App\Domain\PurchaseChecklist::plan($id)) {
            unset($state['arrival_question']);
            self::save($cid, $state);
            return $result;
        }
        $card = $step === 'quality' ? self::question('Quality', 'Was there a quality dispute with this lorry?', ['No dispute'])['card']
            : self::question('Material plan', 'Will this material go into production or stay in inventory?', ['Production', 'Storage'])['card'];
        $card['reply_label'] = $card['field'];
        $card['workflow'] = $step === 'quality' ? 'Arrival quality' : 'Material plan';
        $card['step_id'] = bin2hex(random_bytes(12));
        $state['arrival_question'] = ['load_id' => $id, 'step' => $step, 'card' => $card];
        self::save($cid, $state);
        if ($action === 'record_lorry_arrival') {
            $result['text'] = "Arrival recorded for {$load['vehicle_no']} on Ref {$load['ref_no']}. Upload the receipt documents for cross-checking.";
        }
        $result['text'] .= ' ' . $card['text'];
        $result['follow_up'] = ['load_id' => $id, 'stage' => $step === 'quality' ? 'evidence' : 'planning', 'card' => $card];
        $result['card'] ??= $card;
        return $result;
    }

    public static function planningQuestion(int $cid, array $fields): ?array
    {
        $state = self::state($cid);
        $arrival = $state['arrival_question'] ?? [];
        if (($arrival['load_id'] ?? null) !== (int)($fields['load_id'] ?? 0)) return null;
        if ($arrival['step'] === 'quality') return self::question('Quality', 'Review the arrival quality first. Was there a dispute?', ['No dispute']);
        if (!empty($fields['planned_on'])) return null;
        $disposition = V::oneOf($fields, 'disposition', ['production','storage']);
        if (!$disposition) return self::question('Material plan', 'Will this material go into production or stay in inventory?', ['Production', 'Storage']);
        $question = self::question('Plan date', $disposition === 'production' ? 'When should this load go into production?'
            : 'When should we review this load in storage?', ['Date undecided']);
        $question['card']['workflow'] = 'Material plan';
        $question['card']['step_id'] = bin2hex(random_bytes(12));
        $state['arrival_question']['disposition'] = $disposition;
        $state['arrival_question']['card'] = $question['card'];
        self::save($cid, $state);
        return $question;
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
            if ($name === 'draft_vendor') {
                foreach (self::PRIVATE_FIELDS as $key) {
                    if (!isset($provided[$key])) continue;
                    if ($key === 'phone' && ($heard = self::phoneNumber($words)) !== null && self::phoneNumber((string)$provided[$key]) === $heard) {
                        continue;
                    }
                    $normalize = fn(string $s) => preg_replace('/[\s-]+/u', '', mb_strtolower($s));
                    if (!str_contains($normalize($words), $normalize((string)$provided[$key]))) unset($provided[$key]);
                }
            }
            $phoneDecision = null;
            if ($name === 'draft_vendor' && ($state['active'] ?? null) === $name && ($draft['question'] ?? null) === 'phone') {
                $pending = $draft['phone_review'] ?? null;
                $phoneDecision = $pending ? self::phoneDecision($words) : null;
                if ($phoneDecision !== null) {
                    // Apply exactly the number on the card. Model arguments cannot supply a replacement on Yes.
                    unset($draft['phone_review'], $provided['phone']);
                    if ($phoneDecision === 'yes') $provided['phone'] = $pending;
                } elseif (($a['spoken_phone'] ?? false) === true && ($phone = self::phoneNumber($words)) !== null) {
                    $draft['phone_review'] = $phone;
                    unset($provided['phone']);
                } elseif (isset($provided['phone'])) {
                    unset($draft['phone_review']);
                }
            }
            if ($name === 'draft_purchase_order' && !empty($a['text'])) {
                $provided += self::purchaseText($words ?: (string)$a['text']);
            }
            if ($name === 'draft_purchase_order' && $source === 'voice') {
                $provided = self::spokenPurchaseTerms($provided, $words, $draft['question'] ?? null);
            }
            if (isset($provided['qty_input'])) unset($fields['qty_kg']);
            if (isset($provided['qty_kg'])) unset($fields['qty_input'], $fields['qty_unit']);
            if ($name === 'draft_lorry_arrival') {
                if (isset($provided['ref_no']) && !isset($provided['vendor'])) unset($fields['vendor']);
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
                if ((!isset($provided['vehicle_no']) && !isset($fields['vehicle_no']))
                    || ($provided['delivery_place'] ?? null) !== self::statedArrivalDelivery($words)) {
                    unset($provided['delivery_place']);
                }
            }
            if (isset($provided['rate_input']) && (float)($fields['rate_input'] ?? -1) !== (float)$provided['rate_input']
                && !isset($provided['rate_unit'])) unset($fields['rate_unit']);
            if (isset($provided['commodity']) && strcasecmp((string)($fields['commodity'] ?? ''), (string)$provided['commodity']) !== 0) unset($fields['grade']);
            if (($provided['eta'] ?? null) === 'unknown') unset($fields['delivery_from'], $fields['delivery_to']);
            if (($provided['eta'] ?? null) === 'window' && isset($provided['delivery_from']) && !isset($provided['delivery_to'])) unset($fields['delivery_to']);
            if (isset($provided['delivery_from']) || isset($provided['delivery_to'])) {
                if (($fields['eta'] ?? '') === 'unknown') unset($fields['eta']);
            }
            if ($name === 'draft_purchase_revision' && isset($provided['ref_no'], $fields['ref_no']) && $provided['ref_no'] !== $fields['ref_no']) {
                $fields = [];
            }
            foreach (['vendor', 'commodity', 'grade', 'ref_no'] as $selector) {
                if (isset($provided[$selector]) && (string)$provided[$selector] !== (string)($fields[$selector] ?? '')) {
                    if ($name === 'draft_lorry_arrival' && isset($draft['po_id'])) unset($fields['delivery_place']);
                    unset($draft['po_id'], $draft['mapped']);
                    if (!isset($provided['delivery_plan_no'])) unset($fields['delivery_plan_no']);
                }
            }
            $fields = array_replace($fields, $provided);
            $skip = array_fill_keys($draft['skip'] ?? [], true);
            $optional = self::optionalFields($name);
            $explicitSkips = $phoneDecision === null ? self::explicitSkips((string)($a['skip'] ?? ''), $words, $previous['question'] ?? null, $optional) : [];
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
            try {
                $proposal = match ($name) {
                    'draft_purchase_order' => self::purchase($draft),
                    'draft_vendor' => isset($draft['phone_review']) ? self::phoneQuestion($draft['phone_review']) : self::vendor($draft),
                    'draft_purchase_revision' => self::revision($draft),
                    'draft_lorry_arrival' => self::arrival($draft),
                };
            } catch (HttpError $e) {
                $proposal = self::question($previous['question'] ?? '', $e->getMessage());
            }
            if ($name === 'draft_purchase_order' && isset($draft['supplier'])) {
                $proposal['result']['supplier'] = $draft['supplier'];
            }
            if ($phoneDecision === 'yes') $proposal['result']['draft_field_confirmed'] = 'Phone';
            $action = self::ACTIONS[$name];
            $payload = $proposal['payload'] ?? null;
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
            $card['workflow'] = match ($name) {
                'draft_vendor' => 'Supplier draft',
                'draft_purchase_order' => 'Purchase order draft',
                'draft_purchase_revision' => 'Purchase revision',
                'draft_lorry_arrival' => 'Lorry arrival draft',
            };
            if ($card['type'] === 'purchase_question') {
                $card['draft_lines'] = self::draftLines($name, $draft);
                $card['skipped'] = array_map([self::class, 'replyLabel'], $draft['skip']);
                if ($phoneDecision === 'yes') $card['draft_feedback'] = 'Phone confirmed in this draft.';
                $prior = $previous['card'] ?? [];
                $step = $prior['step_id'] ?? null;
                unset($prior['step_id']);
                $card['step_id'] = $step && $prior === $card ? $step : bin2hex(random_bytes(12));
            }
            // A follow-up or a switch of task supersedes the previous approval, even when it needs more details.
            if (($old = $state['active'] ?? null) && $old !== $name) unset($state[$old]['token']);
            $state['active'] = $name;
            $draft['card'] = $card;
            $state[$name] = $draft;
            self::save($cid, $state);
            $result = $proposal['result'];
            return [$result, $card, $payload !== null];
        });
    }

    private static function spokenPurchaseTerms(array $provided, string $words, ?string $question): array
    {
        $delivery = self::statedArrivalDelivery($words);
        $payment = self::statedPayment($words);
        if ($delivery !== ($provided['delivery_place'] ?? null)) unset($provided['delivery_place']);
        if ($payment !== ($provided['payment_terms'] ?? null)) unset($provided['payment_terms']);
        if ($question === 'delivery_place' && $delivery !== null) $provided['delivery_place'] = $delivery;
        if ($question === 'payment_terms' && $payment !== null) $provided['payment_terms'] = $payment;
        if (isset($provided['rate_unit'])) {
            $rateUnit = self::purchaseText($words, 'rate')['rate_unit'] ?? null;
            if ($rateUnit === null && $question === 'rate_unit') {
                $rateUnit = self::answer('rate_unit', $words, false, 'draft_purchase_order')['rate_unit'] ?? null;
            }
            if ($rateUnit !== $provided['rate_unit']) unset($provided['rate_unit']);
        }

        $spoken = mb_strtolower(trim($words));
        foreach (['spot_location', 'advance_terms', 'broker', 'note'] as $field) {
            $value = mb_strtolower(trim((string)($provided[$field] ?? ''), " \t\r\n.!?"));
            if (in_array($value, ['', 'skip', 'none', 'no', 'n/a'], true) || !str_contains($spoken, $value)) {
                unset($provided[$field]);
            }
        }
        foreach (['credit_days' => 'days?', 'cd_percent' => '%|percent|சதவீதம்'] as $field => $unit) {
            if (!isset($provided[$field])) continue;
            $value = preg_quote((string)$provided[$field], '/');
            if (!preg_match('/(?<![\d.,])' . $value . '\s*(?:' . $unit . ')(?!\w)/iu', $spoken)
                && !($question === $field && (self::answer($field, $words, false, 'draft_purchase_order')[$field] ?? null) == $provided[$field])) {
                unset($provided[$field]);
            }
        }
        if (($provided['eta'] ?? null) === 'unknown' && !preg_match('/\b(?:unknown|not sure|undecided|no date|don.t know)\b|தெரியவில்லை/iu', $words)) {
            unset($provided['eta']);
        }
        return $provided;
    }

    private static function statedPayment(string $words): ?string
    {
        $words = mb_strtolower(trim($words, " \t\r\n.!?"));
        if (preg_match('/\b(?:not|no|without)\s+(?:on\s+)?(?:advance|credit|cad|against\s+lr)\b/u', $words)) return null;
        $matches = [];
        foreach (['credit' => '/\bcredit\b|கிரெடிட்|கடன்/u', 'advance' => '/\badvance\b|அட்வான்ஸ்/u',
            'against_lr' => '/\bagainst\s+(?:the\s+)?l\.?\s*r\.?\b/u',
            'cad' => '/\b(?:cad|cash\s+against\s+documents)\b/u'] as $term => $pattern) {
            if (preg_match($pattern, $words)) $matches[] = $term;
        }
        return count($matches) === 1 ? $matches[0] : null;
    }

    private static function explicitSkips(string $requested, string $words, ?string $question, array $optional): array
    {
        $words = mb_strtolower($words);
        if (preg_match('/(?:skip|omit)\s+(?:all\s+)?(?:the\s+)?optional/u', $words)) return $optional;
        if ($question !== null && in_array($question, $optional, true)
            && (in_array(trim($words, " \t.!?"), ['skip', 'omit', 'none', 'leave blank'], true) || Agent::approvalWords($words) === 'no')) {
            return [$question];
        }
        $named = self::namedSkip($words, $optional);
        if ($named !== null) return [$named];
        if ($requested === '') return [];
        if (!preg_match('/\b(skip|omit|none|no|unavailable|unknown|not available|vendam|venam|illa|illai|leave blank)\b|வேண்டாம்|இல்லை/u', $words)) return [];
        $keys = array_map('trim', explode(',', $requested));
        $labels = ['opening_balance' => 'opening balance', 'state_name' => 'state', 'advance_terms' => 'advance', 'cd_percent' => 'discount|cd',
            'credit_days' => 'credit days', 'spot_location' => 'spot|location'];
        return array_values(array_filter($keys, fn($key) => $key === $question
            || (in_array($key, $optional, true) && preg_match('/\b(?:' . ($labels[$key] ?? $key) . ')\b/u', $words))));
    }

    private static function optionalFields(string $tool): array
    {
        return match ($tool) {
            'draft_vendor' => self::OPTIONAL_VENDOR_FIELDS,
            'draft_purchase_order' => ['broker', 'note', 'spot_location', 'credit_days', 'advance_terms', 'cd_percent'],
            default => [],
        };
    }

    private static function namedSkip(string $words, array $optional): ?string
    {
        $words = trim(mb_strtolower($words), " \t\r\n.!?,");
        $fields = ['pan' => 'pan(?:\s+(?:card|number|no\.?))?|பான்(?:\s+எண்)?',
            'phone' => '(?:phone|mobile)(?:\s+number)?', 'email' => 'e-?mail(?:\s+address)?',
            'address' => '(?:postal\s+)?address', 'state_name' => 'state(?:\s+name)?',
            'opening_balance' => 'opening balance', 'broker' => 'broker', 'note' => 'notes?', 'spot_location' => '(?:spot\s+)?location',
            'credit_days' => 'credit days', 'advance_terms' => 'advance(?:\s+terms)?', 'cd_percent' => 'cash cutting|cash discount|cd'];
        foreach (array_intersect_key($fields, array_flip($optional)) as $key => $label) {
            if (preg_match('/^(?:(?:please\s+)?(?:skip|omit|leave out)\s+(?:the\s+)?(?:' . $label . ')(?:\s+(?:please|for now))?'
                . '|(?:' . $label . ')\s*(?::\s*)?(?:skip|omit|none|skip pannunga|vendam|vendaam|venam|illa|illai|வேண்டாம்|இல்லை))$/u', $words)) return $key;
        }
        return null;
    }

    private static function draftLines(string $name, array $draft): array
    {
        $fields = $draft['fields'];
        $keys = match ($name) {
            'draft_vendor' => ['name', 'place', 'gst_status', 'gstin', 'pan', 'phone', 'email', 'address', 'state_name', 'opening_balance'],
            'draft_lorry_arrival' => ['ref_no', 'vendor', 'commodity', 'grade', 'theni_net_kg', 'vehicle_no', 'proforma_no', 'delivery_place', 'delivery_plan_no'],
            'draft_purchase_order', 'draft_purchase_revision' => ['ref_no', 'party', 'commodity', 'grade', 'qty_kg', 'qty_input', 'qty_unit',
                'rate_input', 'rate_unit', 'delivery_place', 'delivery_from', 'delivery_to', 'payment_terms', 'credit_days', 'broker'],
        };
        $labels = ['name' => 'Supplier name', 'place' => 'Town', 'qty_kg' => 'Quantity (kg)', 'qty_input' => 'Quantity',
            'qty_unit' => 'Quantity unit', 'rate_input' => 'Rate', 'rate_unit' => 'Rate unit'];
        $lines = [];
        foreach ($keys as $key) {
            if (!isset($fields[$key])) continue;
            $value = in_array($key, self::PRIVATE_FIELDS, true) ? 'Entered' : (string)$fields[$key];
            if ($key === 'phone') $value = 'Entered · ending in ' . substr(preg_replace('/\D/', '', $fields[$key]), -4);
            $lines[] = [$labels[$key] ?? self::replyLabel($key), $value];
        }
        return $lines;
    }

    private static function question(string $field, string $prompt, array $choices = [], bool $skip = false, array $extra = []): array
    {
        $card = ['type' => 'purchase_question', 'field' => $field, 'reply_label' => self::replyLabel($field),
            'text' => $prompt, 'choices' => array_values($choices), 'skip' => $skip];
        return ['card' => $card + (isset($extra['lorry_id']) ? ['link' => '/purchase/lorries/' . $extra['lorry_id']] : []), 'result' => ['question' => $prompt, 'choices' => array_values($choices), 'can_skip' => $skip] + $extra];
    }

    private static function replyLabel(string $field): string
    {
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

    private static function weight(float $kg): string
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

    private static function parties(?string $name, bool $broker = false): array
    {
        return Ledgers::findParties($broker ? 'broker' : 'supplier', $name);
    }

    private static function items(?string $commodity, ?string $grade): array
    {
        $rows = DB::all("SELECT id, name, commodity, grade, pack_kg FROM stock_items WHERE kind = 'raw' AND is_active ORDER BY name");
        if (!$commodity && !$grade) return [];
        if ($commodity) {
            $exact = array_values(array_filter($rows, fn($r) => strcasecmp($r['name'], $commodity) === 0));
            if ($exact && (!$grade || strcasecmp($exact[0]['grade'] ?? '', $grade) === 0)) return $exact;
        }
        $said = mb_strtolower(trim(($commodity ?? '') . ' ' . ($grade ?? '')));
        $aliases = ['urad' => 'urad|orid|ulundu|uzhundu|black matpe|black gram|உளுந்து',
            'toor' => 'toor|tur|thuvaram', 'moong' => 'moong|pasi|green gram'];
        $normalized = mb_strtolower(trim($commodity ?? ''));
        foreach ($aliases as $canonical => $pattern) {
            if (preg_match('/(?<!\pL)(?:' . $pattern . ')(?!\pL)/u', $said)) {
                $normalized = $canonical;
                break;
            }
        }
        $grade = preg_match('/\b(faq|sq|nadu)\b/u', $said, $m) ? $m[1] : mb_strtolower($grade ?? '');
        return array_values(array_filter($rows, function ($r) use ($normalized, $grade) {
            return ($normalized === '' || mb_strtolower($r['commodity'] ?? '') === $normalized)
                && ($grade === '' || mb_strtolower($r['grade'] ?? '') === $grade
                    || preg_match('/(?<!\pL)' . preg_quote($grade, '/') . '(?!\pL)/iu', $r['name']));
        }));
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
        if ($party === null || count($parties) !== 1) {
            $prompt = $party === null ? 'Which supplier ledger is this purchase for?' : ($parties
                ? 'Which of these supplier ledgers should I use?' : "I couldn’t find $party in the active supplier master. Check the ledger name and its Sundry Creditors group, or ask to add a supplier.");
            return self::question('party', $prompt, self::choices($parties), false, ['new_party' => $parties ? null : $party]);
        }
        $draft['fields']['party'] = $parties[0]['name'];
        $draft['supplier'] = ['id' => (int)$parties[0]['id'], 'name' => $parties[0]['name']];
        $items = self::items(V::str($f, 'commodity', false, 120), V::str($f, 'grade', false, 120));
        if (count($items) !== 1) return self::question('commodity', $items ? 'Which stock item and grade?' : 'Which raw stock item and grade are you buying?', self::choices($items));
        $item = $items[0];
        $qty = self::quantity($f, $item);
        if ($qty === null) return self::question('quantity', 'What quantity are you buying? Include the unit.');
        $rate = self::number($f, 'rate_input', 0.01, 9999999999.9999, 4);
        $unit = V::oneOf($f, 'rate_unit', ['kg', 'qtl', 'mt']);
        if ($rate === null || !$unit) return self::question($rate === null ? 'rate' : 'rate_unit', $rate === null
            ? 'What is the price and unit? Use per kg, per quintal or per tonne.'
            : 'Is that price per kg, per quintal or per tonne?', $rate === null ? [] : ['kg', 'qtl', 'mt']);
        self::validateRate($rate, $unit);
        $delivery = V::oneOf($f, 'delivery_place', ['theni', 'spot']);
        $mode = V::oneOf($f, 'delivery_mode', ['break_bulk', 'container', 'direct_godown']);
        if (!$delivery) return self::question('delivery_place', 'Is this Theni delivery (supplier pays freight) or spot (we pay freight)?', ['theni', 'spot']);
        $spot = $delivery === 'spot' ? V::str($f, 'spot_location', false, 120) : null;
        if ($delivery === 'spot' && !$spot && !isset($skip['spot_location'])) return self::question('spot_location', 'What is the spot pickup location?', [], true);
        $eta = V::oneOf($f, 'eta', ['window', 'unknown', 'multiple_lorries']);
        $from = V::date($f, 'delivery_from', false);
        $to = V::date($f, 'delivery_to', false);
        $plans = PurchaseDeliverySchedule::validatePlans($f['delivery_plans'] ?? [], $qty);
        if (!$plans && ((!$from && !$to && !in_array($eta, ['unknown', 'multiple_lorries'], true)) || (!$from && $eta === 'window'))) {
            return self::question('eta', 'What date or date window should we expect? You can say “unknown” or “multiple lorries” if there is no single ETA.', ['unknown', 'multiple lorries']);
        }
        if ($from && $to && $from > $to) return self::question('eta', 'Give an ETA end date on or after the start date.');
        $payment = V::oneOf($f, 'payment_terms', array_keys(self::PAY));
        if (!$payment) return self::question('payment_terms', 'What are the payment terms?', array_values(self::PAY));
        $days = $payment === 'credit' ? V::num($f, 'credit_days', false, 0) : null;
        if ($days !== null && ($days !== floor($days) || $days > 36500)) return self::question('credit_days', 'Enter a whole number of credit days.', [], true);
        if ($payment === 'credit' && $days === null && !isset($skip['credit_days'])) return self::question('credit_days', 'How many credit days?', [], true);
        $advance = V::str($f, 'advance_terms', false, 200);
        if (!$advance && !isset($skip['advance_terms'])) {
            return self::question('advance_terms', 'What advance amount or timing was agreed? Say “skip” if there are no further details.', [], true);
        }
        $cd = $payment === 'credit' ? 0.0 : self::number($f, 'cd_percent', 0, 10, 2);
        if ($cd === null && !isset($skip['cd_percent'])) {
            $percent = Rules::num('default_cd_percent', 3);
            return self::question('cd_percent', "Does the supplier agree to $percent% cash cutting for immediate payment? Say no for none or give the agreed rate.", [], true);
        }
        $broker = V::str($f, 'broker', false, 120);
        $brokers = $broker ? self::parties($broker, true) : [];
        if (count($brokers) !== 1 && !isset($skip['broker'])) return self::question('broker', $broker
            ? 'Which active broker ledger should I use? You can skip this.' : 'Who is the broker, if any?', self::choices($brokers), true);
        $note = V::str($f, 'note', false);
        if (!$note && !isset($skip['note'])) return self::question('note', 'Any other terms to include in the deal note?', [], true);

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
        $notes = array_filter([$note, $advance ? "Advance terms: $advance" : null,
            in_array($eta, ['unknown', 'multiple_lorries'], true) ? "ETA: $etaLabel" : null]);
        $po = ['party_ledger_id' => (int)$parties[0]['id'], 'item_id' => (int)$item['id'], 'qty_kg' => $qty,
            'rate_input' => $rate, 'rate_unit' => $unit, 'delivery_place' => $delivery, 'spot_location' => $spot,
            'delivery_from' => $from, 'delivery_to' => $to, 'delivery_mode' => $mode, 'payment_terms' => $payment, 'credit_days' => $days,
            'cd_percent' => $cd ?? 0, 'cash_discount_mode' => ($cd ?? 0) > 0 ? 'payment' : 'off',
            'delivery_plans' => $plans,
            'broker_ledger_id' => $brokers ? (int)$brokers[0]['id'] : null,
            'order_date' => $date, 'note' => $notes ? implode("\n", $notes) : null, 'source' => $draft['source']];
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

    private static function vendor(array $draft): array
    {
        $f = $draft['fields'];
        $skip = array_flip($draft['skip']);
        $party = V::str($f, 'name', false, 120);
        if (!$party) return self::question('name', 'What is the supplier’s business name?');
        $place = V::str($f, 'place', false, 120);
        if (!$place) return self::question('place', 'What town or place goes on the supplier ledger?');
        if (str_contains($place, ' - ') || mb_strlen("$place - $party") > 120) {
            return self::question('place', 'Enter a town and business name that fit the supplier ledger.');
        }
        $status = V::oneOf($f, 'gst_status', ['registered', 'unregistered']);
        if (!$status) return self::question('gst_status', 'Is this supplier registered for GST?', ['registered', 'unregistered']);
        $gstin = $status === 'registered' ? V::str($f, 'gstin', false, 15) : null;
        if ($status === 'registered' && (!$gstin || !preg_match('/^\d{2}[A-Z]{5}\d{4}[A-Z][1-9A-Z]Z[0-9A-Z]$/iD', $gstin))) {
            return self::question('gstin', 'Enter the supplier’s 15-character GSTIN.');
        }
        $pan = V::str($f, 'pan', false, 10);
        if (!isset($skip['pan']) && (!$pan || !preg_match('/^[A-Z]{5}\d{4}[A-Z]$/iD', $pan))) return self::question('pan', 'What is the supplier’s PAN?', [], true);
        $phone = V::str($f, 'phone', false, 20);
        if (!isset($skip['phone']) && (!$phone || !preg_match('/^\+?[\d ()-]{7,20}$/D', $phone) || strlen(preg_replace('/\D/', '', $phone)) < 7)) {
            return self::question('phone', 'What is the supplier’s phone number?', [], true);
        }
        $email = V::str($f, 'email', false, 254);
        if (!isset($skip['email']) && (!$email || !filter_var($email, FILTER_VALIDATE_EMAIL))) return self::question('email', 'What is the supplier’s email address?', [], true);
        ['address' => $address, 'state_name' => $state] = Ledgers::postalFields($f);
        if ($address === null && !isset($skip['address'])) return self::question('address', 'What is the supplier’s postal address?', [], true);
        if ($state === null && !isset($skip['state_name'])) return self::question('state_name', 'What state goes on the supplier ledger?', [], true);
        $opening = self::number($f, 'opening_balance', 0, 99999999999999.99, 2);
        if ($opening === null && !isset($skip['opening_balance'])) return self::question('opening_balance', 'What opening balance should the ledger carry? Include Dr or Cr for a nonzero amount.', [], true);
        $side = V::oneOf($f, 'opening_side', ['dr', 'cr']);
        if ($opening && !$side) return self::question('opening_side', 'Is the opening balance Dr or Cr?', ['dr', 'cr']);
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

    private static function revision(array $draft): array
    {
        $f = $draft['fields'];
        $ref = V::int($f, 'ref_no', false);
        if (!$ref) return self::question('ref_no', 'Which purchase Ref are you changing?');
        $po = DB::one('SELECT p.*, l.name AS party, i.pack_kg FROM purchase_orders p JOIN ledgers l ON l.id = p.party_ledger_id
            JOIN stock_items i ON i.id = p.item_id WHERE p.ref_no = ?', [$ref]);
        if (!$po || in_array($po['status'], ['settled', 'cancelled'], true)) return self::question('ref_no', 'Choose an existing, unsettled purchase Ref.');
        $qty = self::quantity($f, $po);
        $rate = self::number($f, 'rate_input', 0.01, 9999999999.9999, 4);
        $unit = V::oneOf($f, 'rate_unit', ['kg', 'qtl', 'mt']);
        if (isset($f['qty_input']) && $qty === null) return self::question('quantity', 'What unit is the new quantity in?');
        if ($rate !== null && !$unit) return self::question('rate_unit', 'Is the new price per kg, per quintal or per tonne?', ['kg', 'qtl', 'mt']);
        $changes = [];
        $lines = [['Supplier', $po['party']]];
        if ($qty !== null && $qty !== (float)$po['qty_kg']) {
            if ($qty < self::assignedKg((int)$po['id'])) return self::question('quantity', 'The new quantity is below the weight already assigned to lorries. What quantity should the revised order cover?');
            $changes['qty_kg'] = $qty;
            $lines[] = ['Quantity', self::weight((float)$po['qty_kg']) . ' → ' . self::weight($qty)];
        }
        if ($rate !== null) self::validateRate($rate, $unit);
        if ($rate !== null && ($rate !== (float)$po['rate_input'] || $unit !== $po['rate_unit'])) {
            $changes += ['rate_input' => $rate, 'rate_unit' => $unit];
            $old = $po['rate_input'] === null ? self::rateLabel((float)$po['rate_per_kg'], 'kg') : self::rateLabel((float)$po['rate_input'], $po['rate_unit']);
            $lines[] = ['Rate', $old . ' → ' . self::rateLabel($rate, $unit)];
        }
        if (!$changes) return self::question('change', 'What new quantity or price should I put on this Ref? Include the unit.');
        $reason = V::str($f, 'reason', false);
        if (!$reason) return self::question('reason', 'What is the reason for this revision?');
        return self::approval("Save change to Ref $ref?", [...$lines, ['Reason', $reason]],
            ['po_id' => (int)$po['id'], 'changes' => $changes, 'reason' => $reason, 'before' => self::revisionBase($po)]);
    }

    private static function revisionBase(array $po): array
    {
        return array_intersect_key($po, array_flip(['status', 'party_ledger_id', 'item_id', 'qty_kg', 'rate_input', 'rate_unit', 'rate_per_kg']));
    }

    private static function arrival(array &$draft): array
    {
        $f = $draft['fields'];
        $ref = V::int($f, 'ref_no', false);
        $commodity = V::str($f, 'commodity', false, 120);
        $grade = V::str($f, 'grade', false, 120);
        $items = self::items($commodity, $grade);
        $vendor = V::str($f, 'vendor', false, 120);
        $parties = $vendor ? self::parties($vendor) : [];
        $vehicle = V::vehicle(V::str($f, 'vehicle_no', false, 30));
        $proforma = V::str($f, 'proforma_no', false, 120);
        $kg = self::number($f, 'theni_net_kg', 0.001, 99999999999.999);
        $await = ($f['evidence'] ?? null) === 'await';

        if (($commodity || $grade) && !$items) return self::question('commodity', 'Which raw stock item and grade are you receiving? I couldn’t match the item you gave.');
        if ($vendor && !$parties) return self::question('vendor', 'I couldn’t match that supplier. Give the supplier ledger name or the purchase Ref.');
        if (!$items && !$ref && !$vendor && !isset($draft['po_id'])) return self::question('commodity', 'Which raw stock item and grade are you receiving, or what is the purchase Ref?');

        $orders = self::openOrders($draft['po_id'] ?? null, $ref, array_column($items, 'id'), array_column($parties, 'id'));
        $candidates = [];
        foreach ($orders as $order) {
            $id = (int)$order['id'];
            $load = self::arrivalLoad($id, $vehicle, $proforma);
            // Include the identified lorry's previous reservation when reviewing a completion or retry.
            $remaining = round((float)$order['qty_kg'] - self::assignedKg($id, $load ? (int)$load['id'] : null), 3);
            if ($remaining <= 0 || ($kg !== null && $kg > $remaining)) continue;
            $candidates[] = $order + ['remaining_kg' => $remaining, 'load' => $load];
        }
        if (!$candidates) {
            $prompt = 'No eligible open purchase has enough remaining quantity. Give a valid purchase Ref or check the item, supplier and weight.';
            if (isset($draft['po_id']) || $ref) $prompt = 'That purchase Ref is no longer eligible for this receipt. Check its remaining quantity or give another Ref.';
            return self::question('ref_no', $prompt);
        }
        $eligibleParties = array_column($candidates, 'party', 'party_ledger_id');
        if (count($eligibleParties) > 1) {
            return self::question('vendor', 'Which supplier delivered this lorry?', $eligibleParties,
                false, ['received_kg' => $kg]);
        }
        $eligibleItems = array_column($candidates, 'item', 'item_id');
        if (count($eligibleItems) > 1) return self::question('commodity', 'Which stock item or grade is on this lorry?', $eligibleItems);
        $order = $candidates[0];
        $draft['po_id'] = $id = (int)$order['id'];
        $ref = (int)$order['ref_no'];
        $load = $order['load'];
        $before = $order['remaining_kg'];
        if (!$vehicle && $kg !== null && empty($draft['mapped'])) {
            return self::approval('Use this purchase order for the arrival?',
                [['Ref', (string)$ref], ['Supplier', $order['party']], ['Commodity', $order['item']],
                    ['Ordered', self::weight((float)$order['qty_kg'])], ['Remaining before this lorry', self::weight($before)],
                    ['Receiving', self::weight($kg)], ['Remaining after this lorry', self::weight($before - $kg)]],
                ['po_id' => $id, 'vehicle_no' => null, 'theni_net_kg' => $kg, 'ordered_kg' => (float)$order['qty_kg'],
                    'remaining_kg' => $before, 'party_ledger_id' => (int)$order['party_ledger_id'], 'item_id' => (int)$order['item_id']]);
        }
        if (!$vehicle) return self::question('vehicle_no', "Ref $ref · {$order['party']}. What is the lorry registration? I’ll keep the order and weight here until you have it.");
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
                "Ref $ref · {$order['party']}. " . (!$proforma ? 'What is the proforma invoice number?' : 'What actual net weight was received at Theni?')
                . ' You can choose “Await evidence” to save this lorry against the order and supply the missing evidence later.', ['Await evidence']);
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
                'arrival_delivery_place' => $delivery, 'expected_arrival_delivery_place' => $recordedDelivery]);
    }

    private static function deliveryLabel(string $delivery): string
    {
        return $delivery === 'spot' ? 'Spot delivery' : 'Theni delivery';
    }

    private static function statedArrivalDelivery(string $words): ?string
    {
        $words = strtolower(trim($words, " \t\n\r.!?"));
        $words = preg_replace('/^delivery[ _]place\s*:\s*/u', '', $words);
        if (in_array($words, ['theni', 'teni', 'தேனி'], true)) return 'theni';
        if (in_array($words, ['spot', 'ஸ்பாட்'], true)) return 'spot';
        if (preg_match('/\b(?:not|no)\s+(?:(?:a|on)\s+)?(?:theni|teni|spot|delivery)\b/u', $words)) return null;
        $theni = preg_match('/\b(?:theni|teni)\s+delivery\b|\bdelivery\s+(?:is\s+|at\s+)?(?:theni|teni)\b|தேனி\s+டெலிவரி/u', $words);
        $spot = preg_match('/\bspot\s+delivery\b|\bdelivery\s+(?:is\s+|at\s+)?spot\b|ஸ்பாட்\s+டெலிவரி/u', $words);
        return $spot === $theni ? null : ($spot ? 'spot' : 'theni');
    }

    private static function openOrders(?int $id, ?int $ref, array $items, array $parties): array
    {
        return DB::all("SELECT p.id, p.ref_no, p.qty_kg, p.party_ledger_id, p.item_id, p.delivery_place, l.name AS party, i.name AS item
            FROM purchase_orders p JOIN ledgers l ON l.id = p.party_ledger_id JOIN stock_items i ON i.id = p.item_id
            WHERE p.status = 'open' AND (?::bigint IS NULL OR p.id = ?) AND (?::bigint IS NULL OR p.ref_no = ?)
            AND (cardinality(?::bigint[]) = 0 OR p.item_id = ANY(?::bigint[]))
            AND (cardinality(?::bigint[]) = 0 OR p.party_ledger_id = ANY(?::bigint[]))
            ORDER BY p.created_at, p.id", [$id, $id, $ref, $ref, DB::arr($items), DB::arr($items), DB::arr($parties), DB::arr($parties)]);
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
        if ($p['vehicle_no'] === null) {
            $remaining = round((float)$po['qty_kg'] - self::assignedKg($id), 3);
            if (abs($remaining - $p['remaining_kg']) >= 0.0005 || $p['theni_net_kg'] > $remaining) {
                throw new HttpError('The remaining quantity changed. Review the arrival again.', 409);
            }
            $prompt = 'What is the lorry registration? The order is selected and the lorry receipt is pending.';
            return ['text' => "Ref {$po['ref_no']} selected for " . self::weight($p['theni_net_kg']) . '.',
                'card' => self::question('vehicle_no', $prompt)['card'], 'await_evidence' => true, 'arrival_order_selected' => true];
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
                if ($result['arrival_order_selected'] ?? false) {
                    $state[$tool]['mapped'] = true;
                    $state[$tool]['question'] = 'vehicle_no';
                    $state[$tool]['card'] = $result['card'];
                }
            } else {
                unset($state[$tool]);
            }
        } elseif (!isset(PurchaseAssistant::TO_ACTION[$tool])) {
            // "No" leaves the terms available for an alteration while consuming this approval.
            $state['active'] = $tool;
        } else {
            unset($state[$tool]);
        }
        self::save($cid, $state);
    }

    /** Direct chat replies to a displayed question and the common quantity-first arrival. */
    public static function input(int $cid, string $text): ?array
    {
        $words = trim($text);
        $state = self::state($cid);
        $tool = $state['active'] ?? null;
        $field = $state[$tool]['question'] ?? null;
        if ($phone = self::phoneInput($cid, $words, false, $state)) return $phone;
        if ($skip = self::skipInput($cid, $words, $state)) return $skip;
        if (preg_match('/^(?:please\s+)?(?:add|create)\s+(?:a\s+)?(?:new\s+)?(?:supplier|vendor)(?:\s+(.+))?$/iu', $words, $m)) {
            return ['draft_vendor', array_filter(['name' => $m[1] ?? ($state['draft_purchase_order']['fields']['party'] ?? null)])];
        }
        if (preg_match('/^(?:(?:i am|i[’\x27]m|we are)\s+)?(?:(new|another)\s+)?(?:receiving|received)\s+' . self::QTY_PATTERN . '\s+(?:of\s+)?([^,;.!?]+)[.!?]?$/iu', $words, $m)) {
            $item = trim($m[4]);
            $kg = Drafts::quantityKg(['qty_input' => str_replace(',', '', $m[2]), 'qty_unit' => Drafts::unit($m[3])]);
            // Extra clauses such as "from <supplier>" go through the natural-language tool parser.
            if ($kg !== null && !preg_match('/\b(from|ref|truck|lorry|proforma|with|on|and|for)\b/i', $item)) {
                return ['draft_lorry_arrival', ['commodity' => $item, 'theni_net_kg' => $kg] + (empty($m[1]) ? [] : ['start_new' => 'yes'])];
            }
        }
        if (preg_match('/^alter\s+(?:the\s+)?(?:ref\s*#?\s*(\d+)\s+)?(qty|quantity|price|rate)\s+(?:to\s+)?(.+)$/iu', $words, $m)) {
            $args = self::purchaseText($m[3], strtolower($m[2]));
            if ($args) {
                $ref = $m[1] ? (int)$m[1] : null;
                if (!$ref && $tool === 'draft_purchase_order') return [$tool, $args];
                $ref ??= $state['draft_purchase_revision']['fields']['ref_no'] ?? $state['last_po_ref'] ?? null;
                return ['draft_purchase_revision', $args + ($ref ? ['ref_no' => $ref] : [])];
            }
        }
        if ($purchase = self::newOrderInput($words)) return $purchase;
        $follow = $state['arrival_question'] ?? null;
        if (!$tool && ($follow['step'] ?? null) === 'quality'
            && (Agent::approvalWords($words) === 'no' || preg_match('/^(?:quality:\s*)?no (?:quality )?dispute[.!]?$/i', $words))) {
            return ['draft_arrival_quality', ['load_id' => $follow['load_id'], 'outcome' => 'no_dispute']];
        }
        if (!$tool && ($follow['step'] ?? null) === 'planning') {
            $answer = strtolower(trim(preg_replace('/^(?:material plan|plan date):\s*/i', '', $words)));
            if (in_array($answer, ['production', 'storage'], true)) {
                return ['draft_purchase_plan', ['load_id' => $follow['load_id'], 'disposition' => $answer]];
            }
            if (isset($follow['disposition']) && ($answer === 'date undecided' || preg_match('/^\d{4}-\d{2}-\d{2}$/D', $answer))) {
                return ['draft_purchase_plan', ['load_id' => $follow['load_id'], 'disposition' => $follow['disposition'],
                    'planned_on' => $answer === 'date undecided' ? 'unknown' : $answer]];
            }
        }
        if (!$tool) return null;
        $explicit = $field && preg_match('/^([a-z_ ]+)\s*:\s*(.+)$/isu', $words, $m)
            && (strcasecmp(trim($m[1]), $field) === 0 || strcasecmp(trim($m[1]), self::replyLabel($field)) === 0);
        if ($explicit) $words = trim($m[2]);
        if ($tool === 'draft_lorry_arrival' && preg_match('/^ref\s*#?\s*(\d+)$/i', $words, $m)) return [$tool, ['ref_no' => (int)$m[1]]];
        if (!$field) return null;
        $answer = self::answer($field, $words, (bool)$explicit, $tool);
        return $answer ? [$tool, $answer] : null;
    }

    /** Resolve a phone reply against this conversation's supplier draft. */
    public static function phoneInput(int $cid, string $words, bool $spoken, ?array $state = null): ?array
    {
        $state ??= self::state($cid);
        $draft = $state['draft_vendor'] ?? [];
        if (($state['active'] ?? null) !== 'draft_vendor' || ($draft['question'] ?? null) !== 'phone') return null;
        if (isset($draft['phone_review']) && self::phoneDecision($words) !== null) return ['draft_vendor', []];
        $phone = self::phoneNumber($words);
        if ($phone === null) return null;
        return ['draft_vendor', $spoken ? ['spoken_phone' => true] : ['phone' => $phone]];
    }

    private static function phoneDecision(string $words): ?string
    {
        $words = Agent::approvalWords(str_replace(',', ' ', preg_replace('/^\s*(?:phone|mobile)(?: number)?\s*:\s*/i', '', $words)));
        return match ($words) {
            'yes', 'yes please', 'yes correct', 'correct', 'yes use it', 'use this number', 'yes put it', 'yes put it in' => 'yes',
            'no', 'no wrong', 'incorrect', 'wrong number', 'enter a different number' => 'no',
            default => null,
        };
    }

    public static function phoneNumber(string $words): ?string
    {
        $words = trim(mb_strtolower($words), " \t\r\n.!?");
        $words = preg_replace('/^(?:(?:the|their|supplier(?:[’\x27]s)?)\s+)*(?:(?:phone|mobile|contact)(?:\s+(?:number|no\.?))?\s*(?:is\s+|:\s*)?|(?:போன்|தொலைபேசி)\s*(?:எண்\s*)?)/u', '', $words);
        $words = strtr($words, ['௦'=>'0','௧'=>'1','௨'=>'2','௩'=>'3','௪'=>'4','௫'=>'5','௬'=>'6','௭'=>'7','௮'=>'8','௯'=>'9']);
        $plus = str_starts_with($words, '+') || str_starts_with($words, 'plus ');
        $words = preg_replace('/^(?:\+\s*|plus\s+)/', '', $words);
        $digits = ['zero'=>'0','oh'=>'0','one'=>'1','two'=>'2','three'=>'3','four'=>'4','five'=>'5','six'=>'6','seven'=>'7','eight'=>'8','nine'=>'9',
            'பூஜ்யம்'=>'0','பூஜ்ஜியம்'=>'0','ஒன்று'=>'1','இரண்டு'=>'2','மூன்று'=>'3','நான்கு'=>'4','ஐந்து'=>'5','ஆறு'=>'6',
            'ஏழு'=>'7','எட்டு'=>'8','ஒன்பது'=>'9'];
        $number = '';
        foreach (preg_split('/[\s,().\-]+/u', $words, flags: PREG_SPLIT_NO_EMPTY) as $part) {
            if (ctype_digit($part)) $number .= $part;
            elseif (isset($digits[$part])) $number .= $digits[$part];
            else return null;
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

    public static function newOrderInput(string $text): ?array
    {
        $text = trim($text);
        $pattern = '/^(?:(?:please|can you|could you|i want (?:you )?to|i would like to)\s+)*(?:create|start|draft|make|raise|place)\s+'
            . '(?:me\s+)?(?:(?:a|an|the)\s+)?(?:new\s+)?(?:purchase\s+ord(?:er?)?|p\.?\s*o\.?)(?![\p{L}\p{N}])'
            . '(?:\s+(?:for|from|with|to)\s+(.+?))?[.!?]?$/iuD';
        if (!preg_match($pattern, $text, $match)) return null;
        $fields = ['start_new' => 'yes'];
        if (!isset($match[1])) return ['draft_purchase_order', $fields];

        [$supplier, $terms] = array_pad(preg_split('/\s*(?:,\s*(?=(?:\d|rate\b|price\b|item\b|commodity\b))|\s+(?:with|for)\s+(?=\d))/iu', $match[1], 2), 2, '');
        $supplier = trim($supplier, " \t\n\r.?!\"'“”‘’");
        // A company name should not be inferred from a quantity-only request.
        if (preg_match('/^' . self::QTY_PATTERN . '/iu', $supplier)) {
            return ['draft_purchase_order', $fields + self::purchaseText($match[1])];
        }
        if ($supplier === '' || mb_strlen($supplier) > 120) return null;
        $fields['party'] = $supplier;
        return ['draft_purchase_order', $fields + self::purchaseText($terms)];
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
        $named = self::namedSkip($words, $optional);
        if ($named !== null) return [$tool, ['skip' => $named]];
        if (preg_match('/^(?:please\s+)?(?:skip|omit)\s+(?:all\s+)?(?:the\s+)?optional(?:\s+(?:fields|details))?[.!]?$/iD', trim($words))) {
            return [$tool, ['skip' => implode(',', $optional)]];
        }
        if (in_array($field, $optional, true)
            && (in_array(Agent::approvalWords($words), ['skip', 'omit', 'none', 'leave blank', 'no'], true))) {
            return [$tool, ['skip' => $field]];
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
        if (self::phoneNumber($text) !== null && self::phoneInput($cid, $text, false) !== null) {
            return self::VENDOR_PHONE_REPLY_MASK;
        }
        if (!preg_match('/^\s*(?:postal address|address|state(?:[ _]name)?)\s*:/i', $text)) return $text;
        [$tool, $fields] = self::input($cid, $text) ?? [null, []];
        return $tool === 'draft_vendor' && (isset($fields['address']) || isset($fields['state_name']))
            ? self::VENDOR_POSTAL_REPLY_MASK : $text;
    }

    private const QTY_PATTERN = '([\d,]+(?:\.\d+)?)\s*(kg|kgs|tonnes?|tons?|mt|quintals?|qtl|bags?|box(?:es)?)\b';

    private static function purchaseText(string $text, ?string $field = null): array
    {
        $fields = [];
        if ($field !== 'rate' && $field !== 'price' && preg_match('/' . self::QTY_PATTERN . '/iu', $text, $q)) {
            $fields += ['qty_input' => (float)str_replace(',', '', $q[1]), 'qty_unit' => Drafts::unit($q[2])];
        }
        if (($field === 'rate' || $field === 'price') && preg_match('/^\s*(?:₹|rs\.?\s*)?([\d,]+(?:\.\d+)?)/iu', $text, $r)) {
            $fields['rate_input'] = (float)str_replace(',', '', $r[1]);
        } elseif (!$field && preg_match('/(?:₹|\brs\.?\s*|\b(?:rate|price)\s+)([\d,]+(?:\.\d+)?)/iu', $text, $r)) {
            $fields['rate_input'] = (float)str_replace(',', '', $r[1]);
        }
        if (!$field && !isset($fields['rate_input'])
            && preg_match('/\bat\s+([\d,]+(?:\.\d+)?)\s*(?:per\s+|\/\s*)(?:kg|qtl|quintals?|mt|tonnes?)\b/iu', $text, $r)) {
            $fields['rate_input'] = (float)str_replace(',', '', $r[1]);
        }
        if ($field !== 'quantity' && $field !== 'qty' && preg_match('/(?:per\s+|\/\s*)(kg|qtl|quintals?|mt|tonnes?)\b/i', $text, $u)) {
            $fields['rate_unit'] = Drafts::unit($u[1], true);
        }
        if ($field) return $fields;
        if (preg_match('/\b(?:FAQ|SQ|Nadu)\s+(?:urad|orid|ulundu)\b|\b(?:urad|orid|ulundu|toor|moong)\b/iu', $text, $m)) $fields['commodity'] = $m[0];
        if (preg_match('/\bfrom\s+([^,;]+?)(?=\s+(?:at\s+(?:₹|rs|\d)|with\s+|for\s+)|[,;]|$)/iu', $text, $m)) $fields['party'] = trim($m[1], " .");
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
            && in_array($field, [...self::OPTIONAL_VENDOR_FIELDS, 'broker', 'note', 'spot_location', 'credit_days', 'advance_terms', 'cd_percent'], true)) {
            return ['skip' => $field];
        }
        if (in_array($tool, ['draft_lorry_arrival', 'draft_purchase_order'], true) && $field === 'delivery_place') {
            $delivery = self::statedArrivalDelivery($words);
            return $delivery ? [$field => $delivery] : [];
        }
        if (in_array($field, ['quantity', 'theni_net_kg', 'change'], true)) {
            $q = self::purchaseText($words, 'quantity');
            if ($field === 'quantity') return $q;
            if ($field === 'theni_net_kg') {
                $kg = in_array($q['qty_unit'] ?? null, ['kg', 'ton', 'qtl'], true) ? Drafts::quantityKg($q) : null;
                return $kg === null ? [] : [$field => $kg];
            }
            return $q ?: ($explicit ? self::purchaseText($words, 'rate') : []);
        }
        if ($field === 'rate') return self::purchaseText($words, 'rate');
        if ($field === 'rate_unit') {
            $unit = Drafts::unit(preg_replace('/^per\s+/i', '', $lower), true);
            return $unit ? [$field => $unit] : [];
        }
        if ($field === 'eta') {
            if ($lower === 'unknown' || $lower === 'multiple lorries') return ['eta' => str_replace(' ', '_', $lower)];
            if (preg_match('/^(\d{4}-\d{2}-\d{2})(?:\s+(?:to|through)\s+(\d{4}-\d{2}-\d{2}))?$/i', $lower, $m)) {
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
        if (in_array($field, ['credit_days', 'cd_percent', 'opening_balance', 'ref_no', 'delivery_plan_no'], true)
            && preg_match('/^(?:₹\s*)?([\d,]+(?:\.\d+)?)(?:\s*(%|days|dr|cr))?$/i', $lower, $m)) {
            return [$field => (float)str_replace(',', '', $m[1])] + (in_array($m[2] ?? '', ['dr', 'cr'], true) ? ['opening_side' => $m[2]] : []);
        }
        if ($field === 'vehicle_no' && preg_match('/^[A-Z]{2}\s*\d{1,2}\s*[A-Z]{0,3}\s*\d{1,4}$/i', $words)) return [$field => $words];
        if (in_array($field, ['party', 'vendor', 'broker'], true) && ($explicit || count(self::parties($words, $field === 'broker')) === 1)) return [$field => $words];
        if ($field === 'commodity' && ($explicit || self::items($words, null))) return [$field => $words];
        if ($explicit && in_array($field, ['name', 'place', ...self::PRIVATE_FIELDS, 'spot_location',
            'advance_terms', 'note', 'reason', 'proforma_no'], true)) return [$field => $words];
        return [];
    }
}
