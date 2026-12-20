<?php

class Zend_View_Helper_SitePages extends Zend_View_Helper_Abstract
{
	public function SitePages(array $config = [])
	{
		$shopId = (int)($config['shopid'] ?? 0);

		if ($shopId <= 0) {
			return '';
		}

		$db = new Admin_Model_DbTable_Page();
		$items = $db->getPagesByShopId($shopId);

		$toolbarInline = $this->view->toolbarInline ?? null;

		if (!$toolbarInline && class_exists('Admin_Form_ToolbarInline')) {
			$toolbarInline = new Admin_Form_ToolbarInline();
		}

		$list = new Admin_Model_List_Pages();
		$list->configure([
			'id' => 'site-pages',
			'items' => $items,
			'view' => $this->view,
			'module' => 'admin',
			'controller' => 'page',
			'toolbarInline' => $toolbarInline,
			// Every page of this list belongs to the website being edited.
			'columns' => array_values(array_filter($list->getColumns(), static fn(array $column): bool => $column['name'] !== 'shop')),
			'context' => [
				'user' => $this->view->user,
				'action' => 'index',
				'shopid' => $shopId,
			],
		]);

		ob_start();
		?>
		<div class="dw-child-list" data-list-id="site-pages" data-controller="page" data-shopid="<?php echo $this->view->escape($shopId); ?>">
			<div class="dw-child-list-toolbar">
				<?php echo $this->view->getHelper('Button')->renderButton(['tag' => 'a', 'text' => $this->view->translate('ADMIN_NEW_PAGE'), 'icon' => 'add', 'iconFormat' => 'svg'], ['class' => 'dw-btn', 'data-method' => 'post',
					'href' => $this->view->url(['module' => 'admin', 'controller' => 'page', 'action' => 'add', 'shopid' => $shopId], null, true)]); ?>
			</div>

			<?php echo $list->render(); ?>
		</div>
		<?php

		return ob_get_clean();
	}
}
