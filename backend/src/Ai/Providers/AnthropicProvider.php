<?php
declare(strict_types=1);

namespace App\Ai\Providers;

use Anthropic\Client;

/**
 * Claude through the official PHP SDK. The stable system blocks carry cache_control so the
 * repeated prefix (tools + rules) is read from the prompt cache instead of billed in full.
 */
final class AnthropicProvider implements Provider
{
    public function chat(array $model, array $req, string $apiKey): array
    {
        $client = new Client(apiKey: $apiKey);
        $system = [];
        $blocks = $req['system'] ?? [];
        $lastCached = null;
        foreach ($blocks as $i => $b) if (!empty($b['cache'])) $lastCached = $i;
        foreach ($blocks as $i => $b) {
            $block = ['type' => 'text', 'text' => $b['text']];
            if ($i === $lastCached) $block['cacheControl'] = ['type' => 'ephemeral'];
            $system[] = $block;
        }
        $messages = [];
        foreach ($req['messages'] as $m) {
            $content = [];
            foreach ($m['parts'] as $p) {
                if (isset($p['text'])) $content[] = ['type' => 'text', 'text' => $p['text']];
                elseif (($p['image']['mime'] ?? '') === 'application/pdf') $content[] = ['type' => 'document',
                    'source' => ['type' => 'base64', 'mediaType' => 'application/pdf', 'data' => $p['image']['b64']]];
                elseif (isset($p['image'])) $content[] = ['type' => 'image', 'source' => ['type' => 'base64', 'mediaType' => $p['image']['mime'], 'data' => $p['image']['b64']]];
                elseif (isset($p['pdf'])) $content[] = ['type' => 'document', 'source' => ['type' => 'base64', 'mediaType' => $p['pdf']['mime'], 'data' => $p['pdf']['b64']]];
                elseif (isset($p['tool_call'])) $content[] = ['type' => 'tool_use', 'id' => $p['tool_call']['id'], 'name' => $p['tool_call']['name'], 'input' => (object)($p['tool_call']['args'] ?: [])];
                elseif (isset($p['tool_result'])) $content[] = ['type' => 'tool_result', 'toolUseID' => $p['tool_result']['id'], 'content' => $p['tool_result']['content']];
            }
            if ($content) $messages[] = ['role' => $m['role'], 'content' => $content];
        }
        $args = ['model' => $model['model_id'], 'maxTokens' => $req['max_tokens'] ?? 4096, 'messages' => $messages];
        if ($system) $args['system'] = $system;
        if (!empty($req['tools'])) {
            $args['tools'] = array_map(fn($t) => ['name' => $t['name'], 'description' => $t['description'], 'inputSchema' => $t['schema']], $req['tools']);
        }
        try {
            $res = $client->messages->create(...$args);
        } catch (\Throwable $e) {
            $status = method_exists($e, 'getCode') ? (int)$e->getCode() : 0;
            if (str_contains(get_class($e), 'RateLimit')) $status = 429;
            throw new ProviderError($e->getMessage(), $status);
        }
        if ($res->stopReason === 'refusal') throw new ProviderError('Model declined this request', 400);
        $text = ''; $calls = [];
        foreach ($res->content as $block) {
            if ($block->type === 'text') $text .= $block->text;
            elseif ($block->type === 'tool_use') $calls[] = ['id' => $block->id, 'name' => $block->name, 'args' => (array)$block->input];
        }
        $u = $res->usage;
        return ['text' => $text, 'tool_calls' => $calls, 'usage' => [
            'in' => (int)$u->inputTokens, 'out' => (int)$u->outputTokens,
            'cache_read' => (int)($u->cacheReadInputTokens ?? 0), 'cache_write' => (int)($u->cacheCreationInputTokens ?? 0)]];
    }
}
