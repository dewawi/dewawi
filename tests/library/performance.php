<?php

// Synthetic stock for the documents choice (run.py --performance): many library documents in folders with versions and
// read text, and many own files of records and issued documents of a contact, written straight into the disposable database. Times the services the choice
// of a record uses; run.py times the same over HTTP. The numbers describe this fixture only. Results: JSON on stdout.
require __DIR__ . '/bootstrap.php';

[$documents, $folders, $records, $own, $issued] = array_map('intval', array_slice($argv, 1, 5) + [6000, 60, 2000, 10, 3000]);
$client = 41;
$now = gmdate('Y-m-d H:i:s');
$words = ['Pumpe', 'Ventil', 'Druck', 'Montage', 'Wartung', 'Kühlung', 'Dichtung', 'Motor', 'Steuerung', 'Filter', 'Sensor', 'Gehäuse'];
$bulk = static function (string $table, array $columns, array $rows) use ($db): void {
	foreach (array_chunk($rows, 500) as $chunk) {
		$db->query('INSERT INTO `' . $table . '` (`' . implode('`, `', $columns) . '`) VALUES ' . implode(', ', array_fill(0, count($chunk), '(' . implode(', ', array_fill(0, count($columns), '?')) . ')')), array_merge(...$chunk));
	}
};
$db->beginTransaction();
$top = (int)$db->fetchOne('SELECT id FROM libraryfolder WHERE clientid = ? ORDER BY id LIMIT 1', [$client]);
$folderIds = [];
for ($i = 0; $i < $folders; $i++) {
	$db->insert('libraryfolder', ['clientid' => $client, 'parentid' => $i % 6 ? $folderIds[$i - $i % 6] ?? $top : $top, 'name' => 'Bereich ' . $i, 'created' => $now, 'createdby' => 4101, 'modified' => $now, 'modifiedby' => 4101]);
	$folderIds[] = (int)$db->lastInsertId();
}
$next = (int)$db->fetchOne('SELECT COALESCE(MAX(id), 0) FROM librarydocument') + 1;
$version = (int)$db->fetchOne('SELECT COALESCE(MAX(id), 0) FROM libraryversion') + 1;
[$docRows, $contentRows, $versionRows, $placeRows, $passageRows, $useRows] = [[], [], [], [], [], []];
$add = static function (string $title, ?string $record, int $recordId, int $versions) use (&$next, &$version, &$docRows, &$contentRows, &$versionRows, &$passageRows, $client, $now, $words): int {
	$id = $next++;
	$docRows[] = [$id, $client, $title, $record, $record === null ? 0 : $recordId, $now, 4101];
	for ($v = 1; $v <= $versions; $v++) {
		$sha = hash('sha256', $title . '#' . $v);
		$contentRows[] = [$client, $sha, 2000, 'application/pdf', $now];
		$versionRows[] = [$version, $client, $id, str_replace(' ', '_', $title) . ($v > 1 ? '_v' . $v : '') . '.pdf', 'application/pdf', 2000, $sha, 'read', 3, $now, 4101, $now, 4101];
		for ($page = 1; $page <= 3; $page++) {
			$text = implode(' ', array_map(static fn(int $n) => $words[($id * 7 + $page * 3 + $n) % count($words)] . 'anlage', range(1, 40))) . ' Seite ' . $page . ' von ' . $title . ($id % 997 === 0 ? ' Sonderprüfung' : '');
			$passageRows[] = [$client, $version, $page, $text, ' ' . mb_strtoupper(implode(' ', array_unique(explode(' ', $text))), 'UTF-8') . ' '];
		}
		$version++;
	}
	return $id;
};
for ($i = 0; $i < $documents; $i++) {
	$id = $add('Datenblatt ' . $words[$i % count($words)] . ' ' . $i, null, 0, $i % 6 === 0 ? 2 : 1);
	$placeRows[] = [$client, $id, $folderIds[$i % $folders], $now, 4101];
}
// Own files of many contacts, the measured contact 4111 among them, and library documents used there.
for ($r = 0; $r < $records; $r++) {
	$recordId = $r === 0 ? 4111 : 900000 + $r;
	for ($f = 0; $f < $own; $f++) {
		$id = $add('Eigene Datei ' . $r . '-' . $f, 'contacts/contact', $recordId, 1);
		$useRows[] = [$client, $id, $client, 'contacts/contact', $recordId, $now, 4101];
	}
}
$first = (int)$docRows[0][0];
for ($i = 0; $i < 40; $i++) $useRows[] = [$client, $first + $i * 7, $client, 'contacts/contact', 4111, $now, 4101];
$bulk('librarydocument', ['id', 'clientid', 'title', 'record', 'recordid', 'created', 'createdby'], $docRows);
$bulk('librarycontent', ['clientid', 'sha256', 'size', 'contenttype', 'created'], $contentRows);
$bulk('libraryversion', ['id', 'clientid', 'knowledgeid', 'filename', 'contenttype', 'size', 'sha256', 'status', 'pages', 'created', 'createdby', 'modified', 'modifiedby'], $versionRows);
$bulk('libraryplace', ['clientid', 'knowledgeid', 'folderid', 'created', 'createdby'], $placeRows);
$bulk('librarypassage', ['clientid', 'fileid', 'page', 'text', 'terms'], $passageRows);
$bulk('libraryuse', ['clientid', 'documentid', 'recordclientid', 'record', 'recordid', 'created', 'createdby'], $useRows);
// Issued documents of contact 4111 (half quotes, half invoices, as on a long-standing customer), without stored originals.
$quoteRows = $invoiceRows = [];
for ($i = 0; $i < $issued; $i++) {
	if ($i % 2) $invoiceRows[] = [900000 + $i, 800000 + $i, 4111, 'Rechnung ' . $i, date('Y-m-d', strtotime('2020-01-01 +' . intdiv($i, 3) . ' days')), 105, 'invoice-' . (800000 + $i) . '.pdf', $client, 0, 0, ''];
	else $quoteRows[] = [900000 + $i, 800000 + $i, 4111, 'Angebot ' . $i, date('Y-m-d', strtotime('2020-01-01 +' . intdiv($i, 3) . ' days')), 106, 1, $client, 0, 0, ''];
}
$bulk('invoice', ['id', 'invoiceid', 'contactid', 'title', 'invoicedate', 'state', 'filename', 'clientid', 'deleted', 'templateid', 'language'], $invoiceRows);
$bulk('quote', ['id', 'quoteid', 'contactid', 'title', 'quotedate', 'state', 'cancelled', 'clientid', 'deleted', 'templateid', 'language'], $quoteRows);
$db->commit();
$db->query('ANALYZE TABLE librarydocument, libraryversion, libraryplace, librarypassage, libraryuse');

$questions = static fn() => (int)$db->fetchOne("SELECT VARIABLE_VALUE FROM information_schema.SESSION_STATUS WHERE VARIABLE_NAME = 'QUESTIONS'");
// Median of five runs, each with fresh services as in a request.
$timed = static function (callable $run) use ($questions): array {
	$runs = [];
	for ($i = 0; $i < 5; $i++) {
		$before = $questions();
		$start = hrtime(true);
		$count = $run();
		$runs[] = ['ms' => round((hrtime(true) - $start) / 1e6, 1), 'queries' => $questions() - $before - 1, 'count' => $count];
	}
	usort($runs, static fn(array $a, array $b) => $a['ms'] <=> $b['ms']);
	return $runs[2];
};
libraryActor(4101);
$library = static fn() => Application_Service_Documents::home();
$record = static fn() => Application_Service_RecordDocuments::open('contacts', 'contact', 4111);
$result = ['stock' => ['library documents' => $documents, 'folders' => $folders, 'records with own files' => $records, 'own files' => $records * $own,
	'versions' => (int)$db->fetchOne('SELECT COUNT(*) FROM libraryversion'), 'passages' => (int)$db->fetchOne('SELECT COUNT(*) FROM librarypassage')]];
$result['top folder'] = $timed(static fn() => count($library()->folder(null)['documents']));
$result['without folder'] = $timed(static fn() => count($library()->folder(0)['documents']));
$result['one folder'] = $timed(static fn() => count($library()->folder($folderIds[7])['documents']));
$result['tree'] = $timed(static fn() => count($library()->tree()));
$result['search common word'] = $timed(static fn() => count($library()->search('Pumpe')));
$result['search two words'] = $timed(static fn() => count($library()->search('Ventil Druck')));
$result['search rare text'] = $timed(static fn() => count($library()->search('Sonderprüfung')));
$result['search nothing'] = $timed(static fn() => count($library()->search('Quergrätsche')));
$result['record list'] = $timed(static fn() => count($record()->all()['items']));
$result['record newest three'] = $timed(static fn() => count($record()->latest(3)['items']));
$attachments = static fn() => new Contacts_Model_DbTable_Emailattachment();
$result['issued documents'] = (int)$db->fetchOne('SELECT COUNT(*) FROM invoice WHERE contactid = 4111') + (int)$db->fetchOne('SELECT COUNT(*) FROM quote WHERE contactid = 4111');
$result['issued documents, all (as the contact page loaded them before)'] = $timed(static fn() => count($attachments()->getContactDocumentFiles(4111)));
$result['issued documents, first page'] = $timed(static fn() => count($attachments()->getContactDocumentPage(4111, 1)['files']));
$result['issued documents, last page'] = $timed(static fn() => count($attachments()->getContactDocumentPage(4111, PHP_INT_MAX)['files']));
$result['peak memory MB'] = round(memory_get_peak_usage(true) / 1048576, 1);
echo json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE), "\n";
