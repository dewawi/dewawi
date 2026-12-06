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
