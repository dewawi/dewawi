<?php

// The one decision which item attributes an output channel shows (PD-02 P1). An attribute and its group each carry
// a level: public, documents (customer documents only) or internal. The strictest level of attribute and group
// applies; an attribute of the technical selection (Items_Service_BergcoldAttributes::INTERNAL_KEYS by key,
// INTERNAL_TITLES by title) is always internal. Any other stored value counts as internal. When neither attribute nor
// group has a level, the channel keeps its previous rule. visible() and where() decide alike; structural rules of a channel (such as the website showing
// only groups with a title) stay with its reader.
class Items_Service_AttributeVisibility
{
	public const LEVELS = ['public', 'documents', 'internal'];

	// The highest level each channel shows: website pages, shop search, feed and structured data, marketplaces (eBay),
	// public inquiry, customer documents, the AI export, the full export and backups, and the internal views.
	public const CHANNELS = ['website' => 'public', 'search' => 'public', 'feed' => 'public', 'marketplace' => 'public', 'inquiry' => 'public',
		'documents' => 'documents', 'ai' => 'public', 'full' => 'internal', 'internal' => 'internal'];

	// The previous rule of a channel for attributes without any level: shown, shown unless an internal title, or not shown.
	private const LEGACY = ['website' => 'titled', 'search' => 'titled', 'feed' => 'none', 'marketplace' => 'titled', 'inquiry' => 'titled',
		'documents' => 'all', 'ai' => 'titled', 'full' => 'all', 'internal' => 'all'];

	private const RANK = ['public' => 1, 'documents' => 2, 'internal' => 3];

	// Whether $channel shows an attribute (title and visibility) of a group (visibility, or null without group).
	public static function visible(string $channel, array $attribute, ?array $group = null): bool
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
	// level; an unknown stored value is reported as internal.
	public static function decision(string $channel, array $attribute, ?array $group = null): array
	{
		$visible = self::visible($channel, $attribute, $group);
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
		return '((' . $attributeLevel . ' IS NULL AND ' . $groupLevel . ' IS NULL AND ' . $legacy . ') OR ((' . $attributeLevel . ' IS NOT NULL OR ' . $groupLevel . ' IS NOT NULL)'
			. ' AND ' . $rank($attributeLevel) . ' <= ' . $shown . ' AND ' . $rank($groupLevel) . ' <= ' . $shown . ' AND ' . ($shown < 3 ? 'NOT ' . $internalTitle : '1 = 1') . '))';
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
