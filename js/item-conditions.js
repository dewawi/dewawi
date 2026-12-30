// Reference conditions (item/condition.phtml): one form creates a condition, changes an unused one or starts a new
// revision; a used revision moves its values to the newest revision only after a preview of what moves. Every answer
// of the server is JSON; a saved change reloads the list. Marking a revision public or internal saves at once in its row.
// With further languages the same form words a revision in them, alone (texts) or with a change or a new revision.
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

	// How many languages the form words the condition in, beside the heading of its translations.
	function countTexts($form) {
		var languages = {};
		$form.find('[data-condition-text]').each(function () { if (this.value.trim() !== '') languages[this.getAttribute('data-condition-text')] = true; });
		var count = Object.keys(languages).length;
		$form.find('[data-condition-texts-count]').text(count ? '(' + count + ')' : '');
	}

	// The form in one of its four modes, filled from a row (update, revise, texts) or empty (create); texts words a revision
	// in further languages only and leaves everything else as it is.
	function open($root, op, values) {
		var $panel = $root.find('[data-condition-panel]'), $form = $root.find('[data-condition-form]'), $heading = $form.find('[data-condition-heading]'), texts = op === 'texts';
		$form[0].reset();
		$form.find('[data-condition-error]').prop('hidden', true).text('');
		$form.find('[name="op"]').val(op);
		$form.find('[name="id"]').val(values ? values.id : '');
		$heading.text($heading.attr('data-' + (op === 'create' ? 'new' : op)).replace('%title%', function () { return values ? values.title : ''; }));
		$form.find('[data-condition-main]').prop('hidden', texts).find(':input').prop('disabled', texts);
		$form.find('[data-condition-text]').each(function () {
			var text = values && values.texts && values.texts[this.getAttribute('data-condition-text')];
			$(this).val(text && text[this.getAttribute('data-field')] ? text[this.getAttribute('data-field')] : '');
		});
		$form.find('[data-condition-texts]').prop('open', texts);
		countTexts($form);
		if (values) {
			$form.find('[name="kind"]').val(values.kind);
			$form.find('[name="title"]').val(values.title);
			$form.find('[name="basis"]').val(values.basis);
			$form.find('[name="conditionkey"]').val(op === 'update' ? values.conditionkey : '');
		}
		// A new revision keeps kind and key of its condition, and so does a change once the key has further revisions.
		var fixed = texts || op === 'revise' || (op === 'update' && values.fixed);
		$form.find('[name="kind"]').prop('disabled', fixed);
		$form.find('.dw-item-catalog__key').prop('hidden', fixed);
		var kind = $form.find('[name="kind"]').val();
		showKind($form, texts ? '' : kind);
		if (values) {
			$form.find('[data-condition-parameters="' + kind + '"] [data-parameter]').each(function () {
				var value = values.parameters[this.getAttribute('data-parameter')];
				$(this).val(value === undefined || value === null ? '' : String(value));
			});
		}
		$panel.prop('open', true);
		$form.find(texts ? '[data-condition-text]' : '[name="title"]').first().trigger('focus');
	}

	// The newest revision of a key names the older revision that is still public while it is internal itself.
	function showPublicOlder($root, key) {
		var $rows = $root.find('[data-condition]').filter(function () { return this.getAttribute('data-condition-key') === key; }), revision = 0;
		$rows.each(function () { if ($(this).find('[data-condition-publish]').prop('checked')) revision = Math.max(revision, +this.getAttribute('data-revision')); });
		$rows.not('.dw-item-catalog__older').each(function () {
			var $hint = $(this).find('[data-condition-public-older]'), show = revision > 0 && !$(this).find('[data-condition-publish]').prop('checked');
			$hint.text(show ? $hint.attr('data-template').replace('%revision%', revision) : '').prop('hidden', !show);
		});
	}

	$(function () {
		var $root = $('[data-conditions]');
		if (!$root.length) return;
		var $form = $root.find('[data-condition-form]'), $switch = $root.find('[data-condition-switch]');
		showKind($form, $form.find('[name="kind"]').val());

		$form.on('change', '[data-condition-kind]', function () { showKind($form, this.value); });
		$form.on('input', '[data-condition-text]', function () { countTexts($form); });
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
				.fail(function (response) {
					fail($error, response);
					// A refusal may concern a translation: show them when the form words the condition in further languages.
					if ($form.find('[data-condition-texts-count]').text() !== '') $form.find('[data-condition-texts]').prop('open', true);
				})
				.always(function () { $button.prop('disabled', false); });
		});

		$root.on('click', '[data-condition-op]', function () {
			var $button = $(this), $row = $button.closest('[data-condition]'), op = $button.attr('data-condition-op'), values = JSON.parse($row.attr('data-values'));
			if (op === 'update' || op === 'revise' || op === 'texts') { open($root, op, values); return; }
			var $message = $switch.find('[data-condition-switch-text]');
			if (op === 'remove') {
				post($root, {op: 'remove', id: values.id})
					.done(function (response) { if (response && response.ok) window.location.reload(); })
					.fail(function (response) { $switch.prop('hidden', false).find('ul').empty(); $switch.find('[data-condition-switch-confirm], [data-condition-switch-public]').prop('hidden', true); fail($message, response); });
				return;
			}
			// Preview first: how many values in which items move; the switch sends that count back.
			post($root, {op: 'preview', id: values.id, to: $button.attr('data-to')})
				.done(function (response) {
					var preview = response.preview, $items = $switch.find('[data-condition-switch-items]').empty();
					$message.text($message.attr('data-template').replace('%count%', preview.count).replace('%items%', preview.items.length).replace('%revision%', preview.to.revision));
					$.each(preview.items, function (_, item) { $('<li>').text(item.sku + ' ' + item.title + ' (' + item.attributes + ')').appendTo($items); });
					$switch.find('[data-condition-switch-confirm]').prop('hidden', false).data('switch', {op: 'switch', id: values.id, to: preview.to.id, expected: preview.count});
					// Moving values from a public revision to one that is still internal takes them off website and shop: say so.
					var $public = $switch.find('[data-condition-switch-public]'), toPublic = $root.find('[data-condition="' + preview.to.id + '"] [data-condition-publish]').prop('checked');
					$public.text($public.attr('data-template').replace('%revision%', preview.to.revision)).prop('hidden', !($row.find('[data-condition-publish]').prop('checked') && !toPublic));
					$switch.prop('hidden', false);
					$switch.find('[data-condition-switch-confirm]').trigger('focus');
				})
				.fail(function (response) { $switch.prop('hidden', false).find('ul').empty(); $switch.find('[data-condition-switch-confirm], [data-condition-switch-public]').prop('hidden', true); fail($message, response); });
		});
		$switch.on('click', '[data-condition-switch-confirm]', function () {
			var $button = $(this).prop('disabled', true);
			post($root, $button.data('switch'))
				.done(function (response) { if (response && response.ok) window.location.reload(); })
				.fail(function (response) { fail($switch.find('[data-condition-switch-text]'), response); $button.prop('hidden', true); })
				.always(function () { $button.prop('disabled', false); });
		});
		$switch.on('click', '[data-condition-switch-cancel]', function () { $switch.prop('hidden', true); });
		$root.on('change', '[data-condition-publish]', function () {
			var box = this, $row = $(box).closest('[data-condition]'), $status = $row.find('[data-condition-publish-status]').removeClass('is-error').text(''), wanted = box.checked;
			box.disabled = true;
			$row.attr('aria-busy', 'true');
			post($root, {op: 'publish', id: JSON.parse($row.attr('data-values')).id, published: wanted ? 1 : 0})
				.done(function (response) {
					if (!response || !response.ok) { box.checked = !wanted; fail($status.addClass('is-error'), response); return; }
					box.checked = !!response.condition.published;
					$status.text(Dewawi.message('MESSAGES_SAVED'));
				})
				.fail(function (response) { box.checked = !wanted; fail($status.addClass('is-error'), response); })
				.always(function () {
					box.disabled = false;
					$row.removeAttr('aria-busy');
					showPublicOlder($root, $row.attr('data-condition-key'));
				});
		});
	});
})(jQuery);
