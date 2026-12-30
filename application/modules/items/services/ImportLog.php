<?php

/**
 * The log of the product import (PD-04 D4-9 B): one entry per confirmed import that changed something, with when and by
 * whom, the SHA-256 and format of the uploaded file, its areas, the list modes and the counters of the preview, and the
 * items the file names. It holds no values, no file name and no messages. Entries are only added, inside the import's
 * transaction, so that a failed import leaves none; the tenant is the owner of the items, the account comes from the
 * session. Shown on the import page of the same tenant only. Each area taken over from a manufacturer document (format
 * source, Items_Service_SourceTakeoverPage) adds its own entry with the items it wrote; the item list shows exactly those
 * items by the filter importlog (Items_Model_Entity_Item::filterImportLog).
 */
final class Items_Service_ImportLog
{
	// Counters of the preview that mean a write; an import with none of them changes nothing and leaves no entry.
	const CHANGES = ['newItems', 'changedItems', 'changedAttributes', 'movedAttributes', 'removedAttributes', 'removedOptions', 'removedImages', 'removedDownloads', 'emptiedAttributes', 'emptiedOptions',
		'createdRelations', 'changedRelations', 'removedRelations', 'createdDocuments', 'changedDocuments', 'removedDocuments', 'publishedDocuments',
		'createdSuppliers', 'changedSuppliers', 'removedSuppliers', 'createdTerms', 'changedTerms', 'removedTerms', 'changedTexts', 'newModelNames'];
	// The counters of an area taken over from a manufacturer document: the number its result names.
	const SOURCE = ['sourceValues', 'sourceFields', 'sourcePrices', 'sourceParts'];
	const RECENT = 10;
	// The entries one link of the item list names at most: the areas of one take-over.
	const LINKED = 4;
	// The formats of an accepted upload ('' for a workbook read without one, source for a manufacturer document); the log
	// holds only these keys, never anything from the file or its name.
	const FORMATS = ['csv', 'zip', 'xlsx', 'xls', '', 'source'];
	private const CHUNK = 1000;

	public function __construct(private Zend_Db_Adapter_Abstract $db, private int $clientId)
	{
	}

	/** Whether the counters of a preview mean that its import writes anything. */
	public static function changed(array $summary): bool
	{
		foreach(self::CHANGES as $key) if(($summary[$key] ?? 0) > 0) return true;
		// New attributes and options of existing items count only as lists or entries that are not unchanged.
		return ($summary['attributeLists'] ?? 0) > ($summary['unchangedAttributeLists'] ?? 0) || ($summary['options'] ?? 0) > ($summary['unchangedOptions'] ?? 0);
	}

	/**
	 * Adds the entry of a confirmed import inside its transaction: $source is the SHA-256 and format of the upload, $mapping
	 * the sheets of the areas, $modes the list modes, $summary the counters of the preview and $items the ids of the items
	 * the file names (created ones included).
	 */
	public function write(array $source, array $mapping, array $modes, array $summary, array $items): int
	{
		Items_Service_CsvImport::requireTransaction($this->db);
		if(!preg_match('/^[0-9a-f]{64}$/D', (string)$source['sha256']) || !in_array($source['format'], self::FORMATS, true)) throw new InvalidArgumentException('Invalid import log source');
		$user = Zend_Registry::get('User');
		$this->db->insert('productimportlog', ['clientid' => $this->clientId, 'created' => date('Y-m-d H:i:s'), 'createdby' => (int)$user['id'],
			'sha256' => $source['sha256'], 'format' => $source['format'], 'areas' => implode(',', array_keys(array_filter($mapping, static fn($sheet) => $sheet !== ''))),
			'modes' => json_encode($modes, JSON_THROW_ON_ERROR), 'counts' => json_encode(array_filter($summary, 'is_int'), JSON_THROW_ON_ERROR)]);
		$log = (int)$this->db->lastInsertId();
		$items = array_values(array_unique(array_filter(array_map('intval', $items), static fn(int $id) => $id > 0)));
		sort($items);
		foreach(array_chunk($items, self::CHUNK) as $chunk) {
			$this->db->query('INSERT INTO productimportitem (clientid, logid, itemid) VALUES '.implode(',', array_fill(0, count($chunk), '(?, ?, ?)')),
				array_merge(...array_map(fn(int $item) => [$this->clientId, $log, $item], $chunk)));
		}
		return $log;
	}

	/**
	 * Adds the entry of one area taken over from a manufacturer document inside its transaction: the file's SHA-256, the
	 * area, the counter of its result and the items it wrote. Returns the entry's id, or null when it wrote no item.
	 */
	public function source(string $sha256, string $area, string $counter, int $count, array $items): ?int
	{
		if(!$items) return null;
		return $this->write(['sha256' => $sha256, 'format' => 'source'], [$area => $area], [], [$counter => $count], $items);
	}

	/**
	 * The entries of the tenant named by a link of the item list: 'a,b,…' of at most LINKED positive ids, in their order;
	 * anything else, or an id not of this tenant, names none. Returns [id => created].
	 */
	public function linked($value): array
	{
		if(!is_string($value) || !preg_match('/^[1-9]\d{0,9}(,[1-9]\d{0,9}){0,' . (self::LINKED - 1) . '}$/D', $value)) return [];
		$ids = array_values(array_unique(array_map('intval', explode(',', $value))));
		$ids = array_filter($ids, static fn(int $id): bool => $id <= 2147483647);
		if(!$ids) return [];
		return $this->db->fetchPairs('SELECT id, created FROM productimportlog WHERE clientid = ? AND ' . $this->db->quoteInto('id IN (?)', $ids) . ' ORDER BY id', [$this->clientId]);
	}

	/**
	 * The latest entries of the tenant, newest first: time, account name, format, areas, counters and the number of items.
	 * Names are resolved only for accounts of the viewer's own client: items shared by a parent do not share its accounts.
	 * @return array<int, array{created: string, name: ?string, format: string, areas: string[], counts: array<string, int>, items: int}>
	 */
	public function recent(int $viewerClient, int $limit = self::RECENT): array
	{
		$rows = $this->db->fetchAll('SELECT l.id, l.created, l.format, l.areas, l.counts, u.name, (SELECT COUNT(*) FROM productimportitem i WHERE i.clientid = l.clientid AND i.logid = l.id) AS items'
			.' FROM productimportlog l LEFT JOIN user u ON u.id = l.createdby AND u.clientid = ? WHERE l.clientid = ? ORDER BY l.id DESC LIMIT '.max(1, min($limit, 100)), [$viewerClient, $this->clientId]);
		return array_map(static fn(array $row) => ['created' => $row['created'], 'name' => $row['name'], 'format' => $row['format'], 'areas' => $row['areas'] === '' ? [] : explode(',', $row['areas']),
			'counts' => (array)json_decode($row['counts'], true), 'items' => (int)$row['items']], $rows);
	}
}
