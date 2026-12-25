<?php

class Application_Controller_Action_Helper_Position extends Zend_Controller_Action_Helper_Abstract
{
	public function copyPositions($positions, $parentid, $module, $controller, $created, ?int $targetSetId = null, ?int $sourceParentId = null)
	{
		//Set target module and controller if parameter is array
		if(is_array($module)) list($sourceModule, $targetModule) = $module;
		else $sourceModule = $targetModule = $module;
		if(is_array($controller)) list($sourceController, $targetController) = $controller;
		else $sourceController = $targetController = $controller;

		//Define belonging classes
		$positionClass = ucfirst($targetModule).'_Model_DbTable_'.ucfirst($targetController.'pos');
		$positionSetClass = ucfirst($targetModule).'_Model_DbTable_'.ucfirst($targetController.'posset');
		$positionsDb = new $positionClass();
		$positionSetsDb = new $positionSetClass();
		$positionFields = $sourceModule === $targetModule && $sourceController === $targetController ? null : array_flip($positionsDb->getInfo());
		// A purchase document made from a sales document is priced at the purchase price, without the sales price rules.
		$toPurchase = $targetModule === 'purchases' && $sourceModule !== 'purchases';
		// A sales document made from a purchase document is priced at the sales prices of its items, without the purchase
		// price rules; the purchase price stays as the cost.
		$toSales = $targetModule === 'sales' && $sourceModule === 'purchases';

		$positionIndex = array();
		$positionSetIndex = array();

		$targetClass = ucfirst($targetModule) . '_Model_DbTable_' . ucfirst($targetController);
		$target = (new $targetClass())->getById($parentid);
		if (!$target || DEEC_Permission::isDocumentReadonly($targetModule, $targetController, $target)
			|| in_array((int)($target['state'] ?? 0), [105, 106], true)) throw new RuntimeException('Position target is not editable');
		$sourceRows = [];
		foreach ($positions as $position) {
			$sourceParentId = $sourceParentId ?? (int)$position->parentid;
			if ((int)$position->parentid !== $sourceParentId) throw new RuntimeException('Positions belong to different documents');
			$sourceRows[(int)$position->id] = $position;
		}
		if ($targetSetId !== null) {
			if ($targetSetId < 0) throw new InvalidArgumentException('Invalid target position set');
			if ($targetSetId > 0) {
				$set = $positionSetsDb->getPositionSet($targetSetId);
				if ((int)$set['parentid'] !== (int)$parentid) throw new RuntimeException('Invalid target position set');
			}
		} elseif ($sourceParentId !== null) {
			$sourceSetsClass = ucfirst($sourceModule) . '_Model_DbTable_' . ucfirst($sourceController . 'posset');
			foreach ((new $sourceSetsClass())->getPositionSets($sourceParentId) as $set) {
				$data = $set->toArray();
				unset($data['id'], $data['created'], $data['createdby'], $data['modified'], $data['modifiedby']);
				$data['parentid'] = $parentid;
				$positionSetIndex[(int)$set->id] = (int)$positionSetsDb->addPositionSet($data);
			}
		}

		// Copy master positions after creating the complete set map, including empty sets.
		foreach($positions as $position) {
			$dataPosition = $position->toArray();
			if(!$dataPosition['masterid']) {
				$sourceSet = (int)$dataPosition['possetid'];
				if ($sourceSet && $targetSetId === null && !isset($positionSetIndex[$sourceSet])) throw new RuntimeException('Invalid source position set');
				$dataPosition['possetid'] = $targetSetId ?? ($positionSetIndex[$sourceSet] ?? 0);
				if($targetController == 'process') {
					$dataPosition['deliverystatus'] = 'deliveryIsWaiting';
					$dataPosition['supplierorderstatus'] = 'supplierNotOrdered';
				}
				$dataPosition['parentid'] = $parentid;
				$dataPosition['created'] = $created;
				$dataPosition['modified'] = NULL;
				$dataPosition['modifiedby'] = 0;
				if($toPurchase) $dataPosition['price'] = $dataPosition['cost'] ?? 0;
				if($toSales) $dataPosition['price'] = $this->salesPrice((int)$dataPosition['itemid']) ?? 0;
				unset($dataPosition['id']);
				$positionId = $positionsDb->addPosition($positionFields === null ? $dataPosition : array_intersect_key($dataPosition, $positionFields));
				$positionIndex[$position->id] = $positionId;
				if($toPurchase || $toSales) continue;

				//Copy price rules
				$priceRuleHelper = Zend_Controller_Action_HelperBroker::getStaticHelper('PriceRule');
				$pricerules = $priceRuleHelper->getPriceRulePositions($sourceModule, $sourceController.'pos', $position->id);
				foreach($pricerules as $pricerule) {
					$dataPricerule = $pricerule;
					$dataPricerule['module'] = $targetModule;
					$dataPricerule['controller'] = $targetController.'pos';
					$dataPricerule['parentid'] = $positionId;
					$dataPricerule['created'] = $created;
					$dataPricerule['modified'] = NULL;
					$dataPricerule['modifiedby'] = 0;
					unset($dataPricerule['id']);
					$priceRuleDb = new Items_Model_DbTable_Pricerulepos();
					$priceRuleDb->create($dataPricerule);
				}
			}
		}

		//Copy child positions
		foreach($positions as $position) {
			$dataPosition = $position->toArray();
			if($dataPosition['masterid']) {
				$sourceMaster = (int)$dataPosition['masterid'];
				if (!isset($positionIndex[$sourceMaster])) throw new RuntimeException('Position master is missing');
				$sourceSet = (int)$sourceRows[$sourceMaster]->possetid;
				$dataPosition['possetid'] = $targetSetId ?? ($positionSetIndex[$sourceSet] ?? 0);
				if($targetController == 'process') {
					$dataPosition['deliverystatus'] = 'deliveryIsWaiting';
					$dataPosition['supplierorderstatus'] = 'supplierNotOrdered';
				}
				$dataPosition['masterid'] = $positionIndex[$dataPosition['masterid']];
				if($toPurchase) $dataPosition['price'] = $dataPosition['cost'] ?? 0;
				if($toSales) $dataPosition['price'] = $this->salesPrice((int)$sourceRows[$sourceMaster]->itemid, (string)$dataPosition['sku']) ?? 0;
				$dataPosition['parentid'] = $parentid;
				$dataPosition['created'] = $created;
				$dataPosition['modified'] = NULL;
				$dataPosition['modifiedby'] = 0;
				unset($dataPosition['id']);
				$positionId = $positionsDb->addPosition($positionFields === null ? $dataPosition : array_intersect_key($dataPosition, $positionFields));
			}
		}

		return Zend_Controller_Action_HelperBroker::getStaticHelper('Calculate')->direct($parentid, $targetModule, $targetController);
	}

	// The sales price of an item of the tenant, or of the option of the item with the given number (0 for standard
	// equipment); null when there is none to take over.
	public function salesPrice(int $itemId, ?string $optionSku = null): ?float
	{
		$item = $itemId > 0 ? (new Items_Model_DbTable_Item())->getItemForEdit($itemId) : null;
		if (!$item) return null;
		if ($optionSku === null) return is_numeric($item['price']) && (float)$item['price'] > 0 ? (float)$item['price'] : null;
		foreach ((new Items_Model_DbTable_Itemopt())->getPositions($itemId) as $option) {
			if ((string)$option->sku !== $optionSku) continue;
			$status = Items_Service_OptionRules::priceStatus($option->price);
			return $status === 'priced' ? (float)$option->price : ($status === 'included' ? 0.0 : null);
		}
		return null;
	}

	public function getDocumentPositionSets(int $parentId, string $module, string $controller, array $calculation, $currency): array
	{
		$class = ucfirst($module) . '_Model_DbTable_' . ucfirst($controller . 'posset');
		$sets = (new $class())->getPositionSets($parentId);
		if (!count($sets)) return [];
		$result = [];
		if (isset($calculation['sets']['row'][0])) $result[0] = ['title' => '', 'subtotal' => $calculation['sets']['locale'][0]];
		foreach ($sets as $set) {
			$result[(int)$set->id] = ['title' => (string)$set->title, 'subtotal' => $calculation['sets']['locale'][$set->id] ?? $currency->toCurrency(0)];
		}
		foreach ($calculation['sets']['row'] as $setId => $total) {
			if (!isset($result[$setId])) throw new RuntimeException('Invalid document position set');
		}
		return $result;
	}
}
