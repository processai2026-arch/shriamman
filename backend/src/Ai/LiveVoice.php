<?php
declare(strict_types=1);

namespace App\Ai;

use App\Ai\Providers\GeminiLive;
use App\Core\Audit;
use App\Core\Auth;
use App\Core\DB;
use App\Core\HttpError;
use App\Core\V;
use App\Domain\LoadEvidence;

final class LiveVoice
{
    private const PRICES = ['in_usd', 'out_usd', 'audio_in_usd', 'audio_out_usd'];
    private const CORRECTION_INSTRUCTION = 'The owner is dictating a software issue for a correction report. Let them speak. '
        . 'Do not answer their question, suggest changes, or take actions. If an acknowledgement is needed, keep it to one word.';
    private const EVIDENCE_INSTRUCTION = 'When the app sends ERP evidence status, report whether the files are ready, waiting, unreadable, or already linked. '
        . 'For readable lorry evidence, ask which lorry if the ERP has no known arrival, then offer the document-linking review card. '
        . 'For a supplier payment voucher, ask which purchase and whether a payment was made before preparing a payment. '
        . 'Do not offer or prepare ledger posting from an upload or checklist update. A document-linking approval only attaches documents. '
        . 'Ask the next ERP arrival question as written in the user’s language. Review quality before planning, and ask for the production or storage review date. '
        . 'For an ERP arrival follow-up, use planned_on=unknown only if the user explicitly says the date is undecided.';

    public static function enabled(): bool
    {
        return DB::value("SELECT value FROM rules WHERE key = 'live_voice_enabled'") === 'true';
    }

    public static function models(?string $provider = null): array
    {
        $models = [];
        $checked = false;
        $error = null;
        foreach (DB::all("SELECT id, key AS provider_key, label, api_keys_enc FROM ai_providers WHERE kind = 'gemini' AND is_active ORDER BY id") as $p) {
            if ($provider !== null && $p['provider_key'] !== $provider) continue;
            foreach (ModelRouter::keys($p) as $key) {
                try {
                    $available = GeminiLive::models($key);
                    foreach ($available as $m) $models[] = $m + ['provider' => $p['provider_key'], 'provider_label' => $p['label']];
                    $checked = true;
                    break;
                } catch (HttpError $e) {
                    $error = $e;
                }
            }
        }
        if (!$checked) throw $error ?? new HttpError('Connect a Google Gemini key in AI settings first.', 422);
        return $models;
    }

    public static function saveSettings(array $in): array
    {
        if (!is_bool($in['enabled'] ?? null)) throw new HttpError('Choose On or Off for Live voice.', 422);
        $enabled = $in['enabled'];
        $changeModel = array_key_exists('model', $in);
        $choice = null;
        if ($changeModel && $in['model'] !== null) {
            if (!is_array($in['model'])) throw new HttpError('Choose a Gemini Live voice model.', 422);
            $provider = V::str($in['model'], 'provider', true, 60);
            $modelId = V::str($in['model'], 'model_id', true, 120);
            foreach (self::models($provider) as $m) if ($m['model_id'] === $modelId) { $choice = $m; break; }
            if (!$choice) throw new HttpError('Choose a model that supports Live voice for this Gemini key.', 422);
        }
        return DB::tx(function () use ($enabled, $changeModel, $choice) {
            $ids = DB::value("SELECT model_ids FROM ai_routes WHERE task = 'voice_live' FOR UPDATE");
            $before = ['enabled' => self::enabled(), 'model_id' => (int)(DB::arrOut($ids)[0] ?? 0) ?: null];
            $id = $before['model_id'];
            if ($changeModel) {
                $id = $choice ? (int)DB::value("INSERT INTO ai_models (provider_id, model_id, label, context_tokens, audio, tools, is_free_tier)
                    SELECT id, ?, ?, ?, true, true, (key = 'gemini') FROM ai_providers WHERE key = ?
                    ON CONFLICT (provider_id, model_id) DO UPDATE SET audio = true, tools = true, is_active = true RETURNING id",
                    [$choice['model_id'], $choice['label'], $choice['context_tokens'], $choice['provider']]) : null;
                DB::exec("UPDATE ai_routes SET model_ids = ?, updated_at = now() WHERE task = 'voice_live'", [DB::arr($id ? [$id] : [])]);
            }
            DB::exec("UPDATE rules SET value = ?, updated_by = ?, updated_at = now() WHERE key = 'live_voice_enabled'", [json_encode($enabled), Auth::id()]);
            $after = ['enabled' => $enabled, 'model_id' => $id];
            Audit::log('set_live_voice', 'ai_route', null, $before, $after);
            return $after;
        });
    }

    public static function savePrices(int $id, array $in): array
    {
        $prices = [];
        foreach (self::PRICES as $field) {
            $price = $in[$field] ?? null;
            if (!is_numeric($price) || (float)$price < 0 || (float)$price > 999999.9999) {
                throw new HttpError('Enter a valid price for each token type.', 422);
            }
            $prices[$field] = round((float)$price, 4);
        }
        return DB::tx(function () use ($id, $prices) {
            $model = DB::one("SELECT m.* FROM ai_models m JOIN ai_providers p ON p.id = m.provider_id
                WHERE m.id = ? AND m.audio AND p.kind = 'gemini' FOR UPDATE OF m", [$id]);
            if (!$model) throw new HttpError('Pick a Gemini audio model to set its prices.', 404);
            DB::update('ai_models', $id, $prices);
            Audit::log('set_prices', 'ai_model', $id, array_intersect_key($model, $prices), $prices);
            return $prices;
        });
    }

    public static function start(array $in): array
    {
        $purpose = V::oneOf($in, 'purpose', ['talk', 'correction'], 'talk');
        $correction = $purpose === 'correction';
        if ($correction && !Auth::is('owner')) throw new HttpError('Ask the owner to record a correction.', 403);
        if (!self::enabled()) throw new HttpError('Live voice is off. Ask the owner to turn it on in Settings under AI assistant.', 422);
        $wallet = Wallet::state();
        if ($wallet['available_inr'] <= 0) throw new HttpError('The AI wallet is empty. Top up to start Live voice.', 402);
        if ($wallet['available_inr'] < (float)$wallet['low_alert_inr']) throw new HttpError('The AI wallet is below its low balance limit. Top up to start Live voice.', 402);
        $m = ModelRouter::liveModel() ?? throw new HttpError('Choose a Gemini Live voice model in Settings under AI assistant.', 422);
        $keys = ModelRouter::keys($m);
        if (!$keys) throw new HttpError('Connect the Gemini key for the selected Live voice model in AI settings.', 422);

        $sessionId = self::sessionId($in) ?? DB::value('SELECT gen_random_uuid()');
        $uid = Auth::id();
        $cid = V::int($in, 'conversation_id', false);
        $conv = $cid ? DB::one('SELECT * FROM ai_conversations WHERE id = ? AND user_id = ? AND NOT archived', [$cid, $uid]) : null;
        if ($cid && !$conv) throw new HttpError('Open one of your own chats or start a new chat to use Live voice.', 404);
        $mode = $conv['approval_mode'] ?? V::oneOf($in, 'approval_mode', ['auto', 'manual'], 'manual');
        // Allow time for browser setup and the two-minute microphone recording.
        $seconds = $correction ? 180 : 900;
        $now = time();
        $token = null;
        $error = null;
        foreach ($keys as $key) {
            try {
                $instruction = $correction ? self::CORRECTION_INSTRUCTION
                    : Agent::liveInstruction($mode, $cid ? PurchaseConversation::hint($cid) : '') . "\n" . self::EVIDENCE_INSTRUCTION;
                $token = GeminiLive::mint($key, $m['model_id'], $instruction,
                    $correction ? [] : Agent::liveTools(), $now, $seconds);
                break;
            } catch (HttpError $e) {
                $error = $e;
            }
        }
        if (!$token) throw $error ?? new HttpError('Check the Gemini connection in AI settings.', 502);

        return DB::tx(function () use ($sessionId, $cid, $uid, $m, $mode, $now, $token, $purpose, $correction, $seconds) {
            if ($cid && !$correction) {
                if (!DB::exec("UPDATE ai_conversations SET channel = 'voice', updated_at = now() WHERE id = ? AND user_id = ? AND NOT archived", [$cid, $uid])) {
                    throw new HttpError('Open a chat before starting Live voice.', 404);
                }
            } elseif (!$cid) {
                $cid = DB::insert('ai_conversations', ['user_id' => $uid, 'title' => $correction ? 'Correction recording' : 'Live voice',
                    'channel' => 'voice', 'approval_mode' => $mode, 'archived' => $correction]);
            }
            $prices = array_intersect_key($m, array_flip([...self::PRICES, 'cache_read_usd', 'cache_write_usd', 'label']));
            DB::insert('ai_live_sessions', ['id' => $sessionId, 'conversation_id' => $cid, 'model_id' => $m['id'], 'user_role' => Auth::user()['role'],
                'prices' => $prices, 'purpose' => $purpose, 'expires_at' => date('c', $now + $seconds)], false);
            Audit::log('live_start', 'ai_conversation', $cid, null, ['model_id' => (int)$m['id'], 'approval_mode' => $mode, 'purpose' => $purpose], 'agent');
            return ['token' => $token, 'model' => 'models/' . $m['model_id'], 'conversation_id' => $cid, 'ws_url' => GeminiLive::WS_URL,
                'workflow_card' => $correction ? null : PurchaseConversation::currentCard($cid)];
        });
    }

    public static function uploadEvidence(array $file, array $in): array
    {
        self::requireEvidenceAccess($in);
        $session = DB::tx(fn() => self::activeTalk($in));
        // OCR can take time. Release the session lock so the live call can continue during the upload.
        $doc = Documents::upload($file, null, null, 'agent', V::str($in, 'category', false, 30), false,
            (int)$session['conversation_id']);
        if (in_array($doc['doc_type'], ['bank_page', 'bank_statement', 'purchase_register'], true)) {
            throw new HttpError('Choose a supplier or lorry photo or PDF for Live Talk.', 422);
        }
        return array_intersect_key($doc, array_flip(['id', 'doc_type', 'status']));
    }

    public static function registerEvidence(array $in): array
    {
        self::requireEvidenceAccess($in);
        $ids = $in['document_ids'] ?? null;
        if (!is_array($ids) || !array_is_list($ids) || !$ids || count($ids) > 12
            || array_filter($ids, fn($id) => !is_int($id) || $id < 1)) {
            throw new HttpError('Choose up to 12 uploaded documents.', 422);
        }
        $ids = array_values(array_unique($ids));
        return DB::tx(function () use ($in, $ids) {
            $s = self::activeTalk($in);
            $cid = (int)$s['conversation_id'];
            $roots = DB::all("SELECT id FROM documents WHERE id = ANY(?::bigint[]) AND parent_id IS NULL
                AND live_conversation_id = ? AND uploaded_by = ? AND evidence_superseded_at IS NULL
                AND mime IN ('image/jpeg','image/png','image/webp','application/pdf')
                AND status IN ('queued','reading','read','failed')
                AND doc_type NOT IN ('bank_page','bank_statement','purchase_register','voice_note')
                AND (?::boolean OR doc_type <> 'supplier_payment_voucher') ORDER BY id FOR SHARE",
                [DB::arr($ids), $cid, Auth::id(), Auth::seesMoney() ? 'true' : 'false']);
            if (count($roots) !== count($ids)) throw new HttpError('Choose available uploads from this Live Talk conversation.', 404);
            $new = DB::all("SELECT document_id FROM unnest(?::bigint[]) AS selected(document_id) WHERE NOT EXISTS (
                SELECT 1 FROM ai_messages WHERE conversation_id = ? AND role = 'user' AND selected.document_id = ANY(attachments))", [DB::arr($ids), $cid]);
            if ($new) {
                $text = count($new) === 1 ? 'Attached a document in Live Talk.' : 'Attached documents in Live Talk.';
                DB::insert('ai_messages', ['conversation_id' => $cid, 'role' => 'user', 'content' => $text, 'masked_content' => $text,
                    'attachments' => DB::arr(array_column($new, 'document_id'))]);
                DB::exec('UPDATE ai_conversations SET updated_at = now() WHERE id = ?', [$cid]);
            }
            // Only structured status goes to the voice provider. OCR text, file names, errors and match reasons stay in the ERP.
            $documents = DB::all("SELECT d.id, d.parent_id, d.doc_type AS type, d.status, d.load_id, d.match_status, p.ref_no
                FROM documents d LEFT JOIN loads l ON l.id = d.load_id LEFT JOIN purchase_orders p ON p.id = COALESCE(d.po_id, l.po_id)
                WHERE (d.id = ANY(?::bigint[]) OR d.parent_id = ANY(?::bigint[])) AND d.uploaded_by = ?
                    AND d.evidence_superseded_at IS NULL AND d.doc_type NOT IN ('bank_page','bank_statement','purchase_register','voice_note')
                    AND (?::boolean OR d.doc_type <> 'supplier_payment_voucher')
                ORDER BY (d.parent_id IS NOT NULL), COALESCE(d.parent_id, d.id), d.page_no LIMIT 60",
                [DB::arr($ids), DB::arr($ids), Auth::id(), Auth::seesMoney() ? 'true' : 'false']);
            $state = self::arrivalState($s);
            return ['documents' => $documents, 'arrival_load_id' => $state['load_id'] ?? null];
        });
    }

    private static function requireEvidenceAccess(array $in): void
    {
        if (!Auth::is('manager', 'accountant', 'mill', 'store')) throw new HttpError('You cannot attach purchase evidence.', 403);
        if (!self::sessionId($in)) throw new HttpError('Start a Live voice session first.', 422);
    }

    public static function tool(array $in): array
    {
        $id = self::eventId($in, 'id');
        $name = V::str($in, 'name', true, 60);
        $skip = $name === 'purchase_skip';
        $intent = $name === 'purchase_intent';
        $phone = $name === 'purchase_phone';
        $typed = $name === 'purchase_answer' || $skip || $intent || $phone;
        $schema = $typed ? ['type' => 'object', 'properties' => []]
            : (array_column(Agent::liveTools(), 'schema', 'name')[$name] ?? throw new HttpError('Ask for an available agent action.', 422));
        $args = $in['args'] ?? [];
        if (strlen(json_encode($args, JSON_THROW_ON_ERROR)) > 32000 || !self::matches($args, $schema)) {
            throw new HttpError('Ask again with the details needed for this action.', 422);
        }
        $words = V::str($in, 'user_words', false, 4000) ?? '';
        $stepId = V::str($in, 'question_step', false, 24);
        return DB::tx(function () use ($in, $id, $name, $args, $words, $typed, $skip, $intent, $phone, $stepId) {
            $s = self::activeTalk($in);
            $calls = json_decode($s['tool_calls'], true, flags: JSON_THROW_ON_ERROR);
            if (isset($calls[$id])) {
                if ($calls[$id]['name'] !== $name || $calls[$id]['args'] != $args || ($typed && $calls[$id]['answer'] !== $words)) {
                    throw new HttpError('Ask again to start a new action.', 409);
                }
                return $calls[$id]['response'];
            }
            $cid = (int)$s['conversation_id'];
            PurchaseConversation::lock($cid);
            if ($typed) PurchaseConversation::assertStep($cid, $stepId);
            $masker = new Masker($cid);
            $arrival = self::arrivalState($s);
            $explicitSkip = PurchaseConversation::skipInput($cid, $words);
            $newOrder = PurchaseConversation::newOrderInput($words);
            $phoneInput = PurchaseConversation::phoneInput($cid, $words, $phone || !$typed);
            $spokenInput = match (true) {
                $skip => $explicitSkip,
                $intent => $newOrder,
                $phone => $phoneInput ?? throw new HttpError('I couldn’t read one complete phone number. Say the digits again or enter the number on the card.', 422),
                $typed => $phoneInput ?? self::arrivalAnswer($arrival, $words) ?? PurchaseConversation::input($cid, $words),
                $phoneInput !== null && in_array($name, ['draft_vendor', 'read_data', 'find_records'], true) => $phoneInput,
                $newOrder !== null && in_array($name, ['draft_purchase_order', 'read_data', 'find_records'], true) => $newOrder,
                $explicitSkip && $explicitSkip[0] === $name => $explicitSkip,
                default => [$name, $masker->unmaskDeep($args)],
            };
            [$tool, $fields] = $spokenInput ?? throw new HttpError('Answer the current question or say the details aloud.', 422);
            $actionName = PurchaseConversation::ACTIONS[$tool] ?? null;
            $step = $tool === 'purchase_step' ? (string)($fields['stage'] ?? '') : PurchaseRules::stageFor($tool);
            $lastRuleStep = array_values(array_filter(array_column(array_reverse($calls), 'rule_stage')))[0] ?? null;
            $rules = !$typed && !$newOrder && !$phoneInput && $actionName && $step && $step !== $lastRuleStep ? PurchaseRules::forStage($step) : [];
            if ($rules) {
                [$result, $card, $action] = [['rules' => $rules,
                    'question' => 'Apply these enabled rules for the current step, then retry the proposed action with the verified details.'], null, false];
            } else {
                [$result, $card, $action] = $tool === 'draft_purchase_plan' && (int)($fields['load_id'] ?? 0) === ($arrival['load_id'] ?? null)
                    ? self::arrivalPlan($s, $arrival, $fields, $words)
                    : Agent::runTool($tool, $fields, $cid, 'voice', $words);
            }
            if ($action) $result['confirmation_required'] = true;
            if ($newOrder && $tool === $newOrder[0]) {
                $result['draft_updated'] = true;
                $result['record_saved'] = false;
                if ($stageRules = PurchaseRules::forStage('order')) $result['rules'] = $stageRules;
            }
            if ($explicitSkip && $card && !$rules && $tool === $explicitSkip[0]) {
                $result['draft_updated'] = true;
                $result['record_saved'] = false;
            }
            $phrase = $action && $actionName ? PurchaseConversation::PHRASES[$actionName] : null;
            if ($phrase !== null) $result['voice_confirmation'] = $phrase;
            $response = ['result' => (new Masker($cid))->maskDeep($result, true), 'card' => $card,
                'voice_confirmation' => $phrase, 'sequence' => count($calls) + 1, 'workflow' => $actionName !== null && !$rules];
            $privateReply = $phoneInput && PurchaseConversation::phoneNumber($words) !== null ? PurchaseConversation::VENDOR_PHONE_REPLY_MASK : null;
            if ($typed && $tool === 'draft_vendor' && (isset($fields['address']) || isset($fields['state_name']))) {
                $privateReply = PurchaseConversation::VENDOR_POSTAL_REPLY_MASK;
            }
            $calls[$id] = ['name' => $name, 'args' => $args, 'response' => $response, 'rule_stage' => $step, 'tool' => $tool]
                + ($typed || $privateReply ? ['answer' => $words, 'private_answer' => $privateReply] : []);
            DB::exec('UPDATE ai_live_sessions SET tool_calls = ? WHERE id = ?', [json_encode((object)$calls, JSON_THROW_ON_ERROR), $s['id']]);
            return $response;
        });
    }

    public static function confirm(array $in): array
    {
        $id = self::eventId($in, 'id');
        $words = Agent::approvalWords(V::str($in, 'spoken', true, 120));
        if (!self::sessionId($in)) throw new HttpError('Start a Live voice session first.', 422);
        return DB::tx(function () use ($in, $id, $words) {
            $s = self::activeTalk($in);
            $calls = json_decode($s['tool_calls'], true, flags: JSON_THROW_ON_ERROR);
            $proposal = $calls[$id]['response'] ?? [];
            $phrase = $proposal['voice_confirmation'] ?? null;
            if (!$phrase || !in_array($words, [$phrase, 'yes', 'no'], true)) {
                throw new HttpError('Say Yes, No, or the confirmation phrase shown for the complete draft.', 422);
            }
            foreach ($calls as $call) {
                $response = $call['response'];
                if (($response['workflow'] ?? false) && ($response['sequence'] ?? 0) > $proposal['sequence']) {
                    throw new HttpError('Review the latest draft before confirming.', 409);
                }
            }
            $saved = Agent::execute($proposal['card']['token'], ['decline' => $words === 'no']);
            $response = ['text' => $saved['text'], 'card' => $saved['card'] ?? null,
                'destination' => $saved['destination'] ?? null, 'declined' => $saved['declined'] ?? false, 'resume_purchase' => $saved['resume_purchase'] ?? false];
            $arrival = self::arrivalState($s);
            if (!isset($calls[$id]['confirmed'])) {
                $action = DB::value('SELECT action FROM ai_confirm_tokens WHERE token = ?', [$proposal['card']['token']]);
                $load = $saved['card']['load'] ?? null;
                if (!$response['declined'] && $action === 'record_lorry_arrival') {
                    $arrival = $load && $load['status'] !== 'posted' && $load['theni_kg'] !== null
                        ? ['load_id' => (int)$load['id']] : [];
                    self::saveArrivalState($s, $arrival);
                }
                $calls[$id]['confirmed'] = true;
                DB::exec('UPDATE ai_live_sessions SET tool_calls = ? WHERE id = ?', [json_encode((object)$calls, JSON_THROW_ON_ERROR), $s['id']]);
            }
            if ($followUp = self::arrivalQuestion($arrival)) $response['follow_up'] = $followUp;
            return $response;
        });
    }

    private static function arrivalState(array $session): array
    {
        $local = json_decode($session['arrival_follow_up'] ?? 'null', true, flags: JSON_THROW_ON_ERROR) ?? [];
        $shared = PurchaseConversation::state((int)$session['conversation_id'])['arrival_question'] ?? [];
        return (isset($shared['load_id']) && $shared['load_id'] !== ($local['load_id'] ?? null)) ? $shared : ($local + $shared);
    }

    private static function saveArrivalState(array $session, array $arrival): void
    {
        DB::exec('UPDATE ai_live_sessions SET arrival_follow_up = ? WHERE id = ?', [json_encode($arrival, JSON_THROW_ON_ERROR), $session['id']]);
    }

    private static function arrivalQuestion(array $arrival): ?array
    {
        $id = $arrival['load_id'] ?? null;
        if (!$id) return null;
        $load = DB::one("SELECT id, quality_checked_at FROM loads WHERE id = ? AND status NOT IN ('posted','rejected')", [$id]);
        if (!$load) return null;
        if (!LoadEvidence::qualityRecorded($load)) {
            $card = Auth::seesMoney()
                ? self::arrivalCard('Quality', 'Was there a quality dispute with this lorry? If there was, describe the issue.', ['No dispute'])
                : ['type' => 'notice', 'text' => 'Ask the owner or accounts to record the arrival quality review.'];
            return ['load_id' => $id, 'stage' => 'evidence', 'card' => $card];
        }
        if (DB::value('SELECT 1 FROM purchase_load_plans WHERE load_id = ?', [$id])) return null;
        $card = isset($arrival['disposition'])
            ? self::arrivalDateCard($arrival['disposition'])
            : self::arrivalCard('Material plan', 'Is this load going into production or storage?', ['Production', 'Storage']);
        return ['load_id' => $id, 'stage' => 'planning', 'card' => $card];
    }

    private static function arrivalCard(string $label, string $question, array $choices): array
    {
        return ['type' => 'purchase_question', 'field' => $label, 'text' => $question, 'choices' => $choices];
    }

    private static function arrivalDateCard(string $disposition): array
    {
        return self::arrivalCard('Plan date', $disposition === 'production'
            ? 'On what date should this load go into production?'
            : 'When should we review this load in storage?', ['Date undecided']);
    }

    private static function arrivalAnswer(array $arrival, string $words): ?array
    {
        $next = self::arrivalQuestion($arrival);
        if (!$next || $next['card']['type'] !== 'purchase_question') return null;
        $id = $next['load_id'];
        [$label, $answer] = array_pad(explode(':', $words, 2), 2, '');
        $answer = trim($answer);
        if (trim($label) !== $next['card']['field']) return null;
        return match (trim($label)) {
            'Quality' => in_array(Agent::approvalWords($answer), ['no', 'no dispute'], true)
                ? ['draft_arrival_quality', ['load_id' => $id, 'outcome' => 'no_dispute']] : null,
            'Material plan' => ['draft_purchase_plan', ['load_id' => $id, 'disposition' => strtolower($answer)]],
            'Plan date' => ['draft_purchase_plan', ['load_id' => $id, 'disposition' => $arrival['disposition'],
                'planned_on' => strtolower($answer) === 'date undecided' ? 'unknown' : $answer]],
            default => null,
        };
    }

    private static function arrivalPlan(array $session, array $arrival, array $fields, string $words): array
    {
        $next = self::arrivalQuestion($arrival);
        if (($next['stage'] ?? null) === 'evidence') throw new HttpError($next['card']['text'], 409);
        $disposition = V::oneOf($fields, 'disposition', ['production', 'storage'])
            ?? throw new HttpError('Choose production or storage for this load.', 422);
        if (empty($fields['planned_on'])) {
            $arrival['disposition'] = $disposition;
            self::saveArrivalState($session, $arrival);
            PurchaseConversation::activate((int)$session['conversation_id'], 'draft_purchase_plan', null);
            $card = self::arrivalDateCard($disposition);
            return [['question' => $card['text'], 'load_id' => $arrival['load_id'], 'disposition' => $disposition], $card, false];
        }
        if ($fields['planned_on'] === 'unknown') unset($fields['planned_on']);
        return Agent::runTool('draft_purchase_plan', $fields, (int)$session['conversation_id'], 'voice', $words);
    }

    private static function activeTalk(array $in): array
    {
        $s = self::lock($in);
        if ($s['purpose'] === 'correction') throw new HttpError('A correction recording only captures speech.', 403);
        if ($s['archived'] || $s['ended_at'] || strtotime($s['expires_at']) <= time() || !self::enabled()) {
            throw new HttpError('Live voice has ended. Start a new session or use chat.', 410);
        }
        if ($s['user_role'] !== Auth::user()['role']) throw new HttpError('Your access changed. Start a new Live voice session.', 403);
        return $s;
    }

    public static function end(array $in): array
    {
        $transcript = $in['transcript'] ?? null;
        if (!is_array($transcript) || !array_is_list($transcript) || strlen(json_encode($transcript, JSON_THROW_ON_ERROR)) > 1_000_000) {
            throw new HttpError('The Live voice transcript could not be read. Try saving it again.', 422);
        }
        return DB::tx(function () use ($in, $transcript) {
            $s = self::lock($in);
            if ($s['ended_at']) return ['ok' => true];
            if ($s['purpose'] === 'correction') {
                DB::exec("UPDATE ai_live_sessions SET ended_at = now(), tool_calls = '{}' WHERE id = ?", [$s['id']]);
                return ['ok' => true];
            }
            $cid = (int)$s['conversation_id'];
            $masker = new Masker($cid);
            $calls = json_decode($s['tool_calls'], true, flags: JSON_THROW_ON_ERROR);
            $privateAnswers = array_column(array_filter($calls, fn($call) => $call['private_answer'] ?? false), 'private_answer', 'answer');
            $title = null;
            $shown = [];
            foreach ($transcript as $entry) {
                $role = $entry['role'] ?? null;
                if ($role === 'tool') {
                    $id = self::eventId($entry, 'id');
                    if (isset($shown[$id])) continue;
                    $shown[$id] = true;
                    if (isset($calls[$id])) {
                        self::saveTool($cid, $id, $calls[$id], $masker);
                        unset($calls[$id]);
                    } elseif (is_string($entry['name'] ?? null) && in_array($entry['name'], array_column(Agent::liveTools(), 'name'), true)) {
                        $args = is_array($entry['args'] ?? null) ? $entry['args'] : [];
                        DB::insert('ai_messages', ['conversation_id' => $cid, 'role' => 'tool',
                            'content' => json_encode(['id' => $id, 'name' => $entry['name'], 'args' => $args, 'completed' => false], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)]);
                        DB::insert('ai_messages', ['conversation_id' => $cid, 'role' => 'assistant',
                            'steps' => [['kind' => 'tool', 'label' => 'A Live voice request did not complete']]]);
                    }
                    continue;
                }
                if (!in_array($role, ['user', 'assistant'], true) || !is_string($entry['text'] ?? null)) {
                    throw new HttpError('The Live voice transcript could not be read. Try saving it again.', 422);
                }
                $text = trim($entry['text']);
                if ($text === '') continue;
                $private = $privateAnswers[$text] ?? null;
                $masked = $masker->mask($private === true ? PurchaseConversation::VENDOR_POSTAL_REPLY_MASK : ($private ?? $text));
                DB::insert('ai_messages', ['conversation_id' => $cid, 'role' => $role, 'content' => $text, 'masked_content' => $masked]);
                if ($role === 'user') $title ??= mb_substr($text, 0, 60);
            }
            // Keep tool cards that arrived after the browser started stopping the session.
            foreach ($calls as $id => $call) self::saveTool($cid, (string)$id, $call, $masker);
            DB::exec("UPDATE ai_live_sessions SET ended_at = now(), tool_calls = '{}' WHERE id = ?", [$s['id']]);
            DB::exec("UPDATE ai_conversations SET updated_at = now(), title = CASE WHEN title = 'Live voice' THEN COALESCE(?, title) ELSE title END WHERE id = ?", [$title, $cid]);
            return ['ok' => true];
        });
    }

    public static function usage(array $in): array
    {
        $reportId = self::eventId($in, 'report_id');
        $metadata = $in['usageMetadata'] ?? null;
        if (!is_array($metadata)) throw new HttpError('Live voice usage could not be read.', 422);
        $usage = self::tokenUsage($metadata);
        return DB::tx(function () use ($in, $reportId, $usage) {
            $s = self::lock($in);
            $previous = DB::one('SELECT charge_inr FROM ai_model_calls WHERE live_session_id = ? AND live_report_id = ?', [$s['id'], $reportId]);
            if ($previous) return ['charge_inr' => (float)$previous['charge_inr'], 'can_continue' => Wallet::canSpend()];
            $prices = json_decode($s['prices'], true, flags: JSON_THROW_ON_ERROR);
            $cost = Wallet::costUsd($prices, $usage);
            $call = DB::insert('ai_model_calls', ['task' => 'voice_live', 'model_id' => $s['model_id'], 'conversation_id' => $s['conversation_id'],
                'user_id' => Auth::id(), 'input_tokens' => $usage['in'], 'output_tokens' => $usage['out'],
                'audio_input_tokens' => $usage['audio_in'], 'audio_output_tokens' => $usage['audio_out'], 'cache_read_tokens' => $usage['cache_read'],
                'cost_usd' => $cost, 'ok' => true, 'live_session_id' => $s['id'], 'live_report_id' => $reportId]);
            $charge = Wallet::charge($call, $cost, 'Live voice - ' . $prices['label']);
            return ['charge_inr' => $charge, 'can_continue' => Wallet::canSpend()];
        });
    }

    private static function lock(array $in): array
    {
        $id = self::sessionId($in);
        return DB::one('SELECT s.*, c.archived FROM ai_live_sessions s JOIN ai_conversations c ON c.id = s.conversation_id
            WHERE c.id = ? AND c.user_id = ?' . ($id ? ' AND s.id = ?' : '') . ' ORDER BY s.started_at DESC LIMIT 1 FOR UPDATE OF s, c',
            [V::int($in, 'conversation_id'), Auth::id(), ...($id ? [$id] : [])])
            ?? throw new HttpError('This Live voice session is unavailable. Start a new session.', 404);
    }

    private static function sessionId(array $in): ?string
    {
        $id = $in['session_id'] ?? null;
        if ($id === null) return null;
        if (!is_string($id) || !preg_match('/^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/iD', $id)) {
            throw new HttpError('Start a Live voice session first.', 422);
        }
        return $id;
    }

    private static function eventId(array $in, string $field): string
    {
        $id = $in[$field] ?? '';
        if (!is_string($id) || !preg_match('/^[\w.:-]{1,128}$/D', $id)) throw new HttpError('This Live voice event could not be read.', 422);
        return $id;
    }

    private static function matches(mixed $value, array $schema): bool
    {
        if (isset($schema['enum']) && !in_array($value, $schema['enum'], true)) return false;
        if ($schema['type'] === 'object') {
            if (!is_array($value) || array_diff($schema['required'] ?? [], array_keys($value))) return false;
            foreach ($value as $key => $item) if (!isset($schema['properties'][$key]) || !self::matches($item, $schema['properties'][$key])) return false;
            return true;
        }
        if ($schema['type'] === 'array') {
            if (!is_array($value) || !array_is_list($value)) return false;
            foreach ($value as $item) if (!self::matches($item, $schema['items'])) return false;
            return true;
        }
        return match ($schema['type']) {
            'string' => is_string($value),
            'integer' => is_int($value),
            'number' => is_int($value) || is_float($value),
            default => false,
        };
    }

    private static function saveTool(int $cid, string $id, array $call, Masker $masker): void
    {
        DB::insert('ai_messages', ['conversation_id' => $cid, 'role' => 'tool',
            'content' => json_encode(['id' => $id, 'name' => $call['name'], 'args' => $call['args'], 'result' => $call['response']['result']], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)]);
        $step = Agent::stepLabel($call['tool'] ?? $call['name'], $call['args']);
        DB::insert('ai_messages', ['conversation_id' => $cid, 'role' => 'assistant', 'steps' => [['kind' => 'tool', 'label' => $step]],
            'cards' => $call['response']['card'] && !isset($call['confirmed']) ? [$call['response']['card']] : null,
            'masked_content' => $masker->mask($step)]);
    }

    private static function tokenUsage(array $u): array
    {
        $count = static function (mixed $n): int {
            if (!is_int($n) || $n < 0 || $n > 10_000_000) throw new HttpError('Live voice token counts could not be read.', 422);
            return $n;
        };
        $audio = static function (mixed $details) use ($count): int {
            if (!is_array($details)) throw new HttpError('Live voice token details could not be read.', 422);
            $total = 0;
            foreach ($details as $d) if (($d['modality'] ?? '') === 'AUDIO') $total += $count($d['tokenCount'] ?? 0);
            return $total;
        };
        $prompt = $count($u['promptTokenCount'] ?? 0) + $count($u['toolUsePromptTokenCount'] ?? 0);
        $response = $count($u['responseTokenCount'] ?? $u['candidatesTokenCount'] ?? 0);
        $cached = min($prompt, $count($u['cachedContentTokenCount'] ?? 0));
        $audioIn = $audio($u['promptTokensDetails'] ?? []) + $audio($u['toolUsePromptTokensDetails'] ?? []) - $audio($u['cacheTokensDetails'] ?? []);
        return ['in' => $prompt - $cached, 'out' => $response + $count($u['thoughtsTokenCount'] ?? 0),
            'audio_in' => min($prompt - $cached, max(0, $audioIn)),
            'audio_out' => min($response, $audio($u['responseTokensDetails'] ?? $u['candidatesTokensDetails'] ?? [])),
            'cache_read' => $cached, 'cache_write' => 0];
    }
}
