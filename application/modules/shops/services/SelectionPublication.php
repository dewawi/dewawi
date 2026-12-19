<?php

// A request-scoped capability for one exact public database configuration revision.
final class Shops_Service_SelectionPublication
{
	private bool $active = true;
	private bool $locked = false;
	private bool $shared;
	private float $started;
	private array $stored;
	private array $reference;
	private Items_Service_SelectionStore $store;

	private function __construct(array $reference, ?Items_Service_SelectionMethods $methods, bool $shared)
	{
		$this->reference = $reference; $this->store = new Items_Service_SelectionStore(null, $methods); $this->started = hrtime(true) / 1e9; $this->shared = $shared;
		$this->stored = $this->load(''); $this->check('');
	}

	// Shared leases read under shared row locks; the persisting submission keeps exclusive row locks.
	public static function with(array $reference, callable $consume, ?Items_Service_SelectionMethods $methods = null, bool $shared = false): array
	{
		$schema = new Items_Service_TechnicalSchema();
		$schema->fields((object)array_intersect_key($reference, array_flip(['storage','configuration_key','configuration_revision','configuration_sha256','configuration_formid'])), ['storage' => ['database'], 'configuration_key' => 'key', 'configuration_revision' => 'int', 'configuration_sha256' => 'hash', 'configuration_formid' => 'int']);
		$publication = new self($reference, $methods, $shared);
		try { return $consume($publication); }
		finally { $publication->active = false; }
	}

	private function site(): DEEC_Site_Context
	{
		$site = Zend_Registry::isRegistered('SiteContext') ? Zend_Registry::get('SiteContext') : null;
		if(!$site instanceof DEEC_Site_Context || !$site->hasFeature('catalog') || !$site->hasFeature('inquiry')) throw new DomainException('Selection publication unavailable');
		return $site;
	}

	private function load(string $lock): array
	{
		$site = $this->site();
		$stored = $this->store->find($site->getClientId(), $site->getSiteId(), (int)$this->reference['configuration_formid'], $this->reference['configuration_key'], $lock, $this->stored ?? null);
		if(!$stored || $stored['revision'] !== (int)$this->reference['configuration_revision'] || !hash_equals($stored['sha256'], $this->reference['configuration_sha256'])) throw new DomainException('Selection publication changed');
		return $stored;
	}

	private function check(string $lock): void
	{
		$site = $this->site(); $identity = $this->stored['identity'];
		if(!self::released($site, $this->stored)) throw new DomainException('Selection publication unavailable');
		$form = Zend_Db_Table::getDefaultAdapter()->fetchRow(self::FORM_SQL.' AND f.id = ?'.$lock, [$identity['clientid'],$identity['shopid'],$identity['formid']]);
		if($reason = self::unbound($this->stored, $form['fields'] ?? null, $this->reference)) throw new DomainException(self::UNBOUND[$reason]);
	}

	// Active form of an active website with catalog and inquiry (one query for several forms in the overview).
	private const FORM_SQL = 'SELECT f.id, f.fields FROM shopinquiryform f JOIN shop s ON s.id = f.shopid AND s.clientid = f.clientid AND s.activated = 1 AND s.deleted = 0 AND s.catalogenabled = 1 AND s.inquiryenabled = 1 JOIN client c ON c.id = s.clientid AND c.deleted = 0 WHERE f.clientid = ? AND f.shopid = ? AND f.deleted = 0';
	private const UNBOUND = ['form_unavailable' => 'Selection form unavailable', 'form_binding_changed' => 'Selection form binding changed', 'method_binding_changed' => 'Selection method binding changed', 'publication_binding_changed' => 'Selection publication binding changed'];

	// A public, enabled and currently valid revision of this website.
	private static function released(DEEC_Site_Context $site, array $stored): bool
	{
		$identity = $stored['identity']; $row = $stored['row'];
		return $identity['visibility'] === 'public' && (int)$identity['clientid'] === $site->getClientId() && (int)$identity['shopid'] === $site->getSiteId() && (int)$row['enabled'] === 1 && strtotime($row['valid_from'].' UTC') <= time() && ($row['expires_at'] === null || strtotime($row['expires_at'].' UTC') > time());
	}

	// Why the form does not bind exactly this revision (null: bound); a request's reference must name the same revision.
	private static function unbound(array $stored, $fields, ?array $reference = null): ?string
	{
		if(!is_string($fields)) return 'form_unavailable';
		$identity = $stored['identity']; $selection = Shops_Model_FormConfig::decode($fields)['_settings']['selection'] ?? [];
		$expected = ['storage' => 'database', 'configuration_key' => $identity['configuration_key'], 'configuration_revision' => $stored['revision'], 'configuration_sha256' => $stored['sha256'], 'configuration_formid' => $identity['formid']];
		foreach($expected as $name => $value) if((string)($selection[$name] ?? '') !== (string)$value || ($reference !== null && (string)($reference[$name] ?? '') !== (string)$value)) return 'form_binding_changed';
		if(Items_Service_SelectionMethods::resolve((string)($selection['method'] ?? '')) !== $identity['method']) return 'method_binding_changed';
		if(!$stored['payload']->publication instanceof stdClass) return 'publication_binding_changed';
		$bindings = (new Items_Service_SelectionMethods())->implementation($identity['method'])->bindings($stored['payload']->publication);
		foreach($bindings as $name => $value) if((string)($selection[$name] ?? '') !== (string)$value || ($reference !== null && (string)($reference[$name] ?? '') !== (string)$value)) return 'publication_binding_changed';
		return null;
	}

	// Website overview for product and category pages of the current site: whether a published article (or a published shop
	// category through its articles) leads to exactly one released product selection, with its form, method and public path.
	// Uses the same release and form binding rules as the public selection, reads each public configuration of the site once
	// and the requested articles in one query; no technical calculation and no model preselection. The inquiry form itself
	// stays open for a request without a model. Reasons: site_inquiry_unavailable, item_not_published, category_not_published,
	// selection_not_configured, form_ambiguous, route_unavailable.
	public static function availability(array $itemIds, array $categoryIds = []): array
	{
		$ids = static fn(array $values): array => array_values(array_unique(array_filter(array_map('intval', $values), static fn(int $id): bool => $id > 0)));
		$itemIds = $ids($itemIds); $categoryIds = $ids($categoryIds);
		if(count($itemIds) > 500 || count($categoryIds) > 100) throw new InvalidArgumentException('Too many availability requests');
		$no = static fn(string $reason): array => ['available' => false, 'formid' => null, 'method' => null, 'path' => null, 'reasons' => [$reason]];
		$site = Zend_Registry::isRegistered('SiteContext') ? Zend_Registry::get('SiteContext') : null;
		$store = new Items_Service_SelectionStore();
		if(!$site instanceof DEEC_Site_Context || !$site->hasFeature('catalog') || !$site->hasFeature('inquiry') || !$store->available()) return ['items' => array_fill_keys($itemIds, $no('site_inquiry_unavailable')), 'categories' => array_fill_keys($categoryIds, $no('site_inquiry_unavailable'))];
		$result = ['items' => [], 'categories' => []];
		if(!$itemIds && !$categoryIds) return $result;
		$db = Zend_Db_Table::getDefaultAdapter(); $owner = $site->getClientId(); $shop = $site->getSiteId();
		// Released configurations of the site and the articles they select.
		$configurations = $db->fetchAll('SELECT * FROM selectionconfiguration WHERE clientid = ? AND shopid = ? AND visibility = ? AND current_revision IS NOT NULL ORDER BY id LIMIT 101', [$owner, $shop, 'public']);
		if(count($configurations) > 100) throw new RuntimeException('Too many selection configurations');
		$forms = $configurations ? $db->fetchPairs(self::FORM_SQL.' AND '.$db->quoteInto('f.id IN (?)', array_map('intval', array_column($configurations, 'formid'))), [$owner, $shop]) : [];
		$offered = [];
		foreach($configurations as $configuration) {
			try {
				$stored = $store->find($owner, $shop, (int)$configuration['formid'], $configuration['configuration_key']);
				if(!$stored || !self::released($site, $stored) || self::unbound($stored, $forms[(int)$configuration['formid']] ?? null) !== null) continue;
			} catch(DomainException|InvalidArgumentException $e) { continue; }
			foreach($stored['configuration']['items'] as $id) $offered[(int)$id][(int)$configuration['formid']] = $stored['identity']['method'];
		}
		// Published articles of the site, requested directly or through their category.
		$select = $db->select()->from(['i' => 'item'], ['id', 'shopcatid'])->where('i.clientid = ?', $owner)->limit(10001);
		Items_Service_SelectionStore::published($select, $shop);
		$select->where(implode(' OR ', array_filter([$itemIds ? $db->quoteInto('i.id IN (?)', $itemIds) : null, $categoryIds ? $db->quoteInto('i.shopcatid IN (?)', $categoryIds) : null])));
		$published = $db->fetchPairs($select);
		if(count($published) > 10000) throw new RuntimeException('Too many articles for the availability overview');
		$categories = $categoryIds ? array_map('intval', $db->fetchCol("SELECT id FROM category WHERE clientid = ? AND shopid = ? AND type = 'shop' AND activated = 1 AND deleted = 0 AND ".$db->quoteInto('id IN (?)', $categoryIds), [$owner, $shop])) : [];
		$paths = []; $slugs = new Shops_Model_DbTable_Slug();
		$entry = function(array $forms) use ($no, &$paths, $slugs): array {
			if(!$forms) return $no('selection_not_configured');
			if(count($forms) > 1) return $no('form_ambiguous');
			$form = array_key_first($forms);
			$path = $paths[$form] ??= $slugs->getPublicPath('inquiry', $form);
			return $path ? ['available' => true, 'formid' => $form, 'method' => $forms[$form], 'path' => $path, 'reasons' => []] : $no('route_unavailable');
		};
		foreach($itemIds as $id) $result['items'][$id] = isset($published[$id]) ? $entry($offered[$id] ?? []) : $no('item_not_published');
		foreach($categoryIds as $id) {
			if(!in_array($id, $categories, true)) { $result['categories'][$id] = $no('category_not_published'); continue; }
			$forms = [];
			foreach($published as $item => $category) if((int)$category === $id) $forms += $offered[(int)$item] ?? [];
			$result['categories'][$id] = $entry($forms);
		}
		return $result;
	}

	public function assertCurrent(): void
	{
		if(!$this->active || hrtime(true) / 1e9 - $this->started > 5.0) throw new DomainException('Selection publication execution limit');
		// The constructor verified this revision. The first check inside the public transaction locks and verifies it again;
		// later checks rely on those row locks, which writers cannot pass before the transaction ends.
		if($this->locked || !Zend_Db_Table::getDefaultAdapter()->getConnection()->inTransaction()) { $this->site(); return; }
		$lock = $this->shared ? ' LOCK IN SHARE MODE' : ' FOR UPDATE';
		// Match administration's form-before-configuration row lock order.
		$this->check($lock); $this->stored = $this->load($lock); $this->check($lock); $this->locked = true;
	}

	public function document(): array
	{
		$this->assertCurrent(); $payload = $this->stored['payload'];
		if(!$payload->publication instanceof stdClass || !$payload->catalog instanceof stdClass) throw new DomainException('Selection catalog unavailable');
		$json = Items_Service_TechnicalJson::encode($payload->publication);
		$hash = hash('sha256',$json); $imported = false;
		if(($payload->origin->kind ?? null) === 'legacy_file' && (int)($payload->origin->import_revision ?? 0) === $this->stored['revision']) {
			$origin = (new Items_Service_TechnicalSchema())->fields($payload->origin,['kind' => ['legacy_file'],'import_revision' => 'int','manifest_sha256' => 'hash','catalog_file_sha256' => '?hash']);
			$hash = $origin->manifest_sha256; $imported = true;
		}
		// An imported legacy document keeps its exact former scope; revisions saved through the configuration use current data.
		return ['publication' => $json, 'catalog' => Items_Service_TechnicalJson::encode($payload->catalog), 'sha256' => $hash, 'current' => !$imported];
	}
}
