// Inquiry form administration: checks changed field JSON before the one checked save and marks unsaved changes.
(function() {
	'use strict';

	// Offset of the first JSON syntax error (browser messages do not always name one), or -1 for valid JSON.
	function errorOffset(text) {
		var i = 0;
		var fail = function() { throw i; };
		var space = function() { while(i < text.length && ' \t\n\r'.indexOf(text[i]) >= 0) i++; };
		var literal = function(word) { if(text.substr(i, word.length) !== word) fail(); i += word.length; };
		var string = function() {
			if(text[i] !== '"') fail();
			for(i++; i < text.length && text[i] !== '"'; i++) {
				if(text.charCodeAt(i) < 32) fail();
				if(text[i] === '\\') { i++; if('"\\/bfnrt'.indexOf(text[i]) < 0 && !(text[i] === 'u' && /^[0-9a-fA-F]{4}$/.test(text.substr(i + 1, 4)))) fail(); if(text[i] === 'u') i += 4; }
			}
			if(text[i] !== '"') fail();
			i++;
		};
		var value = function() {
			space();
			var c = text[i];
			if(c === '{' || c === '[') {
				var close = c === '{' ? '}' : ']';
				i++; space();
				if(text[i] === close) { i++; return; }
				for(;;) {
					if(c === '{') { space(); string(); space(); if(text[i] !== ':') fail(); i++; }
					value(); space();
					if(text[i] === ',') { i++; continue; }
					if(text[i] !== close) fail();
					i++; return;
				}
			}
			if(c === '"') return string();
			if(c === 't') return literal('true');
			if(c === 'f') return literal('false');
			if(c === 'n') return literal('null');
			var number = /^-?(0|[1-9]\d*)(\.\d+)?([eE][+-]?\d+)?/.exec(text.slice(i));
			if(!number) fail();
			i += number[0].length;
		};
		try { value(); space(); if(i < text.length) fail(); return -1; }
		catch(offset) { return typeof offset === 'number' ? offset : -1; }
	}

	document.addEventListener('DOMContentLoaded', function() {
		var form = document.querySelector('[data-inquiry-form-editor]');
		if(!form) return;
		var json = form.querySelector('[data-inquiry-form-json]');
		var error = form.querySelector('[data-inquiry-form-json-error]');
		var unsaved = form.querySelector('[data-inquiry-form-unsaved]');
		var initial = {}, pending = unsaved && !unsaved.hidden;
		var lines = function(text) { return text.replace(/\r\n?/g, '\n'); };
		// The stored definition as shown; a proposal or a rejected draft is not stored and is always checked.
		var stored = form.hasAttribute('data-inquiry-form-draft') ? null : lines(json.value);
		Array.prototype.forEach.call(form.querySelectorAll('input[name], textarea[name]'), function(field) { initial[field.name] = field.value; });
		form.addEventListener('input', function() {
			var changed = Object.keys(initial).some(function(name) { return form.elements[name].value !== initial[name]; });
			if(unsaved) unsaved.hidden = !changed && !pending;
			if(!error.hidden) error.hidden = true;
		});
		form.addEventListener('submit', function(event) {
			// An unchanged stored definition, even a broken one, is kept by the server: title and introduction stay editable.
			if(stored !== null && lines(json.value) === stored) return;
			try { JSON.parse(json.value); return; } catch(exception) { event.preventDefault(); }
			var offset = Math.max(0, errorOffset(json.value));
			var before = json.value.slice(0, offset).split('\n');
			json.closest('details').open = true;
			error.textContent = form.getAttribute('data-json-error') + ' ' + form.getAttribute('data-json-position').replace('%1$s', before.length).replace('%2$s', before[before.length - 1].length + 1);
			error.hidden = false;
			json.focus();
			json.setSelectionRange(offset, offset);
		});
	});
})();
