<?php

/**
 * Stand-in for the AI provider of the test web server (router.php) and the service checks: no request leaves the process.
 * It answers each call with the next scripted answer of <dir>/ai-standin.json (answers: a list; default: the answer once
 * the list is used up) and records each call (tenant, kind, time; never content) in <dir>/ai-calls.log and its end in <dir>/ai-ends.log. An answer may be
 * {"status": "ok"} (a valid result for a check or a suggestion, or "data" as given), any failure status of
 * DEEC_Ai_Provider, and may wait first: "delay" seconds, or "hold" until <dir>/ai-release exists (at most 60 s), and run
 * "sql" (synthetic test data only) before it answers, so a test can change rights or data during the call. With "record"
 * it also writes what it was sent (instruction and content) to <dir>/ai-prompts.log, for checks of synthetic data only.
 * "throw" ("runtime" or "error") ends the call with an unexpected fault of that kind, "fatal" ends the whole request
 * there with the time limit of PHP (a fatal error: only shutdown functions run), each after the call is logged as ended.
 */
final class MailAiStandIn implements DEEC_Ai_Provider
{
	public function __construct(private string $dir, private int $client) {}

	/** @return callable(int, array): DEEC_Ai_Provider */
	public static function factory(string $dir): callable
	{
		return static fn(int $client, array $access): DEEC_Ai_Provider => new self($dir, $client);
	}

	public function structured(string $instruction, string $content, array $schema, int $maxTokens): array
	{
		$kind = isset($schema['properties']['missing']) ? 'suggest' : 'check';
		$handle = fopen($this->dir . '/ai-standin.json', 'c+');
		flock($handle, LOCK_EX);
		$script = json_decode((string)stream_get_contents($handle), true) ?: [];
		$answer = !empty($script['answers']) ? array_shift($script['answers']) : ($script['default'] ?? ['status' => 'ok']);
		ftruncate($handle, 0);
		rewind($handle);
		fwrite($handle, json_encode($script));
		flock($handle, LOCK_UN);
		fclose($handle);
		file_put_contents($this->dir . '/ai-calls.log', json_encode(['client' => $this->client, 'kind' => $kind, 'at' => microtime(true)]) . "\n", FILE_APPEND | LOCK_EX);
		if (!empty($answer['record'])) file_put_contents($this->dir . '/ai-prompts.log', json_encode(['instruction' => $instruction, 'content' => $content], JSON_UNESCAPED_UNICODE) . "\n", FILE_APPEND | LOCK_EX);
		if (!empty($answer['hold'])) for ($wait = 0; $wait < 600 && !is_file($this->dir . '/ai-release'); $wait++) usleep(100000);
		if (!empty($answer['delay'])) usleep((int)($answer['delay'] * 1000000));
		if (!empty($answer['sql'])) Mail_Model_Database::adapter()->query($answer['sql']);
		file_put_contents($this->dir . '/ai-ends.log', json_encode(['client' => $this->client, 'kind' => $kind, 'at' => microtime(true)]) . "\n", FILE_APPEND | LOCK_EX);
		if (($answer['throw'] ?? '') === 'runtime') throw new RuntimeException('Stand-in fault');
		if (($answer['throw'] ?? '') === 'error') throw new Error('Stand-in fault');
		// As in production: errors are not displayed, so the fatal error ends the request with status 500.
		if (!empty($answer['fatal'])) { ini_set('display_errors', '0'); set_time_limit(1); for (;;); }
		$status = $answer['status'] ?? 'ok';
		if ($status !== 'ok') return ['status' => $status, 'usage' => null] + ($status === 'invalid' ? ['reason' => 'schema'] : []);
		$data = $answer['data'] ?? ($kind === 'suggest' ? ['reply' => "Guten Tag,\n\nvielen Dank für Ihre Nachricht. Wir melden uns mit dem Termin [Datum].\n\nMit freundlichen Grüßen", 'missing' => 'Termin eintragen']
			: ['category' => 'Service', 'priority' => 'normal', 'reply' => 'ja', 'reply_kind' => ['schriftlich'], 'summary' => 'Der Absender bittet um einen Termin.', 'next_step' => 'Termin abstimmen', 'deadline' => '']);
		return ['status' => 'ok', 'data' => $data, 'usage' => ['input' => 400, 'output' => 60]];
	}

	public function model(): string { return Mail_Service_Ai::MODEL; }
}
