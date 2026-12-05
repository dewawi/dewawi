-- Read-only operator diagnostics. No production connection is made by Codex.
-- Keep results with the operator; do not send signature content or customer data.
-- Confirm the selected installation/database yourself before interpreting results.
SELECT DATABASE() AS selected_database, VERSION() AS server_version,
       @@SESSION.sql_mode AS sql_mode, @@SESSION.foreign_key_checks AS foreign_key_checks;

SELECT TABLE_NAME, TABLE_TYPE, ENGINE, TABLE_COLLATION
FROM information_schema.TABLES
WHERE TABLE_SCHEMA = DATABASE()
  AND TABLE_NAME IN ('archive','xarchive','config','internet','phone','warehouse',
                    'item','slug','shopinquiryform','task','user',
                    'dewawi_schema_migration','dewawi_system_update')
ORDER BY TABLE_NAME;

SELECT TABLE_NAME, COLUMN_NAME, COLUMN_TYPE, IS_NULLABLE, COLUMN_DEFAULT, EXTRA,
       CHARACTER_SET_NAME, COLLATION_NAME, GENERATION_EXPRESSION
FROM information_schema.COLUMNS
WHERE TABLE_SCHEMA = DATABASE()
  AND TABLE_NAME IN ('archive','xarchive','config','internet','phone','warehouse',
                    'item','slug','shopinquiryform','task','user')
ORDER BY TABLE_NAME, ORDINAL_POSITION;

SELECT TABLE_NAME, INDEX_NAME, NON_UNIQUE, SEQ_IN_INDEX, COLUMN_NAME,
       SUB_PART, COLLATION, INDEX_TYPE
FROM information_schema.STATISTICS
WHERE TABLE_SCHEMA = DATABASE()
  AND TABLE_NAME IN ('archive','xarchive','config','internet','phone','warehouse')
ORDER BY TABLE_NAME, INDEX_NAME, SEQ_IN_INDEX;

-- Inventory archive-name dependencies before creation; xarchive dependencies remain untouched.
SELECT TABLE_SCHEMA, TABLE_NAME, CONSTRAINT_NAME, COLUMN_NAME,
       REFERENCED_TABLE_SCHEMA, REFERENCED_TABLE_NAME, REFERENCED_COLUMN_NAME
FROM information_schema.KEY_COLUMN_USAGE
WHERE REFERENCED_TABLE_NAME IS NOT NULL
  AND ((TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN ('archive','xarchive'))
    OR (REFERENCED_TABLE_SCHEMA = DATABASE() AND REFERENCED_TABLE_NAME IN ('archive','xarchive')));
SELECT TRIGGER_NAME, EVENT_OBJECT_TABLE
FROM information_schema.TRIGGERS
WHERE TRIGGER_SCHEMA = DATABASE()
  AND (EVENT_OBJECT_TABLE IN ('archive','xarchive')
       OR ACTION_STATEMENT REGEXP '(^|[^a-zA-Z0-9_])(xarchive|archive)([^a-zA-Z0-9_]|$)');
SELECT TABLE_NAME FROM information_schema.VIEWS
WHERE TABLE_SCHEMA = DATABASE()
  AND VIEW_DEFINITION REGEXP '(^|[^a-zA-Z0-9_])(xarchive|archive)([^a-zA-Z0-9_]|$)';
SELECT ROUTINE_NAME, ROUTINE_TYPE FROM information_schema.ROUTINES
WHERE ROUTINE_SCHEMA = DATABASE()
  AND ROUTINE_DEFINITION REGEXP '(^|[^a-zA-Z0-9_])(xarchive|archive)([^a-zA-Z0-9_]|$)';
SELECT EVENT_NAME FROM information_schema.EVENTS
WHERE EVENT_SCHEMA = DATABASE()
  AND EVENT_DEFINITION REGEXP '(^|[^a-zA-Z0-9_])(xarchive|archive)([^a-zA-Z0-9_]|$)';

-- BEFORE and AFTER, only after confirming xarchive exists as a base table:
SHOW CREATE TABLE `xarchive`;
SELECT COUNT(*) AS xarchive_rows FROM `xarchive`;

-- BEGIN quote validation
-- Only canonical nonnegative signed-INT values can be converted without interpretation.
SELECT COUNT(*) AS form_rows,
       COALESCE(SUM(quotetemplateid IS NULL),0) AS null_values,
       COALESCE(SUM(CASE
         WHEN quotetemplateid IS NULL THEN 0
         WHEN BINARY quotetemplateid NOT REGEXP '^(0|[1-9][0-9]{0,9})$'
           OR BINARY quotetemplateid REGEXP '[^0-9]' THEN 1
         WHEN CAST(quotetemplateid AS DECIMAL(10,0)) > 2147483647 THEN 1
         ELSE 0 END),0) AS invalid_values
FROM `shopinquiryform`;
-- END quote validation

-- Run only if null_values = invalid_values = 0. This checks the code's tenant/public lookup.
-- BEGIN template lookup
SELECT COUNT(*) AS unavailable_positive_templates
FROM shopinquiryform f
WHERE CAST(f.quotetemplateid AS UNSIGNED) > 0
  AND NOT EXISTS (SELECT 1 FROM template t WHERE t.id = CAST(f.quotetemplateid AS UNSIGNED)
                  AND t.clientid = f.clientid AND t.activated = 1 AND t.deleted = 0);
SELECT COUNT(*) AS missing_fallback_templates
FROM shopinquiryform f
WHERE f.quotetemplateid = '0'
  AND NOT EXISTS (SELECT 1 FROM template t WHERE t.clientid = f.clientid
                  AND t.activated = 1 AND t.deleted = 0);

-- END template lookup

SELECT COUNT(*) AS users, COALESCE(SUM(OCTET_LENGTH(emailsignature) > 65535),0) AS large_signatures,
       MAX(OCTET_LENGTH(emailsignature)) AS maximum_signature_bytes
FROM `user`;
-- Optional LOCAL before/after manifest, never include signature content in reports.
SELECT id, OCTET_LENGTH(emailsignature) AS bytes, SHA2(emailsignature,256) AS signature_sha256
FROM `user` ORDER BY id;
SELECT COUNT(*) AS items, COALESCE(SUM(shopid = 0),0) AS zero_shop_ids FROM item;
SELECT COUNT(*) AS slugs, COALESCE(SUM(entityid = 0),0) AS zero_entity_ids FROM slug;
SELECT COUNT(*) AS tasks FROM task;

-- Only if the preceding table inventory shows that M1 history exists:
-- SELECT migration_id, checksum, definition_checksum, status, statement_number,
--        started_at, completed_at, error_code FROM dewawi_schema_migration ORDER BY started_at,migration_id;
-- Only if M2G state exists; unresolved jobs require separate review:
-- SELECT id FROM dewawi_system_update ORDER BY id;

-- AFTER only, after the individually approved corrections:
-- SHOW CREATE TABLE archive;
-- SELECT COUNT(*) AS archive_rows FROM archive;
-- SELECT COUNT(*) AS tasks, COALESCE(SUM(contactpersonid IS NOT NULL),0) AS assigned_contacts FROM task;
-- Repeat the metadata, quote-validation and LOCAL signature-manifest queries above.
-- Finish with the controlled read-only M1 plan, not a hand-written history entry.
