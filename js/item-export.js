// Product data export of the item list: the dialog posts the selection or the list filter with profile and format as an
// ordinary form, so that the browser saves the file; a refusal returns to the list with its reason.
(function ($) {
	'use strict';

	$(function () {
		// The list refresh renders the dialog again, so it is looked up on every use.
		if (!window.DewawiToolbar) return;

		DewawiToolbar.actionConfig.productexport = {selection: 'none'};
		DewawiToolbar.actions.productexport = function (selection, $button) {
			var $dialog = $('#itemProductExport');
			if (!$dialog.length || modalWindowBusy(modalWindow.current)) return;
			var ids = (selection.ids || []).map(String).filter(function (id, index, values) { return values.indexOf(id) === index; });
			$dialog.data('item-ids', ids);
			$dialog.find('[data-item-export-selected]').text(String($dialog.data('selected')).replace('%d', ids.length));
			$dialog.find('[name="scope"][value="ids"]').prop('disabled', !ids.length);
			$dialog.find('[name="scope"][value="' + (ids.length ? 'ids' : 'filter') + '"]').prop('checked', true);
			modalWindow('itemProductExport', undefined, $button);
		};

		$(document).on('submit', '#itemProductExport [data-item-export-form]', function () {
			var $form = $(this), $dialog = $form.closest('#itemProductExport');
			function hidden(name, value) {
				$('<input>', {type: 'hidden', name: name, value: value, 'data-item-export-value': '', 'data-autosave': 'false'}).appendTo($form);
			}
			$form.find('[data-item-export-value]').remove();
			if ($form.find('[name="scope"]:checked').val() === 'ids') {
				$.each($dialog.data('item-ids') || [], function (index, id) { hidden('ids[]', id); });
			} else {
				$.each(collectToolbarData(), function (name, value) {
					if (Array.isArray(value)) $.each(value, function (index, entry) { hidden('filter[' + name + '][]', entry); });
					else if (value !== null && value !== undefined) hidden('filter[' + name + ']', value);
				});
			}
			// The download leaves the list as it is; the dialog closes once the request is on its way.
			setTimeout(function () { modalWindowClose(true); }, 0);
		});
	});
})(jQuery);
