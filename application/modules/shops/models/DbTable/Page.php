<?php

class Shops_Model_DbTable_Page extends DEEC_Model_DbTable_SiteEntity
{
	protected $_name = 'page';
	protected ?string $publicField = 'activated';

	public function getPage(int $id): ?array
	{
		return $this->getPublicById($id);
	}

	public function getPageByType(string $type): ?array
	{
		$row = $this->fetchRow(
			$this->getPublicSelect()
				->where('type = ?', $type)
				->order(['ordering ASC', 'id ASC'])
				->limit(1)
		);

		return $row ? $row->toArray() : null;
	}

	// The first published page of the website with an active top-level block of the type, e.g. the page with the contact form.
	public function getPageWithBlock(string $type): ?array
	{
		$blocks = $this->getAdapter()->select()->from('pageblock', ['pageid'])
			->where('type = ?', $type)->where('parentid = ?', 0)->where('activated = ?', 1)->where('deleted = ?', 0)
			->where('clientid = ?', $this->getClientId());
		$row = $this->fetchRow($this->getPublicSelect()->where('id IN (?)', $blocks)->order(['ordering ASC', 'id ASC'])->limit(1));

		return $row ? $row->toArray() : null;
	}

	public function getPages(): array
	{
		return $this->fetchAll(
			$this->getPublicSelect()
				->order('ordering ASC')
		)->toArray();
	}
}
