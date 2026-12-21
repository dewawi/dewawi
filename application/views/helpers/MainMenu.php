<?php
/**
 * Class inserts necessary code for Menu
 */
class Zend_View_Helper_MainMenu extends Zend_View_Helper_Abstract
{
	public function MainMenu()
	{
		$menu = $this->getMenuConfig();
		$permission = new DEEC_Permission((array)Zend_Registry::get('User'));
		$menu = array_filter($menu, static fn($item) => ($item['module'] ?? '') !== 'calendar' || $permission->hasPermission('calendar', 'index', 'view'));
		$menu = array_filter($menu, static fn($item) => ($item['module'] ?? '') !== 'mail' || DEEC_Mail_Access::visible($permission));
		$menu = array_filter($menu, static fn($item) => ($item['controller'] ?? '') !== 'documents' || self::documents());

		foreach ($menu as &$item) {
			if (isset($item['children'])) $item['children'] = array_filter($item['children'], static fn($child) => ($child['module'] ?? '') !== 'shops' || ($child['controller'] ?? '') !== 'order' || $permission->hasPermission('sales', 'salesorder', 'view'));
		}
		unset($item);

		//echo $this->renderMobileDrawer($menu);
		$reminders = Zend_Auth::getInstance()->hasIdentity() && $permission->hasPermission('calendar', 'index', 'view')
			? $this->view->partial('partials/calendar-reminders.phtml', ['reminderUser' => Zend_Registry::get('User')]) : '';
		echo $this->renderDesktopTopbar($menu, $reminders);
	}

	// The tenant's documents for those who may read or manage them (Application_Service_Documents), without mailbox or AI.
	private static function documents(): bool
	{
		$context = DEEC_Permission::home();
		try {
			return $context && in_array(Application_Service_Documents::role(Zend_Db_Table::getDefaultAdapter(), ...$context), ['manager', 'staff'], true);
		} catch (Zend_Db_Exception $exception) {
			return false;
		}
	}

	protected function getMenuConfig(): array
	{
		return [
			[
				'type' => 'link',
				'label' => 'CONTROL_PANEL',
				'module' => 'index',
				'controller' => 'index',
				'action' => 'index',
				'active' => function () {
					return $this->isActive('index', 'index');
				},
			],
			[
				'type' => 'group',
				'label' => 'MENU_CONTACTS',
				'active' => function () {
					return in_array($this->view->controller, ['contact', 'inquiry', 'email', 'download'], true);
				},
				'children' => [
					[
						'label' => 'MENU_CONTACTS',
						'module' => 'contacts',
						'controller' => 'contact',
						'action' => 'index',
					],
					[
						'label' => 'MENU_CONTACT_INQUIRIES',
						'module' => 'contacts',
						'controller' => 'inquiry',
						'action' => 'index',
					],
					[
						'label' => 'MENU_EMAILS',
						'module' => 'contacts',
						'controller' => 'email',
						'action' => 'index',
					],
					[
						'label' => 'MENU_DOWNLOADS',
						'module' => 'contacts',
						'controller' => 'download',
						'action' => 'index',
					],
				],
			],
			[
				'type' => 'group',
				'label' => 'MENU_ITEMS',
				'active' => function () {
					return in_array($this->view->controller, ['item', 'attribute', 'option', 'itemlist', 'inventory', 'ledger', 'stockplanning', 'stock'], true);
				},
				'children' => [
					[
						'label' => 'MENU_ITEMS',
						'module' => 'items',
						'controller' => 'item',
						'action' => 'index',
					],
					/*[
						'label' => 'MENU_ITEM_LISTS',
						'module' => 'items',
						'controller' => 'itemlist',
						'action' => 'index',
					],*/
					/*[
						'label' => 'MENU_INVENTORY',
						'module' => 'items',
						'controller' => 'inventory',
						'action' => 'index',
					],*/
					[
						'label' => 'MENU_STOCK_MOVEMENTS',
						'module' => 'items',
						'controller' => 'ledger',
						'action' => 'index',
					],
					[
						'label' => 'MENU_STOCK',
						'module' => 'items',
						'controller' => 'stock',
						'action' => 'index',
					],
				],
			],
			[
				'type' => 'link',
				'label' => 'MENU_MAIL',
				'module' => 'mail',
				'controller' => 'index',
				'action' => 'index',
				'active' => function () { return $this->view->module === 'mail'; },
			],
			[
				'type' => 'link',
				'label' => 'MENU_DOCUMENTS',
				'module' => 'default',
				'controller' => 'documents',
				'action' => 'index',
			],
			[
				'type' => 'link',
				'label' => 'CALENDAR',
				'module' => 'calendar',
				'controller' => 'index',
				'action' => 'index',
				'active' => function () { return $this->isActive('calendar', 'index'); },
			],
			[
				'type' => 'link',
				'label' => 'MENU_TASKS',
				'module' => 'tasks',
				'controller' => 'task',
				'action' => 'index',
				'active' => function () {
					return $this->isActive('tasks', 'task');
				},
			],
			[
				'type' => 'link',
				'label' => 'MENU_PROCESSES',
				'module' => 'processes',
				'controller' => 'process',
				'action' => 'index',
				'active' => function () {
					return $this->isActive('processes', 'process');
				},
			],
			[
				'type' => 'group',
				'label' => 'MENU_SALES',
				'active' => function () {
					return in_array($this->view->controller, ['quote', 'salesorder', 'deliveryorder', 'order'], true);
				},
				'children' => [
					[
						'label' => 'MENU_QUOTES',
						'module' => 'sales',
						'controller' => 'quote',
						'action' => 'index',
					],
					[
						'label' => 'MENU_SALES_ORDERS',
						'module' => 'sales',
						'controller' => 'salesorder',
						'action' => 'index',
					],
					[
						'label' => 'MENU_SHOP_ORDERS', 'module' => 'shops', 'controller' => 'order', 'action' => 'index',
					],
					[
						'label' => 'MENU_DELIVERY_ORDERS',
						'module' => 'sales',
						'controller' => 'deliveryorder',
						'action' => 'index',
					],
				],
			],
			[
				'type' => 'group',
				'label' => 'MENU_PURCHASES',
				'active' => function () {
					return in_array($this->view->controller, ['quoterequest', 'purchaseorder'], true);
				},
				'children' => [
					[
						'label' => 'MENU_QUOTE_REQUESTS',
						'module' => 'purchases',
						'controller' => 'quoterequest',
						'action' => 'index',
					],
					[
						'label' => 'MENU_PURCHASE_ORDERS',
						'module' => 'purchases',
						'controller' => 'purchaseorder',
						'action' => 'index',
					],
				],
			],
			[
				'type' => 'group',
				'label' => 'MENU_BILLING',
				'active' => function () {
					return in_array($this->view->controller, ['invoice', 'creditnote', 'reminder'], true);
				},
				'children' => [
					[
						'label' => 'MENU_INVOICES',
						'module' => 'sales',
						'controller' => 'invoice',
						'action' => 'index',
					],
					[
						'label' => 'MENU_CREDIT_NOTES',
						'module' => 'sales',
						'controller' => 'creditnote',
						'action' => 'index',
					],
					[
						'label' => 'MENU_REMINDERS',
						'module' => 'sales',
						'controller' => 'reminder',
						'action' => 'index',
					],
				],
			],
			[
				'type' => 'link',
				'label' => 'MENU_PRICE_RULES',
				'module' => 'items',
				'controller' => 'pricerule',
				'action' => 'index',
				'active' => function () {
					return $this->isActive('items', 'pricerule');
				},
			],
			[
				'type' => 'link',
				'label' => 'MENU_CAMPAIGNS',
				'module' => 'campaigns',
				'controller' => 'campaign',
				'action' => 'index',
				'active' => function () {
					return $this->isActive('campaigns', 'campaign');
				},
			],
			[
				'type' => 'group',
				'label' => 'MENU_STATISTICS',
				'active' => function () {
					return $this->view->module === 'statistics';
				},
				'children' => [
					[
						'label' => 'MENU_STATISTICS_TURNOVER',
						'module' => 'statistics',
						'controller' => 'turnover',
						'action' => 'index',
					],
					[
						'label' => 'MENU_STATISTICS_CUSTOMER',
						'module' => 'statistics',
						'controller' => 'customer',
						'action' => 'index',
					],
					[
						'label' => 'MENU_STATISTICS_QUOTE',
						'module' => 'statistics',
						'controller' => 'quote',
						'action' => 'index',
					],
					[
						'label' => 'MENU_STATISTICS_REPORTING',
						'module' => 'statistics',
						'controller' => 'reporting',
						'action' => 'index',
					],
				],
			],
		];
	}

	/** Group label (null for top-level links) and menu label of a list page, for the breadcrumbs; [null, null] when not in the menu. */
	public function trail(string $module, string $controller): array
	{
		foreach ($this->getMenuConfig() as $item) {
			foreach ($item['children'] ?? [$item] as $child) {
				if (($child['module'] ?? '') === $module && ($child['controller'] ?? '') === $controller) return [isset($item['children']) ? $item['label'] : null, $child['label']];
			}
		}
		return [null, null];
	}

	protected function isActive(string $module, string $controller): bool
	{
		return ($this->view->module === $module && $this->view->controller === $controller);
	}

	protected function url(array $item): string
	{
		return $this->view->url([
			'module' => $item['module'],
			'controller' => $item['controller'],
			'action' => $item['action'] ?? 'index',
			'id' => null,
		]);
	}

	protected function getItemTitle(array $item): string
	{
		if (!empty($item['title'])) {
			return (string)$item['title'];
		}

		return $this->view->translate((string)$item['label']);
	}

	protected function isItemActive(array $item): bool
	{
		if (isset($item['active']) && is_callable($item['active'])) {
			return (bool)call_user_func($item['active']);
		}

		if (($item['type'] ?? '') === 'link') {
			return $this->isActive((string)$item['module'], (string)$item['controller']);
		}

		return false;
	}

	protected function renderMobileDrawer(array $menu): string
	{
		$html = '';
		$html .= '<div class="dw-mobile-nav">';
		$html .= '<input id="doc-drawer-checkbox" class="drawer" value="On" type="checkbox">';
		$html .= '<label for="doc-drawer-checkbox" class="dw-mobile-nav__toggle dw-btn">'.$this->view->escape($this->view->translate('NAV_MENU')).'</label>';
		$html .= '<div class="dw-drawer-backdrop"></div>';
		$html .= '<nav id="nav-drawer" class="dw-drawer" aria-label="'.$this->view->escape($this->view->translate('NAV_MOBILE')).'">';
		$html .= '<div class="dw-drawer__header">';
		$html .= '<h3 class="dw-drawer__title">'.$this->view->escape($this->view->translate('NAV_MENU')).'</h3>';
		$html .= '<label for="doc-drawer-checkbox" class="dw-drawer__close" aria-label="'.$this->view->escape($this->view->translate('NAV_CLOSE_MENU')).'">&times;</label>';
		$html .= '</div>';
		$html .= '<div class="dw-drawer__body">';

		foreach ($menu as $item) {
			if (($item['type'] ?? '') === 'link') {
				$html .= '<a class="dw-drawer__link'.($this->isItemActive($item) ? ' is-active' : '').'" href="'.$this->url($item).'">';
				$html .= htmlspecialchars($this->getItemTitle($item));
				$html .= '</a>';
				continue;
			}

			$html .= '<div class="dw-drawer__section">';
			$html .= '<div class="dw-drawer__section-title'.($this->isItemActive($item) ? ' is-active' : '').'">';
			$html .= htmlspecialchars($this->getItemTitle($item));
			$html .= '</div>';

			foreach (($item['children'] ?? []) as $child) {
				$isActive = $this->isActive((string)$child['module'], (string)$child['controller']);
				$html .= '<a class="dw-drawer__sublink'.($isActive ? ' is-active' : '').'" href="'.$this->url($child).'">';
				$html .= htmlspecialchars($this->view->translate((string)$child['label']));
				$html .= '</a>';
			}

			$html .= '</div>';
		}

		$html .= '</div>';
		$html .= '</nav>';
		$html .= '</div>';

		return $html;
	}

	protected function renderDesktopTopbar(array $menu, string $reminders = ''): string
	{
		$html = '';
		$html .= '<div class="dw-topbar-wrap">';
		$html .= '<header class="dw-topbar" aria-label="'.$this->view->escape($this->view->translate('NAV_MAIN')).'">';
		$html .= '<nav class="dw-topbar__nav">';

		foreach ($menu as $item) {
			if (($item['type'] ?? '') === 'link') {
				$html .= '<a class="dw-nav-link'.($this->isItemActive($item) ? ' is-active' : '').'" href="'.$this->url($item).'">';
				$html .= htmlspecialchars($this->getItemTitle($item));
				$html .= '</a>';
				continue;
			}

			$html .= '<div class="dw-nav-item">';
			// A button, so keyboard and touch users can open the group: focusing it shows the submenu (:focus-within).
			$html .= '<button type="button" class="dw-nav-link'.($this->isItemActive($item) ? ' is-active' : '').'">';
			$html .= htmlspecialchars($this->getItemTitle($item));
			$html .= '</button>';
			$html .= '<div class="dw-nav-dropdown">';

			foreach (($item['children'] ?? []) as $child) {
				$isActive = $this->isActive((string)$child['module'], (string)$child['controller']);
				$html .= '<a class="dw-nav-dropdown__link'.($isActive ? ' is-active' : '').'" href="'.$this->url($child).'">';
				$html .= htmlspecialchars($this->view->translate((string)$child['label']));
				$html .= '</a>';
			}

			$html .= '</div>';
			$html .= '</div>';
		}

		$html .= '</nav>';
		$html .= $reminders;
		$html .= '</header>';
		$html .= '</div>';

		return $html;
	}
}
