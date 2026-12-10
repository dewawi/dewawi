<?php

// Reviewed conservative subsets of the identified OEM graphics, never a machine release.
class Items_Service_DanfossEnvelope
{
	public function definitions(): stdClass
	{
		return json_decode(file_get_contents(dirname(__DIR__).'/configs/danfoss-envelopes.json'), false, 32, JSON_THROW_ON_ERROR);
	}

	public function digest(): string { return hash('sha256', Items_Service_TechnicalJson::encode($this->definitions())); }

	public function match(stdClass $record): array
	{
		$r = (new Items_Service_TechnicalSchema())->dataset($record); $definitions = $this->definitions(); $group = null; $key = null;
		if($r->dataset_type !== 'compressor_polynomial' || $r->manufacturer_name !== 'Danfoss') throw new DomainException('DANFOSS_ENVELOPE_MODEL');
		foreach($definitions->groups as $name => $definition) if(in_array($r->data->model, $definition->models, true)) { $group = $definition; $key = $name; break; }
		if(!$group) throw new DomainException('DANFOSS_ENVELOPE_MODEL');
		if($r->data->refrigerant !== $group->refrigerant) throw new DomainException('DANFOSS_ENVELOPE_REFRIGERANT');
		foreach(['frequency_Hz', 'speed_rpm'] as $field) if($r->data->conditions->$field === null || Items_Service_TechnicalJson::compareDecimal($r->data->conditions->$field, $group->$field) !== 0) throw new DomainException('DANFOSS_ENVELOPE_EXECUTION');
		$electrical = $r->data->electrical;
		if($electrical->execution_code !== null && $electrical->execution_code !== '4') throw new DomainException('DANFOSS_ENVELOPE_EXECUTION');
		if(($electrical->phases !== null && $electrical->phases !== 3) || ($electrical->voltage_V !== null && ((float)$electrical->voltage_V < 380 || (float)$electrical->voltage_V > 415))) throw new DomainException('DANFOSS_ENVELOPE_EXECUTION');
		$sh = $r->data->conditions->superheat_K;
		if($r->data->conditions->suction_condition_mode !== 'superheat' || $sh === null || Items_Service_TechnicalJson::compareDecimal($sh, $group->superheat_min_K) < 0 || Items_Service_TechnicalJson::compareDecimal($sh, $group->superheat_max_K) > 0) throw new DomainException('DANFOSS_ENVELOPE_SUPERHEAT_UNPROVEN');
		$document = $definitions->sources->{$group->source};
		$locator = $document->document.' '.$document->revision.' '.$group->locator;
		$envelope = (object)['kind' => 'te_tc_polygon', 'unit' => 'degC', 'vertices' => $group->vertices, 'source_locator' => $locator];
		$warnings = ['conservative_graphical_subset', 'maximum_discharge_150C_requires_control', 'actual_hardware_execution_requires_review'];
		if($r->data->temperature_basis->Te === null || $r->data->temperature_basis->Tc === null) $warnings[] = 'saturation_basis_unverified';
		if(isset($r->data->refrigerant_assignment)) $warnings[] = 'planning_refrigerant_assignment_unchanged';
		return ['group' => $key, 'envelope' => $envelope, 'source' => (object)['filename' => $document->filename, 'sha256' => $document->sha256, 'locator' => $locator, 'revision' => $document->revision], 'warnings' => $warnings];
	}

	public function document(string $filename, ?string $expectedHash = null, ?Shops_Service_BergcoldPublication $publication = null): array
	{
		$directory = getenv('DEWAWI_DANFOSS_ENVELOPE_DIR');
		if(!is_string($directory) || realpath($directory) !== rtrim($directory, '/')) throw new DomainException('DANFOSS_ENVELOPE_DOCUMENT_DIRECTORY');
		if($expectedHash === null) foreach($this->definitions()->sources as $source) if($source->filename === $filename) $expectedHash = $source->sha256;
		if(!preg_match('/^AB[0-9]+en-[0-9]+\.pdf$/D', $filename) || !is_string($expectedHash) || !preg_match('/^[a-f0-9]{64}$/D', $expectedHash)) throw new DomainException('DANFOSS_ENVELOPE_DOCUMENT');
		$path = $directory.'/'.$filename;
		if(is_link($path) || realpath($path) !== $path || !is_file($path) || !is_readable($path) || filesize($path) > 8388608) throw new DomainException('DANFOSS_ENVELOPE_DOCUMENT_CHANGED');
		if($publication) $publication->verifyDocument($path, $expectedHash, filesize($path));
		elseif(!hash_equals($expectedHash, hash_file('sha256', $path))) throw new DomainException('DANFOSS_ENVELOPE_DOCUMENT_CHANGED');
		return ['path' => $path, 'sha256' => $expectedHash, 'bytes' => filesize($path)];
	}
}
