<?php

class Shops_CategoryController extends Shops_Controller_Action
{
	public function indexAction()
	{
		$this->initSiteLayout();

		$shop = $this->_site;
		$id = (int)$this->_getParam('id', 0);
		$categories = $this->view->categories;

		$categoryDb = new Shops_Model_DbTable_Category();
		$category = $categoryDb->getCategory($id);

		if (!$category) {
			$this->renderSiteError(404);
			return;
		}

		$path = (new Shops_Model_DbTable_Slug())->getPublicPath('category', (int)$category['id']);

		$taxratesDb = new Shops_Model_DbTable_Taxrate();
		$taxrates = $taxratesDb->getTaxRates();

		$tagEntityDb = new Shops_Model_DbTable_Tagentity();
		$tagEntities = $tagEntityDb->getByEntityId((int)$category['id'], 'shops', 'category');

		$toolbar = new Items_Form_Toolbar();
		$params = $this->_helper->Params->getParams($toolbar);
		$params['order'] = in_array(($params['order'] ?? ''), ['modified', 'created', 'title'], true) ? $params['order'] : 'modified';
		$params['sort'] = in_array(strtoupper((string)($params['sort'] ?? '')), ['ASC', 'DESC'], true) ? strtoupper((string)$params['sort']) : 'DESC';

		$itemDb = new Shops_Model_DbTable_Item();
		// Technical filters and the comparison of the category's public items; without facets the list stays as it was.
		$facetService = new Shops_Service_ProductFacets((int)$shop['clientid']);
		$categoryIds = $itemDb->getItemIdsByCategory((int)$category['id']);
		$facets = $facetService->read($categoryIds);
		$options = $facetService->options($facets);
		$filters = $facetService->filters($this->getRequest()->getQuery('f'), $options);
		if ($filters) $params['ids'] = $facetService->match($categoryIds, $facets, $filters);
		$compare = array_slice(array_values(array_intersect(array_unique(array_map('intval', array_filter((array)$this->getRequest()->getQuery('compare'), 'is_scalar'))), $categoryIds)), 0, Shops_Service_ProductFacets::COMPARE_LIMIT);
		$this->view->facets = ['facets' => $facets['facets'], 'options' => $options, 'filters' => $filters, 'comparable' => (bool)array_filter($facets['facets'], static fn(array $line): bool => $line['comparable'])];
		$this->view->comparison = count($compare) > 1 ? ['items' => $itemDb->getItemsById($compare), 'order' => $compare, 'rows' => $facetService->compare($compare, $facets)] : null;
		$totalItems = isset($params['ids']) ? count($params['ids']) : $itemDb->countItemsByCategory((int)$category['id']);
		$pages = Shops_Model_DbTable_Item::getPageCount($totalItems);
		$page = Shops_Model_DbTable_Item::normalizePage($this->_getParam('page', 1), $totalItems);
		$params['limit'] = Shops_Model_DbTable_Item::PER_PAGE;
		$params['offset'] = ($page - 1) * Shops_Model_DbTable_Item::PER_PAGE;
		$items = $itemDb->getItemsByCategory((int)$category['id'], $params);

		if ($path) $this->setCanonicalPath($path . ($page > 1 ? '?page=' . $page : ''));

		$prices = [];
		foreach ($items as $item) $prices[$item->id] = $this->getListPrice($item, $taxrates);

		$imageDb = new Shops_Model_DbTable_Media();
		$images = [
			'items' => $imageDb->getItemMedia($items),
			'categories' => $imageDb->getCategoryMedia($categories),
		];

		$clientid = (string)$shop['clientid'];
		$dir1 = substr($clientid, 0, 1);
		$dir2 = strlen($clientid) > 1 ? substr($clientid, 1, 1) : '0';

		$attributeSets = [];
		$optionSets = [];

		foreach ($items as $item) {
			$attributeSets[$item->id] = $this->_helper->Attributes->getAttributes($item->id);
			$optionSets[$item->id] = $this->_helper->ItemOptions->getOptions($item->id);
		}

		$this->view->category = $category;
		$this->view->items = $items;
		// Released product selections that lead from this category or the products shown, in one query budget per page.
		$this->view->selection = Shops_Service_SelectionPublication::availability(array_map(static fn($item): int => (int)$item->id, iterator_to_array($items)), [(int)$category['id']]);
		$this->view->tagEntities = $tagEntities;
		$this->view->prices = $prices;
		$this->view->images = $images;
		// Every public link to a download of the category or its parent goes through the rules of getPublicDownloads().
		$this->view->categoryDownloads = $imageDb->getPublicDownloads($images['categories'][(int)$category['id']] ?? []);
		$this->view->parentCategoryDownloads = (int)$category['parentid'] > 0 ? $imageDb->getPublicDownloads($images['categories'][(int)$category['parentid']] ?? []) : [];
		$this->view->imagePath = $dir1 . '/' . $dir2 . '/' . $clientid;
		$this->view->attributeSets = $attributeSets;
		$this->view->optionSets = $optionSets;
		$this->view->categoryPagination = [
			'page' => $page,
			'pages' => $pages,
			'total' => $totalItems,
			'perPage' => Shops_Model_DbTable_Item::PER_PAGE,
			'order' => (string)($params['order'] ?? 'modified'),
			'sort' => strtoupper((string)($params['sort'] ?? 'DESC')),
		];

		$this->assignMessages();
	}
}
