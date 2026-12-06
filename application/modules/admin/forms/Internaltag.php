<?php

class Admin_Form_Internaltag extends DEEC_Form
{
	public function __construct(bool $inline = false)
	{
		foreach (['create' => 'add', 'rename' => 'edit', 'merge' => 'apply', 'clear' => 'close', 'delete' => 'delete', 'deleteunused' => 'delete', 'cleanup' => 'delete'] as $operation => $icon) {
			$this->addElement(['name' => 'tag-' . $operation, 'type' => 'button', 'label' => 'TAGADMIN_' . strtoupper($operation),
				'icon' => $icon, 'iconFormat' => 'svg', 'iconOnly' => $inline, 'variant' => in_array($operation, ['merge', 'clear', 'delete', 'deleteunused', 'cleanup'], true) ? 'danger' : 'default',
				'wrap' => false, 'attribs' => ['data-tag-admin-operation' => $operation]]);
		}
		$this->addElement(['name' => 'page', 'type' => 'select', 'options' => [1 => 1], 'default' => 1]);
		$this->addElement(['name' => 'title', 'type' => 'text', 'label' => 'ADMIN_TITLE', 'attribs' => ['maxlength' => 255, 'autocomplete' => 'off']]);
		foreach (['preview' => 'TAGADMIN_PREVIEW', 'confirm' => 'TAGADMIN_CONFIRM', 'cancel' => 'TAGS_CANCEL'] as $name => $label) {
			$this->addElement(['name' => 'tag-' . $name, 'type' => 'button', 'label' => $label, 'wrap' => false, 'attribs' => ['data-tag-admin-' . $name => '1']]);
		}
	}
}
