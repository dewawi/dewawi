// The take-over of a manufacturer document (partials/source-file.phtml): whether manufacturer numbers become item numbers
// of new items changes the proposals, so the page reads them again with the rules chosen.
$(document).on('change', '[data-source-new-refresh]', function() {
	var form = document.querySelector('[data-source-rules]');
	if(!form) return;
	form.elements.usemanufacturersku.value = this.checked ? '1' : '';
	form.submit();
});

// The rule editor (partials/source-rule.phtml): unit and condition only for a column head that names an attribute.
$(document).on('change', '[data-source-rule-meaning]', function() {
	var named = this.value.indexOf('attr:') === 0;
	this.closest('li').querySelectorAll('[data-source-rule-attribute]').forEach(function(field) {
		field.hidden = !named;
	});
});
