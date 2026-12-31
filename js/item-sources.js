// Manufacturer documents (items/item/import?format=source, partials/source-page.phtml): each chosen PDF is sent in parts
// (start, parts, finish); a part that fails is sent again once, an answer with a code stops the file with its message.
// A sent file is followed until the background step has stored it; the list of the case is refreshed while a file waits
// or is read. The server checks everything again.
jQuery(function ($) {
	// Choosing a manufacturer shows its documents; without script the form has its own button.
	$('#source-manufacturer').on('change', function () { this.form.submit(); });
	var $drop = $('[data-source-upload]'), $files = $('[data-source-files]');
	if (!$drop.length && !$files.length) return;
	var text = function (name) { return $drop.attr('data-text-' + name) || ''; };
	var message = function (xhr) { return xhr.responseJSON && xhr.responseJSON.message ? xhr.responseJSON.message : text('failed'); };
	var post = function (data, extra) { return $.ajax($.extend({url: $drop.attr('data-url') || $files.attr('data-url'), type: 'POST', data: data, dataType: 'json'}, extra || {})); };
	var timer = null;
	// Leaving the page while a file is still being sent would cancel it; once sent, the background step stores it anyway.
	var leave = function (event) { event.preventDefault(); event.returnValue = ''; };

	var refresh = function () {
		var c = $files.attr('data-case');
		if (!c) return;
		post({op: 'files', 'case': c}, {dewawiBackground: true}).done(function (response) {
			$files.html(response.html);
			// While a file waits or is being read, look again in a few seconds.
			clearTimeout(timer);
			if ($files.find('[data-source-state="pending"], [data-source-state="running"]').length) timer = setTimeout(refresh, 5000);
		});
	};

	var send = function (file, $line) {
		var show = function (state, detail) { $line.attr('data-state', state).find('[data-line-state]').text(detail); };
		// A sent file waits for the background step, which stores it in the documents and the case or names its reason.
		var follow = function (token) {
			post({op: 'status', token: token}, {dewawiBackground: true}).done(function (status) {
				if (status.file) { show('stored', text('stored')); refresh(); return; }
				if (status.result) { show('failed', status.message || text('failed')); return; }
				setTimeout(function () { follow(token); }, 5000);
			});
		};
		if (!/\.pdf$/i.test(file.name)) return $.Deferred().resolve(show('failed', text('type')));
		if (file.size > Number($drop.attr('data-limit'))) return $.Deferred().resolve(show('failed', text('large')));
		var done = $.Deferred(), tries = 0;
		var begin = function () { post({op: 'start', manufacturerid: $drop.attr('data-manufacturer'), name: file.name, size: file.size}).done(started).fail(function (xhr) {
			// While earlier files wait for the background step there may be no room yet: try again for ten minutes.
			if (xhr.responseJSON && xhr.responseJSON.error === 'quota' && ++tries <= 40) { show('waiting', text('waiting')); setTimeout(begin, 15000); return; }
			show('failed', message(xhr));
			done.resolve();
		}); };
		var started = function (start) {
			$files.attr('data-case', start['case']);
			$drop.attr('data-case', start['case']);
			var part = Number(start.part), index = 0, retried = false;
			var next = function () {
				index++;
				if (index > start.parts) {
					post({op: 'finish', token: start.token}).done(function () { show('sent', text('sent')); follow(start.token); done.resolve(); })
						.fail(function (xhr) { show('failed', message(xhr)); done.resolve(); });
					return;
				}
				// The text is a sprintf format in the catalogues: %s stands for the share, %% for the percent sign.
				show('sending', text('sending').replace('%s', String(Math.floor((index - 1) * 100 / start.parts))).replace('%%', '%'));
				$.ajax({url: $drop.attr('data-url') + '&op=part', type: 'POST', data: file.slice((index - 1) * part, index * part), processData: false, contentType: 'application/octet-stream',
					headers: {'X-Source-Token': start.token, 'X-Source-Part': String(index)}, dataType: 'json'})
					.done(function () { retried = false; next(); })
					.fail(function (xhr) {
						// A broken connection is tried once more; a code from the server ends the file.
						if (!xhr.responseJSON && !retried) { retried = true; index--; setTimeout(next, 2000); return; }
						show('failed', message(xhr));
						post({op: 'cancel', token: start.token});
						done.resolve();
					});
			};
			next();
		};
		begin();
		return done.promise();
	};

	$drop.on('change', 'input[type="file"]', function () {
		var input = this, files = Array.prototype.slice.call(input.files || []), $list = $drop.find('.dw-source-progress');
		if (!files.length) return;
		$(input).prop('disabled', true);
		window.addEventListener('beforeunload', leave);
		// One file after the other, each with its own line.
		var chain = $.Deferred().resolve().promise();
		files.forEach(function (file) {
			var $line = $('<li>').append($('<span>').text(file.name + ': '), $('<span data-line-state>').text(text('waiting'))).appendTo($list);
			chain = chain.then(function () { return send(file, $line); });
		});
		chain.always(function () { window.removeEventListener('beforeunload', leave); input.value = ''; $(input).prop('disabled', false); });
	});

	if ($files.find('[data-source-state="pending"], [data-source-state="running"]').length) timer = setTimeout(refresh, 5000);
});
