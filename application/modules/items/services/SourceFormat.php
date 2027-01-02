<?php

// Format rules of manufacturer documents (Q2a, table sourceformat): which columns of a table read from a document are which
// fields of a price list (area pricelist), of the items (area item) or which attributes (area attribute, read by
// Items_Service_SourceAttributes, PIM-132 Q3) or the spare parts or accessories of one device (area relation, read by
// Items_Service_SourceRelations, P-D). A rule belongs to the owner tenant of the items and one
// of its manufacturers; it is data in the fixed schema of check(), never executed. A saved revision never changes: a changed
// rule is the next revision of its name, and only a revision a user marked as reviewed is used. Version 1 knows one price
// type only, the net list price of a manufacturer list (Q5 price types): never a purchase, supplier or sales price, never a
// gross list. Rules of the price list need the rights of the price list import, rules of the items the right to edit items.
final class Items_Service_SourceFormat
{
	public const VERSION = 1;
	public const AREAS = ['pricelist', 'item', 'attribute', 'relation'];
	// Header texts per field and their length; a table column is the field when its header is one of them (same() rules).
	public const HEADERS = 10;
	private const LENGTH = 255;
	private const NAME = 128;
	private const KEYS = ['pricelist' => ['version', 'area', 'basis', 'currency', 'priceunit', 'number', 'columns'], 'item' => ['version', 'area', 'units', 'number', 'columns'],
		'attribute' => ['version', 'area', 'number', 'columns', 'attributes', 'models', 'series'], 'relation' => ['version', 'area', 'type', 'devices', 'columns', 'series', 'fitting', 'evidence']];
	// The attributes an attribute rule names at most, and the fields of each.
	public const ATTRIBUTES = 200;
	// The most layouts (rows of the model numbers) one attribute rule may hold (KO P-B).
	public const LAYOUTS = 5;
	// What the numbers of a model row without label are: item or manufacturer numbers, or model names such as sizes, which
	// find their items through the alias of type model only (P-C).
	public const BARE = ['sku', 'manufacturersku', 'model'];
	private const ATTRIBUTE = ['headers', 'attrkey', 'unit', 'condition'];
	// The number formats a rule may name (KO 29.12.): decimal sign and thousands sign, as a regex class of the characters
	// that write it in documents (spaces also as no-break spaces, the apostrophe also typographic).
	public const DECIMALS = [',', '.'];
	public const THOUSANDS = ['.' => '\\.', ',' => ',', ' ' => '[ \\x{a0}\\x{202f}]', "'" => "['\\x{2019}]"];

	private Zend_Db_Adapter_Abstract $db;
	private int $clientId;
	private int $userId;

	public function __construct()
	{
		$items = new Items_Model_DbTable_Item();
		$this->db = $items->getAdapter();
		$this->clientId = $items->getClientId();
		$this->userId = (int)(((array)Zend_Registry::get('User'))['id'] ?? 0);
	}

	/** The layouts of an attribute rule's models: none, the one or each of the list (KO P-B). */
	public static function layouts(?array $models): array
	{
		return $models === null ? [] : (array_is_list($models) ? $models : [$models]);
	}

	/**
	 * The rule in its one form (keys in order, header texts trimmed), or DomainException ITEMS_SOURCE_RULE: version 1, an
	 * area, and columns of the fields of the area, each with 1 to HEADERS header texts, an item number (sku or
	 * manufacturersku) among them; one header text may name only one field.
	 * - pricelist: basis net, a price unit of the price list import, a currency code or none (then chosen in the preview),
	 *   the number format of the amounts or none (number: decimal and thousands sign, different, see amount());
	 *   listprice is required.
	 * - item: at least one item field besides the numbers, and the unit of the lengths and of the weights read (units), each
	 *   only when such a column is read (ITEMS_SOURCE_RULE_UNIT); the number format like a price list rule.
	 * - attribute: only the item numbers as columns, and 1 to ATTRIBUTES attributes, each with its header texts (or row
	 *   labels when models are columns), its key, a catalog unit or none and a reference condition key@revision or none;
	 *   one attribute at one point once. Whether key and condition exist for the items is decided when reading.
	 *   models: none, or the row of the model numbers when every model is a column (row, from 0); a manufacturer with several
	 *   layouts gives a list of 2 to LAYOUTS such rows, each once (KO P-B), a single one stays an object.
	 *   number: the number format of the values, like a price list rule.
	 * - relation: the type of the parts (spare part or accessory); quantity and recommended are read as text only. The
	 *   devices: one per file, or a column "fits" of the rows, or devices: matrix when every device is a column (P-D2), or a
	 *   column "devicetext" whose text names the device among other words (P-D3), then optionally with the series of its
	 *   model names, or devices: heading when the section title above the rows names them (decision 14, form C). One rule reads the devices one way only. With a column "fits" the other ways it names devices
	 *   (Items_Service_SourceRelations::FITTING, decision 14) that are switched on, each once and in that order.
	 */
	public static function check(array $rule): array
	{
		$area = $rule['area'] ?? null;
		// The numbers of a model row without label stand under no column head: its field names them (KO L2).
		$layouts = $area === 'attribute' && is_array($rule['models'] ?? null) ? self::layouts($rule['models']) : [];
		$bare = $layouts && !array_filter($layouts, static fn($layout): bool => !is_array($layout) || !isset($layout['field']));
		// The label of a model row may name model names such as sizes too, as the series name over them does (KO, P-C c).
		$labelled = !$bare && $layouts;
		$fields = match($area) { 'pricelist' => Items_Service_PriceList::FIELDS, 'item' => Items_Service_SourceItems::FIELDS, 'attribute' => $labelled ? self::BARE : ['sku', 'manufacturersku'], 'relation' => Items_Service_SourceRelations::FIELDS, default => [] };
		$valid = $fields && !array_diff(array_keys($rule), self::KEYS[$area]) && ($rule['version'] ?? null) === self::VERSION
			&& is_array($rule['columns'] ?? null) && !array_diff(array_keys($rule['columns']), $fields) && ($bare || isset($rule['columns']['sku']) || isset($rule['columns']['manufacturersku']) || isset($rule['columns']['model']))
			&& match($area) {
				'item' => (bool)array_diff(array_keys($rule['columns']), ['sku', 'manufacturersku']),
				'attribute' => is_array($rule['attributes'] ?? null) && array_is_list($rule['attributes']) && $rule['attributes'] && count($rule['attributes']) <= self::ATTRIBUTES,
				'pricelist' => ($rule['basis'] ?? null) === 'net' && in_array($rule['priceunit'] ?? null, Items_Service_PriceList::UNITS, true)
					&& (($rule['currency'] ?? null) === null || is_string($rule['currency']) && preg_match('/^[A-Z]{3}$/D', $rule['currency'])) && isset($rule['columns']['listprice']),
				'relation' => in_array($rule['type'] ?? null, Items_Service_SourceRelations::TYPES, true) && !(isset($rule['columns']['fits']) && isset($rule['columns']['devicetext']))
					&& (!array_key_exists('devices', $rule) || in_array($rule['devices'], ['matrix', 'heading'], true) && !isset($rule['columns']['fits']) && !isset($rule['columns']['devicetext']))
					&& (!array_key_exists('series', $rule) || isset($rule['columns']['devicetext']) && is_int($rule['series']) && $rule['series'] > 0)
					&& (!array_key_exists('fitting', $rule) || isset($rule['columns']['fits']) && is_array($rule['fitting']) && $rule['fitting'] && !array_filter($rule['fitting'], static fn($way): bool => !is_string($way))
						&& $rule['fitting'] === array_values(array_intersect(Items_Service_SourceRelations::FITTING, $rule['fitting'])))
					// Where the document says that an empty cell means all devices of the list: one line of text, only with that way.
					&& (!array_key_exists('evidence', $rule) || in_array('all', $rule['fitting'] ?? [], true) && is_string($rule['evidence']) && $rule['evidence'] !== ''
						&& trim((string)preg_replace('/\s+/u', ' ', $rule['evidence'])) === $rule['evidence'] && mb_strlen($rule['evidence']) <= Items_Service_SourceRelations::EVIDENCE),
			};
		if(!$valid) throw new DomainException('ITEMS_SOURCE_RULE');
		// 1 to HEADERS header texts, trimmed; one text names one field or attribute only.
		$seen = [];
		$headers = static function($texts) use (&$seen): array {
			if(!is_array($texts) || !array_is_list($texts) || !$texts || count($texts) > self::HEADERS) throw new DomainException('ITEMS_SOURCE_RULE');
			$checked = [];
			foreach($texts as $text) {
				if(!is_string($text) || !mb_check_encoding($text, 'UTF-8') || preg_match('/[\x00-\x1f\x7f]/', $text) || ($text = trim($text)) === '' || mb_strlen($text) > self::LENGTH) throw new DomainException('ITEMS_SOURCE_RULE');
				if(isset($seen[self::same($text)])) throw new DomainException('ITEMS_SOURCE_RULE');
				$seen[self::same($text)] = true;
				$checked[] = $text;
			}
			return $checked;
		};
		$columns = [];
		foreach($fields as $field) if(isset($rule['columns'][$field])) $columns[$field] = $headers($rule['columns'][$field]);
		$number = $rule['number'] ?? null;
		if($number !== null && (!is_array($number) || array_keys($number) !== ['decimal', 'thousands'] || !in_array($number['decimal'], self::DECIMALS, true)
			|| !is_string($number['thousands']) || !isset(self::THOUSANDS[$number['thousands']]) || $number['thousands'] === $number['decimal'])) throw new DomainException('ITEMS_SOURCE_RULE');
		if($area === 'attribute') {
			$attributes = $points = [];
			foreach($rule['attributes'] as $entry) {
				if(!is_array($entry) || array_diff(array_keys($entry), self::ATTRIBUTE)) throw new DomainException('ITEMS_SOURCE_RULE');
				$entry += ['unit' => null, 'condition' => null];
				$attrkey = $entry['attrkey'] ?? null;
				[$unit, $condition] = [$entry['unit'], $entry['condition']];
				if(!is_string($attrkey) || !preg_match(Items_Service_AttributeIdentity::KEY, $attrkey) || $unit !== null && (!is_string($unit) || !Items_Service_AttributeUnits::known($unit))
					|| $condition !== null && (!is_string($condition) || !preg_match('/^(.+)@[1-9][0-9]{0,8}$/D', $condition, $match) || !preg_match(Items_Service_AttributeIdentity::KEY, $match[1]))) throw new DomainException('ITEMS_SOURCE_RULE');
				// One attribute at one point once, so that one cell never has two readings.
				$point = json_encode([$attrkey, $condition]);
				if(isset($points[$point])) throw new DomainException('ITEMS_SOURCE_RULE');
				$points[$point] = true;
				$attributes[] = ['headers' => $headers($entry['headers'] ?? null), 'attrkey' => $attrkey, 'unit' => $unit, 'condition' => $condition];
			}
			$models = $rule['models'] ?? null;
			if($models !== null && (!is_array($models) || array_is_list($models) && (count($models) < 2 || count($models) > self::LAYOUTS))) throw new DomainException('ITEMS_SOURCE_RULE');
			// A model row without label names the field its numbers are (KO L2); each layout once.
			$rows = [];
			foreach($models === null ? [] : self::layouts($models) as $layout) {
				if(!is_array($layout) || !in_array(array_keys($layout), [['row'], ['row', 'field']], true) || !is_int($layout['row']) || $layout['row'] < 0
					|| array_key_exists('field', $layout) && !in_array($layout['field'], self::BARE, true) || isset($rows[$layout['row'].':'.(int)isset($layout['field'])])) throw new DomainException('ITEMS_SOURCE_RULE');
				$rows[$layout['row'].':'.(int)isset($layout['field'])] = true;
			}
			// The series whose items the model names of the documents name (KO VM-160); a rule without it keeps its form.
			$series = $rule['series'] ?? null;
			if($series !== null && (!is_int($series) || $series <= 0)) throw new DomainException('ITEMS_SOURCE_RULE');
			return ['version' => self::VERSION, 'area' => $area, 'number' => $number, 'columns' => $columns, 'attributes' => $attributes, 'models' => $models] + ($series === null ? [] : ['series' => $series]);
		}
		// A rule without devices as columns, series or other ways of the column "fits" keeps the form of P-D.
		if($area === 'relation') return ['version' => self::VERSION, 'area' => $area, 'type' => $rule['type']] + (isset($rule['devices']) ? ['devices' => $rule['devices']] : []) + ['columns' => $columns]
			+ (isset($rule['series']) ? ['series' => $rule['series']] : []) + (isset($rule['fitting']) ? ['fitting' => $rule['fitting']] : []) + (isset($rule['evidence']) ? ['evidence' => $rule['evidence']] : []);
		if($area === 'pricelist') return ['version' => self::VERSION, 'area' => $area, 'basis' => 'net', 'currency' => $rule['currency'] ?? null, 'priceunit' => $rule['priceunit'], 'number' => $number, 'columns' => $columns];
		// The units the read lengths and weights are given in: exactly those of the kinds read.
		$units = $rule['units'] ?? [];
		$kinds = array_keys(array_filter(Items_Service_SourceItems::KINDS, static fn(array $kind) => array_intersect($kind, array_keys($columns))));
		if(!is_array($units) || array_is_list($units) && $units || array_diff(array_keys($units), $kinds) || array_diff($kinds, array_keys($units))) throw new DomainException('ITEMS_SOURCE_RULE_UNIT');
		$normal = [];
		foreach($kinds as $kind) {
			if(!is_string($units[$kind]) || !isset(Items_Service_SourceItems::UNITS[$kind][$units[$kind]])) throw new DomainException('ITEMS_SOURCE_RULE_UNIT');
			$normal[$kind] = $units[$kind];
		}
		return ['version' => self::VERSION, 'area' => $area, 'units' => $normal, 'number' => $number, 'columns' => $columns];
	}

	/**
	 * A number cell as a plain decimal with a point, or ImportValueError with the reason it is held back (KO 29.12.): a
	 * thousands sign only under the number format $number of the rule, exactly in its signs, in groups of three and with
	 * decimals ("1.250,00" for decimal comma and thousands point), a space or apostrophe also in a whole number ("1 245");
	 * without a thousands sign the decimal sign of the format,
	 * without a format a point or a comma. 1.250 or 1,250 without decimals is ambiguous, with or without a format. Nothing
	 * else is guessed: a currency, "ab", several values or a form the format does not fit stay held back. The limits of a
	 * stored value are the caller's (amount() for prices; item lengths and weights after their unit).
	 */
	public static function plain(string $value, ?array $number, int $line, string $field): string
	{
		$fail = static fn(string $reason) => new Items_Service_ImportValueError('Source row '.$line.': invalid decimal '.$field, $reason, $field);
		if(preg_match('/^[+-]?\d{1,3}[.,]\d{3}$/D', $value)) throw $fail('decimal_ambiguous');
		if($number !== null) {
			$decimal = preg_quote($number['decimal'], '/');
			if(preg_match('/^([+-]?)(\d{1,3}(?:'.self::THOUSANDS[$number['thousands']].'\d{3})+)'.$decimal.'(\d+)$/uD', $value, $match)) return $match[1].preg_replace('/\D/', '', $match[2]).'.'.$match[3];
			// A whole number in groups of three with the space or apostrophe the format names ("1 245", "1'245"): neither can be a
			// decimal sign, so nothing is guessed (KO, E-7 F2). Only the named sign; a no-break space counts as the space.
			if(in_array($number['thousands'], [' ', "'"], true) && preg_match('/^([+-]?\d{1,3})((?:'.self::THOUSANDS[$number['thousands']].'\d{3})+)$/uD', $value, $match)) return $match[1].preg_replace('/\D/', '', $match[2]);
			if(preg_match('/^[+-]?\d+(?:'.$decimal.'\d+)?$/D', $value)) return str_replace($number['decimal'], '.', $value);
			if(preg_match('/^[+-]?[\d.,\x{a0}\x{202f} \'\x{2019}]+$/uD', $value)) throw $fail('decimal_format');
		} elseif(preg_match('/^[+-]?(?:\d+(?:\.\d+)?|\.\d+)$/D', str_replace(',', '.', $value))) return str_replace(',', '.', $value);
		// No plain number: the reason of the import, a thousands sign without a format as one the rule can name.
		try {
			return Items_Service_CsvImport::decimal($value, $line, $field);
		} catch(Items_Service_ImportValueError $error) {
			throw $error->reason === 'decimal_thousands' ? $fail('decimal_unformatted') : $error;
		}
	}

	/** A price cell as the plain decimal the price list import reads (plain() within its limits), or ImportValueError. */
	public static function amount(string $value, ?array $number, int $line, string $field): string
	{
		return Items_Service_CsvImport::decimal(self::plain($value, $number, $line, $field), $line, $field);
	}

	/** A header as it is compared: case and the spaces between words do not count. */
	public static function same(string $text): string
	{
		return mb_strtolower(trim(preg_replace('/\s+/u', ' ', $text)));
	}

	/**
	 * Saves the rule as the next revision of its name for a manufacturer of the tenant, unreviewed; the same rule as the
	 * latest revision in use gives that one. Returns the id of the revision.
	 */
	public function save(int $manufacturerId, string $name, array $rule): int
	{
		self::require();
		$name = trim($name);
		if($name === '' || mb_strlen($name) > self::NAME || !mb_check_encoding($name, 'UTF-8') || preg_match('/[\x00-\x1f\x7f]/', $name)) throw new DomainException('ITEMS_SOURCE_RULE_NAME');
		$rule = self::check($rule);
		self::require($rule['area']);
		$json = json_encode($rule, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
		$this->db->beginTransaction();
		try {
			if(!$this->db->fetchOne('SELECT id FROM manufacturer WHERE clientid = ? AND id = ? AND deleted = 0 FOR UPDATE', [$this->clientId, $manufacturerId])) throw new DomainException('ITEMS_SOURCE_MANUFACTURER');
			if(isset($rule['series']) && !$this->db->fetchOne("SELECT id FROM category WHERE clientid = ? AND id = ? AND type = 'series' AND deleted = 0", [$this->clientId, $rule['series']])) throw new DomainException('ITEMS_SOURCE_RULE_SERIES_MISSING');
			$latest = $this->db->fetchRow('SELECT id, revision, mapping_sha256, deleted FROM sourceformat WHERE clientid = ? AND manufacturerid = ? AND name = ? ORDER BY revision DESC LIMIT 1 FOR UPDATE', [$this->clientId, $manufacturerId, $name]);
			// A removed revision is not given back: the same rule again is its next revision.
			if($latest && !(int)$latest['deleted'] && hash_equals($latest['mapping_sha256'], hash('sha256', $json))) $id = (int)$latest['id'];
			else {
				$now = $this->db->fetchOne('SELECT NOW()');
				$this->db->insert('sourceformat', ['clientid' => $this->clientId, 'manufacturerid' => $manufacturerId, 'name' => $name, 'kind' => 'table', 'revision' => $latest ? (int)$latest['revision'] + 1 : 1,
					'mapping_json' => $json, 'mapping_sha256' => hash('sha256', $json), 'created' => $now, 'createdby' => $this->userId, 'modified' => $now, 'modifiedby' => $this->userId]);
				$id = (int)$this->db->lastInsertId();
			}
			$this->db->commit();
			return $id;
		} catch(Throwable $error) {
			$this->db->rollBack();
			throw $error;
		}
	}

	/** Marks a revision as reviewed by the user: from now on it may be used. */
	public function review(int $id): void
	{
		$this->area($id);
		$set = $this->db->query('UPDATE sourceformat SET reviewed = NOW(), reviewedby = ?, modified = NOW(), modifiedby = ? WHERE clientid = ? AND id = ? AND deleted = 0 AND reviewed IS NULL', [$this->userId, $this->userId, $this->clientId, $id])->rowCount();
		if($set !== 1 && !$this->db->fetchOne('SELECT id FROM sourceformat WHERE clientid = ? AND id = ? AND deleted = 0 AND reviewed IS NOT NULL', [$this->clientId, $id])) throw new DomainException('ITEMS_SOURCE_RULE_NOT_FOUND');
	}

	/** Removes a revision from use; it stays as the record of what was read with it. */
	public function remove(int $id): void
	{
		$this->area($id);
		$set = $this->db->query('UPDATE sourceformat SET deleted = 1, modified = NOW(), modifiedby = ? WHERE clientid = ? AND id = ? AND deleted = 0', [$this->userId, $this->clientId, $id])->rowCount();
		if($set !== 1) throw new DomainException('ITEMS_SOURCE_RULE_NOT_FOUND');
	}

	/** The revisions in use of the tenant (of one manufacturer) the user may use, latest first, with their rule. */
	public function rules(?int $manufacturerId = null): array
	{
		self::require();
		$rows = $this->db->fetchAll('SELECT f.id, f.manufacturerid, m.name AS manufacturer, f.name, f.revision, f.mapping_json, f.reviewed, f.reviewedby, f.created, f.createdby FROM sourceformat f'
			.' JOIN manufacturer m ON m.clientid = f.clientid AND m.id = f.manufacturerid AND m.deleted = 0 WHERE f.clientid = ? AND f.deleted = 0'.($manufacturerId === null ? '' : ' AND f.manufacturerid = '.(int)$manufacturerId)
			.' ORDER BY m.name, f.name, f.revision DESC', [$this->clientId]);
		foreach($rows as &$row) $row['rule'] = self::check(json_decode($row['mapping_json'], true, 8, JSON_THROW_ON_ERROR));
		unset($row);
		$rows = array_filter($rows, static fn(array $row) => self::allowed($row['rule']['area']));
		return array_values(array_map(static function(array $row): array { unset($row['mapping_json']); return $row; }, $rows));
	}

	/**
	 * A reviewed revision in use of area $area, of a manufacturer of the tenant, for reading a document: id, manufacturerid,
	 * name, revision, sha256 and the checked rule.
	 */
	public function rule(int $id, string $area): array
	{
		self::require($area);
		$row = $this->db->fetchRow('SELECT f.id, f.manufacturerid, f.name, f.revision, f.mapping_json, f.mapping_sha256 FROM sourceformat f JOIN manufacturer m ON m.clientid = f.clientid AND m.id = f.manufacturerid AND m.deleted = 0'
			." WHERE f.clientid = ? AND f.id = ? AND f.deleted = 0 AND f.kind = 'table' AND f.reviewed IS NOT NULL", [$this->clientId, $id]);
		if(!$row || !hash_equals($row['mapping_sha256'], hash('sha256', $row['mapping_json']))) throw new DomainException('ITEMS_SOURCE_RULE_NOT_FOUND');
		$rule = self::check(json_decode($row['mapping_json'], true, 8, JSON_THROW_ON_ERROR));
		if($rule['area'] !== $area) throw new DomainException('ITEMS_SOURCE_RULE_NOT_FOUND');
		return ['id' => (int)$row['id'], 'manufacturerid' => (int)$row['manufacturerid'], 'name' => $row['name'], 'revision' => (int)$row['revision'], 'sha256' => $row['mapping_sha256'], 'rule' => $rule];
	}

	/**
	 * The read file $fileId of a processing case of the tenant for a reviewed rule (rule()): the job and file ids, the version,
	 * its file name and the read result. The case must name no manufacturer or the rule's, the version must be readable by the
	 * user now, unchanged, not withdrawn and not followed by a later version of its document, and the file read (done, or
	 * partial: then partial is true).
	 */
	public function document(int $fileId, array $format): array
	{
		$file = $this->db->fetchRow('SELECT f.id, f.jobid, f.sourceclientid, f.versionid, f.sha256, j.manufacturerid FROM sourcejobfile f JOIN sourcejob j ON j.clientid = f.clientid AND j.id = f.jobid WHERE f.clientid = ? AND f.id = ?', [$this->clientId, $fileId]);
		if(!$file) throw new DomainException('ITEMS_SOURCE_NOT_FOUND');
		if($file['manufacturerid'] !== null && (int)$file['manufacturerid'] !== $format['manufacturerid']) throw new DomainException('ITEMS_SOURCE_RULE_MANUFACTURER');
		// The version as the user may use it now; result() checks the read right again and the checksums of the parts.
		$documents = Application_Service_Documents::home();
		$version = $documents && $documents->clientId() === (int)$file['sourceclientid'] ? Items_Service_Source::version($documents, (int)$file['versionid']) : 'rights';
		if(!is_array($version) || !hash_equals($file['sha256'], $version['sha256'])) throw new DomainException($version === 'withdrawn' ? 'ITEMS_SOURCE_WITHDRAWN' : 'ITEMS_SOURCE_NOT_FOUND');
		$later = $this->db->fetchOne('SELECT l.id FROM libraryversion v JOIN libraryversion l ON l.clientid = v.clientid AND l.knowledgeid = v.knowledgeid AND l.id <> v.id AND l.revision > v.revision AND l.withdrawn IS NULL WHERE v.clientid = ? AND v.id = ? LIMIT 1',
			[(int)$file['sourceclientid'], (int)$file['versionid']]);
		if($later) throw new DomainException('ITEMS_SOURCE_OUTDATED');
		$result = (new Items_Service_Source())->result($fileId);
		if(!($result['state'] === 'done' && $result['complete'] || $result['state'] === 'partial')) throw new DomainException('ITEMS_SOURCE_UNREAD');
		$filename = (string)$this->db->fetchOne('SELECT filename FROM libraryversion WHERE clientid = ? AND id = ?', [(int)$file['sourceclientid'], (int)$file['versionid']]);
		return ['fileid' => (int)$file['id'], 'jobid' => (int)$file['jobid'], 'versionid' => (int)$file['versionid'], 'sha256' => $file['sha256'], 'filename' => $filename, 'tables' => $result['tables'], 'partial' => $result['state'] === 'partial'];
	}

	/**
	 * The rows of the tables of a read file under a checked rule: [lines (line, page, table, row, values by field, unclear),
	 * tables (table, pages, state used|columns|ambiguous), header titles by field of each used table]. A table is used only
	 * when its headers name each field in at most one column and $usable accepts the fields found; nothing is taken by the
	 * order of the text. A row is unclear when a cell read is not ok or a cell over several columns crosses a column read;
	 * rows without any value read are left out.
	 */
	public static function lines(array $tables, array $rule, callable $usable): array
	{
		$texts = [];
		foreach($rule['columns'] as $field => $headers) foreach($headers as $text) $texts[self::same($text)] = $field;
		$lines = []; $used = []; $titles = []; $line = 0;
		foreach($tables as $table) {
			$columns = [];
			foreach($table['columns'] as $column) if(isset($texts[$key = self::same((string)$column['title'])])) $columns[$texts[$key]][] = $column;
			$state = array_filter($columns, static fn($found) => count($found) > 1) ? 'ambiguous' : ($usable($columns) ? 'used' : 'columns');
			$used[] = ['table' => (int)$table['table'], 'pages' => $table['pages'], 'state' => $state];
			if($state !== 'used') continue;
			$columns = array_map(static fn($found) => $found[0], $columns);
			$titles[] = array_map(static fn($column) => (string)$column['title'], $columns);
			foreach($table['rows'] as $row) {
				$values = []; $unclear = false;
				foreach($columns as $field => $column) {
					$cells = array_values(array_filter($row['cells'], static fn($cell) => $cell['column'] === $column['column']));
					$values[$field] = $cells ? (string)$cells[0]['text'] : '';
					if($cells && $cells[0]['state'] !== 'ok') $unclear = true;
				}
				foreach($row['cells'] as $cell) if($cell['column'] === null) foreach($columns as $column) if(min($cell['box'][2], $column['x1']) - max($cell['box'][0], $column['x0']) > 0) $unclear = true;
				if(!array_filter($values, static fn($value) => trim($value) !== '')) continue;
				// The section title above the row (DEEC_Pdf_Tables), for a rule reading the devices from it.
				$lines[] = ['line' => ++$line, 'page' => (int)$row['page'], 'table' => (int)$table['table'], 'row' => (int)$row['row'], 'values' => $values, 'unclear' => $unclear]
					+ (isset($row['heading']['text']) ? ['heading' => (string)$row['heading']['text']] : []);
			}
		}
		return [$lines, $used, $titles];
	}

	// Who may use rules of an area: every area needs the right to edit items, a price list also the price list import's.
	private static function allowed(?string $area): bool
	{
		return $area === 'pricelist' ? Items_Service_PriceList::allowed() : Items_Service_SourceItems::allowed();
	}

	private static function require(?string $area = null): void
	{
		if(!self::allowed($area)) throw new DomainException('MESSAGES_ACCESS_DENIED');
	}

	// The rights for a stored revision of the tenant, by its area.
	private function area(int $id): void
	{
		self::require();
		$json = $this->db->fetchOne('SELECT mapping_json FROM sourceformat WHERE clientid = ? AND id = ? AND deleted = 0', [$this->clientId, $id]);
		if($json === false) throw new DomainException('ITEMS_SOURCE_RULE_NOT_FOUND');
		self::require(self::check(json_decode($json, true, 8, JSON_THROW_ON_ERROR))['area']);
	}
}
