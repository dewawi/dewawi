<?php

/**
 * Single definition of the administration functions for the admin dashboard and the admin sidebar.
 * Visibility mirrors the existing server-side gates (Acl: admin module only for administrators,
 * file storage only for the system operator, updates for the account that may run them (DEEC_SystemOperator::updatesAllowed()), internal tags only for their owning client, the own AI access only in the home
 * tenant of an administrator); it never replaces them.
 */
class Admin_Service_Navigation
{
	/** Groups in display order with their catalog symbol. Installation-wide functions stay apart from client settings. */
	private const GROUPS = [
		'company' => ['label' => 'ADMIN_GROUP_COMPANY', 'icon' => 'building'],
		'masterdata' => ['label' => 'ADMIN_MASTER_DATA', 'icon' => 'tags'],
		'finance' => ['label' => 'ADMIN_GROUP_FINANCE', 'icon' => 'wallet'],
		'logistics' => ['label' => 'ADMIN_GROUP_LOGISTICS', 'icon' => 'truck'],
		'shops' => ['label' => 'ADMIN_GROUP_SHOPS', 'icon' => 'store'],
		'documents' => ['label' => 'ADMIN_GROUP_DOCUMENTS', 'icon' => 'pdf'],
		'data' => ['label' => 'ADMIN_GROUP_DATA', 'icon' => 'folder'],
		'system' => ['label' => 'ADMIN_SYSTEM', 'icon' => 'server', 'scope' => 'installation', 'description' => 'ADMIN_GROUP_SYSTEM_DESCRIPTION'],
	];

	/**
	 * Functions in display order within their group: index route of an admin controller with fixed parameters
	 * and, where the server applies more than the administrator gate, the same additional requirement.
	 */
	private const ITEMS = [
		'config' => ['group' => 'company', 'label' => 'ADMIN_CONFIG', 'controller' => 'config'],
		'client' => ['group' => 'company', 'label' => 'ADMIN_CLIENTS', 'controller' => 'client'],
		// Permissions have no own list; they are edited with each user.
		'user' => ['group' => 'company', 'label' => 'ADMIN_USERS', 'controller' => 'user', 'description' => 'ADMIN_USERS_NAV_DESCRIPTION'],
		// Own AI access of the tenant; only in the home tenant of the administrator's account.
		'ai' => ['group' => 'company', 'label' => 'ADMIN_AI', 'controller' => 'ai', 'description' => 'ADMIN_AI_NAV_DESCRIPTION', 'requires' => 'homeAdmin'],
		'item-category' => ['group' => 'masterdata', 'label' => 'ADMIN_ITEM_CATEGORIES', 'controller' => 'category', 'params' => ['type' => 'item']],
		'item-series' => ['group' => 'masterdata', 'label' => 'ADMIN_ITEM_SERIES', 'controller' => 'category', 'params' => ['type' => 'series']],
		'item-techgroup' => ['group' => 'masterdata', 'label' => 'ADMIN_ITEM_TECHGROUPS', 'controller' => 'category', 'params' => ['type' => 'technical']],
		'brand' => ['group' => 'masterdata', 'label' => 'ADMIN_BRANDS', 'controller' => 'brand'],
		'item-tag' => ['group' => 'masterdata', 'label' => 'ADMIN_ITEM_TAGS', 'controller' => 'internaltag', 'params' => ['catalog' => 'items'], 'requires' => 'tags:items'],
		'contact-category' => ['group' => 'masterdata', 'label' => 'ADMIN_CONTACT_CATEGORIES', 'controller' => 'category', 'params' => ['type' => 'contact']],
		'contact-tag' => ['group' => 'masterdata', 'label' => 'ADMIN_CONTACT_TAGS', 'controller' => 'internaltag', 'params' => ['catalog' => 'contacts'], 'requires' => 'tags:contacts'],
		'manufacturer' => ['group' => 'masterdata', 'label' => 'ADMIN_MANUFACTURERS', 'controller' => 'manufacturer'],
		'uom' => ['group' => 'masterdata', 'label' => 'ADMIN_UOMS', 'controller' => 'uom'],
		'country' => ['group' => 'masterdata', 'label' => 'ADMIN_COUNTRIES', 'controller' => 'country'],
		'currency' => ['group' => 'finance', 'label' => 'ADMIN_CURRENCIES', 'controller' => 'currency'],
		'taxrate' => ['group' => 'finance', 'label' => 'ADMIN_TAX_RATES', 'controller' => 'taxrate'],
		'paymentmethod' => ['group' => 'finance', 'label' => 'ADMIN_PAYMENT_METHODS', 'controller' => 'paymentmethod'],
		'warehouse' => ['group' => 'logistics', 'label' => 'ADMIN_WAREHOUSES', 'controller' => 'warehouse'],
		'shippingmethod' => ['group' => 'logistics', 'label' => 'ADMIN_SHIPPING_METHODS', 'controller' => 'shippingmethod'],
		'deliverytime' => ['group' => 'logistics', 'label' => 'ADMIN_DELIVERY_TIMES', 'controller' => 'deliverytime'],
		'shipping' => ['group' => 'logistics', 'label' => 'SHIPPING_MANAGEMENT', 'controller' => 'shipping', 'description' => 'ADMIN_SHIPPING_NAV_DESCRIPTION'],
		'shop' => ['group' => 'shops', 'label' => 'ADMIN_SHOPS', 'controller' => 'shop'],
		'page' => ['group' => 'shops', 'label' => 'ADMIN_PAGES', 'controller' => 'page'],
		'menu' => ['group' => 'shops', 'label' => 'ADMIN_MENUS', 'controller' => 'menu', 'params' => ['type' => 'null']],
		'shop-category' => ['group' => 'shops', 'label' => 'ADMIN_SHOP_CATEGORIES', 'controller' => 'category', 'params' => ['type' => 'shop']],
		'shop-tag' => ['group' => 'shops', 'label' => 'ADMIN_SHOP_TAGS', 'controller' => 'tag', 'params' => ['type' => 'shop']],
		'slide' => ['group' => 'shops', 'label' => 'ADMIN_SLIDES', 'controller' => 'slide', 'params' => ['type' => 'null']],
		'template' => ['group' => 'documents', 'label' => 'ADMIN_TEMPLATES', 'controller' => 'template'],
		'footer' => ['group' => 'documents', 'label' => 'ADMIN_FOOTERS', 'controller' => 'footer'],
		'media' => ['group' => 'data', 'label' => 'ADMIN_MEDIA', 'controller' => 'media'],
		'export' => ['group' => 'data', 'label' => 'ADMIN_EXPORT', 'controller' => 'export'],
		'updates' => ['group' => 'system', 'label' => 'UPDATES_TITLE', 'controller' => 'updates', 'requires' => 'systemUpdates'],
		'storage' => ['group' => 'system', 'label' => 'ADMIN_STORAGE', 'controller' => 'storage', 'requires' => 'systemOperator'],
		'info' => ['group' => 'system', 'label' => 'ADMIN_INFO', 'controller' => 'info', 'requires' => 'systemOperator'],
		'module' => ['group' => 'system', 'label' => 'ADMIN_MODULES', 'controller' => 'module', 'requires' => 'systemOperator'],
	];

	/** Admin pages without an own entry that belong to a listed function. */
	private const PARENTS = ['menuitem' => 'menu', 'pageblock' => 'page', 'pagedraftblock' => 'page', 'shoppayment' => 'shop', 'shopemail' => 'shop', 'knowledge' => 'ai'];

	/** Visible groups with their visible functions; empty groups are omitted. */
	public function groups(): array
	{
		$groups = [];
		foreach (self::ITEMS as $id => $item) {
			if (!$this->allowed($item['requires'] ?? null)) continue;
			$groups[$item['group']] ??= ['id' => $item['group'], 'items' => []] + self::GROUPS[$item['group']];
			$groups[$item['group']]['items'][] = $item + ['id' => $id, 'params' => []];
		}
		return array_values(array_intersect_key(array_replace(self::GROUPS, $groups), $groups));
	}

	/** Function the given admin request belongs to; fixed parameters decide only between functions of one controller. */
	public function activeId(string $controller, array $params): ?string
	{
		$controller = self::PARENTS[$controller] ?? $controller;
		$candidates = array_filter(self::ITEMS, static fn(array $item): bool => $item['controller'] === $controller);
		if (count($candidates) === 1) return array_key_first($candidates);
		foreach ($candidates as $id => $item) {
			if (!array_filter($item['params'], static fn(string $value, string $name): bool => (string)($params[$name] ?? '') !== $value, ARRAY_FILTER_USE_BOTH)) return $id;
		}
		return null;
	}

	/** Label, controller and fixed parameters of a function, for the breadcrumbs. */
	public function target(string $id): array
	{
		return [self::ITEMS[$id]['label'], self::ITEMS[$id]['controller'], self::ITEMS[$id]['params'] ?? []];
	}

	private function allowed(?string $requirement): bool
	{
		$user = Zend_Registry::isRegistered('User') ? (array)Zend_Registry::get('User') : [];
		if (empty($user['admin'])) return false;
		if ($requirement === 'systemOperator') return DEEC_SystemOperator::allowed();
		if ($requirement === 'systemUpdates') return DEEC_SystemOperator::updatesAllowed();
		if ($requirement === 'homeAdmin') return Admin_Service_Ai::current() !== null;
		if ($requirement !== null && str_starts_with($requirement, 'tags:')) return Application_Model_DbTable_Tag::canManage(substr($requirement, 5));
		return $requirement === null;
	}
}
