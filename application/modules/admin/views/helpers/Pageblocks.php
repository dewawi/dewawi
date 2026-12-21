<?php

class Zend_View_Helper_Pageblocks extends Zend_View_Helper_Abstract
{
	public function Pageblocks(array $config = [])
	{
		$pageId = (int)($config['pageid'] ?? 0);
		$parentId = (int)($config['parentid'] ?? 0);
		$parentType = trim((string)($config['parenttype'] ?? ''));
		// The blocks of a page edited in its draft are its draft blocks (Admin_Service_PageDraft).
		$controller = !empty($config['draftid']) ? 'pagedraftblock' : 'pageblock';

		if ($pageId <= 0) {
			return '<div class="dw-empty">'.$this->view->translate('ADMIN_SAVE_PAGE_FIRST').'</div>';
		}

		$db = $controller === 'pagedraftblock' ? new Application_Model_DbTable_Pagedraftblock() : new Application_Model_DbTable_Pageblock();
		$blocks = $db->getBlocksByPageId($pageId, false, $parentId);

		foreach ($blocks as &$block) {
			$definition = DEEC_Site_Block::getDefinition((string)$block['type']);
			$data = json_decode((string)($block['data'] ?? ''), true);

			$block['typelabel'] = $this->view->translate($definition['label']);
			$block['title'] = is_array($data) ? (string)($data['title'] ?? '') : '';
		}
		unset($block);

		$toolbarInline = $this->view->toolbarInline ?? null;

		if (!$toolbarInline && class_exists('Admin_Form_ToolbarInline')) {
			$toolbarInline = new Admin_Form_ToolbarInline();
		}

		$listId = $parentId > 0 ? 'pageblocks-' . $parentId : 'pageblocks';
		$list = new Admin_Model_List_Pageblocks();
		$list->configure([
			'id' => $listId,
			'items' => $blocks,
			'view' => $this->view,
			'module' => 'admin',
			'controller' => $controller,
			'options' => ['activated' => ['0' => 'ADMIN_INACTIVE', '1' => 'ADMIN_ACTIVE']],
			'toolbarInline' => $toolbarInline,
			'context' => [
				'user' => $this->view->user,
				'action' => 'index',
				'pageid' => $pageId,
				'parentid' => $parentId,
			],
		]);

		$blockTypes = DEEC_Site_Block::getTypeOptions($parentType !== '' ? $parentType : null);

		ob_start();
		?>
		<div class="dw-child-list"
			 data-list-id="<?php echo $this->view->escape($listId); ?>"
			 data-controller="<?php echo $controller; ?>"
			 data-pageid="<?php echo $this->view->escape($pageId); ?>"
			 data-parentid="<?php echo $this->view->escape($parentId); ?>">
			<div class="dw-child-list-toolbar">
				<span><?php echo $this->view->translate('ADMIN_ADD_PAGEBLOCK'); ?>:</span>

				<?php foreach($blockTypes as $type => $label) : ?>
					<?php
					$params = [
						'module' => 'admin',
						'controller' => $controller,
						'action' => 'add',
						'pageid' => $pageId,
						'type' => $type,
					];

					if ($parentId > 0) {
						$params['parentid'] = $parentId;
					}
					?>
					<?php echo $this->view->getHelper('Button')->renderButton(['tag' => 'a', 'text' => $this->view->translate($label), 'icon' => 'add', 'iconFormat' => 'svg'], ['class' => 'dw-btn', 'data-method' => 'post', 'title' => $this->view->translate($label . '_INFO'), 'href' => $this->view->url($params, null, true)]); ?>
				<?php endforeach; ?>
			</div>

			<?php if (!$blocks && $parentId === 0) : ?>
				<p class="dw-field__description"><?php echo $this->view->escape($this->view->translate('ADMIN_PAGEBLOCK_EMPTY')); ?></p>
			<?php endif; ?>

			<?php echo $list->render(); ?>
		</div>
		<?php

		return ob_get_clean();
	}
}
