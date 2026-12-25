// The counts of the data quality hints set the check filter of the item list toolbar, which refreshes the list.
(function ($) {
	'use strict';

	$(document).on('click', '[data-item-check]', function () {
		var $filter = $('.dw-toolbar select[name="check"], .dw-filter-panel select[name="check"]').first();
		if ($filter.length) $filter.val(String($(this).attr('data-item-check'))).trigger('change');
	});
})(jQuery);
