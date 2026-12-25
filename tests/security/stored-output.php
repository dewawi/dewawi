<?php

if (PHP_SAPI !== 'cli') {
	http_response_code(404);
	exit;
}

// Run with: php tests/security/stored-output.php [output directory] (no database required).
// Renders the real shop and ERP templates with stored content as it may exist from before the parser-based sanitizer
// or from imports: rich text is sanitized on output, plain text is escaped, legitimate formatting stays visible.

error_reporting(E_ALL & ~E_DEPRECATED);
$root = dirname(__DIR__, 2);
define('BASE_PATH', $root);
define('APPLICATION_PATH', $root . '/application');
set_include_path($root . '/library' . PATH_SEPARATOR . get_include_path());
spl_autoload_register(static function(string $class): void {
	if ($path = stream_resolve_include_path(str_replace('_', '/', $class) . '.php')) require_once $path;
});
require_once $root . '/library/DEEC/Site/Context.php';
require_once $root . '/application/modules/shops/views/helpers/SiteMetadata.php';
require_once $root . '/application/modules/items/services/ProductCodes.php';
require_once $root . '/application/modules/mail/models/Inbox.php';

$checks = 0;
$failures = [];

function check(bool $condition, string $message): void
{
	global $checks, $failures;
	$checks++;
	if (!$condition) $failures[] = $message;
}

class StoredOutputView extends Zend_View
{
	public function __construct(string $root, string $module, ?DEEC_Site_Context $context = null)
	{
		parent::__construct();
		$this->siteContext = $context;
		$this->doctype('HTML5');
		$this->addHelperPath($root . '/application/views/helpers', 'Zend_View_Helper');
		// Shared partials and action helpers as the bootstrap adds them; the module's own scripts come first.
		$this->addScriptPath($root . '/application/views/scripts');
		Zend_Controller_Action_HelperBroker::addPath($root . '/application/controllers/helpers', 'Application_Controller_Action_Helper');
		$this->addBasePath($root . '/application/modules/' . $module . '/views', ucfirst($module) . '_View');
	}

	// Short readable labels instead of message ids keep the screenshots representative.
	// The related information formats stored names into its texts: keep a placeholder so they appear.
	public function translate($messageId) { return ucfirst(strtolower(substr((string)strrchr('_' . $messageId, '_'), 1))) . (str_starts_with((string)$messageId, 'DOCUMENT_CONTEXT_') ? ' %s' : ''); }
	public function url(array $options = [], $name = null, $reset = false, $encode = true): string { return '/' . implode('/', array_map('rawurlencode', array_map('strval', $options))); }
	public function baseUrl($path = null): string { return (string)$path; }
	public function SlugUrl($controller, $entityId): string { return '/' . $controller . '/' . (int)$entityId; }
	public function PageByType($type) { return null; }
	public function ContactForm($subject = null): string { return '<form class="contact-fixture"></form>'; }
	public function SiteImage(string $source, string $alt = '', array $options = []): string { return ''; }
	public function Slide($images = []): string { return ''; }
	public function TinyMCE(): string { return ''; }
	public function FileManager(): string { return ''; }
	public function EmailMessages(): string { return ''; }
	public function Messages(): string { return ''; }
	public function Pagination(): string { return ''; }
	public function ToolbarBottom(): string { return ''; }
}

// Stored rich text: S1-09 results of the former regex sanitizer and other markup that may exist in old records.
$storedHtml = '<h2 style="text-align: center;">Leise &amp; effizient</h2><p><strong>Fett</strong> <a href="/kontakt">Kontakt</a></p>'
	. '<a href="&#106avascript:alert(\'xss-href\')">a</a><p title="a" onmouseover="alert(\'xss-handler\')">t</p>'
	. '<img src="x" onerror="alert(\'xss-img\')"><script>alert(\'xss-script\')</script><svg onload="alert(\'xss-svg\')"></svg>'
	. '<iframe srcdoc="&lt;script&gt;alert(\'xss-frame\')&lt;/script&gt;"></iframe><style>body{display:none}</style>';
$richExpected = '<h2 style="text-align: center">Leise &amp; effizient</h2><p><strong>Fett</strong> <a href="/kontakt">Kontakt</a></p>';
// Plain text from forms without tag filtering, imports or public checkout data.
$storedText = "Zeile 1\nR&D <b>Profi</b> \"Zitat\" <img src=x onerror=alert('xss-text')><script>alert('xss-text2')</script>";
$textExpected = "Zeile 1<br />\nR&amp;D &lt;b&gt;Profi&lt;/b&gt;";
// Product and position descriptions may hold HTML from imports: line breaks and formatting stay, active content goes.
$descriptionExpected = "Zeile 1<br>\nR&amp;D <b>Profi</b> \"Zitat\"";

/** Problems a browser would execute or load; payload markers start with "xss". */
function activeContent(string $html): array
{
	$problems = [];
	$document = new DOMDocument();
	libxml_use_internal_errors(true);
	$document->loadHTML('<?xml encoding="utf-8"?>' . $html, LIBXML_NONET);
	libxml_clear_errors();
	foreach ($document->getElementsByTagName('*') as $element) {
		$name = strtolower($element->nodeName);
		if (in_array($name, ['script', 'svg', 'iframe', 'object', 'embed', 'math', 'style'], true) && str_contains($element->textContent . $document->saveHTML($element), 'xss')) $problems[] = "element $name";
		foreach ($element->attributes as $attribute) {
			$value = $attribute->value;
			if (str_starts_with(strtolower($attribute->name), 'on') && str_contains($value, 'xss')) $problems[] = "handler {$attribute->name} on $name";
			if (in_array($attribute->name, ['href', 'src', 'action', 'formaction', 'srcdoc'], true) && preg_match('~^[\x00-\x20]*(?:j\s*a\s*v\s*a\s*s\s*c\s*r\s*i\s*p\s*t|data|vbscript)\s*:|xss~i', $value)) $problems[] = "url {$attribute->name}=$value";
		}
	}
	return $problems;
}

$pages = [];
$render = static function(string $name, string $html, string $stylesheet) use (&$pages): string {
	$pages[$name] = ['html' => $html, 'stylesheet' => $stylesheet];
	check(activeContent($html) === [], "$name renders active stored content: " . implode(', ', activeContent($html)));
	return $html;
};

// Public shop: product, category, tag, CMS page, home page and the shop layout.
$context = new DEEC_Site_Context(['title' => 'Shop', 'url' => 'https://shop.example.test', 'language' => 'de_DE'], [], ['cart', 'inquiry', 'contact']);
$shop = new StoredOutputView($root, 'shops', $context);
$shop->addHelperPath($root . '/application/modules/shops/views/helpers', 'Zend_View_Helper');
$prices = ['raw' => 10, 'rawtax' => 11.9, 'rawspecialprice' => 0, 'rawspecialpricetax' => 0, 'formatted' => '10,00 €', 'formattedtax' => '11,90 €', 'formattedspecialprice' => '', 'formattedspecialpricetax' => '', 'taxrate' => 19.0, 'onRequest' => false, 'orderable' => true, 'currency' => 'EUR'];
Zend_Registry::set('Zend_Locale', new Zend_Locale('de_DE'));
$item = ['id' => 7, 'title' => 'Pumpe <X>', 'sku' => 'P-1', 'gtin' => '4006381333931', 'manufacturersku' => '</script><script>alert(3)</script>', 'manufacturerid' => 0, 'downloads' => '', 'description' => $storedText, 'shopdescription' => $storedHtml, 'shopdescriptionshort' => $storedHtml, 'shopdescriptionmini' => $storedHtml];
$attributeSets = [['title' => "Technik <img src=x onerror=alert('xss-set')>", 'attributes' => [['title' => 'Spannung <V>', 'description' => "230 V <script>alert('xss-attribute')</script> 2 m&sup2;"]]]];
$optionSets = [['title' => "Optionen <svg onload=alert('xss-optionset')>", 'options' => [['title' => "Kabel \"5 m\"", 'description' => "<img src=x onerror=alert('xss-option')> inkl. Stecker"]]]];
// Brand and series are stored names; the structured data carries them too, so they hold markup without the xss marker.
$labels = ['brand' => 'Marke <img src=x onerror=alert(1)>', 'series' => 'Serie <svg onload=alert(2)>'];
// Related items and trade identifiers are stored names and codes as well.
$related = ['accessory' => [['title' => 'Zubehör <img src=x onerror=alert(4)>', 'path' => 'zubehoer"><script>alert(5)</script>']]];
$shop->assign(['related' => $related, 'labels' => $labels, 'phaseOutUntil' => null, 'item' => $item, 'prices' => $prices, 'images' => [], 'attributeSets' => $attributeSets, 'optionSets' => $optionSets, 'albisPrice' => null, 'imagePath' => '7/0/7', 'manufacturers' => [], 'categoryImages' => [], 'parentCategoryImages' => []]);
$html = $render('shop item', $shop->render('item/index.phtml'), 'css/shop.css');
check(str_contains($html, $richExpected), 'Product description lost its formatting');
check(str_contains($html, 'Spannung &lt;V&gt;') && str_contains($html, 'Kabel &quot;5 m&quot;') && str_contains($html, 'Technik &lt;img'), 'Product attributes and options are not shown as text');
check(str_contains($html, '2 m&sup2;') && !str_contains($html, '&amp;sup2;'), 'Character references in product attributes became visible');
check(str_contains($html, '"mpn":"\\u003C/script\\u003E\\u003Cscript\\u003Ealert(3)\\u003C/script\\u003E"') && str_contains($html, '"gtin":"4006381333931"') && !str_contains($html, '<script>alert(3)'), 'Product identifiers leave the structured data');
check(str_contains($html, 'Zubehör &lt;img src=x onerror=alert(4)&gt;') && str_contains($html, 'zubehoer&quot;&gt;&lt;script&gt;') && !str_contains($html, '<script>alert(5)'), 'Related items are not shown as text');
check(str_contains($html, 'Marke &lt;img src=x onerror=alert(1)&gt;') && str_contains($html, 'Serie &lt;svg onload=alert(2)&gt;') && !str_contains($html, '<img src=x') && !str_contains($html, '<svg onload'), 'Brand and series are not shown as text');
$shop->item = $item + ['shopdescription' => ''];
$shop->item['shopdescription'] = '';
$html = $render('shop item plain', $shop->render('item/index.phtml'), 'css/shop.css');
check(str_contains($html, $descriptionExpected), 'Product without shop description lost the line breaks or formatting of its description');

$category = ['id' => 3, 'parentid' => 0, 'title' => 'Kühlung', 'subtitle' => '', 'metatitle' => '', 'metadescription' => '', 'header' => $storedHtml, 'shortdescription' => $storedHtml, 'description' => $storedHtml, 'footer' => $storedHtml];
$categoryItem = (object)['id' => 8, 'title' => 'Kältemaschine', 'sku' => 'K-1', 'description' => $storedText, 'shopdescription' => '', 'shopdescriptionshort' => $storedHtml, 'downloads' => ''];
$plainItem = (object)['id' => 9, 'title' => 'Ventil', 'sku' => 'V-1', 'description' => $storedText, 'shopdescription' => '', 'shopdescriptionshort' => '', 'downloads' => ''];
$shop->assign(['category' => $category, 'categories' => [3 => $category + ['minidescription' => $storedHtml], 4 => ['id' => 4, 'parentid' => 3, 'title' => 'Sub', 'subtitle' => '', 'minidescription' => $storedHtml]], 'items' => [$categoryItem, $plainItem],
	'prices' => [8 => $prices, 9 => $prices], 'attributeSets' => [8 => $attributeSets], 'optionSets' => [8 => $optionSets], 'images' => ['categories' => [], 'items' => []], 'tagEntities' => [], 'categoryPagination' => null]);
$html = $render('shop category', $shop->render('category/index.phtml'), 'css/shop.css');
check(substr_count($html, $richExpected) >= 4, 'Category texts lost their formatting');
check(str_contains($html, $descriptionExpected) && str_contains($html, 'Spannung &lt;V&gt;') && str_contains($html, '2 m&sup2;'), 'Category product texts are not shown as text and formatting');

$shop->assign(['tag' => ['id' => 5, 'title' => 'Tag', 'header' => $storedHtml, 'description' => $storedHtml, 'footer' => $storedHtml], 'tagEntities' => [['entityid' => 3]]]);
$html = $render('shop tag', $shop->render('tag/index.phtml'), 'css/shop.css');
check(substr_count($html, $richExpected) === 4 && str_contains($html, '<div class="card-text">' . $richExpected), 'Tag texts or category cards lost their formatting');

$shop->assign(['page' => ['id' => 6, 'parentid' => 0, 'title' => 'Seite', 'metatitle' => '', 'metadescription' => '', 'content' => $storedHtml], 'pageblocks' => [], 'categories' => [], 'shop' => ['contact' => $storedHtml]]);
$check = $render('shop page', $shop->render('page/index.phtml'), 'css/shop.css');
check(str_contains($check, $richExpected), 'CMS page lost its formatting');
$html = $render('shop home', $shop->render('index/index.phtml'), 'css/shop.css');
check(str_contains($html, $richExpected), 'Home page lost its formatting');
$html = $shop->partial('page/blocks/contact.phtml', ['data' => ['title' => 'Kontakt'], 'shop' => ['contact' => $storedHtml], 'siteContext' => $context, 'contact' => true]);
$render('shop contact block', $html, 'css/shop.css');
check(str_contains($html, $richExpected), 'Contact block lost the shop contact formatting');

$layout = new Zend_Layout(['layoutPath' => $root . '/application/layouts/scripts']);
$layout->setView($shop);
$shop->getHelper('layout')->setLayout($layout);
$layout->content = '<p>Inhalt</p>';
// Without the cart feature the layout needs no session cart; the inquiry feature shows the shop contact.
$shop->siteContext = new DEEC_Site_Context(['title' => 'Shop', 'url' => 'https://shop.example.test', 'language' => 'de_DE'], [], ['inquiry']);
$shop->assign(['controller' => 'category', 'action' => 'index', 'category' => $category, 'categories' => [], 'menus' => [], 'menuitems' => [], 'canonicalPath' => '/kuehlung',
	'shop' => ['title' => 'Shop', 'logo' => '', 'copyright' => '&copy; 2026 Firma <a href="/impressum">Impressum</a><img src=x onerror=alert(\'xss-copyright\')>', 'footer' => $storedHtml, 'contact' => $storedHtml, 'analytics' => '']]);
$html = $render('shop layout', $layout->render('site'), 'css/shop.css');
check(str_contains($html, '© 2026 Firma <a href="/impressum">Impressum</a>') && substr_count($html, $richExpected) >= 2, 'Shop footer, copyright or contact lost their formatting');

// ERP: tasks, processes, email history, legacy logs and the contact data of documents.
// The related information of a process (Application_Service_DocumentContext) with markup in every stored text it shows.
$mark = static fn(string $name) => "<svg onload=alert('xss-ctx-$name')>";
Zend_Registry::set('Zend_Locale', new Zend_Locale('de_DE'));
Zend_Registry::set('Zend_Currency', new Zend_Currency(['locale' => 'de_DE', 'precision' => 2]));
$context = ['failed' => false, 'empty' => false, 'today' => '2026-12-13', 'unresolved' => [['type' => 'invoice', 'number' => 79999, 'state' => 'missing']],
	'contact' => ['id' => 1, 'number' => 1000, 'name' => $mark('contact'), 'action' => 'view'], 'process' => ['id' => 1, 'title' => $mark('process'), 'action' => 'view'],
	'documents' => ['quote' => ['total' => 1, 'active' => 1, 'rows' => [['id' => 1, 'number' => 41001, 'date' => '2026-12-01', 'title' => $mark('doc'), 'state' => 105, 'completed' => 1,
		'cancelled' => false, 'total' => '1.19', 'currency' => 'EUR', 'type' => 'quote', 'module' => 'sales', 'controller' => 'quote', 'draft' => false, 'action' => 'view', 'current' => false]]]],
	'tasks' => ['total' => 1, 'due' => 0, 'rows' => [['id' => 1, 'title' => $mark('task'), 'duedate' => '2026-12-30', 'module' => 'tasks', 'controller' => 'task', 'action' => 'view',
		'responsiblename' => $mark('responsible'), 'due' => 'future']]],
	// Two items, so the entries name theirs; per item the stock, and orders without planning (one still a draft).
	'stock' => ['total' => 2, 'rows' => [['id' => 1, 'type' => 'reservation', 'itemid' => 1, 'warehouseid' => 1, 'quantity' => 2, 'fulfilled' => 0, 'planningdate' => '2026-12-30', 'dateconfirmed' => 0,
		'status' => 'planned', 'referencemodule' => 'sales', 'referencetype' => 'salesorder', 'referenceid' => 1, 'referencepositionid' => 0, 'number' => 51001, 'sku' => $mark('sku'), 'itemtitle' => $mark('item'),
		'warehouse' => $mark('warehouse'), 'module' => 'items', 'controller' => 'stockplanning', 'action' => 'view', 'remaining' => 2, 'partial' => false, 'availability' => ['shortage' => 1, 'earliestDate' => null]],
		['id' => 2, 'type' => 'incoming', 'itemid' => 2, 'warehouseid' => 1, 'quantity' => 3, 'fulfilled' => 1, 'planningdate' => '2026-12-28', 'dateconfirmed' => 1, 'status' => 'planned',
		'referencemodule' => 'purchases', 'referencetype' => 'purchaseorder', 'referenceid' => 2, 'referencepositionid' => 0, 'number' => 95001, 'sku' => $mark('receiptsku'), 'itemtitle' => $mark('receiptitem'),
		'warehouse' => $mark('warehouse'), 'module' => 'items', 'controller' => 'stockplanning', 'action' => 'view', 'remaining' => 2, 'partial' => true, 'availability' => null]],
		'items' => [['itemid' => 1, 'warehouseid' => 1, 'sku' => $mark('stocksku'), 'itemtitle' => $mark('stockitem'), 'warehouse' => $mark('stockwarehouse'), 'requested' => 2.0, 'date' => '2026-12-30',
		'physical' => 1.0, 'reserved' => 2.0, 'free' => -1.0, 'incoming_planned' => 1.0, 'incoming_confirmed' => 2.0, 'incoming_partial' => 1.0, 'shortage' => 1.0, 'earliestDate' => '2027-01-04']],
		'unplanned' => ['sales:salesorder' => [3 => 51009], 'purchases:purchaseorder' => [4 => 0]]],
	'delivery' => ['total' => 2, 'unassigned' => 0, 'orders' => [['id' => 1, 'number' => 51001, 'action' => 'view', 'module' => 'sales', 'controller' => 'salesorder', 'current' => false, 'notes' => 1, 'drafts' => 0, 'reasons' => [],
		'status' => 'partial', 'more' => 0, 'items' => [['itemid' => 1, 'sku' => $mark('deliverysku'), 'title' => $mark('deliverytitle'), 'uom' => $mark('deliveryuom'), 'ordered' => 2.0, 'delivered' => 1.0,
		'returned' => 1.0, 'open' => 1.0, 'over' => 0.0]]], ['id' => 2, 'number' => 51002, 'action' => 'view', 'module' => 'sales', 'controller' => 'salesorder', 'current' => true, 'notes' => 0, 'drafts' => 1,
		'reasons' => ['noitem', "<svg onload=alert('xss-ctx-reason')>"], 'status' => 'unclear', 'more' => 0, 'items' => []]]],
	'matters' => ['total' => 2, 'origin' => 'process:1', 'rows' => [['id' => 2, 'subject' => $mark('mattersubject'), 'fromname' => $mark('mattersender'), 'fromaddress' => 'a@example.test',
		'receivedutc' => '2026-12-13 08:00:00', 'mailbox' => $mark('mailbox'), 'rank' => 'due', 'deadline' => '2026-12-14', 'followup' => null, 'need' => 'waiting', 'waitingon' => 'customer', 'worker' => $mark('worker')],
		['id' => 3, 'subject' => '', 'fromname' => '', 'fromaddress' => $mark('matteraddress'), 'receivedutc' => '2026-12-13 07:00:00', 'mailbox' => 'Info', 'rank' => "x\"><svg onload=alert('xss-ctx-rank')>",
		'deadline' => null, 'followup' => null, 'need' => null, 'waitingon' => null, 'worker' => null]]],
	// Open emails of the other records of the case: counts and ranks only, the process by its stored title.
	'casematters' => ['total' => 3, 'rows' => [['type' => 'process', 'id' => 1, 'title' => $mark('caseprocess'), 'module' => 'processes', 'controller' => 'process', 'action' => 'view', 'open' => 1, 'rank' => 'work'],
		['type' => 'quote', 'id' => 1, 'number' => 41001, 'module' => 'sales', 'controller' => 'quote', 'action' => 'view', 'open' => 2, 'rank' => 'reply']]],
	'messages' => ['total' => 2, 'origin' => 'process:1', 'rows' => [['source' => 'sent', 'subject' => $mark('subject'), 'messagesent' => '2026-12-13 10:00:00', 'recipient' => $mark('recipient')],
		['source' => 'mailbox', 'id' => 1, 'subject' => $mark('mailsubject'), 'receivedutc' => '2026-12-13 09:00:00', 'direction' => 'in', 'fromname' => $mark('sender'), 'fromaddress' => 'a@example.test']]]];
$positions = [['id' => 1, 'sku' => '<b>S</b>', 'title' => "Titel <img src=x onerror=alert('xss-pos')>", 'description' => $storedText, 'price' => '1,00', 'quantity' => '2', 'uom' => 'Stk']];
// The task view renders the read-only task form (DEEC_Form escapes its values; tests/processes/context-http.py).
foreach (['processes' => ['process', 'process/view.phtml']] as $module => [$key, $template]) {
	$view = new StoredOutputView($root, $module);
	$record = ['title' => 'Vorgang', $key . 'id' => 1, 'contactid' => '1000', 'billingcountry' => 'DE', 'shippingcountry' => 'DE', 'vatin' => "DE<script>alert('xss-vatin')</script>", $key . 'date' => '2026-12-13', 'deliverydate' => '', 'paymentmethod' => 'Rechnung',
		'shippingmethod' => '', 'header' => $storedHtml, 'footer' => $storedHtml, 'info' => $storedText, 'billingname1' => "Kunde <img src=x onerror=alert('xss-name')>", 'billingname2' => 'R&D', 'billingdepartment' => '',
		'billingstreet' => '', 'billingpostcode' => '', 'billingcity' => '', 'shippingname1' => '', 'shippingname2' => '', 'shippingdepartment' => '', 'shippingstreet' => '', 'shippingpostcode' => '',
		'shippingcity' => '', 'shippingphone' => "<svg onload=alert('xss-phone')>", 'subtotal' => '1,00', 'taxes' => '0,19', 'total' => '1,19'];
	// Every address and document field holds markup that must stay text.
	foreach (['vatin', 'paymentmethod', 'shippingmethod', 'deliverydate', 'billingname2', 'billingdepartment', 'billingstreet', 'billingpostcode', 'billingcity', 'shippingname1', 'shippingname2', 'shippingdepartment',
		'shippingstreet', 'shippingpostcode', 'shippingcity', 'subtotal', 'taxes', 'total'] as $field) $record[$field] = "$field <img src=x onerror=alert('xss-$field')>";
	$view->assign([$key => $record, 'contact' => ['id' => 1], 'positions' => $positions, 'activeTab' => 'overview', 'context' => $module === 'processes' ? $context : null]);
	$html = $render($module . ' view', $view->render($template), 'css/ui.css');
	check(substr_count($html, $richExpected) === 2, ucfirst($module) . ' header and footer lost their formatting');
	if ($module === 'processes') {
		foreach (['doc', 'task', 'responsible', 'sku', 'item', 'warehouse', 'subject', 'recipient', 'mailsubject', 'sender', 'contact', 'mattersubject', 'mattersender', 'matteraddress', 'mailbox', 'worker', 'deliverysku', 'deliverytitle', 'deliveryuom', 'process', 'receiptsku', 'receiptitem', 'stocksku', 'stockitem', 'stockwarehouse', 'caseprocess'] as $name)
			check(str_contains($html, 'xss-ctx-' . $name) && !str_contains($html, "<svg onload=alert('xss-ctx-" . $name), "Process context does not escape its $name");
		check(!str_contains($html, 'xss-ctx-rank') && substr_count($html, 'data-mail-rank="due"') === 1, 'Process context shows an open email rank it does not know');
		check(substr_count($html, 'data-document-context-section="casematters"') === 1 && substr_count($html, 'data-mail-rank="reply"') === 1 && substr_count($html, 'data-mail-rank="work"') === 1, 'Process context lost the open emails of the case');
		check(substr_count($html, 'data-stock-item="1:1"') === 1 && preg_match('~data-document-context-stock="unplanned">[^<]*\b51009\b[^<]*</p>~', $html), 'Process context lost its stock per item or the orders without planning');
		check(!str_contains($html, 'xss-ctx-reason') && substr_count($html, 'data-delivery-status=') === 2, 'Process context shows a delivery reason it does not know');
	}
	check(str_contains($html, $textExpected) && str_contains($html, 'Kunde &lt;img') && str_contains($html, 'Titel &lt;img') && str_contains($html, $descriptionExpected)
		&& substr_count($html, ' &lt;img src=x onerror=alert(') === 21, ucfirst($module) . ' plain fields are not escaped');
}

$view = new StoredOutputView($root, 'contacts');
$email = '<table style="border-collapse: collapse;" border="1" cellpadding="4"><tbody><tr><td valign="top">Pumpe &amp; Zubehör</td><td align="right">2</td></tr></tbody></table>'
	. '<p style="font-family: Arial, sans-serif;">Mit freundlichen Grüßen<br><img src="https://www.example.test/media/header/logo.png" alt="Firma" width="120"></p>';
$view->assign(['controller' => 'quote"><script>alert(\'xss-controller\')</script>', 'module' => 'sales', 'users' => [42 => 'Anna <A>'], 'toolbar' => null, 'emailmessages' => [
	['id' => 1, 'contactid' => 1000, 'recipient' => 'kunde@example.test', 'subject' => 'Angebot <1>', 'body' => $storedHtml . $email . '<style>.dw-table{display:none}</style>', 'attachment' => '', 'storedattachments' => [], 'messagesent' => '2026-12-13 10:00:00', 'messagesentby' => 42, 'accesstime' => '', 'response' => '', 'deliverystatus' => ''],
]]);
$html = $render('email history', $view->render('email/index.phtml'), 'css/ui.css');
check(str_contains($html, $richExpected) && str_contains($html, '<td valign="top">Pumpe &amp; Zubehör</td>') && str_contains($html, 'src="https://www.example.test/media/header/logo.png"') && str_contains($html, 'style="font-family: Arial, sans-serif"'), 'Email history lost formatting, tables or signature images');
check(!str_contains($html, 'display:none') && str_contains($html, 'Angebot &lt;1&gt;'), 'Email history leaks stored styles or unescaped subjects');

foreach (['ebay'] as $module) {
	$view = new StoredOutputView($root, $module);
	$view->logs = "2026-12-13 Fehler <img src=x onerror=alert('xss-log')> & Ende\n";
	$html = $render($module . ' log', $view->render('log/index.phtml'), 'css/ui.css');
	check(str_contains($html, '<pre>2026-12-13 Fehler &lt;img src=x onerror=alert(') && str_contains($html, ')&gt; &amp; Ende' . "\n</pre>"), ucfirst($module) . ' log is not shown as text');
}

foreach (['sales', 'purchases'] as $module) {
	// Both modules define the same helper class; each is loaded under its own name.
	$class = ucfirst($module) . 'ContactDataFixture';
	eval('?>' . str_replace('class Zend_View_Helper_ContactData ', "class $class ", file_get_contents($root . "/application/modules/$module/views/helpers/ContactData.php")));
	$view = new StoredOutputView($root, $module);
	$view->contact = ['phone' => [['id' => 1, 'phone' => "+49 <img src=x onerror=alert('xss-phone')>"]], 'email' => [['id' => 2, 'email' => 'a&b@example.test']], 'internet' => [['id' => 3, 'internet' => '"><script>alert(\'xss-web\')</script>']]];
	$helper = new $class();
	$helper->setView($view);
	ob_start();
	$helper->ContactData();
	$html = $render($module . ' contact data', ob_get_clean(), 'css/ui.css');
	check(str_contains($html, '+49 &lt;img') && str_contains($html, 'a&amp;b@example.test'), ucfirst($module) . ' contact data is not shown as text');
}

if (isset($argv[1])) file_put_contents($argv[1] . '/pages.json', json_encode($pages, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE));
foreach ($failures as $failure) fwrite(STDERR, "FAIL: $failure\n");
if ($failures) {
	fwrite(STDERR, count($failures) . " of $checks stored output checks failed\n");
	exit(1);
}
echo 'PASS: ' . $checks . ' stored output checks (' . count($pages) . " shop and ERP renderings)\n";
