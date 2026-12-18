/* The tenant's documents ("Unterlagen"): choosing files, the pops of the managers and the folder panel on phones. */
$(function () {
	// The folder panel is a collapsible list on small screens only; it starts closed there.
	var $nav = $('[data-documents-nav]'), small = window.matchMedia('(max-width: 767px)');
	if ($nav.length) {
		if (small.matches) $nav.prop('open', false);
		$nav.children('summary').on('click', function (event) { if (!small.matches) event.preventDefault(); });
	}
	// Documents: the bar for chosen files shows once one is chosen and says how many; one pop is open at a time and
	// Escape or a click beside it closes it.
	var $docs = $('form[data-documents-list]');
	if ($docs.length) {
		var $bar = $docs.find('[data-documents-bulk]'), $chosen = $bar.find('[data-documents-chosen]');
		var chosen = function () {
			var count = $docs.find('[data-documents-pick]:checked').length, all = $docs.find('[data-documents-pick]').length;
			$bar.prop('hidden', count === 0);
			$chosen.text(count === 1 ? $chosen.data('one') : String($chosen.data('many')).replace('%d', count));
			$docs.find('[data-documents-all]').prop({ checked: count !== 0 && count === all, indeterminate: count !== 0 && count !== all });
		};
		$docs.on('change', '[data-documents-all]', function () { $docs.find('[data-documents-pick]').prop('checked', this.checked); chosen(); })
			.on('change', '[data-documents-pick]', chosen);
		chosen();
	}
	// Upload: files or a whole folder with its subfolders are checked first (new, new version, unchanged, unclear or not
	// taken and why), then sent one part after the other below the server's limits, with progress. Stopping ends after the
	// part on its way; continuing sends what is left and again what failed. Choosing the same folder again skips what is
	// already there (found by content). Every file shows its own result.
	var $import = $('[data-documents-import]');
	if ($import.length && window.FormData && window.fetch) {
		var $form = $import.closest('form'), limits = $import.data('limits'), queue = [], running = false, stop = false;
		var $summary = $import.find('[data-import-summary]'), $list = $import.find('[data-import-list]'), $progress = $import.find('progress');
		var $start = $import.find('[data-import-start]'), $halt = $import.find('[data-import-halt]'), $state = $import.find('[data-import-state]');
		var folder = function () { return $form.find('[name=folder]').val() || ''; };
		var say = function (key, done, total) { return String($import.data(key) || '').replace('%1$d', done).replace('%2$d', total).replace('%d', done); };
		var $picker = $form.find('#dw-documents-folder');
		if ('webkitdirectory' in $picker[0]) $form.find('[data-documents-folder-pick]').add($picker).prop('hidden', false);
		$form.find('[data-documents-upload-send]').prop('hidden', true);
		// The SHA-256 of a file, one after the other to keep memory low; '' where the browser cannot tell (not a secure page).
		var hash = function (file) {
			if (!window.crypto || !crypto.subtle || file.size > limits.size) return Promise.resolve('');
			return file.arrayBuffer().then(function (buffer) { return crypto.subtle.digest('SHA-256', buffer); })
				.then(function (digest) { return Array.prototype.map.call(new Uint8Array(digest), function (b) { return ('0' + b.toString(16)).slice(-2); }).join(''); }, function () { return ''; });
		};
		var show = function () {
			var done = 0, open = 0;
			queue.forEach(function (entry) {
				if (entry.result) done++; else if (entry.check.take) open++;
				var result = entry.result || entry.check;
				entry.$row.attr('data-import-state', result.state).find('.dw-documents__import-result').text(result.text);
			});
			$progress.attr({ max: Math.max(1, done + open), value: done }).prop('hidden', !running && !done);
			$state.text(running ? say('running', done, done + open) : done ? say(open ? 'paused' : 'finished', done, done + open) : '');
			$start.prop('hidden', running || !open).text(say(done ? 'continue' : 'take', open));
			$halt.prop('hidden', !running);
		};
		var check = function (files) {
			if (running) return;
			queue = []; $list.empty(); $import.prop('hidden', false); $state.text(''); $start.prop('hidden', true); $summary.text($import.data('checking'));
			files.reduce(function (chain, file) {
				return chain.then(function () { return hash(file).then(function (sha) { queue.push({ file: file, path: file.webkitRelativePath || file.name, sha: sha }); }); });
			}, Promise.resolve()).then(function () {
				return $.ajax({ url: $import.data('documents-import'), method: 'POST', dataType: 'json', data: { op: 'check', folder: folder(),
					files: JSON.stringify(queue.map(function (entry) { return { path: entry.path, size: entry.file.size, sha: entry.sha }; })) } });
			}).then(function (answer) {
				queue.forEach(function (entry, index) {
					entry.check = answer.files[index];
					entry.$row = $('<li class="dw-documents__import-row">').append($('<span class="dw-documents__import-name">').text(entry.path), ' ', $('<span class="dw-documents__import-result">')).appendTo($list);
				});
				$summary.text(answer.summary || $import.data('nothing'));
				show();
			}, function (xhr) { queue = []; $summary.text(xhr && xhr.responseJSON && xhr.responseJSON.error || $import.data('failed')); });
		};
		var send = function () {
			var part = [], bytes = 0;
			queue.forEach(function (entry) {
				if (entry.result || !entry.check.take || part.length >= limits.files || (part.length && bytes + entry.file.size > limits.bytes)) return;
				part.push(entry); bytes += entry.file.size;
			});
			if (!part.length || stop) { running = false; show(); return; }
			var data = new FormData();
			data.append('folder', folder());
			part.forEach(function (entry) { data.append('paths[]', entry.path); data.append('files[]', entry.file, entry.file.name); });
			$.ajax({ url: $import.data('documents-import'), method: 'POST', data: data, processData: false, contentType: false, dataType: 'json' })
				.then(function (answer) { answer.files.forEach(function (result, index) { part[index].result = result; }); }, function (xhr) {
					var text = xhr && xhr.responseJSON && xhr.responseJSON.error || $import.data('lost');
					part.forEach(function (entry) { entry.result = { state: 'failed', text: text }; });
					stop = true;
				}).always(function () { show(); send(); });
		};
		$form.on('change', 'input[type=file]', function () { var files = Array.prototype.slice.call(this.files); this.value = ''; if (files.length) check(files); });
		$start.on('click', function () {
			// Files lost on the way are sent again.
			queue.forEach(function (entry) { if (entry.result && entry.result.state === 'failed') entry.result = null; });
			running = true; stop = false; show(); send();
		});
		$halt.on('click', function () { stop = true; $state.text($import.data('stopping')); });
		$form.on('submit', function (event) { event.preventDefault(); });
		window.addEventListener('beforeunload', function (event) { if (running) { event.preventDefault(); event.returnValue = ''; } });
	}
	var $pops = $('.dw-documents__pop');
	if ($pops.length) {
		$pops.on('toggle', function () { if (this.open) $pops.not(this).prop('open', false); });
		$(document).on('keydown', function (event) {
			var $open = $pops.filter('[open]');
			if (event.key !== 'Escape' || !$open.length) return;
			$open.prop('open', false).children('summary').trigger('focus');
		}).on('click', function (event) {
			$pops.filter('[open]').filter(function () { return !this.contains(event.target); }).prop('open', false);
		});
	}
});
