<?php

// Included only by the disposable database runner in technical-data.php: central fluid correction profiles use the existing
// technical import, immutable revisions, approval readiness, withdrawal and tenant scope.
require_once __DIR__.'/fixtures/fluid-correction.php';
(function() use ($service, $db, $encode) {
	technicalContext();
	$bundle = fn(array $datasets, array $context = []) => $encode((object)(['format' => 'dewawi-technical-import', 'format_version' => 1] + $context + ['datasets' => $datasets]));
	$import = fn(stdClass $profile, array $context = []) => $service->importJson($bundle([$profile], $context))['revisions']['technicaldataset:'.$profile->dataset_key.'@'.$profile->revision];
	$planning = $import(fluidCorrectionFixture('fixture:glycol:db'));
	$row = $db->fetchRow('SELECT * FROM technicaldataset WHERE id = ?', [$planning['id']]);
	checkTechnical($row['dataset_type'] === 'machine_fluid_correction' && $row['status'] === 'draft' && $row['data_owner'] === 'Synthetic test owner' && $row['manufacturer_name'] === 'Synthetic', 'Profile import lost its header');
	checkTechnical($import(fluidCorrectionFixture('fixture:glycol:db')) === $planning && (int)$db->fetchOne('SELECT COUNT(*) FROM technicaldataset WHERE dataset_key = ?', ['fixture:glycol:db']) === 1, 'Identical profile import created a revision');
	$changed = fluidCorrectionFixture('fixture:glycol:db'); $changed->data->rows[2]->cooling_capacity = '0.971';
	rejectsTechnical(fn() => $import($changed), 'Changed profile reused an immutable revision');
	$next = fluidCorrectionFixture('fixture:glycol:db', ['FIX-GLY-1', 'FIX-GLY-2'], ['R454B'], 2); $next->supersedes = (object)['dataset_key' => 'fixture:glycol:db', 'revision' => 1];
	$second = $import($next);
	checkTechnical($second['revision'] === 2 && (int)$db->fetchOne('SELECT supersedesid FROM technicaldataset WHERE id = ?', [$second['id']]) === $planning['id'], 'Profile revision chain lost');
	checkTechnical($service->load('machine_fluid_correction', 'fixture:glycol:db', 1)->data->assignment->machine_skus === ['FIX-GLY-1'], 'Historical profile revision changed');
	// Planning profiles calculate preliminary estimates but are never technically released.
	$status = $service->technicalStatus('technicaldataset', $planning['id']);
	checkTechnical($status['status'] === 'review_required' && in_array('planning_profile_not_releasable', $status['reasons'], true) && in_array('transfer_to_other_series_unconfirmed', $status['reasons'], true), 'Planning profile readiness');
	$evidence = fn(array $identity) => $encode((object)['scope_key' => 'glycol', 'rights_reference' => 'synthetic rights', 'engineering_reference' => 'synthetic review', 'source_sha256s' => [str_repeat('c', 64)]]);
	rejectsTechnical(fn() => $service->approve('technicaldataset', $planning['id'], $planning['sha256'], $evidence($planning)), 'Planning profile approved');
	$confirmed = fluidCorrectionFixture('fixture:glycol:confirmed'); $confirmed->data->usage = 'technically_confirmed'; $confirmed->data->missing_evidence = []; $confirmed->data->power_input_basis = 'compressor_power_input';
	$confirmed = $import($confirmed);
	$service->approve('technicaldataset', $confirmed['id'], $confirmed['sha256'], $evidence($confirmed));
	checkTechnical($service->technicalStatus('technicaldataset', $confirmed['id'])['status'] === 'approved', 'Complete confirmed profile not approvable');
	$service->withdraw('technicaldataset', $confirmed['id'], $confirmed['sha256'], 'synthetic withdrawal');
	checkTechnical($db->fetchOne('SELECT status FROM technicaldataset WHERE id = ?', [$confirmed['id']]) === 'withdrawn', 'Profile withdrawal');
	// The delivered reference needs the real source checksum and stays unreleased with all open points.
	$reference = json_decode(file_get_contents(__DIR__.'/../../docs/machine-fluid-correction-reference.json'));
	$before = (int)$db->fetchOne('SELECT COUNT(*) FROM technicaldataset');
	rejectsTechnical(fn() => $service->importJson(json_encode($reference)), 'Reference imported with checksum placeholder');
	$reference->datasets[0]->source->sha256 = str_repeat('f', 64); $reference->datasets[0]->dataset_key = 'fixture:glycol:maxa-reference';
	$saved = $service->importJson(json_encode($reference))['revisions']['technicaldataset:fixture:glycol:maxa-reference@1'];
	$status = $service->technicalStatus('technicaldataset', $saved['id']);
	foreach(['source_not_authorized_for_production', 'data_owner_missing', 'glycol_type_unconfirmed', 'fluid_correction_incomplete', 'fluid_correction_unassigned', 'planning_profile_not_releasable'] as $reason) checkTechnical(in_array($reason, $status['reasons'], true), 'Reference readiness lacks '.$reason);
	checkTechnical((int)$db->fetchOne('SELECT COUNT(*) FROM technicaldataset') === $before + 1, 'Reference import count');
	// The delivered planning profiles import as one bundle after the machines are added and stay drafts usable for planning.
	$planning = json_decode(file_get_contents(__DIR__.'/../../docs/machine-fluid-correction-glycol-planning.json'));
	foreach($planning->datasets as $dataset) { $dataset->dataset_key = 'fixture:'.$dataset->dataset_key; $dataset->data->assignment->machine_skus = ['FIX-GLY-1', 'FIX-GLY-2']; }
	$saved = $service->importJson(json_encode($planning))['revisions'];
	checkTechnical(count($saved) === 2 && $service->importJson(json_encode($planning))['revisions'] == $saved, 'Planning bundle import or identical reimport');
	foreach($saved as $revision) {
		$status = $service->technicalStatus('technicaldataset', $revision['id']);
		checkTechnical($db->fetchOne('SELECT status FROM technicaldataset WHERE id = ?', [$revision['id']]) === 'draft' && in_array('planning_profile_not_releasable', $status['reasons'], true) && !in_array('source_not_authorized_for_production', $status['reasons'], true) && !in_array('fluid_correction_incomplete', $status['reasons'], true), 'Planning bundle readiness');
	}
	// Profiles are tenant data; a child tenant reads the parent's profiles only through the existing items sharing.
	technicalContext(20, 200); rejectsTechnical(fn() => $service->load('machine_fluid_correction', 'fixture:glycol:db', 1), 'Foreign tenant profile read');
	technicalContext(11, 101, 100); checkTechnical($service->load('machine_fluid_correction', 'fixture:glycol:db', 2)->revision === 2, 'Parent profile sharing broken');
	technicalContext();
	echo "PASS: fluid correction profiles imported, revised, released and withdrawn through the technical dataset contract\n";
})();
