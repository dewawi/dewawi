<?php

// Taking documents off a task (RecordDocuments::remove()) after the flow (run.py): the button per document and the server
// decide with the same rule. A child tenant working on the tasks of its parent takes off only what it added itself, not
// as an administrator; a document without a known adder is taken off by the administrator of the task's tenant only. A
// document of the library loses only its use at the task.
require __DIR__ . '/bootstrap.php';
$checks = 0;
$check = static function (bool $condition, string $message) use (&$checks): void {
	if (!$condition) { fwrite(STDERR, $message . "\n"); exit(1); }
	$checks++;
};
$removable = static fn(Application_Service_RecordDocuments $task) => array_column($task->all()['items'], 'removable', 'title');
$refused = static function (callable $remove): int {
	try { $remove(); } catch (RuntimeException $exception) { return $exception->getCode(); }
	return 0;
};

// 4301 administrates the child tenant 43, which works on the tasks of tenant 41.
libraryActor(4301);
Zend_Registry::set('Client', ['id' => 43, 'parentid' => 41, 'modules' => ['tasks' => 41]]);
$task = Application_Service_RecordDocuments::open('tasks', 'task', 4131);
$check($task !== null, 'The child tenant does not see the shared task');
$own = $task->upload('Kind.txt', 'text/plain', 'vom Kindmandanten');
$check($own['result'] === 'added', 'The child tenant adds no document to the shared task');
$shown = $removable($task);
$check($shown['Kind'] === true && $shown['Aufmaß'] === false && $shown['Notiz'] === false, 'Child administrator: ' . json_encode($shown));
$aufmass = (int)$db->fetchOne("SELECT u.id FROM libraryuse u JOIN librarydocument d ON d.clientid = u.clientid AND d.id = u.documentid WHERE u.record = 'tasks/task' AND u.recordid = 4131 AND d.title = 'Aufmaß'");
$check($refused(static fn() => $task->remove($aufmass)) === 403, 'The child administrator takes off a document of the parent tenant');
$check($task->remove($own['use']) === 'withdrawn', 'The child administrator does not take off its own document');

// A use whose adder is unknown (0, as from an older import): only the administrator of the task's tenant takes it off.
$notiz = (int)$db->fetchOne("SELECT u.id FROM libraryuse u JOIN librarydocument d ON d.clientid = u.clientid AND d.id = u.documentid WHERE u.record = 'tasks/task' AND u.recordid = 4131 AND d.title = 'Notiz'");
$adder = (int)$db->fetchOne('SELECT createdby FROM libraryuse WHERE id = ?', [$notiz]);
$db->update('libraryuse', ['createdby' => 0], ['id = ?' => $notiz]);
libraryActor(4102);
$task = Application_Service_RecordDocuments::open('tasks', 'task', 4131);
$check($removable($task)['Notiz'] === false && $refused(static fn() => $task->remove($notiz)) === 403, 'Without a known adder, its former adder takes it off');
libraryActor(4101);
$check($removable(Application_Service_RecordDocuments::open('tasks', 'task', 4131))['Notiz'] === true, 'Without a known adder, the administrator cannot take it off');
$db->update('libraryuse', ['createdby' => $adder], ['id = ?' => $notiz]);

// A document of the library at the task and at a contact: taking it off the task removes only that use. The document, its
// versions and its other use stay as they were; its log names who took it off. A child administrator does not even see it.
libraryActor(4101);
$document = (int)$db->fetchOne("SELECT id FROM librarydocument WHERE clientid = 41 AND record IS NULL AND title = 'Datenblatt Pumpe P1'");
$task = Application_Service_RecordDocuments::open('tasks', 'task', 4131);
$check($task->attach([$document])['added'] === 1, 'The library document is not added to the task');
Application_Service_RecordDocuments::open('contacts', 'contact', 4111)->attach([$document]);
$use = (int)$db->fetchOne("SELECT id FROM libraryuse WHERE documentid = ? AND record = 'tasks/task' AND recordid = 4131", [$document]);
$kept = static fn() => [$db->fetchAll('SELECT * FROM librarydocument WHERE id = ?', [$document]), $db->fetchAll('SELECT * FROM libraryversion WHERE knowledgeid = ? ORDER BY id', [$document]),
	$db->fetchAll('SELECT * FROM libraryuse WHERE documentid = ? AND id <> ? ORDER BY id', [$document, $use])];
$before = $kept();
$logged = static fn() => $db->fetchAll("SELECT id, clientid, knowledgeid, actor FROM librarylog WHERE action = 'unlinked' AND knowledgeid = ? ORDER BY id", [$document]);
$earlier = $logged();
$check($before[2] !== [], 'The library document has no other use');
libraryActor(4301);
Zend_Registry::set('Client', ['id' => 43, 'parentid' => 41, 'modules' => ['tasks' => 41]]);
$check($refused(static fn() => Application_Service_RecordDocuments::open('tasks', 'task', 4131)->remove($use)) === 404, 'The child administrator takes off a library document of the parent tenant');
libraryActor(4102);
$task = Application_Service_RecordDocuments::open('tasks', 'task', 4131);
$check(($removable($task)['Datenblatt Pumpe P1'] ?? false) === false && in_array($refused(static fn() => $task->remove($use)), [403, 404], true), 'A user who did not add the library document takes it off');
$check((int)$db->fetchOne('SELECT COUNT(*) FROM libraryuse WHERE id = ?', [$use]) === 1 && $logged() === $earlier, 'A refused removal changed something');
libraryActor(4101);
$task = Application_Service_RecordDocuments::open('tasks', 'task', 4131);
$check($removable($task)['Datenblatt Pumpe P1'] === true && $task->remove($use) === 'removed', 'The administrator cannot take the library document off');
$check((int)$db->fetchOne('SELECT COUNT(*) FROM libraryuse WHERE id = ?', [$use]) === 0 && !isset($removable($task)['Datenblatt Pumpe P1']), 'The use is still there');
$check($kept() === $before && $before[1] !== [] && array_unique(array_column($before[1], 'withdrawn')) === [null], 'The library document, its versions or its other uses changed');
$added = array_map(static fn(array $row) => array_diff_key($row, ['id' => 0]), array_slice($logged(), count($earlier)));
$check(array_slice($logged(), 0, count($earlier)) === $earlier && $added === [['clientid' => '41', 'knowledgeid' => (string)$document, 'actor' => '4101']], 'The log does not name exactly one taking off by the administrator: ' . json_encode($added));

echo "PASS: $checks checks of taking documents off a shared task\n";
