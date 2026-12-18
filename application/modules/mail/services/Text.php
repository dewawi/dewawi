<?php

/**
 * Local text of a document (an attachment of a message or a file of the tenant's knowledge, Mail_Service_Knowledge), page
 * by page, without any external service. Text PDFs are read by the optional poppler `pdftotext` of the server, in its own
 * process without a shell, with a minimal environment, from a private temporary file and within limits of size, pages,
 * output, time and memory; plain text files are read directly. Images and Office files (format()) are stored only: scans
 * need OCR, and the Office readers under library/Zend/Search/Lucene/Document read whole archive parts without a limit
 * and leave out tables. Nothing is ever executed from the document: no links followed, no macros, no formulas, no
 * archive unpacked; its text is foreign data.
 *
 * Operators may name the reader in the private configs/mail.ini (`[documents] pdftotext = /path/to/pdftotext`, or `off`);
 * without an entry the usual system paths are tried. Without a reader a PDF gets the status unavailable and everything
 * else keeps working.
 */
final class Mail_Service_Text
{
	public const SIZE = 10485760;
	public const PAGES = 40;
	public const OUTPUT = 1048576;
	public const SECONDS = 10;
	private const MEMORY = 536870912;
	// A page with fewer letters or digits than this has no usable text (a scan, an image, an empty page).
	private const PAGE_TEXT = 20;
	private const READERS = ['/usr/bin/pdftotext', '/usr/local/bin/pdftotext'];
	private const LIMITER = '/usr/bin/prlimit';
	// The formats of the tenant's documents: kind => [content type, extensions]. pdf and text are read, the others stored only.
	public const FORMATS = [
		'pdf' => ['application/pdf', ['pdf']],
		'text' => ['text/plain', ['txt']],
		'png' => ['image/png', ['png']],
		'jpeg' => ['image/jpeg', ['jpg', 'jpeg']],
		'docx' => ['application/vnd.openxmlformats-officedocument.wordprocessingml.document', ['docx']],
		'xlsx' => ['application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', ['xlsx']],
		'pptx' => ['application/vnd.openxmlformats-officedocument.presentationml.presentation', ['pptx']],
		'ods' => ['application/vnd.oasis.opendocument.spreadsheet', ['ods']],
	];
	public const IMAGES = ['png', 'jpeg'];
	// The main part an Office Open XML file of a kind has.
	private const OFFICE = ['docx' => 'word/document.xml', 'xlsx' => 'xl/workbook.xml', 'pptx' => 'ppt/presentation.xml'];
	private const ENTRIES = 5000;

	/**
	 * What kind of document a file is, by its first bytes and then its declared type and name: pdf, text or null (not
	 * offered).
	 */
	public static function kind(string $filename, string $contenttype, string $head): ?string
	{
		if (str_starts_with(ltrim(substr($head, 0, 1024)), '%PDF-')) return 'pdf';
		$extension = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
		if ($extension === 'pdf' || strtolower($contenttype) === 'application/pdf') return 'pdf';
		if ((strtolower($contenttype) === 'text/plain' || $extension === 'txt') && !str_contains(substr($head, 0, 8192), "\0")) return 'text';
		return null;
	}

	/** The kind of FORMATS a file name says, or null. */
	public static function named(string $filename): ?string
	{
		$extension = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
		foreach (self::FORMATS as $kind => [, $extensions]) if (in_array($extension, $extensions, true)) return $kind;
		return null;
	}

	/**
	 * What a file of the tenant's documents is, by its content, which must agree with its name: ['kind' => a kind of
	 * FORMATS] or ['reason' => why it is not taken]: type (no format of FORMATS, or its name says another one), macros
	 * (an Office file with macros, scripts or ActiveX), defect (not readable as its kind), size, empty. Office files are
	 * archives: their parts are only listed and two small ones read, never unpacked or loaded.
	 * @return array{kind?: string, reason?: string}
	 */
	public static function format(string $filename, string $contenttype, string $bytes): array
	{
		if ($bytes === '') return ['reason' => 'empty'];
		if (strlen($bytes) > self::SIZE) return ['reason' => 'size'];
		$named = self::named($filename);
		$is = static fn(string $kind): array => $named === $kind ? ['kind' => $kind] : ['reason' => 'type'];
		if ($named === null) return ['reason' => 'type'];
		if (str_starts_with(ltrim(substr($bytes, 0, 1024)), '%PDF-')) return $is('pdf');
		if ($named === 'pdf') return ['reason' => 'defect'];
		if (str_starts_with($bytes, "\x89PNG\r\n\x1a\n")) return @getimagesizefromstring($bytes) ? $is('png') : ['reason' => 'defect'];
		if (str_starts_with($bytes, "\xFF\xD8\xFF")) return @getimagesizefromstring($bytes) ? $is('jpeg') : ['reason' => 'defect'];
		if (str_starts_with($bytes, "PK\x03\x04")) return self::office($bytes, $is);
		if ($named === 'text') return self::kind($filename, $contenttype, substr($bytes, 0, 8192)) === 'text' ? ['kind' => 'text'] : ['reason' => 'defect'];
		return ['reason' => 'defect'];
	}

	// An Office archive by its listed parts; nothing in it is unpacked or run.
	private static function office(string $bytes, callable $is): array
	{
		$temporary = tempnam(sys_get_temp_dir(), 'dewawi-office-');
		if ($temporary === false) return ['reason' => 'defect'];
		try {
			if (file_put_contents($temporary, $bytes) !== strlen($bytes)) return ['reason' => 'defect'];
			$zip = new ZipArchive();
			if ($zip->open($temporary, ZipArchive::RDONLY | ZipArchive::CHECKCONS) !== true) return ['reason' => 'defect'];
			try {
				if ($zip->numFiles < 1 || $zip->numFiles > self::ENTRIES) return ['reason' => 'defect'];
				$names = [];
				for ($index = 0; $index < $zip->numFiles; $index++) $names[] = (string)$zip->getNameIndex($index);
				foreach ($names as $name) if (preg_match('~(^|/)(vbaProject\.bin|vbaData\.xml|activeX/|Basic/|Scripts/)~i', $name)) return ['reason' => 'macros'];
				// OpenDocument: the first part names the type.
				if ($names[0] === 'mimetype') return (string)$zip->getFromIndex(0, 128) === self::FORMATS['ods'][0] && in_array('content.xml', $names, true) ? $is('ods') : ['reason' => 'type'];
				$types = in_array('[Content_Types].xml', $names, true) ? (string)$zip->getFromName('[Content_Types].xml', 1048576) : '';
				if ($types === '') return ['reason' => 'defect'];
				if (stripos($types, 'macroEnabled') !== false) return ['reason' => 'macros'];
				foreach (self::OFFICE as $kind => $part) if (in_array($part, $names, true)) return $is($kind);
				return ['reason' => 'type'];
			} finally { $zip->close(); }
		} finally { @unlink($temporary); }
	}

	/** The PDF reader to use: an executable absolute path, or null when there is none or the operator switched it off. */
	public static function reader(): ?string
	{
		$path = BASE_PATH . DEEC_Mail_NetworkPolicy::FILE;
		$ini = is_file($path) && !is_link($path) ? @parse_ini_file($path, true, INI_SCANNER_RAW) : [];
		$configured = is_array($ini) && is_array($ini['documents'] ?? null) && is_string($ini['documents']['pdftotext'] ?? null) ? trim($ini['documents']['pdftotext']) : null;
		if ($configured !== null && in_array(strtolower($configured), ['', '0', 'off', 'false', 'no'], true)) return null;
		foreach ($configured !== null ? [$configured] : self::READERS as $candidate) {
			if (str_starts_with($candidate, '/') && is_file($candidate) && is_executable($candidate)) return $candidate;
		}
		return null;
	}

	/**
	 * The text of a document by page. status: ok (every page read has text), partial (pages without text, or more pages
	 * than PAGES: named in missing and more), scan (no page has text), protected (password or copying not allowed),
	 * defect (not readable as its kind), limit (too large, too much text or too slow), unavailable (no PDF reader), image
	 * or office (stored only, FORMATS) or unsupported. pages: page number => text of the pages read (also empty ones); missing: pages without text.
	 * @return array{status: string, pages: array<int, string>, missing: int[], more: bool}
	 */
	public static function extract(string $kind, string $bytes): array
	{
		$none = static fn(string $status): array => ['status' => $status, 'pages' => [], 'missing' => [], 'more' => false];
		if (strlen($bytes) > self::SIZE) return $none('limit');
		if ($kind === 'text') {
			if (str_contains($bytes, "\0")) return $none('defect');
			$text = mb_check_encoding($bytes, 'UTF-8') ? $bytes : mb_convert_encoding($bytes, 'UTF-8', 'Windows-1252');
			if (strlen($text) > self::OUTPUT) return $none('limit');
			$text = self::clean($text);
			return self::letters($text) < self::PAGE_TEXT ? ['status' => 'scan', 'pages' => [1 => $text], 'missing' => [1], 'more' => false] : ['status' => 'ok', 'pages' => [1 => $text], 'missing' => [], 'more' => false];
		}
		if (in_array($kind, self::IMAGES, true)) return $none('image');
		if (isset(self::FORMATS[$kind]) && $kind !== 'pdf') return $none('office');
		if ($kind !== 'pdf') return $none('unsupported');
		if (!str_starts_with(ltrim(substr($bytes, 0, 1024)), '%PDF-')) return $none('defect');
		$reader = self::reader();
		if ($reader === null) return $none('unavailable');
		// One page beyond the limit tells whether there are more.
		$run = self::run($reader, ['-enc', 'UTF-8', '-f', '1', '-l', (string)(self::PAGES + 1)], $bytes);
		if ($run['status'] === 'limit') return $none('limit');
		if ($run['status'] !== 'ok') return $none(preg_match('/password|permission|copying/i', $run['error']) ? 'protected' : 'defect');
		// pdftotext ends every page with a form feed; the text after the last one is empty.
		$parts = explode("\f", $run['output']);
		if (end($parts) === '' || trim((string)end($parts)) === '') array_pop($parts);
		if (!$parts) return $none('defect');
		$more = count($parts) > self::PAGES;
		$pages = $missing = [];
		foreach (array_slice($parts, 0, self::PAGES) as $index => $page) {
			$pages[$index + 1] = self::clean($page);
			if (self::letters($pages[$index + 1]) < self::PAGE_TEXT) $missing[] = $index + 1;
		}
		$status = count($missing) === count($pages) ? 'scan' : ($missing || $more ? 'partial' : 'ok');
		return ['status' => $status, 'pages' => $pages, 'missing' => $missing, 'more' => $more];
	}

	/** Text as stored and shown: valid UTF-8, line breaks and tabs only, no more than two empty lines in a row. */
	public static function clean(string $text): string
	{
		$text = mb_convert_encoding($text, 'UTF-8', 'UTF-8');
		$text = preg_replace('/[^\P{Cc}\n\t]|\p{Cf}/u', '', str_replace(["\r\n", "\r"], "\n", $text)) ?? '';
		$text = preg_replace('/[ \t]+\n/u', "\n", $text) ?? '';
		return trim(preg_replace("/\n{3,}/u", "\n\n", $text) ?? '');
	}

	private static function letters(string $text): int { return (int)preg_match_all('/[\p{L}\p{N}]/u', $text); }

	/**
	 * Runs the reader on the bytes, passed as an open private temporary file (never a path the document could name), with
	 * an empty environment, no shell and, where prlimit exists, limits of memory, CPU time and written files.
	 * @return array{status: string, output: string, error: string} status ok, failed or limit
	 */
	private static function run(string $reader, array $arguments, string $bytes): array
	{
		$file = tmpfile();
		if ($file === false || fwrite($file, $bytes) !== strlen($bytes) || !rewind($file)) return ['status' => 'failed', 'output' => '', 'error' => ''];
		$command = array_merge([$reader], $arguments, ['/proc/self/fd/3', '-']);
		if (is_file(self::LIMITER) && is_executable(self::LIMITER)) $command = array_merge([self::LIMITER, '--as=' . self::MEMORY, '--cpu=' . (self::SECONDS + 5), '--fsize=0', '--'], $command);
		$process = proc_open($command, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w'], 3 => $file], $pipes, sys_get_temp_dir(), ['LANG' => 'C.UTF-8', 'PATH' => '/usr/bin:/bin'], ['bypass_shell' => true]);
		if (!is_resource($process)) { fclose($file); return ['status' => 'failed', 'output' => '', 'error' => '']; }
		fclose($pipes[0]);
		stream_set_blocking($pipes[1], false);
		stream_set_blocking($pipes[2], false);
		$output = $error = '';
		$status = 'ok';
		$exit = -1;
		$deadline = microtime(true) + self::SECONDS;
		try {
			do {
				$output .= stream_get_contents($pipes[1], max(1, self::OUTPUT + 1 - strlen($output)));
				$error .= stream_get_contents($pipes[2], max(1, 8193 - strlen($error)));
				$state = proc_get_status($process);
				if (strlen($output) > self::OUTPUT) { $status = 'limit'; break; }
				if (!$state['running']) { $exit = $state['exitcode']; break; }
				if (microtime(true) >= $deadline) { $status = 'limit'; break; }
				usleep(10000);
			} while (true);
			if ($status !== 'ok') proc_terminate($process, 9);
			else {
				$output .= stream_get_contents($pipes[1], max(1, self::OUTPUT + 1 - strlen($output)));
				$error .= stream_get_contents($pipes[2], max(1, 8193 - strlen($error)));
			}
		} finally {
			fclose($pipes[1]);
			fclose($pipes[2]);
			$closed = proc_close($process);
			fclose($file);
		}
		if ($status === 'ok' && strlen($output) > self::OUTPUT) $status = 'limit';
		if ($status === 'ok' && ($exit < 0 ? $closed : $exit) !== 0) $status = 'failed';
		return ['status' => $status, 'output' => $output, 'error' => substr($error, 0, 8192)];
	}
}
