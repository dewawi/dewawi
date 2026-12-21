// Contact overview (contact/overview.phtml): a link to all entries of a category opens its tab of the mask, and a section
// of the history, through the tab's own link, then moves the focus into it. On narrow screens the overview starts closed.
$(document).on('click', '[data-contact-overview-tab]', function (event) {
	var target = String($(this).attr('href') || '');
	var $tab = $('.dw-tabs__link[href="' + target.replace(/[^#a-z0-9-]/gi, '') + '"]').first();
	if (!$tab.length) return;
	event.preventDefault();
	$tab.trigger('click');
	var section = String($(this).data('contact-overview-section') || '').replace(/[^a-z]/g, '');
	var $section = section ? $('.dw-tabs__link[href="#tab-history-' + section + '"]').first() : $();
	if ($section.length) $section.trigger('click');
	// The panel itself takes the focus, so keyboard and screen reader users continue in the opened list.
	var $panel = $(section && $section.length ? '#tab-history-' + section : $tab.attr('href')).first();
	if ($panel.length) $panel.attr('tabindex', '-1').trigger('focus');
});

$(function () {
	if (window.matchMedia && window.matchMedia('(max-width: 767px)').matches) $('[data-contact-overview]').prop('open', false);
});
