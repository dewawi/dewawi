<?php

(function() use ($db, $service, $work, $root) {
	require_once $root.'/vendor/autoload.php'; require_once __DIR__.'/fixtures/danfoss.php';
	$count = 0; $check = function($ok, $message) use (&$count) { $count++; if(!$ok) throw new RuntimeException($message); };
	$reject = function($call, $message) use ($check) { try { $call(); } catch(RuntimeException|InvalidArgumentException|DomainException $e) { $check(true, $message); return; } throw new RuntimeException('Expected rejection: '.$message); };
	$documentDirectory = getenv('DEWAWI_DANFOSS_ENVELOPE_DIR'); $mapper = new Items_Service_DanfossEnvelope();
	if(!$documentDirectory) throw new RuntimeException('Supply the two identified OEM PDFs through DEWAWI_DANFOSS_ENVELOPE_DIR');
	$documents = $work.'/envelope-documents'; mkdir($documents);
	foreach($mapper->definitions()->sources as $source) { $file = $mapper->document($source->filename); copy($file['path'], $documents.'/'.$source->filename); }
	putenv('DEWAWI_DANFOSS_ENVELOPE_DIR='.$documents);
	$db->insert('client', ['id' => 500, 'company' => 'Synthetic envelope owner']); $db->insert('user', ['id' => 50, 'clientid' => 500, 'password' => '', 'activated' => 1]);
	$rights = json_encode(['item' => ['view','edit'], 'technicaldataset' => ['view','import','review']]);
	$db->insert('permission', ['userid' => 50, 'clientid' => 500, 'items' => $rights]); technicalContext(50, 500);
	$files = new Items_Service_TechnicalFiles(); $items = $originals = $plans = $derived = []; $unproven = 0;
	foreach($mapper->definitions()->groups as $group) foreach($group->models as $model) {
		$db->insert('item', ['clientid' => 500, 'sku' => 'ENV-'.$model, 'manufacturersku' => $model, 'title' => 'Synthetic '.$model]); $id = (int)$db->lastInsertId(); $items[$model] = $id;
		$dir = BASE_PATH.'/files/items/'.(new DEEC_Directory())->getUrl($id, 500); mkdir($dir, 0775, true);
		$isPlanning = in_array($model, Items_Service_TechnicalSchema::HRH_R454B_MODELS, true);
		writeSyntheticDanfoss($dir.'/envelope.xls', $model, $isPlanning ? 'R410A' : 'R454B');
		$book = (new PhpOffice\PhpSpreadsheet\Reader\Xls())->load($dir.'/envelope.xls'); $book->getSheet(1)->setCellValue('E17', 8); if($isPlanning) $book->getSheet(0)->setCellValue('E17', 11.1);
		(new PhpOffice\PhpSpreadsheet\Writer\Xls($book))->save($dir.'/envelope.xls'); $book->disconnectWorksheets();
		$preview = $files->preview($id, 'envelope.xls'); $base = $files->create($id, 'envelope.xls', 'compressor_polynomial', hash('sha256', Items_Service_TechnicalJson::encode($preview))); $files->activate($base);
		$originals[$model] = ['reference' => $base, 'archive' => $files->read($base), 'bytes' => file_get_contents($dir.'/technical/r1/data.json'), 'xls' => file_get_contents($dir.'/technical/r1/source.xls')];
		$plan = $files->envelopePreview($base); $plans[$model] = $plan;
		$check($plan['binding']['revision'] === 2 && $plan['status'] === 'pending' && $files->active($id) == $base && !is_dir($dir.'/technical/r2'), 'Preview changed article or did not propose r2');
		$created = $files->createEnvelope($base, $plan['sha256']); $derived[$model] = $created['reference'];
		$check($created['status'] === 'created' && $created['reference']->revision === 2 && $files->active($id) == $base, 'Creation activated or failed to register r2');
		$again = $files->createEnvelope($base, $plan['sha256']); $check($again['reference'] == $created['reference'] && !is_dir($dir.'/technical/r3'), 'Retry duplicated archive');
		$archive = $files->read($created['reference']); $check(count($archive->datasets) === 2 && count($archive->derivation->changes) === ($isPlanning ? 1 : 2), 'Condition set dropped or SH11.1 fabricated');
		foreach($archive->datasets as $index => $record) {
			$before = $originals[$model]['archive']->datasets[$index]; $data = clone $record->data; $data->operating_envelope = $before->data->operating_envelope;
			$check(Items_Service_TechnicalJson::encode($data) === Items_Service_TechnicalJson::encode($before->data) && Items_Service_TechnicalJson::encode($record->source) === Items_Service_TechnicalJson::encode($before->source), 'Original coefficients, precision, conditions or source changed');
			if($record->data->operating_envelope === null) $unproven++;
			$row = $db->fetchRow('SELECT * FROM technicaldataset WHERE clientid = 500 AND dataset_key = ? AND revision = 2', [$record->dataset_key]);
			$check($row['status'] === 'draft' && $row['approved'] === null && !str_contains($row['payload_json'], 'coefficients_C0_to_C9'), 'Derived data approved or duplicated in DB');
		}
		$check(file_get_contents($dir.'/technical/r1/data.json') === $originals[$model]['bytes'] && file_get_contents($dir.'/technical/r1/source.xls') === $originals[$model]['xls'] && file_get_contents($dir.'/technical/r2/source.xls') === $originals[$model]['xls'], 'Original archive or XLS bytes changed');
	}
	$check(count($derived) === 26 && $unproven === 5, '26 derived articles / five unproven standard curves not preserved');
	foreach($items as $model => $id) {
		$activated = $files->activateEnvelope($derived[$model], $originals[$model]['reference'], $plans[$model]['sha256']);
		$check($activated['status'] === 'active' && $files->active($id) == $derived[$model], 'Separate activation failed');
		$check($files->envelopePreview($derived[$model])['status'] === 'active', 'Already-enriched active archive proposed another revision');
	}
	$model = array_key_first($items); $id = $items[$model]; $base = $originals[$model]['reference']; $ref = $derived[$model];
	$reject(fn() => $files->createEnvelope($base, str_repeat('0', 64)), 'Forged preview');
	$currentPlan = $files->envelopePreview($ref); $files->activate($base);
	$reject(fn() => $files->createEnvelope($ref, $currentPlan['sha256']), 'Changed active source ignored'); $files->activate($ref);
	$dir = BASE_PATH.'/files/items/'.(new DEEC_Directory())->getUrl($id, 500);
	$bytes = file_get_contents($dir.'/technical/r1/data.json'); chmod($dir.'/technical/r1/data.json', 0644); file_put_contents($dir.'/technical/r1/data.json', 'tampered');
	$reject(fn() => $files->read($ref), 'Derived revision ignored changed parent'); file_put_contents($dir.'/technical/r1/data.json', $bytes); chmod($dir.'/technical/r1/data.json', 0444);
	$source = $mapper->definitions()->sources->hcj; $pdf = $documents.'/'.$source->filename; $pdfBytes = file_get_contents($pdf); file_put_contents($pdf, 'tampered');
	$reject(fn() => $files->read($ref), 'Missing/tampered PDF accepted'); $check($files->read($base)->revision === 1, 'Historical r1 depends on later PDF evidence'); file_put_contents($pdf, $pdfBytes);
	$db->update('item', ['manufacturersku' => 'WRONG'], ['id = ?' => $id]); $reject(fn() => $files->read($ref), 'Model mismatch'); $db->update('item', ['manufacturersku' => $model], ['id = ?' => $id]);
	$db->update('permission', ['items' => json_encode(['item' => ['view','edit'], 'technicaldataset' => ['view']])], ['userid = ?' => 50]);
	$reject(fn() => $files->envelopePreview($ref), 'Missing import permission'); $db->update('permission', ['items' => $rights], ['userid = ?' => 50]);
	technicalContext(20, 200); $reject(fn() => $files->read($ref), 'Foreign owner'); technicalContext(50, 500);
	Zend_Auth::getInstance()->clearIdentity();
	$reject(fn() => $files->envelopePreview($ref), 'Guest'); technicalContext(50, 500);
	$db->insert('client', ['id' => 501, 'parentid' => 500, 'company' => 'Synthetic shared child']); $db->insert('user', ['id' => 51, 'clientid' => 501, 'password' => '', 'activated' => 1]); $db->insert('permission', ['userid' => 51, 'clientid' => 501, 'items' => $rights]);
	technicalContext(51, 501, 500); $check($files->envelopePreview($ref)['status'] === 'active', 'Authorized parent-child sharing lost'); technicalContext(50, 500);
	file_put_contents($work.'/envelope-race.json', json_encode(['base' => $base, 'hash' => $plans[$model]['sha256']]));
	$race = function() use ($work, $reject) {
		$process = proc_open([PHP_BINARY, __DIR__.'/fixtures/technical-race.php', $work.'/mysql.sock', $work, 'envelope'], [0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']], $pipes);
		fclose($pipes[0]); $out = stream_get_contents($pipes[1]); $error = stream_get_contents($pipes[2]); fclose($pipes[1]); fclose($pipes[2]); $code = proc_close($process);
		return [$code, $out, $error];
	};
	$lock = fopen($dir.'/technical/.lock', 'c'); flock($lock, LOCK_EX); [$code, , $error] = $race(); flock($lock, LOCK_UN); fclose($lock);
	$check($code !== 0 && str_contains($error, 'Technical article busy'), 'Concurrent archive write bypassed file lock');
	$name = 'technical:'.sha1('technical_fresh:500'); $db->fetchOne('SELECT GET_LOCK(?, 0)', [$name]); [$code, , $error] = $race(); $db->fetchOne('SELECT RELEASE_LOCK(?)', [$name]);
	$check($code !== 0 && str_contains($error, 'Technical owner is busy'), 'Concurrent revision operation bypassed owner lock');
	require __DIR__.'/envelope-batch-db.php';
	technicalContext();
	echo "PASS: $count derived envelope checks (26 synthetic XLS archives, 52 retained datasets, exact coefficients, immutable r1, creation/retry/activation and five unproven standards)\n";
})();
