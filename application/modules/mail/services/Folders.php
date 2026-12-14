<?php

// Folder structure of an IMAP account: standard roles, the automatic retrieval choice and the display hierarchy.
// Folder names come from the server and are untrusted: they are stored exactly as listed (IMAP modified UTF-7), only
// decoded for display and always escaped by the views.
final class Mail_Service_Folders
{
	public const INBOX = 'INBOX';
	// Display and retrieval order of the standard folders.
	public const ROLES = ['inbox', 'drafts', 'sent', 'archive', 'junk', 'trash', 'all', 'flagged'];
	// Folders recorded per mailbox; a longer list counts as incomplete, so nothing is marked removed on it.
	public const MAX_FOLDERS = 1000;
	// Regular refresh of further folders: sent messages sooner, everything else less often than the INBOX.
	public const SENT_INTERVAL = 300;
	public const INTERVAL = 600;
	// Exact names (case-insensitive, decoded) that mark a standard folder when the server declares none of that role.
	private const NAMES = [
		'sent' => ['sent', 'sent items', 'sent messages', 'sent mail', 'gesendet', 'gesendete objekte', 'gesendete elemente', 'gesendete nachrichten'],
		'drafts' => ['drafts', 'draft', 'entwürfe', 'entwurf'],
		'archive' => ['archive', 'archives', 'archiv'],
		'junk' => ['junk', 'spam', 'junk e-mail', 'junk email', 'junk-e-mail', 'spamverdacht'],
		'trash' => ['trash', 'deleted items', 'deleted messages', 'papierkorb', 'gelöschte elemente', 'gelöschte objekte'],
	];

	/**
	 * Folder records from a LIST (and optionally LSUB) response. Names that cannot be stored or opened exactly (8-bit or
	 * longer than 255 bytes) are left out and never shortened. complete: the list contains the INBOX and was not cut.
	 * @param ?list<array{name: string}> $subscribed null when the server reported no subscriptions
	 * @return array{folders: array<string, array>, complete: bool, unsupported: int}
	 */
	public static function parse(array $list, ?array $subscribed): array
	{
		$folders = [];
		$unsupported = 0;
		$normalize = static fn(string $name) => strcasecmp($name, self::INBOX) === 0 ? self::INBOX : $name;
		$subscriptions = $subscribed === null ? null : array_flip(array_map(static fn($folder) => $normalize($folder['name']), $subscribed));
		// Without any subscription besides the INBOX the server does not use them: every folder counts as subscribed.
		if ($subscriptions !== null && !array_diff_key($subscriptions, [self::INBOX => true])) $subscriptions = null;
		foreach ($list as $item) {
			$name = $normalize($item['name']);
			if (!DEEC_Mail_Imap::folderName($name) || ($item['delimiter'] !== null && !preg_match('/^[\x20-\x7e]$/D', $item['delimiter']))) { $unsupported++; continue; }
			if (isset($folders[$name])) continue;
			$attributes = $item['attributes'];
			$role = $name === self::INBOX ? 'inbox' : null;
			foreach (['sent', 'drafts', 'archive', 'trash', 'junk', 'all', 'flagged'] as $candidate) if ($role === null && in_array('\\' . $candidate, $attributes, true)) $role = $candidate;
			$folders[$name] = ['name' => $name, 'pathdelimiter' => $item['delimiter'], 'role' => $role, 'specialuse' => $role !== null && $role !== 'inbox' ? 1 : 0,
				'selectable' => array_intersect($attributes, ['\\noselect', '\\nonexistent']) ? 0 : 1, 'subscribed' => $name === self::INBOX || $subscriptions === null || isset($subscriptions[$name]) ? 1 : 0];
		}
		$complete = isset($folders[self::INBOX]) && count($folders) <= self::MAX_FOLDERS;
		if (count($folders) > self::MAX_FOLDERS) {
			ksort($folders, SORT_STRING);
			$folders = [self::INBOX => $folders[self::INBOX] ?? null] + $folders;
			$folders = array_filter(array_slice($folders, 0, self::MAX_FOLDERS, true));
		}
		return ['folders' => self::fallback($folders), 'complete' => $complete, 'unsupported' => $unsupported];
	}

	// Name-based roles only for top-level folders and direct children of the INBOX, only for roles the server declares
	// for no folder, and only when exactly one folder has such a name; otherwise the folder stays a regular one.
	private static function fallback(array $folders): array
	{
		$declared = array_flip(array_filter(array_column($folders, 'role')));
		foreach (self::NAMES as $role => $names) {
			if (isset($declared[$role])) continue;
			$matches = array_keys(array_filter($folders, static function ($folder) use ($names) {
				$segments = self::segments($folder);
				if ($folder['role'] !== null || !$folder['selectable'] || count($segments) > 2 || (count($segments) === 2 && $segments[0] !== self::INBOX)) return false;
				$label = self::decode(end($segments));
				return in_array(mb_strtolower($label, 'UTF-8'), $names, true);
			}));
			if (count($matches) === 1) $folders[$matches[0]]['role'] = $role;
		}
		return $folders;
	}

	/** Raw path segments of a stored folder name. @return list<string> */
	public static function segments(array $folder): array
	{
		$delimiter = $folder['pathdelimiter'] ?? null;
		if ($folder['name'] === self::INBOX || $delimiter === null || $delimiter === '') return [$folder['name']];
		$segments = explode($delimiter, $folder['name']);
		return in_array('', $segments, true) ? [$folder['name']] : $segments;
	}

	/** Display text of a name or segment; a name that is not valid modified UTF-7 is shown as listed. */
	public static function decode(string $name): string { return DEEC_Mail_Imap::decode($name) ?? $name; }

	/**
	 * Display name: the translated role for the INBOX and folders the server declared as standard folders, otherwise the
	 * folder's own (decoded) name, so a folder recognized by its name only keeps the name the user gave it.
	 */
	public static function label(array $folder, callable $translate): string
	{
		$role = $folder['role'] ?? null;
		if ($folder['name'] === self::INBOX || ($role !== null && (int)($folder['specialuse'] ?? 0))) return $translate('MAIL_FOLDER_' . strtoupper($role ?? 'inbox'));
		$segments = self::segments($folder);
		return self::decode(end($segments));
	}

	/** Full decoded path for titles, segments joined by " / ". */
	public static function path(array $folder): string
	{
		return implode(' / ', array_map([self::class, 'decode'], self::segments($folder)));
	}

	/** Retrieved without being asked: personal INBOX, sent, archive and subscribed regular folders; shared only the INBOX. */
	public static function automatic(string $type, array $folder): bool
	{
		if ($folder['name'] === self::INBOX) return true;
		if ($type !== 'personal') return false;
		return in_array($folder['role'], ['sent', 'archive'], true) || ($folder['role'] === null && (int)$folder['subscribed']);
	}

	/** Whether the folder is retrieved: the explicit choice, otherwise the automatic default. The INBOX always is. */
	public static function enabled(string $type, array $folder): bool
	{
		if ($folder['name'] === self::INBOX) return true;
		if ($folder['serverremoved'] !== null || !(int)$folder['selectable']) return false;
		return $folder['syncenabled'] !== null ? (bool)(int)$folder['syncenabled'] : self::automatic($type, $folder);
	}

	/**
	 * Display state of a folder: removed (no longer on the server), off (not retrieved), requested, error (the last attempt
	 * failed, retried automatically), waiting (not retrieved yet), importing or ok. The INBOX follows its mailbox.
	 */
	public static function state(array $mailbox, array $folder): string
	{
		if ($folder['serverremoved'] !== null) return 'removed';
		if (!self::enabled($mailbox['type'], $folder)) return 'off';
		if ($folder['name'] === self::INBOX && ($mailbox['syncstatus'] ?? null) === 'importing') return 'importing';
		if ($folder['syncrequested'] !== null) return 'requested';
		if ((int)$folder['failures'] > 0) return 'error';
		if ($folder['lastsync'] === null) return 'waiting';
		return (int)$folder['pendingcount'] > 0 ? 'importing' : 'ok';
	}

	/** Refresh interval of a complete folder in seconds. */
	public static function interval(array $folder): int { return $folder['role'] === 'sent' ? self::SENT_INTERVAL : self::INTERVAL; }

	/** Order of further folders within the same urgency: sent first, then archive and regular folders, then the rest. */
	public static function priority(array $folder): int
	{
		return $folder['role'] === 'sent' ? 0 : (in_array($folder['role'], [null, 'archive'], true) ? 1 : 2);
	}

	/**
	 * Display tree: the INBOX, standard folders in ROLES order, then the other folders alphabetically; subfolders nest below
	 * their parents. Parents the server did not list appear as entries without a folder.
	 * @return list<array{label: string, folder: ?array, children: list<array>}>
	 */
	public static function tree(array $folders, ?Collator $collator = null): array
	{
		$nodes = ['' => ['children' => []]];
		foreach ($folders as $folder) {
			$segments = self::segments($folder);
			$path = '';
			foreach ($segments as $index => $segment) {
				$parent = $path;
				$path = $index === 0 ? $segment : $path . $folder['pathdelimiter'] . $segment;
				if (!isset($nodes[$path])) {
					$nodes[$path] = ['label' => self::decode($segment), 'folder' => null, 'children' => []];
					$nodes[$parent]['children'][] = $path;
				}
			}
			$nodes[$path]['folder'] = $folder;
		}
		$order = static function (array $node) {
			$role = $node['folder']['role'] ?? null;
			return $role !== null ? array_search($role, self::ROLES, true) : count(self::ROLES);
		};
		$build = static function (string $path) use (&$build, &$nodes, $order, $collator): array {
			$children = array_map($build, $nodes[$path]['children']);
			usort($children, static fn($a, $b) => $order($a) <=> $order($b) ?: ($collator ? $collator->compare($a['label'], $b['label']) : strnatcasecmp($a['label'], $b['label'])));
			return ['label' => $nodes[$path]['label'] ?? '', 'folder' => $nodes[$path]['folder'] ?? null, 'children' => $children];
		};
		return $build('')['children'];
	}
}
