// Settings > Export: a running CSV/SQL export goes on with its next step by itself while the page is open
// (Admin_ExportController::processAction()); the button does the same by hand.
$(function () {
    if (!document.querySelector('form[data-export-next]')) return;
    window.setTimeout(function () {
        var next = document.querySelector('form[data-export-next]');
        if (next) next.requestSubmit();
    }, 400);
});
