<?php

namespace App\Agent;

use App\Agent\Contracts\LlmClient;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * The agent on a local model through Ollama's /api/chat. The agent loop speaks in
 * content blocks (text, tool_use, tool_result); this class translates them to chat
 * messages on the way out and back to blocks on the way in. Prompt-cache markers
 * and the `strict` tool flag have no equivalent here and are left out.
 */
class OllamaClient implements LlmClient
{
	public function __construct(
		private readonly string $url,
		private readonly int $maxTokens,
		private readonly int $contextLength,
		private readonly float $temperature,
		private readonly bool $think,
		private readonly int $timeoutSeconds,
	) {}

	public function send(string $model, array $system, array $tools, array $messages): AgentReply
	{
		$chatMessages = $this->chatMessages($system, $messages);
		$chatTools = array_map($this->chatTool(...), $tools);
		$options = [
			'num_ctx' => $this->contextLength,
			'num_predict' => $this->maxTokens,
			'temperature' => $this->temperature,
		];
		$payload = [
			'model' => $model,
			'messages' => $chatMessages,
			'tools' => $chatTools,
			'stream' => false,
			'think' => $this->think,
			'options' => $options,
		];
		$endpoint = rtrim($this->url, '/').'/api/chat';

		$response = Http::timeout($this->timeoutSeconds)->post($endpoint, $payload)->throw();
		$body = $response->json();

		if (! is_array($body) || ! isset($body['message'])) {
			throw new RuntimeException('Ollama returned no message.');
		}

		return $this->reply($model, $body);
	}

	/**
	 * @param  list<array<string, mixed>>  $system
	 * @param  list<array<string, mixed>>  $messages
	 * @return list<array<string, mixed>>
	 */
	private function chatMessages(array $system, array $messages): array
	{
		$systemText = implode("\n\n", array_column($system, 'text'));
		$chatMessages = [['role' => 'system', 'content' => $systemText]];
		$toolNames = [];

		foreach ($messages as $message) {
			$role = $message['role'];
			$content = $message['content'];

			if (is_string($content)) {
				$chatMessages[] = ['role' => $role, 'content' => $content];

				continue;
			}

			if ($role === 'assistant') {
				$text = '';
				$toolCalls = [];

				foreach ($content as $block) {
					if ($block['type'] === 'text') {
						$text .= $block['text'];
					} elseif ($block['type'] === 'tool_use') {
						$toolNames[$block['id']] = $block['name'];
						// An empty argument list must still encode as a JSON object.
						$arguments = (object) $block['input'];
						$function = ['name' => $block['name'], 'arguments' => $arguments];
						$toolCalls[] = ['function' => $function];
					}
				}

				$assistantMessage = ['role' => 'assistant', 'content' => $text];

				if ($toolCalls !== []) {
					$assistantMessage['tool_calls'] = $toolCalls;
				}

				$chatMessages[] = $assistantMessage;

				continue;
			}

			// A user turn made of blocks carries tool results: one `tool` message each.
			foreach ($content as $block) {
				$toolUseId = $block['toolUseID'];
				$chatMessages[] = [
					'role' => 'tool',
					'tool_name' => $toolNames[$toolUseId] ?? '',
					'content' => $block['content'],
				];
			}
		}

		return $chatMessages;
	}

	/**
	 * @param  array<string, mixed>  $definition
	 * @return array<string, mixed>
	 */
	private function chatTool(array $definition): array
	{
		$function = [
			'name' => $definition['name'],
			'description' => $definition['description'],
			'parameters' => $definition['inputSchema'],
		];

		return ['type' => 'function', 'function' => $function];
	}

	/**
	 * @param  array<string, mixed>  $body
	 */
	private function reply(string $model, array $body): AgentReply
	{
		$message = $body['message'];
		$text = trim((string) ($message['content'] ?? ''));
		$content = [];
		$toolUses = [];

		if ($text !== '') {
			$content[] = ['type' => 'text', 'text' => $text];
		}

		foreach ($message['tool_calls'] ?? [] as $call) {
			$arguments = $call['function']['arguments'] ?? [];

			if (is_string($arguments)) {
				$arguments = json_decode($arguments, true);
			}

			// Anything that is not an object is passed on as empty input, so the tool's
			// validation rejects it and the model reads the error.
			if (! is_array($arguments)) {
				$arguments = [];
			}

			$id = $call['id'] ?? 'toolu_ollama_'.Str::random(16);
			$toolUse = ['id' => $id, 'name' => (string) ($call['function']['name'] ?? ''), 'input' => $arguments];
			$toolUses[] = $toolUse;
			$content[] = ['type' => 'tool_use'] + $toolUse;
		}

		$doneReason = $body['done_reason'] ?? null;
		$stopReason = match (true) {
			$doneReason === 'length' => 'max_tokens',
			$toolUses !== [] => 'tool_use',
			$doneReason === 'stop' => 'end_turn',
			default => $doneReason,
		};

		return new AgentReply(
			model: (string) ($body['model'] ?? $model),
			stopReason: $stopReason,
			content: $content,
			text: $text,
			toolUses: $toolUses,
			inputTokens: (int) ($body['prompt_eval_count'] ?? 0),
			outputTokens: (int) ($body['eval_count'] ?? 0),
		);
	}
}
