var complete = arguments[arguments.length - 1], w = frames[0], $ = w.jQuery;
(async function () {
    var checks = 0, progress = 0, busySeen = false, uploaded = [], failed = [], outgoing = [];
    function check(value, message) { if (!value) throw Error(message); checks++; }
    function waitFor(condition, label) {
        return new Promise(function (resolve, reject) {
            var until = Date.now() + 12000;
            function poll() {
                if (condition()) return resolve();
                if (Date.now() > until) return reject(Error(label));
                setTimeout(poll, 25);
            }
            poll();
        });
    }
    function post(url, data) {
        return new Promise(function (resolve, reject) {
            $.ajax({type: 'POST', url: url, data: data}).done(resolve).fail(function (xhr) { reject(Error(url + ': HTTP ' + xhr.status)); });
        });
    }
    $.ajaxPrefilter(function (options, original, xhr) {
        if (/upload\.php/.test(options.url)) outgoing.push({method: options.type, url: options.url});
    });
    var $figure = $('figure').has('a.link[data-file="fixture.png"]').first();
    $figure.trigger($.Event('contextmenu', {pageX: 80, pageY: 80, button: 2}));
    await waitFor(function () { return $('.context-menu-list:visible').length > 0; }, 'Context menu did not open');
    check($('.context-menu-list:visible').length > 0, 'Context menu missing');
    $figure.contextMenu('hide');
    var modal = w.bootbox.alert('Manager fixture');
    check(modal && modal.hasClass('modal'), 'Bootbox modal missing');
    modal.modal('hide');
    await waitFor(function () { return !modal.is(':visible'); }, 'Bootbox modal did not close');
    check(!modal.is(':visible'), 'Modal cleanup');
    var $preview = $figure.find('a.preview[data-featherlight]').first();
    $preview.trigger('click');
    await waitFor(function () { return $('.featherlight img').length > 0; }, 'Image preview did not open');
    check($('.featherlight img').length > 0, 'Image preview content');
    $.featherlight.current().close();
    var $drag = $('<div style="width:20px;height:20px">Widget fixture</div>').appendTo('body');
    $drag.draggable().droppable().resizable();
    check(!!$drag.draggable('instance') && !!$drag.droppable('instance') && !!$drag.resizable('instance'), 'Required widgets unavailable');
    if ($.support.touch) {
        check(!!$drag.draggable('instance')._touchHandlers && !!$drag.resizable('instance')._touchHandlers, 'Touch widget handler references missing');
        var position = $drag.offset();
        function touch(type, dx) {
            var point = new w.Touch({identifier: 1, target: $drag[0], clientX: position.left + 5 + dx, clientY: position.top + 5, screenX: position.left + 5 + dx, screenY: position.top + 5});
            $drag[0].dispatchEvent(new w.TouchEvent(type, {bubbles: true, cancelable: true, touches: type === 'touchend' ? [] : [point], changedTouches: [point]}));
        }
        touch('touchstart', 0); touch('touchmove', 35); touch('touchend', 35);
        check($drag.offset().left > position.left + 10, 'Touch drag did not move the widget');
    }
    $drag.resizable('destroy').droppable('destroy').draggable('destroy').remove();
    var $swipe = $('<div>Swipe fixture</div>').appendTo('body');
    $swipe.swipe({swipe: function () {}});
    check(!!$swipe.data('TouchSwipe'), 'TouchSwipe initialization');
    $swipe.swipe('destroy');
    $swipe.remove();
    var $nav = $('<nav id="phase3-nav"><ul class="nav"><li><a href="#phase3-section">Section</a></li></ul></nav>').appendTo('body');
    var $scroll = $('<div style="height:40px;overflow:auto"><div id="phase3-section" style="height:80px">Section</div></div>').appendTo('body');
    $scroll.scrollspy({target: '#phase3-nav'});
    var spy = $scroll.data('scrollspy');
    spy.refresh();
    check(spy.targets.length === 1 && spy.targets[0] === '#phase3-section' && spy.offsets.length === 1, 'ScrollSpy collection ordering');
    $scroll.off('.scroll-spy.data-api').remove();
    $nav.remove();
    var $player = $('<div></div>').appendTo('body');
    $player.jPlayer({supplied: 'wav', solution: 'html', cssSelectorAncestor: ''});
    check(!!$player.data('jPlayer'), 'jPlayer initialization');
    $player.jPlayer('destroy').remove();
    var $upload = $('#fileupload');
    var busyBefore = $upload.attr('aria-busy');
    $upload.on('fileuploadprogress.fixture', function () { progress++; busySeen = busySeen || $upload.attr('aria-busy') === 'true'; });
    $upload.on('fileuploaddone.fixture', function (event, data) { uploaded.push(data.result); });
    $upload.on('fileuploadfail.fixture', function (event, data) { failed.push(String(data.errorThrown || data.jqXHR && data.jqXHR.status) + ' ' + String(data.jqXHR && data.jqXHR.responseText || '')); });
    $('.upload-btn').first().trigger('click');
    var base64 = 'iVBORw0KGgoAAAANSUhEUgAAAAIAAAACCAIAAAD91JpzAAAACXBIWXMAAA7EAAAOxAGVKw4bAAAAC0lEQVQImWNgQAYAAA4AAbGa6gYAAAAASUVORK5CYII=';
    function choose(names) {
        var bytes = Uint8Array.from(w.atob(base64), function (c) { return c.charCodeAt(0); });
        var transfer = new w.DataTransfer();
        names.forEach(function (name) { transfer.items.add(new w.File([bytes], name, {type: 'image/png'})); });
        var input = $upload.find('input[type="file"]')[0];
        input.files = transfer.files;
        input.dispatchEvent(new w.Event('change', {bubbles: true}));
    }
    choose(['phase3-one.png']);
    await waitFor(function () { return $upload.find('.template-upload .start:not(:disabled)').length === 1; }, 'Single upload did not become ready');
    $upload.find('.fileupload-buttonbar .start').trigger('click');
    await waitFor(function () { return uploaded.length === 1 || failed.length; }, 'Single upload did not finish');
    check(!failed.length && uploaded.length === 1, 'Single upload failed: ' + failed.join(','));
    check(!uploaded[0].files[0].error, 'Single upload response: ' + uploaded[0].files[0].error);
    choose(['phase3-two.png', 'phase3-three.png']);
    await waitFor(function () { return $upload.find('.template-upload .start:not(:disabled)').length === 2; }, 'Multiple upload did not become ready');
    $upload.find('.fileupload-buttonbar .start').trigger('click');
    await waitFor(function () { return uploaded.length === 3 || failed.length; }, 'Multiple upload did not finish');
    check(!failed.length && uploaded.length === 3, 'Multiple upload failed: ' + failed.join(','));
    check(uploaded.every(function (r) { return r.files && r.files.every(function (f) { return !f.error; }); }), 'Upload returned an error');
    check(progress > 0 && outgoing.length === 3 && outgoing.every(function (r) { return r.method === 'POST' && !/csrf/i.test(r.url); }), 'Progress, duplicate requests or token URL');
    await waitFor(function () { return $upload.attr('aria-busy') === busyBefore; }, 'Upload busy state did not restore');
    check(busySeen && $upload.attr('aria-busy') === busyBefore && !$upload.data('dw-upload-busy'), 'Upload ARIA state');
    var folder = $('#sub_folder').val() + $('#fldr_value').val();
    check(await post('execute.php?action=create_folder', {path: folder, name: 'phase3-folder'}) === '', 'Folder creation response');
    check(await post('execute.php?action=duplicate_file', {path: folder + 'phase3-two.png', name: 'phase3-copy'}) === '', 'Duplicate response');
    check(await post('execute.php?action=rename_file', {path: folder + 'phase3-one.png', name: 'phase3-renamed'}) === '', 'Rename response');
    var download = await post('force_download.php', {path: folder, name: 'phase3-renamed.png'});
    check(typeof download === 'string' && download.length > 20, 'Protected download');
    check(await post('execute.php?action=delete_file', {path: folder + 'phase3-renamed.png'}) === '', 'Delete response');
    var form = $figure.find('form.download-form')[0], submitted = false;
    check(form && form.method === 'post' && $(form).find('[name="csrf_token"]').val() === w.dewawiFileManagerToken && !/csrf/i.test(new URL(form.action).search), 'Native download token/method');
    var nativeSubmit = w.HTMLFormElement.prototype.submit;
    w.HTMLFormElement.prototype.submit = function () { submitted = true; return nativeSubmit.apply(this, arguments); };
    try { $(form).find('a').has('.icon-download').first().trigger('click'); }
    finally { w.HTMLFormElement.prototype.submit = nativeSubmit; }
    check(submitted, 'Native download did not submit');
    complete({checks: checks, progressEvents: progress, uploads: uploaded.length, errors: failed});
})().catch(function (error) { complete({error: error.stack}); });
