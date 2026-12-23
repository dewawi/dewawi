<?php

class Application_Controller_Action_Helper_Category extends Zend_Controller_Action_Helper_Abstract
{
	// Whether category $id lies below $parentid at any depth, following the parent of each category. An inactive or
	// deleted category missing from $categories ends the path; a tree saved with a loop visits each category once.
	public function isParent($id, $parentid, $categories) {
		$seen = array();
		$current = $categories[$id]['parentid'] ?? 0;
		while($current && !isset($seen[$current])) {
			if($current == $parentid) return true;
			$seen[$current] = true;
			$current = $categories[$current]['parentid'] ?? 0;
		}
		return false;
	}
}
