<?php

/**
 * Writes a deflated ZIP archive (ZIP64 where sizes or offsets need it) piece by piece, also across several requests:
 * the caller keeps the state that pause() returns and passes it back to the constructor. pause() ends a piece on a byte
 * boundary of the deflate stream (sync flush), so a later piece continues the same entry with a new compressor. PHP
 * flushes nothing for an empty input, so the last byte written is held back for the flush. The bytes a piece
 * wrote after the last saved state, for example before an aborted request, are cut off when the archive is reopened; a
 * file shorter than the state or with a second link is refused.
 * Every local header carries a ZIP64 field whose sizes are filled in once the entry is complete.
 */
class DEEC_Export_Zip
{
	public const WRITE_FAILED = 1;
	private const LIMIT = 0xFFFFFFFF;
	private const VERSION = 45;

	private $handle;
	private array $state;
	private $deflate = null;
	private $crc = null;
	private string $pending = '';

	public function __construct(string $path, ?array $state = null)
	{
		$this->state = $state ?? ['offset' => 0, 'entries' => [], 'entry' => null];
		$this->handle = @fopen($path, $state === null ? 'c+b' : 'r+b');
		if (!$this->handle) $this->fail('Export archive is unavailable');
		// Never cut a file that is linked elsewhere (a published archive) and never fill a missing part with zeros.
		$stat = fstat($this->handle);
		if (!$stat || $stat['nlink'] !== 1 || $stat['size'] < $this->state['offset']) {
			fclose($this->handle);
			$this->handle = null;
			throw new RuntimeException('Export archive does not match its state');
		}
		if (!ftruncate($this->handle, $this->state['offset']) || fseek($this->handle, $this->state['offset']) !== 0) $this->fail('Export archive is unavailable');
		if ($this->state['entry'] !== null) $this->resume();
	}

	public function begin(string $name): void
	{
		if ($this->state['entry'] !== null) throw new LogicException('An entry is still open');
		$time = time();
		$this->state['entry'] = ['name' => $name, 'offset' => $this->state['offset'], 'time' => $time, 'crc' => null, 'size' => 0, 'compressed' => 0];
		$this->put(pack('VvvvVVVVvv', 0x04034b50, self::VERSION, 0x0800, 8, $this->dosTime($time), 0, 0, 0, strlen($name), 20) . $name . pack('vvPP', 1, 16, 0, 0));
		$this->resume();
	}

	public function write(string $data): void
	{
		if ($data === '') return;
		hash_update($this->crc, $data);
		$this->state['entry']['size'] += strlen($data);
		$data = $this->pending . $data;
		$this->pending = substr($data, -1);
		$this->compressed(deflate_add($this->deflate, substr($data, 0, -1), ZLIB_NO_FLUSH));
	}

	// Ends the open entry and fills in its local header.
	public function end(): void
	{
		$this->compressed(deflate_add($this->deflate, $this->pending, ZLIB_FINISH));
		$this->pending = '';
		$entry = $this->state['entry'];
		$entry['crc'] = unpack('N', hash_final($this->crc, true))[1];
		$large = $entry['size'] >= self::LIMIT || $entry['compressed'] >= self::LIMIT;
		$this->patch($entry['offset'] + 14, pack('VVV', $entry['crc'], $large ? self::LIMIT : $entry['compressed'], $large ? self::LIMIT : $entry['size']));
		$this->patch($entry['offset'] + 30 + strlen($entry['name']) + 4, pack('PP', $entry['size'], $entry['compressed']));
		$this->state['entries'][] = $entry;
		$this->state['entry'] = null;
		$this->deflate = $this->crc = null;
	}

	// Ends the piece so that the state can be stored; the open entry continues in the next piece.
	public function pause(): array
	{
		if ($this->state['entry'] !== null) {
			if ($this->pending !== '') $this->compressed(deflate_add($this->deflate, $this->pending, ZLIB_SYNC_FLUSH));
			$this->pending = '';
			$this->state['entry']['crc'] = base64_encode(serialize($this->crc));
		}
		$this->close();
		return $this->state;
	}

	// Writes the central directory; the archive is complete afterwards.
	public function finish(): array
	{
		if ($this->state['entry'] !== null) throw new LogicException('An entry is still open');
		$start = $this->state['offset'];
		$entries = $this->state['entries'];
		foreach ($entries as $entry) {
			// The time of the local header, which an earlier request may have written in another time zone.
			if (fseek($this->handle, $entry['offset'] + 10) !== 0 || strlen($time = (string)fread($this->handle, 4)) !== 4 || fseek($this->handle, $this->state['offset']) !== 0) $this->fail('Export archive could not be read');
			$extra = ($entry['size'] >= self::LIMIT ? pack('P', $entry['size']) : '') . ($entry['compressed'] >= self::LIMIT ? pack('P', $entry['compressed']) : '')
				. ($entry['offset'] >= self::LIMIT ? pack('P', $entry['offset']) : '');
			if ($extra !== '') $extra = pack('vv', 1, strlen($extra)) . $extra;
			$this->put(pack('Vvvvv', 0x02014b50, 3 << 8 | self::VERSION, self::VERSION, 0x0800, 8) . $time . pack('VVVvvvvvVV', $entry['crc'],
				min($entry['compressed'], self::LIMIT), min($entry['size'], self::LIMIT), strlen($entry['name']), strlen($extra), 0, 0, 0, 0100644 << 16, min($entry['offset'], self::LIMIT)) . $entry['name'] . $extra);
		}
		$size = $this->state['offset'] - $start;
		$count = count($entries);
		if ($count >= 0xFFFF || $size >= self::LIMIT || $start >= self::LIMIT) {
			$record = $this->state['offset'];
			$this->put(pack('VPvvVVPPPP', 0x06064b50, 44, 3 << 8 | self::VERSION, self::VERSION, 0, 0, $count, $count, $size, $start) . pack('VVPV', 0x07064b50, 0, $record, 1));
		}
		$this->put(pack('VvvvvVVv', 0x06054b50, 0, 0, min($count, 0xFFFF), min($count, 0xFFFF), min($size, self::LIMIT), min($start, self::LIMIT), 0));
		$this->close();
		return $this->state;
	}

	private function resume(): void
	{
		$this->deflate = deflate_init(ZLIB_ENCODING_RAW, ['level' => 6]);
		$crc = $this->state['entry']['crc'];
		$this->crc = $crc === null ? hash_init('crc32b') : unserialize(base64_decode($crc, true), ['allowed_classes' => [HashContext::class]]);
		if (!$this->deflate || !$this->crc instanceof HashContext) throw new RuntimeException('Export archive state is invalid');
	}

	private function compressed($data): void
	{
		if ($data === false) throw new RuntimeException('Export data could not be compressed');
		$this->state['entry']['compressed'] += strlen($data);
		$this->put($data);
	}

	private function put(string $data): void
	{
		if ($data !== '' && fwrite($this->handle, $data) !== strlen($data)) $this->fail('Export archive could not be written');
		$this->state['offset'] += strlen($data);
	}

	private function patch(int $offset, string $data): void
	{
		if (fseek($this->handle, $offset) !== 0 || fwrite($this->handle, $data) !== strlen($data) || fseek($this->handle, $this->state['offset']) !== 0) $this->fail('Export archive could not be written');
	}

	private function close(): void
	{
		$handle = $this->handle;
		$this->handle = null;
		if (!fflush($handle) | !fclose($handle)) $this->fail('Export archive could not be written');
	}

	private function fail(string $message): void
	{
		if ($this->handle) fclose($this->handle);
		$this->handle = null;
		throw new RuntimeException($message, self::WRITE_FAILED);
	}

	private function dosTime(int $time): int
	{
		$date = getdate($time);
		return ($date['year'] - 1980) << 25 | $date['mon'] << 21 | $date['mday'] << 16 | $date['hours'] << 11 | $date['minutes'] << 5 | intdiv($date['seconds'], 2);
	}
}
