<?php
declare(strict_types=1);

namespace App\Ai\Providers;

/**
 * One request shape for every model provider.
 *
 * $req = [
 *   'system'   => [['text' => string, 'cache' => bool], ...],   // stable blocks first (cached), volatile last
 *   'messages' => [['role' => 'user'|'assistant', 'parts' => [
 *                    ['text' => string] | ['image' => ['mime' => .., 'b64' => ..]] | ['audio' => ['mime' => .., 'b64' => ..]]
 *                  | ['tool_call' => ['id' => .., 'name' => .., 'args' => [..]]] | ['tool_result' => ['id' => .., 'name' => .., 'content' => string]]
 *                 ]]],
 *   'tools'    => [['name' => .., 'description' => .., 'schema' => JSON schema]],   // deterministic order
 *   'max_tokens' => int, 'json' => bool
 * ]
 * returns ['text' => string, 'tool_calls' => [['id','name','args']], 'usage' => ['in','out','cache_read','cache_write']]
 */
interface Provider
{
    public function chat(array $model, array $req, string $apiKey): array;
}
