<?php

if(PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$socket = $argv[1] ?? '';
require __DIR__.'/product-import-bootstrap.php';
class PausingOptionImport extends Items_Model_DbTable_Itemopt
{
	private bool $paused = false;
	public function create(array $data): int
	{
		$id = parent::create($data);
		if(!$this->paused) {
			$this->paused = true;
			echo "PAUSED\n";
			flush();
			if(trim((string)fgets(STDIN)) !== 'continue') throw new RuntimeException('Interrupted import');
		}
		return $id;
	}
}
$mode = $argv[2] ?? '';
$stream = fopen('php://temp', 'w+');
fwrite($stream, $mode === 'item' ? "sku;title\nPRODUCT;Serialized\n" : "parentsku;title;set\nPRODUCT;Concurrent".($mode === 'pause' ? bin2hex(random_bytes(4)) : '').";Concurrent group\n");
rewind($stream);
echo "START\n";
flush();
$model = $mode === 'item' ? new Items_Model_DbTable_Item() : ($mode === 'pause' ? new PausingOptionImport() : new Items_Model_DbTable_Itemopt());
$model->importCsv($stream, ';');
echo "DONE\n";
