<?php

class Contacts_Form_Contact extends DEEC_Form
{
	protected function renderElementHtml(array $el)
	{
		$html = parent::renderElementHtml($el);
		if (($el['name'] ?? '') !== 'address' || !$this->getValue('id')) return $html;
		$id = (int)$this->getValue('id');
		$context = (new DEEC_Permission((array)Zend_Registry::get('User')))->getObjectContext($id, 'contacts', 'contact', 'view');
		if (!$context) return $html;
		$status = (new Contacts_Model_AutomaticGeocoding((new Contacts_Model_DbTable_Address())->getAdapter()))->status($id, (int)$context['clientid']);
		$url = Zend_Controller_Front::getInstance()->getRequest()->getBaseUrl().'/contacts/address/geocodingstatus/parentid/'.$id;
		return $html.'<small class="dw-field__info" data-contact-geocoding="'.htmlspecialchars($url).'" role="status">'.htmlspecialchars($status['message']).'</small>';
	}

	public function __construct()
	{
		$this->addElement([
			'type' => 'hidden',
			'name' => 'id',
			'tab' => 'overview',
		]);

		$this->addElement([
			'type' => 'text',
			'name' => 'contactid',
			'label' => 'CONTACTS_CONTACT_ID',
			'tab' => 'overview',
			'col' => 6,
		]);

		$this->addElement([
			'type' => 'select',
			'name' => 'catid',
			'label' => 'CONTACTS_CATEGORY',
			'options'=> ['0' => 'CATEGORIES_MAIN_CATEGORY'],
			'source' => 'category:contact',
			'tab' => 'overview',
			'col' => 6,
		]);

		$this->addElement([
			'type' => 'multicheckbox',
			'name' => 'roles',
			'label' => 'CONTACTS_ROLES',
			'options' => Contacts_Model_DbTable_Contactrole::getRoleOptions(),
			'tab' => 'overview',
			'col' => 12,
		]);

		$this->addElement([
			'type' => 'text',
			'name' => 'name1',
			'label' => 'CONTACTS_NAME_ORGANISATION',
			'required' => true,
			'attribs' => ['class' => 'required'],
			'format' => ['type' => 'string'],
			'tab' => 'overview',
			'col' => 6
		]);

		$this->addElement([
			'type' => 'text',
			'name' => 'name2',
			'label' => 'CONTACTS_NAME_AFFIX',
			'format' => ['type' => 'string'],
			'tab' => 'overview'
		]);

		$this->addElement([
			'type' => 'text',
			'name' => 'department',
			'label' => 'CONTACTS_DEPARTMENT',
			'format' => ['type' => 'string'],
			'tab' => 'overview'
		]);

		$this->addElement([
			'name' => 'address',
			'type' => 'multi',
			'label' => 'CONTACTS_ADDRESS',
			'module' => 'contacts',
			'controller' => 'address',
			'rows' => [],
			'tab' => 'overview',
			'col' => 6,
		]);

		$this->addElement([
			'name' => 'phone',
			'type' => 'multi',
			'label' => 'CONTACTS_PHONE',
			'module' => 'contacts',
			'controller' => 'phone',
			'rows' => [],
			'tab' => 'overview',
			'col' => 6,
		]);

		$this->addElement([
			'name' => 'email',
			'type' => 'multi',
			'label' => 'CONTACTS_EMAIL',
			'module' => 'contacts',
			'controller' => 'email',
			'rows' => [],
			'tab' => 'overview',
			'col' => 6,
		]);

		$this->addElement([
			'name' => 'internet',
			'type' => 'multi',
			'label' => 'CONTACTS_INTERNET',
			'module' => 'contacts',
			'controller' => 'internet',
			'rows' => [],
			'tab' => 'overview',
			'col' => 6,
		]);

		$this->addElement([
			'name' => 'tag',
			'type' => 'tags',
			'label' => 'CONTACTS_TAGS',
			'module' => 'contacts',
			'controller' => 'tag',
			'rows' => [],
			'tab' => 'overview',
			'col' => 6,
		]);

		$this->addElement([
			'name' => 'comment',
			'type' => 'multi',
			'label' => 'CONTACTS_COMMENTS',
			'module' => 'default',
			'controller' => 'comment',
			'rows' => [],
			'tab' => 'overview',
			'col' => 6,
		]);

		$this->addElement([
			'name' => 'info',
			'type' => 'textarea',
			'label' => 'CONTACTS_INFO_INTERNAL',
			'info' => 'Interne Informationen werden nicht auf Angeboten, Rechnungen etc. angezeigt.',
			'format' => ['type' => 'string'],
			'attribs'=> [
				'cols' => 75,
				'rows' => 10,
			],
			'tab' => 'overview',
		]);

		$this->addElement([
			'name' => 'contactperson',
			'type' => 'multi',
			'label' => 'CONTACTS_CONTACT_PERSONS',
			'module' => 'contacts',
			'controller' => 'contactperson',
			'rows' => [],
			'tab' => 'contactperson',
			'col' => 6,
		]);

		$this->addElement([
			'type' => 'multi',
			'name' => 'bankaccount',
			'label' => 'CONTACTS_BANK_ACCOUNTS',
			'module' => 'contacts',
			'controller' => 'bankaccount',
			'rows' => [],
			'tab' => 'payment',
			'col' => 6,
		]);

		$this->addElement([
			'name' => 'debitornumber',
			'type' => 'text',
			'label' => 'CONTACTS_DEBITOR_NUMBER',
			'tab' => 'payment',
			'format' => ['type' => 'string'],
			'attribs' => [
				'size' => 30,
			],
		]);

		$this->addElement([
			'name' => 'taxnumber',
			'type' => 'text',
			'label' => 'CONTACTS_TAX_NUMBER',
			'tab' => 'payment',
			'format' => ['type' => 'string'],
			'attribs' => [
				'size' => 30,
			],
		]);

		$this->addElement([
			'name' => 'vatin',
			'type' => 'text',
			'label' => 'CONTACTS_VATIN',
			'tab' => 'payment',
			'format' => ['type' => 'string'],
			'attribs' => [
				'size' => 30,
			],
		]);

		$this->addElement([
			'name' => 'taxfree',
			'type' => 'checkbox',
			'label' => 'CONTACTS_TAX_FREE',
			'tab' => 'payment',
		]);

		$this->addElement([
			'name' => 'priceruleamount',
			'type' => 'number',
			'label' => 'CONTACTS_PRICE_RULES_AMOUNT',
			'tab' => 'payment',
			// A number in the document currency or in percent, as the chosen action says; 0 or empty is no price rule.
			'format' => ['type' => 'decimal', 'precision' => 2],
			'attribs' => [
				'class' => 'number',
				'min' => 0,
				'max' => 99999999.99,
				'step' => 0.01,
			],
		]);

		$this->addElement([
			'name' => 'priceruleaction',
			'type' => 'select',
			'label' => 'CONTACTS_PRICE_RULES_APPLY',
			'tab' => 'payment',
			'options' => [
				'' => 'CONTACTS_NONE',
			],
			'format' => ['type' => 'string'],
		]);

		$this->addElement([
			'name' => 'paymentmethod',
			'type' => 'select',
			'label' => 'CONTACTS_PAYMENT_METHOD',
			'tab' => 'payment',
			'options' => [
				'' => 'CONTACTS_NONE',
			],
			'format' => ['type' => 'string'],
		]);

		$this->addElement([
			'name' => 'paymentterm',
			'type' => 'text',
			'label' => 'CONTACTS_PAYMENT_TERM',
			'tab' => 'payment',
			'format' => ['type' => 'string'],
			'attribs' => [
				'size' => 30,
			],
		]);

		$this->addElement([
			'name' => 'currency',
			'type' => 'select',
			'label' => 'CONTACTS_CURRENCY',
			'tab' => 'payment',
			'required' => true,
			'options' => [
				'0' => 'CONTACTS_NONE',
			],
			'default' => '0',
			'format' => ['type' => 'string'],
		]);

		$this->addElement([
			'name' => 'cashdiscountdays',
			'type' => 'text',
			'label' => 'CONTACTS_CASH_DISCOUNT_DAYS',
			'tab' => 'payment',
			'format' => ['type' => 'string'],
			'attribs' => [
				'size' => 30,
			],
		]);

		$this->addElement([
			'name' => 'cashdiscountpercent',
			'type' => 'text',
			'label' => 'CONTACTS_CASH_DISCOUNT_DAYS_PERCENT',
			'tab' => 'payment',
			'format' => ['type' => 'string'],
			'attribs' => [
				'class' => 'number',
				'size' => 30,
			],
		]);
	}
}

/*



		$form['contactid'] = new Zend_Form_Element_Text('contactid');
		$form['contactid']->setLabel('CONTACTS_CONTACT_ID')
			->addFilter('Int')
			->setAttrib('readonly', 'readonly');

		$form['catid'] = new Zend_Form_Element_Select('catid');
		$form['catid']->setLabel('CONTACTS_CATEGORY')
			->addMultiOption(0, 'CONTACTS_NOT_CATEGORIZED')
			->setRequired(true)
			->addValidator('NotEmpty')
			->setAttrib('class', 'required');

		$form['type'] = new Zend_Form_Element_Select('type');
		$form['type']->setLabel('CONTACTS_TYPE')
			//->setRequired(true)
			->addMultiOption('customer', 'CONTACTS_CUSTOMER')
			->addMultiOption('supplier', 'CONTACTS_SUPPLIER');
			//->addValidator('NotEmpty');

		$this->addElement([
			'type' => 'select',
			'name' => 'type',
			'label' => 'CONTACTS_TYPE',
			'options' => [
				'customer' => 'CONTACTS_CUSTOMER',
				'supplier' => 'CONTACTS_SUPPLIER',
			],
			'format' => ['type' => 'string'],
			'tab' => 'overview',
			'col' => 6,
		]);



		$form['notes'] = new Zend_Form_Element_Textarea('notes');
		$form['notes']->setLabel('CONTACTS_NOTES')
			->addFilter('StripTags')
			->addFilter('StringTrim')
			->setAttrib('cols', '45')
			->setAttrib('rows', '6');


*/
