<?php

// Parallel import worker for the duplicate race check.
require __DIR__ . '/bootstrap.php';
$result = (new Mail_Service_Import(Mail_Model_Database::adapter(), 1))->import(1, (int)$argv[1], stream_get_contents(STDIN));
echo json_encode($result);
