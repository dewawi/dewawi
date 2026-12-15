<?php

// Connection failure (or, with the category folder, a folder the server refused to open; with unclear, a message sent
// by append() whose storage the server did not confirm) with a fixed category code only; never carries server text, addresses or credentials.
final class DEEC_Mail_ImapException extends RuntimeException
{
	public const CATEGORIES = ['unreachable', 'certificate', 'tls_unavailable', 'auth', 'oauth_only', 'timeout', 'protocol', 'policy', 'readonly', 'too_large', 'folder', 'unclear'];
	// Categories that need a configuration change; automatic retries would only repeat them or lock accounts.
	public const PERMANENT = ['certificate', 'tls_unavailable', 'auth', 'oauth_only', 'policy', 'readonly'];

	public function __construct(string $category)
	{
		parent::__construct(in_array($category, self::CATEGORIES, true) ? $category : 'protocol');
	}

	public function category(): string { return $this->getMessage(); }

	public function permanent(): bool { return in_array($this->getMessage(), self::PERMANENT, true); }
}
