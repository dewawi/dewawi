<?php

// The references by which product data files name the reference condition and the source data set of an attribute value
// (PD-02 P3): conditionkey@revision of the tenant's itematrcondition and dataset_key@revision of its technicaldataset,
// never the internal ids. One query per kind for many rows, so exports and imports read them in bulk.
class Items_Service_AttributeReferences
{
	public const PATTERN = '/^(.{1,128})@([1-9][0-9]{0,9})$/sD';

	public function __construct(private Zend_Db_Adapter_Abstract $db, private int $clientId)
	{
	}

	// The references of the conditions and data sets the rows name (conditionid, sourcedatasetid); removed conditions and
	// withdrawn data sets are named too, so that a file shows what the value names. ['conditions' => [id => reference],
	// 'datasets' => [id => reference]].
	public function references(array $rows): array
	{
		$ids = static fn(string $field): array => array_values(array_unique(array_map('intval', array_filter(array_column($rows, $field)))));
		$read = fn(string $sql, array $ids): array => $ids ? array_map('strval', $this->db->fetchPairs($sql . ' WHERE clientid = ? AND id IN (' . implode(',', $ids) . ')', [$this->clientId])) : [];
		return ['conditions' => $read("SELECT id, CONCAT(conditionkey, '@', revision) FROM itematrcondition", $ids('conditionid')),
			'datasets' => $read("SELECT id, CONCAT(dataset_key, '@', revision) FROM technicaldataset", $ids('sourcedatasetid'))];
	}

	// The usable conditions of the tenant by reference, reference => id; unknown and removed ones are missing. conditions()
	// and datasets() lock what they find for sharing until the transaction ends, as AttributeConditions::check() does: no
	// condition is removed and no data set or binding withdrawn while an import writes a value that names it.
	public function conditions(array $references): array
	{
		$wanted = $this->parse($references);
		if(!$wanted) return [];
		$found = [];
		foreach($this->db->fetchAll('SELECT id, conditionkey, revision FROM itematrcondition WHERE clientid = ? AND deleted = 0 AND conditionkey IN (' . $this->list(array_column($wanted, 0)) . ') LOCK IN SHARE MODE', [$this->clientId]) as $row) {
			$reference = $row['conditionkey'] . '@' . (int)$row['revision'];
			if(isset($wanted[$reference])) $found[$reference] = (int)$row['id'];
		}
		return $found;
	}

	// The approved data sets of the tenant by reference with the items they are bound to (by a technical profile of the item
	// that is not withdrawn, or as a file of the item), reference => ['id' => int, 'items' => int[]]; unknown and not
	// approved ones are missing.
	public function datasets(array $references): array
	{
		$wanted = $this->parse($references);
		if(!$wanted) return [];
		$found = [];
		foreach($this->db->fetchAll("SELECT id, dataset_key, revision, JSON_UNQUOTE(JSON_EXTRACT(payload_json, '$.record.file_ref.itemid')) AS fileitem FROM technicaldataset WHERE clientid = ? AND status = 'approved' AND dataset_key IN ("
			. $this->list(array_column($wanted, 0)) . ') LOCK IN SHARE MODE', [$this->clientId]) as $row) {
			$reference = $row['dataset_key'] . '@' . (int)$row['revision'];
			if(isset($wanted[$reference])) $found[$reference] = ['id' => (int)$row['id'], 'items' => ctype_digit((string)$row['fileitem']) ? [(int)$row['fileitem']] : []];
		}
		$ids = array_column($found, 'id', 'id');
		if($ids) foreach($this->db->fetchAll("SELECT datasetid, itemid FROM itemtechnicalprofile WHERE clientid = ? AND status <> 'withdrawn' AND datasetid IN (" . implode(',', $ids) . ') LOCK IN SHARE MODE', [$this->clientId]) as $profile) {
			foreach($found as $reference => $dataset) if($dataset['id'] === (int)$profile['datasetid']) $found[$reference]['items'][] = (int)$profile['itemid'];
		}
		return $found;
	}

	// reference => [key, revision] of the well-formed references.
	private function parse(array $references): array
	{
		$parsed = [];
		foreach($references as $reference) if(is_string($reference) && preg_match(self::PATTERN, $reference, $match)) $parsed[$reference] = [$match[1], (int)$match[2]];
		return $parsed;
	}

	private function list(array $values): string
	{
		return implode(',', array_map(fn(string $value): string => $this->db->quote($value), array_values(array_unique($values))));
	}
}
