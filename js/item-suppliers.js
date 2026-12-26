// Suppliers tab of an item: opens the filled form to change a supplier row or a term below its table, one at a time.
$(document).on('click', '[data-item-supplier-edit]', function () {
	var form = document.getElementById(this.getAttribute('aria-controls')), open = form.hidden;
	$(this).closest('[data-section=suppliers]').find('[data-item-supplier-form]').prop('hidden', true).end().find('[data-item-supplier-edit]').attr('aria-expanded', 'false');
	form.hidden = !open;
	this.setAttribute('aria-expanded', String(open));
	if (open) {
		form.scrollIntoView({block: 'nearest'});
		$(form).find('input:not([type=hidden]), select').first().trigger('focus');
	}
});

$(document).on('click', '[data-item-supplier-cancel]', function () {
	var form = this.form;
	form.hidden = true;
	$('[aria-controls="' + form.id + '"]').attr('aria-expanded', 'false').trigger('focus');
});
