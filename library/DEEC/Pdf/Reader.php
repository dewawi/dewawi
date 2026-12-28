<?php

/**
 * The optional poppler `pdftotext` of the server, shared by the text of documents (Mail_Service_Text) and the word
 * positions of PDF tables (DEEC_Pdf_Tables). It runs in its own process without a shell, with a minimal environment, on
 * a private temporary file (or a file the caller opened and checked, runHandle()) and within the limits of output, time
 * and memory each caller passes; callers pass only fixed arguments, never a value from the document. Operators may name
 * the reader in the private configs/mail.ini (`[documents] pdftotext = /path/to/pdftotext`, or `off`), which applies to
 * every use; without an entry the usual system paths are tried. The page count comes from poppler's `pdfinfo` next to
 * the reader, which is off with it.
 */
final class DEEC_Pdf_Reader
{
	private const READERS = ['/usr/bin/pdftotext', '/usr/local/bin/pdftotext'];
	private const LIMITER = '/usr/bin/prlimit';

	/** Whether runs are bounded in memory and CPU time (prlimit exists); without it only output and time are. */
	public static function limited(): bool { return is_file(self::LIMITER) && is_executable(self::LIMITER); }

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
	 * Runs the reader on the bytes, passed as an open private temporary file (never a path the document could name), with
	 * an empty environment, no shell and, where prlimit exists, limits of memory, CPU time and written files. The caller
	 * gives the fixed arguments and its limits: at most $output bytes of output, $seconds of time (CPU $seconds + 5) and
	 * $memory bytes of address space.
	 * @return array{status: string, output: string, error: string} status ok, failed or limit
	 */
	public static function run(string $reader, array $arguments, string $bytes, int $output, int $seconds, int $memory): array
	{
		$file = tmpfile();
		if ($file === false || fwrite($file, $bytes) !== strlen($bytes) || !rewind($file)) return ['status' => 'failed', 'output' => '', 'error' => ''];
		try { return self::execute(array_merge([$reader], $arguments, ['/proc/self/fd/3', '-']), $file, $output, $seconds, $memory); }
		finally { fclose($file); }
	}

	/**
	 * run() on a file the caller opened read-only and checked (its bytes, not its path, are the document), rewound before
	 * the run and left open; for reading one large document in many runs without copying it each time.
	 * @param resource $file
	 * @return array{status: string, output: string, error: string} status ok, failed or limit
	 */
	public static function runHandle(string $reader, array $arguments, $file, int $output, int $seconds, int $memory): array
	{
		if (!is_resource($file) || !rewind($file)) return ['status' => 'failed', 'output' => '', 'error' => ''];
		return self::execute(array_merge([$reader], $arguments, ['/proc/self/fd/3', '-']), $file, $output, $seconds, $memory);
	}

	/**
	 * The number of pages the open file names, by `pdfinfo` next to the reader, within the same limits as a run; null
	 * without pdfinfo or when it gives none or more than one. A count only for showing progress: the file may name a wrong
	 * one, so it never decides where reading ends or whether a document is complete.
	 * @param resource $file
	 */
	public static function pages(string $reader, $file, int $seconds, int $memory): ?int
	{
		$info = dirname($reader) . '/pdfinfo';
		if (!str_starts_with($reader, '/') || !is_file($info) || !is_executable($info) || !is_resource($file) || !rewind($file)) return null;
		$run = self::execute([$info, '/proc/self/fd/3'], $file, 65536, $seconds, $memory);
		// Exactly one line: a title or other text of the file may contain a line of its own that looks like one.
		return $run['status'] === 'ok' && preg_match_all('/^Pages:\s+(\d{1,9})\s*$/m', $run['output'], $match) === 1 ? (int)$match[1][0] : null;
	}

	// The command on the open file as descriptor 3, with the limits of the caller.
	private static function execute(array $command, $file, int $output, int $seconds, int $memory): array
	{
		if (self::limited()) $command = array_merge([self::LIMITER, '--as=' . $memory, '--cpu=' . ($seconds + 5), '--fsize=0', '--'], $command);
		$process = proc_open($command, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w'], 3 => $file], $pipes, sys_get_temp_dir(), ['LANG' => 'C.UTF-8', 'PATH' => '/usr/bin:/bin'], ['bypass_shell' => true]);
		if (!is_resource($process)) return ['status' => 'failed', 'output' => '', 'error' => ''];
		fclose($pipes[0]);
		stream_set_blocking($pipes[1], false);
		stream_set_blocking($pipes[2], false);
		$text = $error = '';
		$status = 'ok';
		$exit = -1;
		$deadline = microtime(true) + $seconds;
		try {
			do {
				$text .= stream_get_contents($pipes[1], max(1, $output + 1 - strlen($text)));
				$error .= stream_get_contents($pipes[2], max(1, 8193 - strlen($error)));
				$state = proc_get_status($process);
				if (strlen($text) > $output) { $status = 'limit'; break; }
				if (!$state['running']) { $exit = $state['exitcode']; break; }
				if (microtime(true) >= $deadline) { $status = 'limit'; break; }
				usleep(10000);
			} while (true);
			if ($status !== 'ok') proc_terminate($process, 9);
			else {
				$text .= stream_get_contents($pipes[1], max(1, $output + 1 - strlen($text)));
				$error .= stream_get_contents($pipes[2], max(1, 8193 - strlen($error)));
			}
		} finally {
			fclose($pipes[1]);
			fclose($pipes[2]);
			$closed = proc_close($process);
		}
		if ($status === 'ok' && strlen($text) > $output) $status = 'limit';
		if ($status === 'ok' && ($exit < 0 ? $closed : $exit) !== 0) $status = 'failed';
		return ['status' => $status, 'output' => $text, 'error' => substr($error, 0, 8192)];
	}
}
