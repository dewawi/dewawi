<?php

// The older file manager keeps its folder in the session: only a page that shows its frame may set it (FileManager()),
// so that a manager open in another tab is not pointed at another record's folder; it shows it only below the record's
// documents. Static check of the views.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$root = dirname(__DIR__, 2);
$checks = 0;
$views = new RegexIterator(new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/application', FilesystemIterator::SKIP_DOTS)), '/\.phtml$/');
foreach ($views as $view) {
	$source = (string)file_get_contents((string)$view);
	// Comments do not show a frame.
	$shown = preg_replace('/<!--.*?-->/s', '', $source);
	// A record shows the older files only through its module's Files helper, below its documents: never a frame of its own.
	if (str_contains($shown, '/library/FileManager/dialog.php')) {
		fwrite(STDERR, 'Shows the older file manager without the documents: ' . substr((string)$view, strlen($root) + 1) . "\n");
		exit(1);
	}
	if (!str_contains($source, '$this->FileManager()')) continue;
	$checks++;
	if (!str_contains($shown, '$this->Files()')) {
		fwrite(STDERR, 'Sets the file manager folder without showing it: ' . substr((string)$view, strlen($root) + 1) . "\n");
		exit(1);
	}
}
echo "PASS: no view shows the older file manager without the documents; $checks views set its folder only where they show it\n";
