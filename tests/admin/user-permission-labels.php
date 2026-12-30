<?php

if (PHP_SAPI !== 'cli') {
	http_response_code(404);
	exit;
}

// VM-43: the rights table of a user names its modules and areas in plain words of both languages, mostly the words of
// the navigation; a stored area without a name keeps its key, and the checkbox names stay as they are.
// Run with: php tests/admin/user-permission-labels.php (no application bootstrap, no database).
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
	$path = $root . '/application/modules/' . strtolower($module) . '/' . strtolower(array_shift($parts)) . 's/' . implode('/', $parts) . '.php';
	if (is_file($path)) require_once $path;
});
require_once $root . '/application/views/helpers/Translate.php';
require_once $root . '/application/modules/admin/controllers/UserController.php';

$checks = 0;
function check(bool $condition, string $message): void
{
	global $checks;
	$checks++;
	if (!$condition) throw new RuntimeException($message);
}

// The modules and default rights a new user gets, from the controller itself.
$controller = (new ReflectionClass(Admin_UserController::class))->newInstanceWithoutConstructor();
$call = static function (string $name) use ($controller) {
	$method = new ReflectionMethod(Admin_UserController::class, $name);
	$method->setAccessible(true);
	return $method->invoke($controller);
};
$modules = $call('getPermissionModules');
$permission = ['id' => 7] + $call('getDefaultPermissions');
// An older stored area with a name of the navigation, and one without any name.
$permission['items'] += ['inventory' => ['view'], 'legacyarea' => ['view']];

$labels = [];
foreach (DEEC_Translate::LOCALES as $locale) {
	$translator = new DEEC_Translate($locale);
	$translator->loadModule('admin');
	Zend_Registry::set('DEEC_Translate', $translator);
	$view = new Zend_View();
	$view->setScriptPath($root . '/application/modules/admin/views/scripts');
	$view->addHelperPath($root . '/application/views/helpers', 'Zend_View_Helper');
	$html = $view->partial('user/permissions.phtml', ['permission' => $permission, 'modules' => $modules]);

	check(!$translator->getIssues(), $locale . ': missing texts ' . json_encode($translator->getIssues()));
	preg_match_all('#<h3 class="dw-card__title">\s*(.*?)\s*</h3>#s', $html, $titles);
	preg_match_all('#<td class="dw-permission-controller">\s*(.*?)\s*</td>#s', $html, $rows);
	check(count($titles[1]) === count($modules), $locale . ': not every module has its card: ' . implode(', ', $titles[1]));
	foreach ($titles[1] as $i => $title) check($title !== '' && $title !== $modules[$i] && $title !== strtoupper($modules[$i]), $locale . ': internal module name ' . $title);

	$names = [];
	preg_match_all('#name="([a-z]+)__([a-z]+)__view"#', $html, $boxes, PREG_SET_ORDER);
	foreach ($boxes as $box) $names[] = $box[1] . '.' . $box[2];
	check(count($names) === count($rows[1]), $locale . ': rows and view boxes differ');
	foreach ($names as $i => $name) {
		[$module, $area] = explode('.', $name);
		$text = html_entity_decode($rows[1][$i], ENT_QUOTES, 'UTF-8');
		if ($area === 'legacyarea') {
			check($text === 'legacyarea', $locale . ': the stored area without a name lost its key: ' . $text);
			continue;
		}
		check($text !== '' && $text !== $area && !preg_match('/^[A-Z0-9_]+$/', $text), $locale . ': internal area name for ' . $name . ': ' . $text);
		$labels[$locale][$name] = $text;
	}
	foreach (['default.index', 'default.comment', 'default.documents', 'calendar.index', 'contacts.email', 'items.ledger', 'items.inventory', 'items.purchaseprice', 'mail.mailbox', 'sales.invoice', 'statistics.customer', 'statistics.reporting'] as $name) {
		check(isset($labels[$locale][$name]), $locale . ': row missing: ' . $name);
	}
	// Every right box is named by its area and right for screen readers, and carries the right's name shown beside it on a
	// phone; both use the words of the table, never an internal key (VM-185).
	$actions = ['add' => $translator->t('ADMIN_ADD'), 'edit' => $translator->t('ADMIN_EDIT'), 'view' => $translator->t('ADMIN_VIEW'), 'delete' => $translator->t('ADMIN_DELETE')];
	preg_match_all('#<label class="dw-checkbox dw-permission-checkbox" data-label="([^"]*)">\s*<input[^>]*name="([a-z]+)__([a-z]+)__([a-z]+)"[^>]*aria-label="([^"]*)"#s', $html, $named, PREG_SET_ORDER);
	check(count($named) === substr_count($html, 'class="dw-permission-item"') && count($named) > count($names), $locale . ': not every right box is named');
	foreach ($named as [, $shown, $module, $area, $action, $aria]) {
		$row = $area === 'legacyarea' ? 'legacyarea' : ($labels[$locale][$module . '.' . $area] ?? null);
		$shown = html_entity_decode($shown, ENT_QUOTES, 'UTF-8');
		$aria = html_entity_decode($aria, ENT_QUOTES, 'UTF-8');
		check($row !== null && $shown === $actions[$action] && $aria === $row . ': ' . $actions[$action] && !preg_match('/\b[A-Z][A-Z0-9]*_[A-Z0-9_]+\b/', $aria), $locale . ': box ' . "$module.$area.$action" . ' is named ' . $aria . ' / ' . $shown);
	}
	check(str_contains($html, 'name="items__purchaseprice__view"') && str_contains($html, 'name="sales__invoice__delete"') && !str_contains($html, 'name="items__purchaseprice__add"'), $locale . ': checkbox names changed');
}
check($labels['de_DE']['default.index'] === 'Startseite' && $labels['en_US']['default.index'] === 'Start page', 'The start page row is not named in both languages');
check($labels['de_DE']['items.purchaseprice'] === 'Einkaufspreise (EK und Marge)', 'The purchase price row changed its name');

echo "PASS user-permission-labels: $checks checks\n";
