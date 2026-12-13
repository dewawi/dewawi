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
		$site = $this->site(); $identity = $this->stored['identity']; $row = $this->stored['row'];
		if($identity['visibility'] !== 'public' || (int)$identity['clientid'] !== $site->getClientId() || (int)$identity['shopid'] !== $site->getSiteId() || (int)$row['enabled'] !== 1 || strtotime($row['valid_from'].' UTC') > time() || ($row['expires_at'] !== null && strtotime($row['expires_at'].' UTC') <= time())) throw new DomainException('Selection publication unavailable');
		$db = Zend_Db_Table::getDefaultAdapter();
		$sql = 'SELECT f.fields FROM shopinquiryform f JOIN shop s ON s.id = f.shopid AND s.clientid = f.clientid AND s.activated = 1 AND s.deleted = 0 AND s.catalogenabled = 1 AND s.inquiryenabled = 1 JOIN client c ON c.id = s.clientid AND c.deleted = 0 WHERE f.id = ? AND f.clientid = ? AND f.shopid = ? AND f.deleted = 0';
		$fields = $db->fetchOne($sql.$lock, [$identity['formid'],$identity['clientid'],$identity['shopid']]);
		if(!is_string($fields)) throw new DomainException('Selection form unavailable');
		$selection = Shops_Model_FormConfig::decode($fields)['_settings']['selection'] ?? [];
		foreach(['storage','configuration_key','configuration_revision','configuration_sha256','configuration_formid'] as $name) if((string)($selection[$name] ?? '') !== (string)$this->reference[$name]) throw new DomainException('Selection form binding changed');
		if(Items_Service_SelectionMethods::resolve((string)($selection['method'] ?? '')) !== $identity['method']) throw new DomainException('Selection method binding changed');
		$bindings = (new Items_Service_SelectionMethods())->implementation($identity['method'])->bindings($this->stored['payload']->publication);
		foreach($bindings as $name => $value) if((string)($selection[$name] ?? '') !== (string)$value || (string)($this->reference[$name] ?? '') !== (string)$value) throw new DomainException('Selection publication binding changed');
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
