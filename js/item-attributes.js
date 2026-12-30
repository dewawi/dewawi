// Comparison and visibility settings of the attributes on the item page (item/attributes.phtml): each select saves its
// field at once, under the item lock, and the answer shows per channel whether the attribute appears and why.
(function ($) {
	function saved($select) {
		return $select.find('option').filter(function () { return this.defaultSelected; }).val() || '';
	}

	function keep($select, value) {
		$select.find('option').each(function () { this.defaultSelected = this.value === value; });
		$select.val(value);
	}

	// Origin and check of an attribute: the badges by the value, the line who checked it when, and which action fits.
	function renderReview($root, review) {
		var $item = $root.find('[data-attribute="' + review.id + '"]'), $text = $item.find('[data-review-text]');
		$item.find('[data-review-badge]').each(function () { this.hidden = this.getAttribute('data-review-badge') !== review.reviewState; });
		$text.text(!review.reviewedAt ? $text.attr('data-none')
			: $text.attr(review.reviewState === 'changed' ? 'data-changed' : 'data-checked').replace('%date%', function () { return review.reviewedAtText; }).replace('%user%', function () { return review.reviewedBy; }));
		$item.find('[data-review="mark"]').prop('hidden', review.reviewState === 'checked');
		$item.find('[data-review="unmark"]').prop('hidden', !review.reviewedAt);
	}

	function render($root, attribute) {
		var $item = $root.find('[data-attribute="' + attribute.id + '"]');
		$item.find('[data-attribute-summary]').text(attribute.summary);
		var $channels = $item.find('[data-attribute-channels]').empty();
		$.each(attribute.channels, function (_, channel) {
			var $entry = $('<li>').appendTo($channels);
			$('<span>', {'class': 'dw-item-attribute__channel'}).text(channel.label).appendTo($entry);
			$('<span>', {'class': 'dw-badge dw-badge--' + (channel.visible ? 'released' : 'default')}).text($root.attr(channel.visible ? 'data-shown' : 'data-hidden')).appendTo($entry);
			if (attribute.reason === null) $('<span>', {'class': 'dw-item-attribute__channel-reason'}).text(channel.reason).appendTo($entry);
		});
		keep($item.find('[data-attribute-field="datatype"]'), attribute.datatype || '');
		keep($item.find('[data-attribute-field="visibility"]'), attribute.visibility || '');
		keep($item.find('[data-attribute-field="unitcode"]'), attribute.unitcode || '');
		// A unit belongs to numbers; a unit already stored stays visible whatever the type.
		$item.find('[data-attribute-unit]').prop('hidden', attribute.datatype !== 'number' && !attribute.unitcode);
		$item.find('[data-attribute-unit-hint]').prop('hidden', !attribute.unitHint);
		// The unit the display text names, with the symbol the unit select shows for it; for a value without a type it stands
		// at the type, as taking it over also makes the value a number.
		var $suggestion = $item.find('[data-attribute-unit-suggestion]').prop('hidden', !attribute.unitSuggestion);
		if (attribute.unitSuggestion) {
			var $text = $suggestion.find('[data-attribute-unit-suggestion-text]'), symbol = $item.find('[data-attribute-field="unitcode"] option').filter(function () { return this.value === attribute.unitSuggestion; }).text();
			$text.text($text.attr(attribute.unitSuggestionNumber ? 'data-template-number' : 'data-template').replace('%unit%', function () { return symbol; }));
			$suggestion.find('[data-attribute-unit-apply]').val(attribute.unitSuggestion);
			$suggestion.appendTo($item.find(attribute.unitSuggestionNumber ? '[data-attribute-field="datatype"]' : '[data-attribute-field="unitcode"]').closest('.dw-field'));
		}
		// A reference condition and a source need the key; the source select exists only with the right to see technical data.
		$item.find('[data-attribute-condition], [data-attribute-source]').prop('hidden', attribute.attrkey === null);
		keep($item.find('[data-attribute-field="conditionid"]'), attribute.condition ? String(attribute.condition.id) : '');
		keep($item.find('[data-attribute-field="sourcedatasetid"]'), attribute.source && attribute.source.id !== null ? String(attribute.source.id) : '');
		$item.find('[data-attribute-source-withdrawn]').prop('hidden', !(attribute.source && attribute.source.withdrawn));
		// Without a unit text of its own, the value shows the symbol of the chosen unit, as item/attributes.phtml does.
		$item.find('[data-attribute-value]').text(attribute.description !== '' ? attribute.description : (attribute.value + ' ' + (attribute.uom !== '' ? attribute.uom : attribute.unitSymbol)).trim());
		$item.find('[data-attribute-datatype-hint]').prop('hidden', !attribute.suggestedDatatype || !!(attribute.unitSuggestion && attribute.unitSuggestionNumber));
		renderReview($root, attribute);
		// Titles in further languages need the key: with one set, the fields show the key's translations (VM-187).
		var $titles = $item.find('[data-attribute-titles]');
		if ($titles.length) {
			$titles.find('[data-attribute-titles-fields]').prop('hidden', attribute.attrkey === null);
			$titles.find('[data-attribute-titles-none]').prop('hidden', attribute.attrkey !== null);
			$titles.find('input[data-attribute-title]').each(function () {
				this.setAttribute('data-title-name', attribute.attrkey || '');
				if (this !== document.activeElement) this.value = (attribute.titleTexts || {})[this.getAttribute('data-attribute-title')] || '';
			});
			var $hint = $titles.find('[data-attribute-titles-key]');
			$hint.text(attribute.attrkey === null ? '' : $hint.attr('data-template').replace('%key%', function () { return attribute.attrkey; }));
		}
		// A key, once set, stays: the select gives way to the key as text.
		var $key = $item.find('[data-attribute-key]');
		if (attribute.attrkey !== null && $key.find('select').length) {
			var focused = $.contains($key[0], document.activeElement), label = $key.find('label').text();
			var $text = $('<span>', {'class': 'dw-item-attribute__key', tabindex: '-1'}).text(attribute.attrkey + (attribute.instancekey !== null ? ' (' + attribute.instancekey + ')' : ''));
			$key.empty().append($('<span>', {'class': 'dw-label'}).text(label), $text);
			// The focus stays at the key, so the keyboard and screen readers continue where the select was.
			if (focused) $text.trigger('focus');
		}
	}

	$(document).on('change', '[data-attribute-settings] select[data-attribute-field], [data-attribute-settings] select[data-attribute-group]', function () {
		var $select = $(this), $root = $select.closest('[data-attribute-settings]'), previous = saved($select), value = $select.val();
		var data = $select.is('[data-attribute-group]') ? {group: $select.attr('data-attribute-group'), value: value}
			: {attribute: $select.closest('[data-attribute]').attr('data-attribute'), field: $select.attr('data-attribute-field'), value: value};
		// The select keeps the focus while it saves; only the answer to its latest change counts.
		var request = ($select.data('dw-attribute-request') || 0) + 1;
		clearFieldState($select);
		$select.data('dw-attribute-request', request).attr('aria-busy', 'true');
		$.ajax({url: $root.attr('data-url'), type: 'POST', data: data, dataType: 'json'})
			.done(function (response) {
				if ($select.data('dw-attribute-request') !== request) return;
				if (!response || !response.ok) {
					keep($select, previous);
					markFieldError($select, response && response.message ? response.message : Dewawi.message('MESSAGES_SAVE_FAILED'));
					return;
				}
				if (response.group) {
					keep($select, response.group.visibility || '');
					$.each(response.group.attributes, function (_, attribute) { render($root, attribute); });
				} else {
					render($root, response.attribute);
				}
				// The key select is replaced by text once a key is set; the other fields show that they were saved.
				if ($.contains(document, $select[0])) markFieldSaved($select);
			})
			.fail(function () {
				if ($select.data('dw-attribute-request') !== request) return;
				keep($select, previous);
				markFieldError($select, Dewawi.message('MESSAGES_SAVE_FAILED'));
			})
			.always(function () { if ($select.data('dw-attribute-request') === request) $select.removeAttr('aria-busy'); });
	});

	// A title in a further language saves when its field is left (VM-187). It belongs to the key or the group title, so
	// every field of the page for the same key or group title and language shows the saved text.
	$(document).on('change', '[data-attribute-settings] input[data-attribute-title], [data-attribute-settings] input[data-group-title]', function () {
		var $input = $(this), $root = $input.closest('[data-attribute-settings]'), group = $input.is('[data-group-title]');
		var marker = group ? 'data-group-title' : 'data-attribute-title', language = $input.attr(marker), name = $input.attr('data-title-name');
		var data = {op: 'title', language: language, value: $input.val()};
		if (group) data.group = $input.closest('[data-group]').attr('data-group');
		else data.attribute = $input.closest('[data-attribute]').attr('data-attribute');
		var request = ($input.data('dw-attribute-request') || 0) + 1;
		clearFieldState($input);
		$input.data('dw-attribute-request', request).attr('aria-busy', 'true');
		$.ajax({url: $root.attr('data-url'), type: 'POST', data: data, dataType: 'json'})
			.done(function (response) {
				if ($input.data('dw-attribute-request') !== request) return;
				if (!response || !response.ok) {
					markFieldError($input, response && response.message ? response.message : Dewawi.message('MESSAGES_SAVE_FAILED'));
					return;
				}
				$root.find('input[' + marker + ']').filter(function () { return this.getAttribute(marker) === language && this.getAttribute('data-title-name') === name; })
					.val((response.titles || {})[language] || '');
				markFieldSaved($input);
			})
			.fail(function () {
				if ($input.data('dw-attribute-request') === request) markFieldError($input, Dewawi.message('MESSAGES_SAVE_FAILED'));
			})
			.always(function () { if ($input.data('dw-attribute-request') === request) $input.removeAttr('aria-busy'); });
	});

	// Taking over the suggested unit saves it, and for a value without a type also the type number, in one step; the server
	// takes only the suggestion it would make now. The focus then moves to the unit select, as the suggestion disappears.
	$(document).on('click', '[data-attribute-settings] [data-attribute-unit-apply]', function () {
		var $button = $(this), $root = $button.closest('[data-attribute-settings]'), $item = $button.closest('[data-attribute]');
		if ($button.attr('aria-busy')) return;
		clearFieldState($button);
		$button.attr('aria-busy', 'true');
		$.ajax({url: $root.attr('data-url'), type: 'POST', data: {attribute: $item.attr('data-attribute'), field: 'unitsuggestion', value: $button.val()}, dataType: 'json'})
			.done(function (response) {
				if (!response || !response.ok) {
					markFieldError($button, response && response.message ? response.message : Dewawi.message('MESSAGES_SAVE_FAILED'));
					return;
				}
				render($root, response.attribute);
				$item.find('[data-attribute-field="unitcode"]').trigger('focus');
			})
			.fail(function (xhr) {
				markFieldError($button, xhr.responseJSON && xhr.responseJSON.message ? xhr.responseJSON.message : Dewawi.message('MESSAGES_SAVE_FAILED'));
			})
			.always(function () { $button.removeAttr('aria-busy'); });
	});

	// A missing value of the group's template: an entered value is added as a new attribute of the item; the line then
	// shows the value as taken over, and the count of gaps goes down.
	$(document).on('change', '[data-attribute-template] [data-template-value]', function () {
		var $field = $(this), value = String($field.val() || '').trim(), $line = $field.closest('[data-template-line]');
		var $root = $field.closest('[data-attribute-settings]'), $gaps = $field.closest('[data-attribute-template]').find('[data-template-gaps]');
		clearFieldState($field);
		if (value === '' || $field.attr('aria-busy')) return;
		$field.attr('aria-busy', 'true');
		$.ajax({url: $root.attr('data-url'), type: 'POST', data: {op: 'add', line: $line.attr('data-template-line'), value: value}, dataType: 'json'})
			.done(function (response) {
				if (!response || !response.ok) {
					markFieldError($field, response && response.message ? response.message : Dewawi.message('MESSAGES_SAVE_FAILED'));
					return;
				}
				var attribute = response.attribute, shown = attribute.description !== '' ? attribute.description : (attribute.value + ' ' + (attribute.uom !== '' ? attribute.uom : attribute.unitSymbol)).trim();
				$field.closest('[data-template-line]').find('.dw-item-template__input').empty().append(
					$('<span>', {'class': 'dw-item-template__value', tabindex: '-1'}).text(shown),
					$('<span>', {'class': 'dw-badge dw-badge--released'}).text($gaps.attr('data-added'))).find('.dw-item-template__value').trigger('focus');
				var count = Math.max(0, parseInt($gaps.attr('data-count'), 10) - 1);
				$gaps.attr('data-count', count).text(count ? $gaps.attr('data-open').replace('%gaps%', count) : $gaps.attr('data-done'));
			})
			.fail(function (xhr) {
				markFieldError($field, xhr.responseJSON && xhr.responseJSON.message ? xhr.responseJSON.message : Dewawi.message('MESSAGES_SAVE_FAILED'));
			})
			.always(function () { $field.removeAttr('aria-busy'); });
	});

	// A link to the attributes (#tabattributes, for example from an import result) leads to the first value still to check.
	// A link may name where it leads (?attributes=template|unit|conflict, from the check of the item list): the gaps of the
	// template, the first value without its unit or the first value in a contradiction; otherwise the first value to check.
	$(document).on('dewawi:tab-linked', '#tabattributes', function () {
		var url = new URL(location.href), target = url.searchParams.get('attributes'), $tab = $(this), $item, $focus;
		if (target !== null) {
			url.searchParams.delete('attributes');
			history.replaceState(history.state, '', url.pathname + url.search + url.hash);
		}
		var shown = function () { return this.getClientRects().length > 0; };
		if (target === 'template') {
			$item = $tab.find('[data-attribute-template]').first().prop('open', true);
			$focus = $item.find('[data-template-line] [data-template-value]').filter(shown);
		} else if (target === 'unit' || target === 'conflict') {
			$item = $tab.find('[data-attribute-check~="' + target + '"]').first();
			$item.find('details').first().prop('open', true);
			// A value that is no number yet has no unit field: then its unit suggestion or else its data type comes first.
			$focus = $();
			if (target === 'unit') $.each(['[data-attribute-field="unitcode"]', '[data-attribute-unit-apply]', '[data-attribute-field="datatype"]'], function (_, selector) {
				$focus = $item.find(selector).filter(shown);
				return !$focus.length;
			});
		} else {
			$item = $tab.find('[data-review-badge]:not([hidden])').first().closest('[data-attribute]');
			$item.find('details').first().prop('open', true);
			$focus = $item.find('[data-review="mark"]:not([hidden])');
		}
		if (!$item.length) return;
		($focus.length ? $focus : $item.find('summary')).first().trigger('focus');
	});

	// Marking a value as checked stores who checked which state; taking the check back is offered at once in its place.
	$(document).on('click', '[data-attribute-settings] [data-review]', function () {
		var $button = $(this), $root = $button.closest('[data-attribute-settings]'), $item = $button.closest('[data-attribute]'), action = $button.attr('data-review');
		if ($button.attr('aria-busy')) return;
		clearFieldState($button);
		$button.attr('aria-busy', 'true');
		$.ajax({url: $root.attr('data-review-url'), type: 'POST', data: {id: $root.attr('data-item'), attrid: $item.attr('data-attribute'), do: action}, dataType: 'json'})
			.done(function (response) {
				if (!response || !response.ok) {
					markFieldError($button, response && response.message ? response.message : Dewawi.message('MESSAGES_SAVE_FAILED'));
					return;
				}
				renderReview($root, response.attribute);
				// The focus moves to the action that undoes this one, so the keyboard can take it back at once.
				$item.find('[data-review="' + (action === 'mark' ? 'unmark' : 'mark') + '"]').trigger('focus');
			})
			.fail(function (xhr) {
				markFieldError($button, xhr.responseJSON && xhr.responseJSON.message ? xhr.responseJSON.message : Dewawi.message('MESSAGES_SAVE_FAILED'));
			})
			.always(function () { $button.removeAttr('aria-busy'); });
	});
})(jQuery);
