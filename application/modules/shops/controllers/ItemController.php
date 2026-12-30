<?php

class Shops_ItemController extends Shops_Controller_Action
{
	public function indexAction()
	{
		$this->initSiteLayout();

		$shop = $this->_site;
		$id = (int)$this->_getParam('id', 0);

		$itemDb = new Shops_Model_DbTable_Item();
		$item = $itemDb->getItem($id);

		if (!$item) {
			// An ended product shows its archive page when released; otherwise its address leads to its one confirmed successor
			// if that is on sale here, or answers "gone" with the successors on sale. A hidden or unknown one is not found.
			$ended = $itemDb->getEndedItem($id);
			if (!$ended) {
				$this->renderSiteError(404);
				return;
			}
			$confirmed = (new Items_Service_ItemRelation($this->_siteContext->getClientId()))->confirmedSuccessors($id);
			$successors = $this->itemsOnSale($itemDb, $confirmed);
			if (Items_Service_Publication::isArchivePublic($ended)) {
				$this->archive($itemDb, $ended, $successors);
				return;
			}
			if (count($confirmed) === 1 && $successors) {
				$this->redirectPermanently($this->_siteContext->getBasePath() . '/' . $successors[0]['path']);
				return;
			}
			$this->view->successors = $successors;
			$this->renderSiteError(410);
			return;
		}

		$path = (new Shops_Model_DbTable_Slug())->getPublicPath('item', (int)$item['id']);
		if ($path) $this->setCanonicalPath($path);

		$currency = $this->_helper->Currency->getCurrency($item['currency'], 'USE_SYMBOL');

		// Without a valid tax rate no gross price is known: the item is offered on request.
		$taxRate = Shops_Model_ShoppingCart::taxRate($item);
		$priceWithTax = $item['price'] * ((100 + ($taxRate ?? 0)) / 100);
		// Only a special price valid today on this website; otherwise the list price applies.
		$special = (float)(Shops_Model_ShoppingCart::specialPrice($item) ?? 0);
		$specialPriceWithTax = $special * ((100 + ($taxRate ?? 0)) / 100);

		$prices = [
			'raw' => $item['price'],
			'rawtax' => $priceWithTax,
			'rawspecialprice' => $special,
			'rawspecialpricetax' => $specialPriceWithTax,
			'formatted' => $currency->toCurrency($item['price']),
			'formattedtax' => $currency->toCurrency($priceWithTax),
			'formattedspecialprice' => $currency->toCurrency($special),
			'formattedspecialpricetax' => $currency->toCurrency($specialPriceWithTax),
			'taxrate' => $taxRate ?? 0.0,
			'onRequest' => $taxRate === null || Shops_Model_ShoppingCart::onRequest($item),
			'orderable' => Shops_Model_ShoppingCart::orderPrice($item) !== null,
		];

		$categoryDb = new Shops_Model_DbTable_Category();
		$category = $categoryDb->getCategory((int)$item['shopcatid']);

		if (!$category) {
			$this->renderSiteError(404);
			return;
		}

		$mediaDb = new Shops_Model_DbTable_Media();
		$images = $mediaDb->getMedia($id, 'items', 'item');
		$labels = $itemDb->getLabels([$item])[$id];
		// The item's own downloads come before those of its series, its category and parent category.
		$downloads = $mediaDb->getPublicDownloads($images, $this->seriesMedia($mediaDb, $item, $labels), $mediaDb->getCategoryMediaById((int)$category['id']),
			$mediaDb->getCategoryMediaById((int)$category['parentid']));

		$this->view->item = $item;
		$this->view->labels = $labels;
		$this->view->phaseOutUntil = $this->phaseOutUntil($item);
		// A product being phased out names its confirmed successors on sale here, as its archive page will.
		$relations = new Items_Service_ItemRelation($this->_siteContext->getClientId());
		if (($item['lifecycle'] ?? '') === 'phasing_out') $this->view->successors = $this->itemsOnSale($itemDb, $relations->confirmedSuccessors($id));
		// Alternatives and accessories that apply today and are on sale on this website.
		$this->view->related = array_filter(['alternative' => $this->itemsOnSale($itemDb, $relations->related($id, ['alternative'])),
			'accessory' => $this->itemsOnSale($itemDb, $relations->related($id, ['accessory']))]);
		// A released product selection of this site that leads from this product (link only, no model preselection).
		$this->view->selection = Shops_Service_SelectionPublication::availability([$id])['items'][$id] ?? null;
		$this->view->images = $images;
		$this->view->downloads = $downloads;
		$this->view->prices = $prices;
		$this->view->category = $category;
		$this->view->attributeSets = $this->_helper->Attributes->getAttributes((int)$item['id']);
		// The values of the page that the structured data carries (VM-92).
		$this->view->properties = Shops_Service_ProductProperties::published([(int)$item['id'] => $this->view->attributeSets], $this->_siteContext->getClientId())[(int)$item['id']];
		$this->view->optionSets = $this->_helper->ItemOptions->getOptions((int)$item['id']);
		$this->view->albisPrice = DEEC_Albis::eligiblePrice($this->_siteContext, $item);
		$this->view->availability = $itemDb->getAvailability([(int)$item['id']])[(int)$item['id']] ?? null;
		$this->view->condition = Shops_Model_DbTable_Item::condition($shop);

		$this->assignMessages();
	}

	// Media of the item's series, only when the series is shown on the page: an active series of this tenant.
	private function seriesMedia(Shops_Model_DbTable_Media $mediaDb, array $item, array $labels): array
	{
		return $labels['series'] !== '' ? $mediaDb->getCategoryMediaById((int)$item['seriesid']) : [];
	}

	// The archive page of an ended product under its address: description, data sheet, downloads and contact, without price,
	// cart, options, leasing or product selection. Without an active category it has no category path and no category files.
	private function archive(Shops_Model_DbTable_Item $itemDb, array $item, array $successors): void
	{
		$id = (int)$item['id'];
		$slugDb = new Shops_Model_DbTable_Slug();
		$path = $slugDb->getPath('item', $id);
		if ($path) $this->setCanonicalPath($path);
		$category = (new Shops_Model_DbTable_Category())->getCategory((int)$item['shopcatid']);

		$mediaDb = new Shops_Model_DbTable_Media();
		$images = $mediaDb->getMedia($id, 'items', 'item');
		$labels = $itemDb->getLabels([$item])[$id];
		$series = $this->seriesMedia($mediaDb, $item, $labels);
		$downloads = $category
			? $mediaDb->getPublicDownloads($images, $series, $mediaDb->getCategoryMediaById((int)$category['id']), $mediaDb->getCategoryMediaById((int)$category['parentid']))
			: $mediaDb->getPublicDownloads($images, $series);

		$this->view->archive = true;
		$this->view->item = $item;
		$this->view->labels = $labels;
		$this->view->endedOn = $this->endedOn($item);
		$this->view->successors = $successors;
		$this->view->images = $images;
		$this->view->downloads = $downloads;
		if ($category) $this->view->category = $category;
		$this->view->attributeSets = $this->_helper->Attributes->getAttributes($id);
		$this->view->properties = Shops_Service_ProductProperties::published([$id => $this->view->attributeSets], $this->_siteContext->getClientId())[$id];
		$this->_helper->viewRenderer->setRender('archive');

		$this->assignMessages();
	}

	// The confirmed successors that are on sale on this site, with title and address; the relation checks no publication.
	// The given items that are on sale on this website, with their title and public path, in the given order.
	private function itemsOnSale(Shops_Model_DbTable_Item $itemDb, array $ids): array
	{
		$slugDb = new Shops_Model_DbTable_Slug();
		$public = $itemDb->getItemsById($ids);
		$items = [];
		foreach ($ids as $id) {
			$path = isset($public[$id]) ? $slugDb->getPublicPath('item', $id) : null;
			if ($path) $items[] = ['title' => $this->view->SiteMetadata()->productTitle($public[$id]), 'path' => $path];
		}
		return $items;
	}

	public function leasingAction()
	{
		$this->_helper->viewRenderer->setNoRender(true);
		$this->_helper->layout->disableLayout();
		$this->getResponse()->setHeader('Cache-Control', 'private, no-store', true)->setHeader('X-Robots-Tag', 'noindex', true);
		$result = ['html' => ''];
		if ($this->getRequest()->isGet() && $this->_siteContext->hasFeature('catalog') && $this->_siteContext->hasFeature('inquiry')) {
			$item = (new Shops_Model_DbTable_Item())->getItem((int)$this->_getParam('id', 0));
			if ($item && DEEC_Albis::eligiblePrice($this->_siteContext, $item) !== null
				&& (new Shops_Model_DbTable_Category())->getCategory((int)$item['shopcatid'])) {
				try {
					$albis = new DEEC_Albis($this->_siteContext, Zend_Registry::get('Zend_Cache'));
					$quote = $albis->quote($item);
					if ($quote) $result = ['price' => $quote['price'], 'html' => $this->view->partial('item/_leasing.phtml', ['quote' => $quote, 'item' => $item])];
				} catch (Throwable $e) {
					// Leasing availability must never affect buying or expose API details.
				}
			}
		}
		$this->_helper->json($result);
	}

	public function feedAction()
	{
		$shop = $this->_site;

		// Disable the view renderer (we're outputting XML directly)
		$this->_helper->viewRenderer->setNoRender(true);
		$this->_helper->layout->disableLayout();

		// Set the content type to XML
		$this->getResponse()->setHeader('Content-Type', 'application/rss+xml; charset=UTF-8');

		// Initialize the base URL
		$baseUrl = $this->getRequest()->getScheme() . '://' . $this->getRequest()->getHttpHost();
		$xml = static fn($value): string => htmlspecialchars((string)$value, ENT_XML1 | ENT_QUOTES, 'UTF-8');
		$condition = Shops_Model_DbTable_Item::condition($shop);

		// Begin XML output
		echo '<?xml version="1.0" encoding="UTF-8"?>';
		echo '<rss xmlns:g="http://base.google.com/ns/1.0" version="2.0">';
		echo '<channel>';

		// Store information
		echo '<title>' . $xml($shop['title']) . '</title>';
		echo '<link>' . $xml($baseUrl . '/') . '</link>';
		echo '<description>' . $xml($shop['title']) . '</description>';

		$slugTable = new Shops_Model_DbTable_Slug();
		$slugTable->preloadPaths();

		// Get items for this shop
		$itemTable = new Shops_Model_DbTable_Item();
		$items = $itemTable->getItems();

		$slugTable->preloadPublicItems(array_column($items->toArray(), 'id'));

		$images = array();
		$mediaDb = new Shops_Model_DbTable_Media();
		$images['items'] = $mediaDb->getItemMedia($items);
		$labels = $itemTable->getLabels($items->toArray());
		// The technical values of the items, read in batches as the loop reaches them (Shops_Service_ProductProperties).
		$batches = [];
		foreach (array_chunk(array_map('intval', array_column($items->toArray(), 'id')), Shops_Service_ProductProperties::BATCH) as $batch) foreach ($batch as $id) $batches[$id] = $batch;
		$properties = [];
		$availability = $itemTable->getAvailability(array_column($items->toArray(), 'id'));
		$metadata = $this->view->getHelper('SiteMetadata');

		//Get tax rates
		$taxratesDb = new Shops_Model_DbTable_Taxrate();
		$taxrates = $taxratesDb->getTaxRates();

		// Loop through items and add to the sitemap
		foreach ($items as $item) {
			$publicPath = $slugTable->getPublicPath('item', (int)$item->id);
			if (!$publicPath) continue;
			// Only pictures belong in the feed; downloads of the item are no image links.
			$itemImages = array_values(array_filter($images['items'][$item->id], static fn(array $media): bool => ($media['type'] ?? '') === 'image'));
			$totalImages = count($itemImages);
			//echo 'cat:'.$item->shopcatid."\n";
			if($totalImages && $item->shopcatid) {
				$slugUrl = $shop['url'] . '/' . $publicPath;

				// Without a valid tax rate there is no gross price, and the item is not listed.
				$taxRate = $taxrates[(int)$item['taxid']] ?? null;
				if ($taxRate === null) continue;

				// Calculate tax-inclusive price
				$special = Shops_Model_ShoppingCart::specialPrice($item);
				if($special !== null) {
					$priceWithTax = $special * ((100 + $taxRate) / 100);
				} else {
					$priceWithTax = $item['price'] * ((100 + $taxRate) / 100);
				}

				echo '<item>';
				echo '<g:id>' . $xml($item['sku']) . '</g:id>';
				echo '<g:title>' . $xml($metadata->productTitle($item)) . '</g:title>';
				// The same plain text as the description of the product page, within the length search engines accept.
				echo '<g:description>' . $xml($metadata->shorten($metadata->productDescription($item->toArray()), 5000)) . '</g:description>';
				echo '<g:link>' . $xml($slugUrl) . '</g:link>';
				$i = 0;
				foreach ($itemImages as $image) {
					if ($i == 0) {
						echo '<g:image_link>' . $xml($shop['url'] . '/media/images/' . $image['url']) . '</g:image_link>';
					} else {
						echo '<g:additional_image_link>' . $xml($shop['url'] . '/media/images/' . $image['url']) . '</g:additional_image_link>';
					}

					$i++;
				}
				// Only values the item really has: the brand it is sold under, never its manufacturer; availability only with stock
				// management and a price; no assumed shipping costs, no price without amount and currency. The condition is the
				// website's, only if it states a known one.
				if ($labels[(int)$item->id]['brand'] !== '') echo '<g:brand>' . $xml($labels[(int)$item->id]['brand']) . '</g:brand>';
				if ($condition !== null) echo '<g:condition>' . $condition . '</g:condition>';
				foreach ($metadata->productIdentifiers($item->toArray()) as $name => $value) echo '<g:' . $name . '>' . $xml($value) . '</g:' . $name . '>';
				// The technical values the product page shows and the feed may carry, one product detail each.
				if (!array_key_exists((int)$item->id, $properties)) $properties = Shops_Service_ProductProperties::published(Shops_Service_ProductProperties::sets($batches[(int)$item->id]), $this->_siteContext->getClientId());
				foreach ($properties[(int)$item->id] as $property) {
					$detail = Shops_Service_ProductProperties::detail($property);
					if ($detail) echo '<g:product_detail><g:section_name>' . $xml($detail['section']) . '</g:section_name><g:attribute_name>' . $xml($detail['name']) . '</g:attribute_name><g:attribute_value>' . $xml($detail['value']) . '</g:attribute_value></g:product_detail>';
				}
				$currency = strtoupper(trim((string)$item['currency']));
				if ($priceWithTax > 0 && preg_match('/^[A-Z]{3}$/', $currency)) {
					echo '<g:price>' . $xml(number_format((float)$priceWithTax, 2, '.', '') . ' ' . $currency) . '</g:price>';
					$state = $availability[(int)$item->id] ?? null;
					if ($state) echo '<g:availability>' . $xml($state['status']) . '</g:availability>' . ($state['date'] ? '<g:availability_date>' . $xml($state['date']) . '</g:availability_date>' : '');
				}
				echo '</item>';
			}
		}

		// Close the XML tags
		echo '</channel>';
		echo '</rss>';
	}

	// The maintained end of sale of an ended item, only once it has passed.
	private function endedOn(array $item): ?string
	{
		$zone = $this->siteZone();
		$date = DateTimeImmutable::createFromFormat('!Y-m-d', (string)($item['discontinuedate'] ?? ''), $zone);
		if (!$date || $date > new DateTimeImmutable('today', $zone)) return null;
		return (new Zend_Date($date->format('Y-m-d'), 'yyyy-MM-dd', Zend_Registry::get('Zend_Locale')))->get(Zend_Date::DATE_MEDIUM);
	}

	// An empty or misspelled website time zone must not break the page; the server's zone applies then.
	private function siteZone(): DateTimeZone
	{
		$zone = (string)$this->_siteContext->getTimezone();
		return new DateTimeZone(in_array($zone, DateTimeZone::listIdentifiers(), true) ? $zone : date_default_timezone_get());
	}

	// The planned end of sale of a phasing out item while it lies ahead, in the website's time zone; never for other states.
	private function phaseOutUntil(array $item): ?string
	{
		if (($item['lifecycle'] ?? '') !== 'phasing_out') return null;
		$zone = $this->siteZone();
		$date = DateTimeImmutable::createFromFormat('!Y-m-d', (string)($item['discontinuedate'] ?? ''), $zone);
		if (!$date || $date < new DateTimeImmutable('today', $zone)) return null;
		return (new Zend_Date($date->format('Y-m-d'), 'yyyy-MM-dd', Zend_Registry::get('Zend_Locale')))->get(Zend_Date::DATE_MEDIUM);
	}
}
