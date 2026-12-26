<?php

// Identity and value form of technical attributes (PD-02 P1), one check for every write path: import, item form and
// position copy. attrkey names the same property across the items of a tenant, instancekey tells several values of one
// key on an item apart; both are fixed once stored. datatype describes the stored value, NULL is text; enum holds the code
// of a value the template of the item's technical group allows (PD-02 P4); unitcode is a code of the unit catalog
// (Items_Service_AttributeUnits, PD-02 P2).
class Items_Service_AttributeIdentity
{
	const KEY = '/^[a-z][a-z0-9_]{0,63}$/D';
	const INSTANCE = '/^[a-z0-9][a-z0-9_-]{0,63}$/D';
	const DATATYPES = ['text', 'number', 'boolean', 'enum'];
	const NUMBER = '/^-?(0|[1-9][0-9]*)(\.[0-9]+)?$/D';

	// Checked and normalized identity, data type, unit, level and value of one attribute row; empty strings are NULL.
	// Fields not in $values are not touched. A number given together with an empty unit is refused, as an import states
	// both; the item page saves one field at a time and only points a number without unit out. Throws
	// Items_Service_ImportValueError with the field and reason of the first fault.
	public static function normalize(array $values): array
	{
		foreach(['attrkey', 'instancekey', 'datatype', 'unitcode', 'visibility'] as $field) {
			if(!array_key_exists($field, $values)) continue;
			$value = $values[$field] === null ? '' : trim((string)$values[$field]);
			$values[$field] = $value === '' ? null : $value;
		}
		if(isset($values['attrkey']) && !preg_match(self::KEY, $values['attrkey'])) throw self::error('attribute_key', 'attrkey');
		if(isset($values['instancekey']) && !preg_match(self::INSTANCE, $values['instancekey'])) throw self::error('attribute_instance', 'instancekey');
		if(isset($values['instancekey']) && array_key_exists('attrkey', $values) && $values['attrkey'] === null) throw self::error('attribute_instance_without_key', 'instancekey');
		if(isset($values['datatype']) && !in_array($values['datatype'], self::DATATYPES, true)) throw self::error('attribute_datatype', 'datatype');
		if(isset($values['unitcode']) && !Items_Service_AttributeUnits::known($values['unitcode'])) throw self::error('attribute_unit', 'unitcode');
		if(($values['datatype'] ?? null) === 'number' && array_key_exists('unitcode', $values) && $values['unitcode'] === null) throw self::error('attribute_unit_missing', 'unitcode');
		if(isset($values['visibility'])) {
			try { $values['visibility'] = Items_Service_AttributeVisibility::level($values['visibility']); }
			catch(DomainException $error) { throw self::error('attribute_visibility', 'visibility'); }
		}
		if(array_key_exists('value', $values) && ($values['datatype'] ?? null) !== null && $values['value'] !== null && trim((string)$values['value']) !== '') {
			$values['value'] = self::value((string)$values['datatype'], (string)$values['value']);
		}
		return $values;
	}

	// The stored form of a value of a data type: a number with a point, no exponent or thousands separator; a boolean 1 or
	// 0. A comma or point is a decimal separator only where that is unambiguous: "12,5" and "0,125" yes, "1.250" or
	// "1,250" (a thousands separator in the other language) and "1.250,5" no.
	public static function value(string $datatype, string $value): string
	{
		$value = trim($value);
		if($datatype === 'boolean') {
			if($value !== '1' && $value !== '0') throw self::error('attribute_boolean', 'value');
			return $value;
		}
		if($datatype === 'enum') {
			if(!preg_match(self::INSTANCE, $value)) throw self::error('attribute_choice', 'value');
			return $value;
		}
		if($datatype !== 'number') return $value;
		if(substr_count($value, ',') + substr_count($value, '.') > 1) throw self::error('attribute_number', 'value');
		if(preg_match('/^-?[1-9][0-9]{0,2}[.,][0-9]{3}$/D', $value)) throw self::error('attribute_number_ambiguous', 'value');
		$value = str_replace(',', '.', $value);
		if(!preg_match(self::NUMBER, $value)) throw self::error('attribute_number', 'value');
		return $value;
	}

	// A new key derived from a title, as the item form offers it on the first save: lower case ASCII, umlauts spelled out,
	// other characters as one underscore. NULL if the title gives no letter to start with.
	public static function keyFromTitle(string $title): ?string
	{
		$key = strtolower(strtr(trim($title), ['ä' => 'ae', 'ö' => 'oe', 'ü' => 'ue', 'Ä' => 'ae', 'Ö' => 'oe', 'Ü' => 'ue', 'ß' => 'ss']));
		$ascii = @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $key);
		$key = trim((string)preg_replace('/[^a-z0-9]+/', '_', strtolower((string)$ascii)), '_');
		$key = substr((string)preg_replace('/^[^a-z]+/', '', $key), 0, 64);
		$key = rtrim($key, '_');
		return $key !== '' ? $key : null;
	}

	// Readers that need particular attributes name them as field => key (NULL: by title only), the field being the title
	// they were first known by. A row is the field of its key; otherwise, whatever key it has, the field of its trimmed
	// title (exact). A renamed attribute keeps its meaning through its key, and one without a key, or with a key of its own,
	// is still found by its title; a reader refuses a field it finds twice.
	public static function field(array $row, array $fields): ?string
	{
		$key = (string)($row['attrkey'] ?? '');
		if($key !== '' && ($field = array_search($key, $fields, true)) !== false) return (string)$field;
		$title = trim((string)($row['title'] ?? ''));
		return $title !== '' && array_key_exists($title, $fields) ? $title : null;
	}

	// The rows field() finds as an SQL condition over the attribute alias $alias.
	public static function fieldWhere(array $fields, string $alias = 'a'): string
	{
		$db = Zend_Db_Table::getDefaultAdapter();
		$list = static fn(array $values): string => implode(', ', array_map([$db, 'quote'], array_map('strval', $values)));
		$keys = array_filter($fields, static fn($key): bool => $key !== null);
		return '(' . ($keys ? $alias . '.attrkey IN (' . $list(array_values($keys)) . ') OR ' : '') . 'BINARY TRIM(' . $alias . '.title) IN (' . $list(array_keys($fields)) . '))';
	}

	// The next free instance of a key on an item, from 2 up: the first value keeps its identity without instance. The
	// caller holds the item lock, so no other write takes the same instance.
	public static function nextInstance(Zend_Db_Adapter_Abstract $adapter, int $clientId, int $parentId, string $key): string
	{
		$used = $adapter->fetchCol('SELECT instancekey FROM itematr WHERE clientid = ? AND parentid = ? AND attrkey = ? AND deleted = 0', [$clientId, $parentId, $key]);
		$next = 2;
		while(in_array((string)$next, $used, true)) $next++;
		return (string)$next;
	}

	// The unique key refuses a second active row of an identity (error 1062); the write paths report it as this reason.
	public static function duplicate(Throwable $error): bool
	{
		for(; $error; $error = $error->getPrevious()) {
			if(str_contains($error->getMessage(), 'itematr_active_identity')) return true;
		}
		return false;
	}

	private static function error(string $reason, string $field): Items_Service_ImportValueError
	{
		return new Items_Service_ImportValueError('Invalid attribute ' . $field, $reason, $field);
	}
}
