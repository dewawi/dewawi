// Contact overview (contact/overview.phtml): a link to all entries of a category opens its tab of the mask, and a section
// of the history, through the tab's own link, then moves the focus into it. The history loads when its tab opens: the
// section is remembered as the history's own tab choice, so the loaded history opens there, and the focus follows once it
// has arrived. On narrow screens the overview starts closed.
$(document).on('click', '[data-contact-overview-tab]', function (event) {
	var target = String($(this).attr('href') || '').replace(/[^#a-z0-9-]/gi, '');
	var $tab = $('.dw-tabs__link[href="' + target + '"]').first();
	if (!$tab.length) return;
	event.preventDefault();
	var section = String($(this).data('contact-overview-section') || '').replace(/[^a-z]/g, '');
	// The panel itself takes the focus, so keyboard and screen reader users continue in the opened list.
	var focus = function () {
		var $panel = $(section && $('#tab-history-' + section).length ? '#tab-history-' + section : target).first();
		if ($panel.length) $panel.attr('tabindex', '-1').trigger('focus');
	};
	if (section && target === '#tabhistory') {
		Dewawi.setCookie('tab-history', '#tab-history-' + section, {path: cookiePath + '/' + action});
		var loaded = function (_event, _xhr, settings) {
			if (String(settings && settings.url || '').indexOf('/contacts/contact/history/') === -1) return;
			$(document).off('ajaxComplete', loaded);
			focus();
		};
		$(document).on('ajaxComplete', loaded);
		$tab.trigger('click');
		return;
	}
	$tab.trigger('click');
	focus();
});

$(function () {
	if (window.matchMedia && window.matchMedia('(max-width: 767px)').matches) $('[data-contact-overview]').prop('open', false);
});
