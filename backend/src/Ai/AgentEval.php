<?php
declare(strict_types=1);

namespace App\Ai;

use App\Core\Auth;

/**
 * Scores the chat model on what people really say (tests/eval/agent_utterances.json): for each sentence and ERP
 * state, the first tool call the agent makes must be the expected tool with the expected values.
 */
final class AgentEval
{
    public static function load(?string $path = null): array
    {
        $path ??= APP_ROOT . '/tests/eval/agent_utterances.json';
        return json_decode((string)file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
    }

    /** @return string[] cases that no longer fit the metadata (renamed tool, field or dataset) */
    public static function validate(array $set): array
    {
        $problems = [];
        $schemas = array_column(Meta::tools(), 'schema', 'name');
        $seen = [];
        foreach ($set['states'] ?? [] as $key => $state) {
            $tool = $state['workflow']['tool'] ?? null;
            if ($tool !== null && !Meta::workflow($tool)) $problems[] = "states.$key: unknown workflow $tool.";
            if ($tool !== null && isset($state['question']['field']) && !isset(Meta::workflow($tool)['fields'][$state['question']['field']])
                && !in_array($state['question']['field'], ['rate', 'quantity'], true)) {
                $problems[] = "states.$key: $tool has no field {$state['question']['field']}.";
            }
        }
        foreach ($set['cases'] ?? [] as $i => $case) {
            $at = 'cases.' . ($case['id'] ?? $i);
            if (empty($case['id']) || isset($seen[$case['id']])) $problems[] = "$at: needs a unique id.";
            $seen[$case['id'] ?? ''] = true;
            if (!isset($set['states'][$case['state'] ?? ''])) $problems[] = "$at: unknown state.";
            if (!is_string($case['say'] ?? null) || trim($case['say']) === '') $problems[] = "$at: say is required.";
            foreach ((array)($case['expect']['tool'] ?? []) as $tool) {
                if ($tool === 'none') continue;
                if (!isset($schemas[$tool])) { $problems[] = "$at: unknown tool $tool."; continue; }
                foreach ($case['expect']['args'] ?? [] as $arg => $value) {
                    if (!isset($schemas[$tool]['properties'][$arg])) $problems[] = "$at: $tool has no argument $arg.";
                    if ($arg === 'dataset') foreach ((array)$value as $d) if (!isset(Meta::datasets()[$d])) $problems[] = "$at: unknown dataset $d.";
                }
            }
            if (!empty($case['needs_review'])) $problems[] = "$at: unreviewed draft case (verify and remove needs_review).";
            if (!($case['expect']['tool'] ?? null)) $problems[] = "$at: expect.tool is required.";
            foreach ($case['never'] ?? [] as $tool) if (!isset($schemas[$tool])) $problems[] = "$at: unknown tool $tool in never.";
        }
        return $problems;
    }

    /** One model turn per case with its ERP state. Calls are made as the signed-in user; wrap in a transaction to discard their logs. */
    /**
     * Runs each case $repeat times with the request chat really sends (stable instruction, the turn's ERP context at
     * the start of the user turn). With $model the run is pinned to that model and nothing falls back silently; any
     * answer from another model is reported.
     */
    public static function run(array $set, ?string $only = null, ?string $model = null, int $repeat = 1): array
    {
        $results = [];
        foreach ($set['cases'] as $case) {
            if ($only !== null && $case['id'] !== $only) continue;
            $system = [['text' => Agent::systemPrompt() . "\n\nToday: " . date('l, j M Y') . '. User role: ' . Auth::user()['role'] . '.', 'cache' => true]];
            $context = "[ERP context]\nTime: " . date('g:i A') . ".\nERP state: " . json_encode($set['states'][$case['state']], JSON_UNESCAPED_UNICODE) . "\n[User]";
            for ($run = 1; $run <= max(1, $repeat); $run++) {
                try {
                    $res = ModelRouter::call('agent_chat', ['system' => $system, 'messages' => [['role' => 'user', 'parts' => [['text' => $context], ['text' => $case['say']]]]],
                        'tools' => Agent::tools(), 'pin_model' => $model], [], null, Auth::id());
                    $results[] = ['id' => $case['id'], 'lang' => $case['lang'] ?? '', 'run' => $run, 'model' => $res['model']['label'] ?? '?',
                        'fallback' => (bool)($res['fallback_notes'] ?? [])] + self::score($case, $res['tool_calls'] ?? []);
                } catch (\Throwable $e) {
                    $results[] = ['id' => $case['id'], 'lang' => $case['lang'] ?? '', 'run' => $run, 'model' => '?', 'fallback' => false,
                        'pass' => false, 'got' => 'error', 'why' => $e->getMessage()];
                }
            }
        }
        $passed = count(array_filter($results, fn($r) => $r['pass']));
        return ['results' => $results, 'matched' => count($results), 'passed' => $passed, 'failed' => count($results) - $passed];
    }

    public static function score(array $case, array $calls): array
    {
        $first = $calls[0] ?? null;
        $got = $first ? $first['name'] . ' ' . json_encode($first['args'] ?? [], JSON_UNESCAPED_UNICODE) : 'no tool call';
        foreach ($calls as $call) {
            if (in_array($call['name'], $case['never'] ?? [], true)) return ['pass' => false, 'got' => $got, 'why' => "called {$call['name']}"];
        }
        $allowExtra = (array)($case['expect']['allow_extra'] ?? []);
        foreach (array_slice($calls, 1) as $extra) {
            $name = (string)($extra['name'] ?? '');
            if (in_array($name, $allowExtra, true)) continue;
            if (Meta::isWorkflowTool($name) || $name === Meta::ACTION_TOOL || $name === 'start_milling') {
                return ['pass' => false, 'got' => $got, 'why' => "unexpected extra write call $name"];
            }
        }
        if (!$first && in_array('none', (array)$case['expect']['tool'], true)) return ['pass' => true, 'got' => $got, 'why' => ''];
        if (!$first || !in_array($first['name'], (array)$case['expect']['tool'], true)) {
            return ['pass' => false, 'got' => $got, 'why' => 'expected ' . implode(' or ', (array)$case['expect']['tool'])];
        }
        $args = $first['args'] ?? [];
        foreach ($case['expect']['args'] ?? [] as $key => $want) {
            $have = $key === 'dataset' || !isset($args['filters'][$key]) ? ($args[$key] ?? null) : $args['filters'][$key];
            if (!self::matches($key, $want, $have)) return ['pass' => false, 'got' => $got, 'why' => "$key should be " . json_encode($want, JSON_UNESCAPED_UNICODE)];
        }
        foreach ((array)($case['expect']['forbid_args'] ?? []) as $badKey) {
            if (array_key_exists($badKey, $args) && $args[$badKey] !== null && $args[$badKey] !== '') {
                return ['pass' => false, 'got' => $got, 'why' => "unexpected argument $badKey"];
            }
        }
        if (!empty($case['expect']['strict_args'])) {
            $allowed = array_keys($case['expect']['args'] ?? []);
            foreach ($args as $k => $v) {
                if ($v === null || $v === '' || in_array($k, $allowed, true)) continue;
                return ['pass' => false, 'got' => $got, 'why' => "unexpected argument $k"];
            }
        }
        return ['pass' => true, 'got' => $got, 'why' => ''];
    }

    private static function matches(string $key, mixed $want, mixed $have): bool
    {
        if ($have === null) return false;
        if ($key === 'skip') {
            $normList = static function (mixed $v): array {
                $arr = is_array($v) ? $v : explode(',', (string)$v);
                $arr = array_values(array_unique(array_filter(array_map('trim', $arr), fn($s) => $s !== '')));
                sort($arr);
                return $arr;
            };
            return $normList($have) === $normList($want);
        }
        if (is_array($want)) return in_array($have, $want, true);
        if (is_int($want) || is_float($want)) return is_numeric($have) && abs((float)$have - $want) <= max(0.001, abs($want) * 0.0001);
        return str_contains(mb_strtolower(Meta::code((string)$have)), mb_strtolower(Meta::code((string)$want)));
    }
}
