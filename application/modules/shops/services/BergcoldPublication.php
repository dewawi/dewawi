<?php

final class Shops_Service_BergcoldPublication
{
	private stdClass $data;
	private stdClass $catalog;
	private string $path;
	private string $hash;
	private float $started;
	private array $references = [];
	private array $files = [];
	private int $work = 0;
	private bool $active = true;
	private array $snapshots = [];
	private array $attributeEvidence = [];
	private ?Closure $databaseGuard = null;
	private bool $fileAuthorityLocked = false;
	private bool $shared = false;
	private bool $siteLocked = false;
	private array $machines = [];
	private bool $current = false;
	private bool $resolved = false;
	private ?array $sources = null;
	private array $unavailable = [];
	private array $cache = [];
	private ?Shops_Model_DbTable_Item $items = null;
	private ?Shops_Model_DbTable_Category $categories = null;
	public const REQUIRED_FIELDS = ['model', 'cooling_capacity', 'deviation', 'compressor_count', 'stages', 'power_input', 'compressor_cop'];
	public const OPTIONAL_FIELDS = ['description', 'circuit_count', 'price'];
	// Owner datasets used by a website calculation without being named in the catalog.
	private const CENTRAL_TYPES = ['machine_fluid_correction', 'machine_hydraulic_design', 'fluid_properties'];
	public const DEFAULT_TEMPERATURE_RANGES = ['water_outlet_degC' => [-10, 25], 'ambient_degC' => [-20, 45]];

	private function __construct(stdClass $data, stdClass $catalog, string $path, string $hash)
	{
		$this->data = $data; $this->catalog = $catalog; $this->path = $path; $this->hash = $hash; $this->started = hrtime(true) / 1e9;
		$this->references();
	}

	private function references(): void
	{
		$work = 0; $this->references = [];
		foreach($this->assignments() as $machine) foreach($machine->compressors as $compressor) {
			$ref = $compressor->polynomial; $key = $ref->dataset_key.'@'.$ref->revision;
			if(isset($this->references[$key]) && $this->references[$key]['sha256'] !== $ref->sha256) throw new DomainException('Publication unavailable');
			$this->references[$key] = ['sha256' => $ref->sha256, 'sku' => $compressor->sku, 'manufacturersku' => $compressor->manufacturersku];
			$work++;
		}
		if($work > 512 || count($this->references) > 128) throw new DomainException('Publication work exceeds limit');
	}

	// Shared publications only read; the persisting submission requests exclusive row locks.
	public static function with(array $reference, callable $consume, bool $shared = false): array
	{
		$schema = new Items_Service_TechnicalSchema();
		$key = $schema->fields((object)['key' => $reference['publication_key'] ?? null], ['key' => 'key'])->key;
		$site = self::site();
		if(($reference['storage'] ?? null) === 'database') {
			return Shops_Service_SelectionPublication::with($reference, function($lease) use ($reference,$consume,$key,$site,$shared) {
				$document = $lease->document();
				return self::read($reference,$consume,$key,$site,$document['publication'],'',fn() => $document['catalog'],fn() => $lease->assertCurrent(),$document['sha256'],$shared,$document['current']);
			}, null, $shared);
		}
		if(isset($reference['storage']) && $reference['storage'] !== 'legacy_file') throw new DomainException('Publication storage unavailable');
		if((new Items_Service_SelectionStore())->legacyAuthority($site->getClientId(),$site->getSiteId(),$key)) throw new DomainException('File publication superseded by database configuration');
		$path = self::directory('DEWAWI_BERGCOLD_PUBLICATION_DIR').'/'.$site->getClientId().'-'.$site->getSiteId().'-'.hash('sha256', $key).'.json';
		if(is_link($path) || !is_file($path) || !is_readable($path)) throw new DomainException('Publication unavailable');
		$handle = fopen($path, 'r'); if(!$handle) throw new DomainException('Publication unavailable');
		try {
			if(!flock($handle, LOCK_SH | LOCK_NB)) throw new DomainException('Publication unavailable');
			$json = stream_get_contents($handle, 1048577);
			if($json === false || strlen($json) > 1048576) throw new DomainException('Publication unavailable');
			return self::read($reference,$consume,$key,$site,$json,$path,function($data) {
				$path = self::directory('DEWAWI_BERGCOLD_CATALOG_DIR').'/'.$data->ownerid.'-'.hash('sha256', $data->catalog->catalog_key).'-r'.$data->catalog->revision.'.json';
				if(is_link($path) || !is_file($path) || !is_readable($path) || filesize($path) > 2097152) throw new DomainException('Publication catalog unavailable');
				return file_get_contents($path);
			}, null, null, $shared);
		} finally { flock($handle, LOCK_UN); fclose($handle); }
	}

	private static function read(array $reference, callable $consume, string $key, DEEC_Site_Context $site, string $json, string $path, callable $catalogBytes, ?Closure $databaseGuard, ?string $identityHash, bool $shared, bool $current = false): array
	{
		$parsed = self::inspect($reference,$site->getClientId(),$site->getSiteId(),$json,$catalogBytes);
		$data = $parsed['data'];
		if($data->publication_key !== $key || $data->status !== 'published' || !self::validTime($data) || !$parsed['catalog']) throw new DomainException('Publication unavailable');
		$publication = new self($data,$parsed['catalog'],$path,$identityHash ?? hash('sha256',$json));
		$publication->snapshots = $parsed['snapshots']; $publication->databaseGuard = $databaseGuard; $publication->shared = $shared;
		// Regular database configurations name their machines; legacy publications keep their pinned rows, revisions and sources.
		if($current && $databaseGuard && $data->format_version === 3) {
			$data->configuration = (new Items_Service_TechnicalSchema())->fields($data->configuration, ['formid' => 'int', 'enabled' => 'number', 'machines' => 'list:int', 'categories' => 'list:int', 'fields' => 'list:text', 'ranges' => 'object']);
			if(!$data->configuration->machines || count($data->configuration->machines) > 100 || array_diff(self::REQUIRED_FIELDS, $data->configuration->fields) || array_diff($data->configuration->fields, array_merge(self::REQUIRED_FIELDS, self::OPTIONAL_FIELDS))) throw new DomainException('Publication unavailable');
			$publication->current = true;
			// Explicit earlier rights decisions still bound the sources; automatically derived provenance is evidence only.
			if($data->rights_records ?? []) {
				$publication->sources = $data->provenance->source_sha256s;
				foreach($data->rights_records as $rights) foreach((array)($rights->source_sha256s ?? []) as $hash) if(is_string($hash)) $publication->sources[] = $hash;
			}
		} else $publication->sources = self::sourceHashes($data);
		try { $publication->assertCurrent(); return $consume($publication); }
		finally { $publication->active = false; }
	}

	// Pure inspection returns documents, never a public execution capability. Used by controlled legacy import.
	public static function inspect(array $reference, int $owner, int $site, string $json, callable $catalogBytes): array
	{
		if(strlen($json) > 1048576) throw new DomainException('Publication unavailable');
		$schema = new Items_Service_TechnicalSchema(); $key = $reference['publication_key'] ?? '';
		$raw = Items_Service_TechnicalJson::decode($json);
		$required = ['format' => ['dewawi-bergcold-publication'], 'format_version' => 'int', 'publication_key' => 'key', 'revision' => 'int', 'ownerid' => 'int', 'siteid' => 'int', 'status' => ['published', 'revoked'], 'usage' => ['preliminary_compressor_estimate'], 'valid_from' => 'text', 'input_ranges' => 'object', 'machines' => 'list:object'];
		if(($raw->format_version ?? null) == 3) {
			$data = $schema->fields($raw, $required + ['validity' => 'object', 'operator_decision' => 'object', 'provenance' => 'object', 'configuration' => 'object'], ['rights_records' => 'list:object', 'catalog' => 'object']);
			$data->validity = $schema->fields($data->validity, ['mode' => ['indefinite']]);
			$data->operator_decision = $schema->fields($data->operator_decision, ['kind' => ['operator_configuration'], 'actorid' => 'int', 'saved_at' => 'text']);
			if(self::timestamp($data->operator_decision->saved_at) > time()) throw new DomainException('Publication unavailable');
			$data->provenance = $schema->fields($data->provenance, ['source_sha256s' => 'list:hash']);
			if($data->status === 'published' && !$data->provenance->source_sha256s) throw new DomainException('Publication source evidence unavailable');
		} else {
			$data = $schema->fields($raw, $required + ['catalog' => 'object', 'expires_at' => 'text', 'rights' => 'object']);
			$data->rights = $schema->fields($data->rights, ['reference' => 'text', 'verified_by' => 'text', 'verified_at' => 'text', 'source_sha256s' => 'list:hash']);
			if(!$data->rights->source_sha256s || self::timestamp($data->rights->verified_at) > time()) throw new DomainException('Publication rights unavailable');
		}
		if(!in_array($data->format_version, [1, 2, 3], true) || $data->publication_key !== $key || $data->ownerid !== $owner || $data->siteid !== $site || count($data->machines) > 100) throw new DomainException('Publication unavailable');
		self::timestamp($data->valid_from);
		if($data->format_version !== 3 && self::timestamp($data->expires_at) <= self::timestamp($data->valid_from)) throw new DomainException('Publication date unavailable');
		$data->input_ranges = self::ranges($data->input_ranges);
		if(!isset($data->catalog)) {
			if($data->format_version !== 3 || $data->status !== 'revoked' || $data->machines) throw new DomainException('Publication catalog unavailable');
			return ['data' => $data, 'catalog' => null, 'snapshots' => []];
		}
		if(!$data->machines) throw new DomainException('Publication unavailable');
		$data->catalog = $schema->fields($data->catalog, ['catalog_key' => 'key', 'revision' => 'int', 'sha256' => 'hash']);
		foreach(['catalog_key' => 'catalog_key', 'catalog_revision' => 'revision', 'catalog_sha256' => 'sha256'] as $field => $property) if((string)($reference[$field] ?? '') !== (string)$data->catalog->$property) throw new DomainException('Publication catalog mismatch');
		$seen = [];
		foreach($data->machines as &$machine) {
			$machine = $schema->fields($machine, ['sku' => 'text', 'manufacturersku' => 'text', 'stage_key' => 'key', 'itemid' => 'int', 'output_fields' => 'list:text']);
			$identity = Items_Service_TechnicalJson::encode([$machine->sku, $machine->stage_key]);
			if(isset($seen[$identity]) || array_diff(self::REQUIRED_FIELDS, $machine->output_fields) || array_diff($machine->output_fields, array_merge(self::REQUIRED_FIELDS, self::OPTIONAL_FIELDS)) || count($machine->output_fields) !== count(array_unique($machine->output_fields))) throw new DomainException('Ambiguous publication');
			$seen[$identity] = true;
		}
		unset($machine);
		$bytes = $catalogBytes($data);
		if(!is_string($bytes) || strlen($bytes) > 2097152) throw new DomainException('Publication catalog unavailable');
		$document = Items_Service_TechnicalJson::decode($bytes); $snapshots = [];
		if($data->format_version >= 2) {
			$document = $schema->fields($document, ['format' => ['dewawi-bergcold-attribute-catalog'], 'format_version' => 'int', 'catalog' => 'object', 'snapshots' => 'object', 'rejected' => 'list:object', 'required_source_sha256s' => 'list:hash']);
			if($document->format_version !== 1) throw new DomainException('Publication snapshot unavailable');
			// Duplicate keys were checked above; retain the database snapshot's integer types.
			$snapshots = (array)json_decode($bytes, false, 32, JSON_THROW_ON_ERROR)->snapshots;
			if(!hash_equals($document->catalog->source->sha256, hash('sha256', Items_Service_TechnicalJson::encode((object)$snapshots)))) throw new DomainException('Publication snapshot mismatch');
			$document = $document->catalog;
		}
		$catalog = (new Items_Service_Bergcold())->catalog($document);
		if($catalog->ownerid !== $data->ownerid || $catalog->catalog_key !== $data->catalog->catalog_key || $catalog->revision !== $data->catalog->revision || !hash_equals($data->catalog->sha256, hash('sha256', Items_Service_TechnicalJson::encode($catalog))) || !in_array($catalog->source->sha256, self::sourceHashes($data), true)) throw new DomainException('Publication catalog mismatch');
		// Check the same assignment and work limits without granting public access.
		new self($data,$catalog,'',hash('sha256',$json));
		return ['data' => $data, 'catalog' => $catalog, 'snapshots' => $snapshots];
	}

	public static function directory(string $name): string
	{
		$directory = getenv($name); $root = realpath(dirname(__DIR__, 4));
		if(!is_string($directory) || realpath($directory) !== rtrim($directory, '/') || $directory === $root || str_starts_with($directory, $root.'/')) throw new DomainException('Publication unavailable');
		return rtrim($directory, '/');
	}

	private static function validTime(stdClass $data): bool
	{
		return self::timestamp($data->valid_from) <= time() && ($data->format_version === 3 || self::timestamp($data->expires_at) > time());
	}

	private static function sourceHashes(stdClass $data): array
	{
		return $data->format_version === 3 ? $data->provenance->source_sha256s : $data->rights->source_sha256s;
	}

	private static function timestamp(string $value): int
	{
		$date = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s\Z', $value, new DateTimeZone('UTC'));
		if(!$date || $date->format('Y-m-d\TH:i:s\Z') !== $value) throw new DomainException('Publication date unavailable');
		return $date->getTimestamp();
	}

	private static function site(string $lock = '', bool $locked = false): DEEC_Site_Context
	{
		$site = Zend_Registry::isRegistered('SiteContext') ? Zend_Registry::get('SiteContext') : null;
		if(!$site instanceof DEEC_Site_Context || !$site->hasFeature('catalog') || !$site->hasFeature('inquiry')) throw new DomainException('Publication unavailable');
		if($locked) return $site;
		$sql = 'SELECT s.id FROM shop s JOIN client c ON c.id = s.clientid AND c.deleted = 0 WHERE s.id = ? AND s.clientid = ? AND s.activated = 1 AND s.deleted = 0 AND s.catalogenabled = 1 AND s.inquiryenabled = 1';
		if(!Zend_Db_Table::getDefaultAdapter()->fetchOne($sql.$lock, [$site->getSiteId(), $site->getClientId()])) throw new DomainException('Publication unavailable');
		return $site;
	}

	public function lock(): string
	{
		return $this->shared ? ' LOCK IN SHARE MODE' : ' FOR UPDATE';
	}

	public function assertCurrent(): void
	{
		// Inside the calculation transaction the locked shop row cannot change until commit.
		$transaction = Zend_Db_Table::getDefaultAdapter()->getConnection()->inTransaction();
		$site = self::site($transaction ? $this->lock() : '', $transaction && $this->siteLocked);
		$this->siteLocked = $transaction;
		if(!$this->active || $site->getClientId() !== $this->data->ownerid || $site->getSiteId() !== $this->data->siteid || $this->data->status !== 'published' || !self::validTime($this->data)) throw new DomainException('Publication unavailable');
		if($this->databaseGuard) ($this->databaseGuard)();
		else {
			if(!is_file($this->path) || is_link($this->path) || !hash_equals($this->hash,hash_file('sha256',$this->path))) throw new DomainException('Publication unavailable');
			$transaction = Zend_Db_Table::getDefaultAdapter()->getConnection()->inTransaction();
			if(!$transaction || !$this->fileAuthorityLocked) {
				if((new Items_Service_SelectionStore())->legacyAuthority($site->getClientId(),$site->getSiteId(),$this->data->publication_key,$transaction)) throw new DomainException('File publication superseded by database configuration');
				$this->fileAuthorityLocked = $transaction;
			}
		}
		if(hrtime(true) / 1e9 - $this->started > 5.0) throw new DomainException('Publication execution limit');
	}

	public function owner(): int { $this->assertCurrent(); return $this->data->ownerid; }
	public function catalog(): stdClass { $this->assertCurrent(); return $this->catalog; }
	public function identity(): array { return ['publication_key' => $this->data->publication_key, 'revision' => $this->data->revision, 'ownerid' => $this->data->ownerid, 'siteid' => $this->data->siteid, 'sha256' => $this->hash]; }

	// Runs before and after a calculation. Pinned publications read machine rows again so writes within the transaction are detected;
	// current publications resolve their machines once under the calculation's row locks.
	public function verifyAttributes(): void
	{
		if($this->current) {
			if($this->resolved) return;
			if(!Zend_Db_Table::getDefaultAdapter()->getConnection()->inTransaction()) throw new DomainException('Publication unavailable');
			$live = (new Items_Service_BergcoldAttributes())->resolvePublished($this->data->configuration->machines, $this);
			$this->catalog = $live['catalog']; $this->unavailable = $live['rejected']; $this->machines = []; $this->attributeEvidence = [];
			$this->data->machines = [];
			foreach($this->catalog->machines as $machine) {
				$item = $live['items'][$machine->sku];
				$this->data->machines[] = (object)['sku' => $machine->sku, 'manufacturersku' => $machine->manufacturersku, 'stage_key' => $machine->stage_key, 'itemid' => (int)$item['id'], 'output_fields' => $this->data->configuration->fields];
				$this->machines[(int)$item['id']] = $item;
				$this->attributeEvidence[$machine->sku] = json_decode(Items_Service_BergcoldSelection::encode($live['snapshots'][$machine->sku]), false, 32, JSON_THROW_ON_ERROR);
			}
			$this->references(); $this->resolved = true;
			return;
		}
		if($this->data->format_version < 2) return;
		$this->machines = [];
		$this->attributeEvidence = (new Items_Service_BergcoldAttributes())->verifyPublishedSnapshots($this->snapshots, $this->assignments(), $this);
	}

	// Configured machines that are not currently usable, with the reason; diagnostics only, never public output.
	public function unavailable(): array { $this->assertCurrent(); return $this->unavailable; }

	// Request-scoped memo for immutable reads (technical archives keyed by their content hash).
	public function remember(string $key, callable $load)
	{
		$this->assertCurrent();
		return array_key_exists($key, $this->cache) ? $this->cache[$key] : $this->cache[$key] = $load();
	}

	public function attributeEvidence(stdClass $assignment): ?stdClass
	{
		$this->entry($assignment);
		return $this->attributeEvidence[$assignment->sku] ?? null;
	}

	public function evidence(stdClass $assignment): array
	{
		$entry = $this->entry($assignment);
		$evidence = $this->identity() + ['status' => $this->data->status, 'usage' => $this->data->usage, 'valid_from' => $this->data->valid_from, 'input_ranges' => $this->data->input_ranges, 'machine' => $entry];
		if($this->data->format_version === 3) return $evidence + ['validity' => $this->data->validity, 'operator_decision' => $this->data->operator_decision, 'provenance' => $this->data->provenance, 'rights_records' => $this->data->rights_records ?? []];
		return $evidence + ['expires_at' => $this->data->expires_at, 'rights' => $this->data->rights];
	}

	public static function ranges(stdClass $value): stdClass
	{
		$schema = new Items_Service_TechnicalSchema();
		$value = $schema->fields($value, ['water_outlet_degC' => 'object', 'ambient_degC' => 'object', 'required_cooling_kW' => 'object']);
		foreach($value as $field => &$range) {
			$range = $schema->fields($range, ['min' => 'number', 'max' => 'number']);
			if(!is_finite((float)$range->min) || !is_finite((float)$range->max) || (float)$range->min >= (float)$range->max || ($field === 'required_cooling_kW' ? (float)$range->min <= 0 : (float)$range->min <= -273.15)) throw new InvalidArgumentException('Publication range unavailable');
		}
		unset($range); return $value;
	}

	public function inputs(array $values): array
	{
		$this->assertCurrent(); $input = Items_Service_BergcoldSelection::inputs($values, true);
		foreach(array_intersect_key($input, (array)$this->data->input_ranges) as $field => $value) if(Items_Service_TechnicalJson::compareDecimal($value, $this->data->input_ranges->$field->min) < 0 || Items_Service_TechnicalJson::compareDecimal($value, $this->data->input_ranges->$field->max) > 0) throw new InvalidArgumentException('Public BERGCOLD input outside range');
		return $input;
	}

	public function formRanges(): array
	{
		$this->assertCurrent();
		return $this->data->format_version >= 2 ? (array)$this->data->input_ranges : [];
	}

	public function assignments(): array
	{
		return array_map(fn($entry) => (new Items_Service_Bergcold())->assignment($this->catalog, (object)['machine_sku' => $entry->sku, 'stage_key' => $entry->stage_key]), $this->data->machines);
	}

	public function entry(stdClass $assignment): stdClass
	{
		$this->assertCurrent();
		foreach($this->data->machines as $entry) if($entry->sku === $assignment->sku && $entry->stage_key === $assignment->stage_key && $entry->manufacturersku === $assignment->manufacturersku) return $entry;
		throw new DomainException('Machine unpublished');
	}

	public function currentMachine(int $id): array
	{
		$this->assertCurrent();
		if(!$this->current || !in_array($id, $this->data->configuration->machines, true)) throw new DomainException('Machine unpublished');
		$lock = Zend_Db_Table::getDefaultAdapter()->getConnection()->inTransaction() ? $this->lock() : '';
		$item = ($this->items ??= new Shops_Model_DbTable_Item())->getInquiryItemForUpdate($id, $lock);
		if(!$item || (int)$item['clientid'] !== $this->data->ownerid || !($this->categories ??= new Shops_Model_DbTable_Category())->getCategory((int)$item['shopcatid'], $lock)) throw new DomainException('Machine unpublished', 404);
		return $item;
	}

	public function machine(stdClass $assignment): array
	{
		$entry = $this->entry($assignment);
		// Within the calculation transaction a locked machine row stays current; outside it every call reads again.
		$transaction = Zend_Db_Table::getDefaultAdapter()->getConnection()->inTransaction();
		if($transaction && isset($this->machines[$entry->itemid])) return $this->machines[$entry->itemid];
		$lock = $transaction ? $this->lock() : '';
		$item = ($this->items ??= new Shops_Model_DbTable_Item())->getInquiryItemForUpdate($entry->itemid, $lock);
		if(!$item || $item['sku'] !== $entry->sku || $item['manufacturersku'] !== $entry->manufacturersku || !($this->categories ??= new Shops_Model_DbTable_Category())->getCategory((int)$item['shopcatid'], $lock)) throw new DomainException('Machine unpublished', 404);
		if($transaction) $this->machines[$entry->itemid] = $item;
		return $item;
	}

	public function authorizeRow(array $row): void
	{
		$this->assertCurrent(); $key = $row['dataset_key'].'@'.$row['revision'];
		// Compressor curves are named by the catalog; central profiles and fluid properties of the owner are found by assignment or medium.
		$curve = $row['dataset_type'] === 'compressor_polynomial' && isset($this->references[$key]) && hash_equals($this->references[$key]['sha256'], $row['payload_sha256']);
		if((int)$row['clientid'] !== $this->data->ownerid || (!$curve && !in_array($row['dataset_type'], self::CENTRAL_TYPES, true)) || strlen($row['payload_json']) > 262144) throw new DomainException('Technical publication unavailable');
	}

	public function authorizeRecord(stdClass $record): void
	{
		$this->assertCurrent();
		if($reason = $this->recordReason($record)) throw new DomainException('Technical publication unavailable: '.$reason);
	}

	// Public use rules of one technical record; current publications check them per machine before any calculation.
	public function recordReason(stdClass $record): ?string
	{
		if(($record->import_context->production_import_allowed ?? null) === false) return 'source_public_use_prohibited';
		if(!in_array($record->dataset_type ?? null, self::CENTRAL_TYPES, true) && ($record->data->operating_envelope ?? null) === null) return 'operating_envelope_missing';
		if(count($record->data->operating_envelope->vertices ?? []) > 128) return 'operating_envelope_limit';
		if($this->sources !== null) foreach(array_merge([$record->source], $record->sources ?? []) as $source) if(!in_array($source->sha256, $this->sources, true)) return 'source_not_released';
		return null;
	}

	// Website context for the active archive of a compressor article named by a configured machine.
	public function articleContext(array $item): array
	{
		$this->assertCurrent();
		if(!$this->current || (int)$item['clientid'] !== $this->data->ownerid || (int)($item['deleted'] ?? 0) !== 0) throw new DomainException('Technical publication unavailable');
		$path = BASE_PATH.'/files/items/'.(new DEEC_Directory())->getUrl((int)$item['id'], $this->data->ownerid);
		DEEC_Emailattachment::checkPath($path);
		return ['owner' => $this->data->ownerid, 'item' => array_intersect_key($item, array_flip(['id', 'clientid', 'parentid', 'manufacturersku', 'manufacturerid', 'sku'])), 'path' => $path];
	}

	public function fileContext(string $key, stdClass $ref): array
	{
		$this->assertCurrent(); $identity = $key.'@'.$ref->revision;
		if(!isset($this->references[$identity])) throw new DomainException('Technical publication unavailable');
		$row = Zend_Db_Table::getDefaultAdapter()->fetchRow('SELECT * FROM technicaldataset WHERE clientid = ? AND dataset_key = ? AND revision = ?', [$this->data->ownerid, $key, $ref->revision]);
		if(!$row) throw new DomainException('Technical publication unavailable');
		$this->authorizeRow($row);
		if(!hash_equals($row['payload_sha256'], hash('sha256', $row['payload_json']))) throw new DomainException('Technical publication unavailable');
		$record = Items_Service_TechnicalJson::decode($row['payload_json'])->record;
		if(!isset($record->file_ref) || (new Items_Service_TechnicalSchema())->fileReference($record->file_ref) != $ref) throw new DomainException('Technical publication unavailable');
		$item = Zend_Db_Table::getDefaultAdapter()->fetchRow('SELECT id, clientid, parentid, manufacturersku, manufacturerid, sku FROM item WHERE id = ? AND clientid = ? AND deleted = 0', [$ref->itemid, $this->data->ownerid]);
		if(!$item || $item['sku'] !== $this->references[$identity]['sku'] || $item['manufacturersku'] !== $this->references[$identity]['manufacturersku']) throw new DomainException('Technical publication unavailable');
		$path = BASE_PATH.'/files/items/'.(new DEEC_Directory())->getUrl($ref->itemid, $this->data->ownerid);
		DEEC_Emailattachment::checkPath($path);
		return ['owner' => $this->data->ownerid, 'item' => $item, 'path' => $path];
	}

	public function fileBudget(string $path, int $bytes): void
	{
		$this->assertCurrent(); $this->files[$path] = $bytes;
		if($bytes > 2097152 || array_sum($this->files) > 16777216) throw new DomainException('Public technical file budget exceeded');
	}

	public function step(): void
	{
		$this->assertCurrent(); if(++$this->work > 512) throw new DomainException('Publication work exceeds limit');
	}
}
