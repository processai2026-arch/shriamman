<?php
declare(strict_types=1);

namespace App\Ai;

/**
 * The truth about a conversation's ERP work, given to the model on every chat turn and with every Live Talk tool
 * reply: the open draft, its captured and skipped fields, the question or approval on screen, the next follow-up,
 * the last saved record and the owner's rules for the current step. The model may only claim what this shows.
 */
final class AgentState
{
    /** How long the last confirmation's receipt stays in the ERP state. */
    public const SAVED_SECONDS = 600;

    public static function snapshot(int $cid): array
    {
        $state = PurchaseConversation::state($cid);
        $tool = $state['active'] ?? null;
        $draft = $tool ? ($state[$tool] ?? []) : [];
        $out = ['workflow' => null];
        if ($tool === Meta::ACTION_TOOL && ($card = PurchaseConversation::currentCard($cid)) && isset($card['token'])) {
            $action = (string)Agent::tokenAction($card['token']);
            $out['workflow'] = ['tool' => $tool, 'name' => $card['workflow'] ?? $action, 'action' => $action];
            $out['approval'] = ['title' => $card['title'] ?? '', 'lines' => self::lines(self::redactLines($card['lines'] ?? [])),
                'confirm_phrase' => Meta::phrase($action),
                'how' => 'The user taps Yes or No, or says yes, no or the confirm phrase. Never confirm for them.'];
        } elseif ($tool && Meta::workflow($tool)) {
            $w = Meta::workflow($tool);
            $out['workflow'] = ['tool' => $tool, 'name' => $w['label']];
            $captured = [];
            foreach ($draft['fields'] ?? [] as $key => $value) {
                $f = $w['fields'][$key] ?? null;
                if (!$f || !empty($f['internal']) || $value === null || $value === '' || is_array($value)) continue;
                $captured[$f['label']] = !empty($f['private']) ? 'entered' : $value;
            }
            if ($captured) $out['captured'] = $captured;
            if ($skipped = array_map(fn($k) => Meta::label($tool, $k), $draft['skip'] ?? [])) $out['skipped'] = $skipped;
            $card = PurchaseConversation::currentCard($cid);
            if (($card['type'] ?? null) === 'purchase_question') {
                $field = (string)($card['field'] ?? '');
                $f = Meta::field($tool, $field);
                $out['question'] = array_filter(['field' => $field, 'label' => $card['reply_label'] ?? $field, 'text' => $card['text'] ?? '',
                    'choices' => $card['choices'] ?? [], 'can_skip' => (bool)($card['skip'] ?? false), 'format' => $f['format'] ?? null],
                    fn($v) => $v !== null && $v !== []);
            } elseif (($card['type'] ?? null) === 'confirm' && isset($card['token'])) {
                // Private values (GSTIN, PAN, phone, address…) stay on the owner's screen; the model only learns they were entered.
                $private = array_map(fn($f) => $f['label'], array_filter($w['fields'], fn($f) => !empty($f['private'])));
                $lines = self::lines(self::redactLines($card['lines'] ?? [], $private));
                $out['approval'] = ['title' => $card['title'] ?? '', 'lines' => $lines,
                    'confirm_phrase' => Meta::phrase((string)Agent::tokenAction($card['token'])),
                    'how' => 'The user taps Yes or No, or says yes, no or the confirm phrase. Never confirm for them.'];
            }
        }
        if ($follow = $state['arrival_question'] ?? null) {
            $out['follow_up'] = array_filter(['lorry_id' => $follow['load_id'] ?? null, 'step' => $follow['step'] ?? null,
                'question' => $follow['card']['text'] ?? null, 'choices' => $follow['card']['choices'] ?? null], fn($v) => $v !== null);
        }
        $aside = $state['set_aside'] ?? null;
        if ($aside && $aside !== $tool && isset($state[$aside]) && ($w = Meta::workflow($aside))) {
            $out['set_aside'] = ['tool' => $aside, 'name' => $w['label'],
                'how' => 'The user closed this draft to do something else. Do not bring it up. Only if they ask to continue it, call its tool: it resumes with what was entered.'];
        }
        // The receipt of the last confirmation is the model's only licence to say "saved". It lapses after a while, and
        // while another card is open it is marked as earlier work, so it is never read as the card on screen being saved.
        if (($saved = $state['last_saved'] ?? null) && strtotime((string)($saved['at'] ?? '')) >= time() - self::SAVED_SECONDS) {
            if (isset($out['approval']) || isset($out['question'])) {
                $saved['note'] = 'Saved before the card now on screen. The card on screen is not saved yet.';
            }
            $out['last_saved'] = $saved;
        }
        $stage = $tool ? Meta::stage($tool) : (isset($state['arrival_question']) ? 'planning' : null);
        if ($stage && ($rules = PurchaseRules::forStage($stage))) $out['rules'] = ['step' => $stage, 'apply' => $rules];
        return $out;
    }

    /** Plain words for cards, so the conversation history keeps what each one asked, showed or saved. */
    public static function describeCards(array $cards): string
    {
        $out = [];
        foreach ($cards as $c) {
            $out[] = match ($c['type'] ?? '') {
                'purchase_question' => '[ERP question] ' . ($c['text'] ?? '') . (!empty($c['choices']) ? ' Choices: ' . implode(', ', array_slice($c['choices'], 0, 8)) . '.' : '')
                    . (!empty($c['skip']) ? ' The user may skip it.' : ''),
                'confirm' => '[ERP approval card] ' . ($c['title'] ?? '') . ' ' . self::lineText(self::redactLines($c['lines'] ?? [])),
                'checklist' => '[ERP saved] ' . ($c['title'] ?? 'Checklist'),
                'lorry' => '[ERP lorry] ' . trim(($c['load']['vehicle_no'] ?? '') . ' Ref ' . ($c['load']['ref_no'] ?? '') . ' · ' . ($c['load']['status'] ?? '')),
                'table' => '[ERP table] ' . ($c['title'] ?? '') . ' · ' . count($c['rows'] ?? []) . ' rows' . self::tableDigest($c),
                'view' => '[ERP chart ' . ($c['view_id'] ?? '') . '] ' . ($c['title'] ?? '')
                    . (!empty($c['facts']) ? ': ' . implode(' ', array_slice((array)$c['facts'], 0, 3)) : ''),
                'needs_you' => '[ERP needs you] ' . count($c['items'] ?? []) . ' items'
                    . (($top = array_slice(array_filter(array_column($c['items'] ?? [], 'text')), 0, 2)) ? ': ' . implode('; ', $top) : ''),
                'notice' => '[ERP notice] ' . ($c['text'] ?? ''),
                'deal' => '[ERP deal] Ref ' . ($c['po']['ref_no'] ?? ''),
                'milling_yield_box' => '[ERP milling yield box] Batch ' . ($c['batch_no'] ?? '') . ' · ' . ($c['input_kg'] ?? 0) . ' kg input'
                    . (!empty($c['alert_hours']) ? " ({$c['alert_hours']}h timer)" : ''),
                default => '[ERP ' . ($c['type'] ?? 'card') . ']',
            };
        }
        return implode("\n", array_filter($out));
    }

    /** Short row digest (top 3 rows) so later turns keep key identifiers without re-reading the whole table. */
    private static function tableDigest(array $card): string
    {
        $rows = array_slice((array)($card['rows'] ?? []), 0, 3);
        if (!$rows) return '';
        $parts = [];
        foreach ($rows as $row) {
            if (!is_array($row)) continue;
            $cells = array_values(array_filter(array_map(fn($x) => trim((string)$x), array_slice($row, 0, 4)), fn($x) => $x !== ''));
            if ($cells) $parts[] = implode(' / ', $cells);
        }
        return $parts ? ' (' . mb_substr(implode('; ', $parts), 0, 220) . ')' : '';
    }

    /** Mask personal/bank/tax values (phone, GSTIN, PAN, email, address, account) before exposing card lines in model state/history. */
    private static function redactLines(array $lines, array $extraLabels = []): array
    {
        $out = [];
        foreach ($lines as $line) {
            if (!is_array($line) || count($line) < 2) { $out[] = $line; continue; }
            $label = (string)$line[0];
            $value = (string)$line[1];
            $isPrivate = in_array($label, $extraLabels, true)
                || (bool)preg_match('/^(?:phone|mobile|gstin|gst\s+number|pan|email|e-mail|postal\s+address|address|state(?:_name)?|bank|account(?:\s+(?:no|number))?|ifsc|aadhaar)$/i', trim($label));
            if ($isPrivate && !in_array($value, ['Skipped', '—', 'Unregistered', ''], true)) {
                $line[1] = 'entered';
            }
            $out[] = $line;
        }
        return $out;
    }

    private static function lines(array $lines): array
    {
        $out = [];
        foreach (array_slice($lines, 0, 24) as $line) {
            if (!is_array($line) || count($line) < 2) continue;
            $key = (string)$line[0];
            $val = (string)$line[1];
            $out[$key] = isset($out[$key]) ? $out[$key] . '; ' . $val : $val;
        }
        return $out;
    }

    private static function lineText(array $lines): string
    {
        return implode('; ', array_map(fn($k, $v) => "$k: $v", array_keys(self::lines($lines)), self::lines($lines)));
    }
}
