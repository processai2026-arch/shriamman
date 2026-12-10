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
        $text = implode("\n", array_filter(array_map(fn($p) => $p['text'] ?? null, $last['parts'])));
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
        if ($hasResult) {
            // second hop: the agent builds cards from the tool result; just close the turn
            return ['text' => '', 'tool_calls' => [], 'usage' => $usage];
        }
        $t = mb_strtolower($text);
        $tools = array_column($req['tools'] ?? [], 'name');
        $call = fn(string $name, array $args) => ['text' => '', 'tool_calls' => in_array($name, $tools, true) ? [['id' => 's' . bin2hex(random_bytes(3)), 'name' => $name, 'args' => $args]] : [], 'usage' => $usage];

        if (preg_match('/\b(ton|tons|mt|qtl|quintal|kg)\b.*\b(rate|₹|rs|\d{2,3}(\.\d+)?)\b/u', $t) && preg_match('/\b(\d+(\.\d+)?)\s*(ton|mt|qtl|quintal|kg)/u', $t)) {
            return $call('draft_purchase_order', ['text' => $text]);
        }
        if (preg_match('/\b(t[nN]?\s*\d{2}\s*[a-z]{0,3}\s*\d{3,4})\b/i', $text, $m) && preg_match('/arriv|came|reached|lorry|truck|வந்த/u', $t)) {
            return $call('find_lorry', ['vehicle_no' => $m[1]]);
        }
        if (preg_match('/stock|இருப்பு/u', $t)) return $call('read_data', ['dataset' => 'stock']);
        if (preg_match('/owe|balance|payable|clearance|baki|பாக்கி/u', $t)) return $call('read_data', ['dataset' => 'party_balances', 'filters' => ['name' => self::party($text)]]);
        if (preg_match('/open (deal|order)s?|pending deal|open pos?/u', $t)) return $call('read_data', ['dataset' => 'open_deals']);
        if (preg_match('/need|pending|approve|morning|today|checklist|இன்று/u', $t)) return $call('read_data', ['dataset' => 'needs_you']);
        if (preg_match('/ref\s*#?\s*(\d{4})/i', $text, $m)) return $call('read_data', ['dataset' => 'deal', 'filters' => ['ref_no' => (int)$m[1]]]);
        if (!empty($req['fallback_notes'])) {
            return ['text' => "The AI models are busy or not answering right now, so only the built-in replies are working. Try again in a minute. "
                . "If it keeps happening, check Settings → AI assistant → Test.", 'tool_calls' => [], 'usage' => $usage];
        }
        return ['text' => "I'm running in test mode without an AI key, so I understand a few things: a new purchase (\"120 ton FAQ urad 90.50 from …\"), a lorry arrival (\"TN30BS3659 arrived\"), stock, open deals, what needs you today, and party balances. Add a Gemini or Groq key in Settings → AI models for full answers.", 'tool_calls' => [], 'usage' => $usage];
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
