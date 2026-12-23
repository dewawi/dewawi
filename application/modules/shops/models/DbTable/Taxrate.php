<?php

class Shops_Model_DbTable_Taxrate extends DEEC_Model_DbTable_SiteEntity
{
	protected $_name = 'taxrate';
	protected ?string $siteField = null;

	public function getTaxRate(int $id): ?array
	{
		return $this->getById($id);
	}

	// The rate of an item's tax rate the shop may calculate with; null when it is missing, deleted or not from 0 to 100 %.
	// An explicit 0 % is a valid rate, a missing rate is not.
	public function getPublicRate(int $id): ?float
	{
		return $id > 0 ? self::validRate($this->getById($id)['rate'] ?? null) : null;
	}

	// Only the valid rates, by id.
	public function getTaxRates(): array
	{
		$taxrates = [];

		foreach ($this->fetchAll($this->getPublicSelect()) as $taxrate) {
			$rate = self::validRate($taxrate->rate);
			if ($rate !== null) $taxrates[(int)$taxrate->id] = $rate;
		}

		return $taxrates;
	}

	private static function validRate($rate): ?float
	{
		return is_numeric($rate) && is_finite((float)$rate) && (float)$rate >= 0 && (float)$rate <= 100 ? (float)$rate : null;
	}
}
