<?php

/**
 * Renders an element of an older Zend_Form in the shared field layout of the DEEC forms: label, control, description
 * and validation messages, linked for screen readers. Names, IDs and values stay those of the element.
 */
class Zend_View_Helper_FormField extends Zend_View_Helper_Abstract
{
	public function FormField(Zend_Form_Element $element, string $class = ''): string
	{
		$view = $this->view;
		// A hidden field has no place of its own; a refused value (an expired form token) is still said, as an alert.
		if ($element instanceof Zend_Form_Element_Hidden) {
			$messages = $element->getMessages();
			return $element->setDecorators(['ViewHelper'])->render($view)
				. ($messages ? '<div class="dw-field__error" role="alert">' . implode('<br>', array_map([$view, 'escape'], $messages)) . '</div>' : '');
		}
		if ($element instanceof Zend_Form_Element_Submit) {
			$element->setAttrib('class', trim('dw-btn dw-btn--primary ' . $element->getAttrib('class')));
			return $element->setDecorators(['ViewHelper'])->render($view);
		}

		$id = $element->getId();
		$description = (string)$element->getDescription();
		$messages = $element->getMessages();
		$described = array_filter([$description !== '' ? $id . '-description' : '', $messages ? $id . '-error' : '']);
		if ($described) $element->setAttrib('aria-describedby', implode(' ', $described));
		if ($messages) $element->setAttrib('aria-invalid', 'true');

		$checkbox = $element instanceof Zend_Form_Element_Checkbox;
		$control = match (true) {
			$checkbox => '',
			$element instanceof Zend_Form_Element_Select => 'dw-select',
			$element instanceof Zend_Form_Element_Textarea => 'dw-textarea',
			default => 'dw-input',
		};
		if ($control !== '') $element->setAttrib('class', trim($control . ' ' . $element->getAttrib('class')));
		$input = $element->setDecorators([$element instanceof Zend_Form_Element_File ? 'File' : 'ViewHelper'])->render($view);
		$label = $view->escape((string)$element->getLabel());

		$html = $checkbox
			? '<label class="dw-checkbox" for="' . $view->escape($id) . '">' . $input . '<span class="dw-checkbox__label">' . $label . '</span></label>'
			: '<label class="dw-label" for="' . $view->escape($id) . '">' . $label . '</label>' . $input;
		if ($description !== '') $html .= '<div class="dw-field__description" id="' . $view->escape($id) . '-description">' . $view->escape($view->translate($description)) . '</div>';
		if ($messages) $html .= '<div class="dw-field__error" id="' . $view->escape($id) . '-error">' . implode('<br>', array_map([$view, 'escape'], $messages)) . '</div>';

		return '<div class="' . $view->escape(trim('dw-field ' . $class)) . '">' . $html . '</div>';
	}
}
