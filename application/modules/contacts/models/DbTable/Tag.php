<?php

class Contacts_Model_DbTable_Tag extends Application_Model_DbTable_Tagentity
{
	protected string $parentField = 'entityid';

	public function getByParentId(int $parentid, string $module, string $controller): array
	{
		return $this->getTagEntities($module, $controller, $parentid);
	}

	public function getSelectOptions(string $module = 'contacts', string $controller = 'contact'): array
	{
		$tagDb = new Application_Model_DbTable_Tag();
		$tagDb->setClientId($this->getClientId());

		return $tagDb->getTags($module, $controller, 0);
	}

	public function assignToContacts(array $contactIds, int $tagId): array
	{
		return $this->assignToParents('contacts', $contactIds, $tagId);
	}

	public function removeFromContacts(array $contactIds, int $tagId): array
	{
		return $this->assignToParents('contacts', $contactIds, $tagId, true);
	}
}
