<?php

class Items_Service_TechnicalFiles
{
	private function context(int $itemId, bool $write = false): array
	{
		try { $access = (new Items_Service_TechnicalDataset())->fileContext($write); }
		catch(RuntimeException $e) { throw new DomainException('Technical access denied', 403, $e); }
		$item = Zend_Db_Table::getDefaultAdapter()->fetchRow('SELECT id, clientid, parentid, manufacturersku, manufacturerid FROM item WHERE id = ? AND clientid = ? AND deleted = 0', [$itemId, $access['owner']]);
		if(!$item) throw new DomainException('Technical article unavailable', 403);
		$path = BASE_PATH.'/files/items/'.(new DEEC_Directory())->getUrl($itemId, $access['owner']);
		DEEC_Emailattachment::checkPath($path);
		return $access + ['item' => $item, 'path' => $path];
	}

	public function sources(int $itemId): array
	{
		$c = $this->context($itemId); $files = [];
		if(!is_dir($c['path'])) return [];
		foreach(scandir($c['path']) as $name) if(DEEC_Directory::validUploadName($name) && in_array(strtolower(pathinfo($name, PATHINFO_EXTENSION)), ['xls', 'json'], true) && is_file($c['path'].'/'.$name) && !is_link($c['path'].'/'.$name)) $files[] = $name;
		return $files;
	}

	private function source(array $c, string $filename): string
	{
		if(!DEEC_Directory::validUploadName($filename) || basename($filename) !== $filename || !in_array(strtolower(pathinfo($filename, PATHINFO_EXTENSION)), ['xls', 'json'], true)) throw new InvalidArgumentException('Invalid technical source name');
		$path = $c['path'].'/'.$filename;
		DEEC_Emailattachment::checkPath($path);
		if(!is_file($path) || !is_readable($path) || realpath($path) !== $path || filesize($path) < 8 || filesize($path) > 2097152) throw new RuntimeException('Technical source unavailable');
		return $path;
	}

	public function preview(int $itemId, string $filename, string $type = 'compressor_polynomial'): stdClass
	{
		$c = $this->context($itemId, true);
		$bytes = file_get_contents($this->source($c, $filename));
		return $this->normalize($c, $filename, $bytes, $type);
	}

	private function normalize(array $c, string $filename, string $bytes, string $type): stdClass
	{
		if(!in_array($type, Items_Service_TechnicalSchema::TYPES, true)) throw new InvalidArgumentException('Unknown technical data type');
		$prefix = 'article:'.$c['owner'].':'.$c['item']['id'].':'.$type;
		if(strtolower(pathinfo($filename, PATHINFO_EXTENSION)) === 'xls') {
			if($type !== 'compressor_polynomial') throw new InvalidArgumentException('Unsupported technical XLS adapter');
			$temp = tempnam(sys_get_temp_dir(), 'dewawi-danfoss-');
			if($temp === false) throw new RuntimeException('Technical temporary file unavailable');
			try {
				chmod($temp, 0600);
				if(file_put_contents($temp, $bytes) !== strlen($bytes)) throw new RuntimeException('Technical temporary write failed');
				$datasets = (new Items_Service_DanfossPolynomial())->read($temp, $filename, $prefix, 1);
			} finally { unlink($temp); }
		} else {
			$bundle = (new Items_Service_TechnicalDataset())->validateJson($bytes);
			if(!empty($bundle->profiles) || count($bundle->datasets) !== 1) throw new InvalidArgumentException('A technical JSON article source contains one dataset');
			$datasets = $bundle->datasets;
			foreach($datasets as $i => $record) {
				if($record->dataset_type !== $type || isset($record->file_ref)) throw new InvalidArgumentException('Mixed or indirect technical source');
				$record->dataset_key = $prefix.':'.($i + 1); $record->revision = 1;
				unset($record->supersedes);
				$record->source = (object)['filename' => $filename, 'sha256' => hash('sha256', $bytes), 'locator' => 'datasets['.$i.']'];
			}
		}
		foreach($datasets as $record) {
			if(isset($record->data->model) && $record->data->model !== trim((string)$c['item']['manufacturersku'])) throw new InvalidArgumentException('Technical model differs from the article manufacturer code');
		}
		return (object)['format' => 'dewawi-article-technical', 'format_version' => 1, 'itemid' => (int)$c['item']['id'], 'ownerid' => $c['owner'], 'source_filename' => $filename, 'source_sha256' => hash('sha256', $bytes), 'dataset_type' => $type, 'datasets' => $datasets];
	}

	private function directory(array $c, bool $create = false): string
	{
		$path = $c['path'].'/technical';
		DEEC_Emailattachment::checkPath($path);
		if($create && !is_dir($path) && !mkdir($path, 0775)) throw new RuntimeException('Technical directory unavailable');
		return $path;
	}

	private function lock(string $directory, callable $work)
	{
		DEEC_Emailattachment::checkPath($directory.'/.lock');
		$lock = fopen($directory.'/.lock', 'c');
		if(!$lock) throw new RuntimeException('Technical lock unavailable');
		try {
			if(!flock($lock, LOCK_EX | LOCK_NB)) throw new RuntimeException('Technical article busy');
			return $work();
		} finally { flock($lock, LOCK_UN); fclose($lock); }
	}

	private function write(string $path, string $bytes): void
	{
		$file = fopen($path, 'x');
		if(!$file) throw new RuntimeException('Technical file already exists');
		try {
			if(fwrite($file, $bytes) !== strlen($bytes) || !fflush($file) || !fsync($file)) throw new RuntimeException('Technical write failed');
		} finally { fclose($file); }
		if(!chmod($path, 0444)) throw new RuntimeException('Technical file protection failed');
	}

	public function create(int $itemId, string $filename, string $type, string $previewHash): stdClass
	{
		$c = $this->context($itemId, true);
		$bytes = file_get_contents($this->source($c, $filename));
		$preview = $this->normalize($c, $filename, $bytes, $type);
		if(!hash_equals($previewHash, hash('sha256', Items_Service_TechnicalJson::encode($preview)))) throw new RuntimeException('Technical preview has changed');
		$directory = $this->directory($c, true);
		return $this->lock($directory, function() use ($c, $directory, $preview, $bytes) {
			$revision = 1;
			foreach(scandir($directory) as $name) if(preg_match('/^r([1-9][0-9]*)$/D', $name, $m)) $revision = max($revision, (int)$m[1] + 1);
			$preview->revision = $revision; $preview->created = gmdate('Y-m-d H:i:s'); $preview->createdby = $c['actor'];
			foreach($preview->datasets as $record) $record->revision = $revision;
			$json = Items_Service_TechnicalJson::encode($preview); $hash = hash('sha256', $json);
			if(strlen($json) > 4194304) throw new InvalidArgumentException('Technical revision exceeds byte budget');
			$stage = $directory.'/.pending-'.bin2hex(random_bytes(16));
			if(!mkdir($stage, 0775)) throw new RuntimeException('Technical staging failed');
			try {
				$this->write($stage.'/source.'.strtolower(pathinfo($preview->source_filename, PATHINFO_EXTENSION)), $bytes);
				$this->write($stage.'/data.json', $json);
				$this->write($stage.'/sha256', $hash);
				if(!rename($stage, $directory.'/r'.$revision)) throw new RuntimeException('Technical publication failed');
			} finally {
				if(is_dir($stage)) { foreach(scandir($stage) as $name) if($name !== '.' && $name !== '..') unlink($stage.'/'.$name); rmdir($stage); }
			}
			return (object)['itemid' => (int)$c['item']['id'], 'revision' => $revision, 'sha256' => $hash];
		});
	}

	public function read(stdClass $reference): stdClass
	{
		$ref = (new Items_Service_TechnicalSchema())->fileReference($reference);
		$c = $this->context($ref->itemid);
		return $this->readArchive($ref, $c);
	}

	private function readArchive(stdClass $ref, array $c, ?Shops_Service_BergcoldPublication $publication = null): stdClass
	{
		$path = $this->directory($c).'/r'.$ref->revision;
		DEEC_Emailattachment::checkPath($path.'/data.json');
		if(!is_file($path.'/data.json') || filesize($path.'/data.json') > 4194304) throw new RuntimeException('Technical revision unavailable');
		if($publication) {
			if(filesize($path.'/data.json') > 262144) throw new DomainException('Public technical file budget exceeded');
			$publication->fileBudget($path.'/data.json', filesize($path.'/data.json'));
		}
		$json = file_get_contents($path.'/data.json');
		if(!hash_equals($ref->sha256, hash('sha256', $json))) throw new RuntimeException('Technical revision hash mismatch');
		$schema = new Items_Service_TechnicalSchema();
		$data = $schema->fields(Items_Service_TechnicalJson::decode($json), ['format' => ['dewawi-article-technical'], 'format_version' => 'int', 'itemid' => 'int', 'ownerid' => 'int', 'revision' => 'int', 'created' => 'text', 'createdby' => 'int', 'source_filename' => 'text', 'source_sha256' => 'hash', 'dataset_type' => Items_Service_TechnicalSchema::TYPES, 'datasets' => 'list:object']);
		if($data->format_version !== 1 || $data->itemid !== $ref->itemid || $data->ownerid !== $c['owner'] || $data->revision !== $ref->revision || !$data->datasets || !DEEC_Directory::validUploadName($data->source_filename)) throw new RuntimeException('Technical article revision mismatch');
		$extension = strtolower(pathinfo($data->source_filename, PATHINFO_EXTENSION));
		if(!in_array($extension, ['xls', 'json'], true)) throw new RuntimeException('Invalid technical source format');
		$source = $path.'/source.'.$extension;
		DEEC_Emailattachment::checkPath($source);
		if(!is_file($source) || filesize($source) > 2097152 || !hash_equals($data->source_sha256, hash_file('sha256', $source))) throw new RuntimeException('Technical original missing or changed');
		if($publication) $publication->fileBudget($source, filesize($source));
		$keys = [];
		foreach($data->datasets as &$record) {
			$record = $schema->dataset($record);
			if(isset($record->file_ref) || $record->dataset_type !== $data->dataset_type || $record->revision !== $data->revision || $record->source->filename !== $data->source_filename || $record->source->sha256 !== $data->source_sha256 || isset($keys[$record->dataset_key])) throw new RuntimeException('Technical source binding mismatch');
			if(isset($record->data->model) && $record->data->model !== trim((string)$c['item']['manufacturersku'])) throw new RuntimeException('Technical article identity changed');
			$keys[$record->dataset_key] = true;
		}
		return $data;
	}

	public function publishedDataset(string $type, string $key, stdClass $reference, Shops_Service_BergcoldPublication $publication): stdClass
	{
		if($type !== 'compressor_polynomial') throw new DomainException('Technical publication unavailable');
		$ref = (new Items_Service_TechnicalSchema())->fileReference($reference);
		$data = $this->readArchive($ref, $publication->fileContext($key, $ref), $publication);
		foreach($data->datasets as $record) if($record->dataset_key === $key && $record->dataset_type === $type) { $publication->authorizeRecord($record); $record->file_ref = $ref; return $record; }
		throw new DomainException('Technical publication unavailable');
	}

	public function dataset(string $type, string $key, stdClass $reference): stdClass
	{
		$data = $this->read($reference);
		foreach($data->datasets as $record) if($record->dataset_type === $type && $record->dataset_key === $key) { $record->file_ref = $reference; return $record; }
		throw new RuntimeException('Exact technical file dataset unavailable');
	}

	public function bundle(stdClass $reference): string
	{
		$data = $this->read($reference);
		foreach($data->datasets as $record) $record->file_ref = $reference;
		return Items_Service_TechnicalJson::encode((object)['format' => 'dewawi-technical-import', 'format_version' => 1, 'datasets' => $data->datasets]);
	}

	public function revisions(int $itemId): array
	{
		$c = $this->context($itemId); $directory = $this->directory($c); $result = [];
		if(!is_dir($directory)) return [];
		foreach(scandir($directory) as $name) if(preg_match('/^r([1-9][0-9]*)$/D', $name, $m)) {
			try {
				DEEC_Emailattachment::checkPath($directory.'/'.$name.'/sha256');
				if(!is_file($directory.'/'.$name.'/sha256') || filesize($directory.'/'.$name.'/sha256') !== 64) throw new RuntimeException('Technical revision manifest unavailable');
				$ref = (object)['itemid' => $itemId, 'revision' => (int)$m[1], 'sha256' => trim(file_get_contents($directory.'/'.$name.'/sha256'))];
				$result[] = ['reference' => $ref, 'data' => $this->read($ref), 'error' => false];
			} catch(Throwable $e) { $result[] = ['reference' => (object)['revision' => (int)$m[1]], 'error' => true]; }
		}
		return $result;
	}

	public function active(int $itemId): ?stdClass
	{
		$ref = $this->activeReference($itemId, $this->context($itemId));
		if($ref) $this->read($ref);
		return $ref;
	}

	public function publishedActive(string $key, stdClass $ref, Shops_Service_BergcoldPublication $publication): void
	{
		$c = $publication->fileContext($key, $ref);
		if($this->activeReference($ref->itemid, $c) != $ref) throw new DomainException('BERGCOLD_ATTRIBUTE_ACTIVE_CHANGED');
	}

	private function activeReference(int $itemId, array $c): ?stdClass
	{
		$path = $this->directory($c).'/active.json';
		DEEC_Emailattachment::checkPath($path);
		if(!is_file($path)) return null;
		if(filesize($path) > 1024) throw new RuntimeException('Invalid active article revision');
		$ref = (new Items_Service_TechnicalSchema())->fileReference(Items_Service_TechnicalJson::decode(file_get_contents($path)));
		if($ref->itemid !== $itemId) throw new RuntimeException('Invalid active article revision');
		return $ref;
	}

	public function activate(stdClass $reference): void
	{
		$ref = (new Items_Service_TechnicalSchema())->fileReference($reference);
		$c = $this->context($ref->itemid, true); $this->read($ref);
		// Registration is idempotent; a failed DB write leaves an inactive, retryable archive.
		(new Items_Service_TechnicalDataset())->importJson($this->bundle($ref));
		$directory = $this->directory($c);
		$this->lock($directory, function() use ($directory, $ref) {
			DEEC_Emailattachment::checkPath($directory.'/active.json');
			$temp = $directory.'/.active-'.bin2hex(random_bytes(16));
			try {
				$this->write($temp, Items_Service_TechnicalJson::encode($ref));
				if(!rename($temp, $directory.'/active.json')) throw new RuntimeException('Technical activation failed');
			} finally { if(is_file($temp)) unlink($temp); }
		});
	}

	public static function csrf(): string
	{
		$session = new Zend_Session_Namespace('ArticleTechnical');
		if(empty($session->csrf)) $session->csrf = bin2hex(random_bytes(32));
		return $session->csrf;
	}

	public function view(int $itemId): array
	{
		$this->context($itemId);
		$canWrite = (new DEEC_Permission((array)Zend_Registry::get('User')))->hasPermission('items', 'item', 'edit')
			&& (new DEEC_Permission((array)Zend_Registry::get('User')))->hasPermission('items', 'technicaldataset', 'import');
		$active = null; $error = false;
		try { $active = $this->active($itemId); } catch(RuntimeException|InvalidArgumentException $e) { $error = true; }
		return ['itemid' => $itemId, 'sources' => $this->sources($itemId), 'revisions' => $this->revisions($itemId), 'active' => $active, 'integrity_error' => $error, 'canWrite' => $canWrite, 'csrf' => self::csrf()];
	}
}
