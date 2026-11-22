<?php

// Static evidence only; this scanner never boots the application or opens a database.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$root = dirname(__DIR__, 2);
$classes = [];
$operations = [];
$buttons = [];
$patterns = [
	'mutation' => '/->delete(?:\w*)\s*\(|\bDELETE\s+FROM\b|[\'\"]deleted[\'\"]\s*(?:=>|\])\s*=?\s*1\b|\b(?:unlink|rmdir)\s*\(/i',
	'button' => '/[\'\"](?:name|data-action)[\'\"]\s*=>\s*[\'\"](?:delete[^\'\"]*|media-delete)|data-(?:calendar-delete|action=[\'\"]delete)|(?:trash|deleteEntity|deleteAttachment|deletePosition|deleteSet|deletePriceRule|deleteSetting)\s*\(|[\'\"]action[\'\"]\s*=>\s*[\'\"](?:delete|remove|clear)[\'\"]|class=[\'\"][^\'\"]*remove-item|ON DELETE/i',
];
foreach (['application', 'library/DEEC', 'js', 'tools', 'install/config'] as $directory) {
	$iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/' . $directory, FilesystemIterator::SKIP_DOTS));
	foreach ($iterator as $file) {
		if (!in_array($file->getExtension(), ['php', 'phtml', 'js', 'sql', 'py', 'sh'], true)) continue;
		$path = substr($file->getPathname(), strlen($root) + 1);
		$source = file_get_contents($file->getPathname());
		foreach (explode("\n", $source) as $line => $text) {
			$hit = ['file' => $path, 'line' => $line + 1, 'code' => trim($text)];
			if (preg_match($patterns['mutation'], $text)) $operations[] = $hit;
			if (preg_match($patterns['button'], $text)) $buttons[] = $hit;
		}
		if ($file->getExtension() !== 'php') continue;
		$tokens = token_get_all($source);
		$class = null;
		for ($i = 0; $i < count($tokens); $i++) {
			$token = $tokens[$i];
			if (!is_array($token)) continue;
			if ($token[0] === T_CLASS && ($tokens[$i - 1] ?? null) !== '::') {
				$j = $i + 1;
				while (isset($tokens[$j]) && is_array($tokens[$j]) && $tokens[$j][0] === T_WHITESPACE) $j++;
				if (!is_array($tokens[$j] ?? null) || $tokens[$j][0] !== T_STRING) continue;
				$class = $tokens[$j][1];
				$parent = null;
				while (isset($tokens[++$j]) && $tokens[$j] !== '{') {
					if (is_array($tokens[$j]) && $tokens[$j][0] === T_EXTENDS) {
						while (isset($tokens[++$j]) && is_array($tokens[$j]) && $tokens[$j][0] === T_WHITESPACE) {}
						$parent = $tokens[$j][1];
					}
				}
				$classes[$class] = ['file' => $path, 'parent' => $parent, 'methods' => []];
			}
			if ($token[0] !== T_FUNCTION || $class === null) continue;
			$j = $i + 1;
			while (isset($tokens[$j]) && is_array($tokens[$j]) && $tokens[$j][0] === T_WHITESPACE) $j++;
			if (!is_array($tokens[$j] ?? null) || $tokens[$j][0] !== T_STRING) continue;
			$name = $tokens[$j][1];
			$classes[$class]['methods'][$name] = $token[2];
		}
	}
}
function methodOwner(string $class, string $method): ?string
{
	global $classes;
	$seen = [];
	while (isset($classes[$class]) && !isset($seen[$class])) {
		$seen[$class] = true;
		if (isset($classes[$class]['methods'][$method])) return $class;
		$class = $classes[$class]['parent'] ?? '';
	}
	return null;
}
$routes = [];
$methods = [];
foreach ($classes as $class => $definition) {
	if (preg_match('~^application/(?:modules/(\w+)/)?controllers/(\w+)Controller.php$~', $definition['file'], $match)) {
		$owner = methodOwner($class, 'deleteAction');
		if ($owner) {
			$hooks = [];
			foreach (['canDeleteRow', 'beforeDelete', 'afterDelete', 'validateMultiRow'] as $method) {
				$hookOwner = methodOwner($class, $method);
				if ($hookOwner) $hooks[$method] = $hookOwner;
			}
			$routes[] = ['route' => ($match[1] ?: 'default') . '/' . strtolower($match[2]) . '/delete', 'class' => $class, 'file' => $definition['file'], 'implementation' => $owner, 'line' => $classes[$owner]['methods']['deleteAction'], 'hooks' => $hooks];
		}
	}
	foreach ($definition['methods'] as $method => $line) {
		if (preg_match('/delete|remove|cancel|archive|cleanup|clearCart|revert/i', $method)) $methods[] = ['class' => $class, 'method' => $method, 'file' => $definition['file'], 'line' => $line];
	}
}
foreach ([&$routes, &$methods, &$operations, &$buttons] as &$records) {
	usort($records, static fn($a, $b) => strcmp($a['route'] ?? $a['file'], $b['route'] ?? $b['file']) ?: (($a['line'] ?? 0) <=> ($b['line'] ?? 0)));
}
unset($records);
echo json_encode(['counts' => ['routes' => count($routes), 'methods' => count($methods), 'mutation_candidates' => count($operations), 'button_candidates' => count($buttons)], 'routes' => $routes, 'methods' => $methods, 'mutation_candidates' => $operations, 'button_candidates' => $buttons], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n";
