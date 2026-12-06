(function ($) {
	'use strict';
	var token = window.dewawiFileManagerToken;
	if (!token || !window.dewawiFileManagerBase) return;
	var base = document.createElement('a');
	base.href = window.dewawiFileManagerBase;
	function managerUrl(value) {
		var url = document.createElement('a');
		url.href = value || location.href;
		return url.protocol === location.protocol && url.host === location.host && url.pathname.indexOf(base.pathname) === 0
			&& /^(dialog|upload|execute|ajax_calls|force_download)\.php$/.test(url.pathname.slice(base.pathname.length));
	}
	function prepareForm(form) {
		$(form).find('input[name="csrf_token"]').filter(function () { return this.value === token; }).remove();
		if (String(form.getAttribute('method') || 'get').toUpperCase() === 'POST' && managerUrl(form.getAttribute('action'))) {
			$('<input>', {type: 'hidden', name: 'csrf_token', value: token}).appendTo(form);
		}
	}
	$.ajaxPrefilter(function (options, originalOptions, xhr) {
		if (/^(GET|HEAD)$/i.test(options.type) || !managerUrl(options.url)) {
			if (typeof options.data === 'string' && (!options.contentType || /^application\/x-www-form-urlencoded/i.test(options.contentType))) {
				options.data = options.data.split('&').filter(function (field) { var parts = field.split('='); return !(decodeURIComponent(parts[0]) === 'csrf_token' && decodeURIComponent(parts.slice(1).join('=').replace(/\+/g, ' ')) === token); }).join('&');
			} else if (window.FormData && options.data instanceof FormData && options.data.get('csrf_token') === token) options.data.delete('csrf_token');
			else if ($.isPlainObject(options.data) && options.data.csrf_token === token) delete options.data.csrf_token;
		}
		if (managerUrl(options.url)) {
			xhr.setRequestHeader('X-CSRF-Token', token);
		}
	});
	// Keep TinyMCE auxiliary dialogs outside the legacy modal's focus trap.
	$(document).on('focusin.dw-manager-editor', function (event) {
		if ($('#textfile_edit_area').length && $(event.target).closest('.tox-tinymce-aux').length) event.stopImmediatePropagation();
	});
	window.dewawiSaveTextFile = function (path) {
		var $field = $('#textfile_edit_area');
		if ($field.data('dw-saving')) return false;
		var editor = window.tinymce && tinymce.get('textfile_edit_area');
		function value() { return editor ? editor.getContent({save: true}) : $field.val(); }
		var content = value();
		var $modal = $field.closest('.modal');
		$modal.find('[data-file-save-status]').remove();
		function status(message) { $('<div>', {'class': 'alert', role: 'alert', 'data-file-save-status': true}).text(message).prependTo($modal.find('.modal-body')); }
		$field.data('dw-saving', true).attr({'aria-busy': 'true', 'data-autosave-unsaved': 'true'});
		$.ajax({type: 'POST', url: 'execute.php?action=save_text_file', data: {path: path, new_content: content}}).done(function (message) {
			if (!document.documentElement.contains($field[0])) return;
			if (message === $field.attr('data-save-success')) {
				if (editor) contentCache[editor.id] = content;
				if (value() === content) {
					$field.removeAttr('data-autosave-unsaved');
					if (editor) editor.setDirty(false);
					$modal.one('hidden', function () { setTimeout(function () { bootbox.alert(message); }, 0); }).modal('hide');
					return;
				}
				message = $field.attr('data-save-pending');
			}
			status(message || $field.attr('data-save-error'));
		}).fail(function () {
			if (document.documentElement.contains($field[0])) status($field.attr('data-save-error'));
		}).always(function () { $field.removeData('dw-saving').removeAttr('aria-busy'); });
		return false;
	};
	$(function () {
		$('form').each(function () { prepareForm(this); });
		$(document).on('submit', 'form', function () { prepareForm(this); });
		$('#fileupload').on('fileuploadsubmit', function (event, data) {
			if (!managerUrl(data.url || this.getAttribute('action'))) return false;
			if (Array.isArray(data.formData)) data.formData.push({ name: 'csrf_token', value: token });
			else data.formData = $.extend({}, data.formData, { csrf_token: token });
		}).on('fileuploadstart', function () {
			var $form = $(this);
			if (!$form.data('dw-upload-busy')) $form.data('dw-upload-busy', { value: $form.attr('aria-busy') });
			$form.attr('aria-busy', 'true');
		}).on('fileuploadstop', function () {
			var $form = $(this);
			var state = $form.data('dw-upload-busy');
			if (!state) return;
			if (state.value === undefined) $form.removeAttr('aria-busy');
			else $form.attr('aria-busy', state.value);
			$form.removeData('dw-upload-busy');
		});
	});
})(jQuery);
