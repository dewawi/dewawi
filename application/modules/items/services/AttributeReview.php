<?php

// Origin and check of technical attribute values (PE-7a). A value counts as checked only while the hash of its current
// state equals the hash its last check stored, so every change on any write path (item page, import, template, copy)
// shows it as changed since the check without a further write. Only a person with the right to edit items checks or
// unchecks a value, by an explicit action, with time and person from the session; imports and copies never check, and
// an import never turns a value from AI into another origin.
class Items_Service_AttributeReview
{
	// How a value was entered; NULL for values from before origins were recorded.
	public const ORIGINS = ['manual', 'import', 'ai', 'document', 'dataset'];
	// Values of these origins are unchecked until someone checks them.
	public const UNCHECKED = ['import', 'ai', 'document', 'dataset'];
	// The state a check covers: identity, data type, unit, title, value and display texts, reference condition and sources.
	public const HASHED = ['attrkey', 'instancekey', 'datatype', 'unitcode', 'title', 'value', 'description', 'uom', 'conditionid', 'sourcedatasetid', 'sourceclientid', 'sourceversionid', 'sourcepage'];

	// SHA-256 of the canonical JSON of the hashed fields in their order, every value a string and empty as null.
	public static function hash(array $row): string
	{
		$state = [];
		foreach(self::HASHED as $field) $state[$field] = isset($row[$field]) && (string)$row[$field] !== '' ? (string)$row[$field] : null;
		return hash('sha256', json_encode($state, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
	}

	// checked; changed (checked, changed since); unchecked (never checked, from an import, AI, a document or a data set); ''.
	public static function state(array $row): string
	{
		if(($row['reviewed'] ?? null) !== null) return hash_equals((string)($row['reviewhash'] ?? ''), self::hash($row)) ? 'checked' : 'changed';
		return in_array($row['origin'] ?? null, self::UNCHECKED, true) ? 'unchecked' : '';
	}

	// Whether an incoming value (an import row, a value read from a document) contradicts the stored one (PIM-132 L4):
	// null when it changes none of the checked fields it carries; 'checked' when it changes a value someone checked;
	// 'source' when it changes a value that came from a document or data set and does not come from that same source.
	// Anything else is an ordinary update. The caller shows a contradiction for a decision and never writes it silently.
	public static function conflict(array $stored, array $incoming): ?string
	{
		$plain = static fn($value): ?string => $value === null || (string)$value === '' ? null : (string)$value;
		$changed = false;
		foreach(self::HASHED as $field) if(array_key_exists($field, $incoming) && $plain($incoming[$field]) !== $plain($stored[$field] ?? null)) $changed = true;
		if(!$changed) return null;
		if(self::state($stored) === 'checked') return 'checked';
		if(!in_array($stored['origin'] ?? null, ['document', 'dataset'], true)) return null;
		$source = static fn(array $row, ?string $origin): array => [$origin, $plain($row['sourcedatasetid'] ?? null), $plain($row['sourceclientid'] ?? null), $plain($row['sourceversionid'] ?? null), $plain($row['sourcepage'] ?? null)];
		return $source($incoming, $incoming['origin'] ?? 'import') === $source($stored, $stored['origin']) ? null : 'source';
	}

	// The origin an import gives a value it creates or changes: a value from AI stays a value from AI, and $ai (an AI
	// export file) makes it one. 'ai' only counts as unchecked like 'import' and grants nothing: no check, no publication.
	public static function imported(?array $stored, bool $ai = false): string
	{
		return $ai || ($stored['origin'] ?? null) === 'ai' ? 'ai' : 'import';
	}
}
