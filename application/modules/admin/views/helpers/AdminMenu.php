<?php
/**
* Class inserts neccery code for Toolbar
*/
class Zend_View_Helper_AdminMenu extends Zend_View_Helper_Abstract
{
	public function AdminMenu() { ?>
		<ul>
			<li><a href="<?php echo $this->view->url(array('module'=>'admin', 'controller'=>'index', 'action'=>'index', 'type'=>null, 'id'=>null)); ?>"><?php echo $this->view->translate('ADMIN_DASHBOARD'); ?></a></li>
		</ul>
		<h4><?php echo $this->view->translate('ADMIN_SYSTEM_SETTINGS'); ?></h4>
		<ul>
			<li><a href="<?php echo $this->view->url(array('module'=>'admin', 'controller'=>'config', 'action'=>'index', 'type'=>null, 'id'=>null)); ?>"><?php echo $this->view->translate('ADMIN_CONFIG'); ?></a></li>
			<li><a href="<?php echo $this->view->url(array('module'=>'admin', 'controller'=>'client', 'action'=>'index', 'type'=>null, 'id'=>null)); ?>"><?php echo $this->view->translate('ADMIN_CLIENTS'); ?></a></li>
			<li><a href="<?php echo $this->view->url(array('module'=>'admin', 'controller'=>'country', 'action'=>'index', 'type'=>null, 'id'=>null)); ?>"><?php echo $this->view->translate('ADMIN_COUNTRIES'); ?></a></li>
			<li><a href="<?php echo $this->view->url(array('module'=>'admin', 'controller'=>'media', 'action'=>'index', 'type'=>null, 'id'=>null)); ?>"><?php echo $this->view->translate('ADMIN_MEDIA'); ?></a></li>
			<li><a href="<?php echo $this->view->url(array('module'=>'admin', 'controller'=>'export', 'action'=>'index', 'type'=>null, 'id'=>null)); ?>"><?php echo $this->view->translate('ADMIN_EXPORT'); ?></a></li>
		</ul>
		<h4><?php echo $this->view->translate('ADMIN_ITEMS'); ?></h4>
		<ul>
			<?php if (Application_Model_DbTable_Tag::canManage('items')): ?><li><a href="<?php echo $this->view->escape($this->view->url(['module' => 'admin', 'controller' => 'internaltag', 'action' => 'index', 'catalog' => 'items'], null, true)); ?>"><?php echo $this->view->translate('TAGS_MANAGE'); ?></a></li><?php endif; ?>
			<li><a href="<?php echo $this->view->url(array('module'=>'admin', 'controller'=>'category', 'action'=>'index', 'type'=>'item', 'id'=>null)); ?>"><?php echo $this->view->translate('ADMIN_CATEGORIES'); ?></a></li>
			<li><a href="<?php echo $this->view->url(array('module'=>'admin', 'controller'=>'taxrate', 'action'=>'index', 'type'=>null, 'id'=>null)); ?>"><?php echo $this->view->translate('ADMIN_TAX_RATES'); ?></a></li>
			<li><a href="<?php echo $this->view->url(array('module'=>'admin', 'controller'=>'uom', 'action'=>'index', 'type'=>null, 'id'=>null)); ?>"><?php echo $this->view->translate('ADMIN_UOMS'); ?></a></li>
			<li><a href="<?php echo $this->view->url(array('module'=>'admin', 'controller'=>'manufacturer', 'action'=>'index', 'type'=>null, 'id'=>null)); ?>"><?php echo $this->view->translate('ADMIN_MANUFACTURERS'); ?></a></li>
			<li><a href="<?php echo $this->view->url(array('module'=>'admin', 'controller'=>'warehouse', 'action'=>'index', 'type'=>null, 'id'=>null)); ?>"><?php echo $this->view->translate('ADMIN_WAREHOUSES'); ?></a></li>
		</ul>
		<h4><?php echo $this->view->translate('ADMIN_CONTACTS'); ?></h4>
		<ul>
			<?php if (Application_Model_DbTable_Tag::canManage('contacts')): ?><li><a href="<?php echo $this->view->escape($this->view->url(['module' => 'admin', 'controller' => 'internaltag', 'action' => 'index', 'catalog' => 'contacts'], null, true)); ?>"><?php echo $this->view->translate('TAGS_MANAGE'); ?></a></li><?php endif; ?>
			<li><a href="<?php echo $this->view->url(array('module'=>'admin', 'controller'=>'category', 'action'=>'index', 'type'=>'contact', 'id'=>null)); ?>"><?php echo $this->view->translate('ADMIN_CATEGORIES'); ?></a></li>
		</ul>
		<h4><?php echo $this->view->translate('ADMIN_PAYMENT'); ?></h4>
		<ul>
			<li><a href="<?php echo $this->view->url(array('module'=>'admin', 'controller'=>'paymentmethod', 'action'=>'index', 'type'=>null, 'id'=>null)); ?>"><?php echo $this->view->translate('ADMIN_PAYMENT_METHODS'); ?></a></li>
			<li><a href="<?php echo $this->view->url(array('module'=>'admin', 'controller'=>'currency', 'action'=>'index', 'type'=>null, 'id'=>null)); ?>"><?php echo $this->view->translate('ADMIN_CURRENCIES'); ?></a></li>
		</ul>
		<h4><?php echo $this->view->translate('ADMIN_DELIVERY'); ?></h4>
		<p><a href="<?php echo $this->view->escape($this->view->url(['module' => 'admin', 'controller' => 'shipping', 'action' => 'index'], null, true)); ?>"><?php echo $this->view->translate('SHIPPING_MANAGEMENT'); ?></a></p>
		<ul>
			<li><a href="<?php echo $this->view->url(array('module'=>'admin', 'controller'=>'shippingmethod', 'action'=>'index', 'type'=>null, 'id'=>null)); ?>"><?php echo $this->view->translate('ADMIN_SHIPPING_METHODS'); ?></a></li>
			<li><a href="<?php echo $this->view->url(array('module'=>'admin', 'controller'=>'deliverytime', 'action'=>'index', 'type'=>null, 'id'=>null)); ?>"><?php echo $this->view->translate('ADMIN_DELIVERY_TIMES'); ?></a></li>
		</ul>
		<h4><?php echo $this->view->translate('ADMIN_USERS'); ?></h4>
		<ul>
			<li><a href="<?php echo $this->view->url(array('module'=>'admin', 'controller'=>'user', 'action'=>'index', 'type'=>null, 'id'=>null)); ?>"><?php echo $this->view->translate('ADMIN_USERS'); ?></a></li>
		</ul>
		<h4><?php echo $this->view->translate('ADMIN_DESIGN'); ?></h4>
		<ul>
			<li><a href="<?php echo $this->view->url(array('module'=>'admin', 'controller'=>'template', 'action'=>'index', 'type'=>null, 'id'=>null)); ?>"><?php echo $this->view->translate('ADMIN_TEMPLATES'); ?></a></li>
			<li><a href="<?php echo $this->view->url(array('module'=>'admin', 'controller'=>'footer', 'action'=>'index', 'type'=>null, 'id'=>null)); ?>"><?php echo $this->view->translate('ADMIN_FOOTERS'); ?></a></li>
		</ul>
		<h4><?php echo $this->view->translate('ADMIN_SHOPS'); ?></h4>
		<ul>
			<li><a href="<?php echo $this->view->url(array('module'=>'admin', 'controller'=>'shop', 'action'=>'index', 'type'=>null, 'id'=>null)); ?>"><?php echo $this->view->translate('ADMIN_SHOPS'); ?></a></li>
			<li><a href="<?php echo $this->view->url(array('module'=>'admin', 'controller'=>'page', 'action'=>'index', 'type'=>null, 'id'=>null)); ?>"><?php echo $this->view->translate('ADMIN_PAGES'); ?></a></li>
			<li><a href="<?php echo $this->view->url(array('module'=>'admin', 'controller'=>'tag', 'action'=>'index', 'type'=>'shop', 'id'=>null)); ?>"><?php echo $this->view->translate('ADMIN_TAGS'); ?></a></li>
			<li><a href="<?php echo $this->view->url(array('module'=>'admin', 'controller'=>'menu', 'action'=>'index', 'type'=>'null', 'id'=>null)); ?>"><?php echo $this->view->translate('ADMIN_MENUS'); ?></a></li>
			<li><a href="<?php echo $this->view->url(array('module'=>'admin', 'controller'=>'category', 'action'=>'index', 'type'=>'shop', 'id'=>null)); ?>"><?php echo $this->view->translate('ADMIN_CATEGORIES'); ?></a></li>
			<li><a href="<?php echo $this->view->url(array('module'=>'admin', 'controller'=>'slide', 'action'=>'index', 'type'=>'null', 'id'=>null)); ?>"><?php echo $this->view->translate('ADMIN_SLIDES'); ?></a></li>

		</ul>
		<?php if($this->view->user['admin']) : ?>
			<h4><?php echo $this->view->translate('ADMIN_SYSTEM'); ?></h4>
			<ul>
				<?php if (DEEC_SystemOperator::allowed()) : ?><li><a href="<?php echo $this->view->escape($this->view->url(['module' => 'admin', 'controller' => 'updates', 'action' => 'index'], null, true)); ?>"><?php echo $this->view->translate('UPDATES_TITLE'); ?></a></li><?php endif; ?>
				<li><a href="<?php echo $this->view->url(array('module'=>'admin', 'controller'=>'info', 'action'=>'index', 'type'=>null, 'id'=>null)); ?>"><?php echo $this->view->translate('ADMIN_INFO'); ?></a></li>
				<li><a href="<?php echo $this->view->url(array('module'=>'admin', 'controller'=>'module', 'action'=>'index', 'type'=>null, 'id'=>null)); ?>"><?php echo $this->view->translate('ADMIN_MODULES'); ?></a></li>
			</ul>
		<?php endif; ?>
		<br>
		<br>
	<?php }
}
