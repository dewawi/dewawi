<?php

// The older file manager keeps its folder in the session: only a page that shows its frame may set it (FileManager()),
// so that a manager open in another tab is not pointed at another record's folder. Static check of the views.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$root = dirname(__DIR__, 2);
$checks = 0;
$views = new RegexIterator(new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/application', FilesystemIterator::SKIP_DOTS)), '/\.phtml$/');
foreach ($views as $view) {
	$source = (string)file_get_contents((string)$view);
	if (!str_contains($source, '$this->FileManager()')) continue;
	$checks++;
	// Comments do not show a frame.
	$shown = preg_replace('/<!--.*?-->/s', '', $source);
	if (!str_contains($shown, '/library/FileManager/dialog.php') && !str_contains($shown, '$this->Files()')) {
		fwrite(STDERR, 'Sets the file manager folder without showing it: ' . substr((string)$view, strlen($root) + 1) . "\n");
		exit(1);
	}
}
echo "PASS: $checks views set the older file manager folder only where they show it\n";
