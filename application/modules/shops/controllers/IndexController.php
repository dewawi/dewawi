<?php

class Shops_IndexController extends Shops_Controller_Action
{
	public function indexAction()
	{
		$this->initSiteLayout();
		$this->setCanonicalPath('/');

		$pageDb = new Shops_Model_DbTable_Page();
		$page = $pageDb->getPageByType('home');

		$pageblocks = [];

		if ($page) {
			$pageblockDb = new Application_Model_DbTable_Pageblock();
			$pageblockDb->setClientId($this->_siteContext->getClientId());
			$pageblocks = $pageblockDb->getBlocksByPageId((int)$page['id'], true, 0);
		}

		$this->assignStartPage($page, $pageblocks);
		$this->assignMessages();
	}
}
