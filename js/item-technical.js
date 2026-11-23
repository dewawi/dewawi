(function ($) {
	function request($panel, data) {
		if ($panel.attr('aria-busy') === 'true') return;
		$panel.attr('aria-busy', 'true').find('button').prop('disabled', true);
		$.ajax({url: $panel.attr('data-url'), type: data ? 'POST' : 'GET', data: data, dataType: 'html'})
			.done(function (html) { $panel.find('[data-technical-content]').html(html); })
			.fail(function (xhr) {
				if (xhr.responseText) $panel.find('[data-technical-content]').html(xhr.responseText);
				else $panel.find('[data-technical-content]').text($panel.attr('data-error'));
			})
			.always(function () { $panel.attr('aria-busy', 'false').find('button').prop('disabled', false); });
	}
	$(document).on('click', '[data-technical-open]', function () { request($(this).closest('[data-technical-panel]')); });
	$(document).on('submit', '[data-technical-form]', function (event) {
		event.preventDefault();
		request($(this).closest('[data-technical-panel]'), $(this).serialize());
	});
})(jQuery);
