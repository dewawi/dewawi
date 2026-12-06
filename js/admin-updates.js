$(function () {
    if ($('[data-update-running]').length) window.setTimeout(function () { window.location.reload(); }, 5000);
    $('[data-update-copy]').on('click', function () {
        var button = $(this), field = document.getElementById(button.attr('data-update-copy'));
        if (!field) return;
        var status = button.siblings('[data-update-copy-status]');
        field.focus();
        field.select();
        if (navigator.clipboard && window.isSecureContext) {
            navigator.clipboard.writeText(field.value).then(function () {
                status.text(button.attr('data-copied'));
            }, function () {
                status.text(button.attr('data-copy-failed'));
            });
        } else {
            var copied = false;
            try { copied = document.execCommand('copy'); } catch (error) { /* Keep the command selected for manual copying. */ }
            status.text(button.attr(copied ? 'data-copied' : 'data-copy-failed'));
        }
    });
});
