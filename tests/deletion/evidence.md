# UI- und Schreibstellenbelege

Statische Kandidaten, keine gezählten Laufzeitbuttons. Ein generisches Feld erzeugt mehrere Buttons; Treffer umfassen Definitionen, Aufrufe und Constraints. Quellenstand: baseline.json.

## UI, Dispatcher, dynamische Factory und Constraints

| Quelle | Beleg |
|---|---|
| `application/controllers/MediaController.php:329` | `public function deleteAction()` |
| `application/forms/Toolbar.php:30` | `'name' => 'delete',` |
| `application/models/DbTable/Comment.php:54` | `public function deleteComment($id)` |
| `application/models/DbTable/Media.php:123` | `public function deleteMedia($id)` |
| `application/models/DbTable/Media.php:130` | `public function deleteMediaByParentID($parentid, $module, $controller)` |
| `application/models/DbTable/Tagentity.php:127` | `public function deleteForParents(array $parentIds, string $module, string $controller, int $tagId): int` |
| `application/models/DbTable/Tagentity.php:170` | `public function deleteTagEntity($id)` |
| `application/modules/admin/controllers/ExportController.php:220` | `public function deleteAction()` |
| `application/modules/admin/controllers/SlideController.php:60` | `protected function deleteMedia(int $slideId): void` |
| `application/modules/admin/forms/Permission.php:39` | `'name' => 'delete',` |
| `application/modules/admin/forms/Toolbar.php:35` | `'name' => 'delete',` |
| `application/modules/admin/forms/ToolbarInline.php:36` | `'name' => 'delete',` |
| `application/modules/admin/forms/ToolbarInline.php:42` | `'data-action' => 'media-delete',` |
| `application/modules/admin/models/DbTable/Category.php:108` | `public function deleteCategory($id)` |
| `application/modules/admin/models/DbTable/Config.php:67` | `public function deleteConfig($id)` |
| `application/modules/admin/models/DbTable/Country.php:55` | `public function deleteCountry($id)` |
| `application/modules/admin/models/DbTable/Currency.php:60` | `public function deleteCurrency($id)` |
| `application/modules/admin/models/DbTable/Deliverytime.php:56` | `public function deleteDeliverytime($id)` |
| `application/modules/admin/models/DbTable/Exchangerate.php:47` | `public function deleteExchangerate($id)` |
| `application/modules/admin/models/DbTable/Filename.php:60` | `public function deleteFilename($id)` |
| `application/modules/admin/models/DbTable/Footer.php:60` | `public function deleteFooter($id)` |
| `application/modules/admin/models/DbTable/Increment.php:60` | `public function deleteIncrement($id)` |
| `application/modules/admin/models/DbTable/Language.php:51` | `public function deleteLanguage($id)` |
| `application/modules/admin/models/DbTable/Manufacturer.php:56` | `public function deleteManufacturer($id)` |
| `application/modules/admin/models/DbTable/Module.php:55` | `public function deleteModule($id)` |
| `application/modules/admin/models/DbTable/Page.php:108` | `public function deletePage($id)` |
| `application/modules/admin/models/DbTable/Paymentmethod.php:56` | `public function deletePaymentmethod($id)` |
| `application/modules/admin/models/DbTable/Shippingmethod.php:56` | `public function deleteShippingmethod($id)` |
| `application/modules/admin/models/DbTable/Shop.php:56` | `public function deleteShop($id)` |
| `application/modules/admin/models/DbTable/Slug.php:241` | `public function deleteSlug($module, $controller, $shopid, $entityid)` |
| `application/modules/admin/models/DbTable/Slug.php:258` | `public function deleteSlugById($id)` |
| `application/modules/admin/models/DbTable/Tag.php:87` | `public function deleteTag($id)` |
| `application/modules/admin/models/DbTable/Tagentity.php:99` | `public function deleteTagentity($id)` |
| `application/modules/admin/models/DbTable/Taxrate.php:60` | `public function deleteTaxrate($id)` |
| `application/modules/admin/models/DbTable/Template.php:60` | `public function deleteTemplate($id)` |
| `application/modules/admin/models/DbTable/Textblock.php:71` | `public function deleteTextblock($id)` |
| `application/modules/admin/models/DbTable/Uom.php:73` | `public function deleteUom($id)` |
| `application/modules/admin/models/List/Categories.php:81` | `'name' => 'delete',` |
| `application/modules/admin/models/List/Clients.php:77` | `'name' => 'delete',` |
| `application/modules/admin/models/List/Countries.php:30` | `['name' => 'delete'],` |
| `application/modules/admin/models/List/Currencies.php:46` | `'name' => 'delete',` |
| `application/modules/admin/models/List/Deliverytimes.php:28` | `['name' => 'delete'],` |
| `application/modules/admin/models/List/Exports.php:51` | `['name' => 'delete'],` |
| `application/modules/admin/models/List/Footers.php:45` | `['name' => 'delete'],` |
| `application/modules/admin/models/List/Manufacturers.php:28` | `['name' => 'delete'],` |
| `application/modules/admin/models/List/Menuitems.php:85` | `'name' => 'delete',` |
| `application/modules/admin/models/List/Menus.php:55` | `['name' => 'delete'],` |
| `application/modules/admin/models/List/Modules.php:49` | `['name' => 'delete'],` |
| `application/modules/admin/models/List/Pageblocks.php:52` | `['name' => 'delete'],` |
| `application/modules/admin/models/List/Pages.php:60` | `['name' => 'delete'],` |
| `application/modules/admin/models/List/Paymentmethods.php:28` | `['name' => 'delete'],` |
| `application/modules/admin/models/List/Shippingmethods.php:28` | `['name' => 'delete'],` |
| `application/modules/admin/models/List/Shops.php:76` | `'name' => 'delete',` |
| `application/modules/admin/models/List/Slides.php:58` | `['name' => 'delete'],` |
| `application/modules/admin/models/List/Tags.php:65` | `['name' => 'delete'],` |
| `application/modules/admin/models/List/Taxrates.php:34` | `['name' => 'delete'],` |
| `application/modules/admin/models/List/Templates.php:44` | `['name' => 'delete'],` |
| `application/modules/admin/models/List/Uoms.php:33` | `['name' => 'delete'],` |
| `application/modules/admin/models/List/Users.php:55` | `'name' => 'delete',` |
| `application/modules/admin/models/List/Warehouses.php:43` | `['name' => 'delete'],` |
| `application/modules/admin/views/scripts/settings/clients.phtml:24` | `<button class="delete" onclick="deletePosition(<?php echo $client['id'] ?>)" type="button" title="<?php echo $this->translate('POSITIONS_DELETE') ?>"><span></span></button>` |
| `application/modules/admin/views/scripts/settings/countries.phtml:38` | `<?php echo $this->Button("delete", "deleteSetting(".$country['id'].", deleteConfirm)"); ?>` |
| `application/modules/admin/views/scripts/settings/manufacturers.phtml:31` | `<?php echo $this->Button("delete", "deleteSetting(".$manufactur['id'].", deleteConfirm)"); ?>` |
| `application/modules/admin/views/scripts/settings/paymentmethods.phtml:31` | `<?php echo $this->Button("delete", "deleteSetting(".$manufactur['id'].", deleteConfirm)"); ?>` |
| `application/modules/calendar/controllers/IndexController.php:256` | `public function deleteAction()` |
| `application/modules/calendar/models/DbTable/Event.php:168` | `public function deleteEvent(int $id): void` |
| `application/modules/calendar/views/scripts/index/view.phtml:27` | `<form method="post" data-autosave="false" data-calendar-delete="<?php echo $e($this->translate('CALENDAR_DELETE_CONFIRM')); ?>" action="<?php echo $e($this->url(['module' => 'calendar', 'controller' => 'index', 'action' => 'delete', 'id' => $event['id']], 'default', true)); ?>">` |
| `application/modules/campaigns/forms/Toolbar.php:35` | `'name' => 'delete',` |
| `application/modules/campaigns/forms/ToolbarInline.php:30` | `'name' => 'delete',` |
| `application/modules/campaigns/forms/ToolbarPositions.php:54` | `'name' => 'delete-selected-position',` |
| `application/modules/campaigns/forms/ToolbarPositions.php:63` | `'name' => 'delete-position',` |
| `application/modules/campaigns/forms/ToolbarPositions.php:121` | `'name' => 'delete-position-set',` |
| `application/modules/campaigns/models/DbTable/Campaignposset.php:75` | `public function deletePositionSet($id)` |
| `application/modules/campaigns/models/DbTable/Campaignposset.php:83` | `public function deletePositionSets($ids)` |
| `application/modules/campaigns/models/List/Campaigns.php:69` | `['name' => 'delete'],` |
| `application/modules/contacts/controllers/AttachmentController.php:246` | `public function deleteAction()` |
| `application/modules/contacts/forms/Toolbar.php:40` | `'name' => 'delete',` |
| `application/modules/contacts/forms/ToolbarInline.php:30` | `'name' => 'delete',` |
| `application/modules/contacts/models/DbTable/Contact.php:145` | `public function deleteContact($id)` |
| `application/modules/contacts/models/DbTable/Contactperson.php:33` | `public function deleteById(int $id): void` |
| `application/modules/contacts/models/DbTable/Emailattachment.php:522` | `public function deleteEmailattachment($id): void` |
| `application/modules/contacts/models/DbTable/Emailmessage.php:86` | `public function deleteEmailmessage($id)` |
| `application/modules/contacts/models/DbTable/Emailtracking.php:29` | `public function deleteEmailtracking($id)` |
| `application/modules/contacts/models/DbTable/Inquirytechnicalreview.php:39` | `public function delete($where) { throw new RuntimeException('Technical reviews are immutable'); }` |
| `application/modules/contacts/models/List/Contacts.php:91` | `'name' => 'delete',` |
| `application/modules/contacts/models/List/History.php:103` | `['name' => 'delete'],` |
| `application/modules/contacts/views/scripts/attachment/upload.phtml:38` | `class="dw-btn dw-btn--icon delete nolabel" aria-label="<?= $this->escape($this->translate('TOOLBAR_DELETE')); ?>"` |
| `application/modules/contacts/views/scripts/attachment/upload.phtml:39` | `onclick="deleteAttachment('<?= (int) $id; ?>', deleteConfirm, 'attachment', 'contacts', this);">` |
| `application/modules/ebay/controllers/AccountController.php:189` | `public function deleteAction()` |
| `application/modules/ebay/controllers/IndexController.php:319` | `public function deleteAction()` |
| `application/modules/ebay/controllers/ListingController.php:237` | `public function deleteAction()` |
| `application/modules/ebay/controllers/LogController.php:246` | `public function deleteAction()` |
| `application/modules/ebay/controllers/OrderController.php:237` | `public function deleteAction()` |
| `application/modules/ebay/forms/Toolbar.php:41` | `'name' => 'delete',` |
| `application/modules/ebay/forms/ToolbarInline.php:30` | `'name' => 'delete',` |
| `application/modules/ebay/models/DbTable/Account.php:82` | `public function deleteAccount($itemid)` |
| `application/modules/ebay/models/DbTable/Listing.php:74` | `public function deleteListing($id)` |
| `application/modules/ebay/models/DbTable/Listing.php:81` | `public function deleteListingByItemID($itemid)` |
| `application/modules/ebay/models/DbTable/Order.php:74` | `public function deleteEbayuser($itemid)` |
| `application/modules/items/controllers/AttributeController.php:150` | `public function deleteAction()` |
| `application/modules/items/controllers/InventoryController.php:147` | `public function deleteAction()` |
| `application/modules/items/controllers/ItemlistController.php:191` | `public function deleteAction()` |
| `application/modules/items/controllers/OptionController.php:150` | `public function deleteAction()` |
| `application/modules/items/controllers/PositionsetController.php:192` | `public function deleteAction()` |
| `application/modules/items/controllers/PositionsetController.php:212` | `$positionDb->deletePosition($position->id);` |
| `application/modules/items/controllers/PriceruleposController.php:141` | `public function deleteAction()` |
| `application/modules/items/controllers/PriceruleposController.php:167` | `$db->deletePosition($id, false);` |
| `application/modules/items/controllers/TagController.php:166` | `public function deleteAction()` |
| `application/modules/items/forms/Toolbar.php:35` | `'name' => 'delete',` |
| `application/modules/items/forms/ToolbarInline.php:23` | `'name' => 'delete',` |
| `application/modules/items/forms/ToolbarPositions.php:54` | `'name' => 'delete-selected-position',` |
| `application/modules/items/forms/ToolbarPositions.php:63` | `'name' => 'delete-position',` |
| `application/modules/items/forms/ToolbarPositions.php:121` | `'name' => 'delete-position-set',` |
| `application/modules/items/models/DbTable/Inventory.php:112` | `public function deleteInventory($id)` |
| `application/modules/items/models/DbTable/Item.php:146` | `public function deleteItem($id)` |
| `application/modules/items/models/DbTable/Itematrset.php:75` | `public function deletePositionSet($id)` |
| `application/modules/items/models/DbTable/Itematrset.php:83` | `public function deletePositionSets($ids)` |
| `application/modules/items/models/DbTable/Itematrset.php:94` | `public function deletePositionSetsByItemID($itemid)` |
| `application/modules/items/models/DbTable/Itemlist.php:87` | `public function deleteItemlist($id)` |
| `application/modules/items/models/DbTable/Itemoptset.php:75` | `public function deletePositionSet($id)` |
| `application/modules/items/models/DbTable/Itemoptset.php:83` | `public function deletePositionSets($ids)` |
| `application/modules/items/models/DbTable/Itemoptset.php:94` | `public function deletePositionSetsByItemID($itemid)` |
| `application/modules/items/models/DbTable/Itemvariantopt.php:60` | `public function deleteOption(` |
| `application/modules/items/models/DbTable/Pricerule.php:93` | `public function deletePricerule($id)` |
| `application/modules/items/models/DbTable/Technicalrevision.php:11` | `final public function delete($where) { throw new LogicException('Technical revisions cannot be deleted'); }` |
| `application/modules/items/models/List/Inventories.php:78` | `'name' => 'delete',` |
| `application/modules/items/models/List/Itemlists.php:26` | `['name' => 'delete'],` |
| `application/modules/items/models/List/Items.php:84` | `'name' => 'delete',` |
| `application/modules/items/models/List/Ledgers.php:72` | `'name' => 'delete',` |
| `application/modules/items/models/List/Movements.php:93` | `['name' => 'delete'],` |
| `application/modules/items/models/List/Pricerules.php:72` | `['name' => 'delete'],` |
| `application/modules/items/models/List/Stockplannings.php:40` | `'elements' => [['name' => 'edit'], ['name' => 'copy'], ['name' => 'delete']],` |
| `application/modules/items/views/helpers/Images.php:27` | `'action' => 'delete',` |
| `application/modules/processes/controllers/PositionsetController.php:200` | `public function deleteAction()` |
| `application/modules/processes/controllers/PositionsetController.php:230` | `$positionDb->deletePosition($position->id, false);` |
| `application/modules/processes/forms/Toolbar.php:35` | `'name' => 'delete',` |
| `application/modules/processes/forms/ToolbarInline.php:30` | `'name' => 'delete',` |
| `application/modules/processes/forms/ToolbarPositions.php:54` | `'name' => 'delete-selected-position',` |
| `application/modules/processes/forms/ToolbarPositions.php:63` | `'name' => 'delete-position',` |
| `application/modules/processes/forms/ToolbarPositions.php:121` | `'name' => 'delete-position-set',` |
| `application/modules/processes/models/DbTable/Processposset.php:75` | `public function deletePositionSet($id)` |
| `application/modules/processes/models/DbTable/Processposset.php:83` | `public function deletePositionSets($ids)` |
| `application/modules/processes/models/List/Processes.php:116` | `['name' => 'delete'],` |
| `application/modules/purchases/controllers/PositionsetController.php:200` | `public function deleteAction()` |
| `application/modules/purchases/controllers/PositionsetController.php:230` | `$positionDb->deletePosition($position->id, false);` |
| `application/modules/purchases/forms/Toolbar.php:44` | `'name' => 'delete',` |
| `application/modules/purchases/forms/ToolbarInline.php:30` | `'name' => 'delete',` |
| `application/modules/purchases/forms/ToolbarPositions.php:54` | `'name' => 'delete-selected-position',` |
| `application/modules/purchases/forms/ToolbarPositions.php:63` | `'name' => 'delete-position',` |
| `application/modules/purchases/forms/ToolbarPositions.php:121` | `'name' => 'delete-position-set',` |
| `application/modules/purchases/models/DbTable/Purchaseorderposset.php:75` | `public function deletePositionSet($id)` |
| `application/modules/purchases/models/DbTable/Purchaseorderposset.php:83` | `public function deletePositionSets($ids)` |
| `application/modules/purchases/models/DbTable/Quoterequestposset.php:75` | `public function deletePositionSet($id)` |
| `application/modules/purchases/models/DbTable/Quoterequestposset.php:83` | `public function deletePositionSets($ids)` |
| `application/modules/purchases/models/List/Purchaseorders.php:110` | `['name' => 'delete'],` |
| `application/modules/purchases/models/List/Quoterequests.php:110` | `['name' => 'delete'],` |
| `application/modules/sales/controllers/PositionsetController.php:201` | `public function deleteAction()` |
| `application/modules/sales/controllers/PositionsetController.php:231` | `$positionDb->deletePosition($position->id, false);` |
| `application/modules/sales/forms/Toolbar.php:44` | `'name' => 'delete',` |
| `application/modules/sales/forms/ToolbarInline.php:30` | `'name' => 'delete',` |
| `application/modules/sales/forms/ToolbarPositions.php:54` | `'name' => 'delete-selected-position',` |
| `application/modules/sales/forms/ToolbarPositions.php:63` | `'name' => 'delete-position',` |
| `application/modules/sales/forms/ToolbarPositions.php:121` | `'name' => 'delete-position-set',` |
| `application/modules/sales/models/DbTable/Creditnoteposset.php:75` | `public function deletePositionSet($id)` |
| `application/modules/sales/models/DbTable/Creditnoteposset.php:83` | `public function deletePositionSets($ids)` |
| `application/modules/sales/models/DbTable/Deliveryorderposset.php:75` | `public function deletePositionSet($id)` |
| `application/modules/sales/models/DbTable/Deliveryorderposset.php:83` | `public function deletePositionSets($ids)` |
| `application/modules/sales/models/DbTable/Invoiceposset.php:75` | `public function deletePositionSet($id)` |
| `application/modules/sales/models/DbTable/Invoiceposset.php:83` | `public function deletePositionSets($ids)` |
| `application/modules/sales/models/DbTable/Quoteposset.php:75` | `public function deletePositionSet($id)` |
| `application/modules/sales/models/DbTable/Quoteposset.php:83` | `public function deletePositionSets($ids)` |
| `application/modules/sales/models/DbTable/Reminderposset.php:75` | `public function deletePositionSet($id)` |
| `application/modules/sales/models/DbTable/Reminderposset.php:83` | `public function deletePositionSets($ids)` |
| `application/modules/sales/models/DbTable/Salesorderposset.php:75` | `public function deletePositionSet($id)` |
| `application/modules/sales/models/DbTable/Salesorderposset.php:83` | `public function deletePositionSets($ids)` |
| `application/modules/sales/models/List/Creditnotes.php:110` | `['name' => 'delete'],` |
| `application/modules/sales/models/List/Deliveryorders.php:110` | `['name' => 'delete'],` |
| `application/modules/sales/models/List/Invoices.php:110` | `['name' => 'delete'],` |
| `application/modules/sales/models/List/Quotes.php:119` | `['name' => 'delete'],` |
| `application/modules/sales/models/List/Reminders.php:110` | `['name' => 'delete'],` |
| `application/modules/sales/models/List/Salesorders.php:110` | `['name' => 'delete'],` |
| `application/modules/shops/controllers/AccountController.php:191` | `public function deleteAction()` |
| `application/modules/shops/controllers/LogController.php:200` | `public function deleteAction()` |
| `application/modules/shops/forms/Toolbar.php:41` | `'name' => 'delete',` |
| `application/modules/shops/models/DbTable/Account.php:73` | `public function deleteAccount($itemid)` |
| `application/modules/shops/models/DbTable/Order.php:207` | `public function deleteOrder($itemid)` |
| `application/modules/shops/views/scripts/cart/index.phtml:28` | `<div class="cart-actions"><button class="btn btn-danger btn-sm remove-item" type="button" data-id="<?php echo (int)$id; ?>" aria-label="<?php echo $this->escape($this->translate('SHOPS_REMOVE') . ' ' . $item['title']); ?>"><?php echo $this->translate('SHOPS_REMOVE'); ?></button></div>` |
| `application/modules/statistics/models/DbTable/Archive.php:39` | `public function deleteArchive($id)` |
| `application/modules/tasks/forms/Toolbar.php:35` | `'name' => 'delete',` |
| `application/modules/tasks/forms/ToolbarInline.php:30` | `'name' => 'delete',` |
| `application/modules/tasks/forms/ToolbarPositions.php:54` | `'name' => 'delete-selected-position',` |
| `application/modules/tasks/forms/ToolbarPositions.php:63` | `'name' => 'delete-position',` |
| `application/modules/tasks/forms/ToolbarPositions.php:121` | `'name' => 'delete-position-set',` |
| `application/modules/tasks/models/DbTable/Taskposset.php:75` | `public function deletePositionSet($id)` |
| `application/modules/tasks/models/DbTable/Taskposset.php:83` | `public function deletePositionSets($ids)` |
| `application/modules/tasks/models/List/Tasks.php:80` | `'name' => 'delete',` |
| `application/views/helpers/Media.php:178` | `protected function deleteUrl($v, int $parentId, array $file, string $path): string` |
| `application/views/helpers/Media.php:183` | `'action' => 'delete',` |
| `application/views/helpers/MultiForm.php:182` | `. ' class="dw-btn dw-btn--icon delete"'` |
| `application/views/helpers/MultiForm.php:183` | `. ' data-action="delete"'` |
| `application/views/scripts/partials/downloads.phtml:40` | `<button type="button" class="dw-btn dw-btn--icon delete nolabel" aria-label="<?= $this->escape($this->translate('TOOLBAR_DELETE')); ?>"` |
| `application/views/scripts/partials/downloads.phtml:41` | `onclick="deleteAttachment('<?= $attachment['id']; ?>', deleteConfirm, 'attachment', 'contacts', this);">` |
| `application/views/scripts/partials/email-messages.phtml:66` | `class="dw-btn dw-btn--icon delete nolabel" aria-label="<?= $this->escape($this->translate('TOOLBAR_DELETE')); ?>"` |
| `application/views/scripts/partials/email-messages.phtml:67` | `onclick="deleteAttachment('<?= $this->escape($attachmentId); ?>', deleteConfirm, 'attachment', 'contacts', this);">` |
| `install/config/migrations/1.1.8-1.1.9/001-shop-shipping.sql:20` | `CONSTRAINT &#96;shippingclass_shop&#96; FOREIGN KEY (&#96;clientid&#96;,&#96;shopid&#96;) REFERENCES &#96;shop&#96; (&#96;clientid&#96;,&#96;id&#96;) ON DELETE RESTRICT ON UPDATE RESTRICT` |
| `install/config/migrations/1.1.8-1.1.9/001-shop-shipping.sql:38` | `CONSTRAINT &#96;shippingzone_shop&#96; FOREIGN KEY (&#96;clientid&#96;,&#96;shopid&#96;) REFERENCES &#96;shop&#96; (&#96;clientid&#96;,&#96;id&#96;) ON DELETE RESTRICT ON UPDATE RESTRICT` |
| `install/config/migrations/1.1.8-1.1.9/001-shop-shipping.sql:61` | `CONSTRAINT &#96;shippingtariff_shop&#96; FOREIGN KEY (&#96;clientid&#96;,&#96;shopid&#96;) REFERENCES &#96;shop&#96; (&#96;clientid&#96;,&#96;id&#96;) ON DELETE RESTRICT ON UPDATE RESTRICT,` |
| `install/config/migrations/1.1.8-1.1.9/001-shop-shipping.sql:62` | `CONSTRAINT &#96;shippingtariff_class&#96; FOREIGN KEY (&#96;clientid&#96;,&#96;shopid&#96;,&#96;classid&#96;) REFERENCES &#96;shopshippingclass&#96; (&#96;clientid&#96;,&#96;shopid&#96;,&#96;id&#96;) ON DELETE RESTRICT ON UPDATE RESTRICT,` |
| `install/config/migrations/1.1.8-1.1.9/001-shop-shipping.sql:63` | `CONSTRAINT &#96;shippingtariff_zone&#96; FOREIGN KEY (&#96;clientid&#96;,&#96;shopid&#96;,&#96;zoneid&#96;) REFERENCES &#96;shopshippingzone&#96; (&#96;clientid&#96;,&#96;shopid&#96;,&#96;id&#96;) ON DELETE RESTRICT ON UPDATE RESTRICT` |
| `install/config/migrations/1.1.8-1.1.9/001-shop-shipping.sql:84` | `CONSTRAINT &#96;shippingitem_item&#96; FOREIGN KEY (&#96;clientid&#96;,&#96;itemid&#96;) REFERENCES &#96;item&#96; (&#96;clientid&#96;,&#96;id&#96;) ON DELETE RESTRICT ON UPDATE RESTRICT,` |
| `install/config/migrations/1.1.8-1.1.9/001-shop-shipping.sql:85` | `CONSTRAINT &#96;shippingitem_class&#96; FOREIGN KEY (&#96;clientid&#96;,&#96;shopid&#96;,&#96;classid&#96;) REFERENCES &#96;shopshippingclass&#96; (&#96;clientid&#96;,&#96;shopid&#96;,&#96;id&#96;) ON DELETE RESTRICT ON UPDATE RESTRICT,` |
| `install/config/migrations/1.1.8-1.1.9/001-shop-shipping.sql:86` | `CONSTRAINT &#96;shippingitem_shop&#96; FOREIGN KEY (&#96;clientid&#96;,&#96;shopid&#96;) REFERENCES &#96;shop&#96; (&#96;clientid&#96;,&#96;id&#96;) ON DELETE RESTRICT ON UPDATE RESTRICT` |
| `install/config/migrations/1.1.8-1.1.9/001-shop-shipping.sql:112` | `CONSTRAINT &#96;shippingcombination_shop&#96; FOREIGN KEY (&#96;clientid&#96;,&#96;shopid&#96;) REFERENCES &#96;shop&#96; (&#96;clientid&#96;,&#96;id&#96;) ON DELETE RESTRICT ON UPDATE RESTRICT,` |
| `install/config/migrations/1.1.8-1.1.9/001-shop-shipping.sql:113` | `CONSTRAINT &#96;shippingcombination_host&#96; FOREIGN KEY (&#96;clientid&#96;,&#96;shopid&#96;,&#96;hostclassid&#96;) REFERENCES &#96;shopshippingclass&#96; (&#96;clientid&#96;,&#96;shopid&#96;,&#96;id&#96;) ON DELETE RESTRICT ON UPDATE RESTRICT,` |
| `install/config/migrations/1.1.8-1.1.9/001-shop-shipping.sql:114` | `CONSTRAINT &#96;shippingcombination_guest&#96; FOREIGN KEY (&#96;clientid&#96;,&#96;shopid&#96;,&#96;guestclassid&#96;) REFERENCES &#96;shopshippingclass&#96; (&#96;clientid&#96;,&#96;shopid&#96;,&#96;id&#96;) ON DELETE RESTRICT ON UPDATE RESTRICT` |
| `install/config/structure.sql:125` | `CONSTRAINT &#96;calendarparticipant_event&#96; FOREIGN KEY (&#96;eventid&#96;) REFERENCES &#96;calendarevent&#96; (&#96;id&#96;) ON DELETE RESTRICT ON UPDATE RESTRICT` |
| `install/config/structure.sql:3373` | `CONSTRAINT &#96;technicaldataset_client&#96; FOREIGN KEY (&#96;clientid&#96;) REFERENCES &#96;client&#96; (&#96;id&#96;) ON DELETE RESTRICT ON UPDATE RESTRICT,` |
| `install/config/structure.sql:3374` | `CONSTRAINT &#96;technicaldataset_previous&#96; FOREIGN KEY (&#96;clientid&#96;, &#96;supersedesid&#96;) REFERENCES &#96;technicaldataset&#96; (&#96;clientid&#96;, &#96;id&#96;) ON DELETE RESTRICT ON UPDATE RESTRICT` |
| `install/config/structure.sql:3403` | `CONSTRAINT &#96;itemtechnicalprofile_client&#96; FOREIGN KEY (&#96;clientid&#96;) REFERENCES &#96;client&#96; (&#96;id&#96;) ON DELETE RESTRICT ON UPDATE RESTRICT,` |
| `install/config/structure.sql:3404` | `CONSTRAINT &#96;itemtechnicalprofile_item&#96; FOREIGN KEY (&#96;itemid&#96;) REFERENCES &#96;item&#96; (&#96;id&#96;) ON DELETE RESTRICT ON UPDATE RESTRICT,` |
| `install/config/structure.sql:3405` | `CONSTRAINT &#96;itemtechnicalprofile_dataset&#96; FOREIGN KEY (&#96;clientid&#96;, &#96;datasetid&#96;) REFERENCES &#96;technicaldataset&#96; (&#96;clientid&#96;, &#96;id&#96;) ON DELETE RESTRICT ON UPDATE RESTRICT,` |
| `install/config/structure.sql:3406` | `CONSTRAINT &#96;itemtechnicalprofile_previous&#96; FOREIGN KEY (&#96;clientid&#96;, &#96;supersedesid&#96;) REFERENCES &#96;itemtechnicalprofile&#96; (&#96;clientid&#96;, &#96;id&#96;) ON DELETE RESTRICT ON UPDATE RESTRICT` |
| `install/config/structure.sql:3437` | `CONSTRAINT &#96;inquirytechnicalreview_client&#96; FOREIGN KEY (&#96;clientid&#96;) REFERENCES &#96;client&#96; (&#96;id&#96;) ON DELETE RESTRICT ON UPDATE RESTRICT,` |
| `install/config/structure.sql:3438` | `CONSTRAINT &#96;inquirytechnicalreview_inquiry&#96; FOREIGN KEY (&#96;inquiryid&#96;) REFERENCES &#96;shopinquirydata&#96; (&#96;id&#96;) ON DELETE RESTRICT ON UPDATE RESTRICT,` |
| `install/config/structure.sql:3439` | `CONSTRAINT &#96;inquirytechnicalreview_item&#96; FOREIGN KEY (&#96;itemid&#96;) REFERENCES &#96;item&#96; (&#96;id&#96;) ON DELETE RESTRICT ON UPDATE RESTRICT,` |
| `install/config/structure.sql:3440` | `CONSTRAINT &#96;inquirytechnicalreview_dataset&#96; FOREIGN KEY (&#96;itemsclientid&#96;, &#96;datasetid&#96;) REFERENCES &#96;technicaldataset&#96; (&#96;clientid&#96;, &#96;id&#96;) ON DELETE RESTRICT ON UPDATE RESTRICT,` |
| `install/config/structure.sql:3441` | `CONSTRAINT &#96;inquirytechnicalreview_previous&#96; FOREIGN KEY (&#96;clientid&#96;, &#96;inquiryid&#96;, &#96;previousid&#96;) REFERENCES &#96;inquirytechnicalreview&#96; (&#96;clientid&#96;, &#96;inquiryid&#96;, &#96;id&#96;) ON DELETE RESTRICT ON UPDATE RESTRICT` |
| `install/config/structure.sql:3493` | `CONSTRAINT &#96;invoicecorrection_invoice&#96; FOREIGN KEY (&#96;invoiceid&#96;) REFERENCES &#96;invoice&#96; (&#96;id&#96;) ON DELETE RESTRICT ON UPDATE RESTRICT,` |
| `install/config/structure.sql:3494` | `CONSTRAINT &#96;invoicecorrection_previous&#96; FOREIGN KEY (&#96;clientid&#96;,&#96;invoiceid&#96;,&#96;previousid&#96;) REFERENCES &#96;invoicecorrection&#96; (&#96;clientid&#96;,&#96;invoiceid&#96;,&#96;id&#96;) ON DELETE RESTRICT ON UPDATE RESTRICT` |
| `install/config/structure.sql:3527` | `CONSTRAINT &#96;shippingclass_shop&#96; FOREIGN KEY (&#96;clientid&#96;,&#96;shopid&#96;) REFERENCES &#96;shop&#96; (&#96;clientid&#96;,&#96;id&#96;) ON DELETE RESTRICT ON UPDATE RESTRICT` |
| `install/config/structure.sql:3545` | `CONSTRAINT &#96;shippingzone_shop&#96; FOREIGN KEY (&#96;clientid&#96;,&#96;shopid&#96;) REFERENCES &#96;shop&#96; (&#96;clientid&#96;,&#96;id&#96;) ON DELETE RESTRICT ON UPDATE RESTRICT` |
| `install/config/structure.sql:3568` | `CONSTRAINT &#96;shippingtariff_shop&#96; FOREIGN KEY (&#96;clientid&#96;,&#96;shopid&#96;) REFERENCES &#96;shop&#96; (&#96;clientid&#96;,&#96;id&#96;) ON DELETE RESTRICT ON UPDATE RESTRICT,` |
| `install/config/structure.sql:3569` | `CONSTRAINT &#96;shippingtariff_class&#96; FOREIGN KEY (&#96;clientid&#96;,&#96;shopid&#96;,&#96;classid&#96;) REFERENCES &#96;shopshippingclass&#96; (&#96;clientid&#96;,&#96;shopid&#96;,&#96;id&#96;) ON DELETE RESTRICT ON UPDATE RESTRICT,` |
| `install/config/structure.sql:3570` | `CONSTRAINT &#96;shippingtariff_zone&#96; FOREIGN KEY (&#96;clientid&#96;,&#96;shopid&#96;,&#96;zoneid&#96;) REFERENCES &#96;shopshippingzone&#96; (&#96;clientid&#96;,&#96;shopid&#96;,&#96;id&#96;) ON DELETE RESTRICT ON UPDATE RESTRICT` |
| `install/config/structure.sql:3591` | `CONSTRAINT &#96;shippingitem_item&#96; FOREIGN KEY (&#96;clientid&#96;,&#96;itemid&#96;) REFERENCES &#96;item&#96; (&#96;clientid&#96;,&#96;id&#96;) ON DELETE RESTRICT ON UPDATE RESTRICT,` |
| `install/config/structure.sql:3592` | `CONSTRAINT &#96;shippingitem_class&#96; FOREIGN KEY (&#96;clientid&#96;,&#96;shopid&#96;,&#96;classid&#96;) REFERENCES &#96;shopshippingclass&#96; (&#96;clientid&#96;,&#96;shopid&#96;,&#96;id&#96;) ON DELETE RESTRICT ON UPDATE RESTRICT,` |
| `install/config/structure.sql:3593` | `CONSTRAINT &#96;shippingitem_shop&#96; FOREIGN KEY (&#96;clientid&#96;,&#96;shopid&#96;) REFERENCES &#96;shop&#96; (&#96;clientid&#96;,&#96;id&#96;) ON DELETE RESTRICT ON UPDATE RESTRICT` |
| `install/config/structure.sql:3619` | `CONSTRAINT &#96;shippingcombination_shop&#96; FOREIGN KEY (&#96;clientid&#96;,&#96;shopid&#96;) REFERENCES &#96;shop&#96; (&#96;clientid&#96;,&#96;id&#96;) ON DELETE RESTRICT ON UPDATE RESTRICT,` |
| `install/config/structure.sql:3620` | `CONSTRAINT &#96;shippingcombination_host&#96; FOREIGN KEY (&#96;clientid&#96;,&#96;shopid&#96;,&#96;hostclassid&#96;) REFERENCES &#96;shopshippingclass&#96; (&#96;clientid&#96;,&#96;shopid&#96;,&#96;id&#96;) ON DELETE RESTRICT ON UPDATE RESTRICT,` |
| `install/config/structure.sql:3621` | `CONSTRAINT &#96;shippingcombination_guest&#96; FOREIGN KEY (&#96;clientid&#96;,&#96;shopid&#96;,&#96;guestclassid&#96;) REFERENCES &#96;shopshippingclass&#96; (&#96;clientid&#96;,&#96;shopid&#96;,&#96;id&#96;) ON DELETE RESTRICT ON UPDATE RESTRICT` |
| `install/config/update-1.1.7-1.1.8.sql:261` | `CONSTRAINT &#96;technicaldataset_client&#96; FOREIGN KEY (&#96;clientid&#96;) REFERENCES &#96;client&#96; (&#96;id&#96;) ON DELETE RESTRICT ON UPDATE RESTRICT,` |
| `install/config/update-1.1.7-1.1.8.sql:262` | `CONSTRAINT &#96;technicaldataset_previous&#96; FOREIGN KEY (&#96;clientid&#96;, &#96;supersedesid&#96;) REFERENCES &#96;technicaldataset&#96; (&#96;clientid&#96;, &#96;id&#96;) ON DELETE RESTRICT ON UPDATE RESTRICT` |
| `install/config/update-1.1.7-1.1.8.sql:291` | `CONSTRAINT &#96;itemtechnicalprofile_client&#96; FOREIGN KEY (&#96;clientid&#96;) REFERENCES &#96;client&#96; (&#96;id&#96;) ON DELETE RESTRICT ON UPDATE RESTRICT,` |
| `install/config/update-1.1.7-1.1.8.sql:292` | `CONSTRAINT &#96;itemtechnicalprofile_item&#96; FOREIGN KEY (&#96;itemid&#96;) REFERENCES &#96;item&#96; (&#96;id&#96;) ON DELETE RESTRICT ON UPDATE RESTRICT,` |
| `install/config/update-1.1.7-1.1.8.sql:293` | `CONSTRAINT &#96;itemtechnicalprofile_dataset&#96; FOREIGN KEY (&#96;clientid&#96;, &#96;datasetid&#96;) REFERENCES &#96;technicaldataset&#96; (&#96;clientid&#96;, &#96;id&#96;) ON DELETE RESTRICT ON UPDATE RESTRICT,` |
| `install/config/update-1.1.7-1.1.8.sql:294` | `CONSTRAINT &#96;itemtechnicalprofile_previous&#96; FOREIGN KEY (&#96;clientid&#96;, &#96;supersedesid&#96;) REFERENCES &#96;itemtechnicalprofile&#96; (&#96;clientid&#96;, &#96;id&#96;) ON DELETE RESTRICT ON UPDATE RESTRICT` |
| `install/config/update-1.1.7-1.1.8.sql:325` | `CONSTRAINT &#96;inquirytechnicalreview_client&#96; FOREIGN KEY (&#96;clientid&#96;) REFERENCES &#96;client&#96; (&#96;id&#96;) ON DELETE RESTRICT ON UPDATE RESTRICT,` |
| `install/config/update-1.1.7-1.1.8.sql:326` | `CONSTRAINT &#96;inquirytechnicalreview_inquiry&#96; FOREIGN KEY (&#96;inquiryid&#96;) REFERENCES &#96;shopinquirydata&#96; (&#96;id&#96;) ON DELETE RESTRICT ON UPDATE RESTRICT,` |
| `install/config/update-1.1.7-1.1.8.sql:327` | `CONSTRAINT &#96;inquirytechnicalreview_item&#96; FOREIGN KEY (&#96;itemid&#96;) REFERENCES &#96;item&#96; (&#96;id&#96;) ON DELETE RESTRICT ON UPDATE RESTRICT,` |
| `install/config/update-1.1.7-1.1.8.sql:328` | `CONSTRAINT &#96;inquirytechnicalreview_dataset&#96; FOREIGN KEY (&#96;itemsclientid&#96;, &#96;datasetid&#96;) REFERENCES &#96;technicaldataset&#96; (&#96;clientid&#96;, &#96;id&#96;) ON DELETE RESTRICT ON UPDATE RESTRICT,` |
| `install/config/update-1.1.7-1.1.8.sql:329` | `CONSTRAINT &#96;inquirytechnicalreview_previous&#96; FOREIGN KEY (&#96;clientid&#96;, &#96;inquiryid&#96;, &#96;previousid&#96;) REFERENCES &#96;inquirytechnicalreview&#96; (&#96;clientid&#96;, &#96;inquiryid&#96;, &#96;id&#96;) ON DELETE RESTRICT ON UPDATE RESTRICT` |
| `install/config/update-1.1.7-1.1.8.sql:381` | `CONSTRAINT &#96;calendarparticipant_event&#96; FOREIGN KEY (&#96;eventid&#96;) REFERENCES &#96;calendarevent&#96; (&#96;id&#96;) ON DELETE RESTRICT ON UPDATE RESTRICT` |
| `install/config/update-1.1.7-1.1.8.sql:441` | `CONSTRAINT &#96;invoicecorrection_invoice&#96; FOREIGN KEY (&#96;invoiceid&#96;) REFERENCES &#96;invoice&#96; (&#96;id&#96;) ON DELETE RESTRICT ON UPDATE RESTRICT,` |
| `install/config/update-1.1.7-1.1.8.sql:442` | `CONSTRAINT &#96;invoicecorrection_previous&#96; FOREIGN KEY (&#96;clientid&#96;,&#96;invoiceid&#96;,&#96;previousid&#96;) REFERENCES &#96;invoicecorrection&#96; (&#96;clientid&#96;,&#96;invoiceid&#96;,&#96;id&#96;) ON DELETE RESTRICT ON UPDATE RESTRICT` |
| `js/calendar.js:76` | `$(document).on('submit', '[data-calendar-delete]', function (event) {` |
| `js/calendar.js:77` | `if (!window.confirm($(this).attr('data-calendar-delete'))) event.preventDefault();` |
| `js/global.js:1463` | `function trash(ids, message, type, cmodule, button) {` |
| `js/global.js:1524` | `function deleteAttachment(ids, message, type, cmodule, button) {` |
| `js/global.js:1752` | `function deletePosition(parent, type, positionID, setid, masterid, button) {` |
| `js/global.js:1870` | `function deleteSet(parent, type, setid, button) {` |
| `js/global.js:1925` | `function deletePriceRule(parent, type, priceRuleId) {` |
| `js/global.js:2692` | `function deleteEntity(ids, target, context, button) {` |
| `js/global.js:2716` | `return trash(` |
| `js/global.js:3384` | `deletePosition(selection.parent, selection.type, selection.id, selection.setid, selection.masterid, $button);` |
| `js/global.js:3409` | `deleteSet(selection.parent, selection.type, selection.setid, $button);` |
| `js/global.js:3526` | `return trash(selection.ids, deleteConfirm, selection.controller, selection.module, $button);` |
| `js/settings.js:43` | `function deleteSetting(id, message){` |
| `library/DEEC/Controller/Action.php:803` | `public function deleteAction()` |
| `library/DEEC/Controller/MultiEntityAction.php:395` | `public function deleteAction()` |
| `library/DEEC/Controller/PositionAction.php:1153` | `public function deleteAction()` |
| `library/DEEC/Feedback.php:204` | `public function deleteRequest(array $feedback): void` |
| `library/DEEC/Model/DbTable/Entity.php:437` | `public function deleteById(int $id): void` |
| `library/DEEC/Model/DbTable/Entity.php:442` | `public function deleteByIds(array $ids): int` |
| `library/DEEC/Model/DbTable/Position.php:239` | `public function deletePosition(int $id, bool $transaction = true): void` |
| `library/DEEC/Model/DbTable/Position.php:244` | `public function deletePositions(array $ids, bool $transaction = true): void` |
| `library/DEEC/Model/DbTable/Position.php:300` | `public function deletePositionsByParentId(` |
| `library/DEEC/Site/Router.php:264` | `'action' => 'remove'` |
| `library/DEEC/Site/Router.php:273` | `'action' => 'clear'` |
| `tools/migrations/Migrator.php:51` | `preg_match('/ON DELETE (RESTRICT&#124;CASCADE&#124;SET NULL&#124;NO ACTION&#124;SET DEFAULT)/i', $key[6], $delete);` |

## Mutationsstellen, Modelle, Services und Dateioperationen

| Quelle | Beleg |
|---|---|
| `application/controllers/MediaController.php:120` | `register_shutdown_function(static function () use ($download): void { if (is_file($download['path'])) unlink($download['path']); });` |
| `application/controllers/MediaController.php:142` | `if ($download && is_file($download['path'])) unlink($download['path']);` |
| `application/controllers/MediaController.php:369` | `unlink($filePath);` |
| `application/controllers/MediaController.php:374` | `$mediaModel->deleteMedia($id);` |
| `application/controllers/TrashController.php:167` | `$mainModel->deleteById($id);` |
| `application/controllers/TrashController.php:177` | `$positionsDb->deleteById((int)$position['id']);` |
| `application/controllers/TrashController.php:183` | `$ebayListingDb->deleteListingByItemID($id);` |
| `application/controllers/TrashController.php:196` | `$ledgerDb->deleteLedger($ledger->id);` |
| `application/controllers/TrashController.php:204` | `$addressDb->deleteById((int)$address['id']);` |
| `application/controllers/TrashController.php:209` | `$phoneDb->deleteById((int)$phone['id']);` |
| `application/controllers/TrashController.php:214` | `$emailDb->deleteById((int)$email['id']);` |
| `application/controllers/TrashController.php:219` | `$internetDb->deleteById((int)$internet['id']);` |
| `application/controllers/TrashController.php:224` | `$bankaccountDb->deleteById((int)$bankaccount['id']);` |
| `application/controllers/TrashController.php:229` | `$contactpersonDb->deleteById((int)$contactperson['id']);` |
| `application/controllers/TrashController.php:236` | `$commentDb->deleteComment((int)$comment['id']);` |
| `application/controllers/TrashController.php:242` | `$tagModel->deleteTags('contacts', 'contact', $id);` |
| `application/controllers/TrashController.php:250` | `$permissionDb->deleteById(` |
| `application/controllers/helpers/Email.php:371` | `$feedback['service']->deleteRequest($feedback['request']);` |
| `application/models/DbTable/Comment.php:57` | `$data = array('deleted' => 1);` |
| `application/models/DbTable/Media.php:126` | `$data = array('deleted' => 1);` |
| `application/models/DbTable/Media.php:133` | `$data = array('deleted' => 1);` |
| `application/models/DbTable/Tagentity.php:136` | `$this->prepareUpdateData(['deleted' => 1]),` |
| `application/models/DbTable/Tagentity.php:172` | `$this->updateById((int)$id, array('deleted' => 1));` |
| `application/modules/admin/controllers/CategoryController.php:211` | `$slugDb->deleteSlug('shops', 'category', (int)$row['shopid'], $id);` |
| `application/modules/admin/controllers/ExportController.php:239` | `if (unlink($filePath.$exportedFiles[$id]['name'])) {` |
| `application/modules/admin/controllers/ExportController.php:347` | `unlink($fullPath);` |
| `application/modules/admin/controllers/ExportController.php:451` | `unlink($filePath.$fileName);` |
| `application/modules/admin/controllers/MenuitemController.php:200` | `$slugDb->deleteSlug('shops', 'menuitem', $shopId, $id);` |
| `application/modules/admin/controllers/PageController.php:172` | `$slugDb->deleteSlug('shops', 'page', (int)$row['shopid'], $id);` |
| `application/modules/admin/controllers/SlideController.php:37` | `$this->deleteMedia($id);` |
| `application/modules/admin/controllers/SlideController.php:63` | `$mediaDb->deleteMediaByParentID($slideId, 'shops', 'slide');` |
| `application/modules/admin/controllers/TagController.php:377` | `$slugDb->deleteSlug('shops', 'tag', (int)$row['shopid'], $id);` |
| `application/modules/admin/controllers/UserController.php:119` | `$permissionDb->deleteById(` |
| `application/modules/admin/models/DbTable/Category.php:111` | `$data['deleted'] = 1;` |
| `application/modules/admin/models/DbTable/Config.php:70` | `$data['deleted'] = 1;` |
| `application/modules/admin/models/DbTable/Country.php:57` | `$this->delete($this->getEntityWhere((int)$id));` |
| `application/modules/admin/models/DbTable/Currency.php:63` | `$data['deleted'] = 1;` |
| `application/modules/admin/models/DbTable/Deliverytime.php:59` | `$data['deleted'] = 1;` |
| `application/modules/admin/models/DbTable/Exchangerate.php:50` | `$data['deleted'] = 1;` |
| `application/modules/admin/models/DbTable/Filename.php:63` | `$data['deleted'] = 1;` |
| `application/modules/admin/models/DbTable/Footer.php:63` | `$data['deleted'] = 1;` |
| `application/modules/admin/models/DbTable/Increment.php:63` | `$data['deleted'] = 1;` |
| `application/modules/admin/models/DbTable/Language.php:54` | `$data['deleted'] = 1;` |
| `application/modules/admin/models/DbTable/Manufacturer.php:59` | `$data['deleted'] = 1;` |
| `application/modules/admin/models/DbTable/Module.php:58` | `$data['deleted'] = 1;` |
| `application/modules/admin/models/DbTable/Page.php:111` | `$data['deleted'] = 1;` |
| `application/modules/admin/models/DbTable/Paymentmethod.php:59` | `$data['deleted'] = 1;` |
| `application/modules/admin/models/DbTable/Shippingmethod.php:59` | `$data['deleted'] = 1;` |
| `application/modules/admin/models/DbTable/Shop.php:59` | `$data['deleted'] = 1;` |
| `application/modules/admin/models/DbTable/Slug.php:199` | `$this->deleteSlugById((int)$existing['id']);` |
| `application/modules/admin/models/DbTable/Slug.php:255` | `$this->update(array('deleted' => 1), $where);` |
| `application/modules/admin/models/DbTable/Slug.php:261` | `'deleted' => 1,` |
| `application/modules/admin/models/DbTable/Slugredirect.php:131` | `'deleted' => 1,` |
| `application/modules/admin/models/DbTable/Tag.php:90` | `$data['deleted'] = 1;` |
| `application/modules/admin/models/DbTable/Tagentity.php:102` | `$data['deleted'] = 1;` |
| `application/modules/admin/models/DbTable/Taxrate.php:63` | `$data['deleted'] = 1;` |
| `application/modules/admin/models/DbTable/Template.php:63` | `$data['deleted'] = 1;` |
| `application/modules/admin/models/DbTable/Textblock.php:74` | `$data['deleted'] = 1;` |
| `application/modules/admin/models/DbTable/Uom.php:76` | `$data['deleted'] = 1;` |
| `application/modules/calendar/controllers/IndexController.php:262` | `$this->events->deleteEvent($this->id());` |
| `application/modules/calendar/models/DbTable/Event.php:172` | `$this->update(['deleted' => 1, 'modified' => gmdate('Y-m-d H:i:s'), 'modifiedby' => $this->actor], $this->ownedWhere($id));` |
| `application/modules/calendar/models/Invitation.php:72` | `} finally { unlink($path); }` |
| `application/modules/calendar/models/Invitation.php:76` | `} catch (Throwable $e) { $db->rollBack(); foreach ($createdPaths as $path) if (is_file($path) && !is_link($path)) unlink($path); throw $e; }` |
| `application/modules/campaigns/models/DbTable/Campaignposset.php:78` | `'deleted' => 1` |
| `application/modules/campaigns/models/DbTable/Campaignposset.php:86` | `'deleted' => 1` |
| `application/modules/contacts/controllers/AttachmentController.php:88` | `unlink($path);` |
| `application/modules/contacts/controllers/AttachmentController.php:102` | `unlink($path);` |
| `application/modules/contacts/controllers/AttachmentController.php:113` | `foreach(new FilesystemIterator($staging) as $file) unlink($file->getPathname());` |
| `application/modules/contacts/controllers/AttachmentController.php:114` | `rmdir($staging);` |
| `application/modules/contacts/controllers/AttachmentController.php:262` | `foreach(array_unique($ids) as $id) $db->deleteEmailattachment($id);` |
| `application/modules/contacts/controllers/ContactController.php:668` | `if ($file && is_file($file)) unlink($file);` |
| `application/modules/contacts/controllers/ContactController.php:1163` | `if (isset($session->file) && is_file((string)$session->file)) unlink((string)$session->file);` |
| `application/modules/contacts/models/DbTable/Contact.php:147` | `$this->deleteById((int)$id);` |
| `application/modules/contacts/models/DbTable/Contactperson.php:39` | `$emailDb->deleteById((int)$email['id']);` |
| `application/modules/contacts/models/DbTable/Emailattachment.php:477` | `unlink($archive);` |
| `application/modules/contacts/models/DbTable/Emailattachment.php:492` | `unlink($archive);` |
| `application/modules/contacts/models/DbTable/Emailattachment.php:528` | `$this->update(['deleted' => 1], $this->attachmentWhere($attachment));` |
| `application/modules/contacts/models/DbTable/Emailattachment.php:532` | `if(count($references) === 0 && is_file($path) && !unlink($path)) throw new RuntimeException('Attachment could not be deleted');` |
| `application/modules/contacts/models/DbTable/Emailmessage.php:89` | `$data = array('deleted' => 1);` |
| `application/modules/contacts/models/DbTable/Emailmessageattachment.php:37` | `fclose($output); if ($input) fclose($input); unlink($target); throw $exception;` |
| `application/modules/contacts/models/DbTable/Emailmessageattachment.php:41` | `if (filesize($target) !== $size &#124;&#124; !hash_equals($hash, hash_file('sha256', $target))) { unlink($target); throw new RuntimeException('Email attachment copy verification failed'); }` |
| `application/modules/contacts/models/DbTable/Emailmessageattachment.php:50` | `catch (Throwable $exception) { unlink($target); throw $exception; }` |
| `application/modules/contacts/models/DbTable/Emailtracking.php:32` | `$data = array('deleted' => 1);` |
| `application/modules/contacts/models/DbTable/Tag.php:54` | `$this->deleteForParents(` |
| `application/modules/ebay/controllers/AccountController.php:197` | `$item->deleteItem($id);` |
| `application/modules/ebay/controllers/IndexController.php:327` | `$item->deleteItem($id);` |
| `application/modules/ebay/controllers/ListingController.php:245` | `$item->deleteListing($id);` |
| `application/modules/ebay/controllers/LogController.php:254` | `$item->deleteItem($id);` |
| `application/modules/ebay/controllers/OrderController.php:245` | `$item->deleteItem($id);` |
| `application/modules/ebay/models/DbTable/Account.php:87` | `$this->delete($where);` |
| `application/modules/ebay/models/DbTable/Listing.php:77` | `$data = array('deleted' => 1);` |
| `application/modules/ebay/models/DbTable/Listing.php:84` | `$data = array('deleted' => 1);` |
| `application/modules/ebay/models/DbTable/Order.php:79` | `$this->delete($where);` |
| `application/modules/items/controllers/AttributeController.php:158` | `$item->deleteItem($id);` |
| `application/modules/items/controllers/InventoryController.php:155` | `$item->deleteItem($id);` |
| `application/modules/items/controllers/ItemController.php:664` | `$ebayListingDb->deleteListingByItemID($item['id']);` |
| `application/modules/items/controllers/ItemController.php:667` | `$ebayListingDb->deleteListingByItemID($item['id']);` |
| `application/modules/items/controllers/ItemController.php:713` | `$itemMedia->deleteMediaByParentID($item['id'], 'items', 'item');` |
| `application/modules/items/controllers/ItemController.php:788` | `$ebayListingDb->deleteListingByItemID($itemid);` |
| `application/modules/items/controllers/ItemlistController.php:199` | `$itemlist->deleteItemlist($id);` |
| `application/modules/items/controllers/OptionController.php:158` | `$item->deleteItem($id);` |
| `application/modules/items/controllers/OptionController.php:314` | `$itemOptionSet->deletePositionSetsByItemID($itemid);` |
| `application/modules/items/controllers/OptionController.php:332` | `$itemOption->deletePositionsByParentId(` |
| `application/modules/items/controllers/PositionsetController.php:212` | `$positionDb->deletePosition($position->id);` |
| `application/modules/items/controllers/PositionsetController.php:217` | `$positionSetDb->deletePositionSet($data['id']);` |
| `application/modules/items/controllers/PriceruleposController.php:167` | `$db->deletePosition($id, false);` |
| `application/modules/items/controllers/TagController.php:184` | `$tagEntityDb->deleteTagEntity($id);` |
| `application/modules/items/models/DbTable/Inventory.php:115` | `$data = array('deleted' => 1);` |
| `application/modules/items/models/DbTable/Item.php:149` | `$data = array('deleted' => 1);` |
| `application/modules/items/models/DbTable/Itematr.php:109` | `$this->delete($where);` |
| `application/modules/items/models/DbTable/Itematr.php:111` | `$this->update(['deleted' => 1], $where);` |
| `application/modules/items/models/DbTable/Itematr.php:112` | `$setDb->deletePositionSetsByItemID($itemId);` |
| `application/modules/items/models/DbTable/Itematrset.php:78` | `'deleted' => 1` |
| `application/modules/items/models/DbTable/Itematrset.php:86` | `'deleted' => 1` |
| `application/modules/items/models/DbTable/Itematrset.php:99` | `$this->delete($where);` |
| `application/modules/items/models/DbTable/Itemlist.php:90` | `$data = array('deleted' => 1);` |
| `application/modules/items/models/DbTable/Itemoptset.php:78` | `'deleted' => 1` |
| `application/modules/items/models/DbTable/Itemoptset.php:86` | `'deleted' => 1` |
| `application/modules/items/models/DbTable/Itemoptset.php:99` | `$this->delete($where);` |
| `application/modules/items/models/DbTable/Itemvariantopt.php:77` | `$this->deleteById(` |
| `application/modules/items/models/DbTable/Pricerule.php:96` | `$data = array('deleted' => 1);` |
| `application/modules/items/services/Variant.php:142` | `$this->_variantOptionDb->deleteOption(` |
| `application/modules/processes/controllers/PositionsetController.php:230` | `$positionDb->deletePosition($position->id, false);` |
| `application/modules/processes/controllers/PositionsetController.php:235` | `$positionSetDb->deletePositionSet($data['id']);` |
| `application/modules/processes/models/DbTable/Processposset.php:78` | `'deleted' => 1` |
| `application/modules/processes/models/DbTable/Processposset.php:86` | `'deleted' => 1` |
| `application/modules/purchases/controllers/PositionsetController.php:230` | `$positionDb->deletePosition($position->id, false);` |
| `application/modules/purchases/controllers/PositionsetController.php:235` | `$positionSetDb->deletePositionSet($data['id']);` |
| `application/modules/purchases/models/DbTable/Purchaseorderposset.php:78` | `'deleted' => 1` |
| `application/modules/purchases/models/DbTable/Purchaseorderposset.php:86` | `'deleted' => 1` |
| `application/modules/purchases/models/DbTable/Quoterequestposset.php:78` | `'deleted' => 1` |
| `application/modules/purchases/models/DbTable/Quoterequestposset.php:86` | `'deleted' => 1` |
| `application/modules/sales/controllers/PositionsetController.php:231` | `$positionDb->deletePosition($position->id, false);` |
| `application/modules/sales/controllers/PositionsetController.php:236` | `$positionSetDb->deletePositionSet($data['id']);` |
| `application/modules/sales/models/DbTable/Creditnoteposset.php:78` | `'deleted' => 1` |
| `application/modules/sales/models/DbTable/Creditnoteposset.php:86` | `'deleted' => 1` |
| `application/modules/sales/models/DbTable/Deliveryorderposset.php:78` | `'deleted' => 1` |
| `application/modules/sales/models/DbTable/Deliveryorderposset.php:86` | `'deleted' => 1` |
| `application/modules/sales/models/DbTable/Invoiceposset.php:78` | `'deleted' => 1` |
| `application/modules/sales/models/DbTable/Invoiceposset.php:86` | `'deleted' => 1` |
| `application/modules/sales/models/DbTable/Quoteposset.php:78` | `'deleted' => 1` |
| `application/modules/sales/models/DbTable/Quoteposset.php:86` | `'deleted' => 1` |
| `application/modules/sales/models/DbTable/Reminderposset.php:78` | `'deleted' => 1` |
| `application/modules/sales/models/DbTable/Reminderposset.php:86` | `'deleted' => 1` |
| `application/modules/sales/models/DbTable/Salesorderposset.php:78` | `'deleted' => 1` |
| `application/modules/sales/models/DbTable/Salesorderposset.php:86` | `'deleted' => 1` |
| `application/modules/shops/controllers/AccountController.php:199` | `$item->deleteItem($id);` |
| `application/modules/shops/controllers/LogController.php:208` | `$item->deleteItem($id);` |
| `application/modules/shops/models/DbTable/Account.php:78` | `$this->delete($where);` |
| `application/modules/shops/models/DbTable/Order.php:212` | `$this->delete($where);` |
| `application/modules/statistics/controllers/TurnoverController.php:357` | `unlink($file);` |
| `application/modules/statistics/models/DbTable/Archive.php:41` | `$this->delete('id =' . (int)$id);` |
| `application/modules/tasks/models/DbTable/Taskposset.php:78` | `'deleted' => 1` |
| `application/modules/tasks/models/DbTable/Taskposset.php:86` | `'deleted' => 1` |
| `application/views/helpers/Media.php:77` | `'data-url' => $this->deleteUrl($v, $parentId, $file, $path),` |
| `library/DEEC/Address.php:320` | `} finally { if (is_file($file)) unlink($file); }` |
| `library/DEEC/Controller/Action.php:845` | `$db->deleteById((int)$id);` |
| `library/DEEC/Controller/MultiEntityAction.php:432` | `$db->deleteById($id);` |
| `library/DEEC/Controller/PositionAction.php:1182` | `$this->getPositionDb()->deletePositions($ids, false);` |
| `library/DEEC/DocumentArchive.php:246` | `} finally { if (is_file($temp)) unlink($temp); }` |
| `library/DEEC/DocumentArchive.php:287` | `} finally { if (is_file($temp)) unlink($temp); }` |
| `library/DEEC/DocumentArchive.php:300` | `if (!unlink($path)) throw new RuntimeException('Uncommitted archive file could not be removed');` |
| `library/DEEC/DocumentRecovery.php:64` | `} finally { unlink($temp); }` |
| `library/DEEC/DocumentRecovery.php:275` | `} finally { if (is_file($temp)) unlink($temp); }` |
| `library/DEEC/Email.php:422` | `fclose($output); if ($input) fclose($input); unlink($target); throw $exception;` |
| `library/DEEC/Email.php:426` | `if (filesize($target) !== $size &#124;&#124; !hash_equals($sha, hash_file('sha256', $target))) { unlink($target); throw new RuntimeException('Email attachment copy verification failed'); }` |
| `library/DEEC/Email.php:431` | `if (!$insert) { unlink($target); throw new RuntimeException('Email attachment copy metadata could not be prepared'); }` |
| `library/DEEC/Email.php:434` | `catch (Throwable $exception) { $insert->close(); unlink($target); throw $exception; }` |
| `library/DEEC/Export/Gobd.php:92` | `foreach (new FilesystemIterator($stage) as $file) if (!$file->isDir() &#124;&#124; $file->isLink()) unlink($file->getPathname());` |
| `library/DEEC/Export/Gobd.php:93` | `rmdir($stage);` |
| `library/DEEC/Export/Xlsx.php:67` | `unlink($file);` |
| `library/DEEC/Feedback.php:210` | `$db->deleteById((int)$feedback['id']);` |
| `library/DEEC/Model/DbTable/Entity.php:439` | `$this->deleteByIds([$id]);` |
| `library/DEEC/Model/DbTable/Position.php:241` | `$this->deletePositions([$id], $transaction);` |
| `library/DEEC/Model/DbTable/Position.php:287` | `$this->deleteByIds($deleteIds);` |
| `library/DEEC/Model/DbTable/Position.php:313` | `$this->deletePositions($ids);` |
| `library/DEEC/Pdf.php:761` | `if (is_file($tempFile)) unlink($tempFile);` |
| `library/DEEC/Sns.php:103` | `if ($download && is_file($download['path'])) unlink($download['path']);` |
| `library/DEEC/UpdateDatabase.php:105` | `public function finish(): void { $this->db->delete(self::TABLE, ['id = ?' => 'maintenance']); }` |
| `library/DEEC/UpdateMaintenance.php:165` | `foreach ([$name, $renamed] as $file) if (self::present($file)) unlink($file);` |
| `library/DEEC/UpdateMaintenance.php:232` | `if (!unlink($temp)) throw new RuntimeException('state_io');` |
| `library/DEEC/UpdateMaintenance.php:234` | `} finally { fclose($f); if (self::present($temp)) unlink($temp); }` |
| `library/DEEC/UpdateMaintenance.php:276` | `if (!unlink($this->path('maintenance.json'))) throw new RuntimeException('state_io');` |
| `library/DEEC/UrlDownload.php:61` | `if (!$complete) unlink($path);` |
| `tools/one-time-geocoding/Geocoding.php:72` | `} finally { fclose($handle); if (is_file($temp)) unlink($temp); }` |
| `tools/updates/Files.php:130` | `if (!unlink($temp)) throw new RuntimeException('queue_io');` |
| `tools/updates/Files.php:134` | `} finally { fclose($file); if (is_file($temp)) unlink($temp); }` |
