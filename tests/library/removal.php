<?php

// Taking documents off a task (RecordDocuments::remove()) after the flow (run.py): the button per document and the server
// decide with the same rule. A child tenant working on the tasks of its parent takes off only what it added itself, not
// as an administrator; a document without a known adder is taken off by the administrator of the task's tenant only.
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

echo "PASS: $checks checks of taking documents off a shared task\n";
