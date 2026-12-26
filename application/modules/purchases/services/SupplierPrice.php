<?php

// The price of the document's supplier for an item taken up as a new purchase position: a supplier row of the item for
// the contact named in the document, of the current tenant only (never inherited from another client), valid on the
// document date (today without one), in the document currency (never converted) and counted in the item's unit, with the
// highest minimum quantity the position reaches. Without such a row, or when two fit equally, the item's general purchase
// price applies and the reason says why; the reasons never name prices of other suppliers. Supplier terms have no effect.
class Purchases_Service_SupplierPrice
{
	public const DOCUMENTS = ['quoterequest', 'purchaseorder'];

	// ['row' => the supplier row or null, 'reason' => null or one of date, currency, unit, quantity, tie, 'sku' => the
	// supplier's order number when its rows for the item name exactly one]. $itemUom is the title of the item's unit, null
	// when the item has none, '' when it is unknown; $uom is the unit of the position.
	public static function resolve(array $item, array $parent, string $document, string $uom, ?string $itemUom, float $quantity = 1.0): array
	{
		$none = ['row' => null, 'reason' => null, 'sku' => null];
		$client = Zend_Registry::get('Client');
		if (!in_array($document, self::DOCUMENTS, true) || (int)($parent['clientid'] ?? 0) !== (int)$client['id'] || (int)($item['id'] ?? 0) < 1) return $none;
		$db = Zend_Db_Table::getDefaultAdapter();
		$contacts = $db->fetchCol($db->select()->from('contact', ['id'])->where('clientid = ?', Items_Service_ItemSupplier::contactClient($client))
			->where('contactid = ?', (string)($parent['contactid'] ?? ''))->where('deleted = 0'));
		if (count($contacts) !== 1) return $none;
		$rows = $db->fetchAll($db->select()->from('itemsupplier', ['id', 'suppliersku', 'cost', 'currency', 'minorderqty', 'validfrom', 'validuntil'])
			->where('clientid = ?', (int)$client['id'])->where('itemid = ?', (int)$item['id'])->where('contactid = ?', (int)$contacts[0])->where('deleted = 0')->order('id'));
		$skus = array_values(array_unique(array_filter(array_map(static fn(array $row): string => trim((string)$row['suppliersku']), $rows), 'strlen')));
		$result = ['row' => null, 'reason' => null, 'sku' => count($skus) === 1 ? $skus[0] : null];
		$rows = array_filter($rows, static fn(array $row): bool => $row['cost'] !== null);
		if (!$rows) return $result;
		if ($itemUom !== null && $itemUom !== $uom) return ['reason' => 'unit'] + $result;
		$date = (string)($parent[$document . 'date'] ?? '') ?: date('Y-m-d');
		$rows = array_filter($rows, static fn(array $row): bool => ($row['validfrom'] === null || $row['validfrom'] <= $date) && ($row['validuntil'] === null || $row['validuntil'] >= $date));
		if (!$rows) return ['reason' => 'date'] + $result;
		$rows = array_filter($rows, static fn(array $row): bool => (string)$row['currency'] === (string)$parent['currency']);
		if (!$rows) return ['reason' => 'currency'] + $result;
		$rows = array_filter($rows, static fn(array $row): bool => (float)$row['minorderqty'] <= $quantity);
		if (!$rows) return ['reason' => 'quantity'] + $result;
		$highest = max(array_map(static fn(array $row): float => (float)$row['minorderqty'], $rows));
		$rows = array_values(array_filter($rows, static fn(array $row): bool => (float)$row['minorderqty'] === $highest));
		return count($rows) === 1 ? ['row' => $rows[0]] + $result : ['reason' => 'tie'] + $result;
	}
}
