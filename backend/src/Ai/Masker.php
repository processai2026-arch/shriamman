<?php
declare(strict_types=1);

namespace App\Ai;

use App\Core\DB;

/**
 * Data masking before anything goes to an AI model: party names, GSTIN, PAN, phone, bank a/c, Aadhaar, email
 * become codes (PARTY_07, GSTIN_07 ...). The map stays in our database; replies are un-masked before display.
 */
final class Masker
{
    private array $toToken = [];   // real => token
    private array $toReal = [];    // token => real
    private static ?array $parties = null;

    public function __construct(private ?int $conversationId)
    {
        if ($conversationId === null) return;
        foreach (DB::all('SELECT token, kind, real_value FROM ai_mask_map WHERE conversation_id = ?', [$conversationId]) as $r) {
            $this->toToken[$r['kind'] . '|' . $r['real_value']] = $r['token'];
            $this->toReal[$r['token']] = $r['real_value'];
        }
    }

    public function mask(string $text, bool $speakNames = false): string
    {
        // Aadhaar first (12 digits, often 4-4-4) — never needed by the model at all
        $text = preg_replace_callback('/\b\d{4}[ -]?\d{4}[ -]?\d{4}\b/', fn($m) => $this->token('AADHAAR', $m[0]), $text);
        $text = preg_replace_callback('/\b\d{2}[A-Z]{5}\d{4}[A-Z][1-9A-Z]Z[0-9A-Z]\b/i', fn($m) => $this->token('GSTIN', $m[0]), $text);
        $text = preg_replace_callback('/\b[A-Z]{5}\d{4}[A-Z]\b/i', fn($m) => $this->token('PAN', $m[0]), $text);
        $text = preg_replace_callback('/(?<!\d)(?:\+91[\s-]?)?[6-9]\d{4}[\s-]?\d{5}(?!\d)/', fn($m) => $this->token('PHONE', $m[0]), $text);
        $text = preg_replace_callback('/(?i:a\/?c(?:\s*no)?\.?|account(?:\s*number)?)\s*[:\-]?\s*(\d{9,18})/', fn($m) => str_replace($m[1], $this->token('BANK', $m[1]), $m[0]), $text);
        $text = preg_replace_callback('/[\w.+-]+@[\w-]+\.[\w.]+/', fn($m) => $this->token('EMAIL', $m[0]), $text);
        if ($speakNames) return $text;
        foreach (self::partyNames() as $name) {
            if (mb_strlen($name) < 4) continue;
            if (mb_stripos($text, $name) === false) continue;
            $text = preg_replace('/' . preg_quote($name, '/') . '/iu', $this->token('PARTY', $name), $text);
        }
        return $text;
    }

    /** Masks every string inside a tool result / structure. */
    public function maskDeep(mixed $v, bool $speakNames = false): mixed
    {
        if (is_string($v)) return $this->mask($v, $speakNames);
        if (is_array($v)) foreach ($v as $k => $x) {
            $kind = $speakNames ? match (strtolower((string)$k)) {
                'gstin', 'gst_no' => 'GSTIN',
                'pan', 'pan_no' => 'PAN',
                'aadhaar', 'aadhaar_no', 'aadhar', 'aadhar_no' => 'AADHAAR',
                'phone', 'phone_no', 'mobile', 'mobile_no' => 'PHONE',
                'bank_account', 'bank_account_no', 'bank_acct', 'account_number', 'account_no', 'bank_acct_enc' => 'BANK',
                default => null,
            } : null;
            $v[$k] = $kind && (is_string($x) || is_int($x)) && $x !== ''
                ? $this->token($kind, (string)$x) : $this->maskDeep($x, $speakNames);
        }
        return $v;
    }

    public function unmask(string $text): string
    {
        if (!$this->toReal) return $text;
        return preg_replace_callback('/\b(PARTY|GSTIN|PAN|PHONE|BANK|AADHAAR|EMAIL|PERSON)_\d{2,3}\b/', fn($m) => $this->toReal[$m[0]] ?? $m[0], $text);
    }

    public function unmaskDeep(mixed $v): mixed
    {
        if (is_string($v)) return $this->unmask($v);
        if (is_array($v)) { foreach ($v as $k => $x) $v[$k] = $this->unmaskDeep($x); }
        return $v;
    }

    /** What was sent as what (for the AI privacy screen). */
    public function map(): array
    {
        return array_map(fn($t, $r) => ['token' => $t, 'real' => $r], array_keys($this->toReal), $this->toReal);
    }

    private function token(string $kind, string $real): string
    {
        $real = trim($real);
        $key = "$kind|$real";
        if (isset($this->toToken[$key])) return $this->toToken[$key];
        $n = 1 + count(array_filter(array_keys($this->toReal), fn($t) => str_starts_with($t, $kind . '_')));
        $token = sprintf('%s_%02d', $kind, $n);
        if ($this->conversationId !== null) {
            DB::exec('INSERT INTO ai_mask_map (conversation_id, token, kind, real_value) VALUES (?,?,?,?) ON CONFLICT DO NOTHING', [$this->conversationId, $token, $kind, $real]);
        }
        $this->toToken[$key] = $token;
        $this->toReal[$token] = $real;
        return $token;
    }

    /** Ledger names of parties, longest first so "Chennai - Mach Impex" wins over "Mach Impex". */
    private static function partyNames(): array
    {
        if (self::$parties !== null) return self::$parties;
        $names = [];
        foreach (DB::all("SELECT l.name, l.party_name FROM ledgers l JOIN ledger_groups g ON g.id = l.group_id
                           WHERE g.name IN ('Sundry Creditors','Sundry Debtors') OR l.is_broker") as $r) {
            $names[] = $r['name'];
            if ($r['party_name']) $names[] = $r['party_name'];
        }
        foreach (DB::all('SELECT name FROM transporters') as $r) $names[] = $r['name'];
        usort($names, fn($a, $b) => mb_strlen($b) <=> mb_strlen($a));
        return self::$parties = array_values(array_unique($names));
    }
}
