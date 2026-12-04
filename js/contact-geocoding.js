(function ($) {
	'use strict';
	$(function () {
		$('[data-contact-geocoding]').each(function () {
			var $status = $(this), timer, request, generation = 0;
			function schedule(delay) {
				clearTimeout(timer);
				timer = setTimeout(refresh, delay);
			}
			function refresh() {
				if (!document.contains($status[0])) return;
				var current = ++generation;
				if (request) request.abort();
				request = $.ajax({url: $status.attr('data-contact-geocoding'), dataType: 'json', cache: false, timeout: 10000});
				request.done(function (response) {
					if (current === generation && response && response.ok) $status.text(response.message);
				}).always(function () {
					if (current === generation) schedule(10000);
				});
			}
			$(document).on('ajaxComplete.contactGeocoding', function (event, xhr, settings) {
				if (/\/contacts\/address\/(add|edit|delete|sort)(\/|\?|$)/.test(settings.url || '')) {
					generation++;
					schedule(100);
				}
			});
			schedule(1000);
		});
	});
})(jQuery);
