<?php

class Shops_Form_Checkout extends Zend_Form
{
	public const SHIPPING_FIELDS = ['shippingname', 'shippingcompany', 'shippingdepartment', 'shippingstreet', 'shippingpostcode', 'shippingcity', 'shippingcountry', 'shippingphone'];
	public function init()
	{
		$this->setName('checkout');
		$this->setAction('/checkout/send');
		$this->addElement('select', 'paymentmethod', ['multiOptions' => ['' => ''], 'class' => 'form-select']);
		$this->paymentmethod->setRegisterInArrayValidator(false);

		// Add CSRF token
		$csrf = new Zend_Form_Element_Hash('csrf_token', ['salt' => 'shops_checkout']);
		$csrf->setTimeout(600); // Token expires in 10 minutes
		$this->addElement($csrf);

		$checkoutSession = new Zend_Session_Namespace('ShopsCheckout');
		if (empty($checkoutSession->checkoutToken)) $checkoutSession->checkoutToken = bin2hex(random_bytes(16));
		$checkoutToken = new Zend_Form_Element_Hidden('checkout_token');
		$checkoutToken->removeDecorator('Label')
			->setValue($checkoutSession->checkoutToken)
			->setRequired(true)
			->addValidator('Regex', true, ['pattern' => '/^[a-f0-9]{32,64}$/D']);
		$this->addElement($checkoutToken);

		// Hidden field for subject
		$subject = new Zend_Form_Element_Hidden('subject');
		$subject->removeDecorator('Label')
			->setAttrib('class', 'form-control')
			->setAttrib('placeholder', $this->getView()->translate('SHOPS_PLACEHOLDER_SUBJECT'));

		// Billing name field (required)
		$billingname = new Zend_Form_Element_Text('billingname');
		$billingname->removeDecorator('Label')
			->setAttrib('class', 'form-control')
			->setAttrib('placeholder', $this->getView()->translate('SHOPS_PLACEHOLDER_BILLING_NAME'))
			->setAttrib('required', 'required') // HTML5 'required' Attribut
			->setRequired(true)
			->addValidator('NotEmpty', true, array('messages' => $this->getView()->translate('SHOPS_ERROR_NAME_REQUIRED')));

		// Billing company field (required)
		$billingcompany = new Zend_Form_Element_Text('billingcompany');
		$billingcompany->removeDecorator('Label')
			->setAttrib('class', 'form-control')
			->setAttrib('placeholder', $this->getView()->translate('SHOPS_PLACEHOLDER_BILLING_COMPANY'));
			//->setAttrib('required', 'required') // HTML5 'required' Attribut
			//->setRequired(true)
			//->addValidator('NotEmpty', true, array('messages' => $this->getView()->translate('SHOPS_ERROR_NAME_REQUIRED')));

		// Billing department field
		$billingdepartment = new Zend_Form_Element_Text('billingdepartment');
		$billingdepartment->removeDecorator('Label')
			->setAttrib('class', 'form-control')
			->setAttrib('placeholder', $this->getView()->translate('SHOPS_PLACEHOLDER_BILLING_DEPARTMENT'));

		// Billing street field (required)
		$billingstreet = new Zend_Form_Element_Text('billingstreet');
		$billingstreet->removeDecorator('Label')
			->setAttrib('class', 'form-control')
			->setAttrib('placeholder', $this->getView()->translate('SHOPS_PLACEHOLDER_BILLING_STREET'))
			->setAttrib('required', 'required') // HTML5 'required' Attribut
			->setRequired(true)
			->addValidator('NotEmpty', true, array('messages' => $this->getView()->translate('SHOPS_ERROR_NAME_REQUIRED')));

		// Billing postcode field (required)
		$billingpostcode = new Zend_Form_Element_Text('billingpostcode');
		$billingpostcode->removeDecorator('Label')
			->setAttrib('class', 'form-control')
			->setAttrib('placeholder', $this->getView()->translate('SHOPS_PLACEHOLDER_BILLING_POSTCODE'))
			->setAttrib('required', 'required') // HTML5 'required' Attribut
			->setRequired(true)
			->addValidator('NotEmpty', true, array('messages' => $this->getView()->translate('SHOPS_ERROR_NAME_REQUIRED')));

		// Billing city field (required)
		$billingcity = new Zend_Form_Element_Text('billingcity');
		$billingcity->removeDecorator('Label')
			->setAttrib('class', 'form-control')
			->setAttrib('placeholder', $this->getView()->translate('SHOPS_PLACEHOLDER_BILLING_CITY'))
			->setAttrib('required', 'required') // HTML5 'required' Attribut
			->setRequired(true)
			->addValidator('NotEmpty', true, array('messages' => $this->getView()->translate('SHOPS_ERROR_NAME_REQUIRED')));

		// Billing country field (required)
		$billingcountry = new Zend_Form_Element_Select('billingcountry');
		$billingcountry->setLabel('CONTACTS_COUNTRY')
			->setRequired(true)
			->addValidator('NotEmpty')
			->setAttrib('class', 'required');

		// Billing phone field (optional)
		$billingphone = new Zend_Form_Element_Text('billingphone');
		$billingphone->removeDecorator('Label')
			->setAttrib('class', 'form-control')
			->setAttrib('placeholder', $this->getView()->translate('SHOPS_PLACEHOLDER_BILLING_PHONE'));

		// Checkbox for different shipping address
		$differentshippingaddress = new Zend_Form_Element_Checkbox('differentshippingaddress');
		$differentshippingaddress->setLabel('SHOPS_PLACEHOLDER_DIFFERENT_SHIPPING_ADDRESS')
			->setDecorators(array('ViewHelper', 'Label'));

		// Shipping name field
		$shippingname = new Zend_Form_Element_Text('shippingname');
		$shippingname->removeDecorator('Label')
			->setAttrib('class', 'form-control')
			->setAttrib('placeholder', $this->getView()->translate('SHOPS_PLACEHOLDER_SHIPPING_NAME'));

		// Shipping company field
		$shippingcompany = new Zend_Form_Element_Text('shippingcompany');
		$shippingcompany->removeDecorator('Label')
			->setAttrib('class', 'form-control')
			->setAttrib('placeholder', $this->getView()->translate('SHOPS_PLACEHOLDER_SHIPPING_COMPANY'));

		// Shipping department field
		$shippingdepartment = new Zend_Form_Element_Text('shippingdepartment');
		$shippingdepartment->removeDecorator('Label')
			->setAttrib('class', 'form-control')
			->setAttrib('placeholder', $this->getView()->translate('SHOPS_PLACEHOLDER_SHIPPING_DEPARTMENT'));

		// Shipping street field
		$shippingstreet = new Zend_Form_Element_Text('shippingstreet');
		$shippingstreet->removeDecorator('Label')
			->setAttrib('class', 'form-control')
			->setAttrib('placeholder', $this->getView()->translate('SHOPS_PLACEHOLDER_SHIPPING_STREET'));

		// Shipping postcode field
		$shippingpostcode = new Zend_Form_Element_Text('shippingpostcode');
		$shippingpostcode->removeDecorator('Label')
			->setAttrib('class', 'form-control')
			->setAttrib('placeholder', $this->getView()->translate('SHOPS_PLACEHOLDER_SHIPPING_POSTCODE'));

		// Shipping city field
		$shippingcity = new Zend_Form_Element_Text('shippingcity');
		$shippingcity->removeDecorator('Label')
			->setAttrib('class', 'form-control')
			->setAttrib('placeholder', $this->getView()->translate('SHOPS_PLACEHOLDER_SHIPPING_CITY'));

		// Shipping country field
		$shippingcountry = new Zend_Form_Element_Select('shippingcountry');
		$shippingcountry->setLabel('CONTACTS_COUNTRY');

		// Shipping phone field (optional)
		$shippingphone = new Zend_Form_Element_Text('shippingphone');
		$shippingphone->removeDecorator('Label')
			->setAttrib('class', 'form-control')
			->setAttrib('placeholder', $this->getView()->translate('SHOPS_PLACEHOLDER_SHIPPING_PHONE'));

		// Email field (required, with email validation)
		$email = new Zend_Form_Element_Text('email');
		$email->removeDecorator('Label')
			->setAttrib('class', 'form-control')
			->setAttrib('placeholder', $this->getView()->translate('SHOPS_PLACEHOLDER_EMAIL'))
			->addValidator('NotEmpty', true, array('messages' => $this->getView()->translate('SHOPS_ERROR_EMAIL_REQUIRED')))
			->addValidator('EmailAddress', true, array('messages' => $this->getView()->translate('SHOPS_ERROR_EMAIL_INVALID')))
			->setAttrib('required', 'required') // HTML5 'required' Attribut
			->setRequired(true);

		// Message field (required)
		$message = new Zend_Form_Element_Textarea('message');
		$message->removeDecorator('Label')
			->setAttrib('class', 'form-control')
			->setAttrib('placeholder', $this->getView()->translate('SHOPS_PLACEHOLDER_MESSAGE'))
			->setAttrib('rows', '5');

		// Hidden field for module
		$module = new Zend_Form_Element_Hidden('module');
		$module->removeDecorator('Label')
			->setValue('shops')
			->setRequired(true)
			->addValidator('Identical', true, ['token' => 'shops']);

		// Hidden field for controller
		$controller = new Zend_Form_Element_Hidden('controller');
		$controller->removeDecorator('Label')
			->setValue('checkout')
			->setRequired(true)
			->addValidator('Identical', true, ['token' => 'checkout']);

		// Privacy checkbox (must be checked)
		$privacy = new Zend_Form_Element_Checkbox('privacy');
		$privacy->setLabel($this->getView()->translate('SHOPS_LABEL_PRIVACY'))
			->setAttrib('required', 'required') // HTML5 'required' Attribut
			->setRequired(true)
			->addValidator('NotEmpty', true, array('messages' => $this->getView()->translate('SHOPS_ERROR_PRIVACY_REQUIRED')));

		// Submit button
		$submit = new Zend_Form_Element_Submit('submit');
		$submit->setLabel($this->getView()->translate('SHOPS_LABEL_ORDER'))
			   ->setAttrib('class', 'btn btn-primary w-100');

		// Add elements to form
		$this->addElements(array($subject, $billingname, $billingcompany, $billingdepartment, $billingstreet, $billingpostcode, $billingcity, $billingcountry, $billingphone, $differentshippingaddress, $shippingname, $shippingcompany, $shippingdepartment, $shippingstreet, $shippingpostcode, $shippingcity, $shippingcountry, $shippingphone, $email, $message, $module, $controller, $privacy, $submit));

		foreach ([
			'subject' => 255, 'billingname' => 255, 'billingcompany' => 255, 'billingdepartment' => 255,
			'billingstreet' => 255, 'billingpostcode' => 32, 'billingcity' => 255, 'billingphone' => 100,
			'shippingname' => 255, 'shippingcompany' => 255, 'shippingdepartment' => 255,
			'shippingstreet' => 255, 'shippingpostcode' => 32, 'shippingcity' => 255, 'shippingphone' => 100,
			'email' => 254, 'message' => 10000,
		] as $field => $maximum) {
			$this->getElement($field)->setAttrib('maxlength', (string)$maximum)
				->addFilter('StringTrim')->addValidator('StringLength', true, ['max' => $maximum, 'messages' => $this->getView()->translate('SHOPS_CHECKOUT_TOO_LONG')]);
		}
		foreach (['billingname', 'billingstreet', 'billingpostcode', 'billingcity'] as $field) $this->getElement($field)->getValidator('NotEmpty')->setMessage($this->getView()->translate('SHOPS_CHECKOUT_FIELD_REQUIRED'));
		$this->email->setAttrib('inputmode', 'email')->setAttrib('autocomplete', 'email');
		foreach (['billing', 'shipping'] as $prefix) {
			foreach (['name' => 'name', 'company' => 'organization', 'department' => 'organization-title', 'street' => 'street-address', 'postcode' => 'postal-code', 'city' => 'address-level2', 'country' => 'country', 'phone' => 'tel'] as $field => $autocomplete) {
				$this->getElement($prefix . $field)->setAttrib('autocomplete', $prefix . ' ' . $autocomplete)->setAttrib('class', $field === 'country' ? 'form-select' : 'form-control');
			}
		}
		$this->billingphone->setAttrib('inputmode', 'tel');
		$this->shippingphone->setAttrib('inputmode', 'tel');

	}

	// Zend hash tokens last one form request; renew them for the next checkout step.
	public function renewCsrfToken(): string
	{
		$this->csrf_token->initCsrfToken();
		return $this->csrf_token->getHash();
	}

	public function setShippingRequired(bool $required): void
	{
		foreach (['shippingname', 'shippingstreet', 'shippingpostcode', 'shippingcity', 'shippingcountry'] as $field) {
			$this->getElement($field)->setRequired($required)->setAttrib('required', $required ? 'required' : null)->addValidator('NotEmpty', true, ['messages' => $this->getView()->translate('SHOPS_CHECKOUT_FIELD_REQUIRED')]);
		}
	}
}
