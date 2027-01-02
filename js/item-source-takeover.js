// The take-over of a manufacturer document (partials/source-file.phtml): whether manufacturer numbers or series and model
// names become item numbers of new items changes the proposals, so the page reads them again with the rules chosen.
$(document).on('change', '[data-source-new-refresh]', function() {
	var form = document.querySelector('[data-source-rules]');
	if(!form || !form.elements[this.dataset.sourceNewRefresh]) return;
	form.elements[this.dataset.sourceNewRefresh].value = this.checked ? '1' : '';
	form.submit();
});

// A model proposed without item number (partials/source-new-items.phtml): its box can be ticked once a number is entered,
// and is ticked with it; emptied, the row is not taken.
$(document).on('input', '[data-source-new-enter]', function() {
	var box = document.getElementById(this.dataset.sourceNewEnter);
	if(!box) return;
	var empty = this.value.trim() === '';
	if(box.disabled !== empty) box.checked = !empty;
	box.disabled = empty;
});

// The rule editor (partials/source-rule.phtml): unit and condition only for a column head that names an attribute.
$(document).on('change', '[data-source-rule-meaning]', function() {
	var named = this.value.indexOf('attr:') === 0;
	this.closest('li').querySelectorAll('[data-source-rule-attribute]').forEach(function(field) {
		field.hidden = !named;
	});
	// The series of the devices only for a description naming the device (VM-215), the other ways of a column "fits" only
	// with such a column (decision 14).
	[['[data-source-rule-described]', 'sourceRuleDescribed', 'devicetext'], ['[data-source-rule-fits]', 'sourceRuleFits', 'fits']].forEach(function(shown) {
		var field = document.querySelector(shown[0]);
		if(field) field.hidden = field.dataset[shown[1]] !== 'kept' && !Array.prototype.some.call(document.querySelectorAll('[data-source-rule-meaning]'), function(meaning) { return meaning.value === shown[2]; });
	});
});

// Where the document says what an empty cell "fits" means, only while that way is ticked (decision 14).
$(document).on('change', '[data-source-rule-fits] input[name="fitting[]"][value="all"]', function() {
	var field = document.querySelector('[data-source-rule-evidence]');
	if(field) field.hidden = !this.checked;
});
