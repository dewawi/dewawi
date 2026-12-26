<?php

// A bounded report is also the existing InvalidArgumentException rejection contract.
class Items_Service_ImportValidation extends InvalidArgumentException
{
	const MAX_ERRORS = 5000;
	const MAX_REPORT_BYTES = 4194304;
	const DISPLAY_ERRORS = 100;
	const MAX_NOTICES = 1000;
	private array $errors = [];
	private array $notices = [];
	private int $noticeCount = 0;
	private array $rows = [];
	private array $checked = [];
	private array $invalid = [];
	private int $bytes = 0;
	private bool $complete = true;
	private int $detected = 0;
	private int $memoryLimit = 0;
	private bool $deferred = false;
	private array $ambiguousSkus = [];
	private array $sheets = [];

	public function __construct(array $rows = [])
	{
		parent::__construct('CSV validation failed');
		$memory = trim(ini_get('memory_limit'));
		if(preg_match('/^(\d+)([KMG]?)$/i', $memory, $match)) $this->memoryLimit = (int)$match[1] * (1024 ** (strpos(' KMG', strtoupper($match[2] ?: ' '))));
		$this->setRows($rows);
	}

	public function setRows(array $rows, string $identityField = 'sku'): void
	{
		$this->detected = count($rows);
		$this->rows = [];
		foreach($rows as $row) {
			$this->resources();
			$sku = (string)($row[$identityField] ?? '');
			$this->rows[$sku][] = ['_line' => (int)$row['_line'], '_physicalLine' => $row['_physicalLine'] ?? null, 'sku' => $sku];
		}
	}

	public function resources(): void
	{
		if($this->memoryLimit > 0 && memory_get_usage(true) + 8388608 > $this->memoryLimit) $this->abort('limit');
	}

	public function detected(int $count): void { $this->detected = $count; }
	public function checked(array $row): void { $this->checked[(int)$row['_line']] = true; }
	public function failed(array $row, string $field): bool { return isset($this->invalid[(int)$row['_line']][$field]); }
	public function hasErrors(): bool { return (bool)$this->errors; }
	public function rowFailed(array $row): bool { return isset($this->invalid[(int)$row['_line']]); }
	public function isComplete(): bool { return $this->complete; }
	public function ambiguousSkus(): array { return array_keys($this->ambiguousSkus); }

	// Workbook areas keep collecting after their own errors so that dependent areas can still be checked.
	public function defer(): self
	{
		$this->deferred = true;
		return $this;
	}

	public function add(array $row, string $field, string $reason, array $context = [], ?string $message = null): void
	{
		$this->resources();
		if(count($this->errors) >= self::MAX_ERRORS || $this->bytes >= self::MAX_REPORT_BYTES) $this->abort('limit');
		$record = (int)($row['_line'] ?? 0);
		$value = $row[$field] ?? '';
		$error = ['record' => $record, 'physicalLine' => $row['_physicalLine'] ?? null, 'identifier' => self::text($row['sku'] ?? $row['parentsku'] ?? $row['supplier'] ?? ''), 'field' => self::text($field), 'value' => self::text(is_scalar($value) ? (string)$value : ''), 'reason' => $reason, 'context' => array_map([self::class, 'text'], $context)];
		$this->errors[] = $error;
		$this->bytes += strlen(serialize($error));
		$this->invalid[$record][$field] = true;
		if(count($this->errors) === 1) $this->message = $message ?? ('CSV row '.$record.': '.$reason.' '.$field);
	}

	// Non-blocking notices are bounded; their total count stays exact.
	public function notice(array $row, string $field, string $reason, array $context = []): void
	{
		if(++$this->noticeCount > self::MAX_NOTICES) return;
		$this->notices[] = ['record' => (int)($row['_line'] ?? 0), 'identifier' => self::text($row['sku'] ?? $row['parentsku'] ?? $row['supplier'] ?? ''), 'field' => self::text($field), 'reason' => $reason, 'context' => array_map([self::class, 'text'], $context)];
	}

	public function notices(): array { return ['count' => $this->noticeCount, 'notices' => $this->notices]; }

	// Placeholders left after substitution have no value in the row or its attributes; they are reported, never filled.
	public function placeholders(array $row): void
	{
		foreach($row as $field => $value) {
			if($field === '_line' || !is_string($value) || !preg_match_all('/#([^#\s;&<>"](?:[^#;&<>"]{0,62}[^#\s;&<>"])?)#/u', $value, $matches)) continue;
			foreach(array_unique($matches[1]) as $name) $this->notice($row, (string)$field, 'placeholder', ['placeholder' => '#'.$name.'#']);
		}
	}

	public function capture(array $row, string $field, callable $validate)
	{
		try { return $validate(); }
		catch(Items_Service_ImportValueError $e) {
			$this->add($row, $e->field ?: $field, $e->reason, $e->context, $e->getMessage());
			return null;
		}
	}

	public function fields(array $values, array $columns, array $row): array
	{
		$result = [];
		foreach($values as $field => $value) {
			$normalized = $this->capture($row, $field, static fn() => Items_Service_CsvImport::values([$field => $value], $columns, (int)$row['_line']));
			if($normalized !== null) $result += $normalized;
		}
		return $result;
	}

	public function required(array $row, string $field): bool
	{
		if(trim((string)($row[$field] ?? '')) !== '') return true;
		if(!$this->failed($row, $field)) $this->add($row, $field, 'required', [], 'CSV row '.$row['_line'].': missing '.$field);
		return false;
	}

	public function ambiguous(string $sku, string $field): void
	{
		$this->ambiguousSkus[$sku] = true;
		foreach($this->rows[$sku] ?? [] as $row) $this->add($row + [$field => $sku], $field, 'ambiguous_sku', [], 'Ambiguous existing item SKU: '.$sku);
	}

	public function duplicateSkus(array $rows, array $keys, array $items): void
	{
		$groups = $identities = [];
		foreach($rows as $row) {
			$this->resources();
			$sku = $row['sku'] ?? '';
			if(trim($sku) === '' || !isset($keys[$sku])) continue;
			$groups[$keys[$sku]][] = $row;
			if(isset($items[$sku])) $identities[$items[$sku]['id']][] = $row;
		}
		foreach($groups as $group) if(count($group) > 1) foreach($group as $row) $this->add($row, 'sku', 'duplicate_sku', [], 'CSV row '.$row['_line'].': duplicate item SKU');
		foreach($identities as $group) if(count($group) > 1) foreach($group as $row) if(!$this->failed($row, 'sku')) $this->add($row, 'sku', 'duplicate_identity');
	}

	public function finish(): void { if($this->errors && !$this->deferred) throw $this; }

	public function abort(string $reason): void
	{
		$this->fatal($reason);
		throw $this;
	}

	public function fatal(string $reason): void
	{
		$this->message = 'CSV validation incomplete ('.$reason.'): '.$this->getMessage();
		$this->complete = false;
		$this->errors[] = ['record' => 0, 'physicalLine' => null, 'identifier' => '', 'field' => '', 'value' => '', 'reason' => 'fatal_'.$reason, 'context' => []];
	}

	// Rows are identified per worksheet; totals and the shared error/report limits apply to the whole workbook.
	public function sheet(string $area, string $sheet, self $source, int $total, int $skipped, int $header = 0, array $references = []): void
	{
		$report = $source->report();
		$records = [];
		foreach($report['errors'] as $error) {
			if(count($this->errors) >= self::MAX_ERRORS || $this->bytes >= self::MAX_REPORT_BYTES) {
				if($this->complete) $this->fatal('limit');
				break;
			}
			$error['sheet'] = self::text($sheet);
			// Option rows are grouped by their parent item, other rows by their own SKU.
			$error['reference'] = self::text($references[$error['record']] ?? $error['identifier']);
			$this->errors[] = $error;
			$this->bytes += strlen(serialize($error));
			if($error['record'] > $header) $records[$error['record']] = true;
			if(count($this->errors) === 1) $this->message = $sheet.': '.$source->getMessage();
		}
		$checked = min($report['checked'], $total);
		$status = 'complete';
		if($total === 0 && !$report['errors']) $status = 'empty';
		elseif($checked === 0) $status = 'unchecked';
		elseif($skipped || !$report['complete'] || $checked < $total) $status = 'partial';
		$this->sheets[] = ['area' => $area, 'sheet' => self::text($sheet), 'total' => $total, 'checked' => $checked, 'affected' => count($records), 'errorCount' => count($report['errors']), 'skipped' => $skipped, 'status' => $status];
	}

	public function report(): array
	{
		if($this->sheets) {
			$sum = fn(string $key): int => array_sum(array_column($this->sheets, $key));
			$complete = $this->complete && !array_diff(array_column($this->sheets, 'status'), ['complete', 'empty']);
			return ['total' => $sum('total'), 'checked' => $sum('checked'), 'affected' => $sum('affected'), 'errorCount' => count($this->errors), 'saved' => 0, 'complete' => $complete, 'skipped' => $sum('skipped'), 'sheets' => $this->sheets, 'errors' => $this->errors];
		}
		$affected = array_filter(array_keys($this->invalid), static fn($record) => $record > 1);
		return ['total' => $this->detected, 'checked' => count($this->checked), 'affected' => count($affected), 'errorCount' => count($this->errors), 'saved' => 0, 'complete' => $this->complete, 'errors' => $this->errors];
	}

	public static function text($value): string
	{
		return mb_substr(mb_scrub((string)$value, 'UTF-8'), 0, 512, 'UTF-8');
	}
}
