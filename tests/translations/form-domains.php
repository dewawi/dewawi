<?php

// Every translation key in a module form must be translatable in that module: the request loads the default
// catalogue, every module's common.php and the module's own catalogue (DEEC_Translate::loadModule). A key of
// another module's own catalogue shows as a raw key, as the task form did with the contact address fields.
// Run: php tests/translations/form-domains.php
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

$root = dirname(__DIR__, 2);
// Forms whose keys are not shown: public shop forms get their labels from the views (checkout/_field.phtml),
// campaign positions have no page, the eBay module has no menu entry.
$skipped = ['/shops/forms/', '/ebay/forms/', '/campaigns/forms/Campaignpos.php'];
$failures = [];
$checked = 0;

foreach (['de_DE', 'en_US'] as $locale) {
	$base = "$root/languages/$locale";
	$shared = [];
	foreach (glob("$base/default/*.php") as $file) $shared += (array)require $file;
	foreach (glob("$base/*/common.php") as $file) {
		if (is_dir("$root/application/modules/" . basename(dirname($file)))) $shared += (array)require $file;
	}
	foreach (glob("$root/application/modules/*/forms/*.php") as $form) {
		$relative = substr($form, strlen($root) + 1);
		foreach ($skipped as $part) if (str_contains($form, $part)) continue 2;
		$keys = $shared;
		foreach (glob("$base/" . basename(dirname($form, 2)) . '/*.php') as $file) $keys += (array)require $file;
		foreach (file($form) as $number => $line) {
			preg_match_all("/'([A-Z][A-Z0-9]*_[A-Z0-9_]+)'/", $line, $matches);
			foreach ($matches[1] as $key) {
				$checked++;
				if (!isset($keys[$key])) $failures[] = "$locale $relative:" . ($number + 1) . " $key";
			}
		}
	}
}

foreach ($failures as $failure) echo "FAIL $failure\n";
echo ($failures ? 'FAIL' : 'PASS') . " form translation domains: $checked keys checked, " . count($failures) . " untranslatable\n";
exit($failures ? 1 : 0);
