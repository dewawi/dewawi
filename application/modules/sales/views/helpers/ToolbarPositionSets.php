<?php

class Zend_View_Helper_ToolbarPositionSets extends Zend_View_Helper_Abstract
{
	public function toolbarPositionSets($count = 0, $i = 0, $class = null, $setId = 0)
	{
		$view = $this->view;
		$toolbar = $view->toolbarPositions;

		$classes = 'toolbar positionsets';
		if (!empty($class)) {
			$classes .= ' ' . $class;
		}

		$html = '<div class="' . $classes . '" style="float:right;">';

		$html .= $toolbar->renderElement('add-position-set');
		if ($setId > 0) {
			$html .= $toolbar->renderElement('copy-position-set');
			$html .= $toolbar->renderElement('delete-position-set-grouping');
			$html .= $toolbar->renderElement('delete-position-set');

			if ($i > 1) {
				$html .= $toolbar->renderElement('sort-position-set-up');
			}

			if ($i < $count) {
				$html .= $toolbar->renderElement('sort-position-set-down');
			}
		}
		$html .= '</div>';

		return $html;
	}
}
