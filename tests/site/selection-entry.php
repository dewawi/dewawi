<?php

if (PHP_SAPI !== 'cli') {
	http_response_code(404);
	exit;
}

// Run with: php tests/site/selection-entry.php [output directory] (no database required).
// Renders the real product and category templates with the result shape of
// Shops_Service_SelectionPublication::availability(): a selection entry appears only for an available selection, links to
// the returned public form path without parameters, and the ordinary product inquiry stays as it is.

error_reporting(E_ALL & ~E_DEPRECATED);
$root = dirname(__DIR__, 2);
define('BASE_PATH', $root);
set_include_path($root . '/library' . PATH_SEPARATOR . get_include_path());
spl_autoload_register(static function(string $class): void {
	if ($path = stream_resolve_include_path(str_replace('_', '/', $class) . '.php')) require_once $path;
});
require_once $root . '/library/DEEC/Site/Context.php';
require_once $root . '/application/modules/items/services/ProductCodes.php';
Zend_Registry::set('Zend_Locale', new Zend_Locale('de_DE'));

$checks = 0;
function check(bool $condition, string $message): void
{
	global $checks;
	$checks++;
	if (!$condition) throw new RuntimeException($message);
}

class SelectionEntryView extends Zend_View
{
	public function __construct(string $root, DEEC_Site_Context $context)
	{
		parent::__construct(['strictVars' => true]);
		$this->siteContext = $context;
		$this->doctype('HTML5');
		$this->addHelperPath($root . '/application/views/helpers', 'Zend_View_Helper');
		$this->addBasePath($root . '/application/modules/shops/views', 'Shops_View');
	}

	public function translate($messageId) { return (string)$messageId; }
	public function url(array $options = [], $name = null, $reset = false, $encode = true): string { return '/' . implode('/', array_map('rawurlencode', array_map('strval', $options))); }
	public function baseUrl($path = null): string { return '/base' . $path; }
	public function SlugUrl($controller, $entityId): string { return '/' . $controller . '/' . (int)$entityId; }
	public function PageByType($type) { return null; }
	public function ContactForm($subject = null): string { return '<form class="contact-fixture"></form>'; }
	public function SiteImage(string $source, string $alt = '', array $options = []): string { return ''; }
	public function Slide($images = []): string { return ''; }
	public function Messages(): string { return ''; }
	public function Pagination(): string { return ''; }
}

$available = static fn(int $form, string $path): array => ['available' => true, 'formid' => $form, 'method' => 'compressor_polynomial_cooling', 'path' => $path, 'reasons' => []];
$unavailable = static fn(string $reason): array => ['available' => false, 'formid' => null, 'method' => null, 'path' => null, 'reasons' => [$reason]];
$prices = ['raw' => 10, 'rawtax' => 11.9, 'rawspecialprice' => 0, 'rawspecialpricetax' => 0, 'formatted' => '10,00 €', 'formattedtax' => '11,90 €', 'formattedspecialprice' => '', 'formattedspecialpricetax' => '', 'taxrate' => 19.0, 'onRequest' => false, 'orderable' => true];
$context = static fn(array $features): DEEC_Site_Context => new DEEC_Site_Context(['id' => 3, 'clientid' => 7, 'title' => 'Site', 'url' => 'https://site.example.test', 'language' => 'de_DE'], [], $features);
$outputDirectory = $argv[1] ?? null;

// Product page
$renderItem = static function(?array $selection, array $features = ['catalog', 'inquiry']) use ($root, $context, $prices): string {
	$view = new SelectionEntryView($root, $context($features));
	$view->assign(['item' => ['id' => 7, 'title' => 'Kältemaschine', 'sku' => 'K-7', 'manufacturerid' => 0, 'downloads' => '', 'description' => 'Text', 'shopdescription' => '', 'shopdescriptionshort' => '', 'shopdescriptionmini' => ''],
		'prices' => $prices, 'images' => [], 'attributeSets' => [], 'optionSets' => [], 'albisPrice' => null, 'imagePath' => '7/0/7', 'manufacturers' => [], 'categoryImages' => [], 'parentCategoryImages' => [], 'selection' => $selection]);
	return $view->render('item/index.phtml');
};
$html = $renderItem($available(41, 'kaeltemaschine-auslegen'));
check(substr_count($html, 'SHOPS_SELECTION_ITEM_ACTION') === 1 && str_contains($html, 'href="/base/kaeltemaschine-auslegen">SHOPS_SELECTION_ITEM_ACTION</a>'), 'Product page lacks the entry into its released selection');
check(str_contains($html, 'SHOPS_SELECTION_HINT') && str_contains($html, 'data-show-section="inquiry">SHOPS_SEND_INQUIRY</button>'), 'Product page lacks the selection hint or lost its ordinary inquiry');
check(!preg_match('~kaeltemaschine-auslegen[?#]~', $html) && !str_contains($html, '/inquiry/41'), 'Selection link carries parameters or bypasses the returned public path');
if ($outputDirectory) file_put_contents($outputDirectory . '/selection-item.html', $html);
foreach (['selection_not_configured', 'form_ambiguous', 'route_unavailable', 'item_not_published', 'site_inquiry_unavailable'] as $reason) {
	$html = $renderItem($unavailable($reason));
	check(!str_contains($html, 'SHOPS_SELECTION_') && str_contains($html, 'SHOPS_SEND_INQUIRY'), 'Product page offers a selection without availability: ' . $reason);
}
check(!str_contains($renderItem(null), 'SHOPS_SELECTION_'), 'Product page offers a selection without an availability result');
$html = $renderItem($available(41, 'a"><script>x</script>'));
check(!str_contains($html, '<script>x</script>') && str_contains($html, 'href="/base/a&quot;&gt;&lt;script&gt;x&lt;/script&gt;"'), 'Selection path is not escaped');

// Category page
$item = static fn(int $id): object => (object)['id' => $id, 'title' => 'Modell ' . $id, 'sku' => 'M-' . $id, 'description' => '', 'shopdescription' => '', 'shopdescriptionshort' => '', 'downloads' => ''];
$renderCategory = static function(array $selection) use ($root, $context, $prices, $item): string {
	$view = new SelectionEntryView($root, $context(['catalog', 'inquiry']));
	$category = ['id' => 5, 'parentid' => 0, 'title' => 'Kältemaschinen', 'subtitle' => '', 'metatitle' => '', 'metadescription' => '', 'header' => '', 'shortdescription' => '', 'description' => '', 'footer' => ''];
	$view->assign(['category' => $category, 'categories' => [5 => $category + ['minidescription' => '']], 'items' => [$item(8), $item(9)], 'prices' => [8 => $prices, 9 => $prices],
		'attributeSets' => [], 'optionSets' => [], 'images' => ['categories' => [], 'items' => []], 'tagEntities' => [], 'categoryPagination' => null, 'selection' => $selection]);
	return $view->render('category/index.phtml');
};
// The category leads to one selection: one entry for the whole category, before the products, no repeated product links.
$html = $renderCategory(['items' => [8 => $available(41, 'auslegen'), 9 => $unavailable('selection_not_configured')], 'categories' => [5 => $available(41, 'auslegen')]]);
check(substr_count($html, 'SHOPS_SELECTION_CATEGORY_ACTION') === 1 && substr_count($html, 'SHOPS_SELECTION_ITEM_ACTION') === 0, 'Category entry missing or repeated on its products');
check(strpos($html, 'SHOPS_SELECTION_CATEGORY_ACTION') < strpos($html, 'Modell 8') && str_contains($html, 'href="/base/auslegen">SHOPS_SELECTION_CATEGORY_ACTION</a>'), 'Category entry is not shown first or links elsewhere');
check(substr_count($html, 'data-show-tab="inquiry"') === 2, 'Category page lost the ordinary product inquiries');
if ($outputDirectory) file_put_contents($outputDirectory . '/selection-category.html', $html);
// Products of different selections (category ambiguous): each available product gets its own entry, the others none.
$html = $renderCategory(['items' => [8 => $available(41, 'auslegen-a'), 9 => $unavailable('form_ambiguous')], 'categories' => [5 => $unavailable('form_ambiguous')]]);
check(!str_contains($html, 'SHOPS_SELECTION_CATEGORY_ACTION') && substr_count($html, 'SHOPS_SELECTION_ITEM_ACTION') === 1 && str_contains($html, 'href="/base/auslegen-a">SHOPS_SELECTION_ITEM_ACTION</a>'), 'Product entries of an ambiguous category are wrong');
if ($outputDirectory) file_put_contents($outputDirectory . '/selection-category-items.html', $html);
$html = $renderCategory(['items' => [8 => $unavailable('item_not_published'), 9 => $unavailable('selection_not_configured')], 'categories' => [5 => $unavailable('category_not_published')]]);
check(!str_contains($html, 'SHOPS_SELECTION_'), 'Category page offers a selection without availability');

// The controllers ask once per page, for every product shown and the category, and pass the result unchanged.
$itemController = file_get_contents($root . '/application/modules/shops/controllers/ItemController.php');
$categoryController = file_get_contents($root . '/application/modules/shops/controllers/CategoryController.php');
check(substr_count($itemController, 'Shops_Service_SelectionPublication::availability(') === 1 && str_contains($itemController, 'availability([$id])[\'items\'][$id]'), 'Product page does not ask for its own availability');
check(substr_count($categoryController, 'Shops_Service_SelectionPublication::availability(') === 1 && str_contains($categoryController, 'iterator_to_array($items)), [(int)$category[\'id\']])'), 'Category page does not ask once for all shown products and the category');

echo 'PASS: ' . $checks . " product selection entry cases\n";
