(function ($) {
	function refresh($form, changed) {
		var $selected = $form.find('[name="machines[]"]:checked');
		$form.find('[data-bergcold-explicit-count]').text($selected.length);
		if (!$form.find('[name="categories[]"]:checked').length) {
			$form.find('[data-bergcold-resolved-count]').text($selected.filter(function () { return $(this).closest('[data-machine-state]').attr('data-machine-state') !== 'unavailable'; }).length);
		} else if (changed) $form.find('[data-bergcold-resolved-count]').text('…');
	}

	$(document).on('change', '[data-publication-settings] [name="machines[]"], [data-publication-settings] [name="categories[]"]', function () { refresh($(this).closest('form'), true); });
	$(document).on('click', '[data-bergcold-select-page]', function () {
		$(this).closest('form').find('[data-bergcold-page] [name="machines[]"]').prop('checked', true).trigger('change');
	});
	$(window).on('pageshow', function () { $('[data-publication-settings]').each(function () { refresh($(this), false); }); });
	$(function () { $('[data-publication-settings]').each(function () { refresh($(this), false); }); });
})(jQuery);
