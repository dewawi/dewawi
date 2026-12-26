<?php

if (PHP_SAPI !== 'cli') {
	http_response_code(404);
	exit;
}

// UI4: one administration definition for dashboard and sidebar; completeness, reachability, translations, symbols and rights.
// Run with: php tests/ui/admin-navigation.php (no application bootstrap, no database).
error_reporting(E_ALL & ~E_DEPRECATED);
$root = dirname(__DIR__, 2);
define('BASE_PATH', $root);
set_include_path($root . '/library' . PATH_SEPARATOR . get_include_path());
spl_autoload_register(static function (string $class) use ($root): void {
	if ($path = stream_resolve_include_path(str_replace('_', '/', $class) . '.php')) {
		require_once $path;
		return;
	}
	$parts = explode('_', $class);
	if (count($parts) < 3) return;
	$module = array_shift($parts);
	$base = $module === 'Application' ? '/application/' : '/application/modules/' . strtolower($module) . '/';
	$path = $root . $base . strtolower(array_shift($parts)) . 's/' . implode('/', $parts) . '.php';
	if (is_file($path)) require_once $path;
});

$checks = 0;
function check(bool $condition, string $message): void
{
	global $checks;
	$checks++;
	if (!$condition) throw new RuntimeException($message);
}

$definition = new ReflectionClass(Admin_Service_Navigation::class);
$groups = $definition->getConstant('GROUPS');
$items = $definition->getConstant('ITEMS');
$parents = $definition->getConstant('PARENTS');
// Admin controllers without an own entry: the overview itself, permissions (edited with each user, no list) and the internal slug endpoint.
$excluded = ['index', 'permission', 'slug'];

// Completeness: every admin controller is a function, belongs to one, or is a documented exclusion.
$controllers = array_map(static fn(string $file): string => strtolower(basename($file, 'Controller.php')), glob($root . '/application/modules/admin/controllers/*Controller.php'));
$listed = array_unique(array_column($items, 'controller'));
foreach ($controllers as $controller) {
	check(in_array($controller, $listed, true) || isset($parents[$controller]) || in_array($controller, $excluded, true), 'Admin controller without navigation decision: ' . $controller);
}
foreach (array_merge($listed, array_keys($parents), $excluded) as $controller) check(in_array($controller, $controllers, true), 'Navigation names a missing controller: ' . $controller);
foreach ($parents as $child => $parent) check(isset($items[$parent]), 'Parent function missing: ' . $child);
check(count(array_intersect($listed, array_keys($parents))) === 0 && count(array_intersect($listed, $excluded)) === 0, 'Controller both listed and excluded');

// Reachability: every listed controller has a working index list (no inherited index without its list builder).
$indexCount = static function (string $controller) use ($root): array {
	$class = 'Admin_' . ucfirst($controller) . 'Controller';
	require_once $root . '/application/modules/admin/controllers/' . ucfirst($controller) . 'Controller.php';
	$method = new ReflectionMethod($class, 'indexAction');
	return [$method->getDeclaringClass()->getName(), method_exists($class, 'buildIndexView')];
};
foreach ($listed as $controller) {
	[$declaring, $builder] = $indexCount($controller);
	check($declaring !== DEEC_Controller_Action::class || $builder, 'Function without working list: ' . $controller);
}
[$declaring, $builder] = $indexCount('permission');
check($declaring === DEEC_Controller_Action::class && !$builder, 'Permission list became available; review its exclusion');

// Structure: valid groups, unique ids and targets, no unused group, symbols from the reviewed catalog.
$catalog = new DOMDocument();
check($catalog->load($root . '/images/icons/dewawi.svg') === true, 'Symbol catalog unreadable');
$symbols = [];
foreach ($catalog->getElementsByTagName('symbol') as $symbol) $symbols[] = $symbol->getAttribute('id');
$targets = [];
foreach ($items as $id => $item) {
	check(preg_match('/^[a-z]+(-[a-z]+)?$/D', $id) === 1 && isset($groups[$item['group']]), 'Invalid function id or group: ' . $id);
	check(array_diff(array_keys($item), ['group', 'label', 'controller', 'params', 'requires', 'description']) === [], 'Unknown function attribute: ' . $id);
	check(!isset($item['requires']) || in_array($item['requires'], ['systemOperator', 'systemUpdates', 'tags:items', 'tags:contacts', 'homeAdmin'], true), 'Unknown requirement: ' . $id);
	$targets[] = $item['controller'] . json_encode($item['params'] ?? []);
}
check(count(array_unique($targets)) === count($items), 'Two functions share one target');
check(array_keys($groups) === array_values(array_unique(array_column($items, 'group'))), 'Group without function or out of display order');
foreach ($groups as $id => $group) check(in_array('dw-icon-' . $group['icon'], $symbols, true), 'Group symbol missing from catalog: ' . $id);
check(array_keys(array_filter($groups, static fn(array $group): bool => isset($group['scope']))) === ['system'], 'Only the system group is installation-wide');
check(array_keys(array_filter($items, static fn(array $item): bool => $item['group'] === 'system')) === ['updates', 'storage', 'info', 'module'], 'Installation-wide functions changed');
check(($items['updates']['requires'] ?? null) === 'systemUpdates' && ($items['storage']['requires'] ?? null) === 'systemOperator' && ($items['info']['requires'] ?? null) === 'systemOperator' && ($items['module']['requires'] ?? null) === 'systemOperator' && ($items['item-tag']['requires'] ?? null) === 'tags:items' && ($items['contact-tag']['requires'] ?? null) === 'tags:contacts'
	&& ($items['ai']['requires'] ?? null) === 'homeAdmin' && $items['ai']['group'] === 'company', 'Server gates not mirrored');

// Translations: every label and note exists in both locales, is not the key and is unique where it names a function.
foreach (['de_DE', 'en_US'] as $locale) {
	$translator = new DEEC_Translate($locale);
	$translator->loadModule('admin');
	$keys = array_merge(array_column($groups, 'label'), array_column($groups, 'description'), array_column($items, 'label'), array_column($items, 'description'), ['ADMIN', 'ADMIN_OVERVIEW']);
	foreach ($keys as $key) check($translator->has($key) && trim($translator->t($key)) !== '' && $translator->t($key) !== $key, 'Missing ' . $locale . ' translation: ' . $key);
	$labels = array_map([$translator, 't'], array_column($items, 'label'));
	check(count(array_unique($labels)) === count($labels), 'Ambiguous function labels in ' . $locale);
	$groupLabels = array_map([$translator, 't'], array_column($groups, 'label'));
	check(count(array_unique($groupLabels)) === count($groupLabels), 'Ambiguous group labels in ' . $locale);
}

// Rights: visibility follows the administrator, system operator and tag owner gates and never shows empty groups.
Zend_Auth::getInstance()->setStorage(new Zend_Auth_Storage_NonPersistent());
$visible = static function (?array $user, array $client = ['id' => 7, 'parentid' => 0], ?int $identity = null): array {
	Zend_Registry::_unsetInstance();
	if ($user !== null) Zend_Registry::set('User', $user);
	Zend_Registry::set('Client', $client);
	Zend_Auth::getInstance()->clearIdentity();
	if ($identity !== null) Zend_Auth::getInstance()->getStorage()->write((object)['id' => $identity]);
	$result = [];
	foreach ((new Admin_Service_Navigation())->groups() as $group) {
		check($group['items'] !== [] && isset($group['label'], $group['icon']), 'Empty or incomplete group: ' . $group['id']);
		foreach ($group['items'] as $item) $result[] = $item['id'];
	}
	return $result;
};
$admin = ['id' => 5, 'clientid' => 7, 'admin' => 1, 'systemoperator' => 1, 'activated' => 1, 'deleted' => 0];
$system = ['updates', 'storage', 'info', 'module'];
// The own AI access needs the home tenant of the account, read from the database; without one it stays hidden
// (visible case and its server gate: tests/mail/ai_flow.py).
$all = array_values(array_diff(array_keys($items), ['ai']));
check($visible(null) === [], 'Navigation without user');
check($visible(['admin' => 0] + $admin, ['id' => 7], 5) === [], 'Navigation for non-administrator');
check($visible(['admin' => '0'] + $admin) === [], 'Navigation for string non-administrator');
check($visible($admin, ['id' => 7], 5) === $all, 'Operator lost functions or order');
check($visible($admin) === array_values(array_diff($all, $system)), 'Installation functions without operator identity');
check($visible($admin, ['id' => 7], 6) === array_values(array_diff($all, $system)), 'Installation functions for another identity');
check($visible(['activated' => 0] + $admin, ['id' => 7], 5) === array_values(array_diff($all, $system)), 'Installation functions for inactive administrator');
check($visible(['deleted' => 1] + $admin, ['id' => 7], 5) === array_values(array_diff($all, $system)), 'Installation functions for deleted administrator');
check($visible(['systemoperator' => 0] + $admin, ['id' => 7], 5) === array_values(array_diff($all, $system)), 'Installation functions for a tenant administrator who is not the operator');
check($visible(array_diff_key($admin, ['systemoperator' => 1]), ['id' => 7], 5) === array_values(array_diff($all, $system)), 'Installation functions for an account without a known operator mark');
// Before migration 038 created the mark (NULL in the request) no account is operator; administrators may run the update.
check($visible(['systemoperator' => null] + $admin, ['id' => 7], 5) === array_values(array_diff($all, ['storage', 'info', 'module'])), 'Before migration 038: the update only');
check($visible(['systemoperator' => null, 'activated' => 0] + $admin, ['id' => 7], 5) === array_values(array_diff($all, $system)), 'Before migration 038: update for an inactive administrator');
check($visible(['systemoperator' => null] + $admin, ['id' => 7], 6) === array_values(array_diff($all, $system)), 'Before migration 038: update for another identity');
$child = ['clientid' => 71] + $admin;
check($visible($child, ['id' => 71, 'parentid' => 70, 'modules' => ['items' => 70, 'contacts' => 70]], 5) === array_values(array_diff($all, ['item-tag', 'contact-tag'])), 'Shared tags managed by child client');
check($visible($child, ['id' => 71, 'parentid' => 70, 'modules' => ['items' => 70, 'contacts' => 71]], 5) === array_values(array_diff($all, ['item-tag'])), 'Tag owners not decided per catalog');
check($visible(['clientid' => 70] + $admin, ['id' => 70, 'parentid' => 0, 'modules' => ['items' => 70, 'contacts' => 70]], 5) === $all, 'Owning client lost tag management');

// Current function: fixed parameters only decide between functions of one controller; sub pages mark their parent.
$navigation = new Admin_Service_Navigation();
foreach ([
	['country', [], 'country'], ['category', ['type' => 'contact'], 'contact-category'], ['category', ['type' => 'shop', 'page' => '2'], 'shop-category'],
	['category', [], null], ['category', ['type' => 'other'], null], ['internaltag', ['catalog' => 'contacts'], 'contact-tag'], ['tag', [], 'shop-tag'],
	['menu', [], 'menu'], ['menuitem', ['menuid' => '3'], 'menu'], ['pageblock', [], 'page'], ['pagedraftblock', [], 'page'], ['shoppayment', ['shopid' => '1'], 'shop'], ['shopemail', ['shopid' => '1'], 'shop'],
	['slide', ['type' => 'null'], 'slide'], ['updates', [], 'updates'], ['storage', [], 'storage'], ['slug', [], null], ['permission', [], null], ['unknown', [], null],
] as [$controller, $params, $expected]) {
	check($navigation->activeId($controller, $params) === $expected, 'Wrong current function for ' . $controller . json_encode($params));
}

// Rendering: dashboard and sidebar list the same reset links, only the sidebar marks the current function, nothing writes.
Zend_Registry::_unsetInstance();
Zend_Registry::set('User', $admin);
Zend_Registry::set('Client', ['id' => 7, 'parentid' => 0]);
Zend_Auth::getInstance()->getStorage()->write((object)['id' => 5]);
$translator = new DEEC_Translate('de_DE');
$translator->loadModule('admin');
Zend_Registry::set('DEEC_Translate', $translator);
$view = new Zend_View();
$view->addHelperPath($root . '/application/views/helpers', 'Zend_View_Helper')->addHelperPath($root . '/application/modules/admin/views/helpers', 'Zend_View_Helper');
$front = Zend_Controller_Front::getInstance();
$front->getRouter()->addDefaultRoutes();
$render = static function (string $controller, array $params, string $mode) use ($front, $view): DOMXPath {
	$request = new Zend_Controller_Request_Http();
	$request->setModuleName('admin')->setControllerName($controller)->setActionName('index')->setParams(['module' => 'admin', 'controller' => $controller, 'action' => 'index'] + $params);
	$front->setRequest($request);
	$dom = new DOMDocument();
	libxml_use_internal_errors(true);
	$dom->loadHTML('<?xml encoding="utf-8"?><div>' . $view->AdminMenu($mode) . '</div>');
	libxml_clear_errors();
	return new DOMXPath($dom);
};
$hrefs = static fn(DOMXPath $xpath, string $class): array => array_map(static fn(DOMElement $link): string => $link->getAttribute('href'), iterator_to_array($xpath->query('//a[contains(@class,"' . $class . '")]')));
$overview = $render('index', [], 'overview');
$sidebar = $render('category', ['type' => 'contact'], 'sidebar');
$expected = ['/admin/config/index', '/admin/client/index', '/admin/user/index', '/admin/category/index/type/item', '/admin/category/index/type/series', '/admin/category/index/type/technical', '/admin/brand/index', '/admin/internaltag/index/catalog/items', '/admin/category/index/type/contact', '/admin/internaltag/index/catalog/contacts', '/admin/manufacturer/index', '/admin/uom/index', '/admin/country/index', '/admin/currency/index', '/admin/taxrate/index', '/admin/paymentmethod/index', '/admin/warehouse/index', '/admin/shippingmethod/index', '/admin/deliverytime/index', '/admin/shipping/index', '/admin/shop/index', '/admin/page/index', '/admin/menu/index/type/null', '/admin/category/index/type/shop', '/admin/tag/index/type/shop', '/admin/slide/index/type/null', '/admin/template/index', '/admin/footer/index', '/admin/media/index', '/admin/export/index', '/admin/updates/index', '/admin/storage/index', '/admin/info/index', '/admin/module/index'];
$overviewLinks = $hrefs($overview, 'dw-admin-group__link');
check(array_map(static fn(string $href): string => preg_replace('#^/admin/([a-z]+)$#', '/admin/$1/index', $href), $overviewLinks) === $expected, 'Dashboard targets changed: ' . json_encode($overviewLinks));
check(array_values(array_diff($hrefs($sidebar, 'dw-admin-nav__link'), [$sidebar->query('//a[contains(@class,"dw-admin-nav__overview")]')->item(0)->getAttribute('href')])) === $overviewLinks, 'Sidebar and dashboard disagree');
check($overview->query('//section[@aria-labelledby]/h3[@id]')->length === count($groups) && $overview->query('//nav|//*[@aria-current]|//form|//button|//*[@data-action]')->length === 0, 'Dashboard structure or read-only contract');
check($overview->query('//svg[@aria-hidden="true"][@focusable="false"]/use')->length === count($groups), 'Group symbols not decorative');
check($overview->query('//p[contains(@class,"dw-admin-group__note")]')->length === 1 && str_contains($overview->query('//section[@aria-labelledby="dw-admin-group-system"]')->item(0)->textContent, 'Installationsweit'), 'Installation-wide scope not stated');
$current = $sidebar->query('//nav[@aria-label]//a[@aria-current="page"]');
check($current->length === 1 && $current->item(0)->textContent === 'Kontaktkategorien' && str_contains($current->item(0)->getAttribute('class'), 'is-active'), 'Current function not marked once');
check($render('index', [], 'sidebar')->query('//a[@aria-current]')->length === 0, 'Overview marked a function');
check($render('menuitem', ['menuid' => '4'], 'sidebar')->query('//a[@aria-current="page"]')->item(0)->getAttribute('href') === '/admin/menu/index/type/null', 'Sub page lost its parent');
Zend_Registry::set('User', ['admin' => 0] + $admin);
check($view->AdminMenu('overview') === '' && $view->AdminMenu() === '', 'Markup for non-administrator');

// Single source: views render the helper and the helper names no function of its own.
check(trim(file_get_contents($root . '/application/modules/admin/views/scripts/index/index.phtml')) === "<?php\n\$this->title = \$this->translate('ADMIN');\n\$this->headTitle(\$this->title);\necho \$this->Messages();\necho \$this->AdminMenu('overview');", 'Dashboard view no longer uses the shared definition');
check(substr_count(file_get_contents($root . '/application/layouts/scripts/layout.phtml'), '$this->AdminMenu()') === 1, 'Sidebar no longer uses the shared definition');
check(preg_match_all("/'controller' => '([a-z]+)'/", file_get_contents($root . '/application/modules/admin/views/helpers/AdminMenu.php'), $match) === 1 && $match[1] === ['index'], 'Helper hard-codes functions');

echo 'PASS: ' . $checks . ' administration navigation definition, completeness, reachability, translation, symbol, rights and rendering checks' . PHP_EOL;
