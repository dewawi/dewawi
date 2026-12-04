<?php

class Contacts_Model_DbTable_Address extends DEEC_Model_DbTable_Entity
{
	protected $_name = 'address';

	private function geocodingTransaction(array $row, callable $save)
	{
		if (!Contacts_Model_AutomaticGeocoding::contactAddress($row)) return $save();
		$db = $this->getAdapter();
		$own = !$db->getConnection()->inTransaction();
		if ($own) $db->beginTransaction();
		try {
			$model = new Contacts_Model_AutomaticGeocoding($db);
			$model->lockContact($row);
			$before = $model->selected((int)$row['parentid'], (int)$row['clientid'], true);
			$result = $save();
			$after = $model->selected((int)$row['parentid'], (int)$row['clientid'], true);
			if (($before['id'] ?? null) !== ($after['id'] ?? null)) $this->refreshSelection($row);
			if ($own) $db->commit();
			return $result;
		} catch (Throwable $error) {
			if ($own) $db->rollBack();
			throw $error;
		}
	}

	public function create(array $data): int
	{
		if (Contacts_Model_AutomaticGeocoding::contactAddress($data)) {
			$data = array_replace($data, Contacts_Model_AutomaticGeocoding::newState($data));
			unset($data['latitude'], $data['longitude'], $data['geoupdated']);
		}
		$data['clientid'] = $this->getClientId();
		return $this->geocodingTransaction($data, fn() => parent::create($data));
	}

	public function updateById(int $id, array $data): void
	{
		$row = $this->getById($id);
		if (!$row) return;
		if (!Contacts_Model_AutomaticGeocoding::contactAddress($row)) { parent::updateById($id, $data); return; }
		$this->geocodingTransaction($row, function() use ($id, $data): void {
			$current = $this->getByIdForUpdate($id);
			if (!$current) return;
			if (Contacts_Model_AutomaticGeocoding::contactAddress($current)) {
				foreach (Contacts_Model_AutomaticGeocoding::POSTAL as $field) {
					if (array_key_exists($field, $data) && (string)$data[$field] !== (string)($current[$field] ?? '')) {
						$data = array_replace($data, Contacts_Model_AutomaticGeocoding::newState(array_replace($current, $data)), ['latitude' => null, 'longitude' => null, 'geoupdated' => null]);
						break;
					}
				}
			}
			parent::updateById($id, $data);
		});
	}

	private function refreshSelection(array $row): void
	{
		if (!Contacts_Model_AutomaticGeocoding::contactAddress($row)) return;
		$db = $this->getAdapter();
		$where = ['parentid = ?' => (int)$row['parentid'], 'clientid = ?' => (int)$row['clientid'], 'module = ?' => 'contacts', 'controller = ?' => 'contact', 'geoversion IS NOT NULL'];
		$db->update('address', ['geoversion' => bin2hex(random_bytes(16))], $where);
		$selected = (new Contacts_Model_AutomaticGeocoding($db))->selected((int)$row['parentid'], (int)$row['clientid'], true);
		if ($selected && !DEEC_Geoapify::validPoint($selected)) $db->update('address', Contacts_Model_AutomaticGeocoding::newState($selected), ['id = ?' => (int)$selected['id'], 'clientid = ?' => (int)$row['clientid']]);
	}

	public function deleteByIds(array $ids): int
	{
		$count = 0;
		foreach ($this->normalizeIds($ids) as $id) {
			if (!$this->getById($id)) continue;
			$this->updateById($id, ['deleted' => 1]);
			$count++;
		}
		return $count;
	}

	public function moveOrdering(int $id, string $direction): bool
	{
		$row = $this->getById($id);
		return $row ? $this->geocodingTransaction($row, fn() => parent::moveOrdering($id, $direction)) : false;
	}
}
