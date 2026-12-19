/* The tenant's documents ("Unterlagen"): choosing files, the pops of the managers and the folder panel on phones. */
$(function () {
	// The folder panel is a collapsible list on small screens only; it starts closed there.
	var $nav = $('[data-documents-nav]'), small = window.matchMedia('(max-width: 767px)');
	if ($nav.length) {
		if (small.matches) $nav.prop('open', false);
		$nav.children('summary').on('click', function (event) { if (!small.matches) event.preventDefault(); });
	}
	// Documents: the bar for chosen files shows once one is chosen and says how many; one pop is open at a time and
	// Escape or a click beside it closes it. Both work on the list as the import shows it again (refresh below).
	var chosen = function () {
		var $docs = $('form[data-documents-list]');
		if (!$docs.length) return;
		var $bar = $docs.find('[data-documents-bulk]'), $chosen = $bar.find('[data-documents-chosen]');
		var count = $docs.find('[data-documents-pick]:checked').length, all = $docs.find('[data-documents-pick]').length;
		$bar.prop('hidden', count === 0);
		$chosen.text(count === 1 ? $chosen.data('one') : String($chosen.data('many')).replace('%d', count));
		$docs.find('[data-documents-all]').prop({ checked: count !== 0 && count === all, indeterminate: count !== 0 && count !== all });
	};
	$(document).on('change', 'form[data-documents-list] [data-documents-all]', function () { $(this.form).find('[data-documents-pick]').prop('checked', this.checked); chosen(); })
		.on('change', 'form[data-documents-list] [data-documents-pick]', chosen);
	chosen();
	// Upload: files or a whole folder with its subfolders are checked first (new, new version, unchanged, unclear or not
	// taken and why), then sent one part after the other below the server's limits, with progress. Every file is counted
	// once by what became of it; an error of all files (storage, database, right, folder) stops the import and says so.
	// Trying again first asks the server what is stored by now, so nothing is kept twice. A new choice starts over.
	var $import = $('[data-documents-import]');
	if ($import.length && window.FormData && window.fetch) {
		var $form = $import.closest('form'), limits = $import.data('limits'), queue = [], running = false, stop = false, generation = 0, halted = '';
		var $summary = $import.find('[data-import-summary]'), $list = $import.find('[data-import-list]'), $progress = $import.find('progress'), $details = $import.find('.dw-documents__import-details');
		var $start = $import.find('[data-import-start]'), $halt = $import.find('[data-import-halt]'), $state = $import.find('[data-import-state]'), $only = $import.find('[data-import-problems]');
		var $pickers = $form.find('input[type=file]');
		var folder = function () { return $form.find('[name=folder]').val() || ''; };
		var say = function (key, first, second) { return String($import.data(key) || '').replace('%1$d', first).replace('%2$d', second).replace('%d', first).replace('%s', first); };
		var SAVED = ['added', 'version', 'placed'], FORMAT = ['type', 'macros', 'defect'], STATES = SAVED.concat(['unchanged', 'exists', 'skipped', 'failed', 'untried']);
		var AGAIN = ['failed', 'unclear', 'untried', 'open'], PROBLEMS = AGAIN.concat(['samefailed', 'sameopen', 'exists', 'format', 'skipped']);
		var SUMMARY = ['saved', 'failedcount', 'untried', 'unclear', 'unchanged', 'same', 'samefailed', 'sameopen', 'exists', 'format', 'skipped'];
		var $picker = $form.find('#dw-documents-folder');
		if ('webkitdirectory' in $picker[0]) $form.find('[data-documents-folder-pick]').add($picker).prop('hidden', false);
		$form.find('[data-documents-upload-send]').prop('hidden', true);
		// The SHA-256 of a file, one after the other to keep memory low; '' where the browser cannot tell (not a secure page).
		var hash = function (file) {
			if (!window.crypto || !crypto.subtle || file.size > limits.size) return Promise.resolve('');
			return file.arrayBuffer().then(function (buffer) { return crypto.subtle.digest('SHA-256', buffer); })
				.then(function (digest) { return Array.prototype.map.call(new Uint8Array(digest), function (b) { return ('0' + b.toString(16)).slice(-2); }).join(''); }, function () { return ''; });
		};
		// What became of an entry: saved, unchanged, exists, format, skipped, failed, unclear (the answer was lost), untried,
		// open (not sent yet), or for content twice in the choice what became of the first one (same, samefailed, sameopen).
		var outcome = function (entry) {
			var result = entry.result;
			if (result) return SAVED.indexOf(result.state) >= 0 ? 'saved' : result.state === 'skipped' ? (FORMAT.indexOf(result.reason) >= 0 ? 'format' : 'skipped') : result.state;
			if (entry.same) {
				var first = outcome(entry.same);
				return ['saved', 'unchanged', 'exists'].indexOf(first) >= 0 ? 'same' : first === 'failed' || first === 'unclear' ? 'samefailed' : 'sameopen';
			}
			if (entry.check.take) return 'open';
			return entry.check.state === 'unchanged' ? 'unchanged' : FORMAT.indexOf(entry.check.reason) >= 0 ? 'format' : 'skipped';
		};
		var show = function () {
			var counts = {}, sent = false, done = 0;
			queue.forEach(function (entry) { var kind = outcome(entry); counts[kind] = (counts[kind] || 0) + 1; if (entry.result) { sent = true; done++; } });
			queue.forEach(function (entry) {
				var kind = outcome(entry), text = entry.result ? entry.result.text : entry.same && kind !== 'sameopen' ? say('row' + kind, entry.same.path) : entry.check.text;
				entry.$row.attr('data-import-state', kind).attr('data-import-problem', sent && PROBLEMS.indexOf(kind) >= 0 ? '1' : null).find('.dw-documents__import-result').text(text);
			});
			var open = counts.open || 0, again = 0;
			AGAIN.forEach(function (kind) { again += counts[kind] || 0; });
			if (sent) {
				// Each file once: what was not sent after a stop counts as not tried.
				counts.saved = counts.saved || 0; counts.failedcount = counts.failed; counts.untried = (counts.untried || 0) + (running ? 0 : open);
				$summary.text(SUMMARY.filter(function (key) { return key === 'saved' || counts[key]; }).map(function (key) { return say(key, counts[key]); }).join(' · '));
			}
			$progress.attr({ max: Math.max(1, done + open), value: done }).prop('hidden', !running && !sent);
			$state.text(running ? say('running', done, done + open) : halted ? say('halted', halted) : !sent ? '' : open ? say('paused', done, done + open) : $import.data(again ? 'problems' : 'finished'));
			$start.prop('hidden', running || !again).text(!sent ? say('take', open) : again > open ? say('retry', again) : say('continue', open));
			$halt.prop('hidden', !running);
			$only.closest('label').prop('hidden', !sent || !$list.find('[data-import-problem]').length);
		};
		var ask = function (entries) {
			return $.ajax({ url: $import.data('documents-import'), method: 'POST', dataType: 'json', data: { op: 'check', folder: folder(),
				files: JSON.stringify(entries.map(function (entry) { return { path: entry.path, size: entry.file.size, sha: entry.sha }; })) } });
		};
		var checked = function (answer, entries) { return answer && Array.isArray(answer.files) && answer.files.length === entries.length; };
		// The answer of the check for $entries; same points to the entry whose content it shares.
		var take = function (answer, entries) {
			entries.forEach(function (entry, index) { entry.check = answer.files[index]; entry.result = null; entry.same = typeof entry.check.same === 'number' ? entries[entry.check.same] : null; });
		};
		var check = function (files) {
			if (running) return;
			var run = ++generation;
			queue = []; halted = ''; $list.empty().removeClass('is-problems'); $only.prop('checked', false); $import.prop('hidden', false); $state.text(''); $start.prop('hidden', true); $progress.prop('hidden', true);
			$summary.text($import.data('checking'));
			var entries = [];
			files.reduce(function (chain, file) {
				return chain.then(function () { if (run === generation) return hash(file).then(function (sha) { entries.push({ file: file, path: file.webkitRelativePath || file.name, sha: sha }); }); });
			}, Promise.resolve()).then(function () { return run === generation ? ask(entries) : null; }).then(function (answer) {
				if (run !== generation) return;
				if (!checked(answer, entries)) { $summary.text($import.data('failed')); return; }
				take(answer, entries);
				entries.forEach(function (entry) {
					entry.$row = $('<li class="dw-documents__import-row">').append($('<span class="dw-documents__import-name">').text(entry.path), ' ', $('<span class="dw-documents__import-result">')).appendTo($list);
				});
				queue = entries;
				$summary.text(answer.summary || $import.data('nothing'));
				show();
			}, function (xhr) { if (run === generation) $summary.text(xhr && xhr.responseJSON && xhr.responseJSON.error || $import.data('failed')); });
		};
		// The answer to a part: one result per file sent, in order; anything else leaves unclear what was kept.
		var answered = function (answer, part) {
			return answer && Array.isArray(answer.files) && answer.files.length === part.length && answer.files.every(function (result, index) {
				return result && result.path === part[index].path && STATES.indexOf(result.state) >= 0 && typeof result.text === 'string';
			});
		};
		var unclear = function (part) {
			part.forEach(function (entry) { entry.result = { state: 'unclear', text: $import.data('rowunclear') }; });
			halted = $import.data('lost'); stop = true;
		};
		var send = function (run) {
			if (run !== generation) return;
			var part = [], bytes = 0;
			queue.forEach(function (entry) {
				if (entry.result || entry.same || !entry.check.take || part.length >= limits.files || (part.length && bytes + entry.file.size > limits.bytes)) return;
				part.push(entry); bytes += entry.file.size;
			});
			if (!part.length || stop) { finish(); return; }
			var data = new FormData();
			data.append('folder', folder());
			part.forEach(function (entry) { data.append('paths[]', entry.path); data.append('files[]', entry.file, entry.file.name); });
			$.ajax({ url: $import.data('documents-import'), method: 'POST', data: data, processData: false, contentType: false, dataType: 'json' }).then(function (answer) {
				if (run !== generation) return;
				if (!answered(answer, part)) { unclear(part); return; }
				answer.files.forEach(function (result, index) { part[index].result = result; });
				if (answer.halt) { halted = answer.halt; stop = true; }
			}, function (xhr) {
				if (run !== generation) return;
				// Refused before any file was taken (right, token, limits): nothing of the part is kept. Else it is unclear.
				var error = xhr && xhr.status >= 400 && xhr.status < 500 && xhr.responseJSON && xhr.responseJSON.error;
				if (!error) { unclear(part); return; }
				part.forEach(function (entry) { entry.result = { state: 'failed', text: error }; });
				halted = error; stop = true;
			}).always(function () { if (run === generation) { show(); send(run); } });
		};
		// The folders and the list of the page as they are now, in the same view (folder or search); the upload stays as it is.
		var refresh = function () {
			$.get(window.location.href).then(function (html) {
				var page = new DOMParser().parseFromString(html, 'text/html'), nav = page.querySelector('[data-documents-nav] nav'), tools = page.querySelector('.dw-documents__tools');
				var $tools = $('.dw-documents__tools'), parent = page.querySelector('#dw-documents-parent'), scope = page.querySelector('[data-documents-scope]');
				if (!nav || !tools || !$tools.length) return;
				$('[data-documents-nav] nav').replaceWith(document.importNode(nav, true));
				$tools.nextAll().remove();
				var after = [];
				for (var node = tools.nextElementSibling; node; node = node.nextElementSibling) after.push(document.importNode(node, true));
				$tools.after(after);
				if (parent) $('#dw-documents-parent').html(parent.innerHTML);
				if (scope) $('[data-documents-scope]').text(scope.textContent);
				chosen();
			});
		};
		var finish = function () {
			running = false;
			$pickers.prop('disabled', false);
			show();
			if ($list.find('[data-import-problem]').length) $details.prop('open', true);
			if (queue.some(function (entry) { return entry.result && SAVED.indexOf(entry.result.state) >= 0; })) refresh();
		};
		var begin = function () { running = true; stop = false; halted = ''; $pickers.prop('disabled', true); show(); send(generation); };
		$form.on('change', 'input[type=file]', function () { var files = Array.prototype.slice.call(this.files); this.value = ''; if (files.length) check(files); });
		$start.on('click', function () {
			if (running) return;
			if (!queue.some(function (entry) { return entry.result; })) { begin(); return; }
			// Again: what failed, was not tried or whose answer was lost, after asking what the server holds by now.
			var again = queue.filter(function (entry) { return AGAIN.concat(['samefailed', 'sameopen']).indexOf(outcome(entry)) >= 0; }), run = generation;
			running = true; halted = ''; $pickers.prop('disabled', true); show(); $state.text($import.data('recheck'));
			ask(again).then(function (answer) {
				if (run !== generation) return;
				if (!checked(answer, again)) { running = false; halted = $import.data('failed'); finish(); return; }
				take(answer, again);
				begin();
			}, function (xhr) { if (run === generation) { halted = xhr && xhr.responseJSON && xhr.responseJSON.error || $import.data('lost'); finish(); } });
		});
		$halt.on('click', function () { stop = true; $state.text($import.data('stopping')); });
		$only.on('change', function () { $list.toggleClass('is-problems', this.checked); });
		$form.on('submit', function (event) { event.preventDefault(); });
		window.addEventListener('beforeunload', function (event) { if (running) { event.preventDefault(); event.returnValue = ''; } });
	}
	// One pop at a time (toggle does not bubble: caught on the way down).
	document.addEventListener('toggle', function (event) {
		var pop = event.target;
		if (pop.open && pop.classList && pop.classList.contains('dw-documents__pop')) $('.dw-documents__pop[open]').not(pop).prop('open', false);
	}, true);
	$(document).on('keydown', function (event) {
		var $open = $('.dw-documents__pop[open]');
		if (event.key !== 'Escape' || !$open.length) return;
		$open.prop('open', false).children('summary').trigger('focus');
	}).on('click', function (event) {
		$('.dw-documents__pop[open]').filter(function () { return !this.contains(event.target); }).prop('open', false);
	});
});
