<?php

class Zend_View_Helper_SiteMenus extends Zend_View_Helper_Abstract
{
	public function SiteMenus(array $config = [])
	{
		$shopId = (int)($config['shopid'] ?? 0);

		if ($shopId <= 0) {
			return '';
		}

		$db = new Admin_Model_DbTable_Menu();
		$items = $db->getMenusByShopId($shopId);

		foreach ($items as &$item) {
			$item['shoptitle'] = (string)($config['shoptitle'] ?? '');
		}
		unset($item);

		$toolbarInline = $this->view->toolbarInline ?? null;

		if (!$toolbarInline && class_exists('Admin_Form_ToolbarInline')) {
			$toolbarInline = new Admin_Form_ToolbarInline();
		}

		$list = new Admin_Model_List_Menus();
		$list->configure([
			'id' => 'site-menus',
			'items' => $items,
			'view' => $this->view,
			'module' => 'admin',
			'controller' => 'menu',
			'toolbarInline' => $toolbarInline,
			'context' => [
				'user' => $this->view->user,
				'action' => 'index',
				'shopid' => $shopId,
			],
		]);

		ob_start();
		?>
		<div class="dw-child-list" data-list-id="site-menus" data-controller="menu" data-shopid="<?php echo $this->view->escape($shopId); ?>">
			<div class="dw-child-list-toolbar">
				<?php echo $this->view->getHelper('Button')->renderButton(['tag' => 'a', 'text' => $this->view->translate('ADMIN_NEW_MENU'), 'icon' => 'add', 'iconFormat' => 'svg'], ['class' => 'dw-btn', 'data-method' => 'post',
					'href' => $this->view->url(['module' => 'admin', 'controller' => 'menu', 'action' => 'add', 'shopid' => $shopId], null, true)]); ?>
			</div>

			<?php echo $list->render(); ?>
		</div>
		<?php

		return ob_get_clean();
	}
}
