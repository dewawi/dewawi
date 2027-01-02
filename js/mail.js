/* Mail module: server discovery for mailbox setup, folder navigation, moving messages, automatic read marking and the compose editor. Uses the global AJAX CSRF header. */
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

	// Ticked rows of the list. Moving: the number selected, "all" over all pages ticks the rows that may be moved and
	// unticking one leaves it out; the target buttons wait for a selection. Of a list to tidy up the candidates to check
	// (data-mail-doubt, with their reason) are no part of "all" and never ticked by it or by the tick of the page: each goes
	// along only once ticked by itself (add), and the server refuses the move when one is no longer to check. Mit KI prüfen:
	// only ticked rows that may be checked (never "all"), new ones and results checked again counted apart with the note on
	// cost; ticked rows that may only be checked are no part of a move and not counted for it (without scripts the server
	// refuses such a mixed move). A request is sent once (the server also ignores a repetition). The bar appears once a row
	// is ticked. The tick of the column head (on narrow screens the one above the list) ticks every row of its part of this
	// page that offers a tick (the first matters, the messages to tidy up or the list below them), never another part or
	// page, and never one to check first; it is partly ticked while only some are. Each list of the page ticks into its own
	// form (the start view's messages to tidy up apart from the rest). It runs again for a list shown by the quick filter.
	// "All" over all pages is kept for this tab with the rows unticked and the candidates ticked on any page (sessionStorage,
	// bound to the form and the digest of the selection, so a changed list starts anew); the page sends them along (except,
	// add), and the server only takes them away from or adds them to the set it determines itself. When the list changed
	// before a move ran, the page shown again keeps the rows left out, never the candidates. "Auswahl aufheben" ends it.
	// After "Behalten" without reloading the page passes the new offer of the list (dewawi:mail-offer): its numbers, digest
	// and the rows still shown.
	var pickForms = function () { $('form[data-mail-pick]').each(function () {
		var $form = $(this), id = $form.attr('id'), total = parseInt($form.data('mail-move-total'), 10) || 0, busy = false, moving = false;
		var $all = $form.find('[data-mail-move-all]'), $count = $form.find('[data-mail-move-count]'), $buttons = $form.find('button[name=target]'), $check = $form.find('[data-mail-ai-check]');
		var $page = $('[data-mail-pick-all="' + id + '"]'), $rows, $movable, $plain, $doubt;
		var collect = function () {
			$rows = $('input[name="pick[]"]').filter(function () { return this.getAttribute('form') === id && !$(this).closest('tr').prop('hidden'); });
			$movable = $rows.filter('[data-mail-move]');
			$plain = $movable.not('[data-mail-doubt]');
			$doubt = $movable.filter('[data-mail-doubt]');
		};
		collect();
		var parts = '[data-mail-first], [data-mail-groups]';
		var part = function (tick) { var section = $(tick).closest(parts)[0]; return $rows.filter(function () { return section ? section.contains(this) : !$(this).closest(parts).length; }).not('[data-mail-doubt]'); };
		var $main = $('.dw-mail-main'), $digest = $form.find('input[name=digest]'), key = 'dewawi-mail-all:' + id + ':' + $digest.val(), carry = 'dewawi-mail-carry:' + id, except = [], added = [];
		var $except = $('<input type="hidden" name="except">').appendTo($form), $add = $('<input type="hidden" name="add">').appendTo($form);
		var $left = $('<span data-mail-move-except hidden>'), $clear = $('<button type="button" class="dw-btn dw-btn--ghost" data-mail-move-clear hidden>').text($main.attr('data-label-move-clear') || '');
		$form.find('.dw-mail-move__scope').append($left, ' ', $clear);
		var store = function () {
			try { if ($all.prop('checked')) sessionStorage.setItem(key, JSON.stringify({ except: except, add: added })); else sessionStorage.removeItem(key); } catch (error) { /* without storage "all" holds for this page only */ }
		};
		// The rows of this page into the exceptions and the candidates added, as they are ticked now.
		var sync = function () {
			if (!$all.prop('checked')) return;
			$plain.each(function () {
				var at = except.indexOf(this.value);
				if (this.checked && at >= 0) except.splice(at, 1);
				if (!this.checked && at < 0) except.push(this.value);
			});
			$doubt.each(function () {
				var at = added.indexOf(this.value);
				if (!this.checked && at >= 0) added.splice(at, 1);
				if (this.checked && at < 0) added.push(this.value);
			});
			store();
		};
		// The ticks of the rows shown from the kept selection of "all".
		var tick = function () {
			$plain.each(function () { this.checked = except.indexOf(this.value) < 0; });
			$doubt.each(function () { this.checked = added.indexOf(this.value) >= 0; });
		};
		var update = function () {
			var $ticked = $rows.filter(':checked'), moving = $ticked.filter('[data-mail-move]').length, all = $all.prop('checked');
			var chosen = all ? total - except.length + added.length : moving;
			$page.each(function () { var $own = part(this), own = $own.filter(':checked').length; $(this).prop({ checked: own > 0 && own === $own.length, indeterminate: own > 0 && own < $own.length }); });
			$form.find('[data-mail-pick-count]').text($ticked.length);
			var fresh = $ticked.filter('[data-mail-ai-kind=new]').length, again = $ticked.filter('[data-mail-ai-kind=repeat]').length;
			$count.text(chosen);
			$except.val(all ? except.join(',') : '');
			$add.val(all ? added.join(',') : '');
			$left.prop('hidden', !all || !except.length).text('· ' + ($main.attr('data-label-move-except') || '%d').replace('%d', except.length));
			$clear.prop('hidden', !all && !$ticked.length);
			$buttons.prop('disabled', chosen < 1);
			$form.find('[data-mail-ai-count]').text(fresh + again);
			$form.find('[data-mail-ai-new]').text(fresh);
			$form.find('[data-mail-ai-again]').text(again);
			$form.find('[data-mail-ai-counts]').prop('hidden', again < 1);
			// More ticked than one click checks: the button waits and the bar says so before anything is sent.
			var many = fresh + again > (parseInt($form.find('[data-mail-ai-many]').attr('data-mail-ai-many'), 10) || Infinity);
			$form.find('[data-mail-ai-many]').prop('hidden', !many);
			$check.prop('disabled', all || fresh + again < 1 || many);
			$form.prop('hidden', !$ticked.length && !all);
		};
		var valid = function (list, limit) { return Array.isArray(list) ? list.filter(function (value) { return typeof value === 'string' && /^[1-9][0-9]{0,9}$/.test(value); }).slice(0, limit) : []; };
		var saved = null, carried = null;
		try { saved = JSON.parse(sessionStorage.getItem(key) || 'null'); } catch (error) { saved = null; }
		try { carried = $('[data-mail-notice=move_changed]').length ? JSON.parse(sessionStorage.getItem(carry) || 'null') : null; sessionStorage.removeItem(carry); } catch (error) { carried = null; }
		// The earlier form of the kept selection: only the exceptions.
		if (Array.isArray(saved)) saved = { except: saved };
		if (!saved && carried) saved = { except: carried.except };
		if ($all.length && saved && typeof saved === 'object') {
			except = valid(saved.except, total);
			added = valid(saved.add, 5000);
			$all.prop('checked', true);
			tick();
			store();
		}
		$all.on('change', function () {
			except = [];
			added = [];
			if ($all.prop('checked')) { $plain.prop('checked', true); sync(); } else $movable.prop('checked', false);
			store();
			update();
		});
		$clear.on('click', function () { except = []; added = []; $all.prop('checked', false); $rows.prop('checked', false); store(); update(); });
		$page.prop('hidden', false).closest('.dw-mail-pick-page').prop('hidden', false);
		$page.on('change', function () { part(this).prop('checked', this.checked); sync(); update(); });
		$rows.on('change', function () { sync(); update(); });
		$buttons.on('click', function () { moving = true; });
		$check.on('click', function () { moving = false; });
		$form.on('submit', function () {
			if (busy) return false;
			busy = true;
			if (moving) try {
				sessionStorage.removeItem(key);
				if ($all.prop('checked')) sessionStorage.setItem(carry, JSON.stringify({ except: except }));
			} catch (error) { /* nothing kept */ }
			if (moving) $rows.filter(':checked').not('[data-mail-move]').prop('disabled', true);
			setTimeout(function () { $buttons.add($check).prop('disabled', true); }, 0);
		});
		var shown = function (doubts) { $form.find('[data-mail-move-count-wrap]').prop('hidden', !total && !doubts); };
		$form.on('dewawi:mail-offer', function (event, offer) {
			var gone = $('input[name="pick[]"]').filter(function () { return this.getAttribute('form') === id && $(this).closest('tr').prop('hidden'); }).map(function () { return this.value; }).get();
			var keep = function (value) { return gone.indexOf(value) < 0; };
			collect();
			except = except.filter(keep);
			added = added.filter(keep);
			try { sessionStorage.removeItem(key); } catch (error) { /* nothing kept */ }
			if (!offer) { total = 0; except = []; added = []; $all.prop('checked', false); }
			else {
				total = offer.count;
				$digest.val(offer.digest);
				$form.find('input[name=upto]').val(offer.upto);
				$form.find('input[name=count]').val(offer.count);
				key = 'dewawi-mail-all:' + id + ':' + offer.digest;
			}
			var doubts = offer ? offer.doubts : 0;
			$form.attr('data-mail-move-total', total);
			$form.find('[data-mail-move-all-text]').text(function () { return this.getAttribute('data-mail-move-all-text').replace('%d', total); });
			$form.find('[data-mail-move-of]').text(total + doubts);
			$form.find('[data-mail-move-doubts]').text(function () { return this.getAttribute('data-mail-move-doubts').replace('%d', doubts); }).prop('hidden', !doubts);
			if ($all.prop('checked')) tick();
			store();
			shown(doubts);
			update();
		});
		shown($form.find('[data-mail-move-doubts]').length);
		update();
	}); };
	pickForms();

	// Longer preview of a list row: after a short rest of the pointer on the subject or with the keyboard focus on its link,
	// without moving the list; Escape closes it. On touch the visible "Mehr" opens it in the row. Only text that is already
	// on the page: nothing is fetched, opened or marked read.
	var peekTimer = null, $peek = $();
	var hidePeek = function () { clearTimeout(peekTimer); $peek.not('.is-inline').prop('hidden', true); $peek = $(); };
	var showPeek = function ($cell) {
		var $next = $cell.find('.dw-mail-peek').not('.is-inline');
		if (!$next.length || $next.is($peek)) return;
		hidePeek();
		$peek = $next.removeClass('is-above').prop('hidden', false);
		var box = $peek[0].getBoundingClientRect();
		if (box.bottom > window.innerHeight && $cell[0].getBoundingClientRect().top > box.height) $peek.addClass('is-above');
	};
	var previews = function ($scope) {
		$scope.find('.dw-mail-preview__more').prop('hidden', false).on('click', function () {
			var $button = $(this), open = $button.attr('aria-expanded') !== 'true';
			hidePeek();
			$button.attr('aria-expanded', open ? 'true' : 'false');
			$('#' + $button.attr('aria-controls')).toggleClass('is-inline', open).removeClass('is-above').prop('hidden', !open);
		});
	};
	previews($(document));
	// Phones: the views are one row that scrolls sideways; the chosen one is brought into that row, also when a list is shown anew.
	var viewsInView = function ($scope) {
		$scope.find('[data-mail-views]').each(function () {
			var active = this.querySelector('.is-active');
			if (!active || this.scrollWidth <= this.clientWidth) return;
			var box = this.getBoundingClientRect(), item = active.getBoundingClientRect();
			this.scrollLeft += item.left - box.left - (box.width - item.width) / 2;
		});
	};
	viewsInView($(document));
	if (window.matchMedia('(hover: hover)').matches) {
		$(document).on('mouseenter', '.dw-mail-list__subject', function () {
			var $cell = $(this);
			clearTimeout(peekTimer);
			peekTimer = setTimeout(function () { showPeek($cell); }, 500);
		}).on('mouseleave', '.dw-mail-list__subject', function () {
			clearTimeout(peekTimer);
			peekTimer = setTimeout(hidePeek, 150);
		});
	}
	$(document).on('focusin', '.dw-mail-list__subject > a', function () { showPeek($(this).closest('.dw-mail-list__subject')); })
		.on('focusout', '.dw-mail-list__subject > a', hidePeek)
		.on('keydown', function (event) { if (event.key === 'Escape' && $peek.length) hidePeek(); });

	// Direct actions of a list row or a tidy group: moving one message or the group (archive, spam, trash) without leaving
	// the list. The row (the group with its rows on the page) goes at once
	// and focus passes to the next one; it comes back when the server refuses (the message is elsewhere by now, the right was
	// withdrawn). The outcome stays visible per move (done, waiting, unclear, failed) with "Rückgängig" for that very move,
	// also when several run; the numbers come from the server. Filter, page, scroll position and other ticks stay. A row is
	// sent once; without scripts the form returns to the same list with the outcome.
	var $toasts = $('[data-mail-toasts]');
	var toast = function (state, text, job) {
		var $toast = job ? $toasts.children('[data-job="' + job + '"]') : $();
		if (!$toast.length) $toast = $('<div>').attr('data-job', job || '').appendTo($toasts);
		clearTimeout($toast.data('timer'));
		$toast.attr('class', 'dw-mail-toast dw-mail-toast--' + state).empty().append($('<span class="dw-mail-toast__text">').text(text));
		$('<button type="button" class="dw-mail-toast__close">').attr('aria-label', $toasts.data('label-close')).text('×').on('click', function () { $toast.remove(); }).appendTo($toast);
		var expire = function () { if ($toast.find(':focus').length) $toast.data('timer', setTimeout(expire, 4000)); else $toast.remove(); };
		if (state === 'done') $toast.data('timer', setTimeout(expire, 12000));
		return $toast;
	};
	var counts = function (counts) {
		if (!counts) return;
		$('[data-mail-view]').each(function () {
			var name = this.getAttribute('data-mail-view');
			var number = name === 'open' ? counts.open : (name === 'tidy' ? counts.tidy : (name !== '' ? counts.ranks[name] || 0 : null));
			if (number !== null) $(this).find('.dw-mail-views__count').text(number);
		});
		$('[data-mail-settled]').each(function () { var number = counts[this.getAttribute('data-mail-settled')]; if (number !== undefined) $(this).find('.dw-mail-views__count').text(number); });
		$('[data-mail-switch]').each(function () { $(this).children('strong').text(this.getAttribute('data-mail-switch') === 'single' ? counts.single : counts.tidy); });
		$('[data-mail-tidy-count]').text(counts.tidy);
		$('[data-mail-total]').text(function () { return this.getAttribute('data-mail-total').replace('%d', counts.total); });
		unreadCounts(counts.unread);
	};
	// Unread per folder and of all inboxes, as the navigation shows them (none: no number).
	var unreadCounts = function (unread) {
		var inboxes = 0, label = $('.dw-mail-main').attr('data-label-unread') || '%d';
		unread = unread || {};
		$.each(unread, function (mailbox, folders) { inboxes += folders.INBOX || 0; });
		$('[data-mail-unread]').each(function () {
			var key = this.getAttribute('data-mail-unread'), split = key.indexOf('|');
			var number = key === 'all' ? inboxes : ((unread[key.slice(0, split)] || {})[key.slice(split + 1)] || 0);
			var $count = $(this).children('.dw-mail-count');
			if (number <= 0) $count.remove();
			else {
				if (!$count.length) $count = $('<span class="dw-mail-count">').appendTo($(this).append(' '));
				$count.attr('aria-label', label.replace('%d', number)).text(number);
			}
		});
	};

	// Unfolding a message in its list: its text, files and the latest of its conversation below the row (a GET that
	// changes nothing); an unread one is then marked read through the POST of the message page, and the unread numbers
	// follow. Without scripts, or when it cannot be loaded, the message page opens it.
	var expandLabel = function ($button, open) {
		$button.attr('aria-expanded', String(open)).find('[data-mail-expand-label]').text($('.dw-mail-main').attr(open ? 'data-label-collapse' : 'data-label-expand'));
	};
	var markRead = function ($row) {
		$.ajax({ url: $('.dw-mail-main').attr('data-mail-read'), type: 'POST', data: { id: $row.attr('data-mail-row') }, dataType: 'json', timeout: 30000, dewawiBackground: true })
			.done(function (result) {
				if (!result || result.seen !== true) return;
				$row.removeClass('is-unread').find('.dw-mail-dot').remove();
				unreadCounts(result.unread);
			});
	};
	$('[data-mail-expand]').prop('hidden', false);
	$(document).on('click', '[data-mail-expand]', function () {
		var $button = $(this), $row = $button.closest('tr'), $open = $('#' + $button.attr('aria-controls'));
		if ($open.length) { $open.remove(); expandLabel($button, false); return; }
		if ($button.attr('aria-busy')) return;
		$button.attr('aria-busy', 'true');
		var $cell = $('<td>').attr('colspan', $row.children().length);
		var $holder = $('<tr class="dw-mail-list__expanded">').attr({ id: $button.attr('aria-controls'), 'data-mail-expanded-row': $row.attr('data-mail-row') }).append($cell);
		var failed = function () {
			$cell.append($('<p class="dw-alert dw-alert--warning" role="status">').text($('.dw-mail-main').attr('data-label-expand-failed') + ' ')
				.append($('<a>').attr('href', $row.find('.dw-mail-list__subject > a').attr('href')).text($('.dw-mail-main').attr('data-label-expand-open'))));
			$holder.insertAfter($row);
			expandLabel($button, true);
		};
		$.ajax({ url: $button.attr('data-mail-expand'), type: 'GET', dataType: 'html', cache: false, timeout: 30000, dewawiBackground: true })
			.done(function (html) {
				var part = new DOMParser().parseFromString(html, 'text/html').querySelector('[data-mail-expanded="' + $row.attr('data-mail-row') + '"]');
				if (!part) return failed();
				// The part is only escaped server output, built like the message page; it is moved over as it is (scripts of a
				// parsed document never run), not through jQuery, which would run them.
				$cell[0].appendChild(document.adoptNode(part));
				$holder.insertAfter($row);
				expandLabel($button, true);
				if ($row.hasClass('is-unread')) markRead($row);
			})
			.fail(failed)
			.always(function () { $button.removeAttr('aria-busy'); });
	});
	// An item is a list row or a tidy group; a group takes its rows shown on the page along.
	var items = 'tr[data-mail-row], [data-mail-act-item]';
	var withRows = function ($item) {
		var ids = ($item.attr('data-mail-act-rows') || '').split(',');
		return $item.add($('tr[data-mail-row]').filter(function () { return ids.indexOf(this.getAttribute('data-mail-row')) >= 0; }));
	};
	var focusIn = function ($item) { $item.find('.dw-mail-list__subject > a, [data-mail-act-focus]').first().trigger('focus'); };
	var restore = function ($item, focus) {
		withRows($item).prop('hidden', false);
		$item.closest('[data-mail-groups]').prop('hidden', false);
		$item.removeData('moving');
		if (focus) focusIn($item);
	};
	var leave = function ($item) {
		var $next = $item.nextAll(items).not('[hidden]').first();
		if (!$next.length) $next = $item.prevAll(items).not('[hidden]').first();
		withRows($item).find('input[name="pick[]"]').prop('checked', false).trigger('change');
		withRows($item).prop('hidden', true);
		// The start view's messages to tidy up go once none is left.
		var $groups = $item.closest('[data-mail-groups]');
		if ($groups.length && !$groups.find(items).not('[hidden]').length) $groups.prop('hidden', true);
		if ($next.length) return focusIn($next);
		// With nothing left the focus goes to the heading of the section, or of the list once the section is gone.
		var $head = $item.closest('section').not('[hidden]').find('.dw-mail-section-title').first();
		($head.length ? $head : $('.dw-mail-title').first()).attr('tabindex', '-1').trigger('focus');
	};
	// Waits for a move that waits for a retrieval (a limited number of times); reading the outcome changes nothing.
	var follow = function (job, place, done, round) {
		if (round >= 20) return;
		setTimeout(function () {
			$.ajax({ url: $toasts.data('result') + '?move=' + job + (place ? '&' + place : ''), type: 'GET', dataType: 'json', cache: false, dewawiBackground: true }).done(function (result) {
				if (result.state === 'waiting') follow(job, place, done, round + 1); else done(result);
			});
		}, 3000);
	};
	var settle = function ($row, $button, result, place, shared) {
		if (result.state === 'waiting') {
			toast('waiting', result.message, result.job);
			return follow(result.job, place, function (later) { settle($row, $button, later, place, shared); }, 0);
		}
		if (result.state !== 'done' && result.state !== 'unclear') {
			restore($row);
			$button.trigger('focus');
			return toast(result.state === 'failed' ? 'failed' : 'changed', result.message, result.job);
		}
		var $toast = toast(result.state, result.message + (shared && result.state === 'done' ? ' ' + $toasts.data('label-shared') + '.' : ''), result.job);
		counts(result.counts);
		if (!result.back) return;
		$('<button type="button">').text($toasts.data('label-back')).on('click', function () {
			var $undo = $(this).prop('disabled', true);
			$.ajax({ url: $toasts.data('back'), type: 'POST', dataType: 'json', data: 'move=' + result.back.move + '&token=' + result.back.token + (place ? '&' + place : ''), timeout: 30000, dewawiBackground: true })
				.done(function (back) {
					var shown = function (outcome) {
						toast(outcome.state === 'done' || outcome.state === 'waiting' || outcome.state === 'unclear' ? outcome.state : 'failed', outcome.message, result.job);
						counts(outcome.counts);
						if (outcome.state === 'done') restore($row, true);
					};
					if (back.state === 'waiting') { shown(back); follow(back.job, place, shown, 0); } else shown(back);
				})
				.fail(function (xhr) { $undo.prop('disabled', false); toast('error', (xhr.responseJSON && xhr.responseJSON.message) || $toasts.data('label-failed'), result.job); });
		}).insertBefore($toast.find('.dw-mail-toast__close'));
	};
	// Answering in the unfolded row (Mail_IndexController::replyAction()): only the text, the chosen follow-up, its day and,
	// when the server could not tell, with whom we wait are sent. The buttons stay locked until the answer is there; a
	// refusal names its reason at the field and keeps the text. Once sent the row closes, its outcome stays as a notice with
	// the way to the attempt; a message marked done leaves the list.
	var growReply = function (area) {
		area.style.height = 'auto';
		var line = parseFloat(window.getComputedStyle(area).lineHeight) || 20;
		area.style.height = Math.min(area.scrollHeight + 2, line * 12 + 16) + 'px';
	};
	$(document).on('input', '[data-mail-reply-text]', function () { growReply(this); $(this.form).find('[data-mail-reply-error]').prop('hidden', true).empty(); });
	$(document).on('click', '[data-mail-fill-date]', function () {
		var value = this.getAttribute('data-mail-fill-date');
		if (/^\d{4}-\d{2}-\d{2}$/.test(value)) $(this).closest('form').find('[data-mail-reply-day]').val(value).trigger('focus');
	});
	$(document).on('click', 'form[data-mail-reply] button[name=after]', function () { $(this.form).data('after', this.value); });
	$(document).on('submit', 'form[data-mail-reply]', function (event) {
		var $form = $(this), after = $form.data('after');
		if (!after) return;
		event.preventDefault();
		if ($form.data('sending')) return;
		var $error = $form.find('[data-mail-reply-error]'), $status = $form.find('[data-mail-reply-status]'), $buttons = $form.find('button[name=after]');
		var refuse = function (text, field, editor) {
			$error.empty().text(text).prop('hidden', false);
			if (editor && /^\/(?![\/\\])/.test(editor)) $error.append(' ', $('<a>').attr('href', editor).text($form.attr('data-label-editor')));
			var $field = field === 'waitingon' ? $form.find('[data-mail-reply-waitingon]') : (field === 'day' ? $form.find('[data-mail-reply-day]') : $form.find('[data-mail-reply-text]'));
			$field.trigger('focus');
		};
		var $waitingon = $form.find('[data-mail-reply-waitingon]');
		if (after === 'wait' && $waitingon.length && !$waitingon.val()) return refuse($form.attr('data-label-waitingon'), 'waitingon');
		$form.data('sending', true);
		$buttons.prop('disabled', true);
		$error.prop('hidden', true).empty();
		$status.text($form.attr('data-label-sending'));
		var $holder = $form.closest('tr.dw-mail-list__expanded'), $row = $('tr[data-mail-row="' + $holder.attr('data-mail-expanded-row') + '"]');
		$.ajax({ url: $form.attr('action'), type: 'POST', dataType: 'json', data: $form.serialize() + '&after=' + encodeURIComponent(after), timeout: 90000, dewawiBackground: true })
			.done(function (result) {
				if (!result.ok) {
					$form.removeData('sending');
					$buttons.prop('disabled', false);
					$status.empty();
					return refuse(result.message, result.field, result.editor);
				}
				var $toast = toast(result.state === 'open' ? 'changed' : 'done', result.message);
				if (result.view && /^\/(?![\/\\])/.test(result.view)) $('<a>').attr('href', result.view).text($form.attr('data-label-view')).insertBefore($toast.find('.dw-mail-toast__close'));
				$holder.remove();
				var $toggle = $row.find('[data-mail-expand]');
				expandLabel($toggle, false);
				if (result.state === 'done') leave($row); else $toggle.trigger('focus');
			})
			.fail(function (xhr) {
				$form.removeData('sending');
				$buttons.prop('disabled', false);
				$status.empty();
				refuse((xhr.responseJSON && xhr.responseJSON.message) || $form.attr('data-label-failed'));
			});
	});
	$(document).on('click', 'form[data-mail-act-form] button[name=target]', function () { $(this.form).data('target', this); });
	$(document).on('submit', 'form[data-mail-act-form]', function (event) {
		var $form = $(this), $row = $form.closest(items), button = $form.data('target');
		if (!$toasts.length || !button) return;
		event.preventDefault();
		if ($row.data('moving')) return;
		$row.data('moving', true);
		var $button = $(button), shared = $form.closest('[data-mail-act-shared]').length > 0;
		var place = $form.find('input').not('[name=id],[name=at],[name=token],[name=_csrf],[name=everything],[name=upto],[name=digest],[name=listview]').serialize();
		var job = $row.is('[data-mail-act-item]') ? 'group-' + $row.attr('data-mail-act-item') : 'row-' + $row.attr('data-mail-row');
		toast('waiting', $toasts.data('label-pending'), job);
		leave($row);
		$.ajax({ url: $form.attr('action'), type: 'POST', dataType: 'json', data: $form.serialize() + '&target=' + encodeURIComponent(button.value), timeout: 30000, dewawiBackground: true })
			.done(function (result) { $toasts.children('[data-job="' + job + '"]').remove(); settle($row, $button, result, place, shared); })
			.fail(function (xhr) {
				$toasts.children('[data-job="' + job + '"]').remove();
				restore($row);
				$button.trigger('focus');
				toast('error', (xhr.responseJSON && xhr.responseJSON.message) || $toasts.data('label-failed'));
			});
	});

	// "Behalten" of a message in a list to tidy up (the tidy view, its part to check, the start view's messages to tidy up):
	// without reloading and without a question the row leaves, the focus passes to the next one and "Behalten. Rückgängig"
	// stays as a notice; the undo removes the mark again and brings the row back. The numbers and the move offers of the
	// page follow (Mail_IndexController::markJson()), so a selection over all pages stays. A row is sent once; elsewhere,
	// and without scripts, the form returns to the list.
	var offers = function (found) {
		if (!found) return;
		$('#mail-pick').trigger('dewawi:mail-offer', [found.list]);
		$('#mail-pick-tidy').trigger('dewawi:mail-offer', [found.tidy]);
	};
	$(document).on('submit', 'form.dw-mail-row-action', function (event) {
		var $form = $(this), $row = $form.closest('tr[data-mail-row]');
		var tidying = ['tidy', 'single'].indexOf($form.find('input[name=view]').val()) >= 0 || $row.find('input[name="pick[]"][form="mail-pick-tidy"]').length > 0;
		if ($form.find('input[name=mark]').val() !== 'keep' || !$toasts.length || !$row.length || !tidying) return;
		event.preventDefault();
		if ($row.data('moving')) return;
		$row.data('moving', true);
		var $main = $('.dw-mail-main'), job = 'keep-' + $row.attr('data-mail-row');
		var send = function (mark) { return $.ajax({ url: $form.attr('action'), type: 'POST', dataType: 'json', data: $form.find('input').not('[name=mark]').serialize() + '&mark=' + mark, timeout: 30000, dewawiBackground: true }); };
		var failed = function (xhr) { toast('error', (xhr.responseJSON && xhr.responseJSON.message) || $toasts.data('label-failed'), job); };
		leave($row);
		send('keep').done(function (result) {
			counts(result.counts);
			offers(result.offers);
			var $toast = toast('done', $main.attr('data-label-kept'), job);
			$('<button type="button">').text($main.attr('data-label-kept-undo')).on('click', function () {
				var $undo = $(this).prop('disabled', true);
				send('clear').done(function (back) {
					toast('done', $main.attr('data-label-unkept'), job);
					restore($row, true);
					counts(back.counts);
					offers(back.offers);
				}).fail(function (xhr) { $undo.prop('disabled', false); failed(xhr); });
			}).insertBefore($toast.find('.dw-mail-toast__close'));
		}).fail(function (xhr) { restore($row, true); failed(xhr); });
	});

	// Back from a message to the same place of the list: the list (place, filters, page) and its scroll position are kept for
	// this tab when a message is opened and restored when exactly that list is shown again; the message gets the focus.
	var listKey = function (href) {
		var url = new URL(href, window.location.href), params = [];
		url.searchParams.forEach(function (value, name) { if (['notice', 'moved', 'checked'].indexOf(name) < 0) params.push(name + '=' + value); });
		// /mail, /mail/index and /mail/index/index show the same list.
		return url.pathname.replace(/(\/index){1,2}\/?$/, '') + '?' + params.sort().join('&');
	};
	if ($('.dw-mail-main').length && window.sessionStorage) {
		var kept = null;
		try { kept = JSON.parse(sessionStorage.getItem('dewawi-mail-list') || 'null'); } catch (error) { kept = null; }
		if (kept && kept.list === listKey(window.location.href)) {
			sessionStorage.removeItem('dewawi-mail-list');
			window.scrollTo(0, kept.y);
			var $opened = $('tr[data-mail-row="' + kept.row + '"]').not('[hidden]').find('.dw-mail-list__subject > a').first();
			// The focus marks the message opened before; its longer preview stays closed. The message goes back to the same
			// height in the window even when the list above it changed meanwhile.
			if ($opened.length) {
				$opened[0].focus({ preventScroll: true }); hidePeek();
				if (typeof kept.top === 'number') window.scrollBy(0, $opened[0].getBoundingClientRect().top - kept.top);
			}
		}
		$(document).on('click', '.dw-mail-list__subject > a', function () {
			try { sessionStorage.setItem('dewawi-mail-list', JSON.stringify({ list: listKey(window.location.href), y: window.scrollY, top: this.getBoundingClientRect().top, row: $(this).closest('tr').attr('data-mail-row') })); } catch (error) { /* private mode: no way back */ }
		});
	}

	// Quick filter of the list: typing in the search (after a short pause), changing a filter or sending the form shows the
	// matching list without loading the page again; the address follows, so a reload, a bookmark and the way back from a
	// message show the same list. Only the answer to the newest request is shown. The form keeps what is typed and the
	// focus; ticks of rows that are listed again stay, moves under way keep their outcome. "Filter zurücksetzen" shows the
	// list without filters. A list that does not arrive is loaded as without scripts; the server checks every request.
	if ($('form[data-mail-filter]').length && window.history.replaceState && window.DOMParser) {
		var filterTimer = null, filterRequest = null, filterRound = 0;
		var filterUrl = function () {
			var $form = $('form[data-mail-filter]'), query = $.param($form.serializeArray().filter(function (field) { return field.value !== ''; }));
			return new URL($form.attr('action') + (query ? '?' + query : ''), window.location.href).href;
		};
		var showList = function (url, whole, focus) {
			var round = ++filterRound, $main = $('form[data-mail-filter]').closest('.dw-mail-main');
			clearTimeout(filterTimer);
			if (filterRequest) filterRequest.abort();
			$main.addClass('is-loading').attr('aria-busy', 'true');
			filterRequest = $.ajax({ url: url, type: 'GET', dataType: 'html', cache: false, timeout: 30000, dewawiBackground: true }).done(function (html) {
				if (round !== filterRound) return;
				var $next = $(new DOMParser().parseFromString(html, 'text/html')).find('.dw-mail-main').first(), $form = $next.children('form[data-mail-filter]');
				if (!$form.length) return window.location.assign(url);
				var $filter = $main.children('form[data-mail-filter]'), $moves = $main.find('[data-mail-toasts]').detach();
				var ticked = $main.find('input[name="pick[]"]:checked').map(function () { return this.value; }).get();
				hidePeek();
				if (whole) $main.empty().append($next.children());
				else {
					$main.children().not($filter).remove();
					$filter.before($form.prevAll().get().reverse()).after($form.nextAll());
					$filter.find('[data-mail-filter-reset]').remove();
					$filter.find('.dw-mail-filter__main').append($form.find('.dw-mail-filter__main [data-mail-filter-reset]'));
				}
				var $fresh = $main.find('[data-mail-toasts]');
				if ($moves.length) { if ($fresh.length) $fresh.append($moves.children()); else $main.append($moves); }
				$toasts = $('[data-mail-toasts]');
				$main.find('input[name="pick[]"]').filter(function () { return !this.disabled && ticked.indexOf(this.value) >= 0; }).prop('checked', true);
				pickForms();
				previews($main);
				viewsInView($main);
				$main.find('[data-mail-expand]').prop('hidden', false);
				$main.removeClass('is-loading').removeAttr('aria-busy');
				window.history.replaceState(window.history.state, '', url);
				if (whole) $main.find(focus || '[name=q]').first().trigger('focus');
				var $status = $main.find('[data-mail-filter-status]'), said = ($main.find('[data-mail-empty]').text() || $main.find('.dw-mail-summary > span').first().text()).replace(/\s+/g, ' ').trim();
				$status.text('');
				setTimeout(function () { $status.text(said); }, 100);
			}).fail(function (xhr, state) { if (state !== 'abort' && round === filterRound) window.location.assign(url); });
		};
		var typed = '[name=q], [name=sender], [name=recipient], [name=linked]';
		$(document).on('input', typed.replace(/\[/g, 'form[data-mail-filter] ['), function () {
			clearTimeout(filterTimer);
			filterTimer = setTimeout(function () { var url = filterUrl(); if (url !== window.location.href) showList(url); }, 400);
		}).on('change', 'form[data-mail-filter] :input', function () {
			// A date typed digit by digit is one change; typed text follows as it is typed.
			if ($(this).is(typed)) return;
			clearTimeout(filterTimer);
			filterTimer = setTimeout(function () { showList(filterUrl()); }, 250);
		}).on('submit', 'form[data-mail-filter]', function (event) {
			event.preventDefault();
			showList(filterUrl());
		}).on('click', '[data-mail-filter-reset]', function (event) {
			event.preventDefault();
			showList(this.href, true);
		}).on('click', '[data-mail-chip]', function (event) {
			event.preventDefault();
			showList(this.href, true);
		}).on('click', '[data-mail-quick]', function (event) {
			event.preventDefault();
			showList(this.href, true, '[data-mail-quick="' + $(this).attr('data-mail-quick') + '"]');
		});

		// Automatic update: while the tab is visible and was used within five minutes, the list asks the server every minute
		// whether its messages changed (a short state, no contents). An unused list shows the change at once; while rows are
		// ticked, something in the list has the focus, a preview is open or a move is reported, a notice offers it. The list
		// reloaded is the page's own address; a refusal or an unknown answer ends the update, a failure is retried ever later.
		var liveTimer = null, liveBusy = false, liveStopped = false, liveDelay = 60000, lastActivity = Date.now(), lastRequest = Date.now();
		var liveActive = function () {
			return !liveStopped && !document.hidden && navigator.onLine !== false && Date.now() - lastActivity < 300000 && !(window.Dewawi && Dewawi.sessionExpired);
		};
		var liveSchedule = function (delay) {
			clearTimeout(liveTimer);
			liveTimer = null;
			if (liveActive()) liveTimer = setTimeout(function () { liveTimer = null; liveCheck(); }, delay);
		};
		var liveStop = function () { liveStopped = true; clearTimeout(liveTimer); liveTimer = null; };
		var listUrl = function () {
			var url = new URL(window.location.href);
			['notice', 'moved', 'checked'].forEach(function (name) { url.searchParams.delete(name); });
			return url.href;
		};
		var inUse = function ($main) {
			return $main.find('input[name="pick[]"]:checked').length > 0 || $main.find('[data-mail-expanded-row]').length > 0 || $.contains($main[0], document.activeElement) || $peek.length > 0
				|| $main.find('[data-mail-toasts]').children().length > 0 || (filterRequest && filterRequest.state() === 'pending');
		};
		var liveCheck = function () {
			var $state = $('[data-mail-state]').first();
			if (liveBusy || !liveActive() || !$state.length) return;
			liveBusy = true;
			lastRequest = Date.now();
			$.ajax({ url: $state.attr('data-mail-state-url'), type: 'GET', data: { context: $state.attr('data-context') }, dataType: 'json', cache: false, timeout: 15000, dewawiBackground: true })
				.done(function (data) {
					if (!data || typeof data.state !== 'string' || !/^[0-9a-f]{16}$/.test(data.state)) { liveStop(); return; }
					liveDelay = 60000;
					if (data.state === $state.attr('data-mail-state')) return;
					var $main = $state.closest('.dw-mail-main');
					if (!inUse($main)) { showList(listUrl()); return; }
					if ($state.children().length) return;
					$state.addClass('dw-alert dw-alert--info').append($('<p>').text($state.attr('data-label-changed') + ' ')
						.append($('<button type="button" class="dw-btn dw-btn--ghost" data-mail-refresh>').text($state.attr('data-label-refresh'))));
				})
				.fail(function (xhr) {
					if (xhr.status === 0 || xhr.status >= 500) liveDelay = Math.min(liveDelay * 2, 900000);
					else liveStop();
				})
				.always(function () { liveBusy = false; liveSchedule(liveDelay); });
		};
		// Only input counts as use; a page shown again, focused or back online asks at once but does not prolong the update,
		// and neither does scrolling, which a list replaced above the visible rows causes by itself.
		var recheck = function () {
			if (!liveBusy && !liveTimer) liveSchedule(Math.max(0, liveDelay - (Date.now() - lastRequest)));
		};
		var wake = function () { lastActivity = Date.now(); recheck(); };
		if ($('[data-mail-state]').length) {
			$(document).on('click', '[data-mail-refresh]', function () { showList(listUrl()); })
				.on('pointerdown keydown wheel touchstart', wake).on('visibilitychange', function () {
					if (document.hidden) { clearTimeout(liveTimer); liveTimer = null; } else recheck();
				});
			$(window).on('focus online pageshow', recheck).on('offline pagehide', function () { clearTimeout(liveTimer); liveTimer = null; });
			liveSchedule(liveDelay);
		}
	}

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
	// While an AI check waits or runs, its section is read again a limited number of times, every 5 seconds for two minutes,
	// then every 15 seconds until a check that hangs has been ended as unclear (AiWorker::STALE); reading changes nothing.
	// A new round (after a request of the page) ends the one before.
	var aiRound = 0, AI_ROUNDS = 60;
	var refreshAi = function (rounds, round) {
		var $ai = $('[data-mail-ai]');
		if (round === undefined) round = ++aiRound;
		if (!$ai.length || rounds <= 0 || round !== aiRound) return;
		setTimeout(function () {
			if (round !== aiRound) return;
			$.ajax({ url: $ai.attr('data-mail-ai'), type: 'GET', dataType: 'html', cache: false, dewawiBackground: true }).done(function (html) {
				if (round !== aiRound) return;
				$ai.replaceWith($($.parseHTML(html.trim())));
				refreshAi(rounds - 1, round);
			});
		}, AI_ROUNDS - rounds < 24 ? 5000 : 15000);
	};
	refreshAi(AI_ROUNDS);
	// Mit KI prüfen (and checking again) from the message page: the check is made at once and its section replaced, no
	// reload; when no answer comes, the page is read again and shows the state.
	$(document).on('submit', 'section#mail-ai[data-mail-ai-running] form[action$="/analyse"]', function (event) {
		var form = this, $section = $(form).closest('#mail-ai');
		event.preventDefault();
		if ($section.attr('aria-busy') === 'true') return;
		$section.attr('aria-busy', 'true');
		$(form).prop('hidden', true).before($('<p role="status" data-mail-ai-sending>').text($section.attr('data-mail-ai-running')));
		$.ajax({ url: form.action, type: 'POST', data: $(form).serialize(), dataType: 'html', dewawiBackground: true }).done(function (html) {
			$section.replaceWith($($.parseHTML(html.trim())));
			refreshAi(AI_ROUNDS);
		}).fail(function () { window.location.reload(); });
	});
	// "Aktualisieren" of a pending reply suggestion leads to this page and its anchor; on the same address the browser would
	// only scroll there, so the page is read again.
	$(document).on('click', '[data-mail-reply-suggest-reload]', function (event) {
		if (this.href.split('#')[0] !== window.location.href.split('#')[0]) return;
		event.preventDefault();
		window.location.reload();
	});
	// Antwort vorschlagen: the request is sent by the page and written at once; while a suggestion waits or is being written
	// its section is read again (often at first, then less often) until it changes, without a reload. What the user typed in
	// the section (the knowledge search) stays, also the focus. No answer to the request (a time limit of the web server,
	// the connection): the request may be written meanwhile, so its state is read again and nothing is requested twice.
	var suggestRound = 0;
	var swapSuggest = function (html) {
		var $old = $('#mail-reply-suggest'), $new = $($.parseHTML(html.trim())).filter('#mail-reply-suggest'), focused = document.activeElement;
		if (!$old.length || !$new.length) return false;
		$old.find('input[id]:not([type=hidden]), textarea[id]').each(function () {
			var $field = $new.find('#' + this.id);
			if ($field.length && this.value !== this.defaultValue) $field.val(this.value);
		});
		$old.replaceWith($new);
		if (focused && focused.id && $.contains($old[0], focused)) {
			var field = document.getElementById(focused.id);
			if (field) {
				field.focus();
				if (typeof focused.selectionStart === 'number' && field.setSelectionRange) field.setSelectionRange(focused.selectionStart, focused.selectionEnd);
			}
		}
		return true;
	};
	var suggestNote = function ($section, attribute) {
		$section.find('[data-mail-reply-suggest-sending]').remove();
		$section.children('h3').after($('<p class="dw-alert dw-alert--warning" role="status" data-mail-reply-suggest-sending>').text($section.attr(attribute)));
	};
	var pollSuggest = function (wait, round, rounds) {
		var $section = $('#mail-reply-suggest[data-mail-reply-suggest-poll]');
		if (round === undefined) { round = ++suggestRound; rounds = 0; }
		if (!$section.length || round !== suggestRound || rounds >= 60) return;
		setTimeout(function () {
			if (round !== suggestRound) return;
			$.ajax({ url: $section.attr('data-mail-reply-suggest-url'), type: 'GET', dataType: 'html', cache: false, dewawiBackground: true }).done(function (html) {
				if (round !== suggestRound) return;
				// Unchanged: nothing is replaced, so nothing the user does in the section is interrupted.
				if (html.trim() !== $section.data('shown')) { swapSuggest(html); $('#mail-reply-suggest').data('shown', html.trim()); }
				pollSuggest(rounds < 20 ? 3000 : 15000, round, rounds + 1);
			}).fail(function (xhr) {
				if (round !== suggestRound) return;
				if (xhr.status === 403 || xhr.status === 404) suggestNote($section, 'data-mail-reply-suggest-gone');
				else pollSuggest(15000, round, rounds + 1);
			});
		}, wait);
	};
	pollSuggest(3000);
	// "n more in this conversation" of a list row opens the conversation of the message page it leads to.
	if (window.location.hash === '#mail-thread') $('#mail-thread').prop('open', true);
	// Vorschlag überarbeiten goes the same way; the shown version stays visible, only its forms give way to the status. A
	// quick change is the button pressed (its name and value are not part of a serialized form).
	$(document).on('submit', 'form.dw-mail-reply-suggest__request, form.dw-mail-reply-suggest__revise', function (event) {
		var form = this, $section = $(form).closest('#mail-reply-suggest'), submitter = event.originalEvent && event.originalEvent.submitter, data = $(form).serializeArray();
		event.preventDefault();
		if ($section.attr('aria-busy') === 'true') return;
		$section.attr('aria-busy', 'true');
		if (submitter && submitter.name) data.push({ name: submitter.name, value: submitter.value });
		$section.find('form.dw-mail-reply-suggest__request, form.dw-mail-reply-suggest__revise, form.dw-mail-reply-suggest__take, [data-mail-reply-suggest-restart]').prop('hidden', true);
		// Neu beginnen: its form lies in the folded block that just gave way, so the status goes before that block.
		$($(form).closest('[data-mail-reply-suggest-restart]')[0] || form).before($('<p role="status" data-mail-reply-suggest-sending>').text($(form).attr('data-mail-reply-suggest-writing')));
		suggestRound++;
		$.ajax({ url: form.action, type: 'POST', data: $.param(data), dataType: 'html', dewawiBackground: true }).done(function (html) {
			// An answer without the section (another page): its state is read like after a lost answer.
			if (!swapSuggest(html)) $section.attr('data-mail-reply-suggest-poll', '');
			pollSuggest(3000);
		}).fail(function (xhr) {
			if (xhr.status === 403 || xhr.status === 404 || xhr.status === 405) { suggestNote($section, 'data-mail-reply-suggest-gone'); return; }
			suggestNote($section, 'data-mail-reply-suggest-lost');
			$section.attr('data-mail-reply-suggest-poll', '');
			pollSuggest(3000);
		});
	});
	// Compose: the draft is saved a moment after the author's last change (never before one), each save names the revision
	// it replaces; a newer state elsewhere (second window) stops saving instead of overwriting it.
	var $compose = $('form[data-mail-compose]');
	if ($compose.length) {
		var form = $compose[0], $state = $('[data-mail-save-state]'), timer = null, saving = null, dirty = false, stopped = false, sent = false;
		// lost: a save whose answer never came (it may be stored or not); failed: the last save did not succeed; waiting: a chosen
		// file is attached once the connection is back.
		var lost = null, failed = false, busy = false, uploading = false, waiting = false, retry = null;
		var editor = function () { return window.tinymce ? tinymce.get('mail-body') : null; };
		var field = function (name) { return $compose.find('[name="' + name + '"]'); };
		// The author's own text (above the quote, up to the signature) says something is attached while the message has nothing.
		var $hint = $compose.find('[data-mail-attachment-hint]');
		var mentioned = function () {
			if (!$hint.length || $compose.find('.dw-mail-compose__filelist li').length) return;
			var ed = editor(), body = new DOMParser().parseFromString(ed ? ed.getContent() : form.elements.body.value, 'text/html').body, text = '';
			for (var node = body.firstChild; node; node = node.nextSibling) {
				if (node.nodeType === 1 && (node.matches('.dw-quote') || node.querySelector('.dw-quote'))) break;
				text += ' ' + node.textContent;
				if (node.nodeType === 1 && (node.matches('.dw-signature') || node.querySelector('.dw-signature'))) break;
			}
			$hint.prop('hidden', !new RegExp($hint.attr('data-pattern'), 'iu').test(text));
		};
		// Without a connection or after a failure the state is emphasized: the author has to know nothing was stored or sent.
		var show = function (key) { $state.text($compose.data('state-' + key) || '').toggleClass('is-problem', /offline/.test(key)); };
		var data = function () {
			var ed = editor();
			if (ed && ed._dewawiEdited) form.elements.body.value = ed.getContent();
			return $compose.find(':input').not('[type=file],[type=submit],button,[data-mail-docs] :input').serialize();
		};
		// Another window changed the draft, or the message was sent or discarded meanwhile: this page stores nothing more.
		var stop = function (result) {
			stopped = true;
			var $conflict = $('[data-mail-conflict]').prop('hidden', false);
			if (result.message) $conflict.find('[data-mail-conflict-text]').text(result.message);
			$state.text('').removeClass('is-problem');
		};
		// Without a connection the page keeps everything and tries again on its own; nothing is lost or stored twice.
		var resume = function () {
			clearTimeout(retry);
			if (sent || stopped) return;
			if (waiting) { waiting = false; upload(); } else if (failed || lost !== null) save();
		};
		var later = function () { clearTimeout(retry); retry = setTimeout(resume, 10000); };
		window.addEventListener('online', resume);
		var save = function () {
			clearTimeout(timer);
			if (stopped) return $.Deferred().resolve().promise();
			if (saving) return saving.then(save);
			if (!dirty && lost === null) return $.Deferred().resolve().promise();
			// A save whose answer was lost goes again first, unchanged: the server answers with the revision holding it, so
			// neither a second draft nor a false conflict arises; the current state follows.
			var replay = lost !== null, payload = replay ? lost : data();
			if (!replay) dirty = false;
			show('saving');
			saving = $.ajax({ url: $compose.data('save'), type: 'POST', dataType: 'json', data: payload, timeout: 30000, dewawiBackground: true }).then(function (result) {
				saving = null;
				if (sent) return;
				failed = false;
				if (replay) lost = null;
				if (!result.id) { show('unsaved'); return; }
				var created = field('id').val() === '0';
				field('id').val(result.id);
				field('revision').val(result.revision);
				if (created && window.history.replaceState) window.history.replaceState(null, '', String($compose.data('edit')).replace('__ID__', result.id));
				if (dirty && replay) return save();
				var ed = editor();
				if (ed && !dirty) DewawiEditor.acknowledge(form.elements.body, ed.getContent());
				if (!dirty && window.Dewawi) Dewawi.setDirty(false);
				show(dirty ? 'unsaved' : 'saved');
				mentioned();
			}, function (xhr) {
				saving = null;
				if (sent) return;
				dirty = true;
				failed = true;
				var result = xhr.responseJSON || {};
				if (!xhr.status) {
					if (!replay) lost = payload;
					show('offline');
					later();
					return;
				}
				// The server answered: the request is settled (nothing was stored), only the current state remains to be saved.
				lost = null;
				if (xhr.status === 409 || xhr.status === 410) { stop(result); return; }
				$state.text(result.message || $compose.data('state-failed')).addClass('is-problem');
			});
			return saving;
		};
		// The shown state is on the server (after a running and a lost save): true when the next step may be submitted.
		var stored = function () {
			if (navigator.onLine === false) return $.Deferred().resolve(false).promise();
			return save().then(function () { return !failed && !stopped; });
		};
		var pending = function () { var input = $compose.find('[data-mail-file]')[0]; return !!(input && input.files && input.files.length); };
		// A chosen file is sent in the background with the shown state; the editor stays open until the server holds it.
		var upload = function () {
			if (uploading || sent || stopped) return;
			uploading = true;
			stored().then(function (ok) {
				if (stopped) { uploading = false; return; }
				if (!ok) { uploading = false; waiting = true; show('upload-offline'); later(); return; }
				show('uploading');
				var ed = editor();
				if (ed && ed._dewawiEdited) form.elements.body.value = ed.getContent();
				return $.ajax({ url: $compose.data('upload'), type: 'POST', dataType: 'json', data: new FormData(form), processData: false, contentType: false, timeout: 120000, dewawiBackground: true })
					.then(function (result) {
						sent = true;
						if (window.Dewawi) Dewawi.setDirty(false);
						// The editor's address keeps the list the message was answered from (ComposeController::carried()).
						var edit = new URL(String($compose.data('edit')).replace('__ID__', result.id), window.location.href);
						edit.searchParams.set('notice', 'uploaded');
						window.location.assign(edit.href);
					}, function (xhr) {
						uploading = false;
						var result = xhr.responseJSON || {};
						if (xhr.status === 409 || xhr.status === 410) { stop(result); return; }
						// A repeated upload after a lost answer attaches the file once (Mail_Service_Compose::upload()).
						if (!xhr.status) { waiting = true; show('upload-offline'); later(); return; }
						$state.text(result.message || $compose.data('state-failed')).addClass('is-problem');
					});
			});
		};
		var change = function () {
			if (stopped || sent) return;
			if (failed && !navigator.onLine) { dirty = true; if (window.Dewawi) Dewawi.setDirty(true); return; }
			dirty = true;
			if (window.Dewawi) Dewawi.setDirty(true);
			show('unsaved');
			clearTimeout(timer);
			timer = setTimeout(save, 2000);
		};
		// The choice of documents is no part of the draft: it is neither saved nor marks the draft as changed.
		$compose.on('input change', 'input:not([type=file]), select, textarea', function () { if (!$(this).closest('[data-mail-docs]').length) change(); });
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
		$compose.on('change', '[data-mail-file]', function () { if (this.files && this.files.length) upload(); });
		// Documents of the tenant: searched (manufacturer, item number, term), by folder or by package, in the language
		// chosen; each with the version proposed and why it cannot be attached. The choice is kept while browsing and
		// checked against the draft's limits before it is attached in one step (Mail_Service_Compose::attachDocuments()).
		var $docs = $compose.find('[data-mail-docs]');
		if ($docs.length) {
			var $docsList = $docs.find('[data-mail-docs-list]'), $docsNav = $docs.find('[data-mail-docs-nav]'), $docsStatus = $docs.find('[data-mail-docs-status]');
			var $docsTotal = $docs.find('[data-mail-docs-total]'), $docsAttach = $docs.find('[data-mail-docs-attach]'), $docsChosen = $docs.find('[data-mail-docs-chosen]');
			var docsText = function (key) { return String($docs.data('text-' + key) || ''); };
			var format = function (text, values) { var index = 0; return text.replace(/%(?:(\d)\$)?([ds])/g, function (match, position) { return String(values[position ? position - 1 : index++]); }); };
			var megabytes = function (bytes) {
				var locale = document.documentElement.lang || undefined;
				return bytes < 1048576 ? Math.max(1, Math.round(bytes / 1024)).toLocaleString(locale) + ' kB' : (bytes / 1048576).toLocaleString(locale, { maximumFractionDigits: 1 }) + ' MB';
			};
			var attached = $docs.data('attached') || [], chosen = {}, view = {}, sequence = 0, loaded = false, searchTimer = null;
			var total = function () {
				var ids = Object.keys(chosen), size = 0;
				ids.forEach(function (id) { size += chosen[id]; });
				var count = ids.length, files = Number($docs.data('count')) + count, bytes = Number($docs.data('size')) + size;
				var over = files > Number($docs.data('max-files')) || bytes > Number($docs.data('max-size'));
				$docsTotal.toggleClass('is-problem', over).text(!count ? '' : over ? format(docsText('over'), [$docs.data('max-files'), megabytes(Number($docs.data('max-size')))])
					: format(docsText('total'), [count, megabytes(size), files, $docs.data('max-files'), megabytes(bytes), megabytes(Number($docs.data('max-size')))]));
				$docsAttach.prop('disabled', !count || over).text(!count ? docsText('add') : count === 1 ? docsText('add-one') : format(docsText('add-many'), [count]));
				$docsChosen.empty();
				ids.forEach(function (id) { $('<input type="hidden" name="documents[]">').val(id).appendTo($docsChosen); });
			};
			var row = function (item, version, preselect) {
				var already = attached.indexOf(version.id) !== -1, usable = version.attachable && !already;
				if (preselect && usable && chosen[version.id] === undefined) chosen[version.id] = version.size;
				var $box = $('<input type="checkbox">').val(version.id).prop({ disabled: !usable, checked: usable && chosen[version.id] !== undefined }).attr('data-size', version.size);
				var meta = [version.filename, version.label ? format(docsText('version'), [version.label]) : '', version.language, version.sizeText].filter(Boolean).join(' · ');
				var note = already ? docsText('attached') : version.text;
				return $('<li class="dw-mail-docs__item">').toggleClass('is-off', !usable).append($('<label>').append($box, ' ',
					$('<span class="dw-mail-docs__head">').append($('<span class="dw-mail-docs__title">').text(item.title), item.details ? [' ', $('<span class="dw-mail-muted">').text(item.details)] : ''),
					$('<span class="dw-mail-docs__meta">').text(meta), note ? $('<span class="dw-mail-docs__note">').text(note) : '', item.place ? $('<span class="dw-mail-docs__place dw-mail-muted">').text(item.place) : ''));
			};
			var render = function (answer) {
				$docsNav.empty();
				var link = function (text, target, current) {
					return $('<button type="button" class="dw-mail-docs__link">').text(text).attr('aria-current', current ? 'true' : null).on('click', function () { load(target); });
				};
				if (answer.packages.length || answer.path.length || answer.folders.length || view.folder !== undefined || view.package !== undefined) {
					var $path = $('<div class="dw-mail-docs__path">').append(link(docsText('all'), {}, !answer.path.length && view.package === undefined && !view.q));
					answer.path.forEach(function (folder) { $path.append(' › ', link(folder.name, { folder: folder.id }, folder.id === view.folder)); });
					if (answer.title) $path.append(' › ', $('<strong>').text(answer.title));
					$docsNav.append($path);
					if (answer.folders.length) $docsNav.append($('<div class="dw-mail-docs__folders">').append(answer.folders.map(function (folder) { return link(folder.name, { folder: folder.id }); })));
					if (answer.packages.length && view.package === undefined) $docsNav.append($('<div class="dw-mail-docs__packages">').append($('<span class="dw-mail-muted">').text(docsText('packages') + ': '),
						answer.packages.map(function (pack) { return link(pack.name, { package: pack.id }); })));
				}
				$docsList.empty();
				answer.items.forEach(function (item) {
					if (item.versions.length > 1 || item.state === 'ambiguous') $docsList.append($('<li class="dw-mail-docs__item is-group">').append($('<span class="dw-mail-docs__title">').text(item.title), ' ', $('<span class="dw-mail-docs__note">').text(item.text)));
					if (!item.versions.length) $docsList.append($('<li class="dw-mail-docs__item is-off">').append($('<span class="dw-mail-docs__title">').text(item.title), ' ', $('<span class="dw-mail-docs__note">').text(item.text)));
					// A package proposes its sendable versions; ambiguous ones wait for the author's choice.
					item.versions.forEach(function (version) { $docsList.append(row(item, version, view.package !== undefined && item.state !== 'ambiguous')); });
				});
				$docsStatus.text(answer.items.length ? (answer.partial ? docsText('partial') : '') : (view.q || view.folder !== undefined || view.package !== undefined ? docsText('empty') : (answer.packages.length || answer.folders.length ? docsText('start') : docsText('start-search'))));
				total();
			};
			var load = function (target) {
				view = target || {};
				var mine = ++sequence;
				$docsStatus.text(docsText('loading'));
				$.ajax({ url: $docs.data('mail-docs'), type: 'GET', dataType: 'json', timeout: 30000, dewawiBackground: true,
					data: $.extend({ language: $docs.find('[data-mail-docs-language]').val() }, view) }).then(function (answer) {
					if (mine === sequence) render(answer);
				}, function (xhr) {
					if (mine !== sequence) return;
					$docsList.empty();
					$docsStatus.text((xhr.responseJSON && xhr.responseJSON.message) || docsText('failed'));
				});
			};
			$docs.on('toggle', function () { if (this.open && !loaded) { loaded = true; load({}); } });
			$docs.on('input', '[data-mail-docs-query]', function () {
				var query = this.value.trim();
				clearTimeout(searchTimer);
				searchTimer = setTimeout(function () { load(query.length >= 2 ? { q: query } : {}); }, 300);
			});
			// Enter searches at once and never submits the draft.
			$docs.on('keydown', '[data-mail-docs-query]', function (event) {
				if (event.key !== 'Enter') return;
				event.preventDefault();
				clearTimeout(searchTimer);
				var query = this.value.trim();
				load(query.length >= 2 ? { q: query } : {});
			});
			$docs.on('change', '[data-mail-docs-language]', function () { load(view); });
			$docsList.on('change', 'input[type=checkbox]', function () {
				if (this.checked) chosen[this.value] = Number($(this).attr('data-size')); else delete chosen[this.value];
				total();
			});
		}
		// Every other button submits the shown state once the server holds it; without a connection nothing is submitted and
		// the editor stays as it is. Sending is submitted once.
		$compose.on('click', 'button[type=submit]', function (event) {
			var button = this;
			if (button.dataset.mailReady === '1') { delete button.dataset.mailReady; return; }
			if ($(button).is('[data-mail-discard]') && !window.confirm($compose.data('confirm-discard'))) { event.preventDefault(); return; }
			event.preventDefault();
			if (sent || busy) return;
			if ($(button).is('[data-mail-upload]')) { upload(); return; }
			// A chosen file not attached yet is attached first; nothing is sent without it.
			if ($(button).is('[data-mail-send]') && pending()) { upload(); return; }
			clearTimeout(timer);
			var ed = editor();
			if (ed && ed._dewawiEdited) form.elements.body.value = ed.getContent();
			busy = true;
			stored().then(function (ok) {
				busy = false;
				if (stopped) return;
				if (!ok) { show('step-offline'); later(); return; }
				sent = true;
				if (window.Dewawi) { Dewawi.setDirty(false); Dewawi.nativeSubmission = true; }
				$compose.find('button[type=submit]').not(button).not(':disabled').prop('disabled', true).attr('data-mail-held', '');
				button.dataset.mailReady = '1';
				button.click();
			});
		});
		// Back to this page from the browser's history (e.g. after a request that failed): the editor works again; a repeated
		// request finds the known draft and attempt.
		window.addEventListener('pageshow', function (event) {
			if (!event.persisted) return;
			sent = busy = uploading = false;
			$compose.find('[data-mail-held]').prop('disabled', false).removeAttr('data-mail-held');
		});
	}
	// A draft whose original is no longer readable: discarding it is confirmed as in the editor.
	// Documents to take with a reply suggestion: the button names how many go along; a suggestion that says something is
	// attached is pointed out while none is chosen.
	$(document).on('change', '[data-mail-reply-suggest-docs] input[type=checkbox]', function () {
		var $form = $(this.form), count = $form.find('[data-mail-reply-suggest-docs] input:checked').length, $with = $form.find('[data-mail-reply-suggest-with]');
		$with.prop('disabled', !count).text(String($with.attr(count === 1 ? 'data-one' : 'data-more')).replace('%d', count));
		$form.find('[data-mail-reply-suggest-mentions]').prop('hidden', count > 0);
	});
	$('form[data-mail-orphan]').on('click', '[data-mail-discard]', function (event) {
		if (!window.confirm($(this.form).data('confirm-discard'))) event.preventDefault();
	});
});
