<?php

if (PHP_SAPI !== 'cli') {
	http_response_code(404);
	exit;
}

// Run with: php tests/site/cms-structure.php (no database required).

error_reporting(E_ALL & ~E_DEPRECATED);
$root = dirname(__DIR__, 2);
set_include_path($root . '/library' . PATH_SEPARATOR . get_include_path());
spl_autoload_register(static function (string $class): void {
	if ($path = stream_resolve_include_path(str_replace('_', '/', $class) . '.php')) {
		require_once $path;
	}
});

require_once $root . '/library/DEEC/Site/Block.php';
require_once $root . '/library/DEEC/Site/Context.php';
require_once $root . '/library/DEEC/Site/Router.php';
require_once $root . '/application/controllers/ErrorController.php';
require_once $root . '/application/modules/shops/views/helpers/RenderCategory.php';
require_once $root . '/application/modules/shops/models/DbTable/Item.php';

$checks = 0;

function checkCms(bool $condition, string $message): void
{
	global $checks;
	$checks++;

	if (!$condition) {
		throw new RuntimeException($message);
	}
}

class CmsTestErrorController extends ErrorController
{
	public function isNotFoundError($errors): bool
	{
		return $this->isNotFound($errors);
	}
}

class CmsCategoryImageView extends Zend_View
{
	public array $images = [];
	public string $imageHtml = '';

	public function SlugUrl($controller, $entityId): string
	{
		return '/category-' . (int)$entityId;
	}

	public function baseUrl($path = null): string
	{
		return $path === null ? '' : (string)$path;
	}

	public function SiteImage(string $source, string $alt = '', array $options = []): string
	{
		return $this->imageHtml;
	}
}

$definitions = DEEC_Site_Block::getDefinitions();
$blockPath = $root . '/application/modules/shops/views/scripts/page/blocks';

foreach ($definitions as $type => $definition) {
	checkCms(isset($definition['label'], $definition['fields']), 'Incomplete block definition: ' . $type);
	checkCms(is_file($blockPath . '/' . $type . '.phtml'), 'Missing block partial: ' . $type);
}

foreach (['de_DE', 'en_US'] as $language) {
	$translations = require $root . '/languages/' . $language . '/admin/admin.php';

	foreach ($definitions as $definition) {
		$labels = [$definition['label']];

		foreach ($definition['fields'] as $field) {
			if (!empty($field['label'])) $labels[] = $field['label'];
			foreach (($field['options'] ?? []) as $label) {
				if (!is_numeric($label)) $labels[] = $label;
			}
		}

		foreach ($labels as $label) {
			checkCms(isset($translations[$label]), 'Missing ' . $language . ' block translation: ' . $label);
		}
	}
}

// Every text of the website administration forms, lists and block types is translated (an untranslated key shows as ADMIN_...).
foreach (['de_DE', 'en_US'] as $language) {
	$translations = [];
	foreach (glob($root . '/languages/' . $language . '/{admin,default}/*.php', GLOB_BRACE) as $file) $translations += require $file;
	foreach (DEEC_Site_Block::getDefinitions() as $type => $definition) checkCms(isset($translations[$definition['label'] . '_INFO']), 'Missing ' . $language . ' block description: ' . $type);
	foreach (['forms/Category', 'forms/Menu', 'forms/Menuitem', 'forms/Page', 'forms/Pageblock', 'forms/Shop', 'forms/Tag', 'controllers/CategoryController', 'controllers/MenuController',
		'controllers/MenuitemController', 'controllers/PageController', 'controllers/PageblockController', 'controllers/ShopController', 'controllers/TagController', 'models/List/Shops', 'models/List/Pages',
		'models/List/Menus', 'models/List/Menuitems', 'models/List/Pageblocks', 'models/List/Tags', 'views/helpers/Pageblocks'] as $file) {
		preg_match_all("/'((?:ADMIN|TABS)_[A-Z0-9_]*[A-Z0-9])'/", file_get_contents($root . '/application/modules/admin/' . $file . '.php'), $keys);
		foreach (array_unique($keys[1]) as $key) checkCms(isset($translations[$key]), 'Missing ' . $language . ' translation in ' . $file . ': ' . $key);
	}
}

// The website administration forms label every field they show; a select without label and choices told nothing.
foreach (['Category', 'Manufacturer', 'Menu', 'Menuitem', 'Page', 'Shop', 'Tag', 'Template'] as $name) {
	require_once $root . '/application/modules/admin/forms/' . $name . '.php';
	$class = 'Admin_Form_' . $name;
	foreach ((new $class())->getElements() as $field => $element) {
		if (in_array($element['type'] ?? '', ['hidden', 'button', 'submit'], true)) continue;
		checkCms(($element['label'] ?? '') !== '', 'Field without label in the ' . $name . ' form: ' . $field);
	}
}

$view = new Zend_View();
$view->setScriptPath($root . '/application/modules/shops/views/scripts');
$cta = $view->partial('page/blocks/cta.phtml', [
	'data' => [
		'eyebrow' => 'Pilot',
		'title' => 'Contact us',
		'text' => '<p>Ready.</p>',
		'buttonlabel' => 'Start',
		'buttonurl' => 'https://example.test/start',
		'buttonlabel2' => 'Unsafe',
		'buttonurl2' => 'javascript:alert(1)',
		'variant' => 'dark',
		'alignment' => 'center',
	],
]);

checkCms(str_contains($cta, 'dw-site-block--cta-dark'), 'CTA variant is not rendered');
checkCms(str_contains($cta, 'dw-site-block--cta-center'), 'CTA alignment is not rendered');
checkCms(str_contains($cta, 'https://example.test/start'), 'CTA primary link is missing');
checkCms(!str_contains($cta, 'javascript:'), 'CTA renders an unsafe URL scheme');

$context = new DEEC_Site_Context(['theme' => ' Pilot_Theme ']);
checkCms($context->getTheme() === 'pilot_theme', 'Configured theme is not normalized');
$context = new DEEC_Site_Context(['theme' => '../pilot']);
checkCms($context->getTheme() === 'default', 'Invalid theme name is not rejected');

$router = new Zend_Controller_Router_Rewrite();
$method = new ReflectionMethod(DEEC_Site_Router::class, 'registerFallbackRoute');
$method->setAccessible(true);
$method->invoke(new DEEC_Site_Router(), $router);
$fallback = $router->getRoute('shop_fallback')->match('missing-page');

checkCms(($fallback['module'] ?? '') === 'shops', 'Fallback uses the wrong module');
checkCms(($fallback['controller'] ?? '') === 'page', 'Fallback does not use the 404 page controller');
checkCms((int)($fallback['id'] ?? -1) === 0, 'Fallback does not force a missing page');

$siteErrorView = file_get_contents($root . '/application/modules/shops/views/scripts/error/site-error.phtml');
$siteAction = file_get_contents($root . '/application/modules/shops/controllers/Action.php');
checkCms(str_contains($siteAction, 'setHttpResponseCode($status)') && str_contains($siteAction, '[404, 410]') && str_contains($siteAction, 'isHead()'), 'Public site errors do not preserve HTTP 404/410 and HEAD semantics');
checkCms(str_contains($siteAction, "setName('robots', 'noindex, follow')") && str_contains($siteAction, 'clearCanonicalLinks()'), 'Public site errors expose incorrect SEO metadata');
checkCms(str_contains($siteErrorView, 'aria-labelledby="site-error-title"') && str_contains($siteErrorView, "'shop_home'") && str_contains($siteErrorView, 'role="search"'), 'Public error view lacks accessible navigation or search');
foreach (['de_DE', 'en_US'] as $language) {
	$errorTranslations = require $root . '/languages/' . $language . '/shops/shops.php';
	foreach (['SHOPS_ERROR_NOT_FOUND_TITLE', 'SHOPS_ERROR_NOT_FOUND_MESSAGE', 'SHOPS_ERROR_GONE_TITLE', 'SHOPS_ERROR_GONE_MESSAGE', 'SHOPS_ERROR_HOME'] as $key) {
		checkCms(isset($errorTranslations[$key]), 'Missing public error translation: ' . $language . '/' . $key);
	}
}

$controller = (new ReflectionClass(CmsTestErrorController::class))->newInstanceWithoutConstructor();
$error = (object)[
	'type' => Zend_Controller_Plugin_ErrorHandler::EXCEPTION_OTHER,
	'exception' => new Zend_Controller_Action_Exception('Page not found', 404),
];
checkCms($controller->isNotFoundError($error), 'Page action exceptions are not classified as HTTP 404');

$itemEditSource = file_get_contents($root . '/application/modules/items/views/scripts/item/edit.phtml');
checkCms(str_contains($itemEditSource, "\$this->Media([") && str_contains($itemEditSource, "'path' => 'images'"), 'Item editor does not use the managed media workflow');
checkCms(!str_contains($itemEditSource, '$this->Images()'), 'Item editor still uses the obsolete image workflow');

$itemControllerSource = file_get_contents($root . '/application/modules/items/controllers/ItemController.php');
checkCms(str_contains($itemControllerSource, "getMediaByParentID(\$id, 'items', 'item')"), 'Item editor does not load its managed media');

$pageBlockViewSource = file_get_contents($root . '/application/modules/admin/views/scripts/pageblock/edit.phtml');
$globalJsSource = file_get_contents($root . '/js/global.js');
$blockSource = file_get_contents($root . '/library/DEEC/Site/Block.php');
checkCms(str_contains($pageBlockViewSource, '$this->MediaPicker()') && !str_contains($pageBlockViewSource, '$this->FileManager()') && !str_contains($pageBlockViewSource, '$this->MediaManager()'), 'Page block editor does not use the public media selection');
checkCms(substr_count($blockSource, "'data-media-picker' => 'image'") === 3 && !str_contains($blockSource, 'data-filemanager'), 'Page block image fields do not select public media');
checkCms(str_contains($globalJsSource, "=== 'media' ? 'MediaManager' : 'FileManager'") && str_contains($globalJsSource, "'/library/' + manager + '/dialog.php'"), 'File picker does not route public image fields to MediaManager');

$itemViewSource = file_get_contents($root . '/application/modules/shops/views/scripts/item/index.phtml');
checkCms(substr_count($itemViewSource, "'id' => 'mainImage'") === 1, 'Product detail renders duplicate main image IDs');
checkCms(substr_count($itemViewSource, 'id="imageModal"') === 1, 'Product detail renders duplicate image modal IDs');
checkCms(substr_count($itemViewSource, 'id="carouselExampleControls"') === 1, 'Product detail renders duplicate carousel IDs');
checkCms(!preg_match('/\bdata-(?:toggle|target|dismiss|slide|ride|interval)=/', $itemViewSource), 'Product detail keeps Bootstrap 4 controls in its Bootstrap 5 layout');

$imageTemplates = [
	'application/layouts/scripts/site.phtml',
	'application/modules/shops/views/helpers/RenderCategory.php',
	'application/modules/shops/views/helpers/Slide.php',
	'application/modules/shops/views/scripts/page/blocks/hero.phtml',
	'application/modules/shops/views/scripts/page/blocks/image_text.phtml',
	'application/modules/shops/views/scripts/page/blocks/card.phtml',
	'application/modules/shops/views/scripts/category/index.phtml',
	'application/modules/shops/views/scripts/item/index.phtml',
	'application/modules/shops/views/scripts/inquiry/index.phtml',
];
foreach ($imageTemplates as $template) {
	checkCms(str_contains(file_get_contents($root . '/' . $template), 'SiteImage('), 'Public image template bypasses the shared renderer: ' . $template);
}
$mediaConfig = file_get_contents($root . '/library/MediaManager/config/config.php');
checkCms(str_contains($mediaConfig, "'relative_image_creation'                 => true")
	&& str_contains($mediaConfig, "array( '300/', '500/', '800/', '1000/' )"), 'Managed media uploads no longer create the fixed responsive variants');
$pageRenderer = file_get_contents($root . '/application/modules/shops/views/helpers/RenderPageBlocks.php');
$heroTemplate = file_get_contents($root . '/application/modules/shops/views/scripts/page/blocks/hero.phtml');
$shopCss = file_get_contents($root . '/css/shop.css');
$siteLayoutSource = file_get_contents($root . '/application/layouts/scripts/site.phtml');
checkCms(str_contains($pageRenderer, "in_array(\$type, ['hero', 'image_text'], true) && \$html === ''")
	&& str_contains($heroTemplate, "'fetchpriority' => \$priorityImage ? 'high' : ''"), 'CMS images can prioritize more than the first visible media block');
checkCms(str_contains($shopCss, '.main-image-wrapper {') && str_contains($shopCss, 'aspect-ratio: 4 / 3;'), 'Product media does not reserve a responsive aspect ratio');
$categoryRenderer = file_get_contents($root . '/application/modules/shops/views/helpers/RenderCategory.php');
$categoryView = file_get_contents($root . '/application/modules/shops/views/scripts/category/index.phtml');
checkCms(str_contains($categoryRenderer, 'dw-category-card__media') && str_contains($categoryRenderer, 'dw-category-card__image'), 'Category cards do not use their dedicated responsive image area');
checkCms(str_contains($categoryView, 'dw-category-carousel') && str_contains($categoryView, 'dw-category-carousel__image'), 'Category detail images do not use their dedicated responsive carousel area');
checkCms(str_contains($shopCss, '.dw-category-card__media {') && str_contains($shopCss, '.dw-category-carousel .carousel-inner {'), 'Category image dimensions are not scoped to category views');
checkCms(!str_contains($shopCss, '#subcategories .card-img-top'), 'Legacy category image spacing still targets the generic Bootstrap image class');
checkCms(str_contains($categoryView, 'dw-product-list__thumbnail')
	&& str_contains($categoryView, 'dw-product-list__thumbnail-image')
	&& str_contains($categoryView, "'sizes' => '80px'")
	&& !str_contains($categoryView, "'style' => 'width: 100%;'"), 'Product list thumbnails do not use their dedicated responsive image area');
checkCms(str_contains($shopCss, '.dw-product-list__thumbnail-image {')
	&& str_contains($shopCss, 'object-fit: contain;'), 'Product list thumbnail dimensions are not scoped to the list component');
checkCms((bool)preg_match('/\.dw-site-card__media\s*\{[^}]*aspect-ratio:\s*4\s*\/\s*3;[^}]*\}/s', $shopCss)
	&& (bool)preg_match('/\.dw-site-card__media img\s*\{[^}]*height:\s*100%;[^}]*object-fit:\s*cover;[^}]*\}/s', $shopCss), 'CMS card images do not fill a dedicated 4:3 media area');
$categoryImageView = new CmsCategoryImageView();
$categoryImageView->images = ['categories' => [5 => [['type' => 'image', 'url' => 'missing.jpg', 'title' => 'Image title']]]];
$categoryRendererHelper = new Zend_View_Helper_RenderCategory();
$categoryRendererHelper->setView($categoryImageView);
$missingCategoryImage = $categoryRendererHelper->RenderCategory(['id' => 5, 'title' => 'Category', 'subtitle' => 'Subtitle']);
checkCms(!str_contains($missingCategoryImage, 'dw-category-card__media') && !str_contains($missingCategoryImage, 'category-text') && str_contains($missingCategoryImage, 'Category'), 'A missing category image leaves an orphaned media link or overlay');
$categoryImageView->imageHtml = '<img src="/media/category/available.jpg" alt="Image title">';
$availableCategoryImage = $categoryRendererHelper->RenderCategory(['id' => 5, 'title' => 'Category', 'subtitle' => 'Subtitle']);
checkCms(str_contains($availableCategoryImage, 'dw-category-card__media') && str_contains($availableCategoryImage, 'category-text'), 'A renderable category image lost its media link or overlay');
checkCms(!str_contains($siteLayoutSource, 'as="image"'), 'Public layout preloads an image without a page-specific responsive source');
$publicSources = '';
foreach (array_merge([$root . '/application/layouts/scripts/site.phtml', $root . '/js/shops.js', $root . '/css/shop.css'], glob($root . '/application/modules/shops/views/scripts/*/*.phtml'), glob($root . '/application/modules/shops/views/helpers/*.php'), glob($root . '/application/modules/shops/forms/*.php')) as $publicFile) {
	if (!str_ends_with($publicFile, '/order/view.phtml')) $publicSources .= file_get_contents($publicFile);
}
checkCms(!preg_match('/\bdata-(?:toggle|target|dismiss|slide|slide-to|ride|interval|parent)=|\b(?:sr-only|jumbotron|input-group-append|input-group-prepend|btn-block|badge-danger|navbar-light|ml-auto|mr-2)\b|\.(?:collapse|carousel|tab|modal)\(\'/', $publicSources), 'Public pages keep Bootstrap 4 markup or jQuery component calls');
checkCms(substr_count($siteLayoutSource, '/library/jQuery/jquery-4.1.0.min.js') === 2 && !str_contains($siteLayoutSource, 'jquery-3.') && !str_contains($siteLayoutSource, 'jquery-migrate'), 'Public layout does not use the local jQuery 4.1.0 exclusively');
checkCms(substr_count($siteLayoutSource, '/library/Bootstrap/bootstrap-5.3.9.min.css') === 2
	&& substr_count($siteLayoutSource, '/library/Bootstrap/bootstrap-5.3.9.bundle.min.js') === 2
	&& !preg_match('/https?:\/\/|bootstrap@|integrity=/', $siteLayoutSource), 'Public layout does not use the local Bootstrap 5.3.9 exclusively');
$bootstrapManifest = json_decode(file_get_contents($root . '/library/Bootstrap/sources.json'), true);
foreach ($bootstrapManifest['packages'][0]['files'] as $bootstrapFile) {
	checkCms(hash_file('sha256', $root . '/' . $bootstrapFile['file']) === $bootstrapFile['sha256'], 'Bootstrap file does not match its recorded source: ' . $bootstrapFile['file']);
}
checkCms(substr_count($siteLayoutSource, '<script src=') === 2
	&& substr_count($siteLayoutSource, 'src="<?php echo $this->baseUrl(); ?>/js/shops.js') === 1, 'Public layout loads duplicate JavaScript libraries');
checkCms(str_contains($siteLayoutSource, "substr(hash_file('sha256', \$file), 0, 12)"), 'Local public assets lack content-derived version URLs');
checkCms(substr_count($siteLayoutSource, '$assetVersion(') === 6, 'Not all local public layout assets use content-derived version URLs');
checkCms(strpos($siteLayoutSource, 'jquery-4.1.0.min.js') < strpos($siteLayoutSource, 'bootstrap-5.3.9.bundle.min.js')
	&& strpos($siteLayoutSource, 'bootstrap-5.3.9.bundle.min.js') < strpos($siteLayoutSource, '/js/shops.js'), 'Public script dependency order is invalid');
checkCms(substr_count($shopCss, '.dw-site-header {') === 1 && !preg_match('/^header(?:\.home)?\s*\{/m', $shopCss), 'Public stylesheet retains duplicate generic header rules');

$menuSource = file_get_contents($root . '/application/modules/shops/views/helpers/RenderMenuItems.php');
$categoryNavigationSource = file_get_contents($root . '/application/modules/shops/views/helpers/RenderCategoryNavigation.php');
$subCategorySource = file_get_contents($root . '/application/modules/shops/views/helpers/RenderSubCategory.php');
$slideSource = file_get_contents($root . '/application/modules/shops/views/helpers/Slide.php');
$shopJsSource = file_get_contents($root . '/js/shops.js');
$searchViewSource = file_get_contents($root . '/application/modules/shops/views/scripts/search/index.phtml');
checkCms(substr_count($siteLayoutSource, '<main id="main-content"') === 1 && !str_contains($searchViewSource, '<main'), 'Public pages do not have exactly one template-owned main landmark');
checkCms(str_contains($siteLayoutSource, 'class="dw-skip-link"') && str_contains($siteLayoutSource, 'aria-label="<?php echo $this->translate(\'SHOPS_MAIN_NAVIGATION\')'), 'Public layout lacks its skip link or labelled main navigation');
checkCms(str_contains($siteLayoutSource, "translate('SHOPS_FOOTER_NAVIGATION')"), 'Footer navigation is not labelled');
checkCms(str_contains($menuSource, 'dw-mega-toggle" type="button" data-mega-toggle aria-expanded="false" aria-controls=')
	&& str_contains($menuSource, 'class="dw-mega-menu" id=') && str_contains($menuSource, ' hidden><div'), 'Mega-menu controls are not connected to hidden panels');
checkCms(!str_contains($categoryNavigationSource, 'href="#"') && str_contains($categoryNavigationSource, 'dw-submenu-toggle--root'), 'Category fallback still uses a placeholder link');
checkCms(str_contains($categoryNavigationSource, 'aria-controls=') && str_contains($subCategorySource, 'aria-controls='), 'Category submenu buttons lack controlled panel references');
checkCms(str_contains($slideSource, 'data-carousel-toggle') && str_contains($slideSource, 'SHOPS_SLIDER_PAUSE') && str_contains($slideSource, 'SHOPS_SLIDER_PLAY'), 'Automatic slider lacks a pause control');
checkCms(str_contains($shopCss, '@media (prefers-reduced-motion: reduce)') && str_contains($shopCss, ':focus-visible'), 'Public CSS lacks reduced-motion or visible-focus handling');
checkCms(!str_contains($shopJsSource, '${item.title}') && !str_contains($shopJsSource, '${item.sku}')
	&& str_contains($shopJsSource, "$('<strong>', { class: 'product-title' }).text(item.title)")
	&& str_contains($shopJsSource, "$('<div>', { class: 'product-sku text-muted' }).text(item.sku)"), 'Cart response text is still interpolated as HTML');
checkCms(str_contains($shopJsSource, "trigger('focus')") && str_contains($shopJsSource, "event.key !== 'Escape'"), 'Navigation does not restore focus after Escape');
checkCms(!preg_match('/<button(?![^>]*\\btype=)/', $itemViewSource), 'Product detail contains a button without an explicit type');

// The block editor names website, page and parent block in the breadcrumbs and leads back to them.
require_once $root . '/application/views/helpers/Breadcrumbs.php';
$crumbView = new class extends Zend_View {
	public function translate($key) { return $key; }
	public function url(array $params = [], $name = null, $reset = false, $encode = true) { return '/' . implode('/', $params); }
};
Zend_Controller_Front::getInstance()->setRequest(new Zend_Controller_Request_Simple());
$crumbs = new Zend_View_Helper_Breadcrumbs();
$crumbs->setView($crumbView);
$crumbView->module = 'admin';
$crumbView->controller = 'pageblock';
$crumbView->action = 'edit';
$crumbView->breadcrumbTrail = [['label' => 'Site <b>', 'url' => '/admin/shop/edit/id/1'], ['label' => 'Home', 'url' => '/admin/page/edit/id/2?a=1&b=2'], ['label' => '']];
$crumbHtml = $crumbs->Breadcrumbs();
checkCms(str_contains($crumbHtml, '<a href="/admin/shop/edit/id/1">Site &lt;b&gt;</a>') && str_contains($crumbHtml, 'href="/admin/page/edit/id/2?a=1&amp;b=2">Home</a>')
	&& str_ends_with($crumbHtml, '<span aria-current="page">…</span>') && !str_contains($crumbHtml, 'PAGEBLOCK'), 'Block editor breadcrumbs lack the escaped website and page context');
// Without a context trail the path names the admin page as the admin navigation does, then the action.
$crumbView->breadcrumbTrail = null;
$crumbView->addHelperPath($root . '/application/views/helpers', 'Zend_View_Helper');
require_once $root . '/application/modules/admin/services/Navigation.php';
Zend_Registry::set('DEEC_Translate', new class { public function has(string $key): bool { return $key === 'EDIT'; } });
$crumbHtml = $crumbs->Breadcrumbs();
checkCms(str_ends_with($crumbHtml, '<span aria-hidden="true"> &raquo; </span><span aria-current="page">EDIT</span>') && !str_contains($crumbHtml, '…'), 'Breadcrumbs without a context trail changed');
$pageblockSource = file_get_contents($root . '/application/modules/admin/controllers/PageblockController.php');
checkCms(str_contains($pageblockSource, "'breadcrumbTrail' => \$trail") && str_contains($pageblockSource, "\$edit('page', \$pageId)") && str_contains($pageblockSource, "\$edit(\$this->getRequest()->getControllerName(), (int)\$parent['id'])"), 'Block editor no longer links back to its page and parent block');

// The gross price line names the applied rate in the site language instead of a fixed German text.
// Product lists (category, search) share the price partial.
foreach (['item/index', 'category/_price'] as $priceView) {
	$priceViewSource = file_get_contents($root . '/application/modules/shops/views/scripts/' . $priceView . '.phtml');
	checkCms(!str_contains($priceViewSource, 'inkl. MwSt.') && substr_count($priceViewSource, "translate('SHOPS_PRICE_INCL_TAX', [Zend_Locale_Format::toNumber(") === 2, 'Gross price line of the ' . $priceView . ' view is not translated');
}
foreach (['de_DE' => 'inkl. 19 % MwSt.', 'en_US' => 'incl. 19 % VAT'] as $priceLocale => $priceText) {
	$priceTexts = require $root . '/languages/' . $priceLocale . '/shops/shops.php';
	checkCms(vsprintf($priceTexts['SHOPS_PRICE_INCL_TAX'] ?? '', ['19']) === $priceText, 'Gross price text is missing for ' . $priceLocale);
}

// The cart is a page of its own with a heading and title; product pages show downloads only when there are some.
$cartViewSource = file_get_contents($root . '/application/modules/shops/views/scripts/cart/index.phtml');
checkCms(str_contains($cartViewSource, 'headTitle($this->translate(\'SHOPS_SHOPPING_CART\'))') && str_contains($cartViewSource, '<h1 class="text-center mb-4"><?php echo $this->translate(\'SHOPS_SHOPPING_CART\'); ?></h1>'), 'Cart page lacks its title or main heading');
checkCms(str_contains($itemViewSource, '<?php if ($this->downloads) : ?>' . "\n\t" . '<section id="downloads"'), 'Product page renders an empty downloads section');

echo 'PASS: ' . $checks . " CMS block, CTA, theme and 404 structure cases\n";
