<?php

if (PHP_SAPI !== 'cli') {
	http_response_code(404);
	exit;
}

// UI3: standard action icons, preserved action contracts and documented exceptions.
// Run with: php tests/ui/ui3-buttons.php (in-memory adapters, no application bootstrap, no database).
error_reporting(E_ALL & ~E_DEPRECATED);
$root = dirname(__DIR__, 2);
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
require_once $root . '/application/views/helpers/Button.php';
require_once $root . '/application/views/helpers/MultiForm.php';

$checks = 0;
function check(bool $condition, string $message): void
{
	global $checks;
	$checks++;
	if (!$condition) throw new RuntimeException($message);
}

require_once $root . '/tests/security/fixtures/client-switch.php';
$adapter = new ClientSwitchFixtureAdapter(['host' => 'unused', 'username' => 'unused', 'password' => 'unused', 'dbname' => 'unused']);
Zend_Db_Table::setDefaultAdapter($adapter);
Zend_Registry::set('Client', ['id' => 7, 'parentid' => 7]);

function useTranslations(string $locale): DEEC_Translate
{
	global $root;
	$translator = new DEEC_Translate($locale);
	$translator->loadDir('default', $root . '/languages/' . $locale . '/default');
	Zend_Registry::set('DEEC_Translate', $translator);
	return $translator;
}

function useRequest(string $module, string $controller, string $action, array $params = [], bool $admin = false): void
{
	global $adapter;
	$all = ['view', 'add', 'edit', 'delete', 'copy', 'generate'];
	$controllers = [$controller => $all, 'position' => $all, 'positionset' => $all];
	foreach (DEEC_Controller_Action::getDeleteTargets()[$module] ?? [] as $target) $controllers[$target] = $all;
	Zend_Registry::set('User', ['id' => 42, 'admin' => $admin ? 1 : 0, 'clientid' => 70]);
	$adapter->permissions = [['id' => 1, 'userid' => 42, 'clientid' => 70, 'deleted' => 0, $module => json_encode($controllers)]];
	$request = new Zend_Controller_Request_Simple($action, $controller, $module, $params);
	Zend_Controller_Front::getInstance()->setRequest($request);
}

function attributes(string $html): array
{
	$dom = new DOMDocument();
	$previous = libxml_use_internal_errors(true);
	$dom->loadHTML('<?xml encoding="UTF-8"><main>' . $html . '</main>');
	libxml_clear_errors();
	libxml_use_internal_errors($previous);
	$node = $dom->getElementsByTagName('main')->item(0)->firstElementChild;
	$result = ['#tag' => $node->tagName, '#text' => trim($node->textContent)];
	foreach ($node->attributes as $attribute) $result[$attribute->name] = $attribute->value;
	return $result;
}

/** Same instance without the standard icon opt-in: the legacy rendering the migration replaces. */
function legacyRender(DEEC_Form $form, string $name): string
{
	$property = new ReflectionProperty(DEEC_Form::class, 'standardButtonExceptions');
	$previous = $property->getValue($form);
	$property->setValue($form, null);
	$html = $form->renderElement($name);
	$property->setValue($form, $previous);
	return $html;
}

// Gallery for ui3-buttons.py: real position, MultiForm and pin markup that the HTTP fixture cannot route.
if (($argv[1] ?? '') === 'gallery') {
	$translator = useTranslations($argv[2] ?? 'de_DE');
	$sections = [];
	foreach (['sales' => 'quote', 'purchases' => 'purchaseorder', 'processes' => 'process', 'items' => 'item', 'tasks' => 'task', 'campaigns' => 'campaign'] as $module => $controller) {
		useRequest($module, $controller, 'edit');
		$form = new (ucfirst($module) . '_Form_ToolbarPositions')();
		$render = static fn(array $names): string => implode('', array_map(static fn(string $name): string => $form->getElement($name) ? $form->renderElement($name) : '', $names));
		$sections[] = '<h2>' . $module . '</h2><div class="dw-toolbar dw-toolbar--positions"><div class="dw-toolbar__main">'
			. $render(['add-position', 'select-position', 'copy-selected-position', 'delete-selected-position']) . '</div></div>'
			. '<div class="dw-row-actions">' . $render(['delete-position', 'copy-position', 'sort-position-up', 'sort-position-down', 'add-option']) . '</div>'
			. '<div class="dw-toolbar"><div class="dw-toolbar__main">' . $render(['add-position-set', 'copy-position-set', 'delete-position-set-grouping', 'delete-position-set', 'sort-position-set-up', 'sort-position-set-down']) . '</div></div>';
	}
	$view = new Zend_View();
	$view->addHelperPath($root . '/application/views/helpers', 'Zend_View_Helper');
	$multi = (new Zend_View_Helper_MultiForm())->setView($view);
	$call = static fn(string $method, array $args): string => (new ReflectionMethod($multi, $method))->invokeArgs($multi, $args);
	$sections[] = '<h2>multiform</h2><div class="dw-row-actions">' . $call('renderEmailButton', ['fixture@example.invalid']) . $call('renderDeleteButton', ['contacts', 'phone', '3']) . '</div>' . $call('renderAddButton', ['contacts', 'phone']);
	$list = new class extends DEEC_List {
		public function pin(array $row): string { return $this->renderPinCell($row, ['function' => 'pin']); }
	};
	$sections[] = '<h2>pin</h2><div class="dw-row-actions">' . $list->pin(['id' => 17, 'pinned' => 0]) . $list->pin(['id' => 18, 'pinned' => 1]) . '</div>';
	echo '<!DOCTYPE html><html lang="' . substr($argv[2] ?? 'de_DE', 0, 2) . '"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><link rel="stylesheet" href="/css/ui.css"><title>UI3 gallery</title></head><body><main id="content">'
		. (new DEEC_Form())->renderButtonSymbols() . implode('', $sections) . '</main></body></html>';
	exit;
}

$standard = (new ReflectionClassConstant(DEEC_Form::class, 'STANDARD_BUTTON_ACTIONS'))->getValue();
$svgIcons = (new ReflectionClassConstant(DEEC_Form::class, 'BUTTON_SVG_ICONS'))->getValue();
$catalog = file_get_contents($root . '/images/icons/dewawi.svg');

// Central mapping: every standard action resolves to a reviewed symbol and a translated name.
foreach (['de_DE', 'en_US'] as $locale) {
	$translator = useTranslations($locale);
	foreach ($standard as $class => [$icon, $label]) {
		check(isset($svgIcons[$icon]) && str_contains($catalog, 'id="dw-icon-' . $svgIcons[$icon] . '"'), 'Standard action without reviewed symbol: ' . $class);
		$text = $translator->t($label);
		check($text !== '' && $text !== $label, 'Untranslated standard action name: ' . $locale . ' ' . $label);
	}
}
check(count(array_unique(array_map(static fn(string $icon): string => $svgIcons[$icon], ['delete', 'cancel', 'clear', 'ungroup']))) === 4, 'Delete, cancel, remove and ungroup share a symbol');
check(!isset($standard['ungroup']) && !isset($standard['email']), 'Context-specific icons must stay explicit');

// Opted-in forms and contexts: [class, module, controllers, action, params, exceptions, admin].
$contexts = [
	['Sales_Form_Toolbar', 'sales', ['quote', 'salesorder', 'invoice', 'deliveryorder', 'creditnote', 'reminder'], 'index', [], [], false],
	['Sales_Form_QuoteToolbar', 'sales', ['quote'], 'index', [], [], false],
	['Sales_Form_ToolbarInline', 'sales', ['quote', 'invoice'], 'index', [], [], false],
	['Sales_Form_ToolbarPositions', 'sales', ['quote', 'invoice'], 'edit', [], [], false],
	['Purchases_Form_Toolbar', 'purchases', ['quoterequest', 'purchaseorder'], 'index', [], [], false],
	['Purchases_Form_ToolbarInline', 'purchases', ['purchaseorder'], 'index', [], [], false],
	['Purchases_Form_ToolbarPositions', 'purchases', ['purchaseorder'], 'edit', [], [], false],
	['Campaigns_Form_Toolbar', 'campaigns', ['campaign'], 'index', [], [], false],
	['Campaigns_Form_ToolbarInline', 'campaigns', ['campaign'], 'index', [], [], false],
	['Campaigns_Form_ToolbarPositions', 'campaigns', ['campaign'], 'edit', [], [], false],
	['Ebay_Form_Toolbar', 'ebay', ['account', 'listing', 'order'], 'index', [], [], false],
	['Ebay_Form_ToolbarInline', 'ebay', ['account'], 'index', [], [], false],
	['Shops_Form_Toolbar', 'shops', ['account', 'log'], 'index', [], [], true],
	['Processes_Form_Toolbar', 'processes', ['process'], 'index', [], [], false],
	['Processes_Form_ToolbarInline', 'processes', ['process'], 'index', [], ['pdf'], false],
	['Processes_Form_ToolbarPositions', 'processes', ['process'], 'edit', [], [], false],
	['Items_Form_ToolbarPositions', 'items', ['item'], 'edit', [], [], false],
	['Tasks_Form_ToolbarPositions', 'tasks', ['task'], 'edit', [], [], false],
	['Contacts_Form_Toolbar', 'contacts', ['contact'], 'index', [], ['apply'], false],
	['Contacts_Form_ToolbarInline', 'contacts', ['contact'], 'index', [], ['apply', 'pdf'], false],
	['Items_Form_Toolbar', 'items', ['item', 'pricerule'], 'index', [], ['apply'], false],
	['Items_Form_ToolbarInline', 'items', ['item', 'pricerule', 'ledger'], 'index', [], ['apply'], false],
	['Items_Form_ToolbarStock', 'items', ['stock'], 'index', [], [], false],
	['Items_Form_ToolbarMovements', 'items', ['ledger'], 'index', [], [], false],
	['Tasks_Form_Toolbar', 'tasks', ['task'], 'index', [], [], false],
	['Statistics_Form_Toolbar', 'statistics', ['turnover', 'customer', 'quote'], 'index', [], [], false],
	['Admin_Form_Toolbar', 'admin', ['country', 'currency', 'taxrate', 'category', 'user', 'template', 'shop'], 'index', [], [], true],
	['Admin_Form_ToolbarInline', 'admin', ['country', 'currency', 'category', 'user', 'shop'], 'index', [], ['delete'], true],
];

// Admin row Delete (media-delete/delete dual attributes) stays legacy until its contract is resolved.
useRequest('admin', 'country', 'index', [], true);
$adminInline = new Admin_Form_ToolbarInline();
$adminDelete = $adminInline->renderElement('delete');
check(str_contains($adminDelete, 'media-delete') && !str_contains($adminDelete, '<svg') && !str_contains($adminDelete, 'dw-btn--control'), 'Admin media-delete migrated');

$migrated = 0;
foreach (['de_DE', 'en_US'] as $locale) {
	$translator = useTranslations($locale);
	foreach ($contexts as [$class, $module, $controllers, $action, $params, $except, $admin]) foreach ($controllers as $controller) {
		useRequest($module, $controller, $action, $params, $admin);
		$form = new $class();
		$context = $locale . ' ' . $class . ' ' . $module . '/' . $controller . '/' . $action;
		check($form->usesStandardButtonIcons(), 'Standard icons not active: ' . $context);
		foreach ($form->getElements() as $name => $element) {
			if (!in_array($element['type'] ?? '', ['button', 'submit'], true)) continue;
			$html = $form->renderElement($name);
			$old = legacyRender($form, $name);
			$label = $context . ' ' . $name;
			check(($html === '') === ($old === ''), 'Visibility changed: ' . $label);
			if ($html === '') continue;
			$tokens = preg_split('/\s+/', (string)($element['attribs']['class'] ?? ''), -1, PREG_SPLIT_NO_EMPTY);
			$standardAction = array_values(array_intersect($tokens, array_keys($standard)))[0] ?? null;
			$explicit = array_intersect_key($element, array_flip(['icon', 'iconFormat', 'variant', 'size', 'iconOnly']));
			if (in_array($name, $except, true) || (!$explicit && $standardAction === null)) {
				check($html === $old, 'Excluded or non-standard button changed: ' . $label);
				continue;
			}
			$new = attributes($html);
			$before = attributes($old);
			check(str_contains($new['class'], 'dw-btn--control') && str_contains($html, '<use href="#dw-icon-'), 'Standard button stayed legacy: ' . $label);
			if (!$explicit) {
				check(str_contains($html, '<use href="#dw-icon-' . $svgIcons[$standard[$standardAction][0]] . '"'), 'Wrong standard icon: ' . $label);
				$migrated++;
			}
			// Action contract: every non-presentation attribute and every action class stays as before.
			foreach ($before as $attribute => $value) {
				if (in_array($attribute, ['class', 'aria-label', '#text'], true)) continue;
				check(($new[$attribute] ?? null) === $value, 'Attribute changed (' . $attribute . '): ' . $label);
			}
			$oldClasses = array_diff(explode(' ', $before['class']), ['dw-btn--icon', 'dw-btn--action', 'dw-btn--primary', 'dw-btn--secondary']);
			check(!array_diff($oldClasses, explode(' ', $new['class'])), 'Action class removed: ' . $label);
			if ($standardAction === 'delete') check(($new['title'] ?? null) === ($before['title'] ?? null), 'Delete gained a tooltip (B17 form): ' . $label);
			check($before['#text'] === '' || $new['#text'] === $before['#text'] || ($new['#text'] === '' && in_array('nolabel', $tokens, true)), 'Visible label changed: ' . $label);
			if ($new['#text'] === '') {
				$name = (string)($new['aria-label'] ?? '');
				check($name !== '' && !preg_match('/^[A-Z][A-Z0-9_-]+$/', $name) && ($new['title'] ?? $name) !== '', 'Icon-only button without readable name: ' . $label);
			}
		}
	}
}
check($migrated > 400, 'Unexpectedly few standard buttons covered: ' . $migrated);

// Exceptions and scope: subclasses, the dashboard and unrelated contexts keep their legacy output.
foreach ([['Application_Form_Toolbar', 'default', 'index', 'index'], ['Contacts_Form_InquiryToolbar', 'contacts', 'inquiry', 'index'],
	['Items_Form_ToolbarItemlist', 'items', 'itemlist', 'index'], ['Contacts_Form_Toolbar', 'contacts', 'email', 'index'],
	['Items_Form_ToolbarInline', 'items', 'inventory', 'index'], ['Admin_Form_Toolbar', 'shops', 'category', 'index']] as [$class, $module, $controller, $action]) {
	useRequest($module, $controller, $action, [], true);
	check(!(new $class())->usesStandardButtonIcons(), 'Standard icons leaked into ' . $class . ' ' . $module . '/' . $controller);
}
useRequest('contacts', 'contact', 'index');
$subclass = new class extends Contacts_Form_Toolbar {};
check(!$subclass->usesStandardButtonIcons(), 'Gated toolbar opted in a subclass');
$dashboard = new Application_Form_Toolbar();
foreach (['edit', 'copy', 'pdf'] as $name) check(!str_contains($dashboard->renderElement($name), 'dw-btn--control'), 'Dashboard row action migrated without a working contract: ' . $name);
useRequest('contacts', 'contact', 'index', ['context_action' => 'index']);
check(!str_contains((new Contacts_Form_Toolbar())->renderElement('apply'), 'dw-btn--control'), 'Index apply migrated without a selection context');

// Pin toggle: state via aria-pressed and filled icon, handler unchanged.
foreach (['de_DE', 'en_US'] as $locale) {
	$translator = useTranslations($locale);
	$list = new class extends DEEC_List {
		public function pin(array $row): string { return $this->renderPinCell($row, ['function' => 'pin']); }
	};
	foreach ([0, 1] as $pinned) {
		$button = attributes($list->pin(['id' => 17, 'pinned' => $pinned]));
		check($button['onclick'] === 'pin(17)' && $button['type'] === 'button', 'Pin handler changed');
		check($button['aria-pressed'] === ($pinned ? 'true' : 'false'), 'Pin state not exposed');
		check($button['aria-label'] === $translator->t('ATTACH') && $button['title'] === $translator->t($pinned ? 'DETACH' : 'ATTACH'), 'Pin names wrong');
		check(str_contains($button['class'], 'dw-btn--control') && str_contains($list->pin(['id' => 17, 'pinned' => $pinned]), '#dw-icon-pin'), 'Pin icon missing');
	}
}
$css = file_get_contents($root . '/css/ui.css');
check(str_contains($css, '.dw-btn--control[aria-pressed="true"] svg.dw-btn__icon { fill: currentColor; }'), 'Pressed state relies on color alone');

// MultiForm row actions: same targets, translated names, catalog icons.
foreach (['de_DE', 'en_US'] as $locale) {
	$translator = useTranslations($locale);
	$view = new Zend_View();
	$view->addHelperPath($root . '/application/views/helpers', 'Zend_View_Helper');
	$helper = (new Zend_View_Helper_MultiForm())->setView($view);
	$call = static fn(string $method, array $args): array => attributes((new ReflectionMethod($helper, $method))->invokeArgs($helper, $args));
	$delete = $call('renderDeleteButton', ['contacts', 'phone', '"><script>']);
	check($delete['data-action'] === 'delete' && $delete['data-id'] === '"><script>' && $delete['data-module'] === 'contacts' && $delete['data-controller'] === 'phone', 'MultiForm delete contract changed');
	check($delete['aria-label'] === $translator->t('TOOLBAR_DELETE') && !isset($delete['title']) && str_contains($delete['class'], 'delete'), 'MultiForm delete name/B17 form changed');
	$email = $call('renderEmailButton', ['fixture@example.invalid']);
	check($email['#tag'] === 'a' && $email['href'] === 'mailto:fixture@example.invalid' && $email['aria-label'] === $translator->t('EMAIL') && $email['title'] === $translator->t('EMAIL'), 'MultiForm email link changed');
	$add = $call('renderAddButton', ['contacts', 'phone']);
	check($add['#tag'] === 'div', 'MultiForm footer missing');
	$html = (new ReflectionMethod($helper, 'renderAddButton'))->invokeArgs($helper, ['contacts', 'phone']);
	check(str_contains($html, 'data-action="multi-add"') && str_contains($html, '#dw-icon-add') && !str_contains($html, '<script>'), 'MultiForm add contract changed');
}

echo 'PASS: ' . $checks . ' UI3 standard icon, action contract, exception, pin and row action checks (' . $migrated . " standard buttons)\n";
