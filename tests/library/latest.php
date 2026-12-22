<?php

// RecordDocuments::latest() after the flow (run.py): for every user and every record with documents, the newest items of
// all() in its order, and more exactly when the user sees further ones; never anything all() hides.
require __DIR__ . '/bootstrap.php';
$checks = $hidden = $more = $exact = 0;
$records = $db->fetchAll('SELECT DISTINCT record, recordid FROM libraryuse ORDER BY record, recordid');
// The newest and the oldest own file of the record with the most of them withdrawn for the comparison (rolled back):
// latest() passes a hidden use first, and one beyond the documents shown does not make more.
// On the connection the service reads with (DEEC_Database::adapter()), so that it sees the change.
$db = DEEC_Database::adapter();
$db->beginTransaction();
$own = [];
foreach ($db->fetchAll('SELECT u.clientid, u.documentid, u.record, u.recordid FROM libraryuse u JOIN librarydocument d ON d.clientid = u.clientid AND d.id = u.documentid'
	. ' WHERE d.record IS NOT NULL AND u.versionid IS NULL ORDER BY u.id') as $use) $own[$use['record'] . ' ' . $use['recordid']][] = $use;
uasort($own, static fn(array $a, array $b) => count($b) <=> count($a));
$own = reset($own) ?: [];
if (count($own) < 3) { fwrite(STDERR, 'The flow left no record with three own files (' . count($own) . ")\n"); exit(1); }
foreach ([reset($own), end($own)] as $use) $db->query('UPDATE libraryversion SET withdrawn = NOW() WHERE clientid = ? AND knowledgeid = ?', [$use['clientid'], $use['documentid']]);
foreach ($db->fetchCol('SELECT id FROM user WHERE deleted = 0 ORDER BY id') as $actor) {
	libraryActor((int)$actor);
	foreach ($records as $row) {
		[$module, $controller] = explode('/', $row['record']);
		$documents = Application_Service_RecordDocuments::open($module, $controller, (int)$row['recordid']);
		if (!$documents) continue;
		$all = $documents->all();
		$newest = array_reverse($all['items']);
		$hidden += $all['hidden'] > 0 ? 1 : 0;
		// The limit of exactly the documents shown: further uses are hidden, so there are no more.
		foreach ([0, 1, 2, 3, 50, count($newest)] as $limit) {
			$latest = $documents->latest($limit);
			$checks++;
			if ($latest !== ['items' => array_slice($newest, 0, $limit), 'more' => count($newest) > $limit]) {
				fwrite(STDERR, "latest($limit) differs from all() for user $actor, {$row['record']} {$row['recordid']}\n");
				exit(1);
			}
			$more += $latest['more'] && $limit > 0 ? 1 : 0;
			$exact += $all['hidden'] > 0 && $limit === count($newest) && !$latest['more'] ? 1 : 0;
		}
	}
}
$db->rollBack();
// Records with hidden documents and with more than the limit are both compared.
if (!$records || !$hidden || !$more || !$exact) { fwrite(STDERR, 'No record to compare latest() with (' . count($records) . " records, $hidden with hidden documents, $more with more, $exact with only hidden ones beyond the limit)\n"); exit(1); }
echo 'PASS: ' . $checks . ' latest() comparisons with all() over ' . count($records) . " records ($hidden views with hidden documents)\n";
