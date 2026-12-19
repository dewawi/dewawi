<?php

class Admin_Service_ShopReadiness
{
	private Zend_Db_Adapter_Abstract $db;
	private array $checks = [];
	private array $editRoutes = [];
	private const DETAIL_LIMIT = 20;

	public function inspect(int $shopId): array
	{
		$user = Zend_Registry::get('User');
		if (!Zend_Auth::getInstance()->hasIdentity() || empty($user['id']) || empty($user['admin'])) throw new DomainException('Forbidden', 403);
		$this->db = Zend_Db_Table::getDefaultAdapter();
		$this->checks = [];
		$shop = (new Admin_Model_DbTable_Shop())->getById($shopId);
		if (!$shop) throw new DomainException('Not found', 404);
		$owner = (int)$shop['clientid'];
		$permission = new DEEC_Permission($user);
		$local = (int)Zend_Registry::get('Client')['id'] === $owner;
		$this->editRoutes = [
			'item' => $local && $permission->hasPermission('items', 'item', 'edit') ? ['module' => 'items', 'controller' => 'item'] : null,
			'category' => $local ? ['module' => 'admin', 'controller' => 'category'] : null,
			'page' => $local ? ['module' => 'admin', 'controller' => 'page'] : null,
			'shop' => $local ? ['module' => 'admin', 'controller' => 'shop'] : null,
		];
		$checkout = !empty($shop['checkoutenabled']);
		$catalog = !empty($shop['catalogenabled']);
		$shipping = new Shops_Service_ShippingConfiguration();
		$client = $this->db->fetchRow($this->db->select()->from('client', ['id', 'country', 'activated'])->where('id = ?', $owner)->where('deleted = 0'));
		$this->add('site', !empty($shop['activated']) && $client && $client['activated'] ? 'ready' : 'blocked');
		$url = DEEC_Site_Context::parseCanonicalUrl((string)$shop['url']);
		$resolved = $url ? (new DEEC_Site_Resolver())->resolveByHost(parse_url($url['origin'], PHP_URL_HOST) . ($url['port'] ? ':' . $url['port'] : ''), ['requestPath' => $url['path'] . '/']) : null;
		$this->add('host', $resolved && $resolved->getSiteId() === $shopId && $resolved->getClientId() === $owner ? 'ready' : 'blocked');
		if ($url && (new DEEC_Site_Resolver())->hasConflict($url['url'], $shopId, $owner)) $this->add('url_conflict', 'blocked');
		$this->add('https', $url && $url['scheme'] === 'https' ? 'ready' : 'warning');
		$this->add('indexing', !empty($shop['indexable']) ? 'ready' : 'warning');
		$language = $this->db->fetchOne($this->db->select()->from('language', ['id'])->where('clientid = ?', $owner)->where('code = ?', (string)$shop['language'])->where('deleted = 0'));
		$this->add('settings', $language && in_array($shop['timezone'], timezone_identifiers_list(), true) && trim((string)$shop['title']) !== '' ? 'ready' : 'blocked');
		$modulesMatch = $shipping->owner('admin') === $owner && $shipping->owner() === $owner && (!$catalog && !$checkout || $shipping->owner('items') === $owner);
		$this->add('modules', $modulesMatch ? 'ready' : 'blocked');
		$this->add('entitlements', 'warning', '', true);
		$pages = $this->rows('page', $owner, $shopId, 'activated = 1');
		$this->add('home', count(array_filter($pages, static fn(array $page): bool => $page['type'] === 'home')) === 1 ? 'ready' : 'blocked');
		$this->add('navigation', $this->rows('menu', $owner, $shopId, 'activated = 1') ? 'ready' : 'warning');

		$items = $this->rows('item', $owner, $shopId);
		$categories = $this->rows('category', $owner, $shopId, "activated = 1 AND type = 'shop'");
		$categoryIds = array_fill_keys(array_column($categories, 'id'), true);
		$assignedCount = count($items);
		$items = array_values(array_filter($items, static fn(array $item): bool => (int)$item['shopenabled'] === 1));
		$buyable = array_values(array_filter($items, static fn(array $item): bool => Shops_Model_ShoppingCart::itemPrice($item) !== null));
		if ($catalog || $checkout) {
			$this->add('catalog', $catalog && $items ? 'ready' : 'blocked', (string)count($items));
			$invalidPrices = []; $onRequest = []; $unreachable = []; $missingTitles = []; $missingDescriptions = [];
			foreach ($items as $item) {
				if (Shops_Model_ShoppingCart::onRequest($item)) $onRequest[] = $item;
				elseif (Shops_Model_ShoppingCart::itemPrice($item) === null) $invalidPrices[] = $item;
				if (!isset($categoryIds[$item['shopcatid']])) { $unreachable[] = $item; continue; }
				if ($catalog) {
					if (!$this->hasText((string)$item['title'])) $missingTitles[] = $item;
					$description = DEEC_Filter::removeEmptyHeadings((string)$item['shopdescription']);
					$short = DEEC_Filter::removeEmptyHeadings((string)$item['shopdescriptionshort']);
					if (!$this->hasText((string)($description ?: $item['description'])) && !$this->hasText((string)($short ?: $item['description']))) $missingDescriptions[] = $item;
				}
			}
			$this->addRecords('prices', $invalidPrices ? 'blocked' : 'ready', $invalidPrices, 'price');
			// Products without price are shown on request and cannot be ordered; without an inquiry form they are a dead end.
			if ($checkout && $onRequest) $this->addRecords('price_request', !empty($shop['inquiryenabled']) ? 'warning' : 'blocked', $onRequest, 'price_request');
			$this->addRecords('categories', !$categories || $unreachable ? 'blocked' : 'ready', $unreachable, 'category');
			$used = array_fill_keys(array_column($items, 'shopcatid'), true);
			$parents = array_fill_keys(array_column($categories, 'parentid'), true);
			$empty = array_filter($categories, static fn(array $category): bool => !isset($used[$category['id']]) && !isset($parents[$category['id']]));
			$this->addRecords('empty_categories', $empty ? 'warning' : 'ready', $empty, 'empty_category', 'category');
			$this->addRecords('item_titles', $missingTitles ? 'warning' : 'ready', $missingTitles, 'title', 'item', true);
			$this->addRecords('item_descriptions', $missingDescriptions ? 'warning' : 'ready', $missingDescriptions, 'description', 'item', true);
			$this->add('availability', $checkout && !$buyable ? 'blocked' : 'warning', count($buyable) . ' / ' . $assignedCount, true);
			$this->checkImages($owner, $items);
		}
		$this->checkPageContent($shop, $pages, $categories);
		// Without checkout the site deliberately takes no orders; payments and freight are then not checked.
		$this->add('checkout', $checkout && !$catalog ? 'blocked' : 'ready', '', false, $checkout ? '' : 'off');
		$this->add('contact', !empty($shop['contactenabled']) || !empty($shop['inquiryenabled']) ? 'ready' : 'warning');
		if (!empty($shop['inquiryenabled'])) {
			$forms = $this->rows('shopinquiryform', $owner, $shopId);
			$valid = (bool)$forms;
			foreach ($forms as $form) {
				try { $valid = (bool)Shops_Model_FormConfig::normalize(Shops_Model_FormConfig::decode((string)$form['fields'])) && $valid; }
				catch (InvalidArgumentException $e) { $valid = false; }
			}
			$this->add('inquiry', $valid ? 'ready' : 'blocked');
		}
		$this->checkNotifications($shop, $owner);
		if ($checkout && $modulesMatch) $this->checkPayments((int)$shop['id'], !empty($shop['pickupenabled']));

		try {
			$missing = $shipping->missingSchema();
			$this->add('schema', $missing ? ($checkout ? 'blocked' : 'warning') : 'ready', implode(', ', $missing));
			if (!$missing && $modulesMatch) $this->checkShipping($shipping, $shop, $client ?: [], $buyable);
		} catch (Zend_Db_Exception $e) {
			$this->add('schema_access', $checkout ? 'blocked' : 'warning');
		}
		$variant = $checkout ? '' : 'site';
		$this->add('legal', 'warning', '', true, $variant);
		if ($checkout || !empty($shop['contactenabled']) || !empty($shop['inquiryenabled'])) $this->add('operations', 'warning', '', true, $variant);
		$this->add('journey', 'warning', '', true, $variant);
		$technical = array_filter($this->checks, static fn(array $check): bool => !$check['manual'] && !$check['editorial']);
		return ['status' => $this->status($this->checks), 'technicalStatus' => $this->status($technical), 'checks' => $this->checks];
	}

	private function checkPayments(int $shopId, bool $pickup): void
	{
		try {
			$result = (new Shops_Service_PaymentConfiguration())->readiness($shopId);
			if ($result['legacy']) { $this->add('payment_legacy', 'warning', '', true); return; }
			$this->add('payment_schema', $result['missing'] ? 'blocked' : 'ready', implode(', ', $result['missing']));
			$this->add('payment_methods', $result['invalid'] ? 'blocked' : 'ready', implode('; ', $result['invalid']));
			$this->add('payment_delivery', $result['delivery'] ? 'ready' : 'blocked');
			if ($pickup) $this->add('payment_pickup', $result['pickup'] ? 'ready' : 'blocked');
			if ($result['identity']) $this->add('payment_identity', 'warning', '', true);
		} catch (Zend_Db_Exception $e) { $this->add('payment_schema', 'blocked'); }
	}

	private function rows(string $table, int $owner, int $shopId, ?string $condition = null): array
	{
		$query = $this->db->select()->from($table)->where('clientid = ?', $owner)->where('shopid = ?', $shopId)->where('deleted = 0');
		if ($condition !== null) $query->where($condition);
		return $this->db->fetchAll($query->order('id ASC'));
	}

	private function hasText(string $html): bool
	{
		$html = preg_replace('~<(script|style|template|noscript)\b[^>]*>.*?</\1\s*>~isu', '', $html);
		return Shops_Model_Search::cleanText($html) !== '';
	}

	private function checkPageContent(array $shop, array $pages, array $categories): void
	{
		$blockDb = (new Application_Model_DbTable_Pageblock())->setClientId((int)$shop['clientid']);
		$byPage = [];
		foreach ($blockDb->getPublicBlocksByPageIds(array_column($pages, 'id')) as $block) $byPage[(int)$block['pageid']][(int)$block['parentid']][] = $block;
		$view = new Zend_View();
		$view->setScriptPath(dirname(__DIR__, 3) . '/modules/shops/views/scripts')->addHelperPath(dirname(__DIR__, 3) . '/modules/shops/views/helpers', 'Zend_View_Helper');
		$previous = Zend_Registry::isRegistered('SiteContext') ? Zend_Registry::get('SiteContext') : null;
		$context = new DEEC_Site_Context($shop);
		$view->siteContext = $context;
		Zend_Registry::set('SiteContext', $context);
		$empty = [];
		$hasCategories = !empty($shop['catalogenabled']) && (bool)array_filter($categories, static fn(array $category): bool => (int)$category['parentid'] === 0);
		try {
			foreach ($pages as $page) {
				$content = DEEC_Filter::removeEmptyHeadings((string)$page['content']);
				$content = str_replace('{contact}', !empty($shop['contactenabled']) ? 'contact' : '', $content);
				if ($page['type'] === 'home') $content = str_replace('{categories}', $hasCategories ? 'categories' : '', $content);
				$usable = $this->hasText($content) || preg_match('~<(?:img|video|audio|iframe)\b[^>]*\bsrc\s*=\s*["\x27]?[^\s"\x27>]+~i', $content);
				$children = $byPage[(int)$page['id']] ?? [];
				foreach ($children[0] ?? [] as $block) {
					try {
						$definition = DEEC_Site_Block::getDefinition((string)$block['type']);
						if (!empty($definition['parent']) || !is_array(json_decode((string)$block['data'], true))) continue;
						if ($block['type'] === 'contact') { $usable = $usable || !empty($shop['contactenabled']); continue; }
						if ($block['type'] === 'categories') {
							$usable = $usable || $hasCategories;
							continue;
						}
						$html = $view->RenderPageBlocks([$block], true, $children);
						$usable = $usable || $this->hasText($html) || str_contains($html, '<img ');
					} catch (InvalidArgumentException | RuntimeException $e) { continue; }
				}
				if (!$usable) $empty[] = $page;
			}
		} finally {
			if ($previous !== null) Zend_Registry::set('SiteContext', $previous);
			else Zend_Registry::getInstance()->offsetUnset('SiteContext');
		}
		$this->addRecords('page_content', $empty ? 'warning' : 'ready', $empty, 'content', 'page', true);
	}

	private function addRecords(string $key, string $status, array $rows, string $reason, string $type = 'item', bool $editorial = false): void
	{
		$findings = [];
		foreach (array_slice(array_values($rows), 0, self::DETAIL_LIMIT) as $row) {
			$recordType = $row['findingType'] ?? $type;
			$findings[] = ['type' => $recordType, 'id' => (int)$row['id'], 'title' => (string)($row['title'] ?? ''), 'reason' => $reason,
				'context' => (string)($row['findingContext'] ?? ''),
				'route' => isset($this->editRoutes[$recordType]) ? $this->editRoutes[$recordType] + ['action' => 'edit', 'id' => (int)$row['id']] : null];
		}
		$this->checks[] = ['key' => $key, 'status' => $status, 'detail' => '', 'manual' => false, 'editorial' => $editorial, 'variant' => '',
			'findings' => $findings, 'total' => count($rows), 'hidden' => count($rows) - count($findings)];
	}

	private function checkImages(int $owner, array $items): void
	{
		$images = $this->db->fetchAll($this->db->select()->from('media', ['parentid', 'url'])->where('clientid = ?', $owner)->where('module = ?', 'items')
			->where('controller = ?', 'item')->where('type = ?', 'image')->where('deleted = 0')->where('parentid IN (?)', array_column($items, 'id') ?: [0])->order(['ordering', 'id']));
		$first = [];
		foreach ($images as $image) if (!isset($first[$image['parentid']])) $first[$image['parentid']] = $image['url'];
		$missing = [];
		$prefix = 'media/' . (new DEEC_Directory())->getShortUrl($owner) . '/images/';
		foreach ($items as $item) {
			$source = (string)($first[$item['id']] ?? '');
			try {
				if ($source === '' || parse_url($source, PHP_URL_PATH) !== $source) throw new RuntimeException('Invalid image');
				$source = rawurldecode($source);
				if (array_filter(explode('/', $source), static fn(string $part): bool => !DEEC_Directory::validUploadName($part) || preg_match('/\.(?:inc|ini|sql|log)(?:\.|$)/i', $part))) throw new RuntimeException('Invalid image');
				$path = DEEC_Directory::storedPath($prefix . $source);
				if (!str_starts_with((string)(new finfo(FILEINFO_MIME_TYPE))->file($path), 'image/')) throw new RuntimeException('Invalid image');
			} catch (RuntimeException | InvalidArgumentException $e) { $missing[] = $item; }
		}
		$this->addRecords('images', $missing ? 'warning' : 'ready', $missing, 'image');
	}

	private function checkNotifications(array $shop, int $owner): void
	{
		$needed = !empty($shop['checkoutenabled']) || !empty($shop['contactenabled']) || !empty($shop['inquiryenabled']);
		if (!$needed) return;
		$host = trim((string)$shop['smtphost']);
		$valid = DEEC_Filter::isValidEmail(DEEC_Filter::email((string)$shop['emailsender'])) && $host !== '' && strlen($host) <= 255
			&& !preg_match('/[\x00-\x20\x7f]/', $host) && trim((string)$shop['smtpuser']) !== '' && $shop['smtpstate'] === 'ready';
		$this->add('notifications', $valid ? 'ready' : 'blocked');
		$controllers = [];
		if (!empty($shop['checkoutenabled'])) $controllers[] = 'checkout';
		if (!empty($shop['contactenabled']) || !empty($shop['checkoutenabled']) && !empty($shop['inquiryenabled'])) $controllers[] = 'contact';
		if (!empty($shop['inquiryenabled'])) $controllers[] = 'inquiry';
		$templates = $this->db->fetchAll($this->db->select()->from('emailtemplate', ['controller', 'subject', 'body'])->where('clientid = ?', $owner)->where('module = ?', 'shops')->where('controller IN (?)', $controllers));
		foreach ($templates as $template) if (trim((string)$template['subject']) !== '' && trim((string)$template['body']) !== '') $controllers = array_diff($controllers, [$template['controller']]);
		$this->add('templates', $controllers ? 'blocked' : 'ready', implode(', ', $controllers));
	}

	private function checkShipping(Shops_Service_ShippingConfiguration $shipping, array $shop, array $client, array $items): void
	{
		$checkout = !empty($shop['checkoutenabled']);
		if (!$checkout) return;
		if (empty($shop['shippingcurrency'])) { $this->add('legacy', 'blocked'); return; }
		$country = (string)($client['country'] ?? '');
		// Zend's legacy key maps alpha-2 codes to numeric codes; 900+ identifies private regions.
		$numeric = preg_match('/^[A-Z]{2}$/D', $country) ? Zend_Locale_Data::getContent('en', 'numerictoterritory', $country) : '';
		$known = $numeric !== '' && (int)$numeric > 0 && (int)$numeric < 900 && $this->db->fetchOne($this->db->select()->from('country', ['id'])->where('clientid = ?', $shop['clientid'])->where('code = ?', $country)->where('deleted = 0'));
		$this->add('country', $known ? 'ready' : 'blocked');
		try {
			$config = $shipping->configuration((int)$shop['id']);
		} catch (DomainException | JsonException $e) { $this->add('shipping_config', 'blocked', $e->getMessage()); return; }
		$this->add('shipping_config', $config['currency'] === 'EUR' && $config['zones'] && $config['tariffs'] ? 'ready' : 'blocked');
		$calculator = new Shops_Service_ShippingCalculator();
		$assignments = array_column($config['assignments'], null, 'itemid');
		$failures = []; $selection = []; $positiveFreight = false;
		foreach ($items as $item) $selection[] = ['itemid' => (int)$item['id'], 'quantity' => '1'];
		foreach ($config['zones'] as $zone) foreach ($zone['countries'] as $destination) {
			foreach ($selection as $index => $line) {
				$singleConfig = $config;
				$singleConfig['assignments'] = isset($assignments[$line['itemid']]) ? [$assignments[$line['itemid']]] : [];
				$result = $calculator->calculate(['clientid' => (int)$shop['clientid'], 'shopid' => (int)$shop['id']], $singleConfig, [$items[$index]], [$line], ['country' => $destination, 'method' => 'delivery']);
				if ($result['status'] === 'calculated' && (float)$result['net'] > 0) $positiveFreight = true;
				if ($result['status'] !== 'calculated') $failures[] = $items[$index] + ['findingContext' => $destination . ': ' . $this->freightReasons($result)];
			}
			if (count($selection) > 1) {
				$result = $calculator->calculate(['clientid' => (int)$shop['clientid'], 'shopid' => (int)$shop['id']], $config, $items, $selection, ['country' => $destination, 'method' => 'delivery']);
				if ($result['status'] === 'calculated' && (float)$result['net'] > 0) $positiveFreight = true;
				if ($result['status'] !== 'calculated') $failures[] = ['id' => $shop['id'], 'title' => $shop['title'], 'findingType' => 'shop', 'findingContext' => $destination . ': ' . $this->freightReasons($result)];
			}
		}
		$this->addRecords('freight', $failures || !$selection || !$config['zones'] ? 'blocked' : 'ready', $failures, 'freight');
		$rates = $this->db->fetchPairs($this->db->select()->from('taxrate', ['id', 'rate'])->where('clientid = ?', $shop['clientid'])->where('deleted = 0'));
		$unknown = array_filter($items, static fn(array $item): bool => !isset($rates[$item['taxid']]) || !is_numeric($rates[$item['taxid']]) || (float)$rates[$item['taxid']] <= 0 || (float)$rates[$item['taxid']] > 100);
		$this->addRecords('taxes', $unknown ? 'blocked' : 'ready', $unknown, 'tax');
		$profile = ($shop['shippingtaxpolicy'] ?? null) === Shops_Service_ShippingConfiguration::TAX_POLICY && $country === 'DE';
		$itemRates = array_unique(array_map(static fn(array $item) => $rates[$item['taxid']] ?? null, $items));
		$profileRequired = count($itemRates) > 1 && $positiveFreight;
		$this->add('tax_policy', $profile ? 'ready' : ($profileRequired || !empty($shop['shippingtaxpolicy']) ? 'blocked' : 'warning'), array_key_exists('shippingtaxpolicy', $shop) ? '' : 'shop.shippingtaxpolicy', !$profileRequired && empty($shop['shippingtaxpolicy']));
		$foreign = [];
		foreach ($config['zones'] as $zone) foreach ($zone['countries'] as $destination) if ($destination !== $country) $foreign[] = $destination;
		$this->add('tax_destinations', $foreign ? 'warning' : 'ready', implode(', ', array_unique($foreign)), true);
		$this->add('tax_limits', 'warning', '', true);
	}

	private function freightReasons(array $result): string
	{
		$reasons = $result['reasons'];
		foreach ($result['groups'] as $group) $reasons = array_merge($reasons, $group['reasons']);
		return implode(', ', array_unique($reasons));
	}

	private function add(string $key, string $status, string $detail = '', bool $manual = false, string $variant = ''): void
	{
		$this->checks[] = ['key' => $key, 'status' => $status, 'detail' => $detail, 'manual' => $manual, 'editorial' => false, 'variant' => $variant];
	}

	private function status(array $checks): string
	{
		$statuses = array_column($checks, 'status');
		return in_array('blocked', $statuses, true) ? 'blocked' : (in_array('warning', $statuses, true) ? 'warning' : 'ready');
	}
}
