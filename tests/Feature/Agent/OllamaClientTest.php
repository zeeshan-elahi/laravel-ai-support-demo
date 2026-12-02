<?php

namespace Tests\Feature\Agent;

use App\Agent\Contracts\LlmClient;
use App\Agent\OllamaClient;
use Illuminate\Http\Client\Request;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class OllamaClientTest extends TestCase
{
	private const SYSTEM = [['type' => 'text', 'text' => 'You are the assistant.', 'cacheControl' => ['type' => 'ephemeral']]];

	private const TOOLS = [[
		'name' => 'get_order',
		'description' => 'Look up an order.',
		'inputSchema' => ['type' => 'object', 'properties' => ['order_number' => ['type' => 'string']]],
		'strict' => true,
	]];

	private function client(): OllamaClient
	{
		return new OllamaClient(
			url: 'http://ollama.test:11434/',
			maxTokens: 500,
			contextLength: 8192,
			temperature: 0.0,
			think: false,
			timeoutSeconds: 30,
		);
	}

	public function test_a_text_answer_becomes_an_end_turn_reply(): void
	{
		Http::fake(['*' => Http::response([
			'model' => 'qwen3:8b',
			'message' => ['role' => 'assistant', 'content' => "Your order shipped.\n"],
			'done_reason' => 'stop',
			'prompt_eval_count' => 320,
			'eval_count' => 12,
		])]);

		$reply = $this->client()->send('qwen3:8b', self::SYSTEM, self::TOOLS, [['role' => 'user', 'content' => 'Where is it?']]);

		$this->assertSame('end_turn', $reply->stopReason);
		$this->assertSame('Your order shipped.', $reply->text);
		$this->assertSame(320, $reply->inputTokens);
		$this->assertSame(12, $reply->outputTokens);
		$this->assertSame([], $reply->toolUses);

		Http::assertSent(function (Request $request) {
			return $request->url() === 'http://ollama.test:11434/api/chat'
				&& $request['messages'][0] === ['role' => 'system', 'content' => 'You are the assistant.']
				&& $request['tools'][0]['function']['name'] === 'get_order'
				&& $request['tools'][0]['function']['parameters']['type'] === 'object'
				&& $request['options']['num_ctx'] === 8192
				&& $request['stream'] === false;
		});
	}

	public function test_a_tool_call_becomes_a_tool_use_reply(): void
	{
		Http::fake(['*' => Http::response([
			'message' => [
				'role' => 'assistant',
				'content' => '',
				'tool_calls' => [['function' => ['name' => 'get_order', 'arguments' => ['order_number' => 'LS-1001']]]],
			],
			'done_reason' => 'stop',
		])]);

		$reply = $this->client()->send('qwen3:8b', self::SYSTEM, self::TOOLS, [['role' => 'user', 'content' => 'Where is LS-1001?']]);

		$this->assertSame('tool_use', $reply->stopReason);
		$this->assertSame('get_order', $reply->toolUses[0]['name']);
		$this->assertSame(['order_number' => 'LS-1001'], $reply->toolUses[0]['input']);
		$this->assertNotSame('', $reply->toolUses[0]['id']);
		$this->assertSame('tool_use', $reply->content[0]['type']);
	}

	public function test_tool_history_is_sent_back_as_chat_messages(): void
	{
		Http::fake(['*' => Http::response(['message' => ['content' => 'Done.'], 'done_reason' => 'stop'])]);

		$this->client()->send('qwen3:8b', self::SYSTEM, self::TOOLS, [
			['role' => 'user', 'content' => 'Where is LS-1001?'],
			['role' => 'assistant', 'content' => [['type' => 'tool_use', 'id' => 'call_1', 'name' => 'get_order', 'input' => []]]],
			['role' => 'user', 'content' => [['type' => 'tool_result', 'toolUseID' => 'call_1', 'content' => '{"status":"shipped"}', 'isError' => false]]],
		]);

		Http::assertSent(function (Request $request) {
			$messages = $request['messages'];

			return str_contains($request->body(), '"arguments":{}')
				&& $messages[2]['tool_calls'][0]['function']['name'] === 'get_order'
				&& $messages[3] === ['role' => 'tool', 'tool_name' => 'get_order', 'content' => '{"status":"shipped"}'];
		});
	}

	public function test_a_cut_off_answer_is_reported_as_max_tokens(): void
	{
		Http::fake(['*' => Http::response(['message' => ['content' => 'Your ord'], 'done_reason' => 'length'])]);

		$reply = $this->client()->send('qwen3:8b', self::SYSTEM, self::TOOLS, [['role' => 'user', 'content' => 'Hi']]);

		$this->assertSame('max_tokens', $reply->stopReason);
	}

	public function test_an_http_error_is_thrown(): void
	{
		Http::fake(['*' => Http::response(['error' => 'model not found'], 404)]);

		$this->expectException(RequestException::class);

		$this->client()->send('missing', self::SYSTEM, self::TOOLS, [['role' => 'user', 'content' => 'Hi']]);
	}

	public function test_the_provider_setting_selects_the_local_client_without_an_api_key(): void
	{
		config(['agent.provider' => 'ollama', 'services.anthropic.key' => '']);

		$this->assertInstanceOf(OllamaClient::class, $this->app->make(LlmClient::class));
	}
}
