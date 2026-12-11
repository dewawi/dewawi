(function ($) {
	function refresh($form, changed) {
		var $selected = $form.find('[name="items[]"]:checked');
		$form.find('[data-selection-explicit-count]').text($selected.length);
		if (!$form.find('[name="categories[]"]:checked').length) {
			$form.find('[data-selection-resolved-count]').text($selected.filter(function () { return $(this).closest('[data-item-state]').attr('data-item-state') !== 'unavailable'; }).length);
		} else if (changed) $form.find('[data-selection-resolved-count]').text('…');
	}

	$(document).on('change', '[data-publication-settings] [name="items[]"], [data-publication-settings] [name="categories[]"]', function () { refresh($(this).closest('form'), true); });
	$(document).on('click', '[data-selection-select-page]', function () {
		$(this).closest('form').find('[data-selection-page] [name="items[]"]').prop('checked', true).trigger('change');
	});
	$(window).on('pageshow', function () { $('[data-publication-settings]').each(function () { refresh($(this), false); }); });
	$(function () { $('[data-publication-settings]').each(function () { refresh($(this), false); }); });
})(jQuery);
