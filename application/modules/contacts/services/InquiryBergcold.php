<?php

class Contacts_Service_InquiryBergcold
{
	private function context(int $inquiryId): array
	{
		$view = (new Contacts_Service_InquiryTechnicalReview())->comparisonContext($inquiryId);
		if(!Items_Service_SelectionMethods::cooling($view['inquiry']['data']['_selection']['method'] ?? '')) throw new RuntimeException('BERGCOLD inquiry unavailable', 403);
		$stored = $this->stored($view['inquiry']['data'], $view['inquiry']);
		if($stored !== null) return ['inquiry' => $view['inquiry'], 'settings' => null, 'original_inputs' => $stored['original_inputs'], 'inputs' => $stored['evidence']['inputs']];
		$form = Shops_Model_FormConfig::decode($view['inquiry']['form_fields']);
		$steps = Shops_Model_FormConfig::normalize($form);
		$settings = Shops_Model_FormConfig::bergcoldSettings($steps, $form['_settings']['selection'] ?? []);
		if(!Items_Service_SelectionMethods::cooling($settings['method'] ?? '')) throw new RuntimeException('BERGCOLD inquiry unavailable', 403);
		$data = $view['inquiry']['data']; $original = [];
		foreach(['water_outlet_degC' => 'water_field', 'ambient_degC' => 'ambient_field', 'required_cooling_kW' => 'capacity_field'] as $key => $field) $original[$key] = $data[$settings[$field]] ?? null;
		return ['inquiry' => $view['inquiry'], 'settings' => $settings, 'original_inputs' => $original, 'inputs' => Items_Service_BergcoldSelection::inputs($original)];
	}

	private function stored(array $data, array $inquiry): ?array
	{
		$public = !isset($data['_selection']['bergcold']) && isset($data['_selection']['bergcold_public']);
		$record = $data['_selection']['bergcold'] ?? $data['_selection']['bergcold_public'] ?? null;
		if($record === null) return null;
		if(!is_array($record) || strlen(Items_Service_BergcoldSelection::encode($record)) > Items_Service_BergcoldSelection::MAX_EVIDENCE_BYTES + 4096 || !is_string($record['sha256'] ?? null)) throw new RuntimeException('BERGCOLD evidence integrity failure', 409);
		$hash = $record['sha256']; unset($record['sha256']);
		if(!hash_equals($hash, Items_Service_BergcoldSelection::digest($record))) throw new RuntimeException('BERGCOLD evidence integrity failure', 409);
		foreach(['clientid' => 'clientid', 'shopid' => 'shopid', 'formid' => 'formid'] as $key => $column) if(($record[$key] ?? null) !== (int)$inquiry[$column]) throw new RuntimeException('BERGCOLD evidence binding failure', 409);
		if($public ? !hash_equals($record['token_sha256'] ?? '', hash('sha256', $inquiry['token'])) : ($record['inquiryid'] ?? null) !== (int)$inquiry['id']) throw new RuntimeException('BERGCOLD evidence binding failure', 409);
		return $record + ['sha256' => $hash];
	}

	public function open(int $inquiryId): array
	{
		$view = $this->context($inquiryId);
		$view['saved'] = $this->stored($view['inquiry']['data'], $view['inquiry']); $view['comparison'] = null;
		$view['can_save'] = (new Contacts_Service_InquiryTechnicalReview())->canSave() && empty($view['inquiry']['quoteid']) && in_array($view['inquiry']['status'], ['new', 'in_progress'], true);
		if($view['saved'] === null) {
			$view['comparison'] = (new Items_Service_BergcoldAttributes())->compare($view['inputs']);
			foreach($view['comparison']['candidates'] as &$candidate) $candidate = $this->bind($candidate, $view);
			unset($candidate);
		}
		return $view;
	}

	private function bind(array $candidate, array $view): array
	{
		unset($candidate['selection_sha256']);
		$candidate['inquiryid'] = (int)$view['inquiry']['id']; $candidate['form_sha256'] = hash('sha256', $view['inquiry']['form_fields']);
		$candidate['selection_sha256'] = Items_Service_BergcoldSelection::digest($candidate);
		if(strlen(Items_Service_BergcoldSelection::encode($candidate)) > Items_Service_BergcoldSelection::MAX_EVIDENCE_BYTES) throw new RuntimeException('BERGCOLD evidence exceeds limit', 409);
		return $candidate;
	}

	public function save(int $inquiryId, string $choice): array
	{
		if(!preg_match('/^[a-f0-9]{64}$/D', $choice)) throw new InvalidArgumentException('Invalid BERGCOLD selection');
		$view = $this->context($inquiryId);
		if(!(new Contacts_Service_InquiryTechnicalReview())->canSave()) throw new RuntimeException('BERGCOLD write access denied', 403);
		$stored = $this->stored($view['inquiry']['data'], $view['inquiry']);
		if($stored !== null) {
			if(!hash_equals($stored['evidence']['selection_sha256'], $choice)) throw new RuntimeException('BERGCOLD selection already saved', 409);
			return $stored;
		}
		return (new Items_Service_BergcoldAttributes())->compare($view['inputs'], function($comparison) use ($view, $choice, $inquiryId) {
			foreach($comparison['candidates'] as &$candidate) $candidate = $this->bind($candidate, $view);
			unset($candidate);
			$candidates = array_values(array_filter($comparison['candidates'], fn($candidate) => hash_equals($candidate['selection_sha256'], $choice)));
			if(count($candidates) !== 1) throw new RuntimeException('BERGCOLD selection stale or unavailable', 409);
			$candidate = $candidates[0];
			$inquiries = new Contacts_Model_DbTable_Inquiry(); $db = $inquiries->getAdapter();
			$row = $inquiries->getByIdForUpdate($inquiryId);
			if(!$row) throw new RuntimeException('BERGCOLD inquiry unavailable', 403);
			$data = json_decode($row['data'], true, 32, JSON_THROW_ON_ERROR);
			$stored = $this->stored($data, $row);
			if($stored !== null) {
				if(!hash_equals($stored['evidence']['selection_sha256'], $choice)) throw new RuntimeException('BERGCOLD selection already saved', 409);
				return $stored;
			}
			$form = $db->fetchRow('SELECT fields FROM shopinquiryform WHERE id = ? AND shopid = ? AND clientid = ? AND deleted = 0 FOR UPDATE', [(int)$row['formid'], (int)$row['shopid'], (int)$row['clientid']]);
			if(!$form || $form['fields'] !== $view['inquiry']['form_fields'] || $data !== $view['inquiry']['data'] || !empty($row['quoteid']) || !in_array($row['status'], ['new', 'in_progress'], true)) throw new RuntimeException('BERGCOLD inquiry changed or finalized', 409);
			$stored = ['version' => 1, 'inquiryid' => $inquiryId, 'clientid' => (int)$row['clientid'], 'shopid' => (int)$row['shopid'], 'formid' => (int)$row['formid'], 'form_sha256' => hash('sha256', $form['fields']), 'evidence' => $candidate, 'original_inputs' => $view['original_inputs'], 'savedby' => (int)Zend_Registry::get('User')['id'], 'saved_at' => gmdate('Y-m-d H:i:s')];
			$stored['sha256'] = Items_Service_BergcoldSelection::digest($stored);
			$data['_selection']['bergcold'] = $stored;
			$this->stored($data, $row);
			$data['_selection']['selected'] = $candidate['machine']; $data['_selection']['eligible'] = false;
			$json = Items_Service_BergcoldSelection::encode($data);
			// The existing TEXT column must also retain the complete original request.
			if(strlen($json) > 65535) throw new RuntimeException('BERGCOLD_EVIDENCE_STORAGE', 409);
			$db->update('shopinquirydata', ['data' => $json], ['id = ?' => $inquiryId, 'clientid = ?' => (int)$row['clientid'], 'shopid = ?' => (int)$row['shopid']]);
			return $stored;
		});
	}
}
