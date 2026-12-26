<?php

class Shops_Service_Bergcold
{
	// v2: only frost-protected operating points; tight reserves and part load are marked (stored v1 evidence stays as saved).
	public const RECOMMENDATION_POLICY = 'bergcold_adequate_top3_v2';
	// Fluid correction reasons a customer can act on (shown only when no machine can be recommended).
	private const FLUID_LIMITS = ['fluid_correction_freezing_limit_violated' => 'fluid_freezing', 'fluid_correction_concentration_outside_profile' => 'fluid_concentration'];
	// Counts read from item attributes. The website shows such a count only while its attribute is shown there (PD-02 P1);
	// counts of technical machine data stay shown, and calculation and evidence keep every count.
	public const COUNT_ATTRIBUTES = ['compressor_count' => 'Verdichteranzahl', 'circuit_count' => 'Kältekreisläufe'];
	// The attribute of each count by its key, else by its title (Items_Service_AttributeIdentity::field()).
	private const COUNT_FIELDS = ['Verdichteranzahl' => 'verdichteranzahl', 'Kältekreisläufe' => 'kaeltekreislaeufe'];

	// The counts of an attribute machine the website does not show: every attribute row of the count must be shown there.
	// Snapshot attributes belong to their machine (itemid = parentid), so the rows are found on the itemid index. The read
	// takes no lock: visibility only decides what is displayed, never the calculation or the evidence.
	public static function hiddenCounts(int $owner, int $itemId): array
	{
		$db = Zend_Db_Table::getDefaultAdapter();
		$rows = $db->fetchAll('SELECT a.attrkey, a.title, '.Items_Service_AttributeVisibility::where('website', 'a', 's').' AS shown FROM itematr a'
			.' LEFT JOIN itematrset s ON s.id = a.atrsetid AND s.parentid = a.parentid AND s.clientid = a.clientid AND s.deleted = 0'
			.' WHERE a.itemid = ? AND a.parentid = a.itemid AND a.clientid = ? AND a.deleted = 0 AND '.Items_Service_AttributeIdentity::fieldWhere(self::COUNT_FIELDS, 'a'), [$itemId, $owner]);
		$shown = [];
		foreach($rows as $row) {
			$field = Items_Service_AttributeIdentity::field($row, self::COUNT_FIELDS);
			if($field !== null) $shown[$field] = ($shown[$field] ?? true) && (bool)$row['shown'];
		}
		return array_keys(array_filter(self::COUNT_ATTRIBUTES, static fn(string $title): bool => !($shown[$title] ?? false)));
	}
	public function compare(array $settings, array $inputs, $choice = ''): array
	{
		return $this->run($settings, $inputs, $choice);
	}

	private function run(array $settings, array $inputs, $choice, ?callable $persist = null): array
	{
		return (new Items_Service_TechnicalDataset())->withPublishedBergcold($settings, $inputs, function($publication, $input, $evaluate) use ($choice, $persist) {
			$core = new Items_Service_BergcoldSelection(); $candidates = []; $proofs = []; $stages = []; $currencies = []; $limits = []; $outside = false; $smaller = false;
			foreach($publication->assignments() as $assignment) {
				try {
					$item = $publication->machine($assignment); $entry = $publication->entry($assignment);
					$evaluation = $evaluate($assignment);
					$fields = $entry->output_fields; $shown = in_array('price', $fields, true); $price = null;
					// Current list and special price of the article; the shown price is part of the evidence and of the choice.
					if($shown) { $code = (string)$item['currency']; $price = Shops_Service_InquirySelection::publicPrice($item, $code !== '' && ($currencies[$code] ??= (bool)Zend_Db_Table::getDefaultAdapter()->fetchOne('SELECT id FROM currency WHERE clientid = ? AND code = ? AND deleted = 0 LIMIT 1'.$publication->lock(), [$publication->owner(), $code]))); }
					$commercial = ['status' => 'review_required', 'base_price' => $price['list_price'] ?? null, 'currency' => $price['currency'] ?? null] + ($shown ? ['public_price' => $price] : []);
					$proof = $core->describe($evaluation, $input, $item, $commercial);
					// Customer-relevant limits of the medium explain an empty result; profiles and sources stay internal.
					if($proof === null) foreach(array_intersect_key(self::FLUID_LIMITS, array_flip($evaluation['fluid_correction']['reasons'] ?? [])) as $limit) $limits[$limit] = $limit;
					if($proof === null && $core::frost($evaluation, $input)['status'] === 'violated') { $limit = $core::medium($input) === null ? 'water_freezing' : 'fluid_freezing'; $limits[$limit] = $limit; }
					if($proof === null && preg_grep('/:outside_operating_envelope$/', $evaluation['violations'] ?? [])) $outside = true;
					if($proof === null) continue;
					if(Items_Service_TechnicalJson::compareDecimal(json_encode($proof['cooling_capacity_kW'], JSON_THROW_ON_ERROR), $input['required_cooling_kW']) < 0) { $smaller = true; continue; }
					$hidden = [];
					if($snapshot = $publication->attributeEvidence($assignment)) {
						$hidden = self::hiddenCounts($publication->owner(), (int)$item['id']);
						foreach($proof['compressors'] as $compressor) if($compressor['curve']['refrigerant'] !== $snapshot->compressor->refrigerant) throw new DomainException('BERGCOLD_ATTRIBUTE_REFRIGERANT');
						$proof['attribute_snapshot'] = $snapshot;
						unset($proof['selection_sha256']); $proof['selection_sha256'] = $core::digest($proof);
					}
					if(strlen($core::encode($proof)) > $core::MAX_EVIDENCE_BYTES) throw new RuntimeException('BERGCOLD evidence exceeds limit');
					$candidate = array_intersect_key($proof, array_flip(array_diff(['stage_key', 'cooling_capacity_kW', 'power_input_kW', 'compressor_cop', 'deviation_kW', 'deviation_percent', 'compressor_count'], $hidden)));
					$candidate['machine'] = ['sku' => (string)$item['sku'], 'title' => trim((string)$item['shoptitle']) ?: (string)$item['title']];
					// Refrigerant of the calculated base unit: its values apply to it, a requested other version is reviewed.
					if(($refrigerant = Shops_Service_InquirySummary::refrigerant($proof)) !== null) $candidate['refrigerant'] = $refrigerant;
					// Water-glycol: the corrected estimate with its medium and water reference; factors and sources stay internal.
					if(isset($proof['fluid_correction'])) $candidate['fluid'] = $proof['fluid_correction']['medium'] + ['reference_cooling_capacity_kW' => $proof['fluid_correction']['reference']['cooling_capacity_kW'], 'level' => $proof['fluid_correction']['level']];
					$candidate['hydraulics'] = self::hydraulics($proof['hydraulics']);
					$candidate['warnings'] = ['preliminary'];
					// A tight reserve (operator target) and part load of a clearly larger machine are named to the customer.
					foreach($proof['reserve']['classes'] as $class) $candidate['warnings'][] = $class === 'tight' ? 'tight_reserve' : 'part_load';
					foreach($proof['compressors'] as $compressor) {
						if($compressor['operating_region']['status'] !== 'inside' || $compressor['package']['status'] !== 'approved' || count($compressor['reasons']) > 1) $candidate['warnings'][] = 'missing_evidence';
						if(isset($compressor['curve']['refrigerant_assignment'])) $candidate['warnings'][] = 'planning_refrigerant_assignment';
					}
					if(in_array('circuit_count', $fields, true) && !in_array('circuit_count', $hidden, true)) $candidate['circuit_count'] = $proof['circuit_count'];
					if(in_array('description', $fields, true)) $candidate['description'] = self::summary($item);
					if($shown) {
						$candidate += ['base_price' => $price['list_price'] ?? null, 'offer_price' => $price['special_price'] ?? null, 'discount_percent' => $price['discount_percent'] ?? null, 'currency' => $price['currency'] ?? null];
						if($price === null) $candidate['warnings'][] = 'price_unavailable';
					}
					$candidate['warnings'] = array_values(array_unique($candidate['warnings']));
					$candidates[] = $candidate; $proofs[$item['sku']][$assignment->stage_key] = $proof;
				} catch(DomainException $e) { if($e->getCode() !== 404) throw $e; }
				catch(RuntimeException|InvalidArgumentException $e) {
					if($e->getMessage() === 'BERGCOLD evidence exceeds limit') throw $e;
					error_log('BERGCOLD public candidate rejected: '.$e->getMessage()); continue;
				}
			}
			// Without a recommendation and a medium limit, name the remaining customer-relevant cause: temperatures outside the compressor
			// operating limits of at least one machine, or every calculable machine smaller than the demand. Other causes stay general.
			if(!$candidates && !$limits) { if($outside) $limits['operating_limits'] = 'operating_limits'; elseif($smaller) $limits['capacity'] = 'capacity'; }
			$candidates = array_slice($core->rank($candidates), 0, 3);
			$recommendations = [];
			foreach($candidates as $candidate) {
				$stages[$candidate['machine']['sku']][] = $candidate['stage_key'];
				$recommendations[] = ['public' => $candidate, 'mapping' => $proofs[$candidate['machine']['sku']][$candidate['stage_key']]['selection_sha256']];
			}
			$ranking = $core::digest(['policy' => self::RECOMMENDATION_POLICY, 'recommendations' => $recommendations]);
			$evidence = []; $selected = null;
			foreach($candidates as &$candidate) {
				$candidate['stages'] = array_values(array_unique($stages[$candidate['machine']['sku']])); sort($candidate['stages'], SORT_STRING);
				$proof = $proofs[$candidate['machine']['sku']][$candidate['stage_key']];
				$proof['public_ranking'] = ['policy' => self::RECOMMENDATION_POLICY, 'recommendations_sha256' => $ranking];
				$candidate['choice'] = self::choice($publication, $input, $candidate);
				$evidence[$candidate['choice']] = $proof;
				if(is_string($choice) && hash_equals($candidate['choice'], $choice)) $selected = $candidate;
			}
			unset($candidate);
			$result = ['candidates' => $core->rank($candidates), 'selected' => $selected, 'invalid' => $choice !== '' && $choice !== null && $selected === null, 'inputs' => $input, 'eligible' => false] + ($limits ? ['limits' => array_values($limits)] : []);
			if(strlen(Items_Service_BergcoldSelection::encode($result)) > 131072) throw new DomainException('Public response exceeds limit');
			$publication->assertCurrent();
			if($persist) {
				if($result['invalid'] || $selected === null) throw new DomainException('Public selection changed', 409);
				$proof = $evidence[$selected['choice']];
				foreach($proof['compressors'] as &$compressor) $compressor['package'] = array_intersect_key($compressor['package'], array_flip(['id', 'dataset_key', 'revision', 'schema_version', 'payload_sha256', 'status', 'source_sha256s']));
				unset($compressor);
				unset($proof['selection_sha256']); $proof['selection_sha256'] = Items_Service_BergcoldSelection::digest($proof);
				return $persist($selected, $proof, $publication);
			}
			return $result;
		}, $persist !== null);
	}

	// A choice names one recommended machine with the values the visitor saw. Article maintenance that does not change them
	// (row IDs, descriptions, images, identical imports, configuration re-saves) keeps it valid; a changed price or result does not.
	// Customer-facing hydraulic design values; profiles, fluid revisions and mass flows stay in the internal evidence. Without
	// values only a reason the customer can act on is named (contradictory details, conditions outside the fluid data).
	// The short description of a machine as plain text for the model list.
	public static function summary(array $item): string
	{
		return mb_substr(html_entity_decode(strip_tags((string)($item['shopdescriptionshort'] ?? '')), ENT_QUOTES, 'UTF-8'), 0, 512);
	}

	private static function hydraulics(array $design): array
	{
		if($design['status'] !== 'calculated') {
			$notices = ['hydraulic_inputs_contradictory' => 'contradictory', 'fluid_or_hydraulic_extrapolation_forbidden' => 'outside_fluid_data', 'fluid_enthalpy_outside_table' => 'outside_fluid_data', 'fluid_freezing_limit_violated' => 'outside_fluid_data'];
			return ['status' => 'unavailable', 'notice' => $notices[$design['reasons'][0] ?? ''] ?? null];
		}
		return array_intersect_key($design, array_flip(['status', 'supply_degC', 'return_degC', 'machine_range', 'flow_status', 'hints'])) + [
			'temperature_spread_K' => array_intersect_key($design['temperature_spread_K'], array_flip(['value', 'source', 'min', 'max'])),
			'required' => array_intersect_key($design['required'], array_flip(['volume_flow_m3_h', 'known'])),
			'machine' => array_intersect_key($design['machine'], array_flip(['temperature_spread_K', 'return_degC', 'volume_flow_m3_h']))]
			// Pump pressure classes as design targets with the option codes that offer them; the internal loss stays in the evidence.
			+ (isset($design['pumps']) ? ['pumps' => array_intersect_key($design['pumps'], array_flip(['required_external_bar', 'suggested_class', 'status'])) + ['classes' => array_map(static fn(array $class): array => [
				'pressure_class' => $class['pressure_class'], 'available_pressure_bar' => $class['available_pressure_bar'],
				'options' => array_map(static fn(array $option): array => array_intersect_key($option, array_flip(['option_code', 'arrangement', 'speed_control'])), $class['options'])], $design['pumps']['classes'])]] : []);
	}

	private static function choice(Shops_Service_BergcoldPublication $publication, array $input, array $candidate): string
	{
		$identity = array_intersect_key($publication->identity(), array_flip(['publication_key', 'ownerid', 'siteid']));
		$values = array_intersect_key($candidate, array_flip(['cooling_capacity_kW', 'power_input_kW', 'compressor_cop', 'deviation_kW', 'deviation_percent', 'compressor_count', 'circuit_count', 'base_price', 'offer_price', 'discount_percent', 'currency', 'fluid', 'hydraulics']));
		ksort($values);
		return Items_Service_BergcoldSelection::digest(['policy' => self::RECOMMENDATION_POLICY, 'publication' => $identity, 'inputs' => $input, 'machine' => $candidate['machine']['sku'], 'stage_key' => $candidate['stage_key'], 'values' => $values]);
	}

	public function submit(array $form, array $values, array $data, string $token, ?callable $equipment = null): array
	{
		$existing = (new Shops_Model_DbTable_Inquirydata())->getByToken($token);
		if($existing) {
			if((int)$existing['formid'] !== (int)$form['id']) throw new DomainException('Inquiry token scope changed', 409);
			return ['id' => (int)$existing['id'], 'inserted' => false];
		}
		$config = Shops_Model_FormConfig::decode($form['fields']);
		$steps = Shops_Model_FormConfig::normalize($config); $settings = Shops_Model_FormConfig::bergcoldSettings($steps, $config['_settings']['selection']);
		$inputs = Shops_Service_InquirySelection::coolingInputs(array_column(array_merge(...array_values($steps)), null, 'name'), $settings, $values);
		if($inputs === null) throw new DomainException('Public selection changed', 409);
		return $this->run($settings, $inputs, $values[$settings['item_field']] ?? '', function($selected, $proof, $publication) use ($form, $data, $token, $inputs, $equipment) {
			$scope = $publication->evidence((object)($proof['machine'] + ['stage_key' => $proof['stage_key']])); $db = Zend_Db_Table::getDefaultAdapter();
			$current = $db->fetchRow('SELECT * FROM shopinquiryform WHERE id = ? AND shopid = ? AND clientid = ? AND deleted = 0 FOR UPDATE', [(int)$form['id'], $scope['siteid'], $scope['ownerid']]);
			if(!$current || $current['fields'] !== $form['fields']) throw new DomainException('Public selection changed', 409);
			$evidence = ['version' => 1, 'formid' => (int)$form['id'], 'shopid' => $scope['siteid'], 'clientid' => $scope['ownerid'], 'form_sha256' => hash('sha256', $form['fields']), 'token_sha256' => hash('sha256', $token), 'publication' => $scope, 'original_inputs' => $inputs, 'evidence' => $proof, 'saved_at' => gmdate('Y-m-d H:i:s')];
			// Chosen equipment of this machine, verified against the prices shown with it (absent without equipment choice).
			$chosen = $equipment ? $equipment($selected) : null;
			if($chosen !== null) {
				if($chosen['machine']['sku'] !== $selected['machine']['sku'] || $chosen['machine']['itemid'] !== (int)$proof['machine']['id']) throw new DomainException('Public selection changed', 409);
				$evidence['equipment'] = $chosen;
			}
			$evidence['sha256'] = Items_Service_BergcoldSelection::digest($evidence);
			if(strlen(Items_Service_BergcoldSelection::encode($evidence)) > Items_Service_BergcoldSelection::MAX_EVIDENCE_BYTES) throw new DomainException('Public evidence exceeds limit', 409);
			$data['_selection']['bergcold_public'] = $evidence;
			$data['_selection']['selected'] = ['itemid' => $proof['machine']['id'], 'sku' => $selected['machine']['sku'], 'title' => $selected['machine']['title']];
			$data['_selection']['eligible'] = false;
			foreach(['sku' => 'sku', 'titel' => 'title'] as $field => $key) if(array_key_exists($field, $data)) $data[$field] = $selected['machine'][$key];
			if(strlen(Items_Service_BergcoldSelection::encode($data)) > 65535) throw new DomainException('Public evidence exceeds storage limit', 409);
			$publication->assertCurrent();
			return (new Shops_Model_DbTable_Inquirydata())->saveOnce((int)$form['id'], $token, $data);
		});
	}
}
