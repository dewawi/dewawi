<?php

class Shops_Model_DbTable_Category extends DEEC_Model_DbTable_SiteEntity
{
	protected $_name = 'category';
	protected ?string $publicField = 'activated';

	public function getCategory(int $id, string $lock = ''): ?array
	{
		return $this->getAdapter()->fetchRow($this->getCategorySelect()->where('id = ?', $id)->limit(1)->assemble().$lock) ?: null;
	}

	// The IDs among the given ones that getCategory() reads.
	public function getCategoryIds(array $ids): array
	{
		if (!$ids) return [];
		return array_map('intval', $this->getAdapter()->fetchCol($this->getCategorySelect()->from($this->_name, ['id'])->where('id IN (?)', $ids)));
	}

	public function getCategories(?int $parentid = null): array
	{
		$select = $this->getCategorySelect();

		if ($parentid !== null) {
			$select->where('parentid = ?', $parentid);
		}

		$rows = $this->fetchAll(
			$select->order('ordering ASC')
		)->toArray();

		$categories = [];

		foreach ($rows as $category) {
			$categories[$category['id']] = [
				'id' => $category['id'],
				'type' => $category['type'],
				'title' => $category['title'],
				'subtitle' => $category['subtitle'],
				'keyword' => $category['keyword'],
				'image' => $category['image'],
				'header' => $category['header'],
				'description' => $category['description'],
				'minidescription' => $category['minidescription'],
				'shortdescription' => $category['shortdescription'],
				'footer' => $category['footer'],
				'metatitle' => $category['metatitle'],
				'metadescription' => $category['metadescription'],
				'parentid' => $category['parentid'],
				'ordering' => $category['ordering'],
				'activated' => $category['activated'],
				'shopid' => $category['shopid'],
				'listed' => false,
			];
		}

		// The automatic category menu and the category tiles list a category only when it leads somewhere: it holds public
		// items or own content, or a listed subcategory. Its page, its URL and menu items that link it stay as they are.
		$withItems = array_fill_keys((new Shops_Model_DbTable_Item())->getCategoryIds(), true);
		foreach ($categories as $id => $category) {
			if (!isset($withItems[$id]) && !self::hasContent($category)) continue;
			for ($listed = $id, $seen = []; isset($categories[$listed]) && !isset($seen[$listed]); $listed = (int)$categories[$listed]['parentid']) {
				$categories[$listed]['listed'] = true;
				$seen[$listed] = true;
			}
		}

		foreach ($rows as $category) {
			if ($category['parentid'] && isset($categories[$category['parentid']])) {
				$categories[$category['parentid']]['childs'][] = $category['id'];
			}
		}

		return $categories;
	}

	// Own content of the category page: text or a picture or video in its header, descriptions or footer.
	private static function hasContent(array $category): bool
	{
		foreach (['header', 'shortdescription', 'description', 'footer'] as $field) {
			$html = DEEC_Filter::removeEmptyHeadings((string)$category[$field]);
			if (preg_match('/<(?:img|picture|video|iframe)\b/i', $html)) return true;
			if (preg_replace('/[\s\x{00A0}]+/u', '', html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8')) !== '') return true;
		}
		return false;
	}

	protected function getCategorySelect(): Zend_Db_Table_Select
	{
		return $this->getPublicSelect()
			->where('type = ?', 'shop');
	}
}
