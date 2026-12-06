(function ($) {
	'use strict';
	var cleanupMetrics = ['cleanup_rows', 'empty_rows', 'duplicate_rows', 'deleted_parent_rows', 'overlap_rows', 'retained_rows'];
	function validSummary(summary, operation) {
		var keys = ['affected', 'active_rows', 'invalid_rows', 'duplicates', 'target_active_rows', 'target_invalid_rows', 'existing_target', 'new_target', 'redundant', 'final_uses', 'deleted_definitions'];
		return summary && keys.concat(operation === 'cleanup' ? cleanupMetrics : []).every(function (key) { return Number.isInteger(summary[key]) && summary[key] >= 0; });
	}
	window.reloadInternalTags = function ($field) {
		var form = $field.closest('form')[0];
		if ($field.attr('name') === 'limit') $(form).find('[name="page"]').val('1');
		form.submit();
	};
	$(document).on('click', '[data-tag-admin-operation]', function () {
		var $root = $('[data-tag-admin]'), $dialog = $('#internalTagDialog'), $button = $(this);
		if (modalWindowBusy(modalWindow.current)) return;
		var operation = $button.attr('data-tag-admin-operation');
		var ids = $button.attr('data-id') ? [Number($button.attr('data-id'))] : $root.find('input[data-select-id]:checked').map(function () { return Number(this.value); }).get();
		if (operation === 'create' || operation === 'cleanup') ids = [];
		if ((['create', 'cleanup'].indexOf(operation) === -1 && !ids.length) || (['rename', 'clear'].indexOf(operation) !== -1 && ids.length !== 1)) { pushMessages($root.attr('data-select'), 'danger', '#messages'); return; }
		$dialog.data({operation: operation, ids: ids}).removeData('token');
		$dialog.find('[data-tag-admin-heading]').text($button.attr('aria-label') || $button.text());
		$dialog.find('[data-tag-admin-selection]').text(ids.map(function (id) { var row = $root.find('input[data-select-id="' + id + '"]').closest('tr'); return row.find('.dw-col-title').text().trim() + ' #' + id; }).join(', '));
		$dialog.find('[data-tag-admin-name]').prop('hidden', ['create', 'rename'].indexOf(operation) === -1);
		$dialog.find('[name="title"]').val(operation === 'rename' ? ($button.attr('data-tag-title') || $root.find('input[data-select-id="' + ids[0] + '"]').closest('tr').find('.dw-col-title').text().trim()) : '');
		$dialog.find('[data-tag-admin-cleanup]').prop('hidden', operation !== 'cleanup').find('input').prop('checked', true);
		$dialog.find('[data-tag-admin-target]').prop('hidden', operation !== 'merge');
		$dialog.find('[name="targetid"]').val('0').find('option').each(function () { this.disabled = ids.indexOf(Number(this.value)) !== -1; });
		$dialog.find('[data-tag-admin-fields]').prop('hidden', false);
		$dialog.find('[data-tag-admin-preview]').prop('hidden', true);
		$dialog.find('[data-tag-admin-confirm]').prop('hidden', true).prop('disabled', false);
		$dialog.find('[data-tag-admin-preview="1"]').prop('hidden', false);
		modalWindow('internalTagDialog', undefined, this);
	});
	$(document).on('click', '#internalTagDialog [data-tag-admin-cancel]', function () { modalWindowClose(); });
	$(document).on('keydown', '#internalTagDialog input', function (event) { if (event.key === 'Enter') event.preventDefault(); });
	$(document).on('input change', '#internalTagDialog input, #internalTagDialog select', function () {
		var $dialog = $('#internalTagDialog');
		$dialog.removeData('token').find('[data-tag-admin-confirm]').prop('hidden', true);
		$dialog.find('[data-tag-admin-preview]').not('button').prop('hidden', true);
	});
	$(document).on('click', '#internalTagDialog [data-tag-admin-preview="1"], #internalTagDialog [data-tag-admin-confirm]', function () {
		var $root = $('[data-tag-admin]'), $dialog = $('#internalTagDialog'), apply = $(this).is('[data-tag-admin-confirm]');
		if ($dialog.data('dw-modal-pending') || (apply && !$dialog.data('token'))) return;
		var data = apply ? {token: $dialog.data('token'), confirm: '1'} : {operation: $dialog.data('operation'), ids: $dialog.data('ids'), title: '', targetid: 0};
		if (!apply && ['create', 'rename'].indexOf(data.operation) !== -1) data.title = $dialog.find('[name="title"]').val();
		if (!apply && data.operation === 'merge') data.targetid = $dialog.find('[name="targetid"]').val();
		if (!apply && data.operation === 'cleanup') data.kinds = $dialog.find('[name="cleanup-kinds"]:checked').map(function () { return this.value; }).get();
		$dialog.data('dw-modal-pending', true).find('button').prop('disabled', true);
		$dialog.find('input, select').prop('disabled', true);
		modalWindowMessages($dialog).empty();
		$.ajax({url: Dewawi.url('admin', 'internaltag', apply ? 'apply' : 'preview') + '?catalog=' + encodeURIComponent($root.attr('data-catalog')), type: apply ? 'POST' : 'GET', data: data, dataType: 'json'})
			.done(function (response) {
				var valid = response && response.ok === true && (apply ? response.operation === $dialog.data('operation') && validSummary(response.summary, response.operation) && Number.isInteger(response.tagid) && (['create', 'rename', 'merge'].indexOf(response.operation) === -1 || response.tagid > 0)
					: typeof response.token === 'string' && /^[a-f0-9]{48}$/.test(response.token) && response.preview && response.preview.operation === $dialog.data('operation') && Array.isArray(response.preview.tags) && validSummary(response.preview.summary, response.preview.operation));
				if (!valid) { pushMessages(response && response.message || $root.attr('data-error'), 'danger', modalWindowMessages($dialog)); return; }
				if (apply) { modalWindowClose(true); location.assign(Dewawi.url('admin', 'internaltag', 'index') + '?catalog=' + encodeURIComponent($root.attr('data-catalog')) + (response.operation === 'merge' ? '&merged=' + Number(response.tagid) : '')); return; }
				$dialog.data('token', response.token);
				var preview = response.preview;
				$dialog.find('[data-tag-admin-impact]').text($root.find('[data-tag-admin-notice="' + preview.operation + '"]').text());
				var names = preview.tags.concat(preview.target ? [preview.target] : []).concat(preview.matches || []);
				$dialog.find('[data-tag-admin-names]').empty().append($('<p>').text(names.map(function (tag) { return tag.title + ' #' + tag.id; }).join(' → ')));
				if (preview.title) $dialog.find('[data-tag-admin-names]').append($('<p>').text(preview.title));
				$dialog.find('[data-tag-admin-metric]').each(function () { var key = $(this).attr('data-tag-admin-metric'), cleanup = cleanupMetrics.indexOf(key) !== -1; $(this).prop('hidden', preview.operation === 'cleanup' ? !cleanup : cleanup || (preview.operation !== 'merge' && ['target_active_rows', 'target_invalid_rows', 'existing_target', 'new_target', 'redundant', 'final_uses'].indexOf(key) !== -1)).find('dd').text(preview.summary[key]); });
				$dialog.find('[data-tag-admin-retained]').prop('hidden', preview.operation !== 'cleanup' || !preview.retained || !preview.retained.length).text($dialog.find('[data-tag-admin-retained]').attr('data-label') + ': ' + (preview.retained || []).map(function (row) { return '#' + row.id + ' (' + row.ordering + ')'; }).join(', '));
				$dialog.find('[data-tag-admin-preview]').not('button').prop('hidden', false);
				$dialog.find('[data-tag-admin-confirm]').prop('hidden', preview.operation === 'cleanup' && preview.summary.cleanup_rows === 0);
			})
			.fail(function (xhr) { if (xhr.status === 409) { $dialog.removeData('token').find('[data-tag-admin-confirm]').prop('hidden', true); } pushMessages(xhr.responseJSON && xhr.responseJSON.message || $root.attr('data-error'), 'danger', modalWindowMessages($dialog)); })
			.always(function () { $dialog.removeData('dw-modal-pending').find('button, input, select').prop('disabled', false); if ($dialog.data('token')) $dialog.find('[data-tag-admin-confirm]').trigger('focus'); });
	});
})(jQuery);
