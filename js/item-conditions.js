// Reference conditions (item/condition.phtml): one form creates a condition, changes an unused one or starts a new
// revision; a used revision moves its values to the newest revision only after a preview of what moves. Every answer
// of the server is JSON; a saved change reloads the list.
(function ($) {
	function showKind($form, kind) {
		$form.find('[data-condition-parameters]').each(function () {
			var active = this.getAttribute('data-condition-parameters') === kind;
			this.hidden = !active;
			this.disabled = !active;
		});
	}

	function fail($target, response) {
		var message = response && response.responseJSON && response.responseJSON.message ? response.responseJSON.message
			: (response && response.message ? response.message : Dewawi.message('MESSAGES_SAVE_FAILED'));
		$target.text(message).prop('hidden', false);
	}

	function post($root, data) {
		return $.ajax({url: $root.attr('data-url'), type: 'POST', data: data, dataType: 'json'});
	}

	// The form in one of its three modes, filled from a row (update, revise) or empty (create).
	function open($root, op, values) {
		var $panel = $root.find('[data-condition-panel]'), $form = $root.find('[data-condition-form]'), $heading = $form.find('[data-condition-heading]');
		$form[0].reset();
		$form.find('[data-condition-error]').prop('hidden', true).text('');
		$form.find('[name="op"]').val(op);
		$form.find('[name="id"]').val(values ? values.id : '');
		$heading.text($heading.attr('data-' + (op === 'create' ? 'new' : op)));
		if (values) {
			$form.find('[name="kind"]').val(values.kind);
			$form.find('[name="title"]').val(values.title);
			$form.find('[name="basis"]').val(values.basis);
			$form.find('[name="conditionkey"]').val(op === 'update' ? values.conditionkey : '');
		}
		// A new revision keeps kind and key of its condition, and so does a change once the key has further revisions.
		var fixed = op === 'revise' || (op === 'update' && values.fixed);
		$form.find('[name="kind"]').prop('disabled', fixed);
		$form.find('.dw-item-catalog__key').prop('hidden', fixed);
		var kind = $form.find('[name="kind"]').val();
		showKind($form, kind);
		if (values) {
			$form.find('[data-condition-parameters="' + kind + '"] [data-parameter]').each(function () {
				var value = values.parameters[this.getAttribute('data-parameter')];
				$(this).val(value === undefined || value === null ? '' : String(value));
			});
		}
		$panel.prop('open', true);
		$form.find('[name="title"]').trigger('focus');
	}

	$(function () {
		var $root = $('[data-conditions]');
		if (!$root.length) return;
		var $form = $root.find('[data-condition-form]'), $switch = $root.find('[data-condition-switch]');
		showKind($form, $form.find('[name="kind"]').val());

		$form.on('change', '[data-condition-kind]', function () { showKind($form, this.value); });
		$root.find('[data-condition-new]').on('click', function (event) {
			// The summary opens an empty form; a form already open for a row starts over as a new condition.
			if ($root.find('[data-condition-panel]').prop('open') && $form.find('[name="op"]').val() === 'create') return;
			event.preventDefault();
			open($root, 'create', null);
		});
		$form.on('click', '[data-condition-cancel]', function () {
			$root.find('[data-condition-panel]').prop('open', false);
		});
		$form.on('submit', function (event) {
			event.preventDefault();
			var $error = $form.find('[data-condition-error]').prop('hidden', true), $button = $form.find('[type="submit"]');
			$button.prop('disabled', true);
			// A fixed kind is shown disabled, which leaves it out of the form; the change still names it.
			var $kind = $form.find('[name="kind"]'), data = $form.serialize() + ($kind.prop('disabled') ? '&' + $.param({kind: $kind.val()}) : '');
			post($root, data)
				.done(function (response) {
					if (response && response.ok) { window.location.reload(); return; }
					fail($error, response);
				})
				.fail(function (response) { fail($error, response); })
				.always(function () { $button.prop('disabled', false); });
		});

		$root.on('click', '[data-condition-op]', function () {
			var $button = $(this), $row = $button.closest('[data-condition]'), op = $button.attr('data-condition-op'), values = JSON.parse($row.attr('data-values'));
			if (op === 'update' || op === 'revise') { open($root, op, values); return; }
			var $message = $switch.find('[data-condition-switch-text]');
			if (op === 'remove') {
				post($root, {op: 'remove', id: values.id})
					.done(function (response) { if (response && response.ok) window.location.reload(); })
					.fail(function (response) { $switch.prop('hidden', false).find('ul').empty(); $switch.find('[data-condition-switch-confirm]').prop('hidden', true); fail($message, response); });
				return;
			}
			// Preview first: how many values in which items move; the switch sends that count back.
			post($root, {op: 'preview', id: values.id, to: $button.attr('data-to')})
				.done(function (response) {
					var preview = response.preview, $items = $switch.find('[data-condition-switch-items]').empty();
					$message.text($message.attr('data-template').replace('%count%', preview.count).replace('%items%', preview.items.length).replace('%revision%', preview.to.revision));
					$.each(preview.items, function (_, item) { $('<li>').text(item.sku + ' ' + item.title + ' (' + item.attributes + ')').appendTo($items); });
					$switch.find('[data-condition-switch-confirm]').prop('hidden', false).data('switch', {op: 'switch', id: values.id, to: preview.to.id, expected: preview.count});
					$switch.prop('hidden', false);
					$switch.find('[data-condition-switch-confirm]').trigger('focus');
				})
				.fail(function (response) { $switch.prop('hidden', false).find('ul').empty(); $switch.find('[data-condition-switch-confirm]').prop('hidden', true); fail($message, response); });
		});
		$switch.on('click', '[data-condition-switch-confirm]', function () {
			var $button = $(this).prop('disabled', true);
			post($root, $button.data('switch'))
				.done(function (response) { if (response && response.ok) window.location.reload(); })
				.fail(function (response) { fail($switch.find('[data-condition-switch-text]'), response); $button.prop('hidden', true); })
				.always(function () { $button.prop('disabled', false); });
		});
		$switch.on('click', '[data-condition-switch-cancel]', function () { $switch.prop('hidden', true); });
	});
})(jQuery);
