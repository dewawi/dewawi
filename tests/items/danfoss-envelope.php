<?php

if(PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$root = dirname(__DIR__, 2);
foreach(['TechnicalJson', 'TechnicalSchema', 'CompressorPolynomial', 'DanfossEnvelope'] as $class) require_once $root.'/application/modules/items/services/'.$class.'.php';
require_once __DIR__.'/fixtures/technical.php';
$checks = 0; $check = function($ok, $message) use (&$checks) { $checks++; if(!$ok) throw new RuntimeException($message); };
$reject = function($work, $message) use ($check) { try { $work(); } catch(DomainException|InvalidArgumentException $e) { $check(true, $message); return; } throw new RuntimeException('Expected rejection: '.$message); };
$adapter = new Items_Service_DanfossEnvelope(); $core = new Items_Service_CompressorPolynomial(); $models = [];
$point = fn($te, $tc) => (object)['Te_degC' => (string)$te, 'Tc_degC' => (string)$tc, 'temperature_unit' => 'degC'];
foreach($adapter->definitions()->groups as $key => $group) foreach($group->models as $model) {
	$r = technicalPolynomial(); $r->manufacturer_name = 'Danfoss'; $r->data->model = $model; $r->data->refrigerant = 'R454B'; $r->data->conditions->superheat_K = '8'; $r->data->electrical->execution_code = '4'; $before = Items_Service_TechnicalJson::encode($r);
	$result = $adapter->match($r); $models[] = $model; $envelope = $result['envelope'];
	$check($result['group'] === $key && $before === Items_Service_TechnicalJson::encode($r), 'Model assignment mutated polynomial');
	$check(str_contains($envelope->source_locator, $adapter->definitions()->sources->{$group->source}->document) && $result['source']->sha256 === $adapter->definitions()->sources->{$group->source}->sha256, 'Exact OEM evidence missing');
	$check($core->operatingRegion($envelope, $point(5, 50))['status'] === 'inside', 'Nominal point outside '.$model);
	$check($core->operatingRegion($envelope, $point(-15, 60))['status'] === 'outside', 'Unsupported cold-water/high-ambient point accepted');
	$check($core->operatingRegion($envelope, $point(0, 0.5))['status'] === 'outside', 'Low condensing point invented');
	foreach($envelope->vertices as $v) $check($core->operatingRegion($envelope, $point($v->Te, $v->Tc))['status'] === 'inside', 'Invalid polygon or vertex '.$key);
	[$a, $b] = $envelope->vertices; $check($core->operatingRegion($envelope, $point(((float)$a->Te + (float)$b->Te)/2, ((float)$a->Tc + (float)$b->Tc)/2))['status'] === 'inside', 'Edge excluded');
	foreach([['frequency_Hz' => '60'], ['speed_rpm' => '3500'], ['superheat_K' => '31'], ['suction_condition_mode' => 'RGT', 'return_gas_temperature_degC' => '20']] as $delta) {
		$bad = unserialize(serialize($r)); foreach($delta as $field => $value) $bad->data->conditions->$field = $value;
		$reject(fn() => $adapter->match($bad), 'Unproven operating conditions');
	}
	$bad = unserialize(serialize($r)); $bad->data->refrigerant = 'R410A'; $reject(fn() => $adapter->match($bad), 'Wrong refrigerant');
	$bad = unserialize(serialize($r)); $bad->data->electrical->execution_code = '3'; $reject(fn() => $adapter->match($bad), 'Conflicting electrical execution');
}
$check(count($models) === 26 && count(array_unique($models)) === 26, 'Incomplete or ambiguous 26-model mapping');
foreach(['HRH029U1', 'HRH038U1', 'HLH068T1', 'DSH090-3', 'DSH090-4-extra', 'HRH051U4'] as $model) {
	$r = technicalPolynomial(); $r->manufacturer_name = 'Danfoss'; $r->data->refrigerant = 'R454B'; $r->data->model = $model;
	$reject(fn() => $adapter->match($r), 'Unlisted execution accepted');
}
$r = technicalPolynomial(); $r->manufacturer_name = 'Danfoss'; $r->data->refrigerant = 'R454B'; $r->data->model = 'HRH029U4'; $r->data->conditions->superheat_K = '11.1'; $r->data->electrical->execution_code = null;
$reject(fn() => $adapter->match($r), 'SH11 graphic extrapolated to SH11.1');
echo "PASS: $checks conservative OEM envelope mapping, geometry, boundary and condition checks across 26 models / 6 source groups\n";
