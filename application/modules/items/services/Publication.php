<?php
// The one item-level rule for public visibility; callers keep their tenant, website and category scope.
// Only the current range is public: the product status adds to the shop release and never replaces it.
class Items_Service_Publication
{
	public const LIFECYCLES = ['active', 'phasing_out'];
	// Ended products are never sold; their shop address answers as archive page only when released for it.
	public const ENDED_LIFECYCLES = ['discontinued', 'archived'];

	public static function where(string $alias = ''): array
	{
		$prefix = $alias === '' ? '' : $alias . '.';
		return [$prefix . 'deleted = 0', $prefix . 'shopenabled = 1', $prefix . "lifecycle IN ('" . implode("', '", self::LIFECYCLES) . "')"];
	}

	public static function apply(Zend_Db_Select $select, string $alias = ''): Zend_Db_Select
	{
		foreach (self::where($alias) as $where) $select->where($where);
		return $select;
	}

	// An ended item still assigned to its website and released as archive page: shown without price or cart, never listed,
	// searched or sold. A row loaded without a checked column has no archive page.
	public static function isArchivePublic(?array $item): bool
	{
		return $item !== null && array_key_exists('deleted', $item) && array_key_exists('shopenabled', $item) && array_key_exists('lifecycle', $item)
			&& array_key_exists('archivepublic', $item) && in_array($item['deleted'], [0, '0'], true) && in_array($item['shopenabled'], [1, '1'], true)
			&& in_array($item['lifecycle'], self::ENDED_LIFECYCLES, true) && in_array($item['archivepublic'], [1, '1'], true);
	}

	public static function isPublic(?array $item): bool
	{
		// A row loaded without a checked column is never public.
		return $item !== null && array_key_exists('deleted', $item) && array_key_exists('shopenabled', $item) && array_key_exists('lifecycle', $item)
			&& in_array($item['deleted'], [0, '0'], true) && in_array($item['shopenabled'], [1, '1'], true)
			&& in_array($item['lifecycle'], self::LIFECYCLES, true);
	}
}
