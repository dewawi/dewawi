<?php

class Contacts_Form_Email extends DEEC_Form
{
	public function __construct()
	{
		$this->addElement([
			'name' => 'email',
			'label' => 'CONTACTS_EMAIL',
			'type' => 'text',
			'format' => ['type' => 'email'],
		]);
	}

	protected function renderAdditionalMultiActions(array $row, array $ctx): string
	{
		$control = '';
		if (!empty($row['id']) && !empty($row['email'])) {
			try {
				$status = (new Contacts_Model_DbTable_Email())->setClientId((int)$row['clientid'])->suppressionStatus((string)$row['email']);
				$active = !empty($status['active']);
				$control = '<button'.$this->renderHtmlAttribs([
					'type' => 'button', 'class' => 'dw-btn dw-btn--secondary', 'data-email-suppression' => '1',
					'data-email-id' => (int)$row['id'], 'data-operation' => $active ? 'release' : 'suppress',
					'data-csrf' => Contacts_Model_DbTable_Email::suppressionToken(),
				]).'>'.$this->translate($active ? 'CONTACTS_EMAIL_RELEASE' : 'CONTACTS_EMAIL_SUPPRESS').'</button>';
			} catch (Throwable $exception) {
				$control = '<span>'.$this->translate('CONTACTS_EMAIL_SUPPRESSION_UNKNOWN').'</span>';
			}
		}
		if (
			(string)($row['module'] ?? '') !== 'contacts'
			|| (string)($row['controller'] ?? '') !== 'contact'
			|| trim((string)($row['email'] ?? '')) === ''
		) {
			return $control;
		}

		return $control.'<button'
			. $this->renderHtmlAttribs([
				'type' => 'button',
				'class' => 'dw-btn dw-btn--icon apply',
				'data-email-contactperson-assign' => '1',
				'data-email-id' => (int)$row['id'],
				'data-email-address' => (string)$row['email'],
				'aria-label' => $this->translate('CONTACTS_EMAIL_ASSIGN_CONTACTPERSON'),
				'title' => $this->translate('CONTACTS_EMAIL_ASSIGN_CONTACTPERSON'),
			])
			. '></button>';
	}
}
