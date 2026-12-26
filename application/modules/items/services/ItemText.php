<?php

// Translated website texts of an item (`itemtext`), one row per item, language and website (0 = every website of the
// language). A website shows each field from its own row, else from the row of its language, else from the item itself
// (the name by C7: shoptitle, else title). Only texts are translated; numbers, prices and data stay once in the item.
// An empty field means "not translated"; a row without any text is deleted. Rows stay with a soft-deleted item.
class Items_Service_ItemText
{
	public const FIELDS = ['shoptitle', 'shopdescriptionshort', 'shopdescription', 'metatitle', 'metadescription'];
	public const HTML = ['shopdescriptionshort', 'shopdescription'];
	// The same field schema as the shop descriptions of the item form, applied on saving and again on output.
	public const HTML_FORMAT = ['allowTags' => ['a', 'p', 'span', 'br', 'strong', 'em', 'ul', 'ol', 'li', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6'],
		'allowAttribs' => ['style', 'title', 'href', 'id', 'class']];
	public const LABELS = ['shoptitle' => 'ITEMS_SHOP_TITLE', 'shopdescriptionshort' => 'ITEMS_SHOP_DESCRIPTION_SHORT', 'shopdescription' => 'ITEMS_SHOP_DESCRIPTION',
		'metatitle' => 'ITEMS_META_TITLE', 'metadescription' => 'ITEMS_META_DESCRIPTION'];
	private const LENGTH = ['shoptitle' => 255, 'metatitle' => 255, 'metadescription' => 255, 'shopdescriptionshort' => 65535, 'shopdescription' => 65535];
	private const LANGUAGE = '/^[a-z]{2,3}(_[A-Z]{2})?$/';
	// Items read together by forItems(), one query each.
	private const CHUNK = 1000;

	private Zend_Db_Adapter_Abstract $db;
	private int $clientId;
	private ?array $languages = null;

	// Website readers pass the website's tenant; the item form uses the tenant of the signed-in user.
	public function __construct(?int $clientId = null, ?Zend_Db_Adapter_Abstract $db = null)
	{
		$this->db = $db ?? Zend_Db_Table::getDefaultAdapter();
		$this->clientId = $clientId ?? (int)(new Items_Model_DbTable_Item())->getClientId();
	}

	// `en-US` and `en_US` are the same code; other spellings are compared exactly (`de_AT` is not `de_DE`).
	public static function locale(string $code): string
	{
		return str_replace('-', '_', trim($code));
	}

	// The name of a language code in the given display locale, e.g. "Englisch" for en_US; the code if none is known.
	public static function languageName(string $code, string $locale): string
	{
		try { $name = Zend_Locale::getTranslation($code, 'language', $locale) ?: Zend_Locale::getTranslation((string)strtok($code, '_'), 'language', $locale); }
		catch (Throwable $e) { $name = ''; }
		return $name ?: $code;
	}

	// The given public items with the texts of the website's language overlaid, one query for all of them. Pass only items
	// read through the public item rule; the language is the website's, never one from the request.
	public function overlay(array $items, string $language, int $shopId): array
	{
		$language = self::locale($language);
		$ids = array_values(array_unique(array_filter(array_map(static fn($item): int => (int)($item['id'] ?? 0), $items))));
		if (!$ids || !preg_match(self::LANGUAGE, $language)) return $items;
		$rows = $this->db->fetchAll($this->db->select()->from(['t' => 'itemtext'], ['itemid', 'shopid', ...self::FIELDS])
			->joinLeft(['s' => 'shop'], 's.id = t.shopid AND s.clientid = t.clientid AND s.deleted = 0', [])
			->where('t.clientid = ?', $this->clientId)->where('t.language = ?', $language)->where('t.itemid IN (?)', $ids)
			->where('t.shopid = 0 OR (t.shopid = ? AND s.id IS NOT NULL)', $shopId)
			->order('t.shopid ASC'));
		$texts = [];
		// Ordered by website: a website's own value replaces the one of its language.
		foreach ($rows as $row) {
			foreach (self::FIELDS as $field) {
				if (trim((string)$row[$field]) !== '') $texts[(int)$row['itemid']][$field] = (string)$row[$field];
			}
		}
		foreach ($items as $key => $item) {
			$own = $texts[(int)($item['id'] ?? 0)] ?? [];
			foreach ($own as $field => $value) $items[$key][$field] = in_array($field, self::HTML, true) ? DEEC_HtmlSanitizer::sanitize($value, self::HTML_FORMAT) : $value;
		}
		return $items;
	}

	// The languages of the tenant's websites that differ from its master language, with the websites of each, for the
	// item form: [code => [shopid => title]]. Empty when every website speaks the master language.
	public function languages(): array
	{
		if ($this->languages !== null) return $this->languages;
		$master = $this->master();
		$languages = [];
		foreach ($this->db->fetchAll($this->db->select()->from('shop', ['id', 'title', 'url', 'language'])->where('clientid = ?', $this->clientId)
			->where('deleted = 0')->order(['language', 'id'])) as $shop) {
			$code = self::locale((string)$shop['language']);
			if ($code === $master || strlen($code) > 16 || !preg_match(self::LANGUAGE, $code)) continue;
			$languages[$code][(int)$shop['id']] = trim((string)($shop['title'] ?: $shop['url'])) ?: '#' . (int)$shop['id'];
		}
		ksort($languages);
		return $this->languages = $languages;
	}

	// The item's translations as [language][shopid] => fields, for the item form.
	public function forItem(int $itemId): array
	{
		$texts = [];
		foreach ($this->db->fetchAll($this->db->select()->from('itemtext', ['id', 'language', 'shopid', ...self::FIELDS])->where('clientid = ?', $this->clientId)
			->where('itemid = ?', $itemId)->order(['language', 'shopid'])) as $row) {
			$texts[$row['language']][(int)$row['shopid']] = $row;
		}
		return $texts;
	}

	// The translated texts of the tenant's items for the export: [itemid => [language => [field => text or
	// null]]], only the rows for every website of a language (shopid 0), one query per CHUNK items.
	public function forItems(array $itemIds): array
	{
		$texts = [];
		$itemIds = array_values(array_unique(array_filter(array_map('intval', $itemIds), static fn(int $id): bool => $id > 0)));
		foreach (array_chunk($itemIds, self::CHUNK) as $chunk) {
			foreach ($this->db->fetchAll($this->db->select()->from('itemtext', ['itemid', 'language', ...self::FIELDS])->where('clientid = ?', $this->clientId)
				->where('shopid = 0')->where('itemid IN (?)', $chunk)->order(['itemid', 'language'])) as $row) {
				$texts[(int)$row['itemid']][$row['language']] = array_intersect_key($row, array_flip(self::FIELDS));
			}
		}
		return $texts;
	}

	// The given fields of one language (and website) as save() stores them: trimmed, HTML sanitized, empty as null. Throws
	// with the reason when the language, website or a value is not accepted; writes nothing, so an import preview can use
	// it as the same check.
	public function validate(string $language, int $shopId, array $values): array
	{
		$language = self::locale($language);
		$languages = $this->languages();
		if (strlen($language) > 16 || !isset($languages[$language])) throw new DomainException('ITEMS_TEXT_LANGUAGE_INVALID');
		if ($shopId < 0 || $shopId > 0 && !isset($languages[$language][$shopId])) throw new DomainException('ITEMS_TEXT_SHOP_INVALID');
		$values = array_intersect_key($values, array_flip(self::FIELDS));
		foreach ($values as $field => $value) {
			if (!is_string($value)) throw new DomainException('ITEMS_TEXT_INVALID');
			$value = trim($value);
			if ($value !== '' && in_array($field, self::HTML, true)) $value = trim(DEEC_HtmlSanitizer::sanitize($value, self::HTML_FORMAT));
			if (mb_strlen($value) > self::LENGTH[$field] || strlen($value) > 65535) throw new Items_Service_ImportValueError('ITEMS_TEXT_TOO_LONG', 'too_long', $field, ['max' => self::LENGTH[$field]]);
			$values[$field] = $value === '' ? null : $value;
		}
		return $values;
	}

	// Stores the texts of one language (and website, 0 = all of the language) for an item of the tenant; only the given
	// fields change, an empty one is cleared. A row left without text is deleted. Returns true if anything changed. Inside
	// an open transaction (product import) it joins it and takes no lock of its own beyond the item and text rows.
	public function save(int $itemId, string $language, int $shopId, array $values, int $userId): bool
	{
		$language = self::locale($language);
		$values = $this->validate($language, $shopId, $values);
		$own = !$this->db->getConnection()->inTransaction();
		if ($own) $this->db->beginTransaction();
		try {
			if (!$this->db->fetchOne($this->db->select()->from('item', ['id'])->where('id = ?', $itemId)->where('clientid = ?', $this->clientId)->where('deleted = 0')->forUpdate())) {
				throw new DomainException('ITEMS_TEXT_ITEM_MISSING');
			}
			$row = $this->db->fetchRow($this->db->select()->from('itemtext', ['id', ...self::FIELDS])->where('clientid = ?', $this->clientId)->where('itemid = ?', $itemId)
				->where('language = ?', $language)->where('shopid = ?', $shopId)->forUpdate()) ?: null;
			$next = array_merge($row ? array_intersect_key($row, array_flip(self::FIELDS)) : array_fill_keys(self::FIELDS, null), $values);
			$changed = $row ? array_diff_assoc(array_map('strval', $next), array_map('strval', array_intersect_key($row, $next))) !== [] : array_filter($next, static fn($value) => $value !== null) !== [];
			if ($changed) {
				$now = date('Y-m-d H:i:s');
				if (array_filter($next, static fn($value) => $value !== null) === []) {
					$this->db->delete('itemtext', ['id = ?' => (int)$row['id'], 'clientid = ?' => $this->clientId, 'itemid = ?' => $itemId]);
				} elseif ($row) {
					$this->db->update('itemtext', $next + ['modified' => $now, 'modifiedby' => $userId], ['id = ?' => (int)$row['id'], 'clientid = ?' => $this->clientId]);
				} else {
					$this->db->insert('itemtext', $next + ['clientid' => $this->clientId, 'itemid' => $itemId, 'language' => $language, 'shopid' => $shopId,
						'created' => $now, 'createdby' => $userId, 'modified' => null, 'modifiedby' => 0]);
				}
			}
			if ($own) $this->db->commit();
			return $changed;
		} catch (Throwable $e) {
			if ($own) $this->db->rollBack();
			throw $e;
		}
	}

	// The tenant's first language by order; null when none is set, so every website language counts as foreign.
	public function master(): ?string
	{
		$code = $this->db->fetchOne($this->db->select()->from('language', ['code'])->where('clientid = ?', $this->clientId)->where('deleted = 0')
			->order(['ordering ASC', 'id ASC'])->limit(1));
		return $code === false ? null : self::locale((string)$code);
	}
}
