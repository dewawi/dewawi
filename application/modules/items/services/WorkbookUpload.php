<?php

// The source stays in the server-side session, never in a public or user-named path.
// Each import page keeps its own upload: the Excel import ('') and the CSV import of one area.
class Items_Service_WorkbookUpload
{
	private Zend_Session_Namespace $session;
	private array $context;

	public function __construct(string $area = '')
	{
		$this->session = new Zend_Session_Namespace('ItemWorkbook'.($area === '' ? '' : '_'.$area));
		$this->context = [(int)Zend_Registry::get('Client')['id'], (int)Zend_Registry::get('User')['id']];
		if(isset($this->session->upload) && ($this->session->upload['expires'] < time() || $this->session->upload['context'] !== $this->context)) $this->clear();
	}

	public function store(array $upload): void
	{
		if(!is_string($upload['bytes'] ?? null) || strlen($upload['bytes']) > Items_Service_ExcelImport::MAX_BYTES) throw new InvalidArgumentException('ITEMS_EXCEL_FILE');
		$this->session->upload = $upload + ['expires' => time() + 1800, 'context' => $this->context, 'sha256' => hash('sha256', $upload['bytes'])];
		$this->session->setExpirationSeconds(1800, ['upload', 'preview']);
		unset($this->session->preview);
	}

	// $excel reads the areas of another import than the product import.
	public function read(array $mapping = [], ?callable $known = null, ?Items_Service_ExcelImport $excel = null): array
	{
		$upload = $this->session->upload;
		if(!$upload || !hash_equals($upload['sha256'], hash('sha256', $upload['bytes']))) throw new InvalidArgumentException('ITEMS_EXCEL_EXPIRED');
		// The import log names the uploaded file by its SHA-256 and format, never by its name.
		$source = ['source' => ['sha256' => $upload['sha256'], 'format' => $upload['extension']]];
		// A CSV file is the area's only worksheet; the posted selection never applies to it.
		if($upload['extension'] === 'csv') return Items_Service_CsvImport::workbook($upload['bytes'], $upload['name'], $upload['separator'], $upload['enclosure'], $upload['area'], $known, $excel) + $source;
		$path = tempnam(sys_get_temp_dir(), 'dewawi-workbook-');
		if($path === false) throw new RuntimeException('Could not create workbook temporary file');
		try {
			chmod($path, 0600);
			if(file_put_contents($path, $upload['bytes']) !== strlen($upload['bytes'])) throw new RuntimeException('Could not write workbook temporary file');
			// A product data CSV-ZIP has fixed sheets; the posted selection never applies to it.
			if($upload['extension'] === 'zip' && !$excel) return (new Items_Service_ProductArchive())->read($path, $known) + $source;
			return ($excel ?? new Items_Service_ExcelImport())->read($path, $upload['extension'], $mapping, $known) + $source;
		} finally { unlink($path); }
	}

	public function preview(array $mapping, array $result): void
	{
		$this->session->preview = ['mapping' => $mapping, 'clear' => $result['clear'] ?? [], 'existing' => $result['existing'] ?? false, 'modes' => $result['modes'] ?? [], 'fingerprint' => $result['fingerprint'], 'nonce' => bin2hex(random_bytes(32))];
	}

	public function confirmation(string $nonce): array
	{
		$preview = $this->session->preview;
		if(!$this->session->upload || !$preview || !hash_equals($preview['nonce'], $nonce)) throw new InvalidArgumentException('ITEMS_EXCEL_EXPIRED');
		return $preview;
	}

	// The stored upload without its bytes: name, SHA-256 of the file and what the page stored with it.
	public function source(): array
	{
		if(!$this->session->upload) throw new InvalidArgumentException('ITEMS_EXCEL_EXPIRED');
		return array_diff_key($this->session->upload, ['bytes' => true]);
	}

	public function nonce(): string { return $this->session->preview['nonce'] ?? ''; }
	public function clear(): void { unset($this->session->upload, $this->session->preview); }
	public function invalidate(): void { unset($this->session->preview); }
}
