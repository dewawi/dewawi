<?php

// Bulk change of product status, end-of-sale date, archive page, brand, series, technical product group and purchase and
// sales approval for a list selection or all matches of the item list filter, and the usual supplier. preview() plans the change and keeps the plan for this user for 15 minutes; apply() locks the items, plans again
// and writes only an unchanged plan, so nothing changes that the user has not seen. Variants take brand and series from
// their main item; items another user is editing are skipped.
class Items_Service_BulkEdit
{
	public const LIMIT = 500;
	public const SHOWN = 50;
	private const TTL = 900;
	private const FIELDS = ['lifecycle', 'discontinuedate', 'archivepublic', 'brandid', 'seriesid', 'techgroupid', 'purchaseenabled', 'salesenabled'];
	private const INHERITED = ['brandid', 'seriesid'];
	// Brand, series and the technical product group are chosen from the tenant's offered lists; each variant keeps its own
	// technical product group, as its own template.
	private const REFERENCES = ['brandid', 'seriesid', 'techgroupid'];
	// Purchase and sales approval: allowed is stored as NULL (as on the item page), blocked as 0; each variant keeps its own.
	private const TRADE = ['purchaseenabled', 'salesenabled'];
	// The usual supplier is a contact, set through Items_Service_ItemSupplier: an item without it as supplier gets a row
	// without price or order number; existing rows, prices and terms stay. Needs the purchase price edit right and the right
	// to view contacts; each variant is an item of its own here.

	private Zend_Session_Namespace $session;
	private Items_Service_ItemSelection $selection;
	private Items_Model_DbTable_Item $itemDb;
	private Application_Controller_Action_Helper_Access $access;
	private array $references = [];

	public function __construct(?Zend_Session_Namespace $session = null)
	{
		$this->access = Zend_Controller_Action_HelperBroker::getStaticHelper('Access');
		$this->session = $session ?? new Zend_Session_Namespace('ItemBulkEdit');
		$this->selection = new Items_Service_ItemSelection();
		$this->itemDb = new Items_Model_DbTable_Item();
	}

	// $changes: field => posted value, '' keeps the field. Returns the plan with a confirmation token.
	public function preview(array $scope, array $changes): array
	{
		$this->requireEdit();
		$requested = $this->requested($changes);
		$selected = $this->selection->resolve($scope, self::LIMIT);
		if($selected['limited']) throw new DomainException('ITEMS_BULK_TOO_MANY');
		if(!$selected['ids']) throw new DomainException('ITEMS_BULK_EMPTY');
		$plan = $this->plan($selected['ids'], $requested);
		if(count($selected['ids']) + count(self::variantIds($plan)) > Items_Service_ItemSelection::LOCK_LIMIT) throw new DomainException('ITEMS_BULK_TOO_MANY');
		$token = bin2hex(random_bytes(32));
		$this->session->plan = ['token' => $token, 'expires' => time() + self::TTL, 'context' => $this->context(), 'ids' => $selected['ids'], 'requested' => $requested, 'plan' => $plan];
		return ['token' => $token, 'requested' => $requested, 'plan' => $plan];
	}

	// Writes the previewed plan; a plan that is now different is refused with ITEMS_BULK_CHANGED and nothing is written.
	public function apply(string $token): array
	{
		$this->requireEdit();
		$stored = $this->session->plan ?? null;
		if(!is_array($stored) || $token === '' || !hash_equals($stored['token'], $token) || $stored['expires'] < time() || $stored['context'] !== $this->context()) {
			throw new DomainException('ITEMS_BULK_EXPIRED');
		}
		$adapter = $this->itemDb->getAdapter();
		$adapter->beginTransaction();
		try {
			$variants = self::variantIds($stored['plan']);
			$this->selection->lock(array_merge($stored['ids'], $variants));
			$plan = $this->plan($stored['ids'], $stored['requested']);
			if($plan !== $stored['plan']) throw new DomainException('ITEMS_BULK_CHANGED');
			$lifecycles = [];
			$supplierService = new Items_Service_ItemSupplier();
			$suppliers = isset($stored['requested']['supplier']) ? $supplierService->forItems(array_keys($plan['changes'])) : [];
			foreach($plan['changes'] as $id => $fields) {
				if(isset($fields['supplier'])) {
					$existing = array_values(array_filter($suppliers[$id] ?? [], static fn(array $row): bool => (int)$row['contactid'] === $fields['supplier'][1]));
					if($existing) $supplierService->makeDefault((int)$existing[0]['id']);
					else $supplierService->add((int)$id, ['contactid' => (string)$fields['supplier'][1], 'isdefault' => '1']);
					unset($fields['supplier']);
				}
				if($fields) $this->itemDb->updateById((int)$id, array_map(static fn(array $change) => $change[1], $fields));
				if(isset($fields['lifecycle'])) $lifecycles[] = [(int)$id, $fields['lifecycle'][0], $fields['lifecycle'][1]];
				$inherited = array_intersect_key($fields, array_flip(self::INHERITED));
				if(isset($plan['variants'][$id]) && $inherited) (new Items_Service_Variant())->syncInheritedFields((int)$id, array_map(static fn(array $change) => $change[1], $inherited));
			}
			$this->itemDb->logLifecycle($lifecycles, 'bulk');
			$adapter->commit();
		} catch(Throwable $e) {
			$adapter->rollBack();
			if($e instanceof DomainException) unset($this->session->plan);
			throw $e;
		}
		unset($this->session->plan);
		return ['changed' => count($plan['changes']), 'variants' => count($variants), 'skipped' => count($plan['skipped']), 'created' => count($plan['created'])];
	}

	private static function variantIds(array $plan): array
	{
		return $plan['variants'] ? array_merge(...array_values($plan['variants'])) : [];
	}

	public function clear(): void
	{
		unset($this->session->plan);
	}

	// Validated target values: lifecycle code, Y-m-d or null, 0 or 1 for the archive page, null (allowed) or 0 (blocked) for an
	// approval, brand, series or technical product group id or null for none.
	private function requested(array $changes): array
	{
		$requested = [];
		$supplier = $changes['supplier'] ?? '';
		if(!is_string($supplier)) throw new InvalidArgumentException('ITEMS_BULK_INVALID');
		if(trim($supplier) !== '') {
			if(!DEEC_Permission::purchasePrices('edit') || !(new DEEC_Permission((array)Zend_Registry::get('User')))->hasPermission('contacts', 'contact', 'view')) throw new InvalidArgumentException('MESSAGES_ACCESS_DENIED');
			if(!preg_match('/^\d{1,10}$/D', trim($supplier)) || !(new Items_Service_ItemSupplier())->contactLabels([(int)$supplier])) throw new InvalidArgumentException('ITEMS_BULK_INVALID');
			$requested['supplier'] = (int)$supplier;
		}
		foreach(self::FIELDS as $field) {
			$value = $changes[$field] ?? '';
			if(!is_string($value)) throw new InvalidArgumentException('ITEMS_BULK_INVALID');
			$value = trim($value);
			if($value === '') continue;
			if($field === 'lifecycle') {
				if(!in_array($value, Items_Model_DbTable_Item::LIFECYCLES, true)) throw new InvalidArgumentException('ITEMS_BULK_INVALID');
				$requested[$field] = $value;
			} elseif($field === 'discontinuedate') {
				$requested[$field] = $value === 'clear' ? null : self::date($value);
			} elseif($field === 'archivepublic') {
				if($value !== '0' && $value !== '1') throw new InvalidArgumentException('ITEMS_BULK_INVALID');
				$requested[$field] = (int)$value;
			} elseif(in_array($field, self::TRADE, true)) {
				if($value !== 'allow' && $value !== '0') throw new InvalidArgumentException('ITEMS_BULK_INVALID');
				$requested[$field] = $value === '0' ? 0 : null;
			} else {
				if(!preg_match('/^\d{1,10}$/D', $value)) throw new InvalidArgumentException('ITEMS_BULK_INVALID');
				$id = (int)$value;
				if($id !== 0 && !isset($this->references($field)[$id])) throw new InvalidArgumentException('ITEMS_BULK_INVALID');
				$requested[$field] = $id === 0 ? null : $id;
			}
		}
		if(!$requested) throw new InvalidArgumentException('ITEMS_BULK_NOTHING');
		return $requested;
	}

	private static function date(string $value): string
	{
		foreach(['!Y-m-d', '!d.m.Y'] as $format) {
			$date = DateTime::createFromFormat($format, $value);
			if($date && $date->format(substr($format, 1)) === $value) return $date->format('Y-m-d');
		}
		throw new InvalidArgumentException('ITEMS_BULK_DATE_INVALID');
	}

	// The brands, active series and active technical product groups of the tenant, id => name, for validation and labels.
	public function references(string $field): array
	{
		$key = $field.':'.$this->itemDb->getClientId();
		if(!isset($this->references[$key])) {
			$this->references[$key] = $field === 'brandid' ? array_map('strval', (new Application_Model_DbTable_Brand())->getSelectOptions())
				: array_map(static fn(array $row) => (string)$row['breadcrumb'], (new Application_Model_DbTable_Category())->getCategories($field === 'techgroupid' ? 'technical' : 'series'));
		}
		return $this->references[$key];
	}

	// changes: id => field => [old, new]; skipped: id => locked|variant; unchanged: ids; variants: main item id => variant ids
	// that follow its brand and series; items: id => [sku, title] of the changed and skipped items; created: ids of items that
	// get the usual supplier as a new supplier row.
	private function plan(array $ids, array $requested): array
	{
		$plan = ['changes' => [], 'skipped' => [], 'unchanged' => [], 'variants' => [], 'items' => [], 'created' => []];
		// A brand, series or group removed since the preview is refused again when the plan is applied.
		foreach(self::REFERENCES as $field) if(isset($requested[$field]) && !isset($this->references($field)[$requested[$field]])) throw new InvalidArgumentException('ITEMS_BULK_INVALID');
		$suppliers = isset($requested['supplier']) ? (new Items_Service_ItemSupplier())->forItems($ids) : [];
		$userId = (int)(Zend_Registry::get('User')['id'] ?? 0);
		$select = $this->itemDb->select()->from('item', ['id', 'sku', 'title', 'parentid', 'lifecycle', 'discontinuedate', 'archivepublic', 'brandid', 'seriesid', 'techgroupid', 'purchaseenabled', 'salesenabled', 'locked', 'lockedtime'])
			->where('clientid = ?', $this->itemDb->getClientId())->where('deleted = 0')->where('id IN (?)', $ids)->order('id ASC');
		foreach($this->itemDb->getAdapter()->fetchAll($select) as $row) {
			$id = (int)$row['id'];
			$fields = [];
			$inheritedOnly = true;
			foreach($requested as $field => $value) {
				$isInherited = in_array($field, self::INHERITED, true);
				if($isInherited && (int)$row['parentid'] > 0) continue;
				$inheritedOnly = false;
				if($field === 'supplier') {
					$default = array_values(array_filter($suppliers[$id] ?? [], static fn(array $supplier): bool => (int)$supplier['isdefault'] === 1));
					if(($default ? (int)$default[0]['contactid'] : null) !== $value) $fields[$field] = [$default ? (int)$default[0]['contactid'] : null, $value];
					continue;
				}
				if($field === 'archivepublic') $old = (int)$row[$field];
				elseif(in_array($field, self::TRADE, true)) $old = Items_Model_Entity_Item::tradeBlocked($row, $field === 'purchaseenabled' ? 'purchase' : 'sales') ? 0 : null;
				else $old = in_array($field, self::REFERENCES, true) ? ((int)$row[$field] > 0 ? (int)$row[$field] : null) : ($row[$field] === null || $row[$field] === '' ? null : (string)$row[$field]);
				if($old !== $value) $fields[$field] = [$old, $value];
			}
			if($inheritedOnly) $reason = 'variant';
			elseif(!$fields) $reason = null;
			elseif($this->access->isLocked($row['locked'] ?? 0, $row['lockedtime'] ?? null, $userId)) $reason = 'locked';
			else $reason = false;
			if($reason === null) { $plan['unchanged'][] = $id; continue; }
			$plan['items'][$id] = [(string)$row['sku'], (string)$row['title']];
			if($reason !== false) { $plan['skipped'][$id] = $reason; continue; }
			$plan['changes'][$id] = $fields;
			if(isset($fields['supplier']) && !in_array($fields['supplier'][1], array_map(static fn(array $supplier): int => (int)$supplier['contactid'], $suppliers[$id] ?? []), true)) $plan['created'][] = $id;
			if((int)$row['parentid'] === 0 && array_intersect_key($fields, array_flip(self::INHERITED))) {
				$variants = array_map(static fn($variant) => (int)$variant->id, iterator_to_array($this->itemDb->getVariants($id)));
				sort($variants);
				if($variants) $plan['variants'][$id] = $variants;
			}
		}
		return $plan;
	}

	private function context(): array
	{
		return ['user' => (int)(Zend_Registry::get('User')['id'] ?? 0), 'client' => $this->itemDb->getClientId()];
	}

	private function requireEdit(): void
	{
		if(!(new DEEC_Permission((array)Zend_Registry::get('User')))->hasActionPermission('items', 'item', 'edit')) throw new InvalidArgumentException('MESSAGES_ACCESS_DENIED');
	}
}
