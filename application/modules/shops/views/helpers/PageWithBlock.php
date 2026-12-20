<?php

class Zend_View_Helper_PageWithBlock extends Zend_View_Helper_Abstract
{
	public function PageWithBlock($type)
	{
		return (new Shops_Model_DbTable_Page())->getPageWithBlock((string)$type);
	}
}
