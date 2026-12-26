// Bulk change of the item list: the dialog plans the change on the server, shows it and applies exactly the shown plan.
(function ($) {
	'use strict';

	$(function () {
		// The list refresh renders the dialog again, so it is looked up on every use.
		if (!window.DewawiToolbar) return;
		var dialog = function () { return $('#itemBulkEdit'); };

		var token = '';
		var fields = {lifecycle: 'bulk-lifecycle', archivepublic: 'bulk-archivepublic', brandid: 'bulk-brandid', seriesid: 'bulk-seriesid', techgroupid: 'bulk-techgroupid', purchaseenabled: 'bulk-purchaseenabled', salesenabled: 'bulk-salesenabled', supplier: 'bulk-supplier'};

		function field(name) { return dialog().find('[name="' + name + '"]'); }

		function reset() {
			var $dialog = dialog();
			token = '';
			$dialog.find('[data-item-bulk-preview]').prop('hidden', true);
			$dialog.find('[data-item-bulk-apply]').prop('hidden', true);
			$dialog.find('[data-item-bulk-preview-button]').addClass('dw-btn--primary');
			$dialog.find('tbody').empty();
			$dialog.children('[data-modal-messages]').empty();
		}

		function toggleDate() {
			field('bulk-discontinuedate').closest('.dw-field').prop('hidden', field('bulk-discontinue').val() !== 'set');
		}

		function changes() {
			var data = {};
			$.each(fields, function (key, name) { data[key] = String(field(name).val() || ''); });
			var mode = String(field('bulk-discontinue').val() || '');
			data.discontinuedate = mode === 'clear' ? 'clear' : (mode === 'set' ? String(field('bulk-discontinuedate').val() || '').trim() || 'invalid' : '');
			return data;
		}

		function failed(xhr) {
			var $dialog = dialog(), response = xhr && xhr.responseJSON;
			if (xhr && xhr.status === 409) reset();
			pushMessages(response && response.message ? response.message : $dialog.data('failed'), 'danger', modalWindowMessages($dialog));
		}

		function rows($table, entries, cells) {
			var $body = $table.find('tbody').empty();
			$.each(entries, function (index, entry) {
				var $row = $('<tr>');
				$.each(cells(entry), function (i, $cell) { $row.append($cell); });
				$body.append($row);
			});
			$table.prop('hidden', !entries.length);
		}

		function show(response) {
			var $dialog = dialog();
			token = response.token;
			$dialog.find('[data-item-bulk-summary]').text(response.summary);
			rows($dialog.find('[data-item-bulk-changes]'), response.rows, function (entry) {
				var $changes = $('<td>');
				$.each(entry.changes, function (i, change) {
					$('<div>').text(change.field + ': ' + change.old + ' → ' + change.new).appendTo($changes);
				});
				if (entry.variants) $('<div>').text(String($dialog.data('variants')).replace('%d', entry.variants)).appendTo($changes);
				return [$('<td>').text(entry.sku), $('<td>').text(entry.title), $changes];
			});
			rows($dialog.find('[data-item-bulk-skipped]'), response.skippedRows, function (entry) {
				return [$('<td>').text(entry.sku), $('<td>').text(entry.title), $('<td>').text(entry.reason)];
			});
			$dialog.find('[data-item-bulk-more]').prop('hidden', response.changed <= response.rows.length && response.skipped <= response.skippedRows.length);
			$dialog.find('[data-item-bulk-preview]').prop('hidden', false);
			$dialog.find('[data-item-bulk-apply]').prop('hidden', !response.changed);
			// Once there is something to apply, applying is the main action and a new preview the secondary one.
			$dialog.find('[data-item-bulk-preview-button]').toggleClass('dw-btn--primary', !response.changed);
		}

		function post($button, data, done) {
			var $dialog = dialog();
			if ($dialog.data('dw-modal-pending')) return;
			$dialog.data('dw-modal-pending', true);
			$button.prop('disabled', true);
			$dialog.children('[data-modal-messages]').empty();
			$.ajax({type: 'POST', url: $dialog.data('url'), dataType: 'json', cache: false, timeout: 120000, data: data})
				.done(function (response) {
					if (response && response.ok === true) done(response);
					else failed({responseJSON: response});
				})
				.fail(failed)
				.always(function () { $dialog.removeData('dw-modal-pending'); $button.prop('disabled', false); });
		}

		DewawiToolbar.actionConfig.bulkedit = {selection: 'none'};
		DewawiToolbar.actions.bulkedit = function (selection, $button) {
			var $dialog = dialog();
			if (!$dialog.length || modalWindowBusy(modalWindow.current)) return;
			var ids = (selection.ids || []).map(String).filter(function (id, index, values) { return values.indexOf(id) === index; });
			$dialog.data('item-ids', ids);
			$dialog.find('[data-item-bulk-selected]').text(String($dialog.data('selected')).replace('%d', ids.length));
			$dialog.find('[name="bulk-scope"][value="ids"]').prop('disabled', !ids.length);
			$dialog.find('[name="bulk-scope"][value="' + (ids.length ? 'ids' : 'filter') + '"]').prop('checked', true);
			reset();
			toggleDate();
			modalWindow('itemBulkEdit', undefined, $button);
		};

		$(document).on('change input', '#itemBulkEdit input, #itemBulkEdit select', function () {
			if (this.name === 'bulk-discontinue') toggleDate();
			// An emptied supplier search keeps the usual supplier unchanged.
			if (this.name === 'bulk-suppliersearch' && !String(this.value).trim()) field('bulk-supplier').val('');
			if (token) reset();
		});

		$(document).on('submit', '#itemBulkEdit [data-item-bulk-supplier]', function (event) { event.preventDefault(); });

		$(document).on('click', '#itemBulkEdit [data-item-bulk-preview-button]', function () {
			var $dialog = dialog(), scope = String($dialog.find('[name="bulk-scope"]:checked').val() || 'filter');
			var data = {step: 'preview', scope: scope, changes: changes()};
			if (scope === 'ids') data.ids = $dialog.data('item-ids') || [];
			else data.filter = collectToolbarData();
			post($(this), data, show);
		});

		$(document).on('click', '#itemBulkEdit [data-item-bulk-apply]', function () {
			if (!token) return;
			post($(this), {step: 'apply', token: token}, function (response) {
				token = '';
				modalWindowClose(true);
				search(function () { pushMessages(response.message, 'success', '#messages'); });
			});
		});
	});
})(jQuery);
