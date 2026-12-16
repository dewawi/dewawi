/* Mail module: server discovery for mailbox setup, folder navigation, automatic read marking and the compose editor. Uses the global AJAX CSRF header. */
$(function () {
	var $setup = $('form[data-mail-setup]');
	if ($setup.length) {
		// The setup form is saved only by its button (data-autosave="false"): typing marks unsaved changes, sending it does not warn.
		$setup.on('input change', 'input, select', function () { if (window.Dewawi) Dewawi.setDirty(true); });
		$setup.on('submit', function () { if (window.Dewawi) Dewawi.setDirty(false); });
		var $host = $setup.find('[name=imaphost]'), $address = $setup.find('[name=address]'), $user = $setup.find('[name=imapuser]');
		var $status = $setup.find('[data-mail-discovery]'), manual = $host.val() !== '', lastAddress = $address.val();
		var togglePassword = function () {
			var reuse = $setup.find('[name=reuse]:checked').val() === '1';
			$setup.find('[data-mail-password]').prop('hidden', reuse);
		};
		var discover = function () {
			var address = String($address.val() || '').trim();
			if (manual || !/^[^@\s]+@[^@\s]+\.[^@\s]+$/.test(address)) return;
			$status.text($status.data('busy') || '');
			$.ajax({ url: $setup.data('discover'), type: 'POST', dataType: 'json', data: { type: $setup.find('[name=type]').val(), address: address }, dewawiBackground: true })
				.done(function (result) {
					if (manual || !result.found) { $status.text(result.found ? '' : $status.data('missing')); if (!result.found) $setup.find('[data-mail-server]').prop('open', true); return; }
					$host.val(result.imaphost);
					$setup.find('[name=imapport]').val(result.imapport);
					$setup.find('[name=imapsecurity]').val(result.imapsecurity);
					if ($user.val() === '' || $user.val() === lastAddress) $user.val(result.imapuser);
					var $reuse = $setup.find('[data-mail-reuse]'), $own = $setup.find('[data-mail-own]');
					$reuse.prop('hidden', !result.reuse).find('input').prop('disabled', !result.reuse);
					$own.prop('hidden', !result.reuse);
					if (!result.reuse) $own.find('input').prop('checked', true);
					else if (!$setup.find('[name=password]').val()) $reuse.find('input').prop('checked', true);
					togglePassword();
					$status.text(result.oauth ? $status.data('oauth') : $status.data('found').replace('%s', result.imaphost));
				})
				.fail(function () { $status.text($status.data('missing')); });
		};
		$host.on('input', function () { manual = $host.val() !== ''; });
		$address.on('change', function () { if (!manual) discover(); lastAddress = $address.val(); });
		$setup.on('change', '[name=reuse]', togglePassword);
		togglePassword();
		discover();
	}

	// Self-assignment to a shared mailbox needs the explicit confirmation shown next to the selection.
	$('select[data-mail-self]').each(function () {
		var $select = $(this), $confirm = $select.closest('form').find('[data-mail-self-confirm]');
		var update = function () { $confirm.prop('hidden', $select.val() !== String($select.data('mail-self'))); };
		$select.on('change', update);
		update();
	});

	// Folder tree: branches without the selected folder start collapsed; without scripts every folder stays visible.
	$('.dw-mail-tree__toggle').each(function () {
		var $toggle = $(this), $list = $('#' + $toggle.attr('aria-controls'));
		var open = $list.find('.is-active').length > 0;
		$toggle.prop('hidden', false).attr('aria-expanded', open ? 'true' : 'false');
		$list.prop('hidden', !open);
		$toggle.on('click', function () {
			var expand = $toggle.attr('aria-expanded') !== 'true';
			$toggle.attr('aria-expanded', expand ? 'true' : 'false');
			$list.prop('hidden', !expand);
		});
	});
	// The folder panel is a collapsible list on small screens only; it starts closed there.
	var $nav = $('[data-mail-nav]'), small = window.matchMedia('(max-width: 767px)');
	if ($nav.length) {
		if (small.matches) $nav.prop('open', false);
		$nav.children('summary').on('click', function (event) { if (!small.matches) event.preventDefault(); });
	}

	// Opening a message marks it read through a POST; the GET request itself changes nothing.
	var $read = $('form[data-mail-autoread]');
	if ($read.length) {
		$.ajax({ url: $read.attr('action'), type: 'POST', data: $read.serialize(), dewawiBackground: true }).done(function () {
			$read.prop('hidden', true);
			$('form[data-mail-unread]').prop('hidden', false);
		});
	}
	// Compose: the draft is saved a moment after the author's last change (never before one), each save names the revision
	// it replaces; a newer state elsewhere (second window) stops saving instead of overwriting it.
	var $compose = $('form[data-mail-compose]');
	if ($compose.length) {
		var form = $compose[0], $state = $('[data-mail-save-state]'), timer = null, saving = null, dirty = false, stopped = false, sent = false;
		var editor = function () { return window.tinymce ? tinymce.get('mail-body') : null; };
		var field = function (name) { return $compose.find('[name="' + name + '"]'); };
		var show = function (key) { $state.text($compose.data('state-' + key) || ''); };
		var data = function () {
			var ed = editor();
			if (ed && ed._dewawiEdited) form.elements.body.value = ed.getContent();
			return $compose.find(':input').not('[type=file],[type=submit],button').serialize();
		};
		var save = function () {
			clearTimeout(timer);
			if (!dirty || stopped) return saving || $.Deferred().resolve().promise();
			if (saving) return saving.then(save);
			dirty = false;
			show('saving');
			saving = $.ajax({ url: $compose.data('save'), type: 'POST', dataType: 'json', data: data(), dewawiBackground: true }).then(function (result) {
				saving = null;
				if (!result.id) { show('unsaved'); return; }
				var created = field('id').val() === '0';
				field('id').val(result.id);
				field('revision').val(result.revision);
				if (created && window.history.replaceState) window.history.replaceState(null, '', String($compose.data('edit')).replace('__ID__', result.id));
				var ed = editor();
				if (ed && !dirty) DewawiEditor.acknowledge(form.elements.body, ed.getContent());
				if (!dirty && window.Dewawi) Dewawi.setDirty(false);
				show(dirty ? 'unsaved' : 'saved');
			}, function (xhr) {
				saving = null;
				dirty = true;
				var result = xhr.responseJSON || {};
				if (xhr.status === 409 || xhr.status === 410) { stopped = true; $('[data-mail-conflict]').prop('hidden', false); $state.text(''); return; }
				$state.text(result.message || $compose.data('state-failed'));
			});
			return saving;
		};
		var change = function () {
			if (stopped || sent) return;
			dirty = true;
			if (window.Dewawi) Dewawi.setDirty(true);
			show('unsaved');
			clearTimeout(timer);
			timer = setTimeout(save, 2000);
		};
		$compose.on('input change', 'input:not([type=file]), select, textarea', change);
		// The editor marks its field when the author changes the text (js/editor.js).
		new MutationObserver(change).observe(form.elements.body, { attributes: true, attributeFilter: ['data-autosave-unsaved'] });
		// Changing the sender replaces its signature, never adds a second one.
		$compose.on('change', '[data-mail-identity]', function () {
			var signature = $(this).find(':selected').data('signature') || '', ed = editor();
			var html = (new DOMParser().parseFromString(signature, 'text/html').body.querySelector('.dw-signature') || {}).outerHTML || '';
			if (ed) {
				var node = ed.dom.select('div.dw-signature')[0];
				if (node) ed.dom.setOuterHTML(node, html); else ed.setContent(ed.getContent() + html);
				ed._dewawiEdited = true;
			} else {
				// An inert document: nothing of the draft is loaded or run while the signature is replaced.
				var body = new DOMParser().parseFromString(form.elements.body.value, 'text/html').body, signature = body.querySelector(':scope > div.dw-signature');
				if (signature) signature.outerHTML = html; else body.insertAdjacentHTML('beforeend', html);
				form.elements.body.value = body.innerHTML;
			}
			change();
		});
		// Assignments only with a sender whose copy may carry them (not with the send permission alone); the hint says why.
		$compose.on('change', '[data-mail-identity]', function () {
			var locked = $(this).find(':selected').data('mail-link') === 0;
			$compose.find('[name="targets[]"]').prop('disabled', locked);
			$compose.find('[data-mail-targets-locked]').prop('hidden', !locked);
		});
		// Recipient suggestions from visible contacts for the address being typed (after the last separator).
		var $suggest = $('[data-mail-suggest]'), lookup = null, target = null;
		$compose.on('input', '[data-mail-recipients]', function () {
			target = this;
			var term = this.value.split(/[,;]/).pop().trim();
			clearTimeout(lookup);
			if (term.length < 2) { $suggest.prop('hidden', true).empty(); return; }
			lookup = setTimeout(function () {
				$.ajax({ url: $compose.data('contacts'), type: 'POST', dataType: 'json', data: { q: term }, dewawiBackground: true }).done(function (result) {
					$suggest.empty();
					$.each(result.contacts || [], function (index, contact) {
						$('<li>').append($('<button type="button" class="dw-mail-suggest__item">').attr('data-address', contact.address)
							.text((contact.name ? contact.name + ' ' : '') + '<' + contact.address + '>' + (contact.number ? ' · ' + contact.number : ''))).appendTo($suggest);
					});
					$suggest.prop('hidden', !$suggest.children().length);
				});
			}, 250);
		});
		$suggest.on('click', 'button', function () {
			if (!target) return;
			var parts = target.value.split(/([,;])/);
			parts[parts.length - 1] = (parts.length > 1 ? ' ' : '') + $(this).data('address');
			target.value = parts.join('') + ', ';
			$suggest.prop('hidden', true).empty();
			$(target).trigger('change').focus();
		});
		// Suppression hints for the shown addresses, asked a moment after a change; only the answer to the latest question
		// is shown, so a slower earlier answer never replaces a newer one.
		var hintTimer = null, hintSequence = 0;
		$compose.on('input change', '[data-mail-recipients]', function () {
			clearTimeout(hintTimer);
			var sequence = ++hintSequence;
			hintTimer = setTimeout(function () {
				$.ajax({ url: $compose.data('hints'), type: 'POST', dataType: 'json', dewawiBackground: true,
					data: { recipients: field('recipients').val(), cc: field('cc').val(), bcc: field('bcc').val() } }).done(function (result) {
					if (sequence !== hintSequence) return;
					$compose.find('[data-mail-hints]').each(function () {
						var $list = $(this).empty(), name = $list.data('mail-hints');
						$.each(result.hints || [], function (index, hint) {
							if (hint.field === name) $('<li>').addClass('dw-mail-hint dw-mail-hint--' + hint.state).text(hint.address + ': ' + hint.text).appendTo($list);
						});
						$list.prop('hidden', !$list.children().length);
					});
				});
			}, 400);
		});
		// A chosen file is attached right away.
		$compose.on('change', '[data-mail-file]', function () { if (this.files && this.files.length) $compose.find('[data-mail-upload]').trigger('click'); });
		// Every button submits the shown state after the running save; sending is submitted once.
		$compose.on('click', 'button[type=submit]', function (event) {
			var button = this;
			if ($(button).is('[data-mail-discard]') && !window.confirm($compose.data('confirm-discard'))) { event.preventDefault(); return; }
			if (button.dataset.mailReady === '1') { delete button.dataset.mailReady; return; }
			event.preventDefault();
			if (sent) return;
			clearTimeout(timer);
			var ed = editor();
			if (ed && ed._dewawiEdited) form.elements.body.value = ed.getContent();
			$.when(saving).always(function () {
				sent = true;
				if (window.Dewawi) { Dewawi.setDirty(false); Dewawi.nativeSubmission = true; }
				$compose.find('button[type=submit]').not(button).prop('disabled', true);
				button.dataset.mailReady = '1';
				button.click();
			});
		});
	}
});
