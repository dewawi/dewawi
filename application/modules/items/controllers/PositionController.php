<?php

class Items_PositionController extends DEEC_Controller_PositionAction
{
	// Item options are maintained by import; in the item they are edited inline only for their option data (one field per
	// request), checked against the rules of the other options of the item.
	public function editAction()
	{
		$params = $this->getPositionParams();
		if ($params['parent'] !== 'item' || $params['type'] !== 'opt') return parent::editAction();
		$this->disableView();
		if (!$this->getRequest()->isPost()) return $this->sendPositionError('MESSAGES_INVALID_REQUEST');
		$data = array_intersect_key((array)$this->getRequest()->getPost(), array_flip(Items_Service_OptionRules::FIELDS));
		if ($params['id'] < 1 || count($data) !== 1 || !is_scalar(reset($data))) return $this->sendPositionError('MESSAGES_INVALID_REQUEST');
		$optionDb = new Items_Model_DbTable_Itemopt();
		$adapter = $optionDb->getAdapter();
		$adapter->beginTransaction();
		try {
			$this->lockPositionParent($params);
			$this->lockPositionRow($params);
			$values = $optionDb->updateOptionData($params['id'], $data);
			$adapter->commit();
		} catch (Items_Service_ImportValueError $error) {
			$adapter->rollBack();
			$message = $this->view->translate('ITEMS_IMPORT_REASON_' . $error->reason) . (isset($error->context['code']) ? ' (' . $error->context['code'] . ')' : '');
			return $this->_helper->json(['ok' => false, 'errors' => [$error->field => [$message]]]);
		} catch (Throwable $exception) {
			$adapter->rollBack();
			return $this->sendPositionError('save_failed');
		}
		return $this->sendSaveResponse($params['id'], $values);
	}

	// A person who changes the value, display text or display unit of an item attribute here makes it a hand entry (PIM-132):
	// its origin becomes manual, and a source reference stays as what the value was derived from. Imports and copies take
	// other paths and keep their origins.
	protected function getPositionSnapshot(array $params): ?array
	{
		return $this->isItemAttribute($params) ? $this->attributeText((int)$params['id']) : parent::getPositionSnapshot($params);
	}

	protected function validatePositionChange(array $params, ?array $before): void
	{
		parent::validatePositionChange($params, $before);
		if(!$this->isItemAttribute($params) || $before === null) return;
		$after = $this->attributeText((int)$params['id']);
		if($after === null || $after['origin'] === 'manual' || array_diff_key($after, ['origin' => 0]) === array_diff_key($before, ['origin' => 0])) return;
		$db = $this->getPositionDb();
		$db->update(['origin' => 'manual'], [$db->getAdapter()->quoteInto('id = ?', (int)$params['id']), $db->getAdapter()->quoteInto('clientid = ?', (int)$db->getClientId())]);
	}

	private function isItemAttribute(array $params): bool
	{
		return ($params['parent'] ?? '') === 'item' && ($params['type'] ?? '') === 'atr';
	}

	private function attributeText(int $id): ?array
	{
		$db = $this->getPositionDb();
		return $db->getAdapter()->fetchRow('SELECT value, description, uom, origin FROM itematr WHERE id = ? AND clientid = ?', [$id, (int)$db->getClientId()]) ?: null;
	}

	protected function buildPositionIndexContext(
		array $params,
		array $parent,
		$positions
	): array {
		$priceRules = [];
		$priceRuleMasters = [];

		foreach ($positions as $position) {
			if ($position->masterid) {
				continue;
			}

			$positionId = (int)$position->id;

			$priceRules[$positionId] =
				$this->_helper->PriceRule
					->getPriceRulePositions(
						'items',
						$params['parent']
							. $params['type'],
						$positionId
					);

			$priceRuleMasters[$positionId] =
				(bool)$position->pricerulemaster;
		}

		return [
			'priceRules' => $priceRules,
			'priceRuleMasters' =>
				$priceRuleMasters,
		];
	}

	protected function afterPositionCopy(
		int $oldId,
		int $newId,
		array $params
	): void {
		$priceRules =
			$this->_helper->PriceRule
				->getPriceRulePositions(
					'items',
					$params['parent']
						. $params['type'],
					$oldId
				);

		if (!$priceRules) {
			return;
		}

		$priceRuleDb =
			new Items_Model_DbTable_Pricerulepos();

		foreach ($priceRules as $priceRule) {
			unset($priceRule['id']);

			$priceRule['parentid'] = $newId;

			$priceRuleDb->create(
				$priceRule
			);
		}
	}
}
