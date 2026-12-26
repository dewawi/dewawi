<?php

if (PHP_SAPI !== 'cli') {
	http_response_code(404);
	exit;
}

// Run with: php tests/site/search.php (no database required).

error_reporting(E_ALL & ~E_DEPRECATED);
$root = dirname(__DIR__, 2);
set_include_path($root . '/library' . PATH_SEPARATOR . get_include_path());
spl_autoload_register(static function(string $class): void {
	if ($path = stream_resolve_include_path(str_replace('_', '/', $class) . '.php')) require_once $path;
});

require_once $root . '/library/DEEC/Site/Context.php';
require_once $root . '/library/DEEC/Site/Block.php';
require_once $root . '/library/DEEC/Site/Router.php';
require_once $root . '/application/modules/items/services/Publication.php';
require_once $root . '/application/modules/items/services/ItemText.php';
require_once $root . '/application/modules/shops/models/Search.php';
require_once $root . '/application/modules/shops/models/DbTable/Item.php';
require_once $root . '/application/modules/shops/models/DbTable/Category.php';
require_once $root . '/application/modules/shops/models/DbTable/Page.php';
require_once $root . '/application/modules/shops/models/DbTable/Tag.php';
require_once $root . '/application/modules/shops/models/DbTable/Inquiryform.php';
require_once $root . '/application/modules/shops/models/DbTable/Slug.php';
require_once $root . '/application/modules/shops/models/DbTable/Slugredirect.php';

$checks = 0;

function checkSearch(bool $condition, string $message): void
{
	global $checks;
	$checks++;
	if (!$condition) throw new RuntimeException($message);
}

function shopVisibilityMatches(array $where, array $row): bool
{
	foreach ($where as $condition) {
		$condition = trim((string)preg_replace('/^AND /', '', $condition));
		if ($condition[0] === '(' && substr($condition, -1) === ')') $condition = substr($condition, 1, -1);
		if (preg_match('/^([a-z]+) IN \\((.*)\\)$/', $condition, $match)) {
			if (!in_array((string)($row[$match[1]] ?? ''), array_map(static fn($value) => trim($value, " '"), explode(',', $match[2])), true)) return false;
			continue;
		}
		if (!preg_match('/^([a-z]+) = (.*)$/', $condition, $match)) throw new RuntimeException('Unsupported shop visibility predicate: ' . $condition);
		$value = trim($match[2], " '");
		if ((string)($row[$match[1]] ?? '') !== $value) return false;
	}

	return true;
}

class ShopVisibilityTestAdapter extends Zend_Db_Adapter_Pdo_Mysql
{
	public array $rows = [];

	protected function _connect() {}
	protected function _quote($value) { return Zend_Db_Adapter_Abstract::_quote($value); }

	public function describeTable($tableName, $schemaName = null)
	{
		$metadata = [];
		foreach (array_keys($this->rows[$tableName][0]) as $column) {
			$metadata[$column] = ['COLUMN_NAME' => $column, 'DATA_TYPE' => 'varchar', 'PRIMARY' => $column === 'id', 'PRIMARY_POSITION' => 1, 'IDENTITY' => $column === 'id'];
		}
		return $metadata;
	}

	public function query($sql, $bind = [])
	{
		if ($bind) throw new RuntimeException('Unexpected shop visibility database access');
		if (is_string($sql) && preg_match('/^SELECT `(\w+)`\.\* FROM `\w+` WHERE \((.*)\) LIMIT (\d+)(?: FOR UPDATE| LOCK IN SHARE MODE)?$/s', $sql, $match)) {
			// Assembled public selects with an appended row lock (Shops_Model_DbTable_Category::getCategory()).
			$rows = array_values(array_filter($this->rows[$match[1]], static fn(array $row): bool => shopVisibilityMatches(explode(') AND (', $match[2]), $row)));
			return new class(array_slice($rows, 0, (int)$match[3])) {
				public function __construct(private array $rows) {}
				public function fetch($mode = null) { return $this->rows[0] ?? false; }
				public function fetchAll($mode) { return $this->rows; }
			};
		}
		// Website texts in other languages (Items_Service_ItemText::overlay()): the fixture has none.
		if ($sql instanceof Zend_Db_Select && array_column($sql->getPart(Zend_Db_Select::FROM), 'tableName') === ['itemtext', 'shop']) return new class { public function fetchAll($mode) { return []; } };
		if (!$sql instanceof Zend_Db_Table_Select) throw new RuntimeException('Unexpected shop visibility database access');
		$assembled = $sql->assemble();
		$isCount = str_contains($assembled, 'COUNT(*)');
		$from = $sql->getPart(Zend_Db_Select::FROM);
		$table = reset($from)['tableName'];
		$rows = array_values(array_filter($this->rows[$table], static fn(array $row): bool => shopVisibilityMatches($sql->getPart(Zend_Db_Select::WHERE), $row)));
		if ($isCount) $rows = [['count' => count($rows)]];
		$orders = $sql->getPart(Zend_Db_Select::ORDER);
		if (!$isCount) usort($rows, static function(array $a, array $b) use ($orders): int {
			foreach ($orders as [$field, $direction]) {
				$result = $a[$field] <=> $b[$field];
				if ($result) return $direction === 'DESC' ? -$result : $result;
			}
			return 0;
		});
		if ($limit = $sql->getPart(Zend_Db_Select::LIMIT_COUNT)) $rows = array_slice($rows, (int)$sql->getPart(Zend_Db_Select::LIMIT_OFFSET), $limit);
		return new class($rows) {
			public function __construct(private array $rows) {}
			public function fetchAll($mode) { return $this->rows; }
			public function fetchColumn($column = 0) { return array_values($this->rows[0] ?? [null])[$column] ?? false; }
		};
	}
}

class SearchFixture extends Shops_Model_Search
{
	public array $pages = [];
	public array $categories = [];
	public array $tags = [];
	public array $items = [];

	public function __construct(DEEC_Site_Context $siteContext)
	{
		$this->siteContext = $siteContext;
	}

	protected function preloadPaths(): void
	{
	}

	protected function getPageCandidates(): array
	{
		return $this->pages;
	}

	protected function getCategoryCandidates(): array
	{
		return $this->siteContext->hasFeature('catalog') ? $this->categories : [];
	}

	protected function getTagCandidates(): array
	{
		return $this->siteContext->hasFeature('catalog') ? $this->tags : [];
	}

	protected function countItems(array $terms): int
	{
		return count($this->matchingItems($terms));
	}

	protected function getItemCandidates(array $terms, int $limit): array
	{
		return array_slice($this->matchingItems($terms), 0, $limit);
	}

	public function visibleBlockText(array $blocks): array
	{
		return $this->getVisibleBlockText($blocks);
	}

	public function excerpt(array $candidate, array $terms): string
	{
		return $this->createExcerpt($candidate, $terms);
	}

	public function descriptiveMediaTitle(array $media): bool
	{
		return $this->isDescriptiveMediaTitle($media);
	}

	private function matchingItems(array $terms): array
	{
		return array_values(array_filter($this->items, static function(array $item) use ($terms): bool {
			$values = array_merge($item['identifiers'] ?? [], $item['titles'] ?? [], $item['headings'] ?? [], $item['content'] ?? [], $item['descriptions'] ?? []);
			$haystack = Shops_Model_Search::normalizeForMatch(implode(' ', $values));
			return (bool)array_filter($terms, static fn(string $term): bool => str_contains($haystack, $term));
		}));
	}
}

class SearchBreadcrumbView extends Zend_View
{
	public function url($urlOptions = [], $name = null, $reset = false, $encode = true): string
	{
		return '/';
	}

	public function translate($key, array $args = []): string
	{
		return $key === 'SHOPS_SEARCH' ? 'Suche' : (string)$key;
	}
}

function candidate(string $type, int $id, string $title, string $url, string $content = ''): array
{
	return [
		'type' => $type,
		'id' => $id,
		'title' => $title,
		'url' => $url,
		'titles' => [$title],
		'headings' => [],
		'content' => [$content],
		'descriptions' => [],
	];
}

$context = new DEEC_Site_Context(['id' => 7, 'clientid' => 3, 'title' => 'Test'], [], ['cms', 'catalog']);
$search = new SearchFixture($context);
$search->pages = [
	candidate('page', 1, 'Pumpen', '/pumpen', 'Zentrale Übersicht'),
	candidate('page', 2, 'Doppelt', '/pumpen', 'Pumpen Ersatztext'),
	candidate('page', 3, 'Beratung', '/beratung', 'Pumpen für Industrieanlagen'),
];
$item = candidate('item', 10, 'Industrieventil', '/produkte/ventil', 'Eine lange Beschreibung erwähnt Pumpen nur beiläufig.');
$item['identifiers'] = ['P-100'];
$item['sku'] = 'P-100';
$search->items = [$item];

$result = $search->search('Pumpen');
checkSearch($result['total'] === 3, 'Target URL deduplication failed');
checkSearch($result['results'][0]['type'] === 'page' && $result['results'][0]['title'] === 'Pumpen', 'Exact page title does not outrank body matches');
checkSearch(count(array_filter($result['results'], static fn(array $row): bool => $row['url'] === '/pumpen')) === 1, 'A target URL is listed more than once');
checkSearch($result['results'][0]['excerpt'] !== '', 'Matching result excerpt is missing');

$search->pages = [candidate('page', 1, 'Industriepumpen', '/pumpen', 'Robuste Anlagen für Wasser')];
$search->items = [candidate('item', 2, 'Wasserfilter', '/filter', 'Industrie Zubehör')];
$result = $search->search('Industrie Wasser');
checkSearch($result['results'][0]['url'] === '/pumpen', 'All-term match is not preferred');
checkSearch($result['typeCounts']['page'] === 1 && $result['typeCounts']['item'] === 1, 'Content type counts are incorrect');
checkSearch($search->search('Industrie', 1, 'item')['results'][0]['type'] === 'item', 'Content type filter is not applied');

$search->pages = [candidate('page', 1, 'P-100 Informationen', '/info', 'Artikelnummer P-100')];
$skuItem = candidate('item', 2, 'Ersatzteil', '/ersatzteil', 'Produkt');
$skuItem['identifiers'] = ['P-100'];
$search->items = [$skuItem];
checkSearch($search->search('P-100')['results'][0]['type'] === 'item', 'Exact SKU does not outrank regular text matches');

$search->pages = [];
$search->categories = [candidate('category', 3, 'Pumpen', '/kategorie', 'Anwendungen')];
$search->tags = [candidate('tag', 4, 'Wasser', '/thema', 'Anwendungen')];
$search->items = [];
$result = $search->search('Anwendungen');
checkSearch($result['typeCounts']['category'] === 1 && $result['typeCounts']['tag'] === 1, 'Categories or tags are not searchable');

$search->pages = [];
$search->items = [];
for ($i = 1; $i <= 25; $i++) {
	$search->items[] = candidate('item', $i, sprintf('Teil %02d', $i), '/teil-' . $i, 'Paginationstest');
}
$result = $search->search('Paginationstest', 2);
checkSearch($result['total'] === 25 && $result['pages'] === 2, 'Pagination total is incorrect');
checkSearch(count($result['results']) === 5 && $result['page'] === 2, 'Second result page is incorrect');

$cmsOnly = new SearchFixture(new DEEC_Site_Context(['id' => 7, 'clientid' => 3], [], ['cms']));
$cmsOnly->pages = [candidate('page', 1, 'Hilfe', '/hilfe', 'Kataloglos')];
$cmsOnly->items = [candidate('item', 1, 'Privates Produkt', '/privat', 'Kataloglos')];
$result = $cmsOnly->search('Kataloglos');
checkSearch($result['total'] === 1 && !isset($result['typeCounts']['item']), 'Disabled catalog content is searchable');

$blocks = [
	['id' => 1, 'parentid' => 0, 'type' => 'cards', 'data' => json_encode(['title' => 'Lösungen', 'columns' => '3', 'buttonurl' => '/mehr', 'buttonlabel' => 'Mehr']), 'activated' => 1, 'deleted' => 0],
	['id' => 2, 'parentid' => 1, 'type' => 'card', 'data' => json_encode(['title' => 'Verschachtelte Karte', 'text' => '<p>Öl &amp; Gas</p>', 'image' => '/internal/image.jpg', 'imagealt' => 'Anlagenfoto']), 'activated' => 1, 'deleted' => 0],
	['id' => 3, 'parentid' => 0, 'type' => 'text', 'data' => json_encode(['title' => 'Geheim']), 'activated' => 0, 'deleted' => 0],
	['id' => 4, 'parentid' => 99, 'type' => 'card', 'data' => json_encode(['title' => 'Unsichtbares Kind']), 'activated' => 1, 'deleted' => 0],
];
$blockText = $search->visibleBlockText($blocks);
$visible = Shops_Model_Search::cleanText(implode(' ', array_merge($blockText['headings'], $blockText['content'])));
checkSearch(str_contains($visible, 'Verschachtelte Karte') && str_contains($visible, 'Öl & Gas'), 'Nested visible block text is missing');
checkSearch(str_contains($visible, 'Mehr') && str_contains($visible, 'Anlagenfoto'), 'Visible button or image alternative text is missing');
checkSearch(!str_contains($visible, 'Geheim') && !str_contains($visible, 'Unsichtbares Kind'), 'Disabled parent/block content is included');
checkSearch(!str_contains($visible, '/internal/image.jpg') && !str_contains($visible, '/mehr'), 'Technical block values are included');

checkSearch(Shops_Model_Search::normalize('<b>ÄPFEL</b> &amp; Öl') === 'äpfel & öl', 'Unicode/HTML normalization failed');
checkSearch(Shops_Model_Search::cleanText('<p>Kälte</p><p>Kühlung &amp; Wärme</p>') === 'Kälte Kühlung & Wärme', 'HTML elements are joined without word boundaries');
checkSearch(Shops_Model_Search::normalizeForMatch('Wärmepumpe') === Shops_Model_Search::normalizeForMatch('Waermepumpe'), 'Wärmepumpe spelling variants differ');
checkSearch(Shops_Model_Search::normalizeForMatch('Kälte') === Shops_Model_Search::normalizeForMatch('Kaelte'), 'Kälte spelling variants differ');
checkSearch(Shops_Model_Search::normalizeForMatch('Kühlung') === Shops_Model_Search::normalizeForMatch('Kuehlung'), 'Kühlung spelling variants differ');
checkSearch(Shops_Model_Search::normalizeForMatch('Groß-Kühlung') === Shops_Model_Search::normalizeForMatch('GROSSKUEHLUNG'), 'Case, sharp-s or hyphen normalization differs');
checkSearch(Shops_Model_Search::normalizeForMatch('Kaltwassersatz') === Shops_Model_Search::normalizeForMatch('Kaltwassersätze'), 'Kaltwassersatz inflection differs');

$search->pages = [candidate('page', 1, 'Prozesskühler', '/prozess', 'Ein Kaltwassersatz wird beiläufig erwähnt.')];
$search->categories = [candidate('category', 2, 'Kaltwassersätze', '/kaltwassersaetze', 'Effiziente Lösungen')];
$search->tags = [];
$search->items = [];
$result = $search->search('kaltwassersatz');
checkSearch($result['results'][0]['url'] === '/kaltwassersaetze', 'Inflected category title does not outrank a body match');
checkSearch($search->search('Kaltwassersätze')['results'][0]['url'] === '/kaltwassersaetze', 'Plural query ranking is inconsistent');

$search->pages = [candidate('page', 1, 'Waermepumpe', '/ascii', '')];
$search->categories = [candidate('category', 2, 'Wärmepumpe', '/umlaut', '')];
$result = $search->search('Waermepumpe');
checkSearch($result['results'][0]['url'] === '/ascii', 'Exact title spelling does not outrank a normalized variant');

$repeated = candidate('page', 1, 'Ratgeber', '/ratgeber', 'Kühlung Kühlung Kühlung');
$repeated['headings'] = ['Kühlung'];
$repeated['descriptions'] = ['Kühlung'];
$search->pages = [$repeated];
$search->categories = [candidate('category', 2, 'Kuehlung', '/kuehlung', '')];
$result = $search->search('Kühlung');
checkSearch($result['results'][0]['url'] === '/kuehlung', 'Repeated low-priority fields outweigh a matching title');

$search->pages = [];
$search->categories = [candidate('category', 1, 'Prozesskühler', '/prozess', 'kaltwassersatz-arn-3.jpg')];
checkSearch($search->search('kaltwassersatz')['total'] === 0, 'Technical filename is searchable as content');
checkSearch(!$search->descriptiveMediaTitle(['title' => 'kaltwassersatz-arn-3.jpg', 'url' => '/img/kaltwassersatz-arn-3.jpg']), 'Technical media filename is treated as a descriptive title');
checkSearch($search->descriptiveMediaTitle(['title' => 'Kaltwassersatz für Prozesskühlung', 'url' => '/img/arn-3.jpg']), 'Descriptive media title is excluded');

$excerptCandidate = candidate('page', 3, 'Details', '/details', '<p>kaltwassersatz-arn-3.jpg</p><p>Dieser technische Vorspann ist absichtlich lang und enthält keine relevante Aussage.</p><p>Der Kaltwassersatz kühlt zuverlässig den laufenden Prozess.</p>');
$excerpt = $search->excerpt($excerptCandidate, ['kaltwassersatz']);
checkSearch($excerpt === 'Der Kaltwassersatz kühlt zuverlässig den laufenden Prozess.', 'Excerpt does not select a readable matching sentence');
checkSearch(!str_contains($excerpt, '.jpg') && !str_contains($excerpt, '  '), 'Excerpt contains a filename or duplicate whitespace');

$titleExcerptCandidate = candidate('category', 4, 'Kaltwassersätze', '/kaltwassersaetze', 'Kaltwassersätze. Kaltwassersätze ermöglichen eine bedarfsgerechte und effiziente Prozesskühlung.');
$titleExcerptCandidate['headings'] = ['Kaltwassersätze'];
$excerpt = $search->excerpt($titleExcerptCandidate, ['kaltwassersatz']);
checkSearch($excerpt === 'Kaltwassersätze ermöglichen eine bedarfsgerechte und effiziente Prozesskühlung.', 'Excerpt repeats the displayed title instead of an informative description');

$abbreviationCandidate = candidate('page', 5, 'Anwendungen', '/anwendungen', 'Kaltwassersätze versorgen z. B. Prozessanlagen bzw. Produktionshallen und u. a. Prüfstände zuverlässig. Weitere Informationen folgen im nächsten Satz.');
$excerpt = $search->excerpt($abbreviationCandidate, ['kaltwassersatz']);
checkSearch($excerpt === 'Kaltwassersätze versorgen z. B. Prozessanlagen bzw. Produktionshallen und u. a. Prüfstände zuverlässig.', 'Abbreviations split the excerpt into short sentence fragments');

$breadcrumbView = new SearchBreadcrumbView();
$breadcrumbView->addHelperPath($root . '/application/modules/shops/views/helpers', 'Zend_View_Helper');
$breadcrumbView->controller = 'search';
$breadcrumb = $breadcrumbView->ShopBreadcrumbs();
checkSearch(str_contains($breadcrumb, '>Suche</li>') && !str_contains($breadcrumb, '>search</li>'), 'Search breadcrumb is not translated');

checkSearch($search->search("%' OR 1=1 --")['total'] === 0, 'Injection-like input returns unrelated results');
checkSearch($search->search(str_repeat('x', 101))['valid'] === false, 'Oversized query is accepted');

$router = new Zend_Controller_Router_Rewrite();
$method = new ReflectionMethod(DEEC_Site_Router::class, 'registerBaseRoutes');
$method->setAccessible(true);
$method->invoke(new DEEC_Site_Router(), $router, new DEEC_Site_Context([], [], ['cms']));
$route = $router->getRoute('search')->match('search');
checkSearch(($route['controller'] ?? '') === 'search', 'Search route is not registered without catalog');
$consentRoute = $router->getRoute('site_consent');
$consentMatch = $consentRoute->match('cookie-consent');
checkSearch(($consentMatch['module'] ?? '') === 'shops' && ($consentMatch['controller'] ?? '') === 'consent' && ($consentMatch['action'] ?? '') === 'save', 'Cookie consent POST route is not registered');
checkSearch('/' . $consentRoute->assemble([], true) === '/cookie-consent', 'Root cookie consent form action is invalid');
$collisionRouter = new Zend_Controller_Router_Rewrite();
$collisionRouter->addRoute('conflicting_slug', new Zend_Controller_Router_Route('search', ['module' => 'shops', 'controller' => 'page', 'action' => 'index', 'id' => 99]));
$method->invoke(new DEEC_Site_Router(), $collisionRouter, new DEEC_Site_Context([], [], ['cms']));
$request = new Zend_Controller_Request_Http();
$request->setPathInfo('/search');
$collisionRouter->route($request);
checkSearch($request->getControllerName() === 'search', 'A CMS slug can override the reserved search route');

$controllerSource = file_get_contents($root . '/application/modules/shops/controllers/SearchController.php');
checkSearch(str_contains($controllerSource, 'X-Robots-Tag') && str_contains($controllerSource, "setName('robots', 'noindex, follow')"), 'Search noindex protection is missing');
$aclSource = file_get_contents($root . '/application/plugins/Acl.php');
foreach (["getModuleName() === 'shops'", "getControllerName() === 'search'", "getActionName() === 'index'", "['GET', 'HEAD']", "isRegistered('SiteContext')", 'instanceof DEEC_Site_Context'] as $aclGuard) {
	checkSearch(str_contains($aclSource, $aclGuard), 'Missing public search ACL guard: ' . $aclGuard);
}
$sitemapSource = file_get_contents($root . '/application/modules/shops/controllers/SitemapController.php');
checkSearch(!str_contains($sitemapSource, "'controller' => 'search'"), 'Search URLs are present in the sitemap');
$layoutSource = file_get_contents($root . '/application/layouts/scripts/site.phtml');
checkSearch(str_contains($layoutSource, "'search', true") && str_contains($layoutSource, "\$this->escape(\$this->translate('SHOPS_SEARCH_PLACEHOLDER'))"), 'Global search form or escaped translated placeholder is missing');
foreach (['de_DE' => 'Was suchen Sie?', 'en_US' => 'What are you looking for?'] as $locale => $placeholder) {
	$shopTexts = require $root . '/languages/' . $locale . '/shops/shops.php';
	checkSearch(($shopTexts['SHOPS_SEARCH_PLACEHOLDER'] ?? '') === $placeholder, 'Search placeholder translation is missing: ' . $locale);
}
$searchViewSource = file_get_contents($root . '/application/modules/shops/views/scripts/search/index.phtml');
checkSearch(substr_count($searchViewSource, '$this->escape(') >= 8, 'Search output is not consistently escaped');
$searchSource = file_get_contents($root . '/application/modules/shops/models/Search.php');
foreach (['i.clientid = ?', 'i.shopid = ?', 'c.clientid = ?', 'c.shopid = ?', 'c.activated = ?', 's.deleted = 0'] as $tenantFilter) {
	checkSearch(str_contains($searchSource, $tenantFilter), 'Missing item tenant/public filter: ' . $tenantFilter);
}
checkSearch(str_contains($searchSource, 'Items_Service_Publication::apply(') && str_contains($searchSource, "->where(\$matchWhere), 'i')"), 'Website search lacks mandatory shop visibility');
checkSearch(Items_Service_Publication::where('i') === ['i.deleted = 0', 'i.shopenabled = 1', "i.lifecycle IN ('active', 'phasing_out')"], 'Public item rule changed');
$pageblockSource = file_get_contents($root . '/application/models/DbTable/Pageblock.php');
checkSearch(str_contains($pageblockSource, "where('clientid = ?', \$this->getClientId())") && str_contains($pageblockSource, "where('activated = ?', 1)") && str_contains($pageblockSource, "where('deleted = ?', 0)"), 'Page block public/tenant filters are incomplete');
checkSearch(str_contains(file_get_contents($root . '/application/modules/shops/models/DbTable/Item.php'), 'Items_Service_Publication::apply(parent::getPublicSelect())'), 'Public item model does not enforce shop visibility');

$adapter = new ShopVisibilityTestAdapter(['host' => 'unused', 'username' => 'unused', 'password' => 'unused', 'dbname' => 'unused']);
$adapter->rows = [
	'item' => [
		['id' => 100, 'clientid' => 3, 'shopid' => 7, 'shopcatid' => 10, 'shopenabled' => 1, 'lifecycle' => 'active', 'title' => 'Existing item', 'modified' => '2026-01-01', 'created' => '2026-01-01', 'deleted' => 0],
		['id' => 101, 'clientid' => 4, 'shopid' => 7, 'shopcatid' => 10, 'shopenabled' => 0, 'lifecycle' => 'active', 'title' => 'Other tenant', 'modified' => '2026-01-02', 'created' => '2026-01-02', 'deleted' => 0],
		['id' => 102, 'clientid' => 3, 'shopid' => 7, 'shopcatid' => 10, 'shopenabled' => 0, 'lifecycle' => 'active', 'title' => 'Deleted item', 'modified' => '2026-01-03', 'created' => '2026-01-03', 'deleted' => 1],
	],
	'category' => [
		['id' => 10, 'clientid' => 3, 'shopid' => 7, 'type' => 'shop', 'activated' => 1, 'deleted' => 0],
		['id' => 11, 'clientid' => 3, 'shopid' => 7, 'type' => 'shop', 'activated' => 1, 'deleted' => 0],
		['id' => 12, 'clientid' => 3, 'shopid' => 7, 'type' => 'shop', 'activated' => 1, 'deleted' => 0],
		['id' => 13, 'clientid' => 3, 'shopid' => 7, 'type' => 'shop', 'activated' => 1, 'deleted' => 0],
		['id' => 14, 'clientid' => 3, 'shopid' => 7, 'type' => 'shop', 'activated' => 1, 'deleted' => 0],
		['id' => 15, 'clientid' => 3, 'shopid' => 7, 'type' => 'shop', 'activated' => 1, 'deleted' => 0],
	],
	'page' => [
		['id' => 20, 'clientid' => 3, 'shopid' => 7, 'type' => 'content', 'activated' => 1, 'deleted' => 0],
	],
	'tag' => [
		['id' => 30, 'clientid' => 3, 'shopid' => 7, 'deleted' => 0],
	],
	'slug' => [
		['id' => 200, 'clientid' => 3, 'shopid' => 7, 'module' => 'shops', 'controller' => 'category', 'entityid' => 10, 'parentid' => 0, 'slug' => 'products', 'deleted' => 0],
		['id' => 201, 'clientid' => 3, 'shopid' => 7, 'module' => 'shops', 'controller' => 'item', 'entityid' => 100, 'parentid' => 10, 'slug' => 'existing-item', 'deleted' => 0],
		['id' => 202, 'clientid' => 4, 'shopid' => 7, 'module' => 'shops', 'controller' => 'category', 'entityid' => 10, 'parentid' => 0, 'slug' => 'foreign-tenant', 'deleted' => 0],
		['id' => 203, 'clientid' => 3, 'shopid' => 8, 'module' => 'shops', 'controller' => 'category', 'entityid' => 10, 'parentid' => 0, 'slug' => 'foreign-shop', 'deleted' => 0],
		['id' => 204, 'clientid' => 3, 'shopid' => 7, 'module' => 'shops', 'controller' => 'category', 'entityid' => 10, 'parentid' => 0, 'slug' => 'deleted-slug', 'deleted' => 1],
		['id' => 205, 'clientid' => 3, 'shopid' => 7, 'module' => 'shops', 'controller' => 'category', 'entityid' => 11, 'parentid' => 10, 'slug' => 'nested', 'deleted' => 0],
		['id' => 206, 'clientid' => 3, 'shopid' => 7, 'module' => 'shops', 'controller' => 'page', 'entityid' => 20, 'parentid' => 0, 'slug' => 'company', 'deleted' => 0],
		['id' => 207, 'clientid' => 3, 'shopid' => 7, 'module' => 'shops', 'controller' => 'tag', 'entityid' => 30, 'parentid' => 0, 'slug' => 'efficient', 'deleted' => 0],
		['id' => 208, 'clientid' => 3, 'shopid' => 7, 'module' => 'shops', 'controller' => 'inquiry', 'entityid' => 40, 'parentid' => 0, 'slug' => 'project-inquiry', 'deleted' => 0],
		['id' => 209, 'clientid' => 3, 'shopid' => 7, 'module' => 'shops', 'controller' => 'inquiry', 'entityid' => 41, 'parentid' => 0, 'slug' => 'angebot/kaltwassersatz', 'deleted' => 0],
		['id' => 210, 'clientid' => 4, 'shopid' => 7, 'module' => 'shops', 'controller' => 'inquiry', 'entityid' => 42, 'parentid' => 0, 'slug' => 'angebot/fremder-mandant', 'deleted' => 0],
		['id' => 211, 'clientid' => 3, 'shopid' => 8, 'module' => 'shops', 'controller' => 'inquiry', 'entityid' => 43, 'parentid' => 0, 'slug' => 'angebot/fremder-shop', 'deleted' => 0],
		['id' => 212, 'clientid' => 3, 'shopid' => 7, 'module' => 'shops', 'controller' => 'inquiry', 'entityid' => 44, 'parentid' => 0, 'slug' => 'angebot/geloescht', 'deleted' => 1],
		['id' => 213, 'clientid' => 3, 'shopid' => 7, 'module' => 'shops', 'controller' => 'inquiry', 'entityid' => 45, 'parentid' => 0, 'slug' => 'angebot/fehlendes-formular', 'deleted' => 0],
		['id' => 214, 'clientid' => 3, 'shopid' => 7, 'module' => 'shops', 'controller' => 'inquiry', 'entityid' => 46, 'parentid' => 0, 'slug' => 'angebot/fremdes-formular', 'deleted' => 0],
		['id' => 215, 'clientid' => 3, 'shopid' => 7, 'module' => 'shops', 'controller' => 'category', 'entityid' => 12, 'parentid' => 0, 'slug' => 'beratung', 'deleted' => 0],
		['id' => 216, 'clientid' => 3, 'shopid' => 7, 'module' => 'shops', 'controller' => 'category', 'entityid' => 13, 'parentid' => 12, 'slug' => 'kollision', 'deleted' => 0],
		['id' => 217, 'clientid' => 3, 'shopid' => 7, 'module' => 'shops', 'controller' => 'inquiry', 'entityid' => 47, 'parentid' => 0, 'slug' => 'beratung/kollision', 'deleted' => 0],
		['id' => 218, 'clientid' => 3, 'shopid' => 7, 'module' => 'shops', 'controller' => 'category', 'entityid' => 14, 'parentid' => 0, 'slug' => 'andere-beratung', 'deleted' => 0],
		['id' => 219, 'clientid' => 3, 'shopid' => 7, 'module' => 'shops', 'controller' => 'category', 'entityid' => 15, 'parentid' => 14, 'slug' => 'kollision', 'deleted' => 0],
		['id' => 220, 'clientid' => 3, 'shopid' => 7, 'module' => 'shops', 'controller' => 'inquiry', 'entityid' => 48, 'parentid' => 0, 'slug' => 'search/angebot', 'deleted' => 0],
	],
	'shopinquiryform' => [
		['id' => 40, 'clientid' => 3, 'shopid' => 7, 'deleted' => 0],
		['id' => 41, 'clientid' => 3, 'shopid' => 7, 'deleted' => 0],
		['id' => 42, 'clientid' => 4, 'shopid' => 7, 'deleted' => 0],
		['id' => 43, 'clientid' => 3, 'shopid' => 8, 'deleted' => 0],
		['id' => 44, 'clientid' => 3, 'shopid' => 7, 'deleted' => 1],
		['id' => 46, 'clientid' => 3, 'shopid' => 8, 'deleted' => 0],
		['id' => 47, 'clientid' => 3, 'shopid' => 7, 'deleted' => 0],
		['id' => 48, 'clientid' => 3, 'shopid' => 7, 'deleted' => 0],
	],
	'slugredirect' => [
		['id' => 300, 'clientid' => 3, 'shopid' => 7, 'path' => 'old-products', 'pathhash' => hash('sha256', 'old-products'), 'module' => 'shops', 'controller' => 'category', 'entityid' => 10, 'deleted' => 0],
		['id' => 301, 'clientid' => 4, 'shopid' => 7, 'path' => 'foreign', 'pathhash' => hash('sha256', 'foreign'), 'module' => 'shops', 'controller' => 'category', 'entityid' => 10, 'deleted' => 0],
		['id' => 302, 'clientid' => 3, 'shopid' => 8, 'path' => 'other-shop', 'pathhash' => hash('sha256', 'other-shop'), 'module' => 'shops', 'controller' => 'category', 'entityid' => 10, 'deleted' => 0],
		['id' => 303, 'clientid' => 3, 'shopid' => 7, 'path' => 'deleted-redirect', 'pathhash' => hash('sha256', 'deleted-redirect'), 'module' => 'shops', 'controller' => 'category', 'entityid' => 10, 'deleted' => 1],
		['id' => 304, 'clientid' => 3, 'shopid' => 7, 'path' => 'products', 'pathhash' => hash('sha256', 'products'), 'module' => 'shops', 'controller' => 'category', 'entityid' => 10, 'deleted' => 0],
		['id' => 305, 'clientid' => 3, 'shopid' => 7, 'path' => 'old-products/old-item', 'pathhash' => hash('sha256', 'old-products/old-item'), 'module' => 'shops', 'controller' => 'item', 'entityid' => 100, 'deleted' => 0],
		['id' => 306, 'clientid' => 3, 'shopid' => 7, 'path' => 'removed-page', 'pathhash' => hash('sha256', 'removed-page'), 'status' => 'gone', 'module' => 'shops', 'controller' => '', 'entityid' => 0, 'deleted' => 0],
		['id' => 307, 'clientid' => 4, 'shopid' => 7, 'path' => 'foreign-removed', 'pathhash' => hash('sha256', 'foreign-removed'), 'status' => 'gone', 'module' => 'shops', 'controller' => '', 'entityid' => 0, 'deleted' => 0],
		['id' => 308, 'clientid' => 3, 'shopid' => 7, 'path' => 'disabled-removed', 'pathhash' => hash('sha256', 'disabled-removed'), 'status' => 'gone', 'module' => 'shops', 'controller' => '', 'entityid' => 0, 'deleted' => 1],
	],
];
Zend_Db_Table::setDefaultAdapter($adapter);
Zend_Registry::set('SiteContext', new DEEC_Site_Context(['id' => 7, 'clientid' => 3], [], ['cms', 'catalog']));
$categoryItems = (new Shops_Model_DbTable_Item())->getItemsByCategory(10)->toArray();
checkSearch(array_column($categoryItems, 'id') === [100] && (int)$categoryItems[0]['shopenabled'] === 1, 'Enabled item is missing from its category');
$feedItems = (new Shops_Model_DbTable_Item())->getItems()->toArray();
checkSearch(array_column($feedItems, 'id') === [100], 'Public item enumeration crossed a tenant or included deleted rows');
$feedSource = file_get_contents($root . '/application/modules/shops/controllers/ItemController.php');
checkSearch(str_contains($feedSource, 'new Shops_Model_DbTable_Item()') && str_contains($feedSource, 'new Shops_Model_DbTable_Slug()')
	&& !str_contains($feedSource, "new Zend_Db_Table('item')") && !str_contains($feedSource, "new Zend_Db_Table('slug')"), 'Product feed bypasses site-scoped models');
$resolvedItem = (new Shops_Model_DbTable_Slug())->resolvePath('products/existing-item');
checkSearch((int)($resolvedItem['entityid'] ?? 0) === 100 && ($resolvedItem['controller'] ?? '') === 'item', 'Enabled item slug is not publicly resolvable');
$publicSlugIds = array_map(static fn($row): int => (int)$row['id'], iterator_to_array((new Shops_Model_DbTable_Slug())->getSlugs()));
checkSearch($publicSlugIds === [200, 201, 205, 206, 207, 208, 209, 213, 214, 215, 216, 217, 218, 219, 220], 'Public slug enumeration crossed a tenant or shop boundary');
checkSearch((int)((new Shops_Model_DbTable_Slug())->resolvePath('angebot/kaltwassersatz')['entityid'] ?? 0) === 41, 'Stored root inquiry full path was not resolved');
checkSearch((new Shops_Model_DbTable_Slug())->resolvePath('angebot/fremder-mandant') === null, 'Root inquiry full path crossed a tenant boundary');
checkSearch((new Shops_Model_DbTable_Slug())->resolvePath('angebot/fremder-shop') === null, 'Root inquiry full path crossed a shop boundary');
checkSearch((new Shops_Model_DbTable_Slug())->resolvePath('angebot/geloescht') === null, 'Deleted root inquiry full path was resolved');
checkSearch((new Shops_Model_DbTable_Slug())->resolvePath('angebot/fehlendes-formular') === null, 'Inquiry slug without a form was resolved');
checkSearch((new Shops_Model_DbTable_Slug())->resolvePath('angebot/fremdes-formular') === null, 'Inquiry slug resolved a form from another shop');
checkSearch((new Shops_Model_DbTable_Slug())->resolvePath('beratung/kollision') === null, 'Ambiguity between a full inquiry path and a hierarchical path was ignored');
checkSearch((int)((new Shops_Model_DbTable_Slug())->resolvePath('andere-beratung/kollision')['entityid'] ?? 0) === 15, 'Same final segment under a distinct full path was not resolved exactly');

$redirectDb = new Shops_Model_DbTable_Slugredirect();
checkSearch($redirectDb->resolvePath('old-products') === 'products', 'Historical path does not resolve to the current canonical entity path');
checkSearch($redirectDb->resolvePath('old-products/old-item') === 'products/existing-item', 'Historical product path does not resolve to its current canonical path');
checkSearch($redirectDb->resolvePath('foreign') === null && $redirectDb->resolvePath('other-shop') === null, 'Redirect crossed a tenant or shop boundary');
checkSearch($redirectDb->resolvePath('deleted-redirect') === null, 'Deleted redirect remains public');
checkSearch($redirectDb->resolvePath('products') === null, 'Redirect loop to the current path was accepted');
checkSearch($redirectDb->resolvePath('search') === null && $redirectDb->resolvePath('asset.css') === null, 'Reserved or static path was accepted as a redirect');
$gone = $redirectDb->resolve('removed-page');
checkSearch(($gone['status'] ?? '') === 'gone' && $gone['target'] === null, 'Configured HTTP 410 path was not resolved');
checkSearch($redirectDb->resolve('foreign-removed') === null && $redirectDb->resolve('disabled-removed') === null, 'HTTP 410 path crossed a tenant boundary or ignored its disabled state');

$cachedSlugDb = new Shops_Model_DbTable_Slug();
checkSearch($cachedSlugDb->getPublicPath('item', 100) === 'products/existing-item', 'Enabled path missing');
$adapter->rows['item'][0]['shopenabled'] = 0;
$hiddenDb = new Shops_Model_DbTable_Item();
checkSearch($hiddenDb->getItem(100) === null && $hiddenDb->getPublicById(100) === null, 'Disabled direct item lookup remains public');
checkSearch($hiddenDb->getItemsByCategory(10)->count() === 0 && $hiddenDb->countItemsByCategory(10) === 0 && $hiddenDb->getItems()->count() === 0, 'Disabled item remains in category counts or feed');
checkSearch($cachedSlugDb->getPublicPath('item', 100) === null && $cachedSlugDb->resolvePath('products/existing-item') === null, 'Cached slug exposes disabled item');
checkSearch($redirectDb->resolvePath('old-products/old-item') === null, 'Historical redirect exposes disabled item');
checkSearch($hiddenDb->getById(100) !== null, 'Historical item read was restricted by public visibility');
$adapter->rows['item'][0]['shopenabled'] = 1;
checkSearch($cachedSlugDb->getPublicPath('item', 100) === 'products/existing-item', 'Re-enabled item lost its unchanged path');
// An enabled item outside the current range is gone from every public read, its history stays.
foreach (['discontinued', 'archived', 'in_development', ''] as $lifecycle) {
	$adapter->rows['item'][0]['lifecycle'] = $lifecycle;
	checkSearch($hiddenDb->getItem(100) === null && $hiddenDb->getItemsByCategory(10)->count() === 0 && $hiddenDb->countItemsByCategory(10) === 0 && $hiddenDb->getItems()->count() === 0, 'Item outside the current range remains public: ' . $lifecycle);
	checkSearch($cachedSlugDb->getPublicPath('item', 100) === null && $redirectDb->resolvePath('old-products/old-item') === null, 'Path or redirect exposes an item outside the current range: ' . $lifecycle);
	// An ended product keeps its own address for its archive page or HTTP 410; an item not yet released has none.
	$ended = in_array($lifecycle, ['discontinued', 'archived'], true);
	checkSearch($ended ? (int)($cachedSlugDb->resolvePath('products/existing-item')['entityid'] ?? 0) === 100 : $cachedSlugDb->resolvePath('products/existing-item') === null, 'Own address of an item outside the current range resolved wrongly: ' . $lifecycle);
	checkSearch($hiddenDb->getById(100) !== null, 'Historical item read was restricted by the product status');
}
$adapter->rows['item'][0]['lifecycle'] = 'phasing_out';
checkSearch($hiddenDb->getItem(100) !== null && $cachedSlugDb->getPublicPath('item', 100) === 'products/existing-item', 'Phasing out item left the current range');
$adapter->rows['item'][0]['lifecycle'] = 'active';

$adapter->rows['category'][0]['activated'] = 0;
checkSearch($redirectDb->resolvePath('old-products') === null, 'Redirect to a disabled entity remains active');
$adapter->rows['category'][0]['activated'] = 1;

Zend_Registry::set('SiteContext', new DEEC_Site_Context(['id' => 7, 'clientid' => 3], [], ['cms']));
checkSearch((new Shops_Model_DbTable_Slugredirect())->resolvePath('old-products') === null, 'Redirect to a disabled website feature remains active');
Zend_Registry::set('SiteContext', new DEEC_Site_Context(['id' => 7, 'clientid' => 3], [], ['cms', 'catalog']));

checkSearch(DEEC_Site_Router::isCanonicalPublicPathRequest('/products?ref=1', '', 'products'), 'Canonical root path was not recognized');
checkSearch(DEEC_Site_Router::isCanonicalPublicPathRequest('/site/products', '/site', 'products'), 'Canonical subdirectory path was not recognized');
checkSearch(DEEC_Site_Router::isCanonicalPublicPathRequest('/site/', '/site', ''), 'Canonical subdirectory home was not recognized');
checkSearch(!DEEC_Site_Router::isCanonicalPublicPathRequest('/site', '/site', ''), 'Home without its canonical slash was accepted');
checkSearch(DEEC_Site_Router::getCanonicalRedirectLocation('/site', 'GET', '/site', '') === '/site/', 'Subdirectory home slash redirect is incorrect');
checkSearch(DEEC_Site_Router::getCanonicalRedirectLocation('/', 'GET', '', '') === null, 'Root home was redirected unnecessarily');
checkSearch(DEEC_Site_Router::getCanonicalRedirectLocation('/products/', 'GET', '', 'products', 'category') === '/products', 'Root content slash redirect is incorrect');
checkSearch(DEEC_Site_Router::getCanonicalRedirectLocation('/site/products/nested/', 'HEAD', '/site', 'products/nested', 'category') === '/site/products/nested', 'Nested subdirectory HEAD redirect is incorrect');
checkSearch(DEEC_Site_Router::getCanonicalRedirectLocation('/products/existing-item/?secret=1', 'GET', '', 'products/existing-item', 'item') === '/products/existing-item', 'Product redirect retained an uncontrolled query');
checkSearch(DEEC_Site_Router::getCanonicalRedirectLocation('/products/?page=2&order=title&sort=asc&token=secret', 'GET', '', 'products', 'category') === '/products?order=title&sort=ASC&page=2', 'Category redirect did not normalize its meaningful query');
checkSearch(DEEC_Site_Router::getCanonicalRedirectLocation('/products/?page=1&order=modified&sort=DESC&q=secret', 'GET', '', 'products', 'category') === '/products', 'Category redirect retained default or uncontrolled parameters');
checkSearch(DEEC_Site_Router::getCanonicalRedirectLocation('/products/?page[]=2&sort[]=ASC', 'GET', '', 'products', 'category') === '/products', 'Category redirect accepted array parameters');
checkSearch(DEEC_Site_Router::getCanonicalRedirectLocation('/products/', 'POST', '', 'products', 'category') === null, 'Writing request was normalized');
checkSearch(DEEC_Site_Router::getCanonicalRedirectLocation('/products//', 'GET', '', 'products', 'category') === null, 'Double slash was normalized');
checkSearch(DEEC_Site_Router::getCanonicalRedirectLocation('/%70roducts/', 'GET', '', 'products', 'category') === null, 'Encoded path was normalized to a different spelling');
checkSearch(DEEC_Site_Router::getCanonicalRedirectLocation('/Products/', 'GET', '', 'products', 'category') === null, 'Path case was normalized implicitly');
checkSearch(DEEC_Site_Router::getCanonicalRedirectLocation('/products/%2F/', 'GET', '', 'products', 'category') === null, 'Encoded slash was normalized');
checkSearch(DEEC_Site_Router::getCanonicalRedirectLocation('/products/../company/', 'GET', '', 'products/../company', 'page') === null, 'Dot segment was normalized');
checkSearch(DEEC_Site_Router::getCanonicalRedirectLocation('https://example.test:8443/site/company/', 'GET', '/site', 'company', 'page') === '/site/company', 'Absolute request URI with a nonstandard port changed the relative redirect');

$routeContext = new DEEC_Site_Context(['id' => 7, 'clientid' => 3, 'url' => 'https://example.test/site'], [], ['cms', 'catalog', 'inquiry']);
Zend_Registry::set('SiteContext', $routeContext);
$slugMethod = new ReflectionMethod(DEEC_Site_Router::class, 'registerSlugRoute');
$slugMethod->setAccessible(true);
$routeController = static function(string $uri, string $method = 'GET') use ($slugMethod, $routeContext): ?string {
	$_SERVER['REQUEST_URI'] = $uri;
	$_SERVER['REQUEST_METHOD'] = $method;
	$router = new Zend_Controller_Router_Rewrite();
	if (!$slugMethod->invoke(new DEEC_Site_Router(), $router, $routeContext)) return null;
	$path = DEEC_Site_Router::getRelativeRequestPath($uri, $routeContext->getBasePath());
	$route = $router->getRoute('shop_slug')->match((string)$path);
	return $route['controller'] ?? null;
};
foreach ([
	'/site/products/' => 'category',
	'/site/products/nested/' => 'category',
	'/site/products/existing-item/' => 'item',
	'/site/company/' => 'page',
	'/site/efficient/' => 'tag',
	'/site/project-inquiry/' => 'inquiry',
	'/site/angebot/kaltwassersatz/' => 'inquiry',
] as $uri => $entityController) {
	checkSearch($routeController($uri) === 'redirect', 'Slash variant was not normalized for ' . $entityController);
	checkSearch($routeController(rtrim($uri, '/')) === $entityController, 'Canonical path did not retain its controller for ' . $entityController);
}
checkSearch($routeController('/site/products/', 'HEAD') === 'redirect', 'HEAD slash variant was not normalized');
checkSearch($routeController('/site/products/', 'POST') === 'category', 'POST slash variant was redirected or rejected');
checkSearch($routeController('/site/products//') === null, 'Double slash resolved as current content');
checkSearch($routeController('/site/%70roducts/') === null, 'Encoded path resolved as current content');
checkSearch($routeController('/site/angebot/kaltwassersatz') === 'inquiry', 'Enabled inquiry feature did not route the full path');
$disabledInquiryContext = new DEEC_Site_Context(['id' => 7, 'clientid' => 3, 'url' => 'https://example.test/site'], [], ['cms', 'catalog']);
$_SERVER['REQUEST_URI'] = '/site/angebot/kaltwassersatz';
$_SERVER['REQUEST_METHOD'] = 'GET';
$disabledInquiryRouter = new Zend_Controller_Router_Rewrite();
checkSearch(!$slugMethod->invoke(new DEEC_Site_Router(), $disabledInquiryRouter, $disabledInquiryContext), 'Disabled inquiry feature routed a full inquiry path');
checkSearch($routeController('/site/search/angebot') === null, 'Reserved path was routed through a full inquiry slug');

$_SERVER['REQUEST_URI'] = '/site';
$_SERVER['REQUEST_METHOD'] = 'GET';
$homeRouter = new Zend_Controller_Router_Rewrite();
$baseMethod = new ReflectionMethod(DEEC_Site_Router::class, 'registerBaseRoutes');
$baseMethod->setAccessible(true);
$baseMethod->invoke(new DEEC_Site_Router(), $homeRouter, $routeContext);
checkSearch(($homeRouter->getRoute('shop_home')->match('')['controller'] ?? '') === 'redirect', 'Subdirectory home without slash was not normalized');
$_SERVER['REQUEST_URI'] = '/site/';
$canonicalHomeRouter = new Zend_Controller_Router_Rewrite();
$baseMethod->invoke(new DEEC_Site_Router(), $canonicalHomeRouter, $routeContext);
checkSearch(($canonicalHomeRouter->getRoute('shop_home')->match('')['controller'] ?? '') === 'index', 'Canonical subdirectory home does not resolve normally');
$subdirectoryConsentRoute = $canonicalHomeRouter->getRoute('site_consent');
checkSearch($routeContext->getBasePath() . '/' . $subdirectoryConsentRoute->assemble([], true) === '/site/cookie-consent', 'Subdirectory cookie consent form action is invalid');

Zend_Registry::set('SiteContext', new DEEC_Site_Context(['id' => 7, 'clientid' => 3], [], ['cms', 'catalog']));

$_SERVER['REQUEST_URI'] = '/old-products';
$_SERVER['REQUEST_METHOD'] = 'GET';
$redirectRouter = new Zend_Controller_Router_Rewrite();
$redirectMethod = new ReflectionMethod(DEEC_Site_Router::class, 'registerRedirectRoute');
$redirectMethod->setAccessible(true);
$redirectMethod->invoke(new DEEC_Site_Router(), $redirectRouter);
$redirectRoute = $redirectRouter->getRoute('shop_redirect')->match('old-products');
checkSearch(($redirectRoute['controller'] ?? '') === 'redirect', 'GET redirect route was not registered');

$_SERVER['REQUEST_URI'] = '/removed-page';
$_SERVER['REQUEST_METHOD'] = 'HEAD';
$goneRouter = new Zend_Controller_Router_Rewrite();
$redirectMethod->invoke(new DEEC_Site_Router(), $goneRouter);
$goneRoute = $goneRouter->getRoute('shop_redirect')->match('removed-page');
checkSearch(($goneRoute['controller'] ?? '') === 'redirect', 'HEAD route was not registered for configured HTTP 410 path');

$_SERVER['REQUEST_URI'] = '/old-products/';
$_SERVER['REQUEST_METHOD'] = 'GET';
$historicalSlashRouter = new Zend_Controller_Router_Rewrite();
$redirectMethod->invoke(new DEEC_Site_Router(), $historicalSlashRouter);
checkSearch(!isset($historicalSlashRouter->getRoutes()['shop_redirect']), 'Historical slash variant was normalized without an explicit mapping');

$_SERVER['REQUEST_URI'] = '/removed-page/';
$goneSlashRouter = new Zend_Controller_Router_Rewrite();
$redirectMethod->invoke(new DEEC_Site_Router(), $goneSlashRouter);
checkSearch(!isset($goneSlashRouter->getRoutes()['shop_redirect']), 'Unconfigured slash variant inherited HTTP 410');

$_SERVER['REQUEST_METHOD'] = 'POST';
$postRouter = new Zend_Controller_Router_Rewrite();
$redirectMethod->invoke(new DEEC_Site_Router(), $postRouter);
checkSearch(!isset($postRouter->getRoutes()['shop_redirect']), 'Writing request was registered for a redirect');

$_SERVER['REQUEST_METHOD'] = 'GET';
$_SERVER['REQUEST_URI'] = '/unknown-historical-path';
$unknownRouter = new Zend_Controller_Router_Rewrite();
$redirectMethod->invoke(new DEEC_Site_Router(), $unknownRouter);
checkSearch(!isset($unknownRouter->getRoutes()['shop_redirect']), 'Unknown path was turned into a catch-all redirect');

$_SERVER['REQUEST_URI'] = '/products';
checkSearch($slugMethod->invoke(new DEEC_Site_Router(), new Zend_Controller_Router_Rewrite(), $context) === true, 'Current public URL does not take precedence over redirects');

// The permanent redirect itself is shared by all site controllers; the redirect controller answers through it.
$redirectControllerSource = file_get_contents($root . '/application/modules/shops/controllers/RedirectController.php');
$siteActionSource = file_get_contents($root . '/application/modules/shops/controllers/Action.php');
checkSearch(preg_match('/function redirectPermanently\(.*?\n\t}/s', $siteActionSource, $redirectHelper) && str_contains($redirectHelper[0], 'setHttpResponseCode(301)')
	&& str_contains($redirectHelper[0], "setHeader('Location'") && str_contains($redirectControllerSource, '$this->redirectPermanently(')
	&& str_contains($redirectControllerSource, 'isHead()') && str_contains($redirectControllerSource, "404"), 'Redirect response is missing HTTP 301, Location, HEAD or 404 handling');
checkSearch(!str_contains($sitemapSource, 'Slugredirect'), 'Historical redirect paths can enter the sitemap');
foreach (['checkout/success', 'checkout/error', 'inquiry/success', 'contact/success', 'contact/error'] as $view) {
	$source = file_get_contents($root . '/application/modules/shops/views/scripts/' . $view . '.phtml');
	checkSearch(!str_contains($source, 'href="/"') && str_contains($source, "'shop_home'"), 'Public result page bypasses the canonical home route: ' . $view);
}

$itemDb = new Shops_Model_DbTable_Item();
foreach ([0, 1, 25, 26, 60] as $total) {
	$adapter->rows['item'] = [];
	for ($itemId = 1; $itemId <= $total; $itemId++) {
		$adapter->rows['item'][] = [
			'id' => $itemId, 'clientid' => 3, 'shopid' => 7, 'shopcatid' => 10, 'shopenabled' => 1, 'lifecycle' => 'active',
			'title' => 'Product', 'modified' => '2026-01-01', 'created' => '2026-01-01', 'deleted' => 0,
		];
	}
	$adapter->rows['item'][] = ['id' => 1003, 'clientid' => 3, 'shopid' => 7, 'shopcatid' => 10, 'shopenabled' => 0, 'lifecycle' => 'active', 'title' => 'Hidden', 'modified' => '2026-01-01', 'created' => '2026-01-01', 'deleted' => 0];
	$adapter->rows['item'][] = ['id' => 1001, 'clientid' => 4, 'shopid' => 7, 'shopcatid' => 10, 'title' => 'Foreign', 'modified' => '2026-01-01', 'created' => '2026-01-01', 'deleted' => 0];
	$adapter->rows['item'][] = ['id' => 1002, 'clientid' => 3, 'shopid' => 7, 'shopcatid' => 10, 'title' => 'Deleted', 'modified' => '2026-01-01', 'created' => '2026-01-01', 'deleted' => 1];

	checkSearch($itemDb->countItemsByCategory(10) === $total, 'Category count failed for ' . $total . ' products');
	$pages = Shops_Model_DbTable_Item::getPageCount($total);
	checkSearch($pages === max(1, (int)ceil($total / 25)), 'Page count failed for ' . $total . ' products');
	$collected = [];
	for ($page = 1; $page <= $pages; $page++) {
		$rows = $itemDb->getItemsByCategory(10, ['limit' => 25, 'offset' => ($page - 1) * 25])->toArray();
		$collected = array_merge($collected, array_map('intval', array_column($rows, 'id')));
	}
	$expected = $total > 0 ? array_reverse(range(1, $total)) : [];
	checkSearch($collected === $expected, 'Pagination duplicated, skipped or reordered products for total ' . $total);
	if ($total === 60) {
		$ascending = $itemDb->getItemsByCategory(10, ['order' => 'title', 'sort' => 'ASC', 'limit' => 25, 'offset' => 25])->toArray();
		checkSearch(array_map('intval', array_column($ascending, 'id')) === range(26, 50), 'Ascending category sort is not stable between pages');
	}
}

foreach ([[0, 60, 1], [-1, 60, 1], ['invalid', 60, 1], [[2], 60, 1], [999, 60, 3], [2, 26, 2], [2, 0, 1]] as [$requested, $total, $expected]) {
	checkSearch(Shops_Model_DbTable_Item::normalizePage($requested, $total) === $expected, 'Invalid category page was not normalized');
}

$categoryControllerSource = file_get_contents($root . '/application/modules/shops/controllers/CategoryController.php');
$categoryViewSource = file_get_contents($root . '/application/modules/shops/views/scripts/category/index.phtml');
checkSearch(str_contains($categoryControllerSource, 'countItemsByCategory') && str_contains($categoryControllerSource, "'?page=' . \$page"), 'Category controller does not count or canonicalize pages');
checkSearch(str_contains($categoryViewSource, 'pagination justify-content-center') && str_contains($categoryViewSource, 'aria-current="page"'), 'Category pagination UI is missing or inaccessible');

echo 'PASS: ' . $checks . " website search, visibility, ranking, pagination and SEO cases\n";
