# CSV and SQL export of a tenant

Status 2026-12-21 (development for 1.2.2, no SQL migration). Applies to *Administration › Export › CSV-Export / SQL-Export*
(`admin/export/export/type/csv|sql`). GoBD, document review, list exports (contacts, items, stock), imports and backups
are separate functions and unchanged.

## For users

1. Optionally choose one table under *Tabelle* (default *Alle Tabellen*; readable name with the database table name in
   brackets), then click *CSV-Export* or *SQL-Export*. The choice applies to both.
2. A small export is finished at once: *Export erfolgreich erstellt.* and the ZIP file is at the top of the export list.
3. A larger export shows what has been done so far, for example *CSV-Export wird erstellt (gestartet 2026-12-20 10:15):
   18 von 78 Tabellen abgeschlossen, 52.300 Datensätze exportiert.* The page continues the export by itself, one step
   (about ten seconds) after the other, and shows the success message and the file when it is finished. *Fortsetzen* does
   the same by hand.
4. Without background processing (see *Operation*), the export continues only while the export page is open. When the
   page is closed, it stops after the current step and continues the next time an administrator of the tenant opens the
   export page. With background processing it continues by itself, and the page says *Der Export läuft auch im
   Hintergrund weiter, diese Seite kann geschlossen werden.* The background processing continues an export only while
   the administrator who started it still administers the tenant; otherwise it stops the export and the page reports
   this once. Clicking the same export button again
   with the same table choice continues the running export instead of starting a second one; a different type or table
   is a separate export that can run at the same time. An export that is not continued for 24 hours is
   discarded with a message, and has to be started again.
5. If an export fails, the page says so in plain words and nothing is published: either *Die Exportdatei konnte nicht
   gespeichert werden ...* (storage space or permissions of the installation) or a general message to start again.

The archive contains one file per table as before: `export_<table>.csv` or `export_<table>.sql` (one `INSERT` per row,
`NULL` and quoted values of the database adapter). Tables, columns, order and file names are unchanged; empty tables
still give an empty file. Generated columns (virtual or stored) are not part of the `INSERT`s, because the database computes
them and refuses a given value; the CSV export contains them. The ZIP file is named `export-<yyyymmdd>-<hhmmss>-csv|sql.zip`; if that name exists already
(two exports finished in the same second), `-2`, `-3` ... is added before the type. The export of one table contains
only that table's file, byte for byte the same as in the full export, and names the table before the type, for example
`export-20261220-090000-emailmessage-csv.zip`.

**CSV format (since 1.2.2).** UTF-8 with a byte order mark, semicolon, header row from the column names, `NULL` as empty
value, values trimmed, strictly RFC 4180: a value with a semicolon, quote, line break or space is enclosed in quotes and
a quote inside is doubled; a backslash is an ordinary character. Excel opens the file with correct umlauts and columns,
and standard CSV readers (Python `csv`, PHP `fgetcsv` with an empty escape character, LibreOffice) read the same values.
A text that a spreadsheet would run as a formula (first character `=`, `+`, `-` or `@`, also after spaces or control
characters, and not a number) is written with a leading apostrophe, as in the list exports: `+49 30 1234` becomes
`'+49 30 1234`, `-5` and `-1,5` stay. What changed for users of earlier versions:

- Programs that read the file themselves see the byte order mark before the first column name (most CSV readers skip it
  with the encoding `utf-8-sig` or a BOM option) and an apostrophe before such texts. The DEWAWI item import skips the
  byte order mark; the database export is no supported import source.
- A value that contains `\"` or ends with `\` was written so that strict CSV readers read it differently (PHP's earlier
  escape character); it is now correct RFC 4180. All other values are written byte for byte as before.
- Unchanged values without the apostrophe: use the SQL export, which writes every value exactly as stored.

## Cause of the previous failure

The previous export read every table completely with `fetchAll()` (the database driver buffers the whole result first),
built the SQL text of a table as one string and created the ZIP file at the end of the same request. A tenant with about
100,000 e-mail messages (several gigabytes of message text) exceeds a PHP `memory_limit` of 128 MB at the first large
table, so the request ended with a fatal error after the files of the tables before it had been written, and no ZIP file
was created. The load test reproduces this: the previous code ends with *Allowed memory size of 134217728 bytes exhausted*
in `Zend_Db_Statement_Pdo::fetchAll()` already with about 100 MB of messages. Even with enough memory, one request would
also have needed minutes of processing (time limit 30 s) and twice the disk space for table files and ZIP.

## How it works

`Admin_ExportController` decides *what* is exported (allowlist `TABLES`, `SECRET_COLUMNS`, the tenant of the session, no
messages of the mail module: `selectTable()`); `DEEC_Export_Database` does the work in steps; `DEEC_Export_Zip` writes the
archive.

- **Job and staging.** Each export is a job with a random id in its own directory
  `files/export/<tenant>/.export-<32 hex>/` (mode 0700): `state.json` (progress), `export.zip` (archive being written)
  and `lock`. Directories and files starting with a dot are never listed and are refused by the web server
  (`.htaccess`), like the `.gobd-*` staging of the GoBD export. Simultaneous exports never share files.
- **Table choice.** The selection offers the tables of the full export: `TABLES` that exist in the database and have a
  `clientid` column (`getAllTableNames()`), with readable names (`TABLE_LABELS`). `exportAction()` accepts the `table`
  parameter only if it is exactly one of them (strict comparison), otherwise it reports *Diese Tabelle kann nicht
  exportiert werden* and starts nothing. The job stores the table as `selection` (a plain identifier and the job's only
  table, checked again when the state is read); the tenant filter, `SECRET_COLUMNS`, the mail exclusion and permissions
  are those of `selectTable()`, unchanged.
- **Steps.** `exportAction()` starts the job (or continues the running one of the same type and table choice) and works on
  it for one step; the job stores the administrator who started it.
  `processAction()` (POST, CSRF token, administrator of the tenant) does the next step. A step lasts a third of
  `max_execution_time`, at most 10 seconds, and holds an exclusive `flock` on the job: a second request for the same job
  waits that long and then leaves it alone. The page posts the next step itself (`js/admin-export.js`, the same pattern as
  the copy steps of *Dateiablage*).
- **Reading.** Tables with the primary key `id` are read in id order after the last exported id (keyset), at most 1,000
  rows per query, as an unbuffered query (`PDO::MYSQL_ATTR_USE_BUFFERED_QUERY` off for that query only), so one row at a
  time is in memory; formatted rows are collected up to 1 MB and then compressed. No `OFFSET` is used. Tables without
  that key (`increment`: one row per tenant) are read in one query as before.
- **Archive.** Rows are deflated straight into the ZIP file while they are read; there are no table files and no second
  copy. Every step ends with a sync flush on a byte boundary and stores the size, the CRC state and the open entry; the next
  step reopens the file, cuts off anything written after the stored state (an interrupted step) and continues the entry
  with a new compressor. Local headers carry a ZIP64 field and are completed when an entry ends; entries, offsets and the
  directory over 4 GiB use ZIP64.
- **Publication.** After the last table the central directory is written and the state is stored as `publish`; from
  then on the archive is never written again. The archive is opened with `ZipArchive::CHECKCONS` and every entry's name,
  size and CRC are compared with the state. Only then is it published with `link()` (no overwriting; the same mechanism
  as the GoBD export) and the staging directory is removed, state first. A step cut off before the link links it in the
  next step; one cut off after the link finds the published file by its inode (the archive has a second link) and only
  removes the job, so an export is never published twice. A job cut off while it was removed has no state left and is
  cleaned up after 24 hours without touching the published file. As a second guard the archive writer refuses a work
  file that has another link or is shorter than the stored state, instead of cutting or zero-filling it; the job then
  fails.
- **Background processing.** `application/cli/database-export.php --mode=run` (optional, cron every minute) continues the
  jobs of all tenants that are not deleted, one step (at most 10 seconds) of each in turn, for at most 50 seconds
  (`--seconds=N`). It takes the tenant and its export directory from the `client` table and `DEEC_Directory`, never from
  a job; a job's state with another tenant is not used. Before each step it checks that the job's administrator still
  administers the tenant (`DEEC_SystemOperator::administers()`: active account, administrator, tenant not deleted) and
  otherwise stops the job (error `revoked`, archive removed). Jobs started before 1.2.2 name no administrator and are
  left to the export page. Page and background use the same `flock` of the job, so a step never runs twice at once;
  a named lock of the database (`GET_LOCK('dewawi.export.<hash of the database name>')`) keeps one run at a time, so
  installations on the same database server do not stop each other. Each run touches `files/export/.background`; while it is
  younger than three minutes the export page shows the background hint. The output is JSON with counters only.
  Exports of deleted tenants are not continued, only cleared up.
- **Clearing up.** The export page and every background run clear up the job directories of a tenant
  (`DEEC_Export_Database::clean()`/`jobs()`): a running job without a step for 24 hours loses its archive at once and keeps
  its state for the message on the export page; a failed job whose message was not shown within 30 days and a job
  directory without state (cut off while it was removed) are removed. Only directories named exactly `.export-<32 hex>`
  directly in the tenant's export directory are touched, never a link (also not one to a directory), and only the job's
  own files in them; jobs another request works on are left alone. Published `export-*.zip` files, the table files of
  earlier versions and anything else are never removed.
- **State checks.** A job's state is read from the file system and checked before use: tenant, type, status, only
  tables of `TABLES` (each once), counters as non-negative numbers, the archive writer's state with numeric offsets and
  sizes, the administrator as a number. Columns are taken from the schema and `SECRET_COLUMNS` at every step, paths from
  the tenant and the job id. A state that fails a check is treated as missing and cleared up after 24 hours.
- **No downloads of job files.** The front controller serves nothing below a dot directory of `files/export`
  (`Contacts_Model_DbTable_Emailattachment::canReadStoredFile()`), also where the web server does not apply the dot rule
  of `.htaccess` (nginx); published archives only to administrators of their tenant, as before.
- **Failures.** Write errors (disk full, permissions), a failed check or publication and database errors end the job: the
  archive is deleted at once, the state keeps the reason until the export page has shown it once. A step that ended
  without storing its result (killed request, exhausted memory) is repeated; after three such attempts in a row the job
  is given up. Jobs not continued for 24 hours are removed when the export page is opened. Logs name the job, table and
  error class, never data.

### Consistency

Each query reads committed data at the time of that query. Every row that exists, unchanged in its `id`, for the whole
export is exported exactly once: blocks follow the unique, ascending `id`, and a repeated step continues after the last
*stored* id with the bytes of the interrupted step cut off. Rows inserted during the export are included if their id is
above the current position of their table; changes and deletions are included as they are when the row is read. The
archive is therefore not a snapshot of one moment across tables or within a large table (neither was the previous
export, which read each table in a separate query). For a consistent point-in-time copy use a database backup.

## Operation

- No SQL migration or configuration is needed; `memory_limit` and `max_execution_time` can stay at 128 MB and 30 s. A step
  needs about 12 MB of PHP memory regardless of the size of the export (measured, see below). A single field value must
  fit into memory a few times over (roughly up to a quarter of `memory_limit`).
- Background processing is optional. To continue exports without an open export page, schedule once per installation,
  every minute, as the user of the web server (the exports are files of the installation and must stay readable and
  removable for it):

  ```sh
  * * * * * APPLICATION_ENV=production php /path/to/dewawi/application/cli/database-export.php --mode=run
  ```

  `--mode=status` (default) changes nothing and reports whether the background processing ran within the last three
  minutes and how many exports are waiting. A run ends without work during update maintenance (`Maintenance unavailable`
  on stderr, exit 1, as the other workers), while another run is active (`"status": "busy"`) or while the database update
  of the installed code is pending (`"status": "schema_pending"`); it never runs migrations. Errors name only a category.
- Disk space: about the size of the compressed archive (text messages typically compress to a quarter or less); there is
  no uncompressed copy anymore.
- The file system of `files/export` must support hard links, as for the GoBD export.
- Without background processing, an administrator has to keep the export page open (or reopen it) until a large export
  is finished.

### Files of earlier failed exports

The previous code wrote `export_<table>.csv` or `export_<table>.sql` directly into `files/export/<tenant>/` and deleted
them only after the ZIP file was complete. Files with these names in that directory are therefore always leftovers of an
export that was cut off, never a complete export. They are no longer listed and are not deleted automatically. The
operator can remove them after checking that no export of that tenant is running at the moment (no recent `.export-*`
directory):

```sh
cd files/export/<tenant>/     # e.g. 1/0/100 for tenant 100
ls -la export_*.csv export_*.sql
rm -- export_*.csv export_*.sql
```

Do not delete `export-*.zip` files: they are complete exports.

### Known limitations

- The CSV export marks formulas with an apostrophe (see *CSV format*); it is a format for spreadsheets and analyses, not
  for an exact copy of the values. `NULL` and an empty text are both empty.
- The SQL export is no restore format: secret columns are left out, private messages of the mail module and tables
  outside `TABLES` are missing, there are no `CREATE TABLE` statements, and the tables are not read at one moment (see
  *Consistency*). Use a database backup to restore.

## Tests

- `python3 -B tests/admin/export-database.py`: isolated MariaDB; byte-for-byte comparison of every CSV/SQL entry with the
  previous code (commit `ff2fd139`), steps of one row and of several query blocks, interrupted steps with stray bytes,
  simultaneous jobs, a held job, failures (repeated interruptions, changed archive, unwritable archive, publication and
  start failures, abandoned jobs), cut-offs before, after and during the publication, a linked or shortened work file,
  single-table exports (large, empty, with secret columns) and invalid or changed table choices, full and table exports
  side by side, tenants, the allowlist and the export list; CSV values with quotes, backslashes, line breaks, NUL and
  formula starts read back with PHP `fgetcsv` and Python `csv`; clearing up (abandoned, old failed, orphaned, held and
  linked job directories) and states changed on disk; the background processing in a copy of the installation with
  three tenants (one deleted): status, one run at a time, exports equal to those of the page, a job begun in another
  time zone, jobs without administrator, a revoked administrator and invalid arguments. Every archive is read with
  Python `zipfile` and `unzip`.
- `python3 -B tests/admin/export-database.py --large=135000`: load test with synthetic messages (full CSV and SQL export
  and the CSV export of the table `emailmessage`), every step in its own PHP process with `memory_limit=128M` and
  `max_execution_time=30`, ZIP64 entry, complete read-back; then the full CSV export by the background processing, one
  run killed after 15 s (as by a restart) and further runs of at most 50 s. Measured on a development machine
  (2026-12-22) with 108,000 exported messages (4.8 GB message text):

  | Export | Entry in ZIP | Archive | Steps | Processing time | Longest step | Peak PHP memory |
  |--------|--------------|---------|-------|-----------------|--------------|-----------------|
  | CSV    | 4,907 MiB    | 1,123 MiB | 6   | 50 s            | 10.1 s       | 12.0 MiB        |
  | SQL    | 5,028 MiB    | 1,166 MiB | 7   | 63 s            | 10.1 s       | 12.0 MiB        |
  | CSV, table `emailmessage` only | 4,907 MiB | 1,123 MiB | 5 | 49 s | 10.2 s | 12.0 MiB |
  | CSV, background processing | 4,907 MiB | 1,123 MiB | 4 | 52 s, 3 runs | 37 s (run) | 36.1 MiB resident |

  The previous code stops with exhausted memory within the first second on the same data. The killed run leaves its
  step unfinished; the next run repeats it and the archive is complete and correct. Reading back takes 19–34 s per
  archive.
- `python3 -B tests/admin/export-database-http.py`: Apache with mod_php and `index.php`, Chromium at 1280 and 390 px:
  table choice, start, status, *Fortsetzen* shown whole, automatic continuation, leaving and returning, download, export
  of one table, invalid tables, storage failure, abandoned export, access and CSRF; files of a running export never
  served, with and without the dot rule of `.htaccess`; an export started on the page and finished by the background
  processing with the page closed, the background hint at both widths and a revoked administrator reported once.
