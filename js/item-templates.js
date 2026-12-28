// Attribute template of a technical product group (item/template.phtml): one form adds a line or changes one; unit,
// choices and the comparison switches appear only for the data types they belong to. Choices are entered one per
// line; the code of a new choice comes from its label, a stored choice keeps its code. A saved change reloads the list.
(function ($) {
	function code(label) {
		var map = {'ä': 'ae', 'ö': 'oe', 'ü': 'ue', 'ß': 'ss'};
		return label.toLowerCase().replace(/[äöüß]/g, function (c) { return map[c]; }).normalize('NFD').replace(/[̀-ͯ]/g, '')
			.replace(/[^a-z0-9_-]+/g, '-').replace(/^[-_]+|-+$/g, '').slice(0, 64);
	}

	function showType($form, type) {
		$form.find('[data-template-for]').each(function () {
			var active = this.getAttribute('data-template-for') === type;
			this.hidden = !active;
			$(this).find('select, textarea').prop('disabled', !active);
		});
		// Text can be neither filtered nor compared.
		$form.find('[data-template-comparable]').prop('hidden', type === 'text').find('input').prop('disabled', type === 'text');
	}

	// The point select offers the points of the chosen kind only; without a kind there is none, and a point of another
	// kind falls back to any point. A point removed since stays selectable as it is, marked, until another is chosen.
	function showPoint($form) {
		var kind = $form.find('[name="fields[conditionkind]"]').val(), $select = $form.find('[name="fields[conditionkey]"]');
		$select.find('option[data-kind]').each(function () { this.hidden = this.disabled = this.getAttribute('data-kind') !== kind; });
		if ($select.find('option:selected').prop('disabled')) $select.val('');
		$form.find('[data-template-point]').prop('hidden', !kind);
		$select.prop('disabled', !kind);
	}

	function fail($target, response) {
		var message = response && response.responseJSON && response.responseJSON.message ? response.responseJSON.message
			: (response && response.message ? response.message : Dewawi.message('MESSAGES_SAVE_FAILED'));
		$target.text(message).prop('hidden', false);
	}

	function open($root, values) {
		var $form = $root.find('[data-template-form]'), $heading = $form.find('[data-template-heading]'), settitle = $form.find('[name="fields[settitle]"]').val();
		$form[0].reset();
		$form.find('[data-template-point-extra]').remove();
		$form.find('[data-template-error]').prop('hidden', true).text('');
		$form.find('[name="line"]').val(values ? values.id : 0);
		$form.find('[name="fields[ordering]"]').val(values ? values.ordering : $root.attr('data-next'));
		$heading.text($heading.attr(values ? 'data-edit' : 'data-new'));
		if (values) {
			$.each(['title', 'settitle', 'datatype', 'visibility', 'attrkey'], function (_, name) { $form.find('[name="fields[' + name + ']"]').val(values[name]); });
			$form.find('[name="fields[unitcode]"]').val(values.unitcode || '');
			$form.find('[name="fields[conditionkind]"]').val(values.conditionkind || '');
			var $point = $form.find('[name="fields[conditionkey]"]');
			if (values.conditionkey && !$point.find('option').filter(function () { return this.value === values.conditionkey; }).length) {
				$('<option>', {value: values.conditionkey, 'data-kind': values.conditionkind, 'data-template-point-extra': ''})
					.text($point.attr('data-inactive').replace('%title%', function () { return values.conditionTitle || values.conditionkey; })).appendTo($point);
			}
			$point.val(values.conditionkey || '');
			$.each(['multivalue', 'filterable', 'comparable'], function (_, name) { $form.find('[name="fields[' + name + ']"]').prop('checked', !!values[name]); });
			$form.find('[data-template-choices]').val($.map(values.allowed || {}, function (label, key) { return label; }).join('\n'))
				.data('codes', $.map(values.allowed || {}, function (label, key) { return {label: label, code: key}; }));
		} else {
			// A new line belongs to the group of the line before, which is the common case.
			$form.find('[name="fields[settitle]"]').val(settitle);
			$form.find('[data-template-choices]').removeData('codes');
		}
		// A key, once set, stays: the form sends it unchanged and does not offer it.
		$form.find('[data-template-key]').prop('hidden', !!values);
		showType($form, $form.find('[data-template-datatype]').val());
		showPoint($form);
		$root.find('[data-template-panel]').prop('open', true);
		$form.find('[name="fields[title]"]').trigger('focus');
	}

	$(function () {
		var $root = $('[data-template]');
		if (!$root.length) return;
		var $form = $root.find('[data-template-form]');
		showType($form, $form.find('[data-template-datatype]').val());
		showPoint($form);

		$form.on('change', '[data-template-datatype]', function () { showType($form, this.value); });
		$form.on('change', '[name="fields[conditionkind]"]', function () { showPoint($form); });
		$root.find('[data-template-new]').on('click', function (event) {
			if ($root.find('[data-template-panel]').prop('open') && $form.find('[name="line"]').val() === '0') return;
			event.preventDefault();
			open($root, null);
		});
		$form.on('click', '[data-template-cancel]', function () { $root.find('[data-template-panel]').prop('open', false); });
		$form.on('submit', function (event) {
			event.preventDefault();
			var $error = $form.find('[data-template-error]').prop('hidden', true), $button = $form.find('[type="submit"]'), data = $form.serializeArray();
			var $choices = $form.find('[data-template-choices]');
			if (!$choices.prop('disabled')) {
				var known = {};
				$.each($choices.data('codes') || [], function (_, choice) { known[choice.label] = choice.code; });
				$.each($choices.val().split('\n'), function (_, label) {
					label = label.trim();
					if (label !== '') data.push({name: 'fields[allowed][' + (known[label] || code(label)) + ']', value: label});
				});
			}
			$button.prop('disabled', true);
			$.ajax({url: $root.attr('data-url'), type: 'POST', data: $.param(data), dataType: 'json'})
				.done(function (response) {
					if (response && response.ok) { window.location.reload(); return; }
					fail($error, response);
				})
				.fail(function (response) { fail($error, response); })
				.always(function () { $button.prop('disabled', false); });
		});

		$root.on('click', '[data-template-op]', function () {
			var $row = $(this).closest('[data-template-line]'), values = JSON.parse($row.attr('data-values'));
			if ($(this).attr('data-template-op') === 'edit') { open($root, values); return; }
			$.ajax({url: $root.attr('data-url'), type: 'POST', data: {op: 'remove', line: values.id}, dataType: 'json'})
				.done(function (response) { if (response && response.ok) window.location.reload(); else fail($root.find('[data-template-list-error]'), response); })
				.fail(function (response) { fail($root.find('[data-template-list-error]'), response); });
		});
	});
})(jQuery);
