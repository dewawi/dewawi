<?php

/**
 * The background reader of the source path (Items_Service_Source): one worker per installation
 * (application/cli/source-worker.php holds the named lock) reads the files of open cases one at a time, in parts of
 * Items_Service_Source::BLOCK pages, and writes each part once.
 *
 * - A file is claimed by one atomic update with a token; a claim without a heartbeat for CLAIM seconds may be taken over.
 *   Every part is written only while the token is still the file's, in one short transaction; no transaction or row lock
 *   is held while the reader runs.
 * - A file yields after SLICE seconds or SLICE_BLOCKS parts and goes to the end of the queue, so many large documents of
 *   one tenant never hold up the others. The limits of a file (Items_Service_Source) count over every slice and restart:
 *   at the start of a slice they are summed from the stored parts.
 * - Before reading, the rules of the case are checked again (the creator reads the version, it is not withdrawn, the
 *   manufacturer is the tenant's) and the stored file is opened against its size and SHA-256.
 * - A file is done only when the reader confirmed its end: a part with fewer pages than asked for, or a part after the
 *   last page; the page count of the file (pdfinfo) is progress only. A part after the end at page 1 is a defect.
 */
final class Items_Service_SourceWorker
{
	public const SLICE = 120;
	public const SLICE_BLOCKS = 20;
	public const CLAIM = 600;

	private ?string $reader = null;

	public function __construct(private Zend_Db_Adapter_Abstract $db) {}

	/**
	 * Reads until no file is waiting or $seconds have passed (a slice already begun is finished); with $once one slice.
	 * Returns counters only: files, parts, done, partial, failed, yielded, taken over and lost claims.
	 */
	public function run(int $seconds, bool $once = false): array
	{
		$count = ['status' => 'ok', 'files' => 0, 'blocks' => 0, 'done' => 0, 'partial' => 0, 'failed' => 0, 'yielded' => 0, 'takeover' => [], 'lost' => 0];
		$this->reader = DEEC_Pdf_Reader::reader();
		if ($this->reader === null) return ['status' => 'unavailable'] + $count;
		$started = microtime(true);
		while (microtime(true) - $started < $seconds && ($file = $this->claim($count))) {
			$count['files']++;
			try {
				$outcome = $this->slice($file, $count);
			} catch (Throwable $error) {
				// One file that cannot be read ends as failed, without the message, so it is not tried again and again and
				// the other files of its tenant are read; only when even that fails (the database is gone) the run ends.
				try {
					$outcome = $this->finish($file, 'failed', 'failed', $count);
				} catch (Throwable $again) {
					throw $error;
				}
			}
			$count[$outcome]++;
			if ($once) break;
		}
		return $count;
	}

	// The next waiting file of an open case, claimed: of the tenants without a file being read, the one waiting longest.
	private function claim(array &$count): ?array
	{
		for ($tries = 0; $tries < 5; $tries++) {
			$file = $this->db->fetchRow('SELECT f.clientid, f.id, f.claimtoken FROM sourcejobfile f JOIN sourcejob j ON j.clientid = f.clientid AND j.id = f.jobid AND j.closed IS NULL'
				. " WHERE f.state IN ('pending', 'running') AND (f.claimtoken IS NULL OR f.heartbeat < NOW() - INTERVAL " . self::CLAIM . ' SECOND)'
				. " AND f.clientid NOT IN (SELECT clientid FROM sourcejobfile WHERE state = 'running' AND heartbeat >= NOW() - INTERVAL " . self::CLAIM . ' SECOND)'
				. ' ORDER BY f.modified, f.id LIMIT 1');
			if (!$file) return null;
			$token = bin2hex(random_bytes(16));
			$claimed = $this->db->query("UPDATE sourcejobfile SET state = 'running', claimtoken = ?, heartbeat = NOW() WHERE clientid = ? AND id = ? AND state IN ('pending', 'running')"
				. ' AND (claimtoken IS NULL OR heartbeat < NOW() - INTERVAL ' . self::CLAIM . ' SECOND)', [$token, $file['clientid'], $file['id']])->rowCount();
			if ($claimed !== 1) continue;
			// A claim taken over from a stopped run: its ids only.
			if ($file['claimtoken'] !== null) $count['takeover'][] = ['clientid' => (int)$file['clientid'], 'file' => (int)$file['id']];
			return $this->db->fetchRow('SELECT f.clientid, f.id, f.jobid, f.sourceclientid, f.versionid, f.sha256, f.pages, f.createdby, j.manufacturerid FROM sourcejobfile f'
				. ' JOIN sourcejob j ON j.clientid = f.clientid AND j.id = f.jobid WHERE f.clientid = ? AND f.id = ? AND f.claimtoken = ?', [$file['clientid'], $file['id'], $token]) + ['token' => $token];
		}
		return null;
	}

	// One slice of a file; returns done, partial, failed or yielded (also when the claim was lost).
	private function slice(array $file, array &$count): string
	{
		$client = (int)$file['clientid'];
		// The rules of the case, again: the creator still reads the version of their own library, it is not withdrawn,
		// and the manufacturer of the case is the tenant's.
		$version = Items_Service_Source::version(new Application_Service_Documents($this->db, (int)$file['sourceclientid'], (int)$file['createdby']), (int)$file['versionid']);
		if (!is_array($version)) return $this->finish($file, 'failed', $version, $count);
		if (!hash_equals($file['sha256'], $version['sha256'])) return $this->finish($file, 'failed', 'sha256', $count);
		if (!Items_Service_Source::manufacturer($this->db, $client, $file['manufacturerid'] === null ? null : (int)$file['manufacturerid'])) return $this->finish($file, 'failed', 'rights', $count);
		if ((int)$version['size'] > Items_Service_Source::limit()) return $this->finish($file, 'failed', 'size', $count);
		try {
			$handle = Application_Service_DocumentStorage::open((int)$file['sourceclientid'], $file['sha256'], (int)$version['size']);
		} catch (RuntimeException $error) {
			return $this->finish($file, 'failed', 'storage', $count);
		}
		try {
			return $this->read($file, $handle, $count);
		} finally {
			fclose($handle);
		}
	}

	private function read(array $file, $handle, array &$count): string
	{
		$client = (int)$file['clientid'];
		// The page count for showing progress, once.
		if ($file['pages'] === null && ($pages = DEEC_Pdf_Reader::pages($this->reader, $handle, 10, 536870912)) !== null) {
			$this->db->query('UPDATE sourcejobfile SET pages = ? WHERE clientid = ? AND id = ? AND claimtoken = ?', [$pages, $client, $file['id'], $file['token']]);
		}
		// What the stored parts already used of the limits of the file.
		$stored = Items_Service_Source::blocks($this->db, $client, (int)$file['jobid'], (int)$file['id'], false);
		$used = ['seconds' => 0.0, 'words' => 0, 'cells' => 0, 'length' => 0];
		$next = 1;
		foreach ($stored as $index => $block) {
			$pages = (int)$block['lastpage'] - (int)$block['firstpage'] + 1;
			if ((int)$block['firstpage'] !== $next || $pages < 1 || $pages > Items_Service_Source::BLOCK || $block['state'] !== 'ok') return $this->end($file, $count);
			// A part with fewer pages than asked for was the last one.
			if ($pages < Items_Service_Source::BLOCK) return $this->end($file, $count);
			foreach (['seconds', 'words', 'cells', 'length'] as $key) $used[$key] += $key === 'seconds' ? (float)$block[$key] : (int)$block[$key];
			$next = (int)$block['lastpage'] + 1;
		}
		$started = microtime(true);
		for ($blocks = 0; ; $blocks++) {
			if ($blocks >= self::SLICE_BLOCKS || microtime(true) - $started >= self::SLICE) return $this->yield($file, $count);
			if ($used['seconds'] >= Items_Service_Source::SECONDS) return $this->finish($file, 'partial', 'limit', $count);
			if ($next > Items_Service_Source::PAGES) {
				// Exactly at the limit: one more page tells whether the document goes on.
				$after = DEEC_Pdf_Tables::block($this->reader, $handle, $next, $next);
				return $after['state'] === 'end' ? $this->end($file, $count) : $this->finish($file, 'partial', 'pages', $count);
			}
			$last = $next + Items_Service_Source::BLOCK - 1;
			$time = microtime(true);
			$block = DEEC_Pdf_Tables::block($this->reader, $handle, $next, $last);
			$seconds = round(microtime(true) - $time, 3);
			if ($block['state'] === 'end') return $next === 1 ? $this->finish($file, 'failed', 'defect', $count) : $this->end($file, $count);
			if ($block['state'] !== 'ok') {
				if (($stored = $this->store($file, $next, $next + Items_Service_Source::BLOCK - 1, $block['state'], null)) !== 'written') return $this->stopped($file, $stored, $count);
				return $this->finish($file, $next === 1 ? 'failed' : 'partial', $block['state'], $count);
			}
			$json = json_encode(['pages' => $block['pages'], 'tables' => $block['tables'], 'words' => $block['words'], 'cells' => $block['cells'], 'seconds' => $seconds],
				JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
			if (strlen($json) > Items_Service_Source::BLOCK_RESULT || $used['length'] + strlen($json) > Items_Service_Source::FILE_RESULT
				|| $used['words'] + $block['words'] > Items_Service_Source::WORDS || $used['cells'] + $block['cells'] > Items_Service_Source::CELLS) {
				if (($stored = $this->store($file, $next, $last, 'limit', null)) !== 'written') return $this->stopped($file, $stored, $count);
				return $this->finish($file, 'partial', 'limit', $count);
			}
			if (($stored = $this->store($file, $next, $next + $block['count'] - 1, 'ok', $json)) !== 'written') return $this->stopped($file, $stored, $count);
			$count['blocks']++;
			$used = ['seconds' => $used['seconds'] + $seconds, 'words' => $used['words'] + $block['words'], 'cells' => $used['cells'] + $block['cells'], 'length' => $used['length'] + strlen($json)];
			if ($block['count'] < Items_Service_Source::BLOCK) return $this->end($file, $count);
			$next += Items_Service_Source::BLOCK;
		}
	}

	/**
	 * Writes a part once while the claim is still ours and the case open: the heartbeat of the file and the part in one
	 * short transaction. A part already there counts as written only when it is the same part (pages, state, checksum).
	 * Returns written, lost (the claim is another's), conflict (a different part is stored for these pages), closed (the
	 * case was closed) or busy (a lock wait or deadlock of the database, no fault of the file: it waits again).
	 */
	private function store(array $file, int $first, int $last, string $state, ?string $json): string
	{
		$sha256 = $json === null ? null : hash('sha256', $json);
		$this->db->beginTransaction();
		try {
			// The claim is checked under the row lock (an update within the same second changes no row and counts none).
			$open = $this->db->fetchOne('SELECT j.closed IS NULL FROM sourcejobfile f JOIN sourcejob j ON j.clientid = f.clientid AND j.id = f.jobid WHERE f.clientid = ? AND f.id = ? AND f.claimtoken = ? FOR UPDATE',
				[$file['clientid'], $file['id'], $file['token']]);
			if ($open === false || (int)$open !== 1) { $this->db->rollBack(); return $open === false ? 'lost' : 'closed'; }
			$this->db->query('UPDATE sourcejobfile SET heartbeat = NOW() WHERE clientid = ? AND id = ? AND claimtoken = ?', [$file['clientid'], $file['id'], $file['token']]);
			try {
				$this->db->query('INSERT INTO sourcejobblock (clientid, jobid, fileid, firstpage, lastpage, state, result_json, result_sha256, created) VALUES (?, ?, ?, ?, ?, ?, ?, ?, NOW())',
					[$file['clientid'], $file['jobid'], $file['id'], $first, $last, $state, $json, $sha256]);
			} catch (Zend_Db_Statement_Exception $error) {
				// Only the same part written before (duplicate key) is no error.
				if (!$error->getPrevious() instanceof PDOException || (int)($error->getPrevious()->errorInfo[1] ?? 0) !== 1062) throw $error;
				$stored = $this->db->fetchRow('SELECT lastpage, state, result_sha256 FROM sourcejobblock WHERE clientid = ? AND jobid = ? AND fileid = ? AND firstpage = ?', [$file['clientid'], $file['jobid'], $file['id'], $first]);
				if (!$stored || (int)$stored['lastpage'] !== $last || $stored['state'] !== $state || $stored['result_sha256'] !== $sha256) { $this->db->rollBack(); return 'conflict'; }
			}
			$this->db->commit();
			return 'written';
		} catch (Throwable $error) {
			$this->db->rollBack();
			for ($cause = $error; $cause && !($cause instanceof PDOException && in_array((int)($cause->errorInfo[1] ?? 0), [1205, 1213], true)); $cause = $cause->getPrevious());
			if ($cause) return 'busy';
			throw $error;
		}
	}

	// The reader reached the end: done when every part is ok and every page has text, partial with scan otherwise.
	private function end(array $file, array &$count): string
	{
		$blocks = Items_Service_Source::blocks($this->db, (int)$file['clientid'], (int)$file['jobid'], (int)$file['id'], true);
		if (!Items_Service_Source::complete('done', $blocks)) return $this->finish($file, 'failed', 'defect', $count);
		foreach ($blocks as $block) foreach ($block['result']['pages'] as $page) if (($page['state'] ?? '') === 'ocr') return $this->finish($file, 'partial', 'scan', $count);
		return $this->finish($file, 'done', null, $count);
	}

	private function finish(array $file, string $state, ?string $error, array &$count): string
	{
		if ($error !== null && !in_array($error, Items_Service_Source::ERRORS, true)) $error = 'failed';
		$set = $this->db->query('UPDATE sourcejobfile SET state = ?, error = ?, claimtoken = NULL, heartbeat = NULL, modified = NOW() WHERE clientid = ? AND id = ? AND claimtoken = ?',
			[$state, $error, $file['clientid'], $file['id'], $file['token']])->rowCount();
		return $set === 1 ? $state : $this->lost($count);
	}

	// The slice is over: the file waits again, behind the others.
	private function yield(array $file, array &$count): string
	{
		$set = $this->db->query("UPDATE sourcejobfile SET state = 'pending', claimtoken = NULL, heartbeat = NULL, modified = NOW() WHERE clientid = ? AND id = ? AND claimtoken = ?",
			[$file['clientid'], $file['id'], $file['token']])->rowCount();
		return $set === 1 ? 'yielded' : $this->lost($count);
	}

	// A part not written: the case was closed or the database busy (the file waits again), another part is stored for its
	// pages (a defect of the file, which never counts as read) or the claim is lost.
	private function stopped(array $file, string $stored, array &$count): string
	{
		return match ($stored) { 'closed', 'busy' => $this->yield($file, $count), 'conflict' => $this->finish($file, 'failed', 'defect', $count), default => $this->lost($count) };
	}

	private function lost(array &$count): string
	{
		$count['lost']++;
		return 'yielded';
	}
}
