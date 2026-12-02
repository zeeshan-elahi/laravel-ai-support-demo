<?php

namespace App\Console\Commands;

use App\Models\AgentRun;
use App\Models\AgentStep;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;

/**
 * Writes agent runs, their steps and the saved eval results to one JSON file, so
 * another application can display them without access to the database.
 */
class AgentExportCommand extends Command
{
	protected $signature = 'agent:export
		{--path=agent-export/runs.json : File to write, relative to the private storage disk}';

	protected $description = 'Export agent runs, steps and eval results as JSON';

	public function handle(): int
	{
		$tasks = require resource_path('agent-eval/tasks.php');
		$taskIds = array_column($tasks, 'id', 'question');
		[$evals, $verdicts] = $this->evalReports();

		$runs = AgentRun::query()->with('steps')->orderBy('id')->get();
		$exported = $runs->map(fn (AgentRun $run) => $this->runData($run, $taskIds, $verdicts))->all();

		$exportedAt = now()->toIso8601String();
		$document = ['exported_at' => $exportedAt, 'evals' => $evals, 'runs' => $exported];
		$json = json_encode($document, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
		$path = (string) $this->option('path');
		Storage::put($path, $json);

		$this->info(sprintf('Exported %d runs and %d eval reports to storage/app/private/%s', count($exported), count($evals), $path));

		return self::SUCCESS;
	}

	/**
	 * The saved eval summaries, and the pass/fail verdict of every run they cover.
	 *
	 * @return array{0: list<array<string, mixed>>, 1: array<int, array{passed: bool, failures: list<string>}>}
	 */
	private function evalReports(): array
	{
		$evals = [];
		$verdicts = [];
		$files = Storage::files('agent-eval');
		sort($files);

		foreach ($files as $file) {
			$contents = (string) Storage::get($file);
			$report = json_decode($contents, true);

			if (! is_array($report) || ! isset($report['summary'], $report['results'])) {
				continue;
			}

			$runIds = [];

			foreach ($report['results'] as $result) {
				if ($result['run_id'] === null) {
					continue;
				}

				$runIds[] = $result['run_id'];
				$verdicts[$result['run_id']] = ['passed' => $result['passed'], 'failures' => $result['failures']];
			}

			$name = basename($file, '.json');
			$evals[] = ['name' => $name, 'summary' => $report['summary'], 'run_ids' => $runIds];
		}

		return [$evals, $verdicts];
	}

	/**
	 * @param  array<string, string>  $taskIds  task id by question
	 * @param  array<int, array{passed: bool, failures: list<string>}>  $verdicts  by run id
	 * @return array<string, mixed>
	 */
	private function runData(AgentRun $run, array $taskIds, array $verdicts): array
	{
		$steps = $run->steps->map(fn (AgentStep $step) => $step->only([
			'turn',
			'stop_reason',
			'text',
			'tool_calls',
			'input_tokens',
			'output_tokens',
			'cache_write_tokens',
			'cache_read_tokens',
			'latency_ms',
		]))->all();

		$data = $run->only([
			'id',
			'question',
			'model',
			'answer',
			'refusal_category',
			'turns',
			'input_tokens',
			'output_tokens',
			'cache_write_tokens',
			'cache_read_tokens',
			'latency_ms',
		]);
		$data['status'] = $run->status->value;
		$data['cost_usd'] = (float) $run->cost_usd;
		$data['created_at'] = $run->created_at->toIso8601String();
		$data['task_id'] = $taskIds[$run->question] ?? null;
		$data['eval'] = $verdicts[$run->id] ?? null;
		$data['steps'] = $steps;

		return $data;
	}
}
