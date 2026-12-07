<?php

require_once $root.'/tests/items/fixtures/bergcold-selection.php';
$bergcoldCatalog = (object)['format' => 'dewawi-bergcold-assignments', 'format_version' => 1, 'ownerid' => 100, 'catalog_key' => 'fixture:public-bergcold', 'revision' => 1, 'source' => (object)['filename' => 'synthetic.json', 'sha256' => hash('sha256', 'synthetic public gate'), 'locator' => 'synthetic only'], 'machines' => []];
$adapter->insert('shopinquiryform', ['id' => 912, 'shopid' => 120, 'clientid' => 100, 'title' => 'Synthetic BERGCOLD requirements', 'fields' => json_encode(bergcoldSelectionForm($bergcoldCatalog)), 'quotetemplateid' => 100]);
