// Units for numbers stored without one (item/units.phtml): the action of a row gives the unit its display text names to
// the numbers of that text, one step of at most 500 per click; the row then tells how many were given the unit, how
// many were left on items someone has open and how many remain. The unit is worked out on the server, never sent.
(function ($) {
	var fill = function (template, values) {
		return template.replace(/%(\w+)%/g, function (match, name) { return name in values ? String(values[name]) : match; });
	};

	$(document).on('click', '[data-units] [data-unit-confirm]', function () {
		var $button = $(this), $root = $button.closest('[data-units]'), $row = $button.closest('[data-unit-group]'), $result = $row.find('[data-unit-result]');
		$button.prop('disabled', true).attr('aria-busy', 'true');
		$.ajax({url: $root.attr('data-url'), type: 'POST', data: {op: 'confirm', uom: $row.attr('data-unit-group')}, dataType: 'json'})
			.done(function (response) {
				var result = response.result;
				var text = [fill($root.attr('data-result'), {confirmed: result.confirmed, unit: $row.attr('data-unit-symbol')})];
				if (result.locked) text.push(fill($root.attr('data-locked'), {locked: result.locked}));
				if (result.remaining) text.push(fill($root.attr('data-remaining'), {remaining: result.remaining}));
				$result.text(text.join(' · ')).removeClass('is-error').prop('hidden', false);
				// Values that remain (a further step or items someone had open) take another click; otherwise the row is done.
				if (result.remaining) $button.text($root.attr('data-more')).removeAttr('aria-label');
				else $button.add($row.find('[data-unit-checked], [data-unit-untyped]')).remove();
			})
			.fail(function (xhr) {
				var message = xhr.responseJSON && xhr.responseJSON.message ? xhr.responseJSON.message : Dewawi.message('MESSAGES_SAVE_FAILED');
				$result.text(message).addClass('is-error').prop('hidden', false);
			})
			.always(function () {
				if (!$.contains(document, $button[0])) $result.attr('tabindex', '-1').trigger('focus');
				else $button.prop('disabled', false).removeAttr('aria-busy');
			});
	});

	// Opened for one display text (?uom from the item page): that row comes into view with the focus on its action.
	$(function () {
		var $current = $('[data-units] tr.is-current').first();
		if (!$current.length) return;
		$current[0].scrollIntoView({block: 'center'});
		$current.find('[data-unit-confirm]').each(function () { this.focus({preventScroll: true}); });
	});
})(jQuery);
