<?php
declare(strict_types=1);

namespace App\Ai\Providers;

/**
 * Built-in model with no key: deterministic replies so every screen and the agent work in testing
 * before any API key is added. It is always last in a route's fallback chain.
 */
final class ScriptedProvider implements Provider
{
    public function chat(array $model, array $req, string $apiKey): array
    {
        $task = $req['task'] ?? 'agent_chat';
        $last = end($req['messages']) ?: ['parts' => []];
        // The user's own words: the [ERP context] part at the start of the turn is not something the user said.
        $text = implode("\n", array_filter(array_map(fn($p) => isset($p['text']) && !str_starts_with($p['text'], '[ERP context]') ? $p['text'] : null, $last['parts'])));
        $usage = ['in' => (int)(strlen(json_encode($req)) / 4), 'out' => 60, 'cache_read' => 0, 'cache_write' => 0];

        return match ($task) {
            'extract_entities' => ['text' => json_encode(!empty($req['capture']) ? self::capture($text) : self::extract($text)), 'tool_calls' => [], 'usage' => $usage],
            'ocr_document' => ['text' => json_encode(self::fixture($req['meta']['file_name'] ?? '', $req['meta']['sha256'] ?? '')), 'tool_calls' => [], 'usage' => $usage],
            'voice_transcribe' => ['text' => $req['meta']['transcript_hint'] ?? '', 'tool_calls' => [], 'usage' => $usage],
            'compact', 'digest' => ['text' => mb_substr(preg_replace('/\s+/', ' ', $text), 0, 1200), 'tool_calls' => [], 'usage' => $usage],
            default => self::agent($last, $text, $req, $usage),
        };
    }

    private static function agent(array $last, string $text, array $req, array $usage): array
    {
        $hasResult = (bool)array_filter($last['parts'], fn($p) => isset($p['tool_result']));
        // Standing in for real models that failed: say so on every reply, and never draft a change from a pattern match.
        $standIn = !empty($req['models_failed']);
        $busy = 'The AI models are not answering right now, so this is a built-in reply. ';
        if ($hasResult && $standIn) {
            return ['text' => $busy . 'The result is on screen; try again in a minute for a full answer.', 'tool_calls' => [], 'usage' => $usage];
        }
        if ($hasResult) {
            // second hop: the agent builds cards from the tool result; close the turn, asking what to do after a briefing
            $briefing = (bool)array_filter($last['parts'], fn($p) => ($p['tool_result']['name'] ?? '') === 'read_data'
                && isset(json_decode((string)($p['tool_result']['content'] ?? ''), true)['pending']));
            $ask = ['tanglish' => 'Pending work idhu. Edhai ippo pannalaam, illa vera edhavadhu venuma?',
                'tamil' => 'நிலுவையில் உள்ள வேலைகள் இவை. எதை இப்போது செய்யலாம், அல்லது வேறு ஏதாவது வேண்டுமா?',
                'english' => 'Here is what is pending. Which one shall we do now, or do you want something else?'];
            return ['text' => $briefing ? ($ask[\App\Ai\Meta::replyLanguage()] ?? $ask['english']) : '', 'tool_calls' => [], 'usage' => $usage];
        }
        $t = mb_strtolower($text);
        $tools = array_column($req['tools'] ?? [], 'name');
        $call = fn(string $name, array $args) => ['text' => '', 'tool_calls' => in_array($name, $tools, true) ? [['id' => 's' . bin2hex(random_bytes(3)), 'name' => $name, 'args' => $args]] : [], 'usage' => $usage];

        // The built-in model understands the common purchase commands, as a real model would, and answers with tool calls.
        // Only in test mode: as a stand-in for failed models it reads and opens screens but does not start drafts.
        if (!$standIn && ($command = self::purchaseCommand($text, self::erpState($req)))) return $call(...$command);

        if (!$standIn && preg_match('/\b(ton|tons|mt|qtl|quintal|kg)\b.*\b(rate|₹|rs|\d{2,3}(\.\d+)?)\b/u', $t) && preg_match('/\b(\d+(\.\d+)?)\s*(ton|mt|qtl|quintal|kg)/u', $t)) {
            return $call('draft_purchase_order', ['text' => $text]);
        }
        if (preg_match('/\b(t[nN]?\s*\d{2}\s*[a-z]{0,3}\s*\d{3,4})\b/i', $text, $m) && preg_match('/arriv|came|reached|lorry|truck|வந்த/u', $t)) {
            return $call('find_lorry', ['vehicle_no' => $m[1]]);
        }
        if (preg_match('/(?:batch\s+(\d+|mb-[a-z0-9-]+).*?(?:ready|finish|yield)|(?:finish\s+milling|yield\s+(?:box|breakdown|proposal))(?:\s+(?:for\s+)?batch\s+(\d+|mb-[a-z0-9-]+))?)/iu', $t, $m)) {
            $filters = [];
            $ref = $m[1] ?: ($m[2] ?? '');
            if ($ref !== '') {
                if (ctype_digit($ref)) $filters['id'] = (int)$ref;
                else $filters['q'] = strtoupper($ref);
            }
            return $call('read_data', ['dataset' => 'milling_yield_proposal', 'filters' => $filters]);
        }
        if (preg_match('/stock|இருப்பு/u', $t)) return $call('read_data', ['dataset' => 'stock']);
        if (preg_match('/owe|balance|payable|clearance|baki|பாக்கி/u', $t)) return $call('read_data', ['dataset' => 'party_balances', 'filters' => ['name' => self::party($text)]]);
        if (preg_match('/^\W*(?:please\s+)?(?:open|go to|show me|take me to)\s+(?:the\s+)?(.+?)(?:\s+(?:screen|page))?\W*$/u', $t, $m) && ($screen = \App\Ai\Screens::named($m[1]))) {
            return $call('open_screen', ['screen' => $screen]);
        }
        if (preg_match('/open (deal|order)s?|pending deal|open pos?/u', $t)) return $call('read_data', ['dataset' => 'open_deals']);
        if (preg_match('/^\W*(hi+|hello|hey|vanakkam|good (morning|afternoon|evening)|வணக்கம்|காலை வணக்கம்)\b|what.*(pending|next|left)|enna pending|pending enna/u', $t)) {
            return $call('read_data', ['dataset' => 'briefing']);
        }
        if (preg_match('/\b(another task|other task|something else|new task|vera (?:task|velai|edhavadhu)|வேறு\s*(?:வேலை|டாஸ்க்))\b/u', $t)) {
            $askTask = [
                'tanglish' => 'Sari, enna task pannanum-nu sollunga (new purchase order, lorry arrival, supplier balance, bank allocation, milling, illa vera ethavathu).',
                'tamil' => 'சரி, என்ன வேலை செய்ய வேண்டும் என்று சொல்லுங்கள் (புதிய purchase order, lorry arrival, supplier balance, bank allocation, milling அல்லது வேறு ஏதாவது).',
                'english' => 'Sure — tell me which task you would like to do (new purchase order, lorry arrival, supplier balance, bank allocation, milling, or anything else).',
            ];
            return ['text' => $askTask[\App\Ai\Meta::replyLanguage()] ?? $askTask['english'], 'tool_calls' => [], 'usage' => $usage];
        }
        if (preg_match('/need|pending|approve|morning|today|checklist|இன்று/u', $t)) return $call('read_data', ['dataset' => 'needs_you']);
        if (preg_match('/ref\s*#?\s*(\d{4})/i', $text, $m)) return $call('read_data', ['dataset' => 'deal', 'filters' => ['ref_no' => (int)$m[1]]]);
        if (!empty($req['fallback_notes'])) {
            return ['text' => "The AI models are busy or not answering right now, so only the built-in replies are working. Try again in a minute. "
                . "If it keeps happening, check Settings → AI assistant → Test.", 'tool_calls' => [], 'usage' => $usage];
        }
        return ['text' => "I'm running in test mode without an AI key, so I understand a few things: a new purchase (\"120 ton FAQ urad 90.50 from …\"), a lorry arrival (\"TN30BS3659 arrived\"), stock, open deals, what needs you today, and party balances. Add a Gemini or Groq key in Settings → AI models for full answers.", 'tool_calls' => [], 'usage' => $usage];
    }

    private static function erpState(array $req): array
    {
        // The ERP state travels at the start of the latest user turn ([ERP context]); older callers put it in the system text.
        $text = implode("\n", array_map(fn($s) => $s['text'] ?? '', $req['system'] ?? []));
        foreach ($req['messages'] ?? [] as $m) foreach ($m['parts'] ?? [] as $part) if (isset($part['text'])) $text .= "\n" . $part['text'];
        return preg_match('/^ERP state: (\{.*\})$/m', $text, $m) ? (json_decode($m[1], true) ?: []) : [];
    }

    /** @return array{0: string, 1: array}|null */
    private static function purchaseCommand(string $text, array $state): ?array
    {
        $text = trim($text);
        $qty = '([\d,]+(?:\.\d+)?)\s*(kg|kgs|tonnes?|tons?|mt|quintals?|qtl|bags?|box(?:es)?)\b';
        if (preg_match('/^(?:please\s+)?(?:find|look up|search for)\s+(?:the\s+)?(supplier|vendor|broker|customer)\s+(.+?)[.!?]?$/iuD', $text, $m)) {
            $kind = match (mb_strtolower($m[1])) { 'supplier', 'vendor' => 'suppliers', 'broker' => 'brokers', default => 'customers' };
            return ['find_records', ['kind' => $kind, 'query' => $m[2]]];
        }
        if (preg_match('/^(?:please\s+)?(?:add|create)\s+(?:a\s+)?(?:new\s+)?(?:supplier|vendor)(?:\s+(.+?))?[.!?]?$/iuD', $text, $m)) {
            $name = $m[1] ?? ($state['captured']['Supplier'] ?? null);
            return ['draft_vendor', array_filter(['name' => $name, 'start_new' => 'yes'])];
        }
        if (preg_match('/^(?:(?:please|can you|could you|i want (?:you )?to|i would like to)\s+)*(?:create|start|draft|make|raise|place)\s+(?:me\s+)?(?:(?:a|an|the)\s+)?(?:new\s+)?'
            . '(?:purchase\s+ord(?:er?)?|p\.?\s*o\.?)(?![\p{L}\p{N}])(?:\s+(?:for|from|with|to)\s+(.+?))?[.!?]?$/iuD', $text, $m)) {
            $args = ['start_new' => 'yes'];
            if (isset($m[1])) {
                [$supplier, $terms] = array_pad(preg_split('/\s*(?:,\s*(?=(?:\d|rate\b|price\b|item\b|commodity\b))|\s+(?:with|for)\s+(?=\d))/iu', $m[1], 2), 2, '');
                $supplier = trim($supplier, " \t\n\r.?!\"'“”‘’");
                if (preg_match('/^' . $qty . '/iu', $supplier)) $args['text'] = $m[1];
                elseif ($supplier !== '' && mb_strlen($supplier) <= 120) $args += ['party' => $supplier] + ($terms !== '' ? ['text' => $terms] : []);
            }
            return ['draft_purchase_order', $args];
        }
        if (preg_match('/^(?:(?:i am|i[’\x27]m|we are)\s+)?(?:(new|another)\s+)?(?:receiving|received)\s+' . $qty . '\s+(?:of\s+)?([^,;.!?]+)[.!?]?$/iu', $text, $m)
            && !preg_match('/\b(from|ref|truck|lorry|proforma|with|on|and|for)\b/i', $m[4])) {
            $kg = \App\Ai\Drafts::quantityKg(['qty_input' => str_replace(',', '', $m[2]), 'qty_unit' => \App\Ai\Drafts::unit($m[3])]);
            if ($kg !== null) return ['draft_lorry_arrival', ['commodity' => trim($m[4]), 'theni_net_kg' => $kg] + (empty($m[1]) ? [] : ['start_new' => 'yes'])];
        }
        if (preg_match('/^alter\s+(?:the\s+)?(?:ref\s*#?\s*(\d+)\s+)?(qty|quantity|price|rate)\s+(?:to\s+)?(.+)$/iu', $text, $m)) {
            $args = [];
            if (in_array(mb_strtolower($m[2]), ['qty', 'quantity'], true) && preg_match('/' . $qty . '/iu', $m[3], $q)) {
                $args = ['qty_input' => (float)str_replace(',', '', $q[1]), 'qty_unit' => \App\Ai\Drafts::unit($q[2])];
            } elseif (preg_match('/^\s*(?:₹|rs\.?\s*)?([\d,]+(?:\.\d+)?)/iu', $m[3], $r)) {
                $args = ['rate_input' => (float)str_replace(',', '', $r[1])];
                if (preg_match('/(?:per\s+|\/\s*)(kg|qtl|quintals?|mt|tonnes?)\b/i', $m[3], $u)) $args['rate_unit'] = \App\Ai\Drafts::unit($u[1], true);
            }
            if (!$args) return null;
            $ref = $m[1] ? (int)$m[1] : null;
            if (!$ref && ($state['workflow']['tool'] ?? null) === 'draft_purchase_order') return ['draft_purchase_order', $args];
            $ref ??= $state['last_saved']['ref_no'] ?? null;
            return ['draft_purchase_revision', $args + ($ref ? ['ref_no' => $ref] : [])];
        }
        return null;
    }

    private static function party(string $text): ?string
    {
        return preg_match('/(?:owe|balance|for|to)\s+([A-Za-z][A-Za-z .&-]{2,40})\??$/i', trim($text), $m) ? trim($m[1]) : null;
    }

    /** "Chennai Mach Impex — 120 ton FAQ urad, ₹90.50, 88 ready, advance, broker SMI" */
    public static function extract(string $text): array
    {
        $t = mb_strtolower($text);
        $out = [];
        if (preg_match('/(\d+(?:\.\d+)?)\s*(ton|tons|mt|t\b|qtl|quintal|kg)/u', $t, $m)) {
            $n = (float)$m[1];
            $out['qty_kg'] = match (true) { str_starts_with($m[2], 'q') => $n * 100, $m[2] === 'kg' => $n, default => $n * 1000 };
        }
        if (preg_match('/(?:₹|rs\.?|rate)\s*(\d{2,5}(?:\.\d{1,2})?)/u', $t, $m) || preg_match('/(?<![\d.])(\d{2,3}\.\d{1,2})(?![\d])/', $t, $m)) {
            $r = (float)$m[1];
            $out['rate_input'] = $r; $out['rate_unit'] = $r > 1000 ? 'qtl' : 'kg';
        }
        if (preg_match('/faq|sq|machine cleaned|nadu/u', $t, $m)) $out['grade'] = strtoupper($m[0]);
        if (preg_match('/urad|orid|ulundu|toor|moong/u', $t, $m)) $out['commodity'] = $m[0] === 'orid' || $m[0] === 'ulundu' ? 'urad' : $m[0];
        if (str_contains($t, 'advance')) $out['payment_terms'] = 'advance';
        elseif (str_contains($t, 'credit')) $out['payment_terms'] = 'credit';
        elseif (str_contains($t, 'lr')) $out['payment_terms'] = 'against_lr';
        if (preg_match('/broker\s+([a-z]{2,20})/u', $t, $m)) $out['broker'] = strtoupper($m[1]);
        if (str_contains($t, 'theni deliver')) $out['delivery_place'] = 'theni';
        elseif (preg_match('/spot|camp|chennai deliver/u', $t)) $out['delivery_place'] = 'spot';
        if (preg_match('/(\d)\s*%\s*(?:cd|cash)/u', $t, $m)) $out['cd_percent'] = (float)$m[1];
        if (preg_match('/^\s*"?([^—\-,:]+?)\s*[—\-:]/u', $text, $m)) $out['party'] = trim($m[1], " \"");
        return $out;
    }

    public static function capture(string $text): array
    {
        $out = ['evidence' => []];
        $patterns = [
            'party' => '/^\s*(PARTY_\d+|[^:\n]+?)\s*(?:[:–—]| - )/u',
            'broker' => '/\bbroker\s+([\w]+(?:[ .&-]+[\w]+)*)(?=[,.;\n]|$)/iu',
            'commodity' => '/\b(urad|orid|ulundu|toor|moong)\b/i',
            'grade' => '/\b(faq|sq|nadu|machine cleaned)\b/i',
            'delivery_place' => '/\b(theni delivery|spot)\b/i',
            'payment_terms' => '/\b(cash against documents|against LR|advance|credit|CAD)\b/i',
            'cd_percent' => '/\b(\d+(?:\.\d+)?)\s*%\s*(?:CD|cash discount)\b/i',
        ];
        foreach ($patterns as $field => $pattern) {
            if (preg_match($pattern, $text, $m)) {
                $out[$field] = trim($m[1]);
                $out['evidence'][$field] = trim($m[0]);
            }
        }
        if (isset($out['delivery_place'])) $out['delivery_place'] = strtolower($out['delivery_place']) === 'spot' ? 'spot' : 'theni';
        if (isset($out['payment_terms'])) {
            $out['payment_terms'] = match (strtolower($out['payment_terms'])) {
                'against lr' => 'against_lr', 'cash against documents', 'cad' => 'cad', default => strtolower($out['payment_terms']),
            };
        }
        if (preg_match('/\b(\d+(?:\.\d+)?)\s*(kg|qtl|quintals?|tons?|tonnes?|mt|box(?:es)?|bags?)\b/i', $text, $m)) {
            $out['qty_input'] = (float)$m[1];
            $out['qty_unit'] = match (strtolower($m[2])) {
                'mt', 'tons', 'tonne', 'tonnes' => 'ton', 'quintal', 'quintals' => 'qtl', 'boxes' => 'box', 'bags' => 'bag', default => strtolower($m[2]),
            };
            $out['evidence']['qty_input'] = $out['evidence']['qty_unit'] = $m[0];
        }
        if (preg_match('/(?:rate\s+|₹\s*|rs\.?\s*)(\d+(?:\.\d+)?)(?:\s*(?:\/|per\s+)(kg|qtl|mt))?/iu', $text, $m)) {
            $out['rate_input'] = (float)$m[1];
            $out['evidence']['rate_input'] = $m[0];
            if (isset($m[2])) {
                $out['rate_unit'] = strtolower($m[2]);
                $out['evidence']['rate_unit'] = $m[0];
            }
        }
        return $out;
    }

    /** Test documents: fields typed once from the client's sample bundles (tests/fixtures/ocr/*.json). */
    private static function fixture(string $name, string $sha): array
    {
        $dir = APP_ROOT . '/tests/fixtures/ocr';
        foreach ([$sha, pathinfo($name, PATHINFO_FILENAME)] as $key) {
            if ($key && is_file("$dir/$key.json")) return json_decode(file_get_contents("$dir/$key.json"), true) ?: [];
        }
        return ['doc_type' => 'unknown', 'confidence' => 0, 'note' => 'Test mode: add a Gemini or Claude key to read real documents'];
    }
}
