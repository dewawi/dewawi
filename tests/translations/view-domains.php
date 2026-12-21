<?php

// Every fixed translation key of a view script or controller must be translatable in its module: the request loads
// the default catalogue, every module's common.php and the module's own catalogue (DEEC_Translate::loadModule). The
// dashboard showed TASKS and STATISTICS_NO_DATA raw because they were only in the tasks and statistics catalogues.
// Run: php tests/translations/view-domains.php
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

$root = dirname(__DIR__, 2);
// Views whose controllers load another catalogue explicitly (Items_ItemController::shippingAction).
$extra = [
	'application/modules/items/views/scripts/item/shipping.phtml' => 'admin/shipping.php',
	'application/views/scripts/shipping/fields.phtml' => 'admin/shipping.php',
];
$failures = [];
$checked = 0;

foreach (['de_DE', 'en_US'] as $locale) {
	$base = "$root/languages/$locale";
	$shared = [];
	foreach (glob("$base/default/*.php") as $file) $shared += (array)require $file;
	foreach (glob("$base/*/common.php") as $file) {
		if (is_dir("$root/application/modules/" . basename(dirname($file)))) $shared += (array)require $file;
	}
	$modules = ['default' => "$root/application"];
	foreach (glob("$root/application/modules/*", GLOB_ONLYDIR) as $dir) $modules[basename($dir)] = $dir;
	foreach ($modules as $module => $dir) {
		$keys = $shared;
		foreach (glob("$base/$module/*.php") as $file) $keys += (array)require $file;
		$files = array_merge(glob("$dir/controllers/*.php"), glob("$dir/views/scripts/*/*.phtml"), glob("$dir/views/scripts/*/*/*.phtml"));
		foreach ($files as $file) {
			$relative = substr($file, strlen($root) + 1);
			$own = isset($extra[$relative]) ? $keys + (array)require "$base/{$extra[$relative]}" : $keys;
			foreach (file($file) as $number => $line) {
				// Keys ending in an underscore are prefixes completed at runtime.
				preg_match_all("/(?:translate|->t)\(\s*['\"]([A-Z][A-Z0-9]*_[A-Z0-9_]*[A-Z0-9]|[A-Z][A-Z0-9]+)['\"]/", $line, $matches);
				foreach ($matches[1] as $key) {
					$checked++;
					if (!isset($own[$key])) $failures[] = "$locale $relative:" . ($number + 1) . " $key";
				}
			}
		}
	}
}

foreach ($failures as $failure) echo "FAIL $failure\n";
echo ($failures ? 'FAIL' : 'PASS') . " view translation domains: $checked keys checked, " . count($failures) . " untranslatable\n";
exit($failures ? 1 : 0);
