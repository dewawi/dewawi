<?php

// Suggestions for link fields of a website: its public addresses (start page, pages, categories, products, tags, forms and
// fixed routes) as a <datalist>, so editors choose a target instead of typing its path. The field keeps a plain address:
// external links stay possible, and stored paths survive later slug changes through the automatic redirects.
class Zend_View_Helper_SiteLinkTargets extends Zend_View_Helper_Abstract
{
	public const LIST_ID = 'site-link-targets';
	private const ITEM_LIMIT = 1500;

	public function SiteLinkTargets(int $shopId): string
	{
		$shop = $shopId > 0 ? (new Admin_Model_DbTable_Shop())->getById($shopId) : null;
		if (!$shop) return '';

		$db = Zend_Db_Table::getDefaultAdapter();
		$client = (int)$shop['clientid'];
		$titles = static fn(string $sql, array $ids): array => $ids ? $db->fetchAssoc($sql . ' AND ' . $db->quoteInto('id IN (?)', $ids), [$client, $shopId]) : [];
		$slugs = (new Admin_Model_DbTable_Slug())->getPublicPathsByShop($shopId);
		$ids = [];
		foreach ($slugs as $slug) $ids[(string)$slug['controller']][] = (int)$slug['entityid'];

		$rows = [
			'page' => $titles('SELECT id, title, activated AS published FROM page WHERE clientid = ? AND shopid = ? AND deleted = 0', $ids['page'] ?? []),
			'category' => $titles("SELECT id, title, activated AS published FROM category WHERE clientid = ? AND shopid = ? AND type = 'shop' AND deleted = 0", $ids['category'] ?? []),
			'item' => $titles('SELECT id, title, sku, shopenabled AS published FROM item WHERE clientid = ? AND shopid = ? AND deleted = 0', array_slice($ids['item'] ?? [], 0, self::ITEM_LIMIT)),
			'tag' => $titles('SELECT id, title, 1 AS published FROM tag WHERE clientid = ? AND shopid = ? AND deleted = 0', $ids['tag'] ?? []),
			'inquiry' => $titles('SELECT id, title, 1 AS published FROM shopinquiryform WHERE clientid = ? AND shopid = ? AND deleted = 0', $ids['inquiry'] ?? []),
		];
		$types = ['page' => 'ADMIN_LINK_TARGET_PAGE', 'category' => 'ADMIN_LINK_TARGET_CATEGORY', 'item' => 'ADMIN_LINK_TARGET_ITEM', 'tag' => 'ADMIN_LINK_TARGET_TAG', 'inquiry' => 'ADMIN_LINK_TARGET_FORM'];

		// Block links are written out as stored, so a website below a base path needs it in front of its own paths.
		$base = rtrim((string)parse_url((string)$shop['url'], PHP_URL_PATH), '/');
		$options = [$base . '/' => $this->view->translate('ADMIN_LINK_TARGET_HOME'), $base . '/search' => $this->view->translate('ADMIN_LINK_TARGET_SEARCH')];
		if (!empty($shop['checkoutenabled'])) $options[$base . '/cart'] = $this->view->translate('ADMIN_LINK_TARGET_CART');
		foreach ($slugs as $slug) {
			$row = $rows[(string)$slug['controller']][(int)$slug['entityid']] ?? null;
			if (!$row) continue;
			$label = $this->view->translate($types[(string)$slug['controller']]) . ': ' . trim((string)$row['title']);
			if (trim((string)($row['sku'] ?? '')) !== '') $label .= ' (' . trim((string)$row['sku']) . ')';
			if (empty($row['published'])) $label .= ' – ' . $this->view->translate('ADMIN_LINK_TARGET_UNPUBLISHED');
			$options[$base . '/' . ltrim((string)$slug['path'], '/')] = $label;
		}

		$html = '<datalist id="' . self::LIST_ID . '">';
		foreach ($options as $path => $label) $html .= '<option value="' . $this->view->escape($path) . '" label="' . $this->view->escape($label) . '">' . $this->view->escape($label) . '</option>';
		return $html . '</datalist>';
	}
}
