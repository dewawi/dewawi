/* The tenant's documents ("Unterlagen"): choosing files, the pops of the managers and the folder panel on phones. */
$(function () {
	// The folder panel is a collapsible list on small screens only; it starts closed there.
	var $nav = $('[data-documents-nav]'), small = window.matchMedia('(max-width: 767px)');
	if ($nav.length) {
		if (small.matches) $nav.prop('open', false);
		$nav.children('summary').on('click', function (event) { if (!small.matches) event.preventDefault(); });
	}
	// Documents: the bar for chosen files shows once one is chosen and says how many; one pop is open at a time and
	// Escape or a click beside it closes it.
	var $docs = $('form[data-documents-list]');
	if ($docs.length) {
		var $bar = $docs.find('[data-documents-bulk]'), $chosen = $bar.find('[data-documents-chosen]');
		var chosen = function () {
			var count = $docs.find('[data-documents-pick]:checked').length, all = $docs.find('[data-documents-pick]').length;
			$bar.prop('hidden', count === 0);
			$chosen.text(count === 1 ? $chosen.data('one') : String($chosen.data('many')).replace('%d', count));
			$docs.find('[data-documents-all]').prop({ checked: count !== 0 && count === all, indeterminate: count !== 0 && count !== all });
		};
		$docs.on('change', '[data-documents-all]', function () { $docs.find('[data-documents-pick]').prop('checked', this.checked); chosen(); })
			.on('change', '[data-documents-pick]', chosen);
		chosen();
	}
	var $pops = $('.dw-documents__pop');
	if ($pops.length) {
		$pops.on('toggle', function () { if (this.open) $pops.not(this).prop('open', false); });
		$(document).on('keydown', function (event) {
			var $open = $pops.filter('[open]');
			if (event.key !== 'Escape' || !$open.length) return;
			$open.prop('open', false).children('summary').trigger('focus');
		}).on('click', function (event) {
			$pops.filter('[open]').filter(function () { return !this.contains(event.target); }).prop('open', false);
		});
	}
});
