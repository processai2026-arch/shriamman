<?php
declare(strict_types=1);

namespace App\Ai;

use App\Core\HttpError;
use App\Core\Router;
use App\Domain\Claims;
use App\Domain\PurchaseDeliverySchedule;

/**
 * The agent's metadata in src/Ai/Metadata: workflows (tools, fields, questions, formats, approval phrases, roles),
 * the read catalogue and the word list. Tool schemas, questions, value checks and the approval words used by
 * Chat, Live Talk and the screens all come from these files. check() validates an edit.
 */
final class Meta
{
    private const FILES = ['workflows', 'entities', 'glossary', 'agent'];
    private const KINDS = ['conversation', 'action', 'utility', 'read'];
    private const TYPES = ['string', 'number', 'integer', 'delivery_plans', 'integer_list'];
    private const ROLES = ['owner', 'manager', 'accountant', 'mill', 'store', 'sales', 'qc', 'super_admin'];
    private const EXECUTORS = ['purchase_assistant', 'agent'];
    private const PARAM_TYPES = ['integer', 'string', 'date', 'month'];
    private const ACTION_FIELD_TYPES = ['string', 'number', 'integer', 'date'];
    /** The one tool for the ERP actions in workflows.json "actions". */
    public const ACTION_TOOL = 'draft_erp_action';
    /** Financial, external, and supplier-creation actions that require explicit confirmation (not bare ok/seri/correct). */
    public const HIGH_RISK_ACTIONS = [
        'record_purchase_payment',
        'record_purchase_adjustment',
        'allocate_bank_payment',
        'record_supplier_dispute',
        'settle_supplier_dispute',
        'record_customer_receipt',
        'record_expense_payment',
        'post_lorry',
        'decide_exception',
        'decide_batta_recommendation',
        'send_supplier_claim',
        'email_voucher',
        'create_vendor',
        'waive_load_evidence',
    ];

    private static ?array $data = null;

    public static function all(): array
    {
        if (self::$data !== null) return self::$data;
        $data = [];
        foreach (self::FILES as $file) {
            $raw = file_get_contents(__DIR__ . "/Metadata/$file.json");
            if ($raw === false) throw new \RuntimeException("Agent metadata file $file.json is missing.");
            $data[$file] = json_decode($raw, true, flags: JSON_THROW_ON_ERROR);
        }
        $data['version'] = substr(sha1(json_encode($data, JSON_THROW_ON_ERROR)), 0, 12);
        return self::$data = $data;
    }

    /** Tests and the checker use this after changing a file. */
    public static function reload(): void
    {
        self::$data = null;
    }

    public static function version(): string
    {
        return self::all()['version'];
    }

    public static function workflows(): array
    {
        return self::all()['workflows']['workflows'];
    }

    public static function workflow(string $tool): ?array
    {
        return self::workflows()[$tool] ?? null;
    }

    public static function field(string $tool, string $field): ?array
    {
        return self::workflow($tool)['fields'][$field] ?? null;
    }

    public static function glossary(): array
    {
        return self::all()['glossary'];
    }

    public static function datasets(): array
    {
        return self::all()['entities']['datasets'];
    }

    // ── How the agent speaks (agent.json, chosen in Settings → AI assistant) ─

    /** True when the words contain one of the glossary phrases in $list ("unknown", "none", "skip"), as whole words. */
    public static function says(string $list, string $words): bool
    {
        $text = ' ' . preg_replace('/[^\pL\pN\pM\']+/u', ' ', mb_strtolower($words)) . ' ';
        foreach (self::glossary()[$list] ?? [] as $phrase) {
            $p = trim(preg_replace('/[^\pL\pN\pM\']+/u', ' ', mb_strtolower((string)$phrase)));
            if ($p !== '' && str_contains($text, " $p ")) return true;
        }
        return false;
    }

    public static function agent(): array
    {
        return self::all()['agent'];
    }

    /** The reply language the owner chose; Tanglish unless changed. */
    public static function replyLanguage(): string
    {
        $chosen = (string)\App\Core\Rules::get('agent_reply_language', self::agent()['default_reply_language']);
        return isset(self::agent()['reply_languages'][$chosen]) ? $chosen : self::agent()['default_reply_language'];
    }

    public static function languageInstruction(): string
    {
        return self::agent()['reply_languages'][self::replyLanguage()]['instruction'];
    }

    /** Effective spoken language for Live Talk ("tanglish", "tamil", or "english"), resolving "auto" from the user's words. */
    public static function resolveVoiceLanguage(?string $userText = null): string
    {
        $lang = self::replyLanguage();
        if ($lang !== 'auto') return $lang;
        $sample = trim((string)$userText);
        if ($sample === '') return 'english';
        if (preg_match('/\p{Tamil}/u', $sample)) return 'tamil';
        if (preg_match('/\b(vanakkam|pannu|pannunga|pannalam|pannalaam|panniruken|evlo|irukku|iruka|venum|vendam|sollunga|sollu|pudhu|oru|podu|podunga|kaattu|paaru|enna|edhu|endha|aachu|illa|aama|sari|seri|konjam|enakku|unga|namma)\b/iu', $sample)) {
            return 'tanglish';
        }
        return 'english';
    }

    /** A fixed line the ERP says itself (agent.json lines), in the reply language; English for "same as the user" unless resolved. */
    public static function line(string $key, ?string $lang = null): string
    {
        $line = self::agent()['lines'][$key];
        $chosen = $lang ?? self::replyLanguage();
        return $line[$chosen] ?? $line['english'];
    }

    /** What to say with a confirmation card: which order it asks about, or to review the details. */
    public static function spokenApproval(array $card, string $lang): string
    {
        $order = $card['order'] ?? null;
        return $order ? strtr(self::line('use_order', $lang), ['{ref}' => (string)$order['ref_no'], '{party}' => $order['party']])
            : self::line('review_card', $lang);
    }

    /**
     * Localized spoken question for a purchase_question card in Live Talk.
     * On-screen card text stays strictly in English; this method returns native Tanglish or Tamil speech so
     * Gemini Live never echoes raw English workflow prompts verbatim when the user configured Tanglish/Tamil.
     */
    public static function spokenQuestion(array $card, ?string $userText = null): string
    {
        $raw = trim((string)($card['text'] ?? ''));
        $lang = self::resolveVoiceLanguage($userText);
        if ($lang === 'english') return $raw;

        $map = self::agent()['spoken_questions'] ?? [];
        $pick = static fn(string $key): ?string => is_string($map[$key][$lang] ?? null) ? $map[$key][$lang] : null;
        $field = (string)($card['field'] ?? '');
        $choices = array_values(array_filter(array_map('strval', is_array($card['choices'] ?? null) ? $card['choices'] : [])));
        $choiceList = $choices ? implode(', ', array_slice($choices, 0, 5)) : '';
        $isTamil = $lang === 'tamil';

        if (!empty($card['phone_review'])) {
            return $pick('phone_review') ?? $raw;
        }
        if (is_array($card['change_term'] ?? null) && ($line = $pick('change_term')) !== null) {
            $t = $card['change_term'];
            return (str_contains($raw, 'already has that') ? ($isTamil ? 'அது ஏற்கனவே அப்படித்தான் இருக்கு. ' : 'Adhu already appadi dhaan irukku. ') : '')
                . strtr($line, ['{ref}' => (string)$t['ref'], '{term}' => mb_strtolower($t['term']) === 'eta' ? 'ETA' : mb_strtolower($t['term']), '{now}' => $t['now']]);
        }

        // Preserve "Ref 1234 · Party." context prefix on lorry arrival questions so the user hears which PO matched.
        $refPrefix = '';
        if (preg_match('/^(Ref\s+\d+\s*·\s*[^.]+)\.\s*/u', $raw, $m)) {
            $refClean = preg_replace('/\s*·\s*/u', ', ', $m[1]);
            $refPrefix = $isTamil ? "{$refClean}-க்கு — " : "{$refClean}-ku — ";
        }

        if (in_array($field, ['party', 'vendor', 'broker'], true)) {
            $isBroker = $field === 'broker';
            if (str_contains($raw, 'Did you mean one of these') && $choiceList !== '') {
                if ($isTamil) {
                    return "நீங்கள் சொன்ன பெயர் சரியாக கிடைக்கவில்லை. திரையில் உள்ள {$choiceList} இதில் எது வேண்டும்? இல்ல "
                        . ($isBroker ? 'புது புரோக்கர் சேர்க்கலாம், இல்ல ஸ்கிப் சொல்லுங்க.' : 'புது சப்ளையர் சேர்க்கலாமா?');
                }
                return "Neenga sonna peru exact-aa kidaikkala. Screen-la irukka {$choiceList} idhula edhu venum? Illa "
                    . ($isBroker ? 'pudhu broker add pannalaam, illa skip sollunga.' : 'pudhu supplier add pannalaama?');
            }
            if (!empty($card['narrow_choices']) && $choiceList !== '') {
                if ($isTamil) {
                    $noun = $isBroker ? 'புரோக்கர்' : 'சப்ளையர்';
                    return "திரையில் காட்டும் {$choiceList} இதில் எந்த {$noun} பயன்படுத்தணும்?";
                }
                $noun = $isBroker ? 'broker' : 'supplier';
                return "Screen-la kaatra {$choiceList} idhula endha {$noun} use pannanum?";
            }
            if (str_contains($raw, 'couldn’t find') || str_contains($raw, 'could not find') || str_contains($raw, 'couldn’t match')) {
                $who = trim((string)($card['suggested_new'] ?? ''));
                $whoLabel = $who !== '' ? $who : ($isTamil ? 'அந்த பெயர்' : 'Andha peru');
                if ($isBroker) {
                    return $isTamil
                        ? "{$whoLabel} புரோக்கர் மாஸ்டரில் இல்லை. திரையில் உள்ள புரோக்கரை தேர்ந்தெடுக்கவும், புது புரோக்கர் சேர்க்கலாம், இல்ல ஸ்கிப் சொல்லுங்க."
                        : "{$whoLabel} broker master-la illa. Screen-la irukka broker choose pannunga, pudhu broker add pannalaam, illa skip sollunga.";
                }
                return $isTamil
                    ? "{$whoLabel} சப்ளையர் மாஸ்டரில் இல்லை. வேற சப்ளையர் பெயர் சொல்லுங்க, இல்ல புது சப்ளையர் சேர்க்கலாமா?"
                    : "{$whoLabel} supplier master-la illa. Vera supplier peru sollunga, illa pudhu supplier add pannalaama?";
            }
            return $pick($field) ?? $raw;
        }

        if ($field === 'commodity') {
            if (str_contains($raw, 'couldn’t match')) {
                return $isTamil
                    ? 'நீங்கள் சொன்ன ஐட்டம் பொருந்தவில்லை. எந்த ரா ஸ்டாக் ஐட்டம் மற்றும் கிரேடு என்று சொல்லுங்க.'
                    : 'Neenga sonna item match aagala. Endha raw stock item matrum grade sollunga.';
            }
            if (str_contains($raw, 'receiving') || str_contains($raw, 'purchase Ref')) {
                return $pick('commodity_arrival') ?? $raw;
            }
            if (!empty($card['narrow_choices']) && $choiceList !== '') {
                return $isTamil
                    ? "திரையில் உள்ள {$choiceList} இதில் எந்த ஸ்டாக் ஐட்டம் வேண்டும்?"
                    : "Screen-la irukka {$choiceList} idhula endha stock item venum?";
            }
            return $pick('commodity') ?? $raw;
        }

        if ($field === 'cd_percent') {
            $pct = preg_match('/(\d+(?:\.\d+)?)%/', $raw, $m) ? $m[1] : (string)\App\Core\Rules::num('default_cd_percent', 3);
            $tpl = $pick('cd_percent');
            return $tpl !== null ? str_replace('{default_cd_percent}', $pct, $tpl) : $raw;
        }

        if ($field === 'quantity') {
            if (str_contains($raw, 'already assigned')) {
                return $isTamil
                    ? 'புது அளவு ஏற்கனவே லாரிகளுக்கு ஒதுக்கிய எடையை விட குறைவாக உள்ளது. சரியான புது அளவை சொல்லுங்க.'
                    : 'Pudhu quantity already lorries-ku assign panna weight-ai vida kammiyaa irukku. Sariyana pudhu quantity sollunga.';
            }
            if (str_contains($raw, 'What unit')) {
                return $isTamil
                    ? 'புது அளவு எந்த யூனிட்டில்? கிலோ, குவிண்டால், இல்ல டன்னா?'
                    : 'Pudhu quantity endha unit-la? Kg, quintal, illa ton-aa?';
            }
            return $pick('quantity') ?? $raw;
        }

        if ($field === 'eta' && str_contains($raw, 'on or after')) {
            return $isTamil
                ? 'ETA முடிவு தேதி தொடக்க தேதிக்குப் பிறகு இருக்க வேண்டும். சரியான தேதியை சொல்லுங்க.'
                : 'ETA end date, start date-ku apram irukkanum. Sariyana date sollunga.';
        }

        if ($field === 'credit_days' && str_contains($raw, 'whole number')) {
            return $isTamil ? 'கிரெடிட் நாட்களை முழு எண்ணாக சொல்லுங்க.' : 'Credit days muzhu ennaa sollunga.';
        }

        if ($field === 'ref_no') {
            if (str_contains($raw, 'no longer eligible') || str_contains($raw, 'No eligible open purchase')) {
                return $isTamil
                    ? 'இந்த ரசீதுக்கு பொருத்தமான ஓப்பன் பர்ச்சேஸ் ஆர்டர் கிடைக்கவில்லை. வேற பர்ச்சேஸ் Ref நம்பர் சொல்லுங்க, இல்ல ஐட்டம் மற்றும் எடையை சரிபார்க்கவும்.'
                    : 'Indha receipt-ku eligible open purchase order kidaikkala. Vera purchase Ref number sollunga, illa item matrum weight check pannunga.';
            }
            if (str_contains($raw, 'unsettled')) {
                return $isTamil
                    ? 'நிலுவையில் உள்ள பர்ச்சேஸ் Ref நம்பர் சொல்லுங்க.'
                    : 'Existing unsettled purchase Ref number sollunga.';
            }
            if (str_contains($raw, 'no open purchase orders')) {
                return $isTamil ? 'மாத்துறதுக்கு ஓப்பன் பர்ச்சேஸ் ஆர்டர் எதுவும் இல்ல.' : 'Maathuradhukku open purchase order edhuvum illa.';
            }
            $question = $pick('ref_no') ?? $raw;
            if (str_contains($raw, 'No purchase order matched')) {
                $question = ($isTamil ? 'அந்த பேருல பர்ச்சேஸ் ஆர்டர் கிடைக்கல. ' : 'Andha peru-la purchase order kidaikkala. ') . $question;
            }
            // Say a few Refs; a longer list stays on screen.
            $refs = array_filter(array_map([PurchaseOrderResolver::class, 'parseRefFromChoice'], $choices));
            if (!empty($card['narrow_choices']) && count($refs) >= 2 && count($refs) <= 3) {
                $list = 'Ref ' . implode(', ', $refs);
                return ($isTamil ? "திரையில் {$list} இருக்கு. " : "Screen-la {$list} irukku. ") . $question;
            }
            return $question;
        }

        if ($field === 'change') {
            $why = match (true) {
                str_contains($raw, 'Cash cutting does not apply') => $isTamil ? 'கிரெடிட்டுக்கு கேஷ் கட்டிங் கிடையாது; முதல்ல பேமெண்ட் டேர்ம்ஸ் மாத்தணும். '
                    : 'Credit-ku cash cutting kidaiyaadhu; mudhalla payment terms maathanum. ',
                str_contains($raw, 'already has that') => $isTamil ? 'அது ஏற்கனவே அப்படித்தான் இருக்கு. ' : 'Adhu already appadi dhaan irukku. ',
                str_starts_with($raw, 'What would you like to change') => '',
                default => $isTamil ? 'அந்த மதிப்பை எடுத்துக்க முடியல. ' : 'Andha value-ai eduthukka mudiyala. ',
            };
            return $why . ($pick('change') ?? $raw);
        }

        if ($field === 'theni_net_kg') {
            if (str_contains($raw, 'remaining quantity')) {
                return $isTamil
                    ? 'இந்த எடை Ref-இன் மீதமுள்ள அளவை விட அதிகமாக உள்ளது. சரியான எடையை மீண்டும் சரிபார்த்து சொல்லுங்க.'
                    : 'Indha weight Ref-oda remaining quantity-ai vida adhigamaa irukku. Actual weight thirumba check panni sollunga.';
            }
            $base = $pick('theni_net_kg');
            return $base !== null ? $refPrefix . $base : $raw;
        }

        if ($field === 'vehicle_no' || $field === 'proforma_no') {
            $base = $pick($field);
            return $base !== null ? $refPrefix . $base : $raw;
        }

        if ($field === 'delivery_place') {
            if (str_contains($raw, 'already posted')) {
                return $isTamil
                    ? 'இந்த லாரி ஏற்கனவே போஸ்ட் ஆகிவிட்டது. விவரங்களை மாற்றுவதற்கு முன் திரையில் சரிபார்க்கவும்.'
                    : 'Indha lorry already post aagiduchu. Terms maathuradhukku munnaadi posted lorry-ai screen-la check pannunga.';
            }
            $base = $pick('delivery_place');
            return $base !== null ? $refPrefix . $base : $raw;
        }

        if ($field === 'evidence') {
            return $isTamil
                ? 'இந்த லாரி ஏற்கனவே இந்த Ref-இல் உள்ளது. புது ஆவணங்களை லாரி திரையில் அட்டாச் பண்ணுங்க.'
                : 'Indha lorry already indha Ref-la irukku. Pudhu documents-ai lorry screen-la attach pannunga.';
        }

        if ($field === 'name' && str_contains($raw, 'already uses')) {
            return $isTamil
                ? 'இந்த பெயர் இல்ல GSTIN-இல் ஏற்கனவே ஒரு சப்ளையர் லெட்ஜர் உள்ளது. அதையே பயன்படுத்தலாம், இல்ல வேற பெயர் சொல்லுங்க.'
                : 'Indha peru illa GSTIN-la already oru supplier ledger irukku. Adhaye use pannalaam, illa vera peru sollunga.';
        }

        if ($field === 'Plan date' && str_contains($raw, 'storage')) {
            return $pick('Plan date_storage') ?? $raw;
        }

        if ($field === 'Payment') {
            $base = $pick('Payment');
            if ($base !== null) {
                if (preg_match('/Balance to pay:\s*([^\s.]+(?:\s*[^\s.]+)?)/u', $raw, $m)) {
                    $bal = rtrim($m[1], '.');
                    $base .= $isTamil ? " மீதி செலுத்த வேண்டியது {$bal}." : " Meedhi pay panna vendiyadhu {$bal}.";
                }
                return $base;
            }
            return $raw;
        }

        // Format validation errors from Meta::problem() (e.g., invalid GSTIN, PAN, phone, email).
        if (preg_match('/^That does not look like a valid ([^.]+)\./u', $raw, $m)) {
            $label = trim($m[1]);
            return $isTamil
                ? "அது சரியான {$label} போல இல்லை. மீண்டும் சரியாக சொல்லுங்க."
                : "Adhu sariyana {$label} maadhiri illa. Thirumba sariyaa sollunga.";
        }

        return $pick($field) ?? $raw;
    }

    /** The Gemini Live voice the owner chose, or null for Google's default voice. */
    public static function liveVoice(): ?string
    {
        $chosen = (string)\App\Core\Rules::get('live_voice_name', self::agent()['default_live_voice']);
        return in_array($chosen, array_column(self::agent()['live_voices'], 'name'), true) ? $chosen : null;
    }

    /**
     * How Live Talk decides the user has finished speaking (agent.json live_listening): the owner's profile key and
     * its settings. "hold" is hold-to-talk: the browser marks the start and end of each turn itself.
     * @return array{0: string, 1: array}
     */
    public static function liveListening(): array
    {
        $profiles = self::agent()['live_listening'];
        $chosen = (string)\App\Core\Rules::get('live_listening', self::agent()['default_live_listening']);
        if (!isset($profiles[$chosen])) $chosen = self::agent()['default_live_listening'];
        return [$chosen, $profiles[$chosen]];
    }

    /** Live Talk's design (agent.json live_designs): "hybrid", "direct", or "talker". */
    public static function liveDesign(): string
    {
        $chosen = (string)\App\Core\Rules::get('live_design', self::agent()['default_live_design']);
        return isset(self::agent()['live_designs'][$chosen]) ? $chosen : self::agent()['default_live_design'];
    }

    /** What the agent can and cannot do, from the tools it really has, so it never offers more. */
    public static function capabilities(): string
    {
        $can = [];
        foreach (self::workflows() as $w) if (in_array($w['kind'], ['conversation', 'action'], true)) $can[] = mb_strtolower($w['label']);
        foreach (self::actions() as $a) $can[] = mb_strtolower($a['label']);
        $read = array_map(fn($d) => mb_strtolower($d['label']), array_filter(self::datasets(), fn($d) => empty($d['builtin'])));
        return 'Internal capability reference only — NEVER recite or explain these capabilities aloud unless the user explicitly asks what you can do. '
            . 'You can prepare these for approval: ' . implode(', ', array_unique($can)) . '. You can read: ' . implode(', ', $read)
            . ', and the summaries in read_data. You can open any screen or record page the user may see with open_screen, and should do so when the user asks to see, open or go to something. Nothing else: you cannot cancel or edit a saved voucher, change settings, users or masters'
            . ' other than suppliers and customers, file GST, make a bank transfer or delete anything. If the user asks for something no'
            . ' tool does, say plainly that the agent cannot do it yet and name the screen where it is done (from read_data links, or open it with'
            . ' open_screen); never pretend to do it. Then, for the owner, offer to note it for the developers as a capability request'
            . ' (draft_erp_action request_capability) and ask how it should work: the questions to ask, approvals and what to save. They may'
            . ' skip that. Other staff: say the owner can request it.';
    }

    // ── Actions, phrases and roles ───────────────────────────────────────────

    /** ERP actions behind draft_erp_action (receipts, expenses, sales orders, repacking, milling output, claim follow-ups). */
    public static function actions(): array
    {
        return self::all()['workflows']['actions'] ?? [];
    }

    public static function isRouteAction(string $action): bool
    {
        return isset(self::actions()[$action]);
    }

    /** Confirm-card action for a workflow tool, or null for read and utility tools. */
    public static function action(string $tool): ?string
    {
        return self::workflow($tool)['action'] ?? null;
    }

    public static function toolFor(string $action): ?string
    {
        if (self::isRouteAction($action)) return self::ACTION_TOOL;
        foreach (self::workflows() as $tool => $w) {
            if (($w['action'] ?? null) === $action || ($w['selection']['action'] ?? null) === $action) return $tool;
        }
        return null;
    }

    /** The action of a workflow's "Use this purchase order?" card, which picks the order and saves nothing. */
    public static function selectionAction(string $tool): string
    {
        return self::workflow($tool)['selection']['action'] ?? throw new \LogicException("$tool has no selection in workflows.json.");
    }

    public static function isSelection(string $action): bool
    {
        $tool = self::toolFor($action);
        return $tool !== null && (self::workflow($tool)['selection']['action'] ?? null) === $action;
    }

    public static function isConversation(string $tool): bool
    {
        return (self::workflow($tool)['kind'] ?? null) === 'conversation';
    }

    /** A single-card purchase action handled by PurchaseAssistant. */
    public static function isAssistant(string $tool): bool
    {
        return (self::workflow($tool)['executor'] ?? null) === 'purchase_assistant';
    }

    /** Tools whose confirmation runs through the purchase workflow state: conversations and single-card actions. */
    public static function isWorkflowTool(string $tool): bool
    {
        return self::isConversation($tool) || self::isSingleCard($tool);
    }

    /** A tool whose approval is one card, not a conversation of questions. */
    public static function isSingleCard(string $tool): bool
    {
        return self::isAssistant($tool) || $tool === self::ACTION_TOOL || $tool === 'start_milling';
    }

    public static function isWorkflowAction(string $action): bool
    {
        $tool = self::toolFor($action);
        return $tool !== null && self::isWorkflowTool($tool);
    }

    public static function isAssistantAction(string $action): bool
    {
        $tool = self::toolFor($action);
        return $tool !== null && self::isAssistant($tool);
    }

    public static function phrase(string $action): ?string
    {
        if (self::isRouteAction($action)) return self::actions()[$action]['approval_phrase'];
        $tool = self::toolFor($action);
        if ($tool === null) return null;
        $w = self::workflow($tool);
        return self::isSelection($action) ? $w['selection']['approval_phrase'] : ($w['approval_phrase'] ?? null);
    }

    /** @return string[] every approval phrase */
    public static function phrases(): array
    {
        return [...array_values(array_filter(array_map(fn($w) => $w['approval_phrase'] ?? null, self::workflows()))),
            ...array_column(array_column(self::workflows(), 'selection'), 'approval_phrase'),
            ...array_column(self::actions(), 'approval_phrase')];
    }

    /** Roles besides owner and super_admin that may confirm an action. Null when the action is unknown. */
    public static function roles(string $action): ?array
    {
        if (self::isRouteAction($action)) return self::actions()[$action]['roles'];
        $tool = self::toolFor($action);
        return $tool ? (self::workflow($tool)['roles'] ?? null) : null;
    }

    public static function stage(string $tool): ?string
    {
        if ($tool === 'read_data') return 'reporting';
        return self::workflow($tool)['stage'] ?? null;
    }

    // ── Fields, questions and checks ─────────────────────────────────────────

    public static function label(string $tool, string $field): string
    {
        return self::field($tool, $field)['label'] ?? ucfirst(str_replace('_', ' ', $field));
    }

    /** @return string[] fields the user may skip */
    public static function optional(string $tool): array
    {
        return array_keys(array_filter(self::workflow($tool)['fields'] ?? [], fn($f) => !empty($f['optional'])));
    }

    /** The question for a field, with {placeholders} filled in. */
    public static function ask(string $tool, string $field, array $vars = [], ?string $variant = null): string
    {
        $f = self::field($tool, $field);
        $ask = ($variant ? ($f["ask_$variant"] ?? null) : null) ?? $f['ask'] ?? throw new \LogicException("No question for $tool.$field in workflows.json.");
        return preg_replace_callback('/\{(\w+)\}/', fn($m) => (string)($vars[$m[1]] ?? $m[0]), $ask);
    }

    /** Uppercase letters and digits only, for codes the user may spell out. */
    public static function code(string $value): string
    {
        return strtoupper(preg_replace('/[^\p{L}\p{N}]/u', '', $value));
    }

    /** Null when the value fits the field's format, otherwise what to ask the user. */
    public static function problem(string $tool, string $field, mixed $value): ?string
    {
        $f = self::field($tool, $field);
        if (!$f || $value === null || $value === '') return null;
        if (isset($f['enum']) && !in_array($value, $f['enum'], true)) {
            return 'Choose ' . implode(', ', $f['enum']) . ' for ' . mb_strtolower($f['label']) . '.';
        }
        $subject = !empty($f['code']) ? self::code((string)$value) : trim((string)$value);
        if (isset($f['pattern']) && is_scalar($value) && !preg_match('/' . $f['pattern'] . '/uD', $subject)) {
            return "That does not look like a valid {$f['label']}." . (isset($f['format']) ? ' ' . strtok($f['format'], '.') . '.' : '');
        }
        if (is_numeric($value) && ((isset($f['min']) && $value < $f['min']) || (isset($f['max']) && $value > $f['max']))) {
            return "Enter a {$f['label']} between " . ($f['min'] ?? 0) . ' and ' . ($f['max'] ?? '…') . '.';
        }
        return null;
    }

    // ── Tool schemas for the model ───────────────────────────────────────────

    /** Every agent tool, in metadata order: workflows and actions, then the two read tools. */
    /** @param ?\Closure $can (array $roles): bool — when given, tools and ERP actions the user's role may not use are left out. */
    public static function tools(?string $kind = null, ?string $executor = null, ?\Closure $can = null): array
    {
        $out = [];
        foreach (self::workflows() as $name => $w) {
            if ($kind !== null && $w['kind'] !== $kind) continue;
            if ($executor !== null && ($w['executor'] ?? null) !== $executor) continue;
            if ($can !== null && isset($w['roles']) && !$can($w['roles'])) continue;
            $out[] = self::tool($name);
        }
        if ($kind === null && $executor === null) {
            $actions = $can === null ? self::actions() : array_filter(self::actions(), fn($a) => $can($a['roles']));
            if ($actions) $out[] = self::actionTool($actions);
            $out[] = RecordFinder::tool();
            $out[] = self::readTool($can);
            $out[] = Screens::tool();
        }
        return $out;
    }

    public static function tool(string $name): array
    {
        $w = self::workflow($name) ?? throw new HttpError("Unknown agent tool $name.", 422);
        $props = [];
        foreach ($w['fields'] as $key => $f) $props[$key] = self::property($name, $key, $f);
        $description = $w['description'];
        if ($w['kind'] === 'conversation') {
            if ($optional = self::optional($name)) {
                $props['skip'] = ['type' => 'array', 'items' => ['type' => 'string', 'enum' => $optional],
                    'description' => 'Optional fields the user explicitly asked to skip in this turn.'];
            }
            $props['start_new'] = ['type' => 'string', 'enum' => ['yes'],
                'description' => 'yes only when the user explicitly starts another record instead of continuing the current draft.'];
            $description .= ' Send only values the user stated; never guess a value.';
        }
        $schema = ['type' => 'object', 'properties' => $props];
        if (!empty($w['required'])) $schema['required'] = $w['required'];
        return ['name' => $name, 'description' => $description, 'schema' => $schema];
    }

    private static function property(string $tool, string $key, array $f): array
    {
        $text = trim(($f['description'] ?? $f['label']) . (isset($f['format']) ? ' Format: ' . $f['format'] : ''));
        if (!empty($f['optional'])) $text .= ' Optional: the user may skip it.';
        foreach ($f['when'] ?? [] as $other => $value) $text .= " Only when $other is $value.";
        $p = match ($f['type']) {
            'delivery_plans' => PurchaseDeliverySchedule::planListSchema(),
            'integer_list' => ['type' => 'array', 'items' => ['type' => 'integer']],
            default => ['type' => $f['type']],
        };
        if (isset($f['enum'])) $p['enum'] = $f['enum'];
        $p['description'] = isset($p['description']) ? $p['description'] . ' ' . $text : $text;
        return $p;
    }

    /** draft_erp_action: one tool, an action enum and every action's fields, each saying which actions use it. */
    public static function actionTool(?array $actions = null): array
    {
        $actions ??= self::actions();
        $props = [];
        $catalogue = [];
        foreach ($actions as $action => $a) {
            $required = array_keys(array_filter($a['fields'], fn($f) => !empty($f['required'])));
            $catalogue[] = "$action: {$a['description']} Needs " . implode(', ', $required)
                . (isset($a['any_of']) ? ' and one of ' . implode('/', $a['any_of'][0]) : '') . '.';
            foreach ($a['fields'] as $key => $f) {
                if (!isset($props[$key])) {
                    $props[$key] = ['type' => $f['type'] === 'date' ? 'string' : $f['type'],
                        'description' => $f['description'] . ($f['type'] === 'date' ? ' Format YYYY-MM-DD.' : ''), 'used_by' => []];
                }
                $props[$key]['used_by'][] = $action;
            }
        }
        foreach ($props as $key => $p) {
            $props[$key] = ['type' => $p['type'], 'description' => $p['description'] . ' For ' . implode(', ', $p['used_by']) . '.'];
        }
        return ['name' => self::ACTION_TOOL,
            'description' => 'Prepare an ERP entry for the user to approve on a card. Send the action and the values the user stated; names are matched by the ERP. Actions: ' . implode(' ', $catalogue),
            'schema' => ['type' => 'object', 'properties' => ['action' => ['type' => 'string', 'enum' => array_keys($actions)]] + $props,
                'required' => ['action']]];
    }

    /** Roles permitted to read a catalogued dataset (null = any staff role with agent access). */
    public static function datasetRoles(array $d): ?array
    {
        if (isset($d['roles']) && is_array($d['roles'])) return $d['roles'];
        if (!empty($d['route'])) {
            $sample = str_replace(['{id}', '{kind}'], ['1', $d['kinds'][0] ?? 'x'], (string)$d['route']);
            $routeRoles = Router::app()->roles('GET', $sample);
            if (is_array($routeRoles) && $routeRoles !== []) {
                return array_values(array_unique([...$routeRoles, 'owner', 'super_admin']));
            }
            if ($routeRoles === null) return ['owner', 'manager', 'accountant', 'mill', 'store'];
        }
        return null;
    }

    /** read_data: the builtin datasets and every catalogued screen the signed-in user may read. */
    public static function readTool(?\Closure $can = null): array
    {
        $catalogue = [];
        $used = [];
        $allowed = [];
        foreach (self::datasets() as $key => $d) {
            if ($can !== null && ($roles = self::datasetRoles($d)) !== null && !$can($roles)) continue;
            $allowed[] = $key;
            $params = $d['params'] ?? [];
            $used = [...$used, ...$params];
            $catalogue[] = "$key: {$d['description']}" . ($params ? ' [' . implode(', ', $params) . ']' : '')
                . (isset($d['kinds']) ? ' kind: ' . implode('|', $d['kinds']) . '.' : '');
        }
        $filters = [];
        foreach (array_unique($used) as $param) {
            $def = self::all()['entities']['params'][$param];
            $filters[$param] = ['type' => $def['type'] === 'integer' ? 'integer' : 'string', 'description' => $def['description']];
        }
        return ['name' => 'read_data',
            'description' => 'Read ERP data as the signed-in user, with the same access as the screens. Use find_records to find a record by name first, then read it by id. Datasets: ' . implode(' ', $catalogue)
                . ' ' . Views::help($can),
            'schema' => ['type' => 'object', 'properties' => [
                'dataset' => ['type' => 'string', 'enum' => $allowed],
                'filters' => ['type' => 'object', 'properties' => $filters, 'description' => 'Only the parameters listed for the dataset.'],
                'show' => Views::showSchema(),
                'view_id' => ['type' => 'string', 'description' => 'To change a chart already on screen (mark a row, switch measure or kind): its view_id, with show.'],
            ], 'required' => ['dataset']]];
    }

    // ── Word list ────────────────────────────────────────────────────────────

    /** "yes" or "no" for an approval word in any supported language, otherwise the trimmed lower-case words. */
    public static function approval(string $words): string
    {
        $raw = mb_strtolower(trim(preg_replace('/\s+/u', ' ', $words)));
        if (self::isInterrogative($raw)) return $raw;
        $clean = rtrim($raw, '.!, ');
        $g = self::glossary()['approval'];
        foreach (['yes', 'no'] as $answer) {
            if (self::madeOf($clean, $g[$answer], $g['filler'] ?? [])) return $answer;
        }
        return $clean;
    }

    /** True when raw text looks like a question or uncertain check ("correct ah?", "சரி?", "confirm?", "ok?"). */
    public static function isInterrogative(string $raw): bool
    {
        if ($raw === '') return false;
        if (str_contains($raw, '?') || str_contains($raw, '？')) return true;
        $trimmed = rtrim(mb_strtolower(trim(preg_replace('/\s+/u', ' ', $raw))), '.!, ');
        if ($trimmed === '') return false;
        if (preg_match('/(?:^|[\s,\-])(?:ah|aa|aah|eh|oh|va|vaa|la|laa|ஆ|ஓ|யா|வா)$/u', $trimmed)) return true;
        return (bool)preg_match(
            '/(?<![\p{L}\p{N}\p{M}])(?:what|why|how|when|which|whether|maybe|perhaps|doubt|unsure|wait|check|shall|should|can|could|would|will|is|are|do|did|'
            . 'enna|epdi|eppadi|yen|yaen|pannalama|pannalaama|seiyalama|seriya|sariya|seriyaa|sariyaa|okva|okvaa|correcta|correctaa|confirma|confirmaa|'
            . 'aamaava|aamava|illaiya|illaya|vendama|vendaama|என்ன|எப்படி|ஏன்|சரியா|சரிஆ|ஓகேயா|கரெக்டா|ஆமாவா|வேண்டாமா|இல்லையா|பண்ணலாமா|செய்யலாமா|உறுதியா)(?![\p{L}\p{N}\p{M}])|'
            . '(?<![\p{L}\p{N}\p{M}])(?:not\s+sure|hold\s+on)(?![\p{L}\p{N}\p{M}])/u',
            $trimmed
        );
    }

    /** True when the action is financial, external (email), supplier creation, or an evidence waiver. */
    public static function isHighRisk(string $action, ?array $payload = null): bool
    {
        if (in_array($action, self::HIGH_RISK_ACTIONS, true)) return true;
        return $action === 'review_arrival_quality' && !empty($payload['send_supplier_email']);
    }

    /** True when an approval utterance consists solely of casual/acknowledgement words (e.g. "ok", "seri", "correct"). */
    public static function isCasualApproval(string $words): bool
    {
        $raw = mb_strtolower(trim(preg_replace('/\s+/u', ' ', $words)));
        if (self::isInterrogative($raw)) return false;
        $clean = rtrim($raw, '.!, ');
        $g = self::glossary()['approval'];
        $casual = $g['casual'] ?? [];
        return $casual !== [] && self::madeOf($clean, $casual, $g['filler'] ?? []);
    }

    /**
     * Evaluates an approval utterance against a specific action, enforcing both interrogative rejection and the
     * explicit-confirmation requirement for high-risk actions.
     * @return array{decision: 'yes'|'no'|'phrase'|null, rejected_casual: bool, phrase: ?string}
     */
    public static function evaluateApproval(string $text, string $action, ?array $payload = null): array
    {
        $norm = self::approval($text);
        $phrase = $action !== '' ? self::phrase($action) : null;
        if ($norm === 'no') return ['decision' => 'no', 'rejected_casual' => false, 'phrase' => $phrase];
        if ($phrase !== null && $norm === $phrase) return ['decision' => 'phrase', 'rejected_casual' => false, 'phrase' => $phrase];
        if ($norm === 'yes') {
            if ($action !== '' && self::isHighRisk($action, $payload) && self::isCasualApproval($text)) {
                return ['decision' => null, 'rejected_casual' => true, 'phrase' => $phrase];
            }
            return ['decision' => 'yes', 'rejected_casual' => false, 'phrase' => $phrase];
        }
        return ['decision' => null, 'rejected_casual' => false, 'phrase' => $phrase];
    }

    /**
     * True when a short reply is made only of phrases from the list ("seri", "yes correct", "ok seri please"), in any
     * order and repeated, plus filler words. The browser's approvalWords() in liveVoice.ts applies the same rule.
     */
    private static function madeOf(string $words, array $phrases, array $filler): bool
    {
        $tokens = preg_split('/[\s,.!?]+/u', $words, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        if (!$tokens || count($tokens) > 6) return false;
        $lists = array_map(fn($p) => preg_split('/\s+/u', mb_strtolower(trim((string)$p)), -1, PREG_SPLIT_NO_EMPTY), $phrases);
        $filler = array_map('mb_strtolower', $filler);
        // $reach[$i]: null when the first $i words cannot be split, otherwise whether a real phrase was used.
        $reach = array_fill(0, count($tokens) + 1, null);
        $reach[0] = false;
        foreach ($tokens as $i => $token) {
            if ($reach[$i] === null) continue;
            if (in_array($token, $filler, true)) $reach[$i + 1] = $reach[$i + 1] || $reach[$i];
            foreach ($lists as $list) {
                if ($list && array_slice($tokens, $i, count($list)) === $list) $reach[$i + count($list)] = true;
            }
        }
        return $reach[count($tokens)] === true;
    }

    /**
     * The sentences of an agent turn that claim work was done: "saved" (needs a saved confirmation in that turn) and
     * "changed" (needs a tool call). A sentence with a "not" word (a question, future, "not yet", "illa") claims nothing.
     * The browser's claims() in liveVoice.ts applies the same rule.
     * @return array{saved: string[], changed: string[]}
     */
    public static function claims(string $text): array
    {
        $g = self::glossary()['claims'];
        $out = ['saved' => [], 'changed' => []];
        foreach (preg_split('/(?<=[.!?।\n])\s*/u', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $sentence) {
            if (in_array('?', $g['not'], true) && str_contains($sentence, '?')) continue;
            // Split each sentence by contrast conjunctions first so "Once you confirm, it is saved" propagates the
            // conditional across commas while "Shortage illa, payment save panniten" or "Shortage illa aana save panniten"
            // isolates negation to its own clause.
            foreach (preg_split('/\s+(?:but|however|aana|ana|aanaa|ஆனால்)\s+/iu', $sentence, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $segment) {
                $conditional = false;
                // Also split right after Tamil post-negation particles when another clause follows without punctuation
                // ("shortage illa payment save panniten" -> "shortage illa, payment save panniten").
                $segment = (string)preg_replace('/(?<![\pL\pN])(illa|illai|illaye|vendam|venda|இல்லை|இல்ல|வேண்டாம்)(?![\pL\pN])\s+(?=\S)/iu', '$1, ', $segment);
                foreach (preg_split('/\s*[,;]\s*/u', $segment, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $clause) {
                    if ($conditional) continue;
                    $flat = ' ' . trim(preg_replace("/[^\\pL\\pN\\pM']+/u", ' ', mb_strtolower($clause))) . ' ';
                    if (trim($flat) === '') continue;
                    foreach (['once', 'if you', 'after you', 'when you', 'before'] as $condWord) {
                        if (str_contains($flat, " $condWord ")) { $conditional = true; continue 2; }
                    }
                    foreach ($g['not'] as $word) {
                        $word = mb_strtolower(trim((string)$word));
                        if ($word !== '' && $word !== '?' && str_contains($flat, " $word ")) continue 2;
                    }
                    foreach (['saved', 'changed'] as $kind) foreach ($g[$kind] as $word) {
                        if (str_contains($flat, ' ' . mb_strtolower((string)$word) . ' ')) { $out[$kind][] = trim($clause); continue 3; }
                    }
                }
            }
        }
        return $out;
    }

    /**
     * A regex for any of these words as a whole word, allowing a Tanglish or Tamil case ending ("thenila", "credit-la",
     * "தேனியில்"). Used to read delivery and payment terms.
     */
    public static function termPattern(array $words): string
    {
        $endings = self::alternation(self::glossary()['case_endings'] ?? []);
        return '(?<![\\pL\\pN])(?:' . self::alternation($words) . ')(?:-?(?:' . $endings . '))?(?![\\pL\\pN])';
    }

    /** True when a term from these words is cancelled: "no advance" (English, before) or "advance illa" (Tamil, after). */
    public static function negated(array $words, string $text): bool
    {
        $n = self::glossary()['negation'];
        $term = self::termPattern($words);
        return (bool)preg_match('/(?<![\\pL\\pN])(?:' . self::alternation($n['before']) . ')\\s+(?:(?:a|an|the|on)\\s+)?' . $term
            . '|' . $term . '\\s+(?:' . self::alternation($n['after']) . ')(?![\\pL\\pN])/u', mb_strtolower($text));
    }

    /** True when the whole reply only says to skip (never on an interrogative like "no?" or "skip?"). */
    public static function isSkip(string $words): bool
    {
        if (self::isInterrogative($words)) return false;
        $words = mb_strtolower(trim($words, " \t\r\n.!?,"));
        return in_array($words, self::glossary()['skip'], true) || self::approval($words) === 'no';
    }

    /** Regex alternation for a list of words, longest first. */
    public static function alternation(array $words): string
    {
        usort($words, fn($a, $b) => mb_strlen($b) <=> mb_strlen($a));
        return implode('|', array_map(fn($w) => str_replace(' ', '\s+', preg_quote(mb_strtolower($w), '/')), $words));
    }

    /** Words for a glossary entry such as ['delivery', 'theni']. */
    public static function words(string ...$path): array
    {
        $node = self::glossary();
        foreach ($path as $key) $node = $node[$key] ?? [];
        return array_values($node);
    }

    /** The field a user names, by label or synonym. */
    public static function namedField(string $tool, string $words, ?array $among = null): ?string
    {
        $words = mb_strtolower(trim($words));
        foreach (self::workflow($tool)['fields'] ?? [] as $key => $f) {
            if ($among !== null && !in_array($key, $among, true)) continue;
            $names = [mb_strtolower($f['label']), str_replace('_', ' ', $key), ...array_map('mb_strtolower', array_is_list($f['synonyms'] ?? []) ? ($f['synonyms'] ?? []) : [])];
            if (preg_match('/(?<![\p{L}\p{N}])(?:' . self::alternation($names) . ')(?![\p{L}\p{N}])/u', $words)) return $key;
        }
        return null;
    }

    /** Spoken digits and tens in English, Tamil and Tanglish written as numerals: "nine eight double four" → "9 8 44". */
    public static function spoken(string $text): string
    {
        $words = self::numberWords();
        $tokens = preg_split('/\s+/u', mb_strtolower(trim($text)), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $out = [];
        $n = null; // the number being read: total so far, current group, the kind of the last word, decimal digits
        $flush = function () use (&$n, &$out): void {
            if ($n === null) return;
            $value = $n['total'] + $n['current'];
            $out[] = $n['decimal'] !== null && $n['decimal'] !== ''
                ? rtrim(rtrim(number_format($value + (float)('0.' . $n['decimal']), strlen($n['decimal']), '.', ''), '0'), '.')
                : (fmod($value, 1.0) === 0.0 ? (string)(int)$value : (string)$value);
            $n = null;
        };
        $unitWords = self::unitWords();
        for ($i = 0; $i < count($tokens); $i++) {
            $raw = $tokens[$i];
            $t = trim($raw, '.,!?');
            $next = trim($tokens[$i + 1] ?? '', '.,!?');
            $afterNext = trim($tokens[$i + 2] ?? '', '.,!?');
            if (($t === 'double' || $t === 'triple') && ($words[$next][1] ?? null) === 'digit') {
                $flush();
                $out[] = str_repeat((string)(int)$words[$next][0], $t === 'double' ? 2 : 3);
                $i++;
                continue;
            }
            if ($n !== null && $n['decimal'] !== null && preg_match('/^\d+$/', $t)) {
                $n['decimal'] .= $t;
                continue;
            }
            $word = $words[$t] ?? (preg_match('/^\d+(?:\.\d+)?$/', str_replace(',', '', $t)) ? [(float)str_replace(',', '', $t), 'written'] : null);
            // A written figure stays as written (a phone group "00001", "90.50") unless a hundred, thousand, lakh, or
            // decimal "point" + digit follows it ("2 aayiram", "1.5 lakh", "25 point anju").
            if ($word !== null && $word[1] === 'written') {
                $nextKind = $words[$next][1] ?? null;
                $afterNextIsDigit = $afterNext !== '' && ((($words[$afterNext][1] ?? null) === 'digit') || preg_match('/^\d+$/', $afterNext));
                if (!in_array($nextKind, ['hundred', 'scale'], true) && !($nextKind === 'point' && $afterNextIsDigit)) {
                    $flush();
                    $out[] = $raw;
                    continue;
                }
                $word[1] = 'numeral';
            }
            // "oru" / "a" is a number before a hundred/scale ("oru lakh") or a measure unit ("oru ton", "ஒரு டன்", "a ton").
            $isUnitAfterOru = ($t === 'oru' || $t === 'ஒரு') && in_array($next, $unitWords, true);
            $isUnitAfterA = $t === 'a' && in_array($next, ['ton', 'tons', 'tonne', 'tonnes', 'mt', 'quintal', 'quintals', 'qtl'], true);
            if ($word !== null && $word[1] === 'one' && !in_array($words[$next][1] ?? null, ['hundred', 'scale'], true) && !$isUnitAfterOru && !$isUnitAfterA) $word = null;
            if ($word === null) { $flush(); $out[] = $raw; continue; }
            [$value, $kind] = $word;
            if ($n !== null && $n['decimal'] !== null) {
                if ($kind === 'digit') { $n['decimal'] .= (string)(int)$value; continue; }
                if ($kind === 'scale') { $n['current'] += (float)('0.' . $n['decimal']); $n['decimal'] = null; }
                else $flush();
            }
            $last = $n['last'] ?? null;
            switch ($kind) {
                case 'point':
                    $nextIsDigit = $next !== '' && ((($words[$next][1] ?? null) === 'digit') || preg_match('/^\d+$/', $next));
                    if ($n === null || !$nextIsDigit) { $flush(); $out[] = $raw; break; }
                    $n['decimal'] = '';
                    break;
                case 'hundred':
                    $n ??= ['total' => 0, 'current' => 0, 'last' => null, 'decimal' => null];
                    $n['current'] = ($n['current'] > 0 ? $n['current'] : 1) * 100;
                    $n['last'] = 'hundreds';
                    break;
                case 'scale':
                    $n ??= ['total' => 0, 'current' => 0, 'last' => null, 'decimal' => null];
                    $n['total'] += ($n['current'] > 0 ? $n['current'] : 1) * $value;
                    $n['current'] = 0;
                    $n['last'] = 'scale';
                    break;
                default:
                    // A digit after a digit, or any figure after a figure of the same size, starts a new number: digits
                    // said one by one (a phone number) stay separate, "twenty five" and "nooru anju" join.
                    $joins = match ($kind) {
                        'digit', 'one' => in_array($last, [null, 'ten', 'hundreds', 'scale'], true),
                        'teen', 'ten' => in_array($last, [null, 'hundreds', 'scale'], true),
                        'hundreds' => in_array($last, [null, 'scale'], true),
                        default => in_array($last, [null, 'scale'], true), // a written figure: "2 aayiram"
                    };
                    if ($n !== null && !$joins) $flush();
                    $n ??= ['total' => 0, 'current' => 0, 'last' => null, 'decimal' => null];
                    $n['current'] += $value;
                    $n['last'] = $kind === 'one' ? 'digit' : $kind;
            }
        }
        $flush();
        return implode(' ', $out);
    }

    /** Every number word in the glossary: word => [value, kind]. */
    private static function numberWords(): array
    {
        static $words = null;
        if ($words !== null) return $words;
        $g = self::glossary();
        $words = [];
        foreach ($g['spoken_digits'] as $n => $list) foreach ($list as $w) $words[mb_strtolower($w)] = [(float)$n, 'digit'];
        foreach ($g['spoken_tens'] as $n => $list) foreach ($list as $w) $words[mb_strtolower($w)] = [(float)$n, (int)$n < 20 ? 'teen' : 'ten'];
        $numbers = $g['spoken_numbers'];
        foreach ($numbers['hundred'] as $w) $words[mb_strtolower($w)] = [100.0, 'hundred'];
        foreach ($numbers['hundreds'] as $n => $list) foreach ($list as $w) $words[mb_strtolower($w)] = [(float)$n, 'hundreds'];
        foreach ($numbers['scales'] as $n => $list) foreach ($list as $w) $words[mb_strtolower($w)] = [(float)$n, 'scale'];
        foreach ($numbers['point'] as $w) $words[mb_strtolower($w)] = [0.0, 'point'];
        foreach ($numbers['halves'] ?? [] as $n => $list) foreach ($list as $w) $words[mb_strtolower($w)] = [(float)$n, 'numeral'];
        foreach ($numbers['one'] as $w) $words[mb_strtolower($w)] ??= [1.0, 'one'];
        return $words;
    }

    /** Single-word quantity and currency units where leading "oru" means "1". */
    private static function unitWords(): array
    {
        static $u = null;
        if ($u !== null) return $u;
        $u = ['rs', 'inr', 'rupee', 'rupees', 'rubai', 'rooba', 'ரூபாய்'];
        foreach (self::glossary()['units']['quantity'] ?? [] as $list) {
            foreach ($list as $w) {
                $w = mb_strtolower(trim((string)$w));
                if ($w !== '' && !str_contains($w, ' ')) $u[] = $w;
            }
        }
        return $u = array_values(array_unique($u));
    }

    /** Whether a value appears in what the user said, allowing spoken digits and spelled-out codes. */
    public static function heard(string $value, string $words): bool
    {
        $value = self::code($value);
        if ($value === '') return true;
        return str_contains(self::code($words), $value) || str_contains(self::code(self::spoken($words)), $value);
    }

    /**
     * Reads a spoken date in English, Tamil or Tanglish into YYYY-MM-DD: "innaiku", "naalaiku", "nethu",
     * "december padhinanju", "15 dec", "பதினைந்து டிசம்பர்", "15-12-2026" or "2026-12-15".
     * When a spoken month+day without an explicit year falls in the past relative to $today:
     * returns null unless $preferFuture is true (in which case it resolves to the next year).
     */
    public static function spokenDate(string $text, ?string $today = null, bool $preferFuture = false): ?string
    {
        $info = self::spokenDateInfo($text, $today);
        if ($info === null) return null;
        if (!empty($info['ambiguous'])) return $preferFuture ? ($info['next_year_date'] ?? null) : null;
        return $info['date'] ?? null;
    }

    /**
     * Structured spoken date parser. Returns null when not a date, or:
     * ['date' => ?string, 'explicit_year' => bool, 'ambiguous' => bool, 'past' => bool,
     *  'past_date' => ?string, 'next_year_date' => ?string]
     */
    public static function spokenDateInfo(string $text, ?string $today = null): ?array
    {
        $base = $today ?? date('Y-m-d');
        $raw = trim(rtrim(trim($text), '.!?,'));
        if ($raw === '') return null;
        if (preg_match('/^(\d{4})-(\d{1,2})-(\d{1,2})$/D', $raw, $m) && checkdate((int)$m[2], (int)$m[3], (int)$m[1])) {
            $d = sprintf('%04d-%02d-%02d', (int)$m[1], (int)$m[2], (int)$m[3]);
            return ['date' => $d, 'explicit_year' => true, 'ambiguous' => false, 'past' => $d < $base];
        }
        if (preg_match('/^(\d{1,2})[\/\-.](\d{1,2})[\/\-.](\d{4})$/D', $raw, $m) && checkdate((int)$m[2], (int)$m[1], (int)$m[3])) {
            $d = sprintf('%04d-%02d-%02d', (int)$m[3], (int)$m[2], (int)$m[1]);
            return ['date' => $d, 'explicit_year' => true, 'ambiguous' => false, 'past' => $d < $base];
        }
        $g = self::glossary()['spoken_dates'] ?? [];
        $flat = mb_strtolower(preg_replace('/\s+/u', ' ', $raw));
        foreach ($g['relative'] ?? [] as $offset => $phrases) {
            foreach ($phrases as $p) {
                $q = mb_strtolower((string)$p);
                if ($flat === $q || preg_match('/^' . preg_quote($q, '/') . '(?:\s+(?:morning|evening|kaalai|maalai))?$/u', $flat)) {
                    $dt = (new \DateTimeImmutable($base))->modify(((int)$offset >= 0 ? '+' : '') . (int)$offset . ' days');
                    $d = $dt->format('Y-m-d');
                    return ['date' => $d, 'explicit_year' => true, 'ambiguous' => false, 'past' => $d < $base];
                }
            }
        }
        // Spoken day + month or month + day ("december padhinanju", "15th dec", "பதினைந்து டிசம்பர் 2026").
        $spoken = self::spoken($flat);
        $spoken = preg_replace('/(?<=\d)(?:st|nd|rd|th)\b/u', '', $spoken);
        $spoken = preg_replace('/(?<![\pL\pN])(?:thethi|thedhi|aam|am|தேதி|ஆம்)(?![\pL\pN])/u', ' ', $spoken);
        $spoken = trim(preg_replace('/[\s,]+/u', ' ', (string)$spoken));
        $monthMap = [];
        foreach ($g['months'] ?? [] as $num => $names) {
            foreach ($names as $name) $monthMap[mb_strtolower((string)$name)] = (int)$num;
        }
        if (!$monthMap) return null;
        $mAlt = self::alternation(array_keys($monthMap));
        $yearNow = (int)substr($base, 0, 4);
        $day = $mon = 0;
        $explicitYr = null;
        if (preg_match('/(?<![\pL\pN])(\d{1,2})\s+(' . $mAlt . ')(?:\s+(\d{4}))?(?![\pL\pN])/u', $spoken, $m)) {
            [$day, $mon, $explicitYr] = [(int)$m[1], $monthMap[$m[2]] ?? 0, isset($m[3]) ? (int)$m[3] : null];
        } elseif (preg_match('/(?<![\pL\pN])(' . $mAlt . ')\s+(\d{1,2})(?:\s+(\d{4}))?(?![\pL\pN])/u', $spoken, $m)) {
            [$mon, $day, $explicitYr] = [$monthMap[$m[1]] ?? 0, (int)$m[2], isset($m[3]) ? (int)$m[3] : null];
        }
        if (!$mon) return null;
        if ($explicitYr !== null) {
            if (!checkdate($mon, $day, $explicitYr)) return null;
            $d = sprintf('%04d-%02d-%02d', $explicitYr, $mon, $day);
            return ['date' => $d, 'explicit_year' => true, 'ambiguous' => false, 'past' => $d < $base];
        }
        $nextValid = null;
        for ($y = $yearNow + 1; $y <= $yearNow + 4; $y++) {
            if (checkdate($mon, $day, $y)) { $nextValid = sprintf('%04d-%02d-%02d', $y, $mon, $day); break; }
        }
        if (!checkdate($mon, $day, $yearNow)) {
            return $nextValid ? ['date' => $nextValid, 'explicit_year' => false, 'ambiguous' => false, 'past' => false] : null;
        }
        $d = sprintf('%04d-%02d-%02d', $yearNow, $mon, $day);
        if ($d < $base) {
            return ['date' => null, 'past_date' => $d, 'next_year_date' => $nextValid, 'explicit_year' => false, 'ambiguous' => true, 'past' => true];
        }
        return ['date' => $d, 'explicit_year' => false, 'ambiguous' => false, 'past' => false];
    }

    // ── Checks for an edit ───────────────────────────────────────────────────

    /** @return string[] problems in the metadata files; empty when they are consistent with the code. */
    public static function check(): array
    {
        try {
            self::reload();
            return self::problems(self::all());
        } catch (\Throwable $e) {
            return ['Metadata files could not be read: ' . $e->getMessage()];
        }
    }

    /** @return string[] problems in a metadata set (the files, or an edited copy in a test) */
    public static function problems(array $all): array
    {
        $problems = [];
        $phrases = [];
        $actions = [];
        foreach ($all['workflows']['workflows'] ?? [] as $tool => $w) {
            $at = "workflows.$tool";
            if (!preg_match('/^[a-z][a-z_]{2,40}$/', $tool)) $problems[] = "$at: tool names use lower case and underscores.";
            if (!in_array($w['kind'] ?? null, self::KINDS, true)) { $problems[] = "$at: kind must be one of " . implode(', ', self::KINDS) . '.'; continue; }
            foreach (['label', 'description'] as $key) if (!is_string($w[$key] ?? null) || trim($w[$key]) === '') $problems[] = "$at: $key is required.";
            if (!is_array($w['fields'] ?? null) || !$w['fields']) $problems[] = "$at: fields are required.";
            if (isset($w['stage']) && !in_array($w['stage'], PurchaseRules::STAGES, true)) $problems[] = "$at: unknown stage {$w['stage']}.";
            if (in_array($w['kind'], ['conversation', 'action'], true)) {
                $action = $w['action'] ?? '';
                if (!$action) $problems[] = "$at: action is required.";
                elseif (isset($actions[$action])) $problems[] = "$at: action $action is also used by {$actions[$action]}.";
                $actions[$action] = $tool;
                $roles = $w['roles'] ?? null;
                if (!is_array($roles) || !$roles || array_diff($roles, self::ROLES)) $problems[] = "$at: roles must list known roles.";
                if ($w['kind'] === 'action' && !in_array($w['executor'] ?? null, self::EXECUTORS, true)) $problems[] = "$at: executor must be purchase_assistant or agent.";
                $phrase = $w['approval_phrase'] ?? null;
                if ($w['kind'] === 'conversation' || in_array($w['executor'] ?? null, ['purchase_assistant', 'agent'], true)) {
                    if (!is_string($phrase) || $phrase !== mb_strtolower($phrase) || !str_starts_with($phrase, 'confirm ')) {
                        $problems[] = "$at: approval_phrase must be lower case and start with confirm.";
                    } elseif (isset($phrases[$phrase])) {
                        $problems[] = "$at: approval phrase \"$phrase\" is also used by {$phrases[$phrase]}.";
                    } else {
                        $phrases[$phrase] = $tool;
                    }
                }
            }
            if (isset($w['selection'])) {
                [$pick, $phrase] = [$w['selection']['action'] ?? '', $w['selection']['approval_phrase'] ?? ''];
                if ($w['kind'] !== 'conversation' || !isset($w['fields']['ref_no'])) $problems[] = "$at.selection: only a conversation with a ref_no field can pick an order.";
                if (!is_string($pick) || !str_starts_with($pick, 'select_')) $problems[] = "$at.selection: action must start with select_.";
                elseif (isset($actions[$pick])) $problems[] = "$at.selection: action $pick is also used by {$actions[$pick]}.";
                else $actions[$pick] = $tool;
                if (!is_string($phrase) || $phrase !== mb_strtolower($phrase) || !str_starts_with($phrase, 'confirm ')) {
                    $problems[] = "$at.selection: approval_phrase must be lower case and start with confirm.";
                } elseif (isset($phrases[$phrase])) {
                    $problems[] = "$at.selection: approval phrase \"$phrase\" is also used by {$phrases[$phrase]}.";
                } else {
                    $phrases[$phrase] = $tool;
                }
            }
            foreach ($w['required'] ?? [] as $req) if (!isset($w['fields'][$req])) $problems[] = "$at: required field $req is not defined.";
            foreach ($w['fields'] ?? [] as $key => $f) {
                $fa = "$at.fields.$key";
                if (!preg_match('/^[a-z][a-z_]*$/', (string)$key)) $problems[] = "$fa: field names use lower case and underscores.";
                if (!in_array($f['type'] ?? null, self::TYPES, true)) $problems[] = "$fa: type must be one of " . implode(', ', self::TYPES) . '.';
                if (!is_string($f['label'] ?? null) || $f['label'] === '') $problems[] = "$fa: label is required.";
                if (isset($f['enum']) && (!is_array($f['enum']) || !$f['enum'] || array_filter($f['enum'], fn($v) => !is_string($v) || $v === ''))) {
                    $problems[] = "$fa: enum must list text values.";
                }
                if (isset($f['pattern']) && @preg_match('/' . $f['pattern'] . '/', '') === false) $problems[] = "$fa: pattern is not a valid regular expression.";
                if (isset($f['pattern']) && !isset($f['format'])) $problems[] = "$fa: a field with a pattern needs a format the user can follow.";
                if (isset($f['ask']) && (!is_string($f['ask']) || !str_ends_with(trim($f['ask']), '?') && !str_ends_with(trim($f['ask']), '.'))) {
                    $problems[] = "$fa: ask must be a full question or instruction.";
                }
                if (!empty($f['optional']) && $w['kind'] === 'conversation' && !isset($f['ask'])) $problems[] = "$fa: an optional conversation field needs an ask.";
                foreach ($f['when'] ?? [] as $other => $value) {
                    $target = $w['fields'][$other] ?? null;
                    if (!$target) $problems[] = "$fa: when refers to unknown field $other.";
                    elseif (isset($target['enum']) && !in_array($value, $target['enum'], true)) $problems[] = "$fa: when value $value is not allowed for $other.";
                }
                if (isset($f['synonyms']) && !is_array($f['synonyms'])) $problems[] = "$fa: synonyms must be a list or a map of lists.";
            }
        }
        $actionsAll = $all['workflows']['actions'] ?? [];
        $routerForActions = Router::app();
        foreach ($actionsAll as $action => $a) {
            $at = "workflows.actions.$action";
            if (isset($actions[$action])) $problems[] = "$at: action $action is also used by {$actions[$action]}.";
            foreach (['label', 'title', 'description', 'done'] as $key) if (!is_string($a[$key] ?? null) || trim($a[$key]) === '') $problems[] = "$at: $key is required.";
            $phrase = $a['approval_phrase'] ?? null;
            if (!is_string($phrase) || $phrase !== mb_strtolower($phrase) || !str_starts_with($phrase, 'confirm ')) $problems[] = "$at: approval_phrase must be lower case and start with confirm.";
            elseif (isset($phrases[$phrase])) $problems[] = "$at: approval phrase \"$phrase\" is also used by {$phrases[$phrase]}.";
            else $phrases[$phrase] = $action;
            $roles = $a['roles'] ?? null;
            if (!is_array($roles) || !$roles || array_diff($roles, self::ROLES)) $problems[] = "$at: roles must list known roles.";
            if (!preg_match('#^(POST|PUT) (/[a-z0-9/{}_-]+)$#', (string)($a['route'] ?? ''), $route)) { $problems[] = "$at: route must be POST or PUT and a path."; continue; }
            $sample = preg_replace('/\{\w+\}/', '1', $route[2]);
            $routeRoles = $routerForActions->roles($route[1], $sample);
            if ($routeRoles === false) $problems[] = "$at: {$a['route']} is not an API route.";
            elseif (is_array($routeRoles) && is_array($roles) && array_diff($roles, $routeRoles, ['owner', 'super_admin'])) {
                $problems[] = "$at: roles " . implode(', ', array_diff($roles, $routeRoles)) . ' cannot use ' . $a['route'] . '.';
            }
            $fields = $a['fields'] ?? [];
            if (!$fields) $problems[] = "$at: fields are required.";
            foreach ($fields as $key => $f) {
                if (!in_array($f['type'] ?? null, self::ACTION_FIELD_TYPES, true)) $problems[] = "$at.fields.$key: type must be one of " . implode(', ', self::ACTION_FIELD_TYPES) . '.';
                if (isset($f['pattern']) && (@preg_match('/' . $f['pattern'] . '/', '') === false || !isset($f['format']))) $problems[] = "$at.fields.$key: a pattern must be valid and have a format.";
                foreach (['label', 'description'] as $k) if (!is_string($f[$k] ?? null) || $f[$k] === '') $problems[] = "$at.fields.$key: $k is required.";
                $resolve = $f['resolve'] ?? null;
                if ($resolve !== null && !(is_array($resolve) && count($resolve) === 1 && in_array(array_key_first($resolve), ['ledger', 'item', 'milling_batch', 'claim', 'sales_order', 'voucher', 'purchase_order', 'load', 'lorry_incident', 'batta_recommendation'], true))) {
                    $problems[] = "$at.fields.$key: resolve must be one of ledger, item, milling_batch, claim, sales_order, voucher, purchase_order, load, lorry_incident or batta_recommendation.";
                }
            }
            preg_match_all('/\{(\w+)\}/', json_encode($a['body'] ?? null) . ' ' . $route[2] . ' ' . ($a['unique_ledger'] ?? ''), $used);
            foreach (array_unique($used[1]) as $name) if (!isset($fields[$name])) $problems[] = "$at: {{$name}} is not a field.";
            preg_match_all('/\{(\w+)\}/', $route[2], $inPath);
            foreach ($inPath[1] as $name) if (empty($fields[$name]['required'])) $problems[] = "$at: path value {$name} must be required.";
            foreach ($a['any_of'] ?? [] as $group) foreach ($group as $name) if (!isset($fields[$name])) $problems[] = "$at: any_of names unknown field $name.";
        }

        // Lists that the domain code also enforces must match.
        $wf = $all['workflows']['workflows'] ?? [];
        if (($wf['draft_arrival_quality']['fields']['reason']['enum'] ?? null) !== array_keys(Claims::QUALITY)) {
            $problems[] = 'workflows.draft_arrival_quality.fields.reason.enum must match the quality claim types in Claims::QUALITY.';
        }
        foreach (['purchase_step' => 'stage', 'draft_purchase_rule' => 'stage'] as $tool => $field) {
            if (($wf[$tool]['fields'][$field]['enum'] ?? null) !== PurchaseRules::STAGES) $problems[] = "workflows.$tool.fields.$field.enum must match PurchaseRules::STAGES.";
        }
        if (($wf['draft_purchase_rule']['fields']['category']['enum'] ?? null) !== PurchaseRules::CATEGORIES) {
            $problems[] = 'workflows.draft_purchase_rule.fields.category.enum must match PurchaseRules::CATEGORIES.';
        }

        $params = $all['entities']['params'] ?? [];
        foreach ($params as $key => $p) if (!in_array($p['type'] ?? null, self::PARAM_TYPES, true)) $problems[] = "entities.params.$key: unknown type.";
        $router = Router::app();
        foreach ($all['entities']['datasets'] ?? [] as $key => $d) {
            $at = "entities.datasets.$key";
            foreach (['label', 'description'] as $k) if (!is_string($d[$k] ?? null) || $d[$k] === '') $problems[] = "$at: $k is required.";
            if (isset($d['roles']) && (!is_array($d['roles']) || !$d['roles'] || array_diff($d['roles'], self::ROLES))) {
                $problems[] = "$at: roles must list known roles.";
            }
            foreach ($d['params'] ?? [] as $p) if (!isset($params[$p])) $problems[] = "$at: parameter $p is not defined in entities.params.";
            if (!empty($d['builtin'])) {
                if (!in_array($key, DataSets::BUILTIN, true)) $problems[] = "$at: builtin dataset has no code in DataSets.";
                continue;
            }
            $route = $d['route'] ?? '';
            if (!str_starts_with($route, '/')) { $problems[] = "$at: route is required."; continue; }
            if (str_contains($route, '{id}') && !in_array('id', $d['params'] ?? [], true)) $problems[] = "$at: a route with {id} needs the id parameter.";
            if (str_contains($route, '{kind}') && (empty($d['kinds']) || !in_array('kind', $d['params'] ?? [], true))) $problems[] = "$at: a route with {kind} needs kinds and the kind parameter.";
            $sample = str_replace(['{id}', '{kind}'], ['1', $d['kinds'][0] ?? 'x'], $route);
            if (!$router->has('GET', $sample)) $problems[] = "$at: GET $route is not an API route.";
        }
        foreach (array_diff(DataSets::BUILTIN, array_keys(array_filter($all['entities']['datasets'] ?? [], fn($d) => !empty($d['builtin'])))) as $missing) {
            $problems[] = "entities.datasets.$missing: DataSets has code for it but it is not catalogued.";
        }

        foreach (['unknown', 'none'] as $list) {
            if (!is_array($all['glossary'][$list] ?? null) || !$all['glossary'][$list]) $problems[] = "glossary.$list must list words for \"$list\".";
        }
        $ag = $all['agent'] ?? [];
        $languages = $ag['reply_languages'] ?? [];
        foreach ($languages as $key => $l) {
            if (!is_string($l['label'] ?? null) || !is_string($l['instruction'] ?? null) || trim($l['instruction']) === '') $problems[] = "agent.reply_languages.$key: label and instruction are required.";
        }
        if (!isset($languages[$ag['default_reply_language'] ?? ''])) $problems[] = 'agent.default_reply_language must be one of the reply languages.';
        $voices = array_column($ag['live_voices'] ?? [], 'name');
        if (!$voices || count($voices) !== count(array_unique($voices))) $problems[] = 'agent.live_voices must list unique voice names.';
        foreach ($ag['live_voices'] ?? [] as $v) if (!preg_match('/^[A-Z][a-z]+$/', (string)($v['name'] ?? '')) || !is_string($v['style'] ?? null)) $problems[] = 'agent.live_voices: each voice needs a name and a style.';
        if (($ag['default_live_voice'] ?? null) !== '' && !in_array($ag['default_live_voice'] ?? null, $voices, true)) $problems[] = 'agent.default_live_voice must be empty or a listed voice.';
        if (!is_string($ag['greeting'] ?? null) || !str_contains($ag['greeting'], 'briefing')) $problems[] = 'agent.greeting must tell the agent to read the briefing.';
        if (!isset($all['entities']['datasets']['briefing'])) $problems[] = 'entities.datasets.briefing is required for the greeting.';
        if (!str_contains((string)($ag['documents_pending'] ?? ''), '{vehicle}') || !str_contains((string)($ag['documents_pending'] ?? ''), '{list}')) {
            $problems[] = 'agent.documents_pending must contain {vehicle} and {list}.';
        }
        $pay = $ag['payment_follow_up'] ?? [];
        foreach (['{vehicle}', '{party}', '{ref}'] as $slot) if (!str_contains((string)($pay['question'] ?? ''), $slot)) $problems[] = "agent.payment_follow_up.question must contain $slot.";
        if (!str_contains((string)($pay['balance'] ?? ''), '{amount}') || count($pay['choices'] ?? []) !== 2 || !str_contains((string)($pay['later'] ?? ''), '{ref}')) {
            $problems[] = 'agent.payment_follow_up needs balance with {amount}, two choices (record, later) and later with {ref}.';
        }
        $useOrder = $ag['lines']['use_order'] ?? [];
        foreach (['tanglish', 'tamil', 'english'] as $langKey) {
            foreach (['{ref}', '{party}'] as $slot) if (!str_contains((string)($useOrder[$langKey] ?? ''), $slot)) $problems[] = "agent.lines.use_order.$langKey must contain $slot.";
        }
        if (isset($ag['spoken_questions']) && is_array($ag['spoken_questions'])) {
            foreach ($ag['spoken_questions'] as $sKey => $entry) {
                if ($sKey === 'about') continue;
                if (!is_array($entry)) { $problems[] = "agent.spoken_questions.$sKey must be an object with tanglish, tamil and english."; continue; }
                foreach (['tanglish', 'tamil', 'english'] as $langKey) {
                    if (!is_string($entry[$langKey] ?? null) || trim($entry[$langKey]) === '') {
                        $problems[] = "agent.spoken_questions.$sKey.$langKey must be a non-empty string.";
                    }
                }
            }
        }

        $g = $all['glossary'] ?? [];
        if (empty($g['approval']['yes']) || empty($g['approval']['no'])) $problems[] = 'glossary.approval needs yes and no words.';
        elseif (array_intersect($g['approval']['yes'], $g['approval']['no'])) $problems[] = 'glossary.approval: a word cannot mean both yes and no.';
        if (isset($g['approval']['casual'])) {
            if (!is_array($g['approval']['casual']) || array_diff($g['approval']['casual'], $g['approval']['yes'] ?? [])) {
                $problems[] = 'glossary.approval.casual words must also belong to glossary.approval.yes.';
            }
        }
        $qtyUnits = $wf['draft_purchase_order']['fields']['qty_unit']['enum'] ?? [];
        $rateUnits = $wf['draft_purchase_order']['fields']['rate_unit']['enum'] ?? [];
        if (array_diff(array_keys($g['units']['quantity'] ?? []), $qtyUnits)) $problems[] = 'glossary.units.quantity keys must be quantity units used in workflows.';
        if (array_diff(array_keys($g['units']['rate'] ?? []), $rateUnits)) $problems[] = 'glossary.units.rate keys must be rate units used in workflows.';
        if (array_keys($g['spoken_digits'] ?? []) !== range(0, 9)) $problems[] = 'glossary.spoken_digits needs the digits 0 to 9 in order.';
        $sd = $g['spoken_dates'] ?? [];
        if (empty($sd['relative']) || array_map('intval', array_keys($sd['months'] ?? [])) !== range(1, 12)) {
            $problems[] = 'glossary.spoken_dates needs relative days and months 1 to 12.';
        }
        foreach (['delivery' => ['theni', 'spot'], 'payment_terms' => ['credit', 'advance', 'against_lr', 'cad']] as $group => $keys) {
            if (array_diff($keys, array_keys($g[$group] ?? []))) $problems[] = "glossary.$group needs " . implode(', ', $keys) . '.';
        }
        foreach ($all['entities']['datasets'] ?? [] as $key => $d) {
            if (isset($d['link']) && !Screens::isScreen((string)$d['link'])) $problems[] = "entities.datasets.$key: link {$d['link']} is not an ERP screen.";
            foreach ($d['link_by_kind'] ?? [] as $link) if (!Screens::isScreen((string)$link)) $problems[] = "entities.datasets.$key: link $link is not an ERP screen.";
            if ($v = $d['view'] ?? null) {
                $where = "entities.datasets.$key.view";
                if (!isset($v['rows'], $v['label'], $v['measures'], $v['kinds'], $v['default'], $v['measure'])) $problems[] = "$where needs rows, label, measures, kinds, default and measure.";
                foreach ($v['measures'] ?? [] as $m => $spec) if (!in_array($spec['unit'] ?? null, ['kg', 'inr', 'count'], true)) $problems[] = "$where.measures.$m: unit must be kg, inr or count.";
                if (array_diff($v['kinds'] ?? [], Views::KINDS)) $problems[] = "$where.kinds: use " . implode(', ', Views::KINDS) . '.';
                if (!in_array($v['default'] ?? null, $v['kinds'] ?? [], true)) $problems[] = "$where.default must be one of its kinds.";
                if (!isset($v['measures'][$v['measure'] ?? ''])) $problems[] = "$where.measure must be one of its measures.";
                $units = array_count_values(array_column($v['measures'] ?? [], 'unit'));
                if (in_array('compare', $v['kinds'] ?? [], true) && max($units ?: [0]) < 2) $problems[] = "$where: compare needs two measures in the same unit.";
                if (array_intersect($v['kinds'] ?? [], ['line', 'columns']) && !isset($v['time']) && in_array('line', $v['kinds'] ?? [], true)) $problems[] = "$where: a line needs a time column.";
            }
        }
        // The screen each tool's work belongs to: the browser follows it during Chat and Live Talk.
        foreach (['workflows' => $wf, 'actions' => $all['workflows']['actions'] ?? []] as $part => $entries) {
            foreach ($entries as $name => $w) {
                if (isset($w['screen']) && !Screens::isScreen((string)$w['screen'])) $problems[] = "$part.$name: screen {$w['screen']} is not an ERP screen.";
            }
        }
        return $problems;
    }
}
