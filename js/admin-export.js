// Settings > Export: a running CSV/SQL export goes on with its next step by itself while the page is open
// (Admin_ExportController::processAction()); the button does the same by hand. The chosen table goes with the CSV and SQL
// export links (empty: all tables).
$(function () {
    var table = document.querySelector('[data-export-table]');
    function link() {
        document.querySelectorAll('a[data-export-database]').forEach(function (anchor) {
            var url = new URL(anchor.href);
            if (table.value) url.searchParams.set('table', table.value);
            else url.searchParams.delete('table');
            anchor.href = url.toString();
        });
    }
    if (table) {
        table.addEventListener('change', link);
        link();
    }
    if (!document.querySelector('form[data-export-next]')) return;
    window.setTimeout(function () {
        var next = document.querySelector('form[data-export-next]');
        if (next) next.requestSubmit();
    }, 400);
});
