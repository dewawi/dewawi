<?php

// The one decision which item attributes an output channel shows (PD-02 P1). An attribute and its group each carry
// a level: public, documents (customer documents only) or internal. The strictest level of attribute and group
// applies; an attribute of the technical selection (Items_Service_BergcoldAttributes::INTERNAL_KEYS by key,
// INTERNAL_TITLES by title) is always internal. Any other stored value counts as internal. When neither attribute nor
// group has a level, the channel keeps its previous rule. A value at a reference condition shows on a public channel
// and in customer documents only when that revision of the condition is released (PIM-132 E-5): of the value's tenant,
// not removed and marked public; a reader that does not read the release (CONDITION_FIELD) shows no such value.
// visible() and where() decide alike; structural rules of a channel (such as the website showing only groups with a
// title) stay with its reader.
class Items_Service_AttributeVisibility
{
	public const LEVELS = ['public', 'documents', 'internal'];

	// The highest level each channel shows: website pages, shop search, feed and structured data, marketplaces (eBay),
	// public inquiry, customer documents, the AI export, the product data files of the other profiles that come back to
	// maintain items (exchange), the full export and backups, and the internal views.
	public const CHANNELS = ['website' => 'public', 'search' => 'public', 'feed' => 'public', 'marketplace' => 'public', 'inquiry' => 'public',
		'documents' => 'documents', 'ai' => 'public', 'exchange' => 'public', 'full' => 'internal', 'internal' => 'internal'];

	// The previous rule of a channel for attributes without any level: shown, shown unless an internal title, or not shown.
	private const LEGACY = ['website' => 'titled', 'search' => 'titled', 'feed' => 'none', 'marketplace' => 'titled', 'inquiry' => 'titled',
		'documents' => 'all', 'ai' => 'titled', 'exchange' => 'titled', 'full' => 'all', 'internal' => 'all'];

	private const RANK = ['public' => 1, 'documents' => 2, 'internal' => 3];

	// The channels of level public without the release rule of reference conditions, by name: the exchange files of the
	// product data profiles general, technical and prices carry the internal key of a condition and come back to
	// maintain items, so they keep every value at a point (PIM-132 E-5, KO 13dfa2f). Every other public channel, also a
	// new one, and customer documents hide values at conditions that are not released; the full export and the internal
	// views keep them.
	public const CONDITION_EXEMPT = ['exchange'];

	// The field of an attribute row that holds conditionPublic(): 1 when its reference condition is released.
	public const CONDITION_FIELD = 'conditionpublic';

	// Whether $channel shows an attribute (title, visibility, conditionid and CONDITION_FIELD) of a group (visibility, or
	// null without group).
	public static function visible(string $channel, array $attribute, ?array $group = null): bool
	{
		return self::levelVisible($channel, $attribute, $group) && self::conditionShown($channel, $attribute);
	}

	// The SQL condition of the release over the attribute alias $attribute (from code only): no reference condition, or a
	// released one of the same tenant.
	public static function conditionWhere(string $attribute = 'a'): string
	{
		return '(' . $attribute . '.conditionid IS NULL OR ' . self::conditionPublic($attribute) . ')';
	}

	// The release of the reference condition of the attribute alias $attribute as 1 or 0, for the select list of a reader
	// (as CONDITION_FIELD).
	public static function conditionPublic(string $attribute = 'a'): string
	{
		return 'EXISTS (SELECT 1 FROM itematrcondition dw_released WHERE dw_released.id = ' . $attribute . '.conditionid AND dw_released.clientid = ' . $attribute . '.clientid'
			. ' AND dw_released.deleted = 0 AND dw_released.published = 1)';
	}

	// The ids among $ids of the reference conditions of tenant $clientId that are released, decided by conditionPublic(),
	// for rows that only name a condition, such as the rows of an import file.
	public static function publicConditions(Zend_Db_Adapter_Abstract $db, int $clientId, array $ids): array
	{
		$ids = array_values(array_unique(array_map('intval', $ids)));
		if(!$ids) return [];
		$named = '(SELECT id AS conditionid, clientid FROM itematrcondition WHERE clientid = ? AND ' . $db->quoteInto('id IN (?)', $ids) . ')';
		return array_fill_keys(array_map('intval', $db->fetchCol('SELECT dw_named.conditionid FROM ' . $named . ' dw_named WHERE ' . self::conditionPublic('dw_named'), [$clientId])), true);
	}

	// A public channel and customer documents show a value at a reference condition only with the release read; the
	// internal channels always. The AI export file and its import decide by it which values the file leaves out
	// (Items_Service_ProductProfiles::aiOmitted()).
	public static function conditionShown(string $channel, array $attribute): bool
	{
		return !self::conditionRule($channel) || ($attribute['conditionid'] ?? null) === null || (int)($attribute[self::CONDITION_FIELD] ?? 0) === 1;
	}

	private static function conditionRule(string $channel): bool
	{
		return self::RANK[self::channel($channel)] <= self::RANK['documents'] && !in_array($channel, self::CONDITION_EXEMPT, true);
	}

	private static function levelVisible(string $channel, array $attribute, ?array $group): bool
	{
		$shown = self::RANK[self::channel($channel)];
		$attributeLevel = $attribute['visibility'] ?? null;
		$groupLevel = $group['visibility'] ?? null;
		$internalTitle = self::internal($attribute);
		if($attributeLevel === null && $groupLevel === null) {
			return ['all' => true, 'titled' => !$internalTitle, 'none' => false][self::LEGACY[$channel]];
		}
		$rank = max(self::rank($attributeLevel), self::rank($groupLevel), $internalTitle ? 3 : 0);
		return $rank <= $shown;
	}

	// visible() with what decides it, for people: 'legacy' (no level, the channel's previous rule), 'title' (an internal
	// title of the technical selection), 'attribute' or 'group' (the stricter level, the attribute's on a tie), with that
	// level; an unknown stored value is reported as internal. 'condition' (without level) only when the release of the
	// reference condition alone hides the value.
	public static function decision(string $channel, array $attribute, ?array $group = null): array
	{
		$visible = self::levelVisible($channel, $attribute, $group);
		if($visible && !self::conditionShown($channel, $attribute)) return ['visible' => false, 'source' => 'condition', 'level' => null];
		$attributeLevel = $attribute['visibility'] ?? null;
		$groupLevel = $group['visibility'] ?? null;
		$known = static fn($level) => $level === null || isset(self::RANK[$level]) ? $level : 'internal';
		if(self::internal($attribute) && ($attributeLevel !== null || $groupLevel !== null || self::LEGACY[$channel] === 'titled')) {
			return ['visible' => $visible, 'source' => 'title', 'level' => 'internal'];
		}
		if($attributeLevel === null && $groupLevel === null) return ['visible' => $visible, 'source' => 'legacy', 'level' => null];
		$source = self::rank($attributeLevel) >= self::rank($groupLevel) ? 'attribute' : 'group';
		return ['visible' => $visible, 'source' => $source, 'level' => $known($source === 'attribute' ? $attributeLevel : $groupLevel)];
	}

	// The attributes (rows or arrays) of one group, or without group, that $channel shows, in their order.
	public static function filter(string $channel, iterable $attributes, ?array $group = null): array
	{
		$shown = [];
		foreach($attributes as $attribute) {
			if(self::visible($channel, is_array($attribute) ? $attribute : $attribute->toArray(), $group)) $shown[] = $attribute;
		}
		return $shown;
	}

	// The same decision as an SQL condition over the attribute alias $attribute and the group alias $group; without a
	// group alias the attribute is read without group, and a left-joined group that is missing has no level.
	public static function where(string $channel, string $attribute = 'a', ?string $group = 's'): string
	{
		$shown = self::RANK[self::channel($channel)];
		$db = Zend_Db_Table::getDefaultAdapter();
		$titles = implode(', ', array_map([$db, 'quote'], self::internalTitles()));
		$keys = implode(', ', array_map([$db, 'quote'], Items_Service_BergcoldAttributes::INTERNAL_KEYS));
		$internalTitle = '(LOWER(TRIM(COALESCE(' . $attribute . '.title, \'\'))) IN (' . $titles . ') OR COALESCE(' . $attribute . '.attrkey, \'\') IN (' . $keys . '))';
		$attributeLevel = $attribute . '.visibility';
		$groupLevel = $group === null ? 'NULL' : $group . '.visibility';
		$legacy = ['all' => '1 = 1', 'titled' => 'NOT ' . $internalTitle, 'none' => '1 = 0'][self::LEGACY[$channel]];
		$rank = static fn(string $level) => 'CASE WHEN ' . $level . ' IS NULL THEN 0 WHEN ' . $level . ' = \'public\' THEN 1 WHEN ' . $level . ' = \'documents\' THEN 2 ELSE 3 END';
		$where = '((' . $attributeLevel . ' IS NULL AND ' . $groupLevel . ' IS NULL AND ' . $legacy . ') OR ((' . $attributeLevel . ' IS NOT NULL OR ' . $groupLevel . ' IS NOT NULL)'
			. ' AND ' . $rank($attributeLevel) . ' <= ' . $shown . ' AND ' . $rank($groupLevel) . ' <= ' . $shown . ' AND ' . ($shown < 3 ? 'NOT ' . $internalTitle : '1 = 1') . '))';
		return self::conditionRule($channel) ? '(' . $where . ' AND ' . self::conditionWhere($attribute) . ')' : $where;
	}

	// The titles that are internal whatever their level, trimmed and lower case.
	public static function internalTitles(): array
	{
		return array_map(static fn(string $title): string => mb_strtolower(trim($title), 'UTF-8'), Items_Service_BergcoldAttributes::INTERNAL_TITLES);
	}

	public static function internalTitle(string $title): bool
	{
		return in_array(mb_strtolower(trim($title), 'UTF-8'), self::internalTitles(), true);
	}

	// An attribute only the technical selection reads, by its key or its title; a renamed one stays internal by its key.
	public static function internal(array $attribute): bool
	{
		return in_array((string)($attribute['attrkey'] ?? ''), Items_Service_BergcoldAttributes::INTERNAL_KEYS, true) || self::internalTitle((string)($attribute['title'] ?? ''));
	}

	// A stored level as entered: one of LEVELS, or null for none; anything else is refused.
	public static function level($value): ?string
	{
		if($value === null || $value === '') return null;
		if(!is_string($value) || !in_array($value, self::LEVELS, true)) throw new DomainException('ITEMS_ATTRIBUTE_VISIBILITY_INVALID');
		return $value;
	}

	private static function rank($level): int
	{
		return $level === null ? 0 : (self::RANK[$level] ?? 3);
	}

	private static function channel(string $channel): string
	{
		if(!isset(self::CHANNELS[$channel])) throw new InvalidArgumentException('Unknown attribute channel: ' . $channel);
		return self::CHANNELS[$channel];
	}
}
