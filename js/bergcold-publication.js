$(document).on('change', '[data-publication-settings] [name="machines[]"]', function () {
	var $form = $(this).closest('form');
	$form.find('[data-bergcold-explicit-count]').text($form.find('[name="machines[]"]:checked').length);
});

$(document).on('click', '[data-bergcold-select-page]', function () {
	$(this).closest('form').find('[data-bergcold-page] [name="machines[]"]').prop('checked', true).trigger('change');
});
