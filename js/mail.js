/* Mail module: server discovery for mailbox setup, folder navigation and automatic read marking. Uses the global AJAX CSRF header. */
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
});
