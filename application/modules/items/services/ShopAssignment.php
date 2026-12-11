<?php

class Items_Service_ShopAssignment
{
	private ?int $clientId;
	private array $dbOptions;

	public function __construct(?int $clientId = null, $adapter = null)
	{
		$this->clientId = $clientId;
		$this->dbOptions = $adapter ? ['db' => $adapter] : [];
	}

	public function getShopOptions(): array
	{
		return ['0' => 'ITEMS_SHOP_NONE'] + $this->loadShopOptions();
	}

	public function getCategoryOptions(int $shopId): array
	{
		$options = ['0' => 'ITEMS_SHOP_CATEGORY_NONE'];

		if ($shopId <= 0 || !$this->findShop($shopId)) return $options;

		return $options + $this->loadCategoryOptions($shopId);
	}

	public function normalize(array $values, array $current): array
	{
		$hasShop = array_key_exists('shopid', $values);
		$hasCategory = array_key_exists('shopcatid', $values);

		$enabled = (int)($current['shopenabled'] ?? 0);

		if ($hasShop || $hasCategory) {
			$shopId = (int)($values['shopid'] ?? $current['shopid'] ?? 0);
			$shopChanged = $hasShop && $shopId !== (int)($current['shopid'] ?? 0);
			$categoryId = $hasCategory ? (int)$values['shopcatid'] : ($shopChanged ? 0 : (int)($current['shopcatid'] ?? 0));

			if ($shopId <= 0) {
				$shopId = 0;
				$categoryId = 0;
			} else {
				if (!$this->findShop($shopId)) throw new Items_Service_ImportValueError('Invalid shop assignment', 'reference_invalid', 'shopid');

				if ($categoryId > 0) {
					$category = $this->findCategory($categoryId);
					if (!$category || ($category['type'] ?? '') !== 'shop' || (int)($category['shopid'] ?? 0) !== $shopId) {
						throw new Items_Service_ImportValueError('Invalid shop category assignment', 'reference_invalid', 'shopcatid');
					}
				}
			}

			$values['shopid'] = $shopId;
			$values['shopcatid'] = $categoryId > 0 ? $categoryId : null;
			$enabled = $categoryId > 0 ? 1 : 0;
		}

		// Legacy CSV visibility is an assertion, never an independent publication switch.
		if (array_key_exists('shopenabled', $values)
			&& (!in_array($values['shopenabled'], [0, 1, '0', '1'], true) || (int)$values['shopenabled'] !== $enabled)) {
			throw new Items_Service_ImportValueError('Contradictory shopenabled: use shopid/shopcatid to change shop visibility', 'visibility', 'shopenabled');
		}

		if ($hasShop || $hasCategory) $values['shopenabled'] = $enabled;
		return $values;
	}

	public function getStatus(array $item): array
	{
		$shopId = (int)($item['shopid'] ?? 0);
		$categoryId = (int)($item['shopcatid'] ?? 0);

		if ($shopId <= 0) return ['state' => 'unassigned', 'message' => 'ITEMS_SHOP_ASSIGNMENT_UNASSIGNED'];
		if (!$this->findShop($shopId)) return ['state' => 'invalid', 'message' => 'ITEMS_SHOP_ASSIGNMENT_INVALID'];
		if ($categoryId <= 0) return ['state' => 'incomplete', 'message' => 'ITEMS_SHOP_ASSIGNMENT_INCOMPLETE'];

		$category = $this->findCategory($categoryId);
		if (!$category || ($category['type'] ?? '') !== 'shop' || (int)($category['shopid'] ?? 0) !== $shopId) {
			return ['state' => 'invalid', 'message' => 'ITEMS_SHOP_ASSIGNMENT_INVALID'];
		}

		return empty($item['shopenabled'])
			? ['state' => 'hidden', 'message' => 'ITEMS_SHOP_ASSIGNMENT_HIDDEN']
			: ['state' => 'assigned', 'message' => 'ITEMS_SHOP_ASSIGNMENT_ASSIGNED'];
	}

	protected function loadShopOptions(): array
	{
		return (new Admin_Model_DbTable_Shop())->getSelectOptions();
	}

	protected function loadCategoryOptions(int $shopId): array
	{
		return (new Admin_Model_DbTable_Category())->getParentSelectOptions('shop', $shopId);
	}

	protected function findShop(int $shopId): ?array
	{
		$db = new Admin_Model_DbTable_Shop($this->dbOptions);
		if ($this->clientId !== null) $db->setClientId($this->clientId);
		return $db->getById($shopId);
	}

	protected function findCategory(int $categoryId): ?array
	{
		$db = new Admin_Model_DbTable_Category($this->dbOptions);
		if ($this->clientId !== null) $db->setClientId($this->clientId);
		return $db->getById($categoryId);
	}
}
