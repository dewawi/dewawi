(function ($) {
	'use strict';

	function cancel($picker) {
		clearTimeout($picker.data('tag-timer'));
		$picker.removeData('tag-timer');
		var pending = $picker.data('tag-search-request');
		if (pending) pending.abort();
		$picker.removeData('tag-search-request');
		$picker.find('[data-tag-search]').val('').attr('aria-expanded', 'false').removeAttr('aria-activedescendant');
		$picker.find('[data-tag-results]').empty().prop('hidden', true);
		$picker.find('[data-tag-status]').text('');
	}

	function status($picker, message) {
		$picker.find('[data-tag-status]').text(message || $picker.attr('data-error'));
	}

	function search($picker) {
		var $input = $picker.find('[data-tag-search]');
		var query = $input.val();
		var pending = $picker.data('tag-search-request');
		if (pending) pending.abort();
		$picker.find('[data-tag-status]').text('');
		$picker.find('[data-tag-results]').empty().prop('hidden', true);
		$input.attr('aria-expanded', 'false').removeAttr('aria-activedescendant');
		var request = $.ajax({url: Dewawi.url($picker.data('module'), 'tag', 'get'), dataType: 'json',
			data: {parentid: $picker.data('parentid'), q: query}, cache: false});
		$picker.data('tag-search-request', request);
		request.done(function (response) {
			if ($input.val() !== query) return;
			if (!response || response.ok !== true || !Array.isArray(response.tags)) { status($picker, response && response.message || $picker.attr('data-search-error')); return; }
			var $results = $picker.find('[data-tag-results]').empty();
			response.tags.forEach(function (tag) {
				var assigned = $picker.find('[data-tag-id]').filter(function () { return Number($(this).attr('data-tag-id')) === tag.id; }).length > 0;
				$('<li>').append($('<button>', {type: 'button', role: 'option', tabindex: -1, 'aria-selected': 'false', 'data-tag-select': tag.id, disabled: assigned})
					.text(tag.title + ' #' + tag.id + (assigned ? ' — ' + $picker.attr('data-assigned-label') : '')).data('tag-title', tag.title)).appendTo($results);
			});
			if (response.canCreate === true) $('<li>').append($('<button>', {type: 'button', role: 'option', tabindex: -1, 'aria-selected': 'false', 'data-tag-create': ''})
				.text($picker.attr('data-create-label').replace('%s', response.title)).data('tag-title', response.title)).appendTo($results);
			$results.find('button').each(function (index) { this.id = $results.attr('id') + '-' + index; });
			$results.prop('hidden', false);
			$input.attr('aria-expanded', 'true');
			if (response.conflict) status($picker, response.conflict);
		});
		request.fail(function (xhr, reason) { if (reason !== 'abort') status($picker, xhr.responseJSON && xhr.responseJSON.message || $picker.attr('data-search-error')); });
	}

	$(document).on('input focus', '[data-tag-search]', function () {
		var $picker = $(this).closest('[data-tag-picker]');
		clearTimeout($picker.data('tag-timer'));
		$(this).attr('aria-expanded', 'false').removeAttr('aria-activedescendant');
		$picker.find('[data-tag-results]').empty().prop('hidden', true);
		$picker.data('tag-timer', setTimeout(function () { $picker.removeData('tag-timer'); search($picker); }, 180));
	});
	$(document).on('keydown', '[data-tag-search]', function (event) {
		var $picker = $(this).closest('[data-tag-picker]');
		var $input = $(this);
		if (event.key === 'Escape') { event.preventDefault(); event.stopPropagation(); cancel($picker); return; }
		if (event.key === 'Enter') {
			event.preventDefault();
			var active = document.getElementById($input.attr('aria-activedescendant'));
			if (active && !active.disabled) $(active).trigger('click');
			return;
		}
		if (event.key !== 'ArrowDown' && event.key !== 'ArrowUp') return;
		event.preventDefault();
		var $buttons = $picker.find('[data-tag-results] button:enabled');
		var index = $buttons.index(document.getElementById($input.attr('aria-activedescendant')));
		index = (index + (event.key === 'ArrowDown' ? 1 : -1) + $buttons.length) % $buttons.length;
		$buttons.removeClass('is-active').attr('aria-selected', 'false');
		if ($buttons.length) { $buttons.eq(index).addClass('is-active').attr('aria-selected', 'true'); $input.attr('aria-activedescendant', $buttons[index].id); $buttons[index].scrollIntoView({block: 'nearest'}); }
	});
	$(document).on('click', '[data-tag-cancel]', function () { cancel($(this).closest('[data-tag-picker]')); });
	$(document).on('click', '[data-tag-select], [data-tag-create], [data-tag-remove]', function () {
		var $button = $(this), $picker = $button.closest('[data-tag-picker]');
		if ($picker.data('tag-writing')) return;
		$picker.data('tag-writing', true).attr('aria-busy', 'true');
		$button.prop('disabled', true);
		var remove = $button.is('[data-tag-remove]');
		var $tag = $button.closest('[data-assignment-id]');
		var data = remove ? {ids: [Number($tag.attr('data-assignment-id'))]} : {parentid: $picker.data('parentid')};
		if (!remove) {
			if ($button.is('[data-tag-create]')) { data.title = $button.data('tag-title'); data.confirm = '1'; }
			else data.tagid = Number($button.attr('data-tag-select'));
		}
		$.ajax({type: 'POST', url: Dewawi.url($picker.data('module'), 'tag', remove ? 'delete' : 'add'), data: data, dataType: 'json'})
			.done(function (response) {
				var valid = response && response.ok === true && (remove ? Array.isArray(response.deletedIds) && response.deletedIds.indexOf(data.ids[0]) !== -1
					: Number(response.id) > 0 && Number(response.tagid) > 0 && Number(response.parentid) === Number(data.parentid) && typeof response.title === 'string');
				if (!valid) { status($picker, response && response.message); return; }
				if (remove) $tag.remove();
				else {
					if (!$picker.find('[data-tag-id]').filter(function () { return Number($(this).attr('data-tag-id')) === Number(response.tagid); }).length) {
						var $chip = $('<span>', {'class': 'dw-tag-picker__tag', 'data-assignment-id': response.id, 'data-tag-id': response.tagid}).append($('<span>').text(response.title));
						if ($picker.attr('data-remove') === '1') $chip.append($picker.find('[data-tag-remove-template]')[0].content.cloneNode(true));
						$picker.find('[data-tag-assigned]').append($chip);
					}
					cancel($picker);
				}
			})
			.fail(function (xhr) { status($picker, xhr.responseJSON && xhr.responseJSON.message); })
			.always(function () { $picker.removeData('tag-writing').attr('aria-busy', 'false'); $button.prop('disabled', false); });
	});
	$(document).on('input', '[data-tag-filter-search]', function () {
		var query = this.value.normalize('NFC').toLocaleLowerCase();
		$(this).closest('[data-tag-filter]').find('li').each(function () { this.hidden = $(this).text().normalize('NFC').toLocaleLowerCase().indexOf(query) === -1; });
	});
})(jQuery);
