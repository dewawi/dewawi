/* Fields of public media (Application_Service_PublicMedia, admin/media select): an input with data-media-picker="image" or
   "file" (data-media-base: a folder the value is relative to; data-media-multiple: one value per line) is shown as a card
   with preview, name, choose and remove. Choosing writes the reference into the input and triggers change, so the form
   saves it as any other field; nobody types a path. One dialog per page; each request names its field, so tabs and
   fields do not mix. */
$(function () {
	var select = baseUrl + '/admin/media/select', get = baseUrl + '/admin/media/get';
	var $dialog = $('<div id="dw-media-dialog" class="popup_block dw-media-dialog"><div data-media-dialog-body></div></div>').appendTo('body');
	var $field = null, picked = [];
	var params = function ($input) {
		return { kind: $input.data('media-picker') === 'file' ? 'file' : 'image', base: $input.data('media-base') || '', multiple: $input.is('[data-media-multiple]') ? '1' : '0' };
	};
	var values = function ($input) {
		return $.map(String($input.val() || '').split(/\r?\n/), function (value) { value = value.trim(); return value === '' ? null : value; });
	};
	var labels = $('#dw-media-picker').data('labels') || {};
	var label = function ($card, key) { return labels[key] || key; };

	// The card of a field: what it holds (or that a value is unavailable), choose or change, remove.
	var render = function ($input, items) {
		var $card = $input.data('media-card'), multiple = $input.is('[data-media-multiple]');
		var $list = $card.find('[data-media-items]').empty();
		$.each(items, function (index, item) {
			var $item = $('<li class="dw-media-card__item">').toggleClass('is-unavailable', !item.available);
			var $preview = $('<span class="dw-media-card__preview">').appendTo($item);
			if (item.available && item.preview) $('<img alt="" loading="lazy">').attr('src', item.preview).appendTo($preview);
			else $('<span class="dw-media-tile__type">').text(item.available ? (item.name.split('.').pop() || '').toUpperCase() : '!').appendTo($preview);
			var $text = $('<span class="dw-media-card__text">').appendTo($item);
			$('<span class="dw-media-card__name">').text(item.available ? item.title : label($card, 'unavailable')).appendTo($text);
			$('<span class="dw-media-card__meta">').text(item.available ? item.name : label($card, 'unavailableHint')).appendTo($text);
			if (multiple) $('<button type="button" class="dw-btn dw-media-card__remove">').text(label($card, 'remove')).attr('data-media-remove', index).attr('aria-label', label($card, 'remove') + ': ' + (item.name || item.value)).appendTo($item);
			$list.append($item);
		});
		$card.find('[data-media-empty]').prop('hidden', items.length > 0);
		$card.find('[data-media-open]').text(label($card, items.length && !multiple ? 'change' : (multiple && items.length ? 'add' : 'choose')));
		$card.find('[data-media-clear]').prop('hidden', multiple || !items.length);
	};
	var describe = function ($input) {
		var p = params($input), list = values($input);
		if (!list.length) return render($input, []);
		$.ajax({ url: get, data: $.extend(p, { values: list }), dataType: 'json', cache: false })
			.done(function (json) { render($input, json.items || []); })
			.fail(function () { render($input, $.map(list, function (value) { return { value: value, available: false }; })); });
	};
	var write = function ($input, list) {
		$input.val(list.join('\n')).trigger('change');
		describe($input);
	};

	var init = function (context) {
		$(context).find('input[data-media-picker], textarea[data-media-picker]').each(function () {
			var $input = $(this);
			if ($input.data('media-card')) return;
			var $card = $('<div class="dw-media-card">')
				.append('<p class="dw-media-card__empty" data-media-empty></p>')
				.append('<ul class="dw-media-card__items" data-media-items></ul>')
				.append($('<p class="dw-media-card__actions">')
					.append($('<button type="button" class="dw-btn" data-media-open>'))
					.append($('<button type="button" class="dw-btn" data-media-clear hidden>').text(labels.remove || 'remove')));
			$card.find('[data-media-empty]').text(labels.empty || '');
			$card.find('[data-media-open]').attr('aria-describedby', this.id || null);
			$input.addClass('dw-media-input').attr('tabindex', '-1').attr('aria-hidden', 'true').after($card).data('media-card', $card);
			$card.data('input', $input);
			describe($input);
		});
	};
	init(document);
	window.initMediaPickerFields = init;

	// The dialog: browsing replaces its body; a chosen file is taken at once (one file) or after "apply" (several).
	var browse = function (data) {
		var $body = $dialog.find('[data-media-dialog-body]').attr('aria-busy', 'true');
		$.ajax({ url: select, data: data, dataType: 'html', cache: false })
			.done(function (html) { show(html); })
			.fail(function (xhr) { $body.html(failed(xhr)); })
			.always(function () { $body.attr('aria-busy', 'false'); });
	};
	var failed = function (xhr) {
		var text = xhr && xhr.status === 403 ? Dewawi.message('MESSAGES_CSRF_FAILED') : Dewawi.message('MESSAGES_REQUEST_FAILED');
		return $('<p class="dw-alert dw-alert--danger" role="alert">').text(text).prop('outerHTML');
	};
	var show = function (html) {
		var $body = $dialog.find('[data-media-dialog-body]').html(html);
		var chosen = $body.find('[data-media-select]').data('media-chosen') || [];
		if (chosen.length && $field && !$field.is('[data-media-multiple]') && chosen.length === 1) return take([chosen[0].ref]);
		$.each(chosen, function (i, item) { if ($.inArray(item.ref, picked) < 0) picked.push(item.ref); });
		mark();
		$body.find('[data-media-notice]').first().attr('tabindex', '-1').trigger('focus');
		if (!$body.find('[data-media-notice]').length) $body.find('input[type=search]').first().trigger('focus');
	};
	var mark = function () {
		$dialog.find('[data-media-choose]').each(function () {
			var on = $.inArray($(this).data('media-choose').ref, picked) >= 0;
			$(this).attr('aria-pressed', on ? 'true' : 'false').closest('.dw-media-tile').toggleClass('is-chosen', on);
		});
		var $apply = $dialog.find('[data-media-apply]'), n = picked.length;
		$apply.prop('disabled', n === 0).text(n === 0 ? $apply.data('none') : String($apply.data('many')).replace('%d', n));
	};
	var take = function (refs) {
		var $input = $field;
		modalWindowClose(true);
		var list = values($input);
		if ($input.is('[data-media-multiple]')) $.each(refs, function (i, ref) { if ($.inArray(ref, list) < 0) list.push(ref); });
		write($input, $input.is('[data-media-multiple]') ? list : refs.slice(0, 1));
		$input.data('media-card').find('[data-media-open]').trigger('focus');
	};
	var current = function () { return $dialog.find('form[data-media-browse]').first(); };

	$(document).on('click', '[data-media-open]', function () {
		$field = $(this).closest('.dw-media-card').data('input');
		picked = [];
		$dialog.find('[data-media-dialog-body]').empty();
		browse(params($field));
		modalWindow('dw-media-dialog', null, this);
	});
	$(document).on('click', '[data-media-clear]', function () { write($(this).closest('.dw-media-card').data('input'), []); });
	$(document).on('click', '[data-media-remove]', function () {
		var $input = $(this).closest('.dw-media-card').data('input'), list = values($input);
		list.splice(parseInt($(this).data('media-remove'), 10), 1);
		write($input, list);
	});
	$dialog.on('submit', 'form[data-media-browse]', function (event) {
		event.preventDefault();
		browse($(this).serialize());
	});
	$dialog.on('change', '[data-media-filter]', function () { $(this.form).find('[name=page]').val('1'); $(this.form).trigger('submit'); });
	$dialog.on('click', '[data-media-page]', function () { current().find('[name=page]').val($(this).data('media-page')); current().trigger('submit'); });
	$dialog.on('click', '[data-media-source]', function () { browse($.extend(params($field), { source: $(this).data('media-source') })); });
	$dialog.on('click', '[data-media-document]', function () { browse($.extend(params($field), { source: 'documents', document: $(this).data('media-document') })); });
	$dialog.on('click', '[data-media-choose]', function () {
		var ref = $(this).data('media-choose').ref;
		if (!$field.is('[data-media-multiple]')) return take([ref]);
		var at = $.inArray(ref, picked);
		if (at < 0) picked.push(ref); else picked.splice(at, 1);
		mark();
	});
	$dialog.on('click', '[data-media-apply]', function () { if (picked.length) take(picked); });
	$dialog.on('change', '[data-media-files]', function () { if (this.files.length) $(this.form).trigger('submit'); });
	// Uploading, publishing and withdrawing: one request at a time; the answer shows the selection again.
	$dialog.on('submit', 'form[data-media-change]', function (event) {
		event.preventDefault();
		var $form = $(this);
		if ($form.data('busy') || ($form.data('confirm') && !window.confirm($form.data('confirm')))) return;
		var data = new FormData(this);
		$form.data('busy', true).find('button, input').prop('disabled', true);
		$.ajax({ url: this.action, method: 'POST', data: data, processData: false, contentType: false, dataType: 'html' })
			.done(function (html) { show(html); })
			.fail(function (xhr) {
				$form.data('busy', false).find('button, input').prop('disabled', false);
				$dialog.find('[data-media-dialog-body]').prepend(failed(xhr));
			});
	});
});
