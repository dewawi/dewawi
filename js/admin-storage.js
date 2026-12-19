// Settings > System > File storage: requests the probe of a protection check through the web server and posts what came
// back (an answer that is a redirect counts as empty), and goes on with the next step of a copy until it is stopped.
$(function () {
    var probe = document.querySelector('[data-storage-probe]');
    if (probe) {
        var form = probe.querySelector('form'), base = probe.getAttribute('data-base'), paths = JSON.parse(probe.getAttribute('data-paths') || '[]');
        Promise.all(paths.map(function (path) {
            return fetch(base + path, {credentials: 'same-origin', redirect: 'manual', cache: 'no-store'}).then(function (response) {
                return response.type === 'opaqueredirect' ? '' : response.text().then(function (text) { return text.slice(0, 4096); });
            }, function () { return ''; });
        })).then(function (answers) {
            answers.forEach(function (answer) { $('<input>', {type: 'hidden', name: 'answers[]', value: answer}).appendTo(form); });
            form.requestSubmit();
        });
    }
    var next = document.querySelector('[data-storage-next]');
    if (next) {
        var timer = window.setTimeout(function () { next.requestSubmit(); }, 400);
        $(next).on('click', '[data-storage-stop]', function () { window.clearTimeout(timer); $(this).prop('disabled', true); });
    }
});
