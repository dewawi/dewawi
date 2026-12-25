<?php

/**
 * The public media of a tenant's websites: every file under media/<tenant>/ is public on the tenant's sites as soon as it
 * lies there, as Contacts_Model_DbTable_Emailattachment::publishedPath() decides for the delivery (SiteImage, stored-file
 * route). This class finds and checks such files for the editors of the websites (administrators of the tenant), keeps
 * the references of fields in one form and adds files only by an explicit step: an upload into the website folder or the
 * publication of a document (Application_Service_Documents) by its managers, a copy of the version that stays in the
 * private library. Nothing private becomes public by being chosen, and nothing is published by folder.
 *
 * A reference is the path below media/ without the tenant folder ("/media/website/hero.jpg") or, for a field bound to a
 * folder ($base, such as header for the logo of a shop), the path below that folder ("logo.png"), as stored before.
 */
final class Application_Service_PublicMedia
{
	public const FOLDER = 'website';
	public const KINDS = ['image', 'file'];
	public const PAGE = 40;
	// Files looked at for one listing at most; larger stocks are narrowed by search and folder.
	public const SCAN = 20000;
	public const IMAGES = ['jpg', 'jpeg', 'png', 'gif', 'webp', 'svg'];
	// The widths of the image variants SiteImage looks for (<folder>/<width>/<name>): copies, not media of their own.
	private const VARIANTS = ['300', '500', '800', '1000'];

	public function __construct(private int $owner, private int $userId) {}

	/** The media of the tenant selected in the administration, for an administrator; null for anybody else. */
	public static function admin(): ?self
	{
		$user = Zend_Registry::isRegistered('User') ? Zend_Registry::get('User') : [];
		$client = Zend_Registry::isRegistered('Client') ? Zend_Registry::get('Client') : [];
		if (!Zend_Auth::getInstance()->hasIdentity() || empty($user['admin']) || empty($user['id']) || (int)($client['id'] ?? 0) < 1) return null;
		return new self((int)$client['id'], (int)$user['id']);
	}

	public function owner(): int { return $this->owner; }

	/**
	 * The library the user may publish from: only a manager of the documents of the same tenant, as the media.
	 */
	public function library(): ?Application_Service_Documents
	{
		$documents = Application_Service_Documents::home();
		return $documents && $documents->manager() && $documents->clientId() === $this->owner ? $documents : null;
	}

	/**
	 * The reference of a field value in its stored form: '' for an empty value, else the public file it names, which
	 * must be one of this tenant (with or without its tenant folder, the address of the installation in front) and fit
	 * $kind (image: a picture).
	 * @throws DomainException MEDIA_UNAVAILABLE
	 */
	public function reference(string $value, string $kind, string $base = ''): string
	{
		$value = trim($value);
		if ($value === '') return '';
		$item = $this->item($value, $kind, $base);
		if (!$item) throw new DomainException('MEDIA_UNAVAILABLE');
		return $item['ref'];
	}

	/** reference() for a field of several files, one per line. */
	public function referenceList(string $value, string $kind, string $base = ''): string
	{
		$refs = array_values(array_unique(array_map(fn(string $line) => $this->reference($line, $kind, $base), preg_split('/\R/', trim($value)) ?: [])));
		return implode("\n", array_filter($refs, 'strlen'));
	}

	/**
	 * What the editor shows of field values: per value its file (name, folder, whether a picture, the preview), or
	 * available false when it is no public file of the tenant (missing, withdrawn, another tenant, wrong kind).
	 */
	public function describe(array $values, string $kind, string $base = ''): array
	{
		$described = [];
		foreach (array_slice($values, 0, 100) as $value) {
			$value = trim((string)$value);
			if ($value !== '') $described[] = $this->item($value, $kind, $base) ?? ['value' => $value, 'available' => false];
		}
		return $described;
	}

	/**
	 * Public files of the tenant newest first, PAGE per page: of $kind, in a top folder ($folder; '' all) or below $base,
	 * whose path contains every word of $query; $documents: no pictures. truncated: more than SCAN files were looked at.
	 * @return array{items: array, total: int, page: int, pages: int, folders: string[], truncated: bool}
	 */
	public function find(string $query, string $kind, string $folder = '', int $page = 1, string $base = '', bool $documents = false): array
	{
		$root = $this->root($base);
		$words = array_slice(array_filter(explode(' ', mb_strtolower(trim(preg_replace('/\s+/u', ' ', $query) ?? ''), 'UTF-8')), 'strlen'), 0, 5);
		$found = [];
		$folders = [];
		$scanned = 0;
		$truncated = false;
		if ($root !== null) {
			$files = new RecursiveIteratorIterator(new RecursiveCallbackFilterIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
				static fn(SplFileInfo $entry) => !str_starts_with($entry->getFilename(), '.') && !$entry->isLink() && !($entry->isDir() && in_array($entry->getFilename(), self::VARIANTS, true))));
			foreach ($files as $file) {
				if (++$scanned > self::SCAN) { $truncated = true; break; }
				if (!$file->isFile() || !DEEC_Directory::validUploadName($file->getFilename())) continue;
				$path = substr($file->getPathname(), strlen($root) + 1);
				$top = str_contains($path, '/') ? strstr($path, '/', true) : '';
				if ($base === '' && $top !== '') $folders[$top] = true;
				$picture = in_array(strtolower($file->getExtension()), self::IMAGES, true);
				if (($kind === 'image' && !$picture) || ($documents && $picture)) continue;
				if ($folder !== '' && $top !== $folder) continue;
				$lower = mb_strtolower($path, 'UTF-8');
				if (array_filter($words, static fn(string $word) => !str_contains($lower, $word))) continue;
				$found[] = [$file->getMTime(), $path];
			}
		}
		usort($found, static fn(array $a, array $b) => [$b[0], $a[1]] <=> [$a[0], $b[1]]);
		$pages = max(1, (int)ceil(count($found) / self::PAGE));
		$page = min(max(1, $page), $pages);
		$items = [];
		foreach (array_slice($found, ($page - 1) * self::PAGE, self::PAGE) as [$time, $path]) {
			$item = $this->item('media/' . ($base === '' ? '' : $base . '/') . $path, $kind, '');
			if ($item) $items[] = $base === '' ? $item : ['ref' => $path] + $item;
		}
		$folders = array_keys($folders);
		sort($folders);
		return ['items' => $items, 'total' => count($found), 'page' => $page, 'pages' => $pages, 'folders' => $folders, 'truncated' => $truncated];
	}

	/**
	 * Stores an uploaded file in the website folder (or $base): the same content there already is used again, a new one
	 * gets a free name of its own, so a public address never changes its content.
	 * @return array{result: string, item: array} result added or present
	 * @throws DomainException MEDIA_TYPE (not a file of $kind or not allowed), MEDIA_STORAGE
	 */
	public function upload(string $name, string $tmp, string $kind, string $base = ''): array
	{
		$name = self::fileName($name);
		if (!DEEC_Directory::validStoredUpload($name, $tmp) || !$this->fits($tmp, $kind)) throw new DomainException('MEDIA_TYPE');
		return $this->store($name, $tmp, $kind, $base === '' ? self::FOLDER : $base);
	}

	/**
	 * Publishes the version a document shows (Application_Service_Documents::summary(): the current one) as a copy in the
	 * website folder, for a manager of the documents who confirmed it: its bytes are checked against the library.
	 * @return array{result: string, item: array}
	 * @throws DomainException MEDIA_DOCUMENTS (no manager of this tenant's documents), MEDIA_UNAVAILABLE, MEDIA_TYPE
	 */
	public function publish(int $document, string $kind): array
	{
		return $this->release($document, null, $kind, function (string $name, string $tmp, array $version, Application_Service_Documents $library) use ($document, $kind): array {
			$result = $this->store($name, $tmp, $kind, self::FOLDER);
			$library->log('published', gmdate('Y-m-d H:i:s'), (int)$version['id'], $document);
			return $result;
		});
	}

	/**
	 * The checks every publication of a document shares (the website folder above, the downloads of an item in
	 * Application_Service_DocumentList): a manager of this tenant's documents, a version of the document that is not
	 * withdrawn (null: the one it shows), its bytes checked against the library, a name from the title with the file's
	 * extension and a type fit for $kind. $publish gets the name, a temporary file with the bytes (removed afterwards),
	 * the version with its rights and the library, and its result is returned.
	 * @throws DomainException MEDIA_DOCUMENTS, MEDIA_UNAVAILABLE, MEDIA_STORAGE, MEDIA_TYPE
	 */
	public function release(int $document, ?int $versionId, string $kind, callable $publish)
	{
		$library = $this->library();
		if (!$library) throw new DomainException('MEDIA_DOCUMENTS');
		$entry = $library->entry($document);
		$version = $versionId === null ? $entry['version'] ?? null : (current(array_filter($entry['all'] ?? [], static fn(array $row) => (int)$row['id'] === $versionId)) ?: null);
		if (!$version || $version['withdrawn'] !== null) throw new DomainException('MEDIA_UNAVAILABLE');
		try {
			$file = $library->file((int)$version['id']);
		} catch (RuntimeException $exception) {
			throw new DomainException('MEDIA_UNAVAILABLE', 0, $exception);
		}
		$extension = strtolower(pathinfo($file['filename'], PATHINFO_EXTENSION));
		$name = self::fileName($entry['title'] . ($extension !== '' && !str_ends_with(mb_strtolower($entry['title'], 'UTF-8'), '.' . $extension) ? '.' . $extension : ''));
		$tmp = tempnam(sys_get_temp_dir(), 'dewawi-media-');
		try {
			if ($tmp === false || file_put_contents($tmp, $file['content']) !== strlen($file['content'])) throw new DomainException('MEDIA_STORAGE');
			if (!DEEC_Directory::validStoredUpload($name, $tmp) || !$this->fits($tmp, $kind)) throw new DomainException('MEDIA_TYPE');
			return $publish($name, $tmp, $version, $library);
		} finally {
			if ($tmp !== false && is_file($tmp)) unlink($tmp);
		}
	}

	// The texts of the websites that may name a public file: page blocks, pages, footers; shop logos lie in header/.
	// Stored texts that can name a public file, also unpublished page drafts (pagedraft has no deleted flag: discarding removes it).
	private const TEXTS = ['pageblock' => ['data'], 'page' => ['image', 'header', 'footer', 'content'], 'footer' => ['text'], 'pagedraftblock' => ['data'], 'pagedraft' => ['data']];

	/**
	 * Where a public file is used on the tenant's websites: page blocks, pages, footers and drafts of pages and blocks
	 * naming its address (also in their texts) and shops showing it as logo.
	 * @return array<int, array{kind: string, id: int, title: string}>
	 */
	public function uses(string $ref): array
	{
		$item = $this->item($ref, 'file', '');
		if (!$item) return [];
		$db = Zend_Db_Table::getDefaultAdapter();
		$path = substr($item['ref'], strlen('/media/'));
		$like = '%' . addcslashes(basename($path), '%_\\') . '%';
		$uses = [];
		foreach (self::TEXTS as $table => $columns) {
			$title = $table === 'page' ? 'title' : ($table === 'footer' ? "''" : '(SELECT p.title FROM page p WHERE p.id = t.pageid AND p.clientid = t.clientid)');
			$rows = $db->fetchAll('SELECT t.id, ' . $title . ' AS title, ' . implode(', ', array_map(fn($column) => 't.`' . $column . '`', $columns)) . ' FROM `' . $table . '` t WHERE t.clientid = ?' . ($table === 'pagedraft' ? '' : ' AND t.deleted = 0') . ' AND ('
				. implode(' OR ', array_map(fn($column) => 't.`' . $column . '` LIKE ?', $columns)) . ')', array_merge([$this->owner], array_fill(0, count($columns), $like)));
			foreach ($rows as $row) {
				foreach ($columns as $column) {
					if ($this->names((string)$row[$column], $item['ref'])) { $uses[] = ['kind' => $table, 'id' => (int)$row['id'], 'title' => (string)$row['title']]; break; }
				}
			}
		}
		if (str_starts_with($path, 'header/')) {
			foreach ($db->fetchAll('SELECT id, title FROM shop WHERE clientid = ? AND deleted = 0 AND logo = ?', [$this->owner, substr($path, strlen('header/'))]) as $row) $uses[] = ['kind' => 'shop', 'id' => (int)$row['id'], 'title' => (string)$row['title']];
		}
		return $uses;
	}

	// Whether a stored text names the public file $ref: the whole value or an address in it, also a full link, in a value
	// of JSON (block data, drafted page fields, HTML with escaped quotes) or below another address of a site.
	private function names(string $text, string $ref): bool
	{
		$json = json_decode($text, true);
		if (is_array($json)) {
			$found = false;
			array_walk_recursive($json, function ($value) use (&$found, $ref) { $found = $found || (is_string($value) && $this->names($value, $ref)); });
			return $found;
		}
		$text = html_entity_decode(str_replace('\\/', '/', $text), ENT_QUOTES | ENT_HTML5, 'UTF-8');
		preg_match_all('~(?<=^|/|[\s"\'=(])media/[^\s"\'<>()?#]+~i', $text, $matches);
		foreach (array_merge([trim($text)], $matches[0]) as $candidate) {
			if (($this->item($candidate, 'file', '')['ref'] ?? null) === $ref) return true;
		}
		return false;
	}

	/**
	 * Takes a file of the website folder off the websites. Refused while a page or shop uses it; a copy of a document
	 * is noted at the document (the original stays in the library).
	 * @throws DomainException MEDIA_UNAVAILABLE, MEDIA_FOLDER_FIXED (not in the website folder), MEDIA_IN_USE, MEDIA_STORAGE
	 */
	public function withdraw(string $ref): void
	{
		$item = $this->item($ref, 'file', '');
		if (!$item) throw new DomainException('MEDIA_UNAVAILABLE');
		if ($item['folder'] !== self::FOLDER) throw new DomainException('MEDIA_FOLDER_FIXED');
		if ($this->uses($item['ref'])) throw new DomainException('MEDIA_IN_USE');
		$path = DEEC_Directory::storedPath($item['stored']);
		$sha = hash_file('sha256', $path);
		$staged = dirname($path) . '/.withdrawn-' . bin2hex(random_bytes(16));
		if (!@rename($path, $staged)) throw new DomainException('MEDIA_STORAGE');
		if (!@unlink($staged)) error_log('Withdrawn media cleanup failed');
		$library = $this->library();
		if ($library) {
			$now = gmdate('Y-m-d H:i:s');
			foreach ($library->db()->fetchAll('SELECT id, knowledgeid FROM libraryversion WHERE clientid = ? AND sha256 = ?', [$this->owner, $sha]) as $version) $library->log('unpublished', $now, (int)$version['id'], (int)$version['knowledgeid']);
		}
	}

	/** The stored path of a preview of a public picture: its smallest variant when there is one. */
	public function preview(string $ref, string $base = ''): string
	{
		$item = $this->item($ref, 'image', $base);
		if (!$item) throw new DomainException('MEDIA_UNAVAILABLE');
		$variant = $this->item(dirname($item['stored']) . '/' . self::VARIANTS[0] . '/' . basename($item['stored']), 'image', '');
		return DEEC_Directory::storedPath(($variant ?? $item)['stored']);
	}

	/** The public address of a reference on a site of the installation at $baseUrl. */
	public static function url(string $baseUrl, string $ref, string $base = ''): string
	{
		$path = $base === '' ? ltrim($ref, '/') : 'media/' . $base . '/' . $ref;
		return rtrim($baseUrl, '/') . '/' . implode('/', array_map('rawurlencode', explode('/', $path)));
	}

	// A public file of the tenant named by $value, or null: path, stored path, folder, name, kind and size.
	private function item(string $value, string $kind, string $base): ?array
	{
		if (!in_array($kind, self::KINDS, true) || ($base !== '' && !self::segment($base))) return null;
		$value = trim($value);
		if ($value === '' || str_contains($value, "\0") || preg_match('~^(?:[a-z][a-z0-9+.-]*:)?//~i', $value)) return null;
		if ($base !== '') {
			if (str_contains($value, '/') || str_contains($value, '\\')) return null;
			$value = 'media/' . $base . '/' . $value;
		}
		$path = parse_url($value, PHP_URL_PATH);
		if (!is_string($path) || $path !== $value) return null;
		$baseUrl = rtrim((string)Zend_Controller_Front::getInstance()->getBaseUrl(), '/');
		if ($baseUrl !== '' && str_starts_with($path, $baseUrl . '/')) $path = substr($path, strlen($baseUrl));
		$relative = rawurldecode(ltrim($path, '/'));
		$shard = 'media/' . (new DEEC_Directory())->getShortUrl($this->owner) . '/';
		if (str_starts_with($relative, $shard)) $relative = 'media/' . substr($relative, strlen($shard));
		elseif (preg_match('~^media/[0-9]+/[0-9]+/[0-9]+/~', $relative)) return null;
		if (!str_starts_with($relative, 'media/')) return null;
		try {
			$stored = Contacts_Model_DbTable_Emailattachment::publishedPath($this->owner, $relative);
			if ($stored === null) return null;
			$file = DEEC_Directory::storedPath($stored);
		} catch (RuntimeException | InvalidArgumentException $exception) {
			return null;
		}
		if (!$this->fits($file, $kind)) return null;
		$sub = substr($relative, strlen('media/'));
		$image = str_starts_with((string)(new finfo(FILEINFO_MIME_TYPE))->file($file), 'image/');
		$ref = $base === '' ? '/media/' . $sub : substr($sub, strlen($base) + 1);
		return ['ref' => $ref, 'available' => true, 'stored' => $stored, 'folder' => str_contains($sub, '/') ? strstr($sub, '/', true) : '', 'name' => basename($sub),
			'title' => self::title(basename($sub)), 'image' => $image, 'size' => filesize($file), 'modified' => filemtime($file)];
	}

	private function fits(string $path, string $kind): bool
	{
		return $kind === 'file' || str_starts_with((string)(new finfo(FILEINFO_MIME_TYPE))->file($path), 'image/');
	}

	// The tenant's media folder (or its folder $base); null while it does not exist.
	private function root(string $base): ?string
	{
		if ($base !== '' && !self::segment($base)) return null;
		$root = realpath(BASE_PATH) . '/media/' . (new DEEC_Directory())->getShortUrl($this->owner) . ($base === '' ? '' : '/' . $base);
		return is_dir($root) && realpath($root) === $root ? $root : null;
	}

	private function store(string $name, string $tmp, string $kind, string $folder): array
	{
		$directory = realpath(BASE_PATH) . '/media/' . (new DEEC_Directory())->getShortUrl($this->owner) . '/' . $folder;
		DEEC_Emailattachment::checkPath($directory);
		if (!is_dir($directory) && !@mkdir($directory, 0775, true) && !is_dir($directory)) throw new DomainException('MEDIA_STORAGE');
		if (realpath($directory) !== $directory) throw new DomainException('MEDIA_STORAGE');
		$sha = hash_file('sha256', $tmp);
		$size = filesize($tmp);
		foreach (new DirectoryIterator($directory) as $file) {
			if ($file->isFile() && !$file->isLink() && !str_starts_with($file->getFilename(), '.') && $file->getSize() === $size && hash_file('sha256', $file->getPathname()) === $sha) {
				$item = $this->item('media/' . $folder . '/' . $file->getFilename(), $kind, '');
				if ($item) return ['result' => 'present', 'item' => $item];
			}
		}
		$staged = $directory . '/.upload-' . bin2hex(random_bytes(16));
		if (!@copy($tmp, $staged)) throw new DomainException('MEDIA_STORAGE');
		@chmod($staged, 0664);
		try {
			$extension = pathinfo($name, PATHINFO_EXTENSION);
			$stem = $extension === '' ? $name : substr($name, 0, -strlen($extension) - 1);
			// A free name is taken atomically: link() never replaces a file another upload put there first.
			for ($counter = 0; $counter < 1000; $counter++) {
				$candidate = $stem . ($counter ? '-' . $counter : '') . ($extension === '' ? '' : '.' . $extension);
				if (@link($staged, $directory . '/' . $candidate)) {
					$item = $this->item('media/' . $folder . '/' . $candidate, $kind, '');
					if (!$item) throw new DomainException('MEDIA_TYPE');
					return ['result' => 'added', 'item' => $item];
				}
			}
			throw new DomainException('MEDIA_STORAGE');
		} finally {
			@unlink($staged);
		}
	}

	// A safe file name of letters, digits, dot, hyphen and underscore, as the media uploads use (MediaController).
	private static function fileName(string $name): string
	{
		$name = str_replace(['ä', 'ö', 'ü', 'Ä', 'Ö', 'Ü', 'ß'], ['ae', 'oe', 'ue', 'Ae', 'Oe', 'Ue', 'ss'], basename(str_replace('\\', '/', $name)));
		$name = trim(preg_replace(['/[^A-Za-z0-9._-]+/', '/-+(?=\.)/'], ['-', ''], $name) ?? '', '-.');
		return $name !== '' ? mb_substr($name, 0, 120) : 'media';
	}

	// A readable title of a file name: without extension, separators as spaces.
	private static function title(string $name): string
	{
		$stem = pathinfo($name, PATHINFO_FILENAME);
		return trim(preg_replace('/[-_]+/', ' ', $stem) ?? '') ?: $name;
	}

	private static function segment(string $folder): bool
	{
		return (bool)preg_match('~^[a-z0-9_-]+$~i', $folder) && !in_array($folder, self::VARIANTS, true);
	}
}
