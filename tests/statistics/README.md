# Statistics chart compatibility regression

Run `php tests/statistics/charts.php` with GD, FreeType and mbstring enabled.
Repeat with each supported PHP runtime. The current application dependency floor
is PHP 8.2; the bundled pChart README's historical PHP 7 claims are not a tested
application support promise. The three-argument GD polygon signature is available
from PHP 8.0 ([PHP manual](https://www.php.net/manual/en/function.imagefilledpolygon.php)).

The CLI-only test uses the actual Quote, Customer and Turnover rendering methods,
bundled Cairo font and pChart classes. Only document retrieval is substituted with
synthetic rows; empty DbTable stand-ins prevent database initialization. No
application bootstrap, credentials, production data or database is needed.

Coverage includes populated data and empty explicit/all-date periods, Unicode names,
category labels and no-data messages, existing image keys and return structures,
monthly/category/yearly charts, the dashboard's 750px width, negative yearly
turnover, polygons, shadows and both arrowheads. It rejects every PHP diagnostic
under `E_ALL` and unexpected response output, validates base64, PNG chunk CRCs,
complete PNG structure, dimensions and nonblank images, and prints image/result
hashes for comparisons.

Local verification on 2026-12-06:

- PHP 8.2.36 and PHP 8.3.6: **163 assertions and 15 PNGs each**, no diagnostics.
- Before correction, the strict test failed at `pDraw::drawPolygon`, called from
  Turnover's stacked area chart. A temporary comparison harness accepting only
  the exact legacy polygon deprecation recorded **15 occurrences per runtime**.
- All 15 PNG hashes and the returned-row hash were identical before/after the
  correction and across both runtimes. Statistical calculations are unchanged.
- Syntax checks: **22 PHP/PHTML files per runtime**, including pDraw, this test
  and the statistics module.
- Existing `tests/ui/filter-buttons.php`: **3,142 checks per runtime**; its
  included button/toolbar suites also passed (**165 / 2,547 checks**).
- Existing `tests/ui/toolbar-buttons.php`: **2,547 checks per runtime**, plus
  **165 included button checks**.

The test exercises public model APIs used by the statistics controllers,
dashboard and reporting model. It does not dispatch authenticated HTTP requests,
exercise SQL retrieval or verify all pChart demos, Unicode scripts or PHP minors.
Those boundaries are unchanged by the three GD-call corrections.
