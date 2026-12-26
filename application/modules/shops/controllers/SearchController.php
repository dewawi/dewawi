<?php

class Shops_SearchController extends Shops_Controller_Action
{
	public function indexAction()
	{
		$this->initSiteLayout();
		$this->getResponse()->setHeader('X-Robots-Tag', 'noindex, follow', true);
		$this->view->headMeta()->setName('robots', 'noindex, follow');
		$this->view->headTitle($this->view->translate('SHOPS_SEARCH'));

		$query = (string)$this->_getParam('q', '');
		$page = filter_var($this->_getParam('page', 1), FILTER_VALIDATE_INT, [
			'options' => ['default' => 1, 'min_range' => 1],
		]);
		$type = (string)$this->_getParam('type', '');

		$search = new Shops_Model_Search($this->_siteContext);
		$result = $search->search($query, (int)$page, $type);
		$this->view->search = $result;
		$this->view->products = $this->getResultProducts($result['results'] ?? []);
	}

	// Picture and price of the products on this result page, loaded through the public item rule like the product list.
	private function getResultProducts(array $results): array
	{
		$ids = [];
		foreach ($results as $result) if (($result['type'] ?? '') === 'item') $ids[] = (int)$result['id'];
		if (!$ids) return [];

		$itemDb = new Shops_Model_DbTable_Item();
		$mediaDb = new Shops_Model_DbTable_Media();
		$taxrates = (new Shops_Model_DbTable_Taxrate())->getTaxRates();
		$products = [];
		foreach ($ids as $id) {
			$item = $itemDb->getPublicById($id);
			if (!$item) continue;
			$images = array_values(array_filter($mediaDb->getMedia($id, 'items', 'item'), static fn(array $media): bool => ($media['type'] ?? '') === 'image'));
			$products[$id] = ['price' => $this->getListPrice($item, $taxrates), 'image' => $images[0] ?? null];
		}
		return $products;
	}
}
