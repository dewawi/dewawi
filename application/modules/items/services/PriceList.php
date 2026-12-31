<?php

// Manufacturer price lists (PE-4e): the net prices of a list become list prices of the tenant's items, each with its list as
// source; a recycling fee the list names (RAEE, WEEE) is kept beside the list price as its own price, never added to it.
// Nothing else of an item changes (never cost, price or status), no item is created, and the file itself is never stored.
// Lists and prices belong to the owner of the items; reading them needs the view right for purchase prices, importing and
// withdrawing the edit right for purchase prices and items.
class Items_Service_PriceList
{
	public const TYPE = 'listprice';
	public const LEVY = 'levy';
	// Import area of the reader: a price sheet has at least a listprice column, named for example "Preisliste".
	public const AREAS = ['pricelist' => ['listprice']];
	public const ALIASES = ['pricelist' => ['pricelist', 'prices', 'preisliste', 'preise']];
	public const FIELDS = ['sku', 'manufacturersku', 'gtin', 'listprice', 'levy', 'currency', 'title'];
	// Usual column names of manufacturer lists, read as the field. A number of the list is the manufacturer's, never the own
	// item number: sku keeps its technical name. On this page every price is a list price, so a plain "Preis" is one too;
	// a "Nettopreis" or "Net price" of a dealer list is often a discounted purchase price, so such a column stays unread. A list
	// price column may carry the list's version ("Listino 2027", "Listenpreis 2027_1"); discounts are never read.
	public const COLUMNS = [
		'manufacturersku' => ['Herstellernummer', 'Herstellerartikelnummer', 'Hersteller-Artikelnummer', 'Artikelnummer', 'Artikel-Nr.', 'Art.-Nr.', 'Bestellnummer', 'Bestell-Nr.',
			'Manufacturer part number', 'Part number', 'Part no.', 'Article number', 'Order number', 'MPN', 'Codice articolo', 'Cod. art.', 'CodArt'],
		'gtin' => ['EAN', 'EAN-Code', 'EAN/GTIN', 'GTIN/EAN'],
		'listprice' => ['Listenpreis', 'Preis', 'Listenpreis netto', 'List price', 'Price', 'Listino', 'Prezzo di listino', 'Prezzo listino'],
		'levy' => ['Entsorgungsbeitrag', 'WEEE-Beitrag', 'Recycling fee', 'WEEE fee', 'WEEE', 'RAEE', 'Contributo RAEE', 'Valore RAEE', 'ValRAEE'],
		'currency' => ['Währung', 'Currency', 'Valuta'],
		'title' => ['Bezeichnung', 'Artikelbezeichnung', 'Produktbezeichnung', 'Description', 'Product name', 'Descrizione', 'Descrizione articolo', 'DesArt', 'DesArt1'],
	];
	public const VERSIONED = ['listprice'];
	// Columns of the file of open rows (PriceListPage) beside those of the product import, read there without effect: the line
	// of the list and why the row stayed open.
	public const OPEN_COLUMNS = ['pricelistline', 'pricelistreason'];
	public const UNITS = [1, 10, 100];
	// A list price that changes by more than this share is marked in the preview, never refused.
	public const DEVIATION = 0.1;
	// Rows shown in the preview per kind; the counts stay exact.
	public const SHOWN = 200;
	private const CHUNK = 500;
	private const LENGTH = 255;

	private Zend_Db_Adapter_Abstract $db;
	private int $clientId;

	// The owner tenant of the items; a caller bound to its own adapter and tenant (the product export) passes both.
	public function __construct(?Zend_Db_Adapter_Abstract $db = null, ?int $clientId = null)
	{
		$items = new Items_Model_DbTable_Item();
		$this->db = $db ?? $items->getAdapter();
		$this->clientId = $clientId ?? $items->getClientId();
	}

	public static function known(string $column, ?string $area = null): bool { return in_array($column, self::FIELDS, true); }

	public static function reader(): Items_Service_ExcelImport { return new Items_Service_ExcelImport(self::AREAS, self::ALIASES, self::COLUMNS, self::VERSIONED); }

	public static function allowed(string $permission = 'edit'): bool
	{
		return DEEC_Permission::purchasePrices($permission) && ($permission === 'view' || (new DEEC_Permission((array)Zend_Registry::get('User')))->hasPermission('items', 'item', 'edit'));
	}

	// Manufacturers of the owner tenant (id => name).
	public function manufacturers(): array
	{
		$this->require('edit');
		return $this->db->fetchPairs('SELECT id, name FROM manufacturer WHERE clientid = ? AND deleted = 0 ORDER BY ordering, name, id', [$this->clientId]);
	}

	// Currency codes of the owner tenant, its primary currency first.
	public function currencies(): array
	{
		$this->require('edit');
		return array_values(array_filter($this->db->fetchCol('SELECT code FROM currency WHERE clientid = ? AND deleted = 0 ORDER BY ordering, id', [$this->clientId]), static fn($code) => is_string($code) && preg_match('/^[A-Z]{3}$/D', $code)));
	}

	// The checked header of a list; a gross list is refused, its prices are never converted.
	public function header(array $data): array
	{
		$this->require('edit');
		if(($data['basis'] ?? 'net') !== 'net') throw new DomainException('ITEMS_PRICELIST_GROSS');
		$title = self::text($data['title'] ?? null);
		if($title === null || $title === '') throw new DomainException('ITEMS_PRICELIST_TITLE');
		$version = self::text($data['version'] ?? '');
		if($version === null || mb_strlen($version) > 64) throw new DomainException('ITEMS_PRICELIST_VERSION');
		$manufacturer = filter_var($data['manufacturerid'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
		if(!$manufacturer || !isset($this->manufacturers()[$manufacturer])) throw new DomainException('ITEMS_PRICELIST_MANUFACTURER');
		$date = is_string($data['pricedate'] ?? null) ? DateTime::createFromFormat('!Y-m-d', $data['pricedate']) : false;
		if(!$date || $date->format('Y-m-d') !== $data['pricedate']) throw new DomainException('ITEMS_PRICELIST_DATE');
		if(!is_string($data['currency'] ?? null) || !in_array($data['currency'], $this->currencies(), true)) throw new DomainException('ITEMS_PRICELIST_CURRENCY');
		$unit = filter_var($data['priceunit'] ?? null, FILTER_VALIDATE_INT);
		if(!in_array($unit, self::UNITS, true)) throw new DomainException('ITEMS_PRICELIST_UNIT');
		return ['title' => $title, 'manufacturerid' => $manufacturer, 'version' => $version === '' ? null : $version, 'pricedate' => $data['pricedate'], 'currency' => $data['currency'], 'priceunit' => $unit];
	}

	// The header of the next version of an earlier list of the tenant: its title, manufacturer, currency and price unit, as
	// far as the tenant still offers them; version and price date are those of the new list.
	public function next(int $id): array
	{
		$this->require('edit');
		$list = $this->db->fetchRow('SELECT title, manufacturerid, currency, priceunit FROM pricelist WHERE clientid = ? AND id = ? AND deleted = 0', [$this->clientId, $id]);
		if(!$list) throw new DomainException('ITEMS_PRICELIST_NOT_FOUND');
		return array_filter(['title' => $list['title'], 'manufacturerid' => isset($this->manufacturers()[(int)$list['manufacturerid']]) ? (int)$list['manufacturerid'] : null,
			'currency' => in_array($list['currency'], $this->currencies(), true) ? $list['currency'] : null, 'priceunit' => in_array((int)$list['priceunit'], self::UNITS, true) ? (int)$list['priceunit'] : null], static fn($value) => $value !== null);
	}

	// The preview of a list: nothing is written. Unreadable rows block the list; rows that name no item, several items or
	// conflicting items are only reported, each kind on its own, and never taken. A caller that read the rows from a
	// document passes what else it read ($context, part of the fingerprint); partial means the document was not read to
	// its end, so items it does not name are not counted.
	public function preview(array $rows, array $header, string $sha256, array $errors = [], array $context = []): array
	{
		$this->require('edit');
		return $this->plan($rows, $header, $sha256, $errors, '', $context);
	}

	// Writes the reviewed list in one transaction, after the same plan under the tenant's import lock matched the preview.
	// $log, given by a caller that keeps a log entry, receives the priced items and the summary inside that transaction.
	public function save(array $rows, array $header, string $sha256, string $filename, string $fingerprint, array $context = [], ?Closure $log = null): array
	{
		$this->require('edit');
		$tables = array_merge(['client', 'item', 'itemalias', 'pricelist', 'itemprice'], $log ? ['productimportlog', 'productimportitem'] : []);
		return Items_Service_CsvImport::transaction($this->db, $this->clientId, $tables, function() use ($rows, $header, $sha256, $filename, $fingerprint, $context, $log) {
			$this->db->fetchOne('SELECT id FROM client WHERE id = ? FOR UPDATE', [$this->clientId]);
			$plan = $this->plan($rows, $header, $sha256, [], ' FOR UPDATE', $context);
			if(!hash_equals($plan['fingerprint'], $fingerprint)) throw new InvalidArgumentException('ITEMS_EXCEL_CHANGED');
			if(!$plan['prices']) throw new InvalidArgumentException('ITEMS_PRICELIST_NOTHING');
			$now = date('Y-m-d H:i:s');
			$user = (int)((array)Zend_Registry::get('User'))['id'];
			$this->db->insert('pricelist', $header + ['clientid' => $this->clientId, 'filename' => mb_substr($filename, 0, self::LENGTH), 'sha256' => $sha256, 'state' => 'active', 'created' => $now, 'createdby' => $user]);
			$list = (int)$this->db->lastInsertId();
			foreach($plan['prices'] as $price) foreach([self::TYPE => $price['amount'], self::LEVY => $price['levy']] as $type => $amount) if($amount !== null) $this->db->insert('itemprice', ['clientid' => $this->clientId,
				'itemid' => $price['itemid'], 'type' => $type, 'amount' => $amount, 'currency' => $header['currency'], 'priceunit' => $header['priceunit'], 'validfrom' => $header['pricedate'], 'pricelistid' => $list, 'created' => $now, 'createdby' => $user]);
			return ['pricelistid' => $list] + $plan['summary'] + ($log ? ['log' => $log(array_column($plan['prices'], 'itemid'), $plan['summary'])] : []);
		});
	}

	// Withdraws the latest active list of its manufacturer while no later list priced one of its items; its prices stay as
	// history and the previous prices apply again.
	public function withdraw(int $id): void
	{
		$this->require('edit');
		Items_Service_CsvImport::transaction($this->db, $this->clientId, ['client', 'pricelist', 'itemprice'], function() use ($id) {
			$this->db->fetchOne('SELECT id FROM client WHERE id = ? FOR UPDATE', [$this->clientId]);
			$list = $this->db->fetchRow("SELECT id, manufacturerid FROM pricelist WHERE clientid = ? AND id = ? AND state = 'active' AND deleted = 0 FOR UPDATE", [$this->clientId, $id]);
			if(!$list) throw new DomainException('ITEMS_PRICELIST_NOT_FOUND');
			$later = $this->db->fetchOne("SELECT id FROM pricelist WHERE clientid = ? AND manufacturerid <=> ? AND id > ? AND state = 'active' AND deleted = 0 LIMIT 1 FOR UPDATE", [$this->clientId, $list['manufacturerid'], $id])
				?: $this->db->fetchOne("SELECT b.id FROM itemprice a JOIN itemprice b ON b.clientid = a.clientid AND b.itemid = a.itemid AND b.type = a.type AND b.pricelistid > a.pricelistid"
					." JOIN pricelist l ON l.clientid = b.clientid AND l.id = b.pricelistid AND l.state = 'active' AND l.deleted = 0 WHERE a.clientid = ? AND a.pricelistid = ? AND b.deleted = 0 LIMIT 1 FOR UPDATE", [$this->clientId, $id]);
			if($later) throw new DomainException('ITEMS_PRICELIST_LATER');
			$this->db->update('pricelist', ['state' => 'withdrawn', 'modified' => date('Y-m-d H:i:s'), 'modifiedby' => (int)((array)Zend_Registry::get('User'))['id']], ['clientid = ?' => $this->clientId, 'id = ?' => $id]);
			return [];
		});
	}

	// The latest lists of the tenant with their manufacturer, number of prices and whether they may be withdrawn now.
	public function lists(int $limit = 20): array
	{
		$this->require('view');
		$lists = $this->db->fetchAll("SELECT l.id, l.title, l.version, l.pricedate, l.currency, l.priceunit, l.filename, l.state, l.created, l.manufacturerid, m.name AS manufacturer,"
			." (SELECT COUNT(*) FROM itemprice p WHERE p.clientid = l.clientid AND p.pricelistid = l.id AND p.type = '".self::TYPE."' AND p.deleted = 0) AS prices"
			." FROM pricelist l LEFT JOIN manufacturer m ON m.id = l.manufacturerid AND m.clientid = l.clientid WHERE l.clientid = ? AND l.deleted = 0 ORDER BY l.id DESC LIMIT ".max(1, $limit), [$this->clientId]);
		$latest = [];
		foreach($lists as &$list) {
			$key = (string)$list['manufacturerid'];
			$list['withdrawable'] = $list['state'] === 'active' && !isset($latest[$key]) && !$this->db->fetchOne("SELECT b.id FROM itemprice a JOIN itemprice b ON b.clientid = a.clientid AND b.itemid = a.itemid AND b.type = a.type AND b.pricelistid > a.pricelistid"
				." JOIN pricelist l ON l.clientid = b.clientid AND l.id = b.pricelistid AND l.state = 'active' AND l.deleted = 0 WHERE a.clientid = ? AND a.pricelistid = ? AND b.deleted = 0 LIMIT 1", [$this->clientId, $list['id']]);
			if($list['state'] === 'active') $latest[$key] = true;
		}
		return $lists;
	}

	private function plan(array $rows, array $header, string $sha256, array $errors, string $lock, array $context = []): array
	{
		$validation = new Items_Service_ImportValidation();
		$validation->setRows($rows);
		foreach($errors as $error) $validation->add(['_line' => $error['line']], (string)$error['field'], $error['reason'], array_intersect_key($error, ['cell' => true, 'function' => true]));
		$entries = []; $titles = []; $empty = 0;
		foreach($rows as $row) {
			$validation->resources();
			if(!empty($row['_invalid'])) continue;
			$entry = ['line' => (int)$row['_line']];
			// The title only names an open row in its file; it is never matched or stored.
			$titles[$entry['line']] = trim((string)($row['title'] ?? ''));
			foreach(['sku', 'manufacturersku', 'gtin', 'listprice', 'levy', 'currency'] as $field) {
				$entry[$field] = trim((string)($row[$field] ?? ''));
				if(mb_strlen($entry[$field]) > self::LENGTH) $validation->add($row, $field, 'text');
			}
			// Spaces around a number are cut off before it is matched; the preview names the cut.
			$entry['trimmed'] = $entry['sku'] !== (string)($row['sku'] ?? '') || $entry['manufacturersku'] !== (string)($row['manufacturersku'] ?? '');
			if($entry['sku'] === '' && $entry['manufacturersku'] === '') { $validation->add($row, 'manufacturersku', 'required'); continue; }
			// A row without a price states no price: it gives no list price, never 0.
			if($entry['listprice'] === '') { $empty++; continue; }
			$amount = $validation->capture($row, 'listprice', static fn() => Items_Service_CsvImport::decimal($entry['listprice'], $entry['line'], 'listprice'));
			if($amount === null) continue;
			if(str_starts_with($amount, '-') && (float)$amount != 0) { $validation->add($row, 'listprice', 'price_negative'); continue; }
			$entry['amount'] = self::amount($amount);
			// A recycling fee is its own price of the row; without one, or at 0, the row names none.
			if($entry['levy'] !== '') {
				$levy = $validation->capture($row, 'levy', static fn() => Items_Service_CsvImport::decimal($entry['levy'], $entry['line'], 'levy'));
				if($levy === null) continue;
				if(str_starts_with($levy, '-') && (float)$levy != 0) { $validation->add($row, 'levy', 'levy_negative'); continue; }
			}
			$entry['levy'] = $entry['levy'] === '' || (float)$levy == 0 ? null : self::amount($levy);
			$entries[] = $entry;
		}
		$validation->finish();
		$identity = new Items_Service_ItemIdentity($this->db, $this->clientId);
		['results' => $matches, 'items' => $items, 'hinted' => $hinted, 'keys' => $keys] = $identity->resolve($entries, (int)$header['manufacturerid'], $lock);
		$previous = $this->current(array_keys($items), $lock !== '');
		$versions = $this->versions(array_keys($items), $header, $sha256, $lock);
		$prices = []; $groups = []; $conflicts = []; $ambiguous = []; $missing = []; $open = [];
		$summary = ['rows' => count($entries) + $empty, 'new' => 0, 'changed' => 0, 'unchanged' => 0, 'missing' => 0, 'ambiguous' => 0, 'conflicts' => 0, 'empty' => $empty, 'deviations' => 0, 'zero' => 0, 'currency' => 0,
			'levies' => 0, 'levychanges' => 0, 'duplicates' => 0, 'trimmed' => 0, 'spelled' => 0];
		$numbers = [];
		foreach($entries as $index => $entry) {
			$identifier = $entry['sku'] !== '' ? $entry['sku'] : $entry['manufacturersku'];
			$match = $matches[$index];
			// A row in another currency than the list is never taken in the list's currency.
			$reason = $entry['currency'] !== '' && mb_strtoupper($entry['currency']) !== $header['currency'] ? 'listcurrency' : ($match['reason'] ?? null);
			if($reason !== null) { $summary['conflicts']++; $open[] = $entry + ['reason' => $reason]; if(count($conflicts) < self::SHOWN) $conflicts[] = ['line' => $entry['line'], 'identifier' => $identifier, 'reason' => $reason]; continue; }
			if($match['state'] === 'new') {
				$summary['missing']++;
				// A number that differs only by its last part, or another item's supplier number, is named as a hint, never taken.
				$hint = isset($match['similar']) ? ['similar' => $hinted[$match['similar']]] : (isset($match['supplier']) ? ['supplier' => $hinted[$match['supplier']]] : []);
				$open[] = $entry + ['reason' => 'missing'] + array_map(static fn(array $item): string => (string)$item['sku'], $hint);
				if(count($missing) < self::SHOWN) $missing[] = ['line' => $entry['line'], 'identifier' => $identifier] + $hint;
				if($entry['manufacturersku'] !== '') $numbers[] = $entry['manufacturersku'];
				continue;
			}
			// Several items of the tenant fit: none is chosen; their item numbers help to clear the row.
			if($match['state'] === 'ambiguous') {
				$summary['ambiguous']++;
				$candidates = array_map(static fn($id) => ['id' => $id, 'sku' => (string)$items[$id]['sku']], $match['items']);
				$open[] = $entry + ['reason' => 'ambiguous', 'items' => array_column($candidates, 'sku')];
				if(count($ambiguous) < self::SHOWN) $ambiguous[] = ['line' => $entry['line'], 'identifier' => $identifier, 'items' => $candidates];
				continue;
			}
			// The number written otherwise than the item's (P-E): named beside the price, as the file and the item write it.
			$groups[$match['itemid']][] = $entry + ['identifier' => $identifier, 'spelled' => isset($match['via']) ? [$entry['manufacturersku'], $match['from']] : null];
		}
		// Rows without an item whose number belongs to items of other manufacturers: the chosen manufacturer is to be checked.
		$elsewhere = $numbers ? $identity->elsewhere($numbers, (int)$header['manufacturerid']) : [];
		// The rows of one item: rows with the same prices count once with a hint (their other columns are not taken); rows with
		// other prices are all held back, none is chosen, and the rest of the list stays importable.
		foreach($groups as $id => $group) {
			$entry = $group[0];
			if(count(array_unique(array_map(static fn($row) => $row['amount'].'|'.$row['levy'], $group))) > 1) {
				foreach($group as $row) {
					$summary['conflicts']++;
					$lines = array_values(array_diff(array_column($group, 'line'), [$row['line']]));
					$open[] = $row + ['reason' => 'duplicate_identity', 'lines' => $lines];
					if(count($conflicts) < self::SHOWN) $conflicts[] = ['line' => $row['line'], 'identifier' => $row['identifier'], 'reason' => 'duplicate_identity', 'lines' => $lines];
				}
				continue;
			}
			// Another list of the same version (another file) with another price for the item: neither is chosen, the row waits
			// until one of the lists is withdrawn or the new one gets its own version.
			$other = array_values(array_filter($versions[$id] ?? [], static fn($price) => $price['currency'] !== $header['currency'] || $price['levy'] !== $entry['levy']
				|| round($price['amount'] / $price['priceunit'], 8) !== round($entry['amount'] / $header['priceunit'], 8)));
			if($other) {
				$lists = array_values(array_unique(array_column($other, 'list')));
				foreach($group as $row) {
					$summary['conflicts']++;
					$open[] = $row + ['reason' => 'version_price', 'lists' => $lists];
					if(count($conflicts) < self::SHOWN) $conflicts[] = ['line' => $row['line'], 'identifier' => $row['identifier'], 'reason' => 'version_price', 'lists' => $lists];
				}
				continue;
			}
			$item = $items[$id];
			$old = $previous[$id] ?? null;
			$state = !$old ? 'new' : ($old['amount'] === $entry['amount'] && $old['currency'] === $header['currency'] && (int)$old['priceunit'] === $header['priceunit'] ? 'unchanged' : 'changed');
			$deviation = $old && $old['currency'] === $header['currency'] && (float)$old['amount'] > 0 && abs($entry['amount'] / $header['priceunit'] - $old['amount'] / $old['priceunit']) > self::DEVIATION * $old['amount'] / $old['priceunit'];
			$price = ['line' => $entry['line'], 'itemid' => $id, 'sku' => $item['sku'], 'title' => $item['title'], 'amount' => $entry['amount'], 'levy' => $entry['levy'], 'state' => $state, 'previous' => $old,
				'deviation' => $deviation, 'zero' => (float)$entry['amount'] == 0, 'currency' => (string)$item['currency'] !== '' && $item['currency'] !== $header['currency'],
				'levychange' => $old && $old['levy'] !== $entry['levy'], 'duplicates' => array_column(array_slice($group, 1), 'line'), 'trimmed' => in_array(true, array_column($group, 'trimmed'), true),
				'spelled' => $entry['spelled']];
			$summary[$state]++;
			$summary['duplicates'] += count($group) - 1;
			if($price['trimmed']) $summary['trimmed']++;
			if($entry['levy'] !== null) $summary['levies']++;
			if($price['levychange']) $summary['levychanges']++;
			if($price['spelled']) $summary['spelled']++;
			foreach(['deviation' => 'deviations', 'zero' => 'zero', 'currency' => 'currency'] as $flag => $key) if($price[$flag]) $summary[$key]++;
			$prices[] = $price;
		}
		usort($conflicts, static fn($a, $b) => $a['line'] <=> $b['line']);
		// Every row the list leaves open, unbounded and in the order of the list, with its price as written and its title; not
		// part of the fingerprint, which the counts and the matched items already bind.
		usort($open, static fn($a, $b) => $a['line'] <=> $b['line']);
		$open = array_map(static fn(array $row): array => array_intersect_key($row, array_flip(['line', 'sku', 'manufacturersku', 'gtin', 'listprice', 'currency', 'reason', 'items', 'lines', 'lists', 'similar', 'supplier']))
			+ ['title' => $titles[$row['line']]], $open);
		$validation->finish();
		// Items of the manufacturer the list does not name are only counted: their status stays as it is.
		$named = count(array_filter($prices, static fn($price) => (int)$items[$price['itemid']]['manufacturerid'] === (int)$header['manufacturerid']));
		$summary['unlisted'] = !empty($context['partial']) ? null : max(0, (int)$this->db->fetchOne('SELECT COUNT(*) FROM item WHERE clientid = ? AND manufacturerid = ? AND deleted = 0', [$this->clientId, $header['manufacturerid']]) - $named);
		// Most rows name no item of the manufacturer: perhaps the list was given the wrong one.
		$summary['check'] = $summary['missing'] > 0 && 2 * $summary['missing'] > count($entries);
		$summary['known'] = (bool)$this->db->fetchOne("SELECT id FROM pricelist WHERE clientid = ? AND sha256 = ? AND state = 'active' AND deleted = 0 LIMIT 1", [$this->clientId, $sha256]);
		ksort($previous);
		ksort($versions);
		$fingerprint = hash('sha256', json_encode([$sha256, $header, $prices, $conflicts, $ambiguous, $summary, $items, $previous, $versions, ...$keys, ...($context ? [$context] : [])], JSON_THROW_ON_ERROR));
		$shown = array_slice(array_values(array_filter($prices, static fn($price) => $price['state'] !== 'unchanged' || $price['zero'] || $price['currency'] || $price['levychange'] || $price['duplicates'] || $price['trimmed'] || $price['spelled'])), 0, self::SHOWN);
		return ['summary' => $summary, 'prices' => $prices, 'shown' => $shown, 'conflicts' => $conflicts, 'ambiguous' => $ambiguous, 'missing' => $missing, 'open' => $open, 'elsewhere' => $elsewhere, 'fingerprint' => $fingerprint];
	}

	// The list prices of the given items in other active lists of the same version as $header (same manufacturer, version
	// or none, and price date) from another file, such as the spreadsheet and the PDF of one list (itemid => [amount,
	// currency, priceunit, levy, list]); a price per 10 of the other list compares per piece.
	private function versions(array $ids, array $header, string $sha256, string $lock): array
	{
		$versions = [];
		foreach(array_chunk(array_map('intval', $ids), self::CHUNK) as $chunk) {
			$rows = $this->db->fetchAll("SELECT p.itemid, p.amount, p.currency, p.priceunit, f.amount AS levy, l.title, l.version FROM itemprice p JOIN pricelist l ON l.clientid = p.clientid AND l.id = p.pricelistid"
				." LEFT JOIN itemprice f ON f.clientid = p.clientid AND f.pricelistid = p.pricelistid AND f.itemid = p.itemid AND f.type = '".self::LEVY."' AND f.deleted = 0"
				." WHERE p.clientid = ? AND p.type = '".self::TYPE."' AND p.deleted = 0 AND l.state = 'active' AND l.deleted = 0 AND l.manufacturerid = ?"
				.' AND l.version <=> ? AND l.pricedate = ? AND l.sha256 <> ? AND p.itemid IN ('.implode(', ', $chunk).') ORDER BY p.itemid, l.id'.$lock, [$this->clientId, (int)$header['manufacturerid'], $header['version'], $header['pricedate'], $sha256]);
			foreach($rows as $row) $versions[(int)$row['itemid']][] = ['amount' => self::amount($row['amount']), 'currency' => $row['currency'], 'priceunit' => (int)$row['priceunit'], 'levy' => $row['levy'] === null || (float)$row['levy'] == 0 ? null : self::amount($row['levy']),
				'list' => $row['title'].($row['version'] === null ? '' : ' '.$row['version'])];
		}
		return $versions;
	}

	// The latest list price of each item from an active list (or without a list), whatever its date.
	// The current list prices of the given items (itemid => price): per item the latest price of an active list of the
	// tenant, with the recycling fee of that list (levy, null without one). An item without one has no list price, never 0.
	// Every reader of list prices asks here; a withdrawn list brings back the previous list's price. $lock reads for update
	// inside the import transaction.
	public function current(array $ids, bool $lock = false): array
	{
		$this->require('view');
		$current = [];
		foreach(array_chunk(array_values(array_unique(array_map('intval', $ids))), self::CHUNK) as $chunk) {
			$rows = $this->db->fetchAll($this->db->quoteInto("SELECT p.itemid, p.amount, p.currency, p.priceunit, p.validfrom, p.pricelistid, f.amount AS levy FROM itemprice p JOIN pricelist l ON l.clientid = p.clientid AND l.id = p.pricelistid"
				." LEFT JOIN itemprice f ON f.clientid = p.clientid AND f.pricelistid = p.pricelistid AND f.itemid = p.itemid AND f.type = '".self::LEVY."' AND f.deleted = 0"
				." WHERE p.clientid = ".$this->clientId." AND p.type = '".self::TYPE."' AND p.deleted = 0 AND l.state = 'active' AND l.deleted = 0 AND p.itemid IN (?) ORDER BY p.itemid, p.validfrom DESC, p.id DESC", $chunk).($lock ? ' FOR UPDATE' : ''));
			foreach($rows as $row) $current[(int)$row['itemid']] ??= ['amount' => $row['amount'], 'currency' => $row['currency'], 'priceunit' => (int)$row['priceunit'], 'validfrom' => $row['validfrom'], 'pricelistid' => (int)$row['pricelistid'], 'levy' => $row['levy']];
		}
		return $current;
	}

	// The list prices of one item, latest first, with their list and its recycling fee; the first price of an active list is the current one
	// (the same order as current()), prices of withdrawn lists are history.
	public function history(int $itemId, int $limit = 20): array
	{
		$this->require('view');
		$rows = $this->db->fetchAll("SELECT p.amount, p.currency, p.priceunit, p.validfrom, f.amount AS levy, l.id AS pricelistid, l.title, l.version, l.state, m.name AS manufacturer FROM itemprice p"
			." JOIN pricelist l ON l.clientid = p.clientid AND l.id = p.pricelistid AND l.deleted = 0 LEFT JOIN manufacturer m ON m.clientid = l.clientid AND m.id = l.manufacturerid"
			." LEFT JOIN itemprice f ON f.clientid = p.clientid AND f.pricelistid = p.pricelistid AND f.itemid = p.itemid AND f.type = '".self::LEVY."' AND f.deleted = 0"
			." WHERE p.clientid = ? AND p.itemid = ? AND p.type = '".self::TYPE."' AND p.deleted = 0 ORDER BY p.validfrom DESC, p.id DESC LIMIT ".max(1, $limit), [$this->clientId, $itemId]);
		$current = false;
		foreach($rows as &$row) {
			$row['current'] = !$current && $row['state'] === 'active';
			$current = $current || $row['current'];
		}
		return $rows;
	}

	// A checked decimal with four places, as stored (12.5 and 12.500000 become 12.5000): beyond four places it has only
	// zeros, so an unchanged price compares equal to the stored one.
	private static function amount(string $value): string
	{
		[$integer, $fraction] = explode('.', ltrim($value, '+-').'.');
		return (ltrim($integer, '0') ?: '0').'.'.substr(str_pad($fraction, 4, '0'), 0, 4);
	}

	private static function text($value): ?string
	{
		if(!is_string($value) || !mb_check_encoding($value, 'UTF-8') || preg_match('/[\x00-\x1f\x7f]/', $value)) return null;
		$value = trim($value);
		return mb_strlen($value) > self::LENGTH ? null : $value;
	}

	private function require(string $permission): void
	{
		if(!self::allowed($permission)) throw new DomainException('MESSAGES_ACCESS_DENIED');
	}
}
