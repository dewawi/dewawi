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
set_include_path($root . '/library' . PATH_SEPARATOR . get_include_path());
spl_autoload_register(static function (string $class): void {
	if ($path = stream_resolve_include_path(str_replace('_', '/', $class) . '.php')) require_once $path;
});
require_once $root . '/application/modules/shops/models/DbTable/Item.php';
require_once $root . '/application/modules/items/services/ItemSelection.php';
require_once $root . '/application/modules/items/services/ProductChecks.php';
// Keys a form joins from a prefix and a value list in code: each prefix is registered for its form with the list that
// supplies its values, and every joined key is checked on its own. A prefix without registration stays a failure. The
// check rules are all of RULES, of which rules() shows a user only those their rights allow.
$joined = [
	'application/modules/admin/forms/Shop.php' => ['ADMIN_FEED_CONDITION_' => array_map('strtoupper', Shops_Model_DbTable_Item::FEED_CONDITIONS)],
	'application/modules/items/forms/Toolbar.php' => ['ITEMS_CHECK_' => array_keys(Items_Service_ProductChecks::RULES)],
];
$failures = [];
$checked = 0;
$used = [];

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
				if (isset($joined[$relative][$key])) {
					$used[$locale][$relative][$key] = true;
					foreach ($joined[$relative][$key] as $value) {
						$checked++;
						if (!isset($keys[$key . $value])) $failures[] = "$locale $relative:" . ($number + 1) . " $key$value";
					}
					continue;
				}
				$checked++;
				if (!isset($keys[$key])) $failures[] = "$locale $relative:" . ($number + 1) . " $key";
			}
		}
	}
	// A registration whose prefix no longer occurs in its form would check nothing.
	foreach ($joined as $relative => $prefixes) {
		foreach ($prefixes as $prefix => $values) {
			if (!$values || !isset($used[$locale][$relative][$prefix])) $failures[] = "$locale $relative: registered prefix $prefix not used or without values";
		}
	}
}

foreach ($failures as $failure) echo "FAIL $failure\n";
echo ($failures ? 'FAIL' : 'PASS') . " form translation domains: $checked keys checked, " . count($failures) . " untranslatable\n";
exit($failures ? 1 : 0);
