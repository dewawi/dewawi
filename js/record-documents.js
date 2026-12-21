/* The documents of a record (views/helpers/RecordDocuments.php, scripts/documents/record.phtml and pick.phtml): the block
   is loaded in the page; adding and removing post in the page and show the block again. Files or a whole folder are
   checked and sent in parts with the result per file (js/document-import.js); then the list is shown anew. The choice
   from the documents opens in the dialog of the record; each block and dialog names its own record, so tabs do not mix. */
$(function () {
	var failed = function (xhr) { return $('<div>').html(xhr && xhr.responseText ? xhr.responseText : '').find('.dw-alert').first().prop('outerHTML') || ''; };
	// The list and its count as they are now; the upload with its results stays.
	var refresh = function ($block) {
		$.ajax({ url: $block.data('record-documents'), dataType: 'html', cache: false }).done(function (html) {
			var $fresh = $('<div>').html(html);
			$block.find('[data-record-documents-list]').replaceWith($fresh.find('[data-record-documents-list]'));
			$block.find('.dw-record-documents__head .dw-record-documents__title').replaceWith($fresh.find('.dw-record-documents__head .dw-record-documents__title'));
		});
	};
	var show = function ($block, html) {
		$block.html(html).attr('aria-busy', 'false');
		var $upload = $block.find('form.dw-record-documents__upload');
		if ($upload.length && window.DewawiImport && window.DewawiImport($block.find('[data-documents-import]'), { form: $upload, auto: true, refresh: function () { refresh($block); } })) {
			// Taken by the import: the files are no longer posted at once.
			$upload.removeAttr('data-record-documents-form').find('[data-record-documents-files]').removeAttr('data-record-documents-files');
		}
		$block.find('[data-record-documents-notice]').attr('tabindex', '-1').trigger('focus');
	};
	var load = function ($block) {
		$.ajax({ url: $block.data('record-documents'), dataType: 'html', cache: false })
			.done(function (html) { show($block, html); })
			.fail(function (xhr) { show($block, failed(xhr)); });
	};
	$('[data-record-documents]').each(function () { load($(this)); });

	// The choice: chosen documents counted on the button; folders, search and what fits load in the dialog.
	var count = function ($dialog) {
		var $add = $dialog.find('[data-record-documents-add]'), n = $dialog.find('[data-record-documents-pick-item]:checked').length;
		$add.prop('disabled', n === 0).text(n === 0 ? $add.data('none') : n === 1 ? $add.data('one') : String($add.data('many')).replace('%d', n));
	};
	var browse = function ($dialog, url) {
		var $body = $dialog.find('[data-record-documents-dialog-body]').attr('aria-busy', 'true');
		$.ajax({ url: url, dataType: 'html', cache: false })
			.done(function (html) { $body.html(html); count($dialog); })
			.fail(function (xhr) { $body.html(failed(xhr)); })
			.always(function () { $body.attr('aria-busy', 'false'); $body.find('input[type=search]').trigger('focus'); });
	};
	$(document).on('click', '[data-record-documents-open]', function () {
		var $block = $(this).closest('[data-record-documents]'), $dialog = $(document.getElementById($block.data('dialog')));
		$dialog.data('block', $block);
		browse($dialog, $(this).data('record-documents-open') + ($(this).data('related') ? '&related=1' : ''));
		modalWindow($dialog.attr('id'), null, this);
	});
	$(document).on('submit', 'form[data-record-documents-browse]', function (event) {
		event.preventDefault();
		var submitter = event.originalEvent && event.originalEvent.submitter, query = $(this).serialize();
		if (submitter && submitter.name === 'related') query = $(this).find('[name=record], [name=recordid]').serialize() + '&related=1';
		browse($(this).closest('.dw-record-documents-dialog'), this.action + '?' + query);
	});
	$(document).on('change', '[data-record-documents-folder]', function () {
		var $form = $(this.form);
		$form.find('[name=q]').val('');
		$form.trigger('submit');
	});
	$(document).on('click', '[data-record-documents-goto]', function () {
		var $form = $(this).closest('[data-record-documents-pick]').find('form[data-record-documents-browse]');
		$form.find('[name=q]').val('');
		$form.find('[name=folder]').val(String($(this).data('record-documents-goto')));
		$form.trigger('submit');
	});
	$(document).on('change', '[data-record-documents-pick-item]', function () { count($(this).closest('.dw-record-documents-dialog')); });

	// Changes: one request at a time per form; the block shows the result, the dialog closes after adding.
	$(document).on('change', '[data-record-documents-files]', function () { if (this.files.length) $(this.form).trigger('submit'); });
	$(document).on('submit', 'form[data-record-documents-form]', function (event) {
		event.preventDefault();
		var form = this, $form = $(form), $dialog = $form.closest('.dw-record-documents-dialog');
		var $block = $dialog.length ? $dialog.data('block') : $form.closest('[data-record-documents]');
		if ($form.data('busy') || ($form.data('confirm') && !window.confirm($form.data('confirm')))) return;
		// The data is taken before the controls are disabled: disabled fields (the chosen files) are never sent.
		var data = new FormData(form);
		$form.data('busy', true).find('button, input[type=file]').prop('disabled', true);
		$block.attr('aria-busy', 'true');
		$.ajax({ url: form.action, method: 'POST', data: data, processData: false, contentType: false, dataType: 'html' })
			.done(function (html) {
				if ($dialog.length) modalWindowClose(true);
				show($block, html);
			})
			.fail(function (xhr) {
				$form.data('busy', false).find('button, input[type=file]').prop('disabled', false);
				$block.attr('aria-busy', 'false');
				var $target = $dialog.length ? $dialog.find('[data-record-documents-dialog-body]') : $block.find('[data-record-documents-body]');
				$target.find('.dw-alert--danger').remove();
				$target.prepend(failed(xhr) || $('<p class="dw-alert dw-alert--danger" role="alert">').text(Dewawi.message('MESSAGES_SAVE_FAILED')).prop('outerHTML'));
				if ($dialog.length) count($dialog);
			});
	});
});
