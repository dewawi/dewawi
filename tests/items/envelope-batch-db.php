<?php

// Runs inside the disposable envelope fixture; all articles and coefficients are synthetic.
require_once __DIR__.'/fixtures/bergcold-attributes.php';
$assignments = $machines = []; $models = array_keys($items);
foreach(range(0, 44) as $index) {
	$n = $index < 15 ? 1 : ($index < 30 ? 2 : ($index < 40 ? 4 : 8)); if($index === 30) $n = 8;
	$sku = 'ENV-MACHINE-'.str_pad((string)$index, 2, '0', STR_PAD_LEFT);
	$db->insert('item', ['clientid' => 500, 'sku' => $sku, 'manufacturersku' => 'SYNTHETIC-'.$index, 'title' => 'Synthetic envelope machine']); $machines[$sku] = (int)$db->lastInsertId();
	$assignments[$sku] = ['ENV-'.$models[$index % 26], $n, $n >= 4 ? intdiv($n, 2) : 1, 'R454B'];
}
bergcoldImportAttributes($assignments); $attributes = new Items_Service_BergcoldAttributes(); $batch = new Items_Service_DanfossEnvelopeBatch();
$input = ['required_cooling_kW' => '100', 'water_outlet_degC' => '10', 'ambient_degC' => '35'];
$result = $attributes->compare($input);
$check(count($result['candidates']) === 45 && array_sum(array_column($result['candidates'], 'compressor_count')) === 129 && !$result['rejected'], '26 envelopes / 45 machines / 129 compressor instances');
$historical = Items_Service_BergcoldSelection::encode($result); $enrichedPrepared = $attributes->preparePublication(); $bases = [];
foreach($items as $model => $id) {
	$preview = $files->preview($id, 'envelope.xls'); $bases[$model] = $files->create($id, 'envelope.xls', 'compressor_polynomial', hash('sha256', Items_Service_TechnicalJson::encode($preview))); $files->activate($bases[$model]);
}
$beforePrepared = $attributes->preparePublication(); $baseline = $db->fetchAll('SELECT * FROM technicaldataset ORDER BY id');
$plan = $batch->preview();
$check(count($plan['rows']) === 26 && !$plan['rejected_machines'] && $baseline === $db->fetchAll('SELECT * FROM technicaldataset ORDER BY id'), 'Batch preview did not discover exactly 26 or wrote DB');
foreach($plan['rows'] as $row) $check($row['base']->revision === 3 && $row['preview']['binding']['revision'] === 4, 'Batch preview wrong base/next revision');
$pending = $batch->execute($plan, 'activate');
$check($pending['completed'] === 0 && $pending['pending'] === 26 && count(array_filter($pending['rows'], fn($r) => $r['error'] === 'DANFOSS_ENVELOPE_CREATE_REQUIRED')) === 26, 'Batch activation created unconfirmed archives');
$first = $plan['rows'][0]; $firstId = $first['itemid']; $firstKey = $originals[$first['model']]['archive']->datasets[0]->dataset_key;
$db->query("CREATE TRIGGER envelope_registration_failure BEFORE INSERT ON technicaldataset FOR EACH ROW BEGIN IF NEW.clientid = 500 AND NEW.dataset_key = ".$db->quote($firstKey)." AND NEW.revision = 4 THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'synthetic registration failure'; END IF; END");
$partial = $batch->execute($plan, 'create'); $db->query('DROP TRIGGER envelope_registration_failure');
$check($partial['completed'] === 25 && $partial['failed'] === 1 && $partial['rows'][$firstId]['status'] === 'registration_failed' && $partial['rows'][$firstId]['reference']->revision === 4, 'Partial completion not reported accurately');
foreach($items as $model => $id) $check($files->active($id) == $bases[$model], 'Creation activated an article');
$created = $batch->execute($plan, 'create');
$check($created['completed'] === 26 && $created['failed'] === 0 && $created['rows'][$firstId]['reference'] == $partial['rows'][$firstId]['reference'], 'Safe retry did not reuse existing failed registration');
foreach($items as $model => $id) {
	$dir = BASE_PATH.'/files/items/'.(new DEEC_Directory())->getUrl($id, 500).'/technical';
	$check(!is_dir($dir.'/r5') && file_get_contents($dir.'/r1/data.json') === $originals[$model]['bytes'] && file_get_contents($dir.'/r4/source.xls') === $originals[$model]['xls'], 'Batch overwrote history or duplicated a revision');
}
$invalid = $plan; $invalid['expires'] = 0; $reject(fn() => $batch->execute($invalid, 'create'), 'Expired/tampered batch');
$changed = $assignments; $firstSku = array_key_first($changed); $changed[$firstSku][1] = 2; bergcoldImportAttributes($changed);
$reject(fn() => $batch->execute($plan, 'activate', $created['rows']), 'Stale attribute batch accepted'); bergcoldImportAttributes($assignments);
// Re-import produces new row identities, requiring a fresh operator preview even with identical CSV values.
$reject(fn() => $batch->execute($plan, 'create'), 'Repeated CSV import did not invalidate preview');
$plan = $batch->preview(); $created = $batch->execute($plan, 'create');
technicalContext(51, 501, 500); $reject(fn() => $batch->execute($plan, 'activate', $created['rows']), 'Another authorized actor reused operator plan'); technicalContext(50, 500);
$permission = $db->fetchOne('SELECT items FROM permission WHERE userid = 50'); $db->update('permission', ['items' => json_encode(['item' => ['view'], 'technicaldataset' => ['view']])], ['userid = ?' => 50]);
$reject(fn() => $batch->preview(), 'Batch missing write permission'); $db->update('permission', ['items' => $permission], ['userid = ?' => 50]);
technicalContext(20, 200); $reject(fn() => $batch->execute($plan, 'activate', $created['rows']), 'Foreign tenant batch'); technicalContext(50, 500);
$activated = $batch->execute($plan, 'activate', $created['rows']);
$check($activated['completed'] === 26 && $activated['failed'] === 0 && $activated['pending'] === 0, 'Separate batch activation incomplete');
$check($batch->execute($plan, 'activate', $created['rows'])['completed'] === 26, 'Activation retry not idempotent');
$after = $attributes->compare($input);
$check(count($after['candidates']) === 45 && array_sum(array_column($after['candidates'], 'compressor_count')) === 129 && Items_Service_BergcoldSelection::encode($result) === $historical, 'Active revision changed history or current comparison');
foreach($after['candidates'] as $candidate) $check($candidate['attribute_snapshot']['compressor']['archive']['revision'] === 4 && !$candidate['eligible'], 'New exact active identity missing or draft approved');
$check($batch->preview()['rows'][0]['preview']['status'] === 'active', 'Already enriched batch proposed new revision');
file_put_contents($work.'/bergcold-envelope-batch.json', json_encode(['itemid' => $firstId, 'ownerid' => 500, 'userid' => 50, 'documents' => $documents]));
echo "PASS: controlled 26-article batch, 45 machines / 129 instances, read-only preview, separate activation, partial failure, safe retry, scope, stale CSV and historical evidence\n";
require __DIR__.'/envelope-public-db.php';
