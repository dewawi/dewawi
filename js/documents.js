/* The tenant's documents ("Unterlagen"): choosing files, the pops of the managers and the folder panel on phones. */
$(function () {
	// The folder panel is a collapsible list on small screens only; it starts closed there.
	var $nav = $('[data-documents-nav]'), small = window.matchMedia('(max-width: 767px)');
	if ($nav.length) {
		if (small.matches) $nav.prop('open', false);
		$nav.children('summary').on('click', function (event) { if (!small.matches) event.preventDefault(); });
	}
	// Documents: the bar for chosen files shows once one is chosen and says how many; one pop is open at a time and
	// Escape or a click beside it closes it. Both work on the list as the import shows it again (refresh below).
	var chosen = function () {
		var $docs = $('form[data-documents-list]');
		if (!$docs.length) return;
		var $bar = $docs.find('[data-documents-bulk]'), $chosen = $bar.find('[data-documents-chosen]');
		var count = $docs.find('[data-documents-pick]:checked').length, all = $docs.find('[data-documents-pick]').length;
		$bar.prop('hidden', count === 0);
		$chosen.text(count === 1 ? $chosen.data('one') : String($chosen.data('many')).replace('%d', count));
		$docs.find('[data-documents-all]').prop({ checked: count !== 0 && count === all, indeterminate: count !== 0 && count !== all });
	};
	$(document).on('change', 'form[data-documents-list] [data-documents-all]', function () { $(this.form).find('[data-documents-pick]').prop('checked', this.checked); chosen(); })
		.on('change', 'form[data-documents-list] [data-documents-pick]', chosen);
	chosen();
	// Upload: files or a whole folder (js/document-import.js); after storing, the folders and the list are shown anew.
	var $import = $('[data-documents-import]');
	// The folders and the list of the page as they are now, in the same view (folder or search); the upload stays as it is.
	var refresh = function () {
		$.get(window.location.href).then(function (html) {
			var page = new DOMParser().parseFromString(html, 'text/html'), nav = page.querySelector('[data-documents-nav] nav'), tools = page.querySelector('.dw-documents__tools');
			var $tools = $('.dw-documents__tools'), parent = page.querySelector('#dw-documents-parent'), scope = page.querySelector('[data-documents-scope]');
			if (!nav || !tools || !$tools.length) return;
			$('[data-documents-nav] nav').replaceWith(document.importNode(nav, true));
			$tools.nextAll().remove();
			var after = [];
			for (var node = tools.nextElementSibling; node; node = node.nextElementSibling) after.push(document.importNode(node, true));
			$tools.after(after);
			if (parent) $('#dw-documents-parent').html(parent.innerHTML);
			if (scope) $('[data-documents-scope]').text(scope.textContent);
			chosen();
		});
	};
	window.DewawiImport($import, { refresh: refresh });
	// One pop at a time (toggle does not bubble: caught on the way down).
	document.addEventListener('toggle', function (event) {
		var pop = event.target;
		if (pop.open && pop.classList && pop.classList.contains('dw-documents__pop')) $('.dw-documents__pop[open]').not(pop).prop('open', false);
	}, true);
	$(document).on('keydown', function (event) {
		var $open = $('.dw-documents__pop[open]');
		if (event.key !== 'Escape' || !$open.length) return;
		$open.prop('open', false).children('summary').trigger('focus');
	}).on('click', function (event) {
		$('.dw-documents__pop[open]').filter(function () { return !this.contains(event.target); }).prop('open', false);
	});
});
