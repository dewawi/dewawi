<?php

class Admin_Form_Shoppayment extends DEEC_Form
{
	public function __construct(string $kind = 'methods', array $erp = [])
	{
		$add = function(string $name, string $type = 'text', array $extra = []): void {
			$this->addElement($extra + ['name' => $name, 'type' => $type, 'label' => 'PAYMENT_' . strtoupper($name), 'col' => 6, 'attribs' => ['id' => 'payment-' . $name]]);
		};
		if ($kind === 'settings') { $add('paymentconfigured', 'checkbox'); return; }
		$add('active', 'checkbox');
		if ($kind === 'credits') { $add('contactid', 'number'); $add('due_days', 'number'); return; }
		$add('kind', 'select', ['options' => array_combine(Shops_Service_PaymentConfiguration::KINDS, ['PAYMENT_PREPAYMENT', 'PAYMENT_PICKUP', 'PAYMENT_INVOICE'])]);
		$add('title'); $add('ordering', 'number', ['default' => 0]);
		$add('audience', 'select', ['options' => ['guest' => 'PAYMENT_GUEST', 'verified' => 'PAYMENT_VERIFIED']]);
		$add('deliveryallowed', 'checkbox'); $add('pickupallowed', 'checkbox');
		$add('paymentmethodid', 'select', ['options' => ['' => 'PAYMENT_SELECT'] + $erp]);
		$add('due_days', 'number'); $add('payee'); $add('iban'); $add('paymentreference'); $add('instructions', 'textarea', ['attribs' => ['id' => 'payment-instructions', 'rows' => 6, 'maxlength' => 8000]]);
	}
}
