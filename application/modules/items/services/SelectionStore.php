<?php

// Relational identities with immutable, bounded snapshots. Callers authorize the supplied scope.
class Items_Service_SelectionStore
{
	public const MAX_BYTES = 3145728;
	private Zend_Db_Adapter_Abstract $db;
	private Items_Service_SelectionMethods $methods;

	public function __construct(?Zend_Db_Adapter_Abstract $db = null, ?Items_Service_SelectionMethods $methods = null)
	{
		$this->db = $db ?? Zend_Db_Table::getDefaultAdapter(); $this->methods = $methods ?? new Items_Service_SelectionMethods();
	}

	public function available(): bool
	{
		return (int)$this->db->fetchOne("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN ('selectionconfiguration','selectionrevision') AND ENGINE = 'InnoDB'") === 2;
	}

	private function requireSchema(): void { if(!$this->available()) throw new DomainException('SELECTION_SCHEMA_REQUIRED'); }

	public static function key(int $shop, int $form, string $method): string
	{
		return 'website:'.$shop.':form:'.$form.':selection:'.Items_Service_SelectionMethods::resolve($method);
	}

	// Rows identical to an already verified revision are immutable and need no repeated payload validation.
	public function find(int $owner, int $shop, int $form, string $key, string $lock = '', ?array $verified = null): ?array
	{
		$this->requireSchema();
		$row = $this->db->fetchRow('SELECT * FROM selectionconfiguration WHERE clientid = ? AND shopid = ? AND formid = ? AND configuration_key = ?'.$lock, [$owner,$shop,$form,$key]);
		return $row ? $this->revision($row, (int)$row['current_revision'], $lock, $verified) : null;
	}

	public function legacyAuthority(int $owner, int $shop, string $key, bool $lock = false): bool
	{
		if(!$this->db->fetchOne("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'selectionconfiguration'")) return false;
		return (bool)$this->db->fetchOne('SELECT id FROM selectionconfiguration WHERE clientid = ? AND shopid = ? AND legacy_publication_key = ?'.($lock ? ' FOR UPDATE' : ''), [$owner,$shop,$key]);
	}

	private function revision(array $identity, int $revision, string $lock, ?array $verified = null): array
	{
		$row = $this->db->fetchRow('SELECT * FROM selectionrevision WHERE clientid = ? AND configurationid = ? AND revision = ?'.$lock, [$identity['clientid'],$identity['id'],$revision]);
		if($verified !== null && $verified['identity'] === $identity && $verified['row'] === $row) return $verified;
		if(!$row || strlen($row['payload_json']) > self::MAX_BYTES || !hash_equals($row['payload_sha256'], hash('sha256', $row['payload_json']))) throw new DomainException('SELECTION_INTEGRITY');
		Items_Service_TechnicalJson::decode($row['payload_json']);
		$data = json_decode($row['payload_json'], false, 32, JSON_THROW_ON_ERROR);
		$schema = new Items_Service_TechnicalSchema();
		$data = $schema->fields($data, ['format' => ['dewawi-selection-revision'], 'format_version' => 'int', 'scope' => 'object', 'revision' => 'int', 'method_version' => 'text', 'configuration' => 'object', 'validity' => 'object', 'catalog' => '?object', 'publication' => '?object', 'decision' => 'object', 'origin' => '?object']);
		if($data->format_version !== 1 || $data->revision !== $revision || $data->method_version !== $row['method_version']) throw new DomainException('SELECTION_INTEGRITY');
		$expected = array_intersect_key($identity, array_flip(['clientid','shopid','formid','configuration_key','method','product_type','visibility']));
		foreach($expected as $name => $value) if((string)($data->scope->$name ?? '') !== (string)$value) throw new DomainException('SELECTION_INTEGRITY');
		$method = $this->methods->definition($identity['method']);
		if($method['version'] !== $row['method_version'] || $method['product_type'] !== $identity['product_type']) throw new DomainException('SELECTION_METHOD_VERSION');
		$data->decision = $schema->fields($data->decision, ['kind' => ['operator_configuration'], 'actorid' => 'int', 'saved_at' => 'text']);
		$validity = $schema->fields($data->validity, ['valid_from' => 'text', 'expires_at' => '?text']);
		if($validity->valid_from !== $row['valid_from'] || $validity->expires_at !== $row['expires_at']) throw new DomainException('SELECTION_INTEGRITY');
		$configuration = $this->methods->configuration($identity['method'], (array)$data->configuration);
		if($configuration['enabled'] !== (int)$row['enabled'] || $data->decision->actorid !== (int)$row['createdby'] || $data->decision->saved_at !== $row['created']) throw new DomainException('SELECTION_INTEGRITY');
		return ['identity' => $identity, 'row' => $row, 'payload' => $data, 'configuration' => $configuration, 'sha256' => $row['payload_sha256'], 'revision' => $revision];
	}

	public function history(int $owner, int $shop, int $form, string $key): array
	{
		$current = $this->find($owner, $shop, $form, $key); if(!$current) return [];
		return $this->db->fetchAll('SELECT revision, method_version, enabled, valid_from, expires_at, payload_sha256, created, createdby FROM selectionrevision WHERE clientid = ? AND configurationid = ? ORDER BY revision', [$owner,$current['identity']['id']]);
	}

	// Shared read-only preflight and locked commit validation use exactly the same reference rules.
	public function validateReferences(int $owner, int $shop, int $formId, string $visibility, array $configuration, bool $lock = false): array
	{
		$form = $this->db->fetchRow('SELECT f.*, s.activated AS site_active, s.catalogenabled, s.inquiryenabled FROM shopinquiryform f JOIN shop s ON s.id = f.shopid AND s.clientid = f.clientid AND s.deleted = 0 JOIN client c ON c.id = f.clientid AND c.deleted = 0 WHERE f.id = ? AND f.shopid = ? AND f.clientid = ? AND f.deleted = 0'.($lock ? ' FOR UPDATE' : ''), [$formId,$shop,$owner]);
		if(!$form || ($configuration['enabled'] && $visibility === 'public' && (!$form['site_active'] || !$form['catalogenabled'] || !$form['inquiryenabled']))) throw new DomainException('SELECTION_SCOPE');
		if($configuration['items']) {
			$items = $this->db->select()->from(['i' => 'item'], ['id'])->where('i.clientid = ?', $owner)->where('i.id IN (?)', $configuration['items']);
			if($configuration['enabled']) $items->where('i.deleted = 0');
			if($configuration['enabled'] && $visibility === 'public') self::published($items, $shop);
			if(array_diff($configuration['items'], $this->db->fetchCol($lock ? $items->forUpdate() : $items))) throw new DomainException('SELECTION_ITEMS');
		}
		return $form;
	}

	// Articles published on a website (alias i): active, enabled for the website and in an active shop category of it.
	public static function published(Zend_Db_Select $items, int $shop): Zend_Db_Select
	{
		return $items->joinInner(['c' => 'category'], "c.id = i.shopcatid AND c.clientid = i.clientid AND c.shopid = i.shopid AND c.type = 'shop' AND c.activated = 1 AND c.deleted = 0", [])->where('i.shopid = ?', $shop)->where('i.shopenabled = 1')->where('i.deleted = 0');
	}

	// Payload construction must be pure: technical preparation happens before this transaction under its existing locks.
	public function commit(array $scope, array $input, string $expected, callable $build, callable $bind, ?array $validity = null, ?string $legacyKey = null): array
	{
		$this->requireSchema();
		$schema = new Items_Service_TechnicalSchema();
		$s = $schema->fields((object)$scope, ['clientid' => 'int', 'shopid' => 'int', 'formid' => 'int', 'configuration_key' => 'key', 'method' => 'key', 'visibility' => ['internal','public'], 'actorid' => 'int']);
		$method = $this->methods->definition($s->method); $s->method = $method['id'];
		$configuration = $this->methods->configuration($s->method, $input);
		if($expected !== '' && !preg_match('/^[a-f0-9]{64}$/D', $expected)) throw new InvalidArgumentException('SELECTION_INPUT');
		if($legacyKey !== null) $schema->fields((object)['key' => $legacyKey], ['key' => 'key']);
		$now = gmdate('Y-m-d H:i:s'); $validity = $validity ?? ['valid_from' => $now, 'expires_at' => null];
		if(array_keys($validity) !== ['valid_from','expires_at'] || !is_string($validity['valid_from'])) throw new InvalidArgumentException('SELECTION_INPUT');
		foreach($validity as $value) if($value !== null) {
			$date = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $value, new DateTimeZone('UTC'));
			if(!$date || $date->format('Y-m-d H:i:s') !== $value) throw new InvalidArgumentException('SELECTION_INPUT');
		}
		if($validity['expires_at'] !== null && $validity['expires_at'] <= $validity['valid_from']) throw new InvalidArgumentException('SELECTION_INPUT');
		if($this->db->getConnection()->inTransaction()) throw new RuntimeException('Selection save requires its own transaction');
		$lock = 'selection:'.sha1($this->db->fetchOne('SELECT DATABASE()').':'.$s->clientid.':'.$s->configuration_key);
		if((int)$this->db->fetchOne('SELECT GET_LOCK(?, 10)', [$lock]) !== 1) throw new DomainException('SELECTION_BUSY');
		try {
			$this->db->beginTransaction();
			try {
				$form = $this->validateReferences($s->clientid,$s->shopid,$s->formid,$s->visibility,$configuration,true);
				$identity = $this->db->fetchRow('SELECT * FROM selectionconfiguration WHERE clientid = ? AND configuration_key = ? FOR UPDATE', [$s->clientid,$s->configuration_key]);
				$current = null;
				if($identity) {
					foreach(['shopid','formid','method','visibility'] as $name) if((string)$identity[$name] !== (string)$s->$name) throw new DomainException('SELECTION_SCOPE');
					$current = $this->revision($identity, (int)$identity['current_revision'], ' FOR UPDATE');
					if($legacyKey !== null && $identity['legacy_publication_key'] !== $legacyKey) throw new DomainException('SELECTION_SOURCE_CONFLICT');
				}
				if($legacyKey !== null) {
					$authority = $this->db->fetchOne('SELECT configuration_key FROM selectionconfiguration WHERE clientid = ? AND shopid = ? AND legacy_publication_key = ? FOR UPDATE', [$s->clientid,$s->shopid,$legacyKey]);
					if($authority && $authority !== $s->configuration_key) throw new DomainException('SELECTION_SOURCE_CONFLICT');
				}
				if(($current['sha256'] ?? '') !== $expected) throw new DomainException('SELECTION_STALE');
				if(!$identity) {
					$identity = ['clientid' => $s->clientid, 'shopid' => $s->shopid, 'formid' => $s->formid, 'configuration_key' => $s->configuration_key, 'method' => $s->method, 'product_type' => $method['product_type'], 'visibility' => $s->visibility, 'current_revision' => null, 'legacy_publication_key' => $legacyKey, 'created' => $now, 'createdby' => $s->actorid];
					$this->db->insert('selectionconfiguration', $identity); $identity['id'] = (int)$this->db->lastInsertId();
				}
				$revision = (int)($current['revision'] ?? 0) + 1;
				$body = $build($identity, $revision, $current, $configuration);
				$body = $schema->fields((object)$body, ['catalog' => '?object', 'publication' => '?object'], ['origin' => '?object']);
				if($configuration['enabled'] && ($body->catalog === null || $body->publication === null)) throw new InvalidArgumentException('SELECTION_CATALOG');
				$payload = (object)['format' => 'dewawi-selection-revision', 'format_version' => 1, 'scope' => (object)array_intersect_key($identity, array_flip(['clientid','shopid','formid','configuration_key','method','product_type','visibility'])), 'revision' => $revision, 'method_version' => $method['version'], 'configuration' => (object)$configuration, 'validity' => (object)$validity, 'catalog' => $body->catalog, 'publication' => $body->publication, 'decision' => (object)['kind' => 'operator_configuration', 'actorid' => $s->actorid, 'saved_at' => $now], 'origin' => $body->origin ?? $current['payload']->origin ?? null];
				$json = Items_Service_TechnicalJson::encode($payload);
				if(strlen($json) > self::MAX_BYTES) throw new InvalidArgumentException('SELECTION_SIZE');
				$hash = hash('sha256', $json);
				$this->db->insert('selectionrevision', ['clientid' => $s->clientid, 'configurationid' => $identity['id'], 'revision' => $revision, 'method_version' => $method['version'], 'enabled' => $configuration['enabled'], 'valid_from' => $validity['valid_from'], 'expires_at' => $validity['expires_at'], 'payload_json' => $json, 'payload_sha256' => $hash, 'created' => $now, 'createdby' => $s->actorid]);
				$this->db->update('selectionconfiguration', ['current_revision' => $revision], ['id = ?' => $identity['id'], 'clientid = ?' => $s->clientid]);
				$result = ['identity' => array_replace($identity, ['current_revision' => $revision]), 'payload' => $payload, 'configuration' => $configuration, 'sha256' => $hash, 'revision' => $revision];
				$fields = $bind($form, $result);
				if(!is_string($fields)) throw new InvalidArgumentException('SELECTION_BINDING');
				$this->db->update('shopinquiryform', ['fields' => $fields], ['id = ?' => $s->formid, 'shopid = ?' => $s->shopid, 'clientid = ?' => $s->clientid]);
				$this->db->commit(); return $result;
			} catch(Throwable $e) { if($this->db->getConnection()->inTransaction()) $this->db->rollBack(); throw $e; }
		} finally { $this->db->fetchOne('SELECT RELEASE_LOCK(?)', [$lock]); }
	}
}
