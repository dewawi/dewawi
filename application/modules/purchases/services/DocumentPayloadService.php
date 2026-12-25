<?php

class Purchases_Service_DocumentPayloadService
{
	public function build(array $document, string $controller, array $options = []): array
	{
		$locale = new Zend_Locale(DEEC_Translate::normalizeLocale((string)($document['language'] ?? ''), (string)Zend_Registry::get('Zend_Locale')));

		$contactDb = new Contacts_Model_DbTable_Contact();
		$recipient = null;
		if (!empty($options['historical_snapshot'])) $recipient = $contactDb->getHistoricalDocumentRecipient($document);
		$contact = $recipient !== null ? $recipient['contact'] : $contactDb->getContactWithID($document['contactid']);

		$templateDb = new Application_Model_DbTable_Template();
		$templateId = !empty($options['templateid'])
			? (int)$options['templateid']
			: (int)($document['templateid'] ?? 0);

		if (!empty($options['historical_snapshot'])) {
			if ($templateId <= 0) throw new RuntimeException('Historical template ID is missing');
			$row = $templateDb->fetchRow($templateDb->select()->where('id = ?', $templateId)->where('clientid = ?', $document['clientid']));
			if (!$row) throw new RuntimeException('Historical template is unavailable');
			$template = $row->toArray();
		} else try {
			if ($templateId > 0) {
				$template = $templateDb->getTemplate($templateId);
			} else {
				$template = $templateDb->getPrimaryTemplate();
			}
		} catch (Exception $e) {
			$template = $templateDb->getPrimaryTemplate();
		}

		$document['templateid'] = (int)$template['id'];

		list($positions, $document, $optionsList, $optionSets, $positionSets) = $this->getPositions($document, $locale, $controller, empty($options['historical_snapshot']));

		$payment = $this->buildPaymentData($document);

		$document['prepayment'] = $payment['prepayment_formatted'];
		$document['prepayment_raw'] = $payment['prepayment_raw'];
		$document['balance'] = $payment['balance_formatted'];
		$document['balance_raw'] = $payment['balance_raw'];

		$itemData = $this->getItemData($positions);

		$footerDb = new Application_Model_DbTable_Footer();
		$footers = $footerDb->getFooters((int)$document['templateid']);

		return [
			'template' => $template,
			'document' => $document,
			'contact' => $contact,
			'historical_recipient' => $recipient['evidence'] ?? null,
			'items' => $itemData['items'],
			'categories' => $itemData['categories'],
			'media' => $itemData['media'],
			'attributesByGroup' => $itemData['attributesByGroup'],
			'options' => $optionsList,
			'optionSets' => $optionSets,
			'positions' => $positions,
			'positionSets' => empty($options['historical_snapshot']) ? $positionSets : [],
			'footers' => $footers,
			'settings' => $this->buildPdfSettings($document, $controller),
		];
	}

	protected function getPositions(array $document, $locale, $controller, bool $includePositionSets = true): array
	{
		$positionsHelper = Zend_Controller_Action_HelperBroker::getStaticHelper('Positions');
		return $positionsHelper->getPositions($document['id'], $document, $locale, $controller, $includePositionSets);
	}

	protected function getItemData($positions): array
	{
		$items = [];
		$categories = [];
		$media = [];
		$attributesByGroup = [];

		$itemDb = new Items_Model_DbTable_Item();
		$categoryDb = new Application_Model_DbTable_Category();
		$attributeSetsDb = new Items_Model_DbTable_Itematrset();
		$attributesDb = new Items_Model_DbTable_Itematr();
		$mediaDb = new Application_Model_DbTable_Media();

		foreach ($positions as $position) {
			$itemId = (int)$position->itemid;
			if ($itemId <= 0) {
				continue;
			}

			$item = $itemDb->getItem($itemId);
			if (!is_array($item) || empty($item['id'])) {
				continue;
			}

			$items[$itemId] = $item;

			if (!empty($item['catid'])) {
				$categories[$itemId] = $categoryDb->getCategory((int)$item['catid']);
			}

			$media[$itemId] = $mediaDb->getMediaByParentID((int)$item['id'], 'items', 'item');

			$attributeSets = $attributeSetsDb->getPositionSets($itemId);

			// Only attributes that customer documents show (Items_Service_AttributeVisibility); a group whose attributes are all
			// hidden is left out.
			foreach ($attributeSets as $attributeSetId => $attributeSet) {
				$attributes = $attributesDb->getPositions($itemId, $attributeSet['id']);
				$shown = Items_Service_AttributeVisibility::filter('documents', $attributes, ['visibility' => $attributeSet['visibility'] ?? null]);
				if (count($attributes) && !$shown) continue;
				$attributesByGroup[$position->id][$attributeSetId] = [
					'title' => $attributeSet['title'],
					'description' => $attributeSet['description'],
					'attributes' => $shown,
				];
			}

			$otherAttributes = Items_Service_AttributeVisibility::filter('documents', $attributesDb->getPositions($itemId, 0));
			if ($otherAttributes) {
				$attributesByGroup[$position->id][] = [
					'title' => 'Sonstiges',
					'description' => '',
					'attributes' => $otherAttributes,
				];
			}
		}

		return [
			'items' => $items,
			'categories' => $categories,
			'media' => $media,
			'attributesByGroup' => $attributesByGroup,
		];
	}

	protected function buildPaymentData(array $document): array
	{
		$currencyHelper = Zend_Controller_Action_HelperBroker::getStaticHelper('Currency');
		$locale = DEEC_Translate::normalizeLocale((string)($document['language'] ?? ''), (string)Zend_Registry::get('Zend_Locale'));
		$currency = $currencyHelper->getCurrency($document['currency'], 'USE_SYMBOL', $locale);

		$prepayment = (float)($document['prepayment'] ?? 0);
		$total = (float)($document['total_raw'] ?? $document['total'] ?? 0);
		$balance = max(0, $total - $prepayment);

		return [
			'prepayment_raw' => $prepayment,
			'balance_raw' => $balance,
			'prepayment_formatted' => $currency->toCurrency($prepayment),
			'balance_formatted' => $currency->toCurrency($balance),
		];
	}

	protected function buildPdfSettings(array $document, string $controller): array
	{
		$defaults = [
			'showPrices' => 1,
			'showDiscounts' => 0,
			'showOptions' => 0,
			'showIncludedOptions' => 0,
			'showAttributes' => 0,
			'showTotals' => 1,
			'showFooter' => 1,
			'showHeader' => 1,
			'showCover' => 0,
			'showImages' => 0,
			'showPositionImages' => 0,
		];

		return [
			'showPrices' => isset($document['pdfshowprices']) ? (int)$document['pdfshowprices'] : $defaults['showPrices'],
			'showDiscounts' => isset($document['pdfshowdiscounts']) ? (int)$document['pdfshowdiscounts'] : $defaults['showDiscounts'],
			'showOptions' => isset($document['pdfshowoptions']) ? (int)$document['pdfshowoptions'] : $defaults['showOptions'],
			'showIncludedOptions' => isset($document['pdfshowoptions']) ? (int)$document['pdfshowoptions'] : $defaults['showIncludedOptions'],
			'showAttributes' => isset($document['pdfshowattributes']) ? (int)$document['pdfshowattributes'] : $defaults['showAttributes'],
			'showTotals' => 1,
			'showFooter' => 1,
			'showHeader' => 1,
			'showCover' => isset($document['pdfshowcover']) ? (int)$document['pdfshowcover'] : $defaults['showCover'],
			'showImages' => isset($document['pdfshowimages']) ? (int)$document['pdfshowimages'] : $defaults['showImages'],
			'showPositionImages' => isset($document['pdfshowpositionimages']) ? (int)$document['pdfshowpositionimages'] : $defaults['showPositionImages'],
		];
	}
}
