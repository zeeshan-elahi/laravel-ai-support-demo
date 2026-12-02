<?php

namespace Tests\Feature\Agent;

use App\Models\AgentRun;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class AgentExportTest extends TestCase
{
	use RefreshDatabase;

	public function test_exports_runs_with_steps_task_id_and_eval_verdict(): void
	{
		Storage::fake();
		$run = AgentRun::create(['question' => 'Where is my parcel?', 'model' => 'qwen3:8b', 'status' => 'completed', 'turns' => 1]);
		$run->steps()->create(['turn' => 1, 'stop_reason' => 'end_turn', 'text' => 'Which order number?']);

		$result = ['id' => 'missing-number', 'passed' => false, 'failures' => ['answer lacks /order number/'], 'run_id' => $run->id];
		$report = json_encode(['summary' => ['model' => 'qwen3:8b'], 'results' => [$result]]);
		Storage::put('agent-eval/report.json', $report);

		$this->artisan('agent:export')->assertSuccessful();

		$document = json_decode(Storage::get('agent-export/runs.json'), true);
		$exported = $document['runs'][0];

		$this->assertSame('missing-number', $exported['task_id']);
		$this->assertSame('completed', $exported['status']);
		$this->assertFalse($exported['eval']['passed']);
		$this->assertSame('Which order number?', $exported['steps'][0]['text']);
		$this->assertSame([$run->id], $document['evals'][0]['run_ids']);
	}
}
