var contentCache = window.contentCache || {};

function scheduleEditorSave(editor) {
	var $field = $(editor.targetElm);
	if (!editor._dewawiReady || !document.documentElement.contains(editor.targetElm) || editor.mode.isReadOnly() || editor.targetElm.readOnly || editor.targetElm.disabled) return;
	var value = editor.getContent();
	if (value === contentCache[editor.id] && !$field.is('[data-autosave-unsaved]')) return;
	editor._dewawiEdited = true;
	editor.targetElm.value = value;
	editor.setDirty(true);
	$field.attr('data-autosave-unsaved', 'true');
	if ($field.is('[data-autosave="false"]') || $field.closest('form').is('[data-autosave="false"]')) {
		if (window.Dewawi) Dewawi.setDirty(true);
		return;
	}
	Dewawi.setDirty(true);
	clearTimeout(editor._dewawiSaveTimer);
	editor._dewawiSaveTimer = setTimeout(function () { saveEditor(editor); }, 1000);
}

function saveEditor(editor) {
	var field = editor.targetElm;
	var $field = $(field);
	if (editor.mode.isReadOnly() || field.readOnly || field.disabled || !document.documentElement.contains(field)) return;
	if ($field.is('[data-autosave="false"]') || $field.closest('form').is('[data-autosave="false"]')) return;
	var value = editor.getContent();
	if (value === contentCache[editor.id] && !$field.is('[data-autosave-unsaved]')) return;
	Dewawi.setDirty(true);
	var data = {};
	data[field.name] = value;
	var response = edit(data, null, undefined, $field);
	if (response && response.ok !== false && response.saved !== false && !response.errors && (response.ok === true || response.saved === true)) {
		acknowledgeEditorSave(editor, value);
	}
}

function acknowledgeEditorSave(editor, value) {
	contentCache[editor.id] = value;
	if (editor.getContent() !== value) return;
	$(editor.targetElm).removeAttr('data-autosave-unsaved');
	editor.setDirty(false);
	if (window.Dewawi) Dewawi.setDirty(false);
}

(function ($) {
	'use strict';
	if (window.DewawiEditor) return;
	var config;
	var loading;
	var watching = false;

	function setup(editor) {
		editor._dewawiOriginal = editor.getElement().value;
		editor.on('GetContent', function (event) {
			// Opening or submitting an untouched field must preserve its stored bytes.
			if (event.save && !editor._dewawiEdited) event.content = editor._dewawiOriginal;
		});
		editor.on('init', function () {
			contentCache[editor.id] = editor.getContent();
			editor.targetElm.value = editor._dewawiOriginal;
			editor._dewawiReady = true;
			readonly(editor);
			var status = editor.getContainer().querySelector('.tox-statusbar__text-container');
			if (status) {
				var link = document.createElement('a');
				link.href = config.sourceUrl;
				link.target = '_blank';
				link.rel = 'noopener';
				link.className = 'tox-statusbar__branding';
				link.textContent = config.options.language === 'de' ? 'Lizenz und Quellcode' : 'License and source';
				status.appendChild(link);
			}
		});
		editor.on('input change', function () { scheduleEditorSave(editor); });
		editor.on('Undo Redo ExecCommand', function () { scheduleEditorSave(editor); });
		editor.on('remove', function () {
			clearTimeout(editor._dewawiSaveTimer);
			delete contentCache[editor.id];
		});
	}

	function readonly(editor) {
		var locked = editor.targetElm.readOnly || editor.targetElm.disabled;
		if (locked !== editor.mode.isReadOnly()) editor.mode.set(locked ? 'readonly' : 'design');
		editor.getContainer().classList.toggle('dw-tinymce-readonly', locked);
		if (locked) {
			editor.getBody().style.backgroundColor = '#f3f5f7';
			editor.getBody().style.color = '#6b7280';
		} else {
			editor.getBody().style.backgroundColor = '';
			editor.getBody().style.color = '';
		}
	}

	function load() {
		if (window.tinymce) return $.Deferred().resolve();
		if (!loading) loading = $.ajax({url: config.url, dataType: 'script', cache: true, global: false}).fail(function () { loading = null; });
		return loading;
	}

	function mount() {
		var fields = $('textarea.editor').filter(function () { return !this.dataset.dewawiEditorLoading && !(window.tinymce && tinymce.get(this.id)); });
		if (!fields.length) return;
		fields.attr('data-dewawi-editor-loading', 'true');
		load().done(function () {
			fields.each(function () {
				var field = this;
				if (!document.documentElement.contains(field)) { delete field.dataset.dewawiEditorLoading; return; }
				var options = {target: field, setup: setup, readonly: field.readOnly || field.disabled};
				// A field may ask for a height of its own, e.g. a short text.
				if (field.dataset.editorHeight) options.height = Number(field.dataset.editorHeight);
				tinymce.init($.extend({}, config.options, options)).then(function () {
					delete field.dataset.dewawiEditorLoading;
				});
			});
		}).fail(function () {
			fields.removeAttr('data-dewawi-editor-loading');
			// The native textarea remains available if the local editor script cannot load.
		});
	}

	window.DewawiEditor = {
		configure: function (value) {
			config = value;
			$(function () {
				mount();
				if (watching) return;
				watching = true;
				new MutationObserver(function (changes) {
					if (window.tinymce) tinymce.get().forEach(function (editor) {
						if (!document.documentElement.contains(editor.targetElm)) {
							clearTimeout(editor._dewawiSaveTimer);
							// Detached Firefox frames cannot provide a selection for the final undo checkpoint.
							editor.off('SaveContent');
							editor.remove();
						}
						else if (editor.initialized && changes.some(function (change) { return change.type === 'attributes' && change.target === editor.targetElm; })) readonly(editor);
					});
					mount();
				}).observe(document.body, {childList: true, subtree: true, attributes: true, attributeFilter: ['readonly', 'disabled']});
			});
		},
		mount: mount,
		acknowledge: function (field, value) {
			var editor = field && window.tinymce && tinymce.get(field.id);
			if (editor) acknowledgeEditorSave(editor, value);
		}
	};
})(jQuery);
