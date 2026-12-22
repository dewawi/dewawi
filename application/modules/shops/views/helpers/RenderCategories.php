<?php

class Zend_View_Helper_RenderCategories extends Zend_View_Helper_Abstract
{
	public function RenderCategories(array $categories, int $parentId = 0): string
	{
		$html = '';

		foreach ($categories as $category) {
			// Categories without public items or own content (Shops_Model_DbTable_Category::getCategories) get no tile.
			if ((int)$category['parentid'] !== $parentId || ($category['listed'] ?? true) === false) continue;

			$html .= $this->view->RenderCategory($category);
		}

		return $html === '' ? '' : '<div class="row">' . $html . '</div>';
	}
}
