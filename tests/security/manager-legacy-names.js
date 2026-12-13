var complete = arguments[arguments.length - 1], w = frames[0], $ = w.jQuery, stored = __STORED__, renamed = __RENAMED__, removed = __REMOVED__;
(async function () {
    var checks = 0;
    function check(value, message) { if (!value) throw Error(message); checks++; }
    function waitFor(condition, label) {
        return new Promise(function (resolve, reject) {
            var until = Date.now() + 12000;
            (function poll() {
                if (condition()) return resolve();
                if (Date.now() > until) return reject(Error(label));
                setTimeout(poll, 25);
            })();
        });
    }
    function figure(name) { return $('figure').filter(function () { return $(this).attr('data-name') === name; }); }
    function injected() { return w.document.querySelectorAll('img[src="x"], [onmouseover*="alert"], [onerror*="alert"], [onload*="alert"], [onfocus*="alert"], [data-injected]').length; }
    function button(modal, label) { return modal.find('.modal-footer a, .modal-footer button').filter(function () { return $(this).text().trim() === label; }).first(); }
    // A visible image still loading would race with a rename or deletion of its file.
    function loaded(name) {
        var images = figure(name).find('img').filter(':visible').toArray();
        return images.length > 0 && images.every(function (image) { return image.getAttribute('src') && image.complete; });
    }
    async function closeModals() { w.bootbox.hideAll(); await waitFor(function () { return !$('.bootbox:visible').length; }, 'Dialog did not close'); }

    // Stored names stay exact in the attributes that scripts send back, while visible text shows them decoded.
    Object.keys(stored).forEach(function (name) {
        var item = figure(name), shown = stored[name];
        check(item.length === 1, 'Stored file is not listed under its exact name: ' + name);
        check(item.attr('data-path').slice(-name.length - 1) === '/' + name, 'Path does not end with the stored name: ' + name);
        check(item.find('a.link').attr('data-file') === name, 'Selection value differs from the stored name: ' + name);
        check(item.find('.name_download').val() === name, 'Download name differs from the stored name: ' + name);
        check(item.find('input.selection').val() === name, 'Checkbox value differs from the stored name: ' + name);
        check(item.parent().attr('data-name') === name, 'List item name differs from the stored name: ' + name);
        check(item.find('h4').text().trim() === shown, 'Displayed name is not the decoded name: ' + name);
    });
    check(Array.isArray(w.__alerts) && injected() === 0 && w.__alerts.length === 0, 'Stored names were rendered as markup');

    // The rename prompt shows the displayed name as a value and does not parse it.
    var markup = Object.keys(stored).filter(function (name) { return name.indexOf("'") !== -1 && name.indexOf('&') === -1; })[0];
    figure(markup).find('.rename-file').trigger('click');
    await waitFor(function () { return $('.bootbox:visible input').length === 1; }, 'Rename prompt did not open');
    check($('.bootbox:visible input').val() === stored[markup] && injected() === 0, 'Rename prompt value was parsed');
    await closeModals();

    // Dialog headers, context menu labels, duplicated list items and inserted editor content keep names as text.
    var header = w.bootbox.modal('<p>Body</p>', '<img src=x onerror=alert(5)>');
    check(header.find('.modal-header h3').text() === '<img src=x onerror=alert(5)>' && injected() === 0, 'Dialog header was parsed');
    await closeModals();
    var entity = Object.keys(stored).filter(function (name) { return name.indexOf('&amp;') !== -1; })[0];
    figure(entity).trigger($.Event('contextmenu', {pageX: 80, pageY: 80, button: 2}));
    await waitFor(function () { return $('.context-menu-list:visible').length > 0; }, 'Context menu did not open');
    check($('.context-menu-list:visible .context-menu-item').filter(function () { return $(this).text().trim() === stored[entity]; }).length === 1, 'Context menu does not show the decoded name');
    figure(entity).contextMenu('hide');
    var source = figure(markup), count = $('li.file').length;
    w.apply_file_duplicate(source, 'fixture');
    var copy = source.parent().next();
    check($('li.file').length === count + 1 && copy.attr('class') === source.parent().attr('class') && injected() === 0, 'Duplicated item was parsed');
    copy.remove();
    var inserted = null, tinymce = w.parent.tinymce;
    w.parent.tinymce = {majorVersion: 6, activeEditor: {insertContent: function (html) { inserted = html; }, windowManager: {close: function () {}}}};
    var names = Object.keys(stored);
    w.apply(names, '');
    w.parent.tinymce = tinymce;
    var doc = new DOMParser().parseFromString(inserted, 'text/html'), images = doc.querySelectorAll('img');
    check(images.length === names.length && !doc.querySelector('[onerror], [onmouseover], [onload], svg, script'), 'Inserted editor content was parsed');
    names.forEach(function (name, index) {
        check(images[index].getAttribute('alt') === stored[name].replace(/\.png$/, ''), 'Inserted alt text is not the displayed name: ' + name);
        check(decodeURIComponent(images[index].getAttribute('src').split('/').pop().split('?')[0]) === name, 'Inserted source does not address the stored file: ' + name);
    });

    // Existing operations address the stored files.
    await waitFor(function () { return loaded(renamed.from); }, 'Image of the file to rename did not load');
    figure(renamed.from).find('.rename-file').trigger('click');
    await waitFor(function () { return $('.bootbox:visible input').length === 1; }, 'Rename prompt did not open');
    var prompt = $('.bootbox:visible');
    prompt.find('input').val(renamed.to);
    button(prompt, $('#ok').val()).trigger('click');
    // A name whose stored form differs from the typed one reloads the listing.
    await waitFor(function () {
        var next = frames[0];
        return next.jQuery && next.jQuery.isReady && next.jQuery('figure').filter(function () { return this.getAttribute('data-name') === renamed.stored; }).length === 1;
    }, 'Renamed file was not listed under its stored name');
    w = frames[0];
    $ = w.jQuery;
    check(figure(renamed.stored).find('h4').text().trim() === renamed.to + '.png' && !figure(renamed.from).length, 'Renamed file does not show the decoded name');
    await waitFor(function () { return loaded(removed); }, 'Image of the file to delete did not load');
    figure(removed).find('.delete-file').trigger('click');
    await waitFor(function () { return $('.bootbox:visible').length === 1; }, 'Delete confirmation did not open');
    button($('.bootbox:visible'), $('#ok').val()).trigger('click');
    await waitFor(function () { return $.active === 0 && !$('.bootbox:visible').length; }, 'Delete did not finish');
    check(w.__alerts.length === 0 && injected() === 0, 'Operations rendered names as markup');
    return {checks: checks};
})().then(complete, function (error) { complete({error: String(error && error.stack || error)}); });
