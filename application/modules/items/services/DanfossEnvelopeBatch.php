<?php

// One reviewed plan, per-article immutable writes, and a separate activation operation.
class Items_Service_DanfossEnvelopeBatch
{
	private function error(Throwable $e): string
	{
		error_log('Danfoss envelope batch: '.$e->getMessage());
		return preg_match('/^DANFOSS_[A-Z_]+$/D', $e->getMessage()) ? $e->getMessage() : 'DANFOSS_ENVELOPE_ARCHIVE_INVALID';
	}

	public function preview(): array
	{
		$context = (new Items_Service_TechnicalDataset())->fileContext(true);
		$selection = (new Items_Service_BergcoldAttributes())->revisionCandidates(); $rows = []; $files = new Items_Service_TechnicalFiles();
		foreach($selection['compressors'] as $compressor) {
			$row = ['itemid' => (int)$compressor['id'], 'sku' => $compressor['sku'], 'model' => $compressor['manufacturersku'], 'base' => $compressor['archive']];
			try { $row['preview'] = $files->envelopePreview($compressor['archive']); }
			catch(Throwable $e) { $row['error'] = $this->error($e); }
			$rows[] = $row;
		}
		$plan = ['version' => 1, 'ownerid' => $context['owner'], 'actorid' => $context['actor'], 'expires' => time() + 900, 'attribute_sha256' => $selection['attribute_sha256'], 'definition_sha256' => (new Items_Service_DanfossEnvelope())->digest(), 'rows' => $rows, 'rejected_machines' => $selection['rejected']];
		$plan['sha256'] = Items_Service_BergcoldSelection::digest($plan); return $plan;
	}

	public function execute(array $plan, string $operation, array $created = []): array
	{
		$context = (new Items_Service_TechnicalDataset())->fileContext(true);
		$hash = $plan['sha256'] ?? ''; $unsigned = $plan; unset($unsigned['sha256']);
		if(!in_array($operation, ['create','activate'], true) || ($plan['ownerid'] ?? null) !== $context['owner'] || ($plan['actorid'] ?? null) !== $context['actor'] || !is_int($plan['expires'] ?? null) || $plan['expires'] <= time() || !is_string($hash) || !hash_equals($hash, Items_Service_BergcoldSelection::digest($unsigned)) || !hash_equals($plan['definition_sha256'], (new Items_Service_DanfossEnvelope())->digest())) throw new DomainException('DANFOSS_ENVELOPE_PLAN_CHANGED');
		$fresh = (new Items_Service_BergcoldAttributes())->revisionCandidates();
		if(!hash_equals($plan['attribute_sha256'], $fresh['attribute_sha256'])) throw new DomainException('DANFOSS_ENVELOPE_ATTRIBUTES_CHANGED');
		$allowed = array_column($fresh['compressors'], null, 'id'); $files = new Items_Service_TechnicalFiles(); $results = [];
		foreach($plan['rows'] as $row) {
			$id = $row['itemid'];
			$result = ['itemid' => $id, 'sku' => $row['sku'], 'status' => 'pending'];
			try {
				if(!isset($allowed[$id]) || $allowed[$id]['sku'] !== $row['sku'] || $allowed[$id]['manufacturersku'] !== $row['model']) throw new DomainException('DANFOSS_ENVELOPE_BINDING');
				if(isset($row['error'])) { $result['status'] = 'blocked'; $result['error'] = $row['error']; }
				elseif($operation === 'create') $result = array_replace($result, $files->createEnvelope($row['base'], $row['preview']['sha256']));
				elseif(!isset($created[$id]['reference']) || !in_array($created[$id]['status'], ['created','active'], true)) $result['error'] = 'DANFOSS_ENVELOPE_CREATE_REQUIRED';
				else $result = array_replace($result, $files->activateEnvelope($created[$id]['reference'], $row['base'], $row['preview']['sha256']));
			} catch(Throwable $e) { $result['status'] = 'failed'; $result['error'] = $this->error($e); }
			$results[$id] = $result;
		}
		return ['operation' => $operation, 'rows' => $results, 'completed' => count(array_filter($results, fn($r) => in_array($r['status'], ['created','active'], true))), 'failed' => count(array_filter($results, fn($r) => isset($r['error']))), 'pending' => count(array_filter($results, fn($r) => $r['status'] !== 'active'))];
	}
}
