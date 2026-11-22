$(function () {
	const $form = $('[data-shop-payment-form]'), $kind = $form.find('[name="kind"]');
	if (!$kind.length) return;
	function fields() {
		const kind = $kind.val(), invoice = kind === 'invoice', pickup = kind === 'pickup';
		$form.find('[data-payment-field="due_days"]').prop('hidden', !invoice);
		$form.find('[name="due_days"]').prop('required', invoice);
		if (!invoice) $form.find('[name="due_days"]').val('');
		if (invoice) $form.find('[name="audience"]').val('verified');
		$form.find('[name="audience"] option[value="guest"]').prop('disabled', invoice);
		if (pickup) $form.find('[name="deliveryallowed"]').prop('checked', false);
		$form.find('[name="deliveryallowed"]').prop('disabled', pickup);
		if (pickup) $form.find('[name="pickupallowed"]').prop('checked', true);
		['payee', 'iban', 'paymentreference'].forEach(name => {
			$form.find('[data-payment-field="' + name + '"]').prop('hidden', kind !== 'prepayment');
		});
	}
	$kind.on('change', fields);
	fields();
});
