<?php

if(PHP_SAPI !== 'cli') { http_response_code(404); exit; }
// The checked-in field reference, templates and export hints equal a fresh generation, the check detects drift and notes
// without English text, the templates hold only supported, importable columns and synthetic values without tenant IDs,
// and the hints name every column of the import sheets in German and English.
$root = dirname(__DIR__, 2);
$source = $root.'/docs/product-data';
$directory = sys_get_temp_dir().'/dewawi-product-data-'.bin2hex(random_bytes(8));
mkdir($directory, 0700);
$checks = 0;
function referenceCheck(bool $condition, string $message): void {
	global $checks;
	if(!$condition) throw new RuntimeException($message);
	$checks++;
}
function referenceRun(string ...$arguments): array {
	global $root;
	exec(escapeshellarg(PHP_BINARY).' '.escapeshellarg($root.'/tools/product-data-reference.php').' '.implode(' ', array_map('escapeshellarg', $arguments)).' 2>&1', $output, $code);
	return [$code, implode("\n", $output)];
}
function referenceCsv(string $path): array {
	$stream = fopen($path, 'r');
	$rows = [];
	while(($row = fgetcsv($stream, null, ';', '"', '')) !== false) $rows[] = $row;
	fclose($stream);
	return $rows;
}
try {
	[$code, $output] = referenceRun('--check');
	referenceCheck($code === 0, 'checked-in reference is outdated: '.$output);
	[$code, $output] = referenceRun('--check', '--out='.$directory);
	referenceCheck($code === 1 && str_contains($output, 'field-reference.json'), 'missing files are reported: '.$output);
	[$code, $output] = referenceRun('--out='.$directory.'/missing');
	referenceCheck($code === 2 && !is_dir($directory.'/missing'), 'an unknown output directory is refused');
	[$code] = referenceRun('--out='.$directory);
	referenceCheck($code === 0, 'generation into an output directory');
	$generated = [];
	foreach(new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS)) as $file) $generated[] = substr($file->getPathname(), strlen($directory) + 1);
	sort($generated);
	$expected = ['field-hints.php', 'field-reference.json', 'field-reference.md'];
	foreach(['items', 'attributes', 'options', 'relations', 'documents', 'suppliers', 'terms', 'status', 'status-date', 'pricelist'] as $name) array_push($expected, 'templates/'.$name.'.csv', 'templates/examples/'.$name.'.csv');
	array_push($expected, 'templates/product-data.xlsx', 'templates/examples/product-data.xlsx', 'templates/pricelist.xlsx', 'templates/examples/pricelist.xlsx');
	sort($expected);
	referenceCheck($generated === $expected, 'generated files: '.implode(', ', $generated));
	$hintsFile = $root.'/application/modules/items/data/field-hints.php';
	foreach($generated as $name) if(!str_ends_with($name, '.xlsx')) referenceCheck(file_get_contents($directory.'/'.$name) === file_get_contents($name === 'field-hints.php' ? $hintsFile : $source.'/'.$name), $name.' equals the checked-in file');
	[$code, $output] = referenceRun('--check', '--out='.$directory);
	referenceCheck($code === 0, 'a generated directory is current');
	file_put_contents($directory.'/templates/items.csv', "sku;id\n");
	[$code, $output] = referenceRun('--check', '--out='.$directory);
	referenceCheck($code === 1 && str_contains($output, 'templates/items.csv'), 'a changed template is reported');

	$reference = json_decode(file_get_contents($source.'/field-reference.json'), true, 512, JSON_THROW_ON_ERROR);
	$excluded = $reference['excluded']['fields'];
	referenceCheck(in_array('clientid', $excluded, true) && in_array('deleted', $excluded, true), 'protected columns are listed');
	$templates = ['items' => 'items', 'attributes' => 'attributes', 'options' => 'options', 'relations' => 'relations', 'documents' => 'documents', 'suppliers' => 'suppliers', 'terms' => 'terms', 'status' => 'items', 'status-date' => 'items'];
	foreach($templates as $name => $sheet) {
		$fields = array_column($reference['sheets'][$sheet]['fields'], null, 'name');
		$header = referenceCsv($source.'/templates/'.$name.'.csv')[0];
		$examples = referenceCsv($source.'/templates/examples/'.$name.'.csv');
		referenceCheck($examples[0] === $header && count($examples) > 1, $name.' example has the template columns');
		foreach($header as $column) {
			referenceCheck(isset($fields[$column]) && $fields[$column]['supported'] && $fields[$column]['import']['csv'], $name.': '.$column.' is a supported import field');
			referenceCheck(!in_array($column, $excluded, true) && $column !== 'id', $name.': '.$column.' is no protected column');
		}
		foreach(array_slice($examples, 1) as $row) foreach($header as $index => $column) {
			// Tenant-specific IDs stay empty in the synthetic examples; names identify references instead.
			if($fields[$column]['type'] === 'integer' && $fields[$column]['reference'] !== null) referenceCheck($row[$index] === '', $name.': no ID in '.$column);
			// Like DEEC_List::neutralizeFormula(): leading control characters or spaces before = + - @, numbers excepted.
			referenceCheck(!preg_match('/^[\x00-\x20]*[=+\-@]/', $row[$index]) || preg_match('/^-?\d+(?:[.,]\d+)?$/D', trim($row[$index])), $name.': no formula in '.$column);
		}
	}
	foreach($reference['sheets'] as $sheet => $definition) foreach(array_merge($definition['fields'], $definition['export_only'] ?? []) as $entry) {
		referenceCheck($entry['label']['de'] !== '' && $entry['label']['en'] !== '', $sheet.'.'.$entry['name'].' has labels');
		referenceCheck(isset($reference['conventions']['empty'][$entry['empty']['csv']], $reference['conventions']['empty'][$entry['empty']['excel']]), $sheet.'.'.$entry['name'].' empty behaviour is described');
	}
	$items = array_column($reference['sheets']['items']['fields'], null, 'name');
	// Empty item cells keep stored values; only fields that may be cleared offer it, and lists are added to by default.
	referenceCheck(!$items['price']['protected'] && $items['price']['empty']['excel'] === 'keeps_unless_chosen' && $items['tax']['protected'] && $items['tax']['empty']['excel'] === 'keeps', 'kept prices and tax');
	referenceCheck($items['catid']['empty']['csv'] === 'keeps_unless_chosen' && $items['category']['empty']['csv'] === 'keeps_unless_chosen' && $items['shopid']['empty']['csv'] === 'keeps_unless_chosen' && $items['lifecycle']['empty']['csv'] === 'keeps' && $items['title']['empty']['csv'] === 'keeps_required_new' && $items['shopenabled']['empty']['csv'] === 'keeps' && $items['image{n}title']['empty']['csv'] === 'keeps_unless_chosen', 'empty references, status and title');
	referenceCheck($reference['sheets']['attributes']['operation'] === 'add_list' && $reference['sheets']['options']['operation'] === 'add_list' && isset($reference['conventions']['operations']['replace_list']), 'lists are added to unless replacing is chosen');
	// Export profiles: the reference lists exactly the profiles of the service. Full exports stored values (IDs, never a name
	// beside its ID, no import-only discount or eBay listing columns); the AI profile also leaves out purchase data, internal notes, account data and
	// price conditions on every sheet, and internal working fields and stored IDs on the items sheet; general equals the templates; text and status export only their item columns.
	$profiles = $reference['profiles'];
	// Translated website texts as columns `<field>:<language>`: an exact list, the AI profile never with the meta texts.
	$texts = ['shoptitle', 'shopdescriptionshort', 'shopdescription', 'metatitle', 'metadescription'];
	referenceCheck(($reference['translations']['column'] ?? null) === '<field>:<language>' && $reference['translations']['profiles'] === ['full' => $texts, 'text' => $texts, 'ai' => ['shoptitle', 'shopdescriptionshort', 'shopdescription']], 'translation columns of the profiles changed');
	$aliases = ['manufacturer' => 'manufacturerid', 'tax' => 'taxid', 'uom' => 'uomid', 'brand' => 'brandid', 'series' => 'seriesid', 'category' => 'catid', 'shopcategory' => 'shopcatid'];
	$listing = ['ebayuserid', 'ebaycategory1', 'ebaycategory2', 'ebaystorecategory1', 'ebaystorecategory2'];
	// The current manufacturer list price: export-only columns of the full and prices items sheets, never an import field.
	$listPrices = ['listprice', 'listpricecurrency', 'listpriceunit', 'listpricedate'];
	// Exact lists: a column reaches the full or AI profile only by a reviewed change; supplier conditions, customer group
	// and tier prices are no import columns and never appear. The purchase and sales approval is an item flag, no price.
	// PD-02 P1, P2, P4: identity, data type, unit and visibility keep the stored value when empty; data type (with the template
	// choice enum), unit and levels list their values.
	$attributeFields = array_column($reference['sheets']['attributes']['fields'], null, 'name');
	foreach(['attrkey', 'instancekey', 'datatype', 'unitcode', 'visibility', 'setvisibility'] as $name) referenceCheck(($attributeFields[$name]['empty']['csv'] ?? null) === 'keeps' && $attributeFields[$name]['import']['csv'], 'attributes.'.$name.' keeps the stored value');
	referenceCheck($attributeFields['datatype']['values'] === ['text', 'number', 'boolean', 'enum'] && $attributeFields['visibility']['values'] === ['public', 'documents', 'internal'] && $attributeFields['setvisibility']['values'] === ['public', 'documents', 'internal'], 'P1 values');
	referenceCheck($attributeFields['unitcode']['values'] === ['count', 'ratio', 'percent', 'W', 'kW', 'kWh', 'degC', 'K', 'Pa', 'kPa', 'bar', 'm3_h', 'l_s', 'l_min', 'kg_h', 'kg_s', 'kg', 'g', 'mm', 'm', 'm2', 'l', 'm3', 'V', 'A', 'Hz', 'rpm', 'dBA'], 'P2 unit codes');
	$fullLists = [
		'items' => ['id', 'catid', 'shopcatid', 'ebaycatid', 'amazoncatid', 'shopid', 'sku', 'gtin', 'title', 'subtitle', 'shoptitle', 'ebaytitle', 'amazontitle', 'shopenabled', 'albiseligible', 'ebayenabled', 'amazonenabled', 'type', 'video', 'description', 'shopdescription', 'shopdescriptionshort', 'shopdescriptionmini', 'ebaydescription', 'amazondescription', 'info', 'notes', 'minquantity', 'orderquantity', 'inventory', 'quantityreminder', 'warehouseid', 'deliverytime', 'deliverytimeoos', 'cost', 'price', 'specialprice', 'margin', 'currency', 'taxid', 'uomid', 'manufacturerid', 'manufacturersku', 'manufacturergtin', 'ctn', 'origincountry', 'originregion', 'length', 'width', 'height', 'weight', 'packlength', 'packwidth', 'packheight', 'packweight', 'pinned', 'lifecycle', 'discontinuedate', 'brandid', 'seriesid', 'archivepublic', 'generation', 'metatitle', 'metadescription', 'specialpricefrom', 'specialpriceuntil', 'purchaseenabled', 'salesenabled', 'technicalgroup', 'variantof', 'slug', 'shippingclass', 'producer', 'modelnames', 'image{n}url', 'image{n}title', 'image{n}ordering', 'media{n}url', 'media{n}title', 'media{n}ordering', 'media{n}doctype', 'media{n}language', 'media{n}revision', 'media{n}validfrom', 'media{n}validuntil', 'listprice', 'listpricecurrency', 'listpriceunit', 'listpricedate'],
		'attributes' => ['sku', 'set', 'title', 'value', 'image', 'description', 'price', 'taxrate', 'priceruleamount', 'priceruleaction', 'quantity', 'total', 'currency', 'uom', 'manufacturerid', 'manufacturersku', 'attrkey', 'instancekey', 'datatype', 'unitcode', 'condition', 'sourcedataset', 'visibility', 'setvisibility', 'origin', 'reviewstate', 'reviewed'],
		'options' => ['parentsku', 'sku', 'set', 'title', 'image', 'description', 'price', 'taxrate', 'priceruleamount', 'priceruleaction', 'quantity', 'total', 'currency', 'uom', 'manufacturerid', 'manufacturersku', 'deliverymode', 'configgroup', 'recommended', 'technicalref', 'includes', 'excludes', 'requires'],
		'relations' => ['sku', 'type', 'relatedsku', 'validfrom', 'validuntil', 'note', 'approved'],
		'documents' => ['sku', 'document', 'version', 'public', 'ordering', 'title', 'doctype', 'language', 'validfrom', 'validuntil'],
		'suppliers' => ['sku', 'supplier', 'suppliername', 'suppliersku', 'isdefault', 'cost', 'currency', 'minorderqty', 'deliverydays', 'validfrom', 'validuntil', 'notes'],
		'terms' => ['supplier', 'suppliername', 'manufacturer', 'brand', 'category', 'type', 'value', 'currency', 'validfrom', 'validuntil', 'notes'],
	];
	// Sheets of the full profile only, never of the AI or any other profile.
	$internal = ['documents', 'suppliers', 'terms'];
	// The AI items sheet leaves out the internal working fields too and names its references instead of their IDs.
	$aiItems = ['id', 'sku', 'gtin', 'title', 'subtitle', 'shoptitle', 'ebaytitle', 'amazontitle', 'shopenabled', 'albiseligible', 'ebayenabled', 'amazonenabled', 'type', 'video', 'description', 'shopdescription', 'shopdescriptionshort', 'shopdescriptionmini', 'ebaydescription', 'amazondescription', 'minquantity', 'orderquantity', 'deliverytime', 'deliverytimeoos', 'price', 'specialprice', 'currency', 'manufacturersku', 'manufacturergtin', 'ctn', 'origincountry', 'originregion', 'length', 'width', 'height', 'weight', 'packlength', 'packwidth', 'packheight', 'packweight', 'lifecycle', 'discontinuedate', 'specialpricefrom', 'specialpriceuntil', 'manufacturer', 'tax', 'uom', 'brand', 'series', 'category', 'shopcategory', 'variantof', 'slug', 'image{n}url', 'image{n}title', 'image{n}ordering', 'media{n}url', 'media{n}title', 'media{n}ordering', 'media{n}doctype', 'media{n}language', 'media{n}revision', 'media{n}validfrom', 'media{n}validuntil'];
	// Relations leave out their internal note and the confirmation; attributes name a released reference condition also by
	// its public text (PIM-132 E-5); attributes and options name their manufacturer (VM-55).
	$aiList = static fn(string $sheet, array $columns) => $sheet === 'items' ? $aiItems : array_merge(...array_map(static fn($column) => $sheet === 'attributes' && $column === 'condition' ? ['condition', 'conditiontext'] : ($sheet !== 'items' && $column === 'manufacturerid' ? ['manufacturer'] : [$column]),
		array_values(array_diff($columns, ['cost', 'margin', 'notes', 'info', 'priceruleamount', 'priceruleaction'], $sheet === 'relations' ? ['note', 'approved'] : [], $sheet === 'attributes' ? ['sourcedataset', 'visibility', 'setvisibility', 'origin', 'reviewstate', 'reviewed'] : []))));
	foreach($fullLists as $sheet => $columns) referenceCheck($profiles['full'][$sheet] === $columns && (in_array($sheet, $internal, true) ? !isset($profiles['ai'][$sheet]) : $profiles['ai'][$sheet] === $aiList($sheet, $columns)), $sheet.' full or AI profile is not the reviewed list: '.json_encode([$profiles['full'][$sheet], $profiles['ai'][$sheet] ?? null]));
	// The source data set and the check of a value (PE-7a) are internal: only the full profile holds them, the check columns
	// only for reading; the AI profile names a released reference condition (PIM-132 E-5) by key@revision and, only for
	// reading, by its public text, which no other profile holds.
	foreach($profiles as $profile => $profileSheets) referenceCheck($profile === 'full' || !array_intersect(['sourcedataset', 'origin', 'reviewstate', 'reviewed'], $profileSheets['attributes'] ?? []), $profile.' attributes hold a source data set or a check');
	foreach($profiles as $profile => $profileSheets) referenceCheck(in_array('conditiontext', $profileSheets['attributes'] ?? [], true) === ($profile === 'ai'), $profile.' attributes hold the public condition text wrongly');
	referenceCheck(in_array('condition', $profiles['ai']['attributes'], true) && array_column($reference['sheets']['attributes']['export_only'] ?? [], 'import', 'name') === array_fill_keys(['origin', 'reviewstate', 'reviewed', 'conditiontext'], ['csv' => false, 'excel' => false]), 'AI attributes miss the condition or the import reads an export column');
	// The production partner is internal: no profile holds its stored ID, and only the full profile names it (export only).
	foreach($profiles as $profile => $profileSheets) foreach($profileSheets as $sheet => $columns) referenceCheck(!in_array('producerid', $columns, true) && ($profile === 'full' || !in_array('producer', $columns, true)), $profile.'.'.$sheet.' holds the production partner');
	referenceCheck(in_array('producer', $profiles['full']['items'], true) && ($items['producer']['import'] ?? null) === ['csv' => false, 'excel' => false], 'production partner not named in the full profile or not ignored by the import');
	// Suppliers of items and their terms are internal purchase data: only the full profile has their sheets, and the export
	// reads them only through Items_Service_ItemSupplier and Items_Service_SupplierTerms with their tenant, contact client and
	// rights rules (the sheet mapping names each table once).
	$services = array_map(static fn($service) => file_get_contents($root.'/application/modules/items/services/'.$service.'.php'), ['profiles' => 'ProductProfiles', 'export' => 'ProductExport']);
	referenceCheck(!preg_match('/\b(?:itemsupplier|supplierterms)\b/', $services['export']) && preg_match_all('/\bitemsupplier\b/', $services['profiles']) === 1 && preg_match_all('/\bsupplierterms\b/', $services['profiles']) === 1
		&& str_contains($services['export'], '(new Items_Service_ItemSupplier())->forItems(') && str_contains($services['export'], '(new Items_Service_SupplierTerms())->forItems('), 'the product export reads the supplier tables itself');
	foreach($profiles as $profile => $profileSheets) referenceCheck($profile === 'full' || (!isset($profileSheets['suppliers']) && !isset($profileSheets['terms'])), $profile.' profile holds the suppliers or their terms');
	referenceCheck(!array_intersect(['inventory', 'quantityreminder', 'warehouseid', 'shopid', 'pinned', 'ebaycatid', 'amazoncatid', ...array_values($aliases)], $profiles['ai']['items']), 'AI items hold an internal working field or a stored ID');
	foreach($profiles as $profile => $profileSheets) foreach($profileSheets as $sheet => $columns) referenceCheck(in_array($profile.'.'.$sheet, ['full.suppliers', 'full.terms'], true) || !preg_grep('/supplier|customergroup|tier|staffel|purchase(?!enabled$)/i', $columns), $profile.'.'.$sheet.' holds supplier or customer price conditions');
	referenceCheck(array_keys($profiles) === ['full', 'ai', 'general', 'technical', 'prices', 'text', 'status'] && array_keys($profiles['full']) === ['items', 'attributes', 'options', 'relations', 'documents', 'suppliers', 'terms'] && array_keys($profiles['ai']) === ['items', 'attributes', 'options', 'relations'] && array_keys($profiles['general']) === array_keys($profiles['ai']) && array_keys($profiles['prices']) === ['items', 'attributes', 'options'] && array_keys($profiles['technical']) === ['items', 'attributes'] && array_keys($profiles['text']) === ['items'] && array_keys($profiles['status']) === ['items'], 'profile sheets');
	foreach($profiles['full'] as $sheet => $columns) {
		$all = array_column($reference['sheets'][$sheet]['fields'], 'name');
		referenceCheck($columns === array_merge(array_values(array_diff($all, ['dewawidiscount'], $listing, $sheet === 'items' ? array_keys($aliases) : [], in_array($sheet, ['attributes', 'options'], true) ? ['manufacturer'] : [])), $sheet === 'items' ? $listPrices : [], $sheet === 'attributes' ? ['origin', 'reviewstate', 'reviewed'] : []), $sheet.' full profile is every stored import column');
		referenceCheck(!array_intersect($listPrices, $all), $sheet.' list prices are import fields');
		// Documents of the library and suppliers are internal: only the full profile names them.
		if(in_array($sheet, $internal, true)) { referenceCheck(!array_filter($profiles, static fn($sheets, $profile) => $profile !== 'full' && isset($sheets[$sheet]), ARRAY_FILTER_USE_BOTH), $sheet.' only in the full profile'); continue; }
		referenceCheck($profiles['ai'][$sheet] === $aiList($sheet, $columns) && ($sheet === 'relations' || in_array('price', $profiles['ai'][$sheet], true)), $sheet.' AI profile');
		referenceCheck($profiles['general'][$sheet] === array_values(array_filter($all, static fn($name) => in_array($name, referenceCsv($source.'/templates/'.$sheet.'.csv')[0], true))), $sheet.' general profile is the template');
	}
	foreach($profiles as $profile => $profileSheets) foreach($profileSheets as $sheet => $columns) {
		referenceCheck(in_array($profile.'.'.$sheet, ['full.items', 'prices.items'], true) || !array_intersect($listPrices, $columns), $profile.'.'.$sheet.' holds manufacturer list prices');
		referenceCheck(!array_intersect(['dewawidiscount', ...$listing], $columns) && ($sheet !== 'items' || !array_filter($aliases, static fn($id, $name) => in_array($name, $columns, true) && in_array($id, $columns, true), ARRAY_FILTER_USE_BOTH)), $profile.'.'.$sheet.' holds a name beside its ID, the discount or an eBay listing column');
		referenceCheck(in_array(['options' => 'parentsku', 'terms' => 'supplier'][$sheet] ?? 'sku', $columns, true), $profile.'.'.$sheet.' lacks its key');
	}
	referenceCheck($profiles['technical']['attributes'] === ['sku', 'set', 'title', 'value', 'image', 'description', 'uom', 'manufacturerid', 'manufacturersku', 'attrkey', 'instancekey', 'datatype', 'unitcode', 'condition'] && in_array('packweight', $profiles['technical']['items'], true) && !in_array('price', $profiles['technical']['items'], true), 'technical profile');
	referenceCheck($profiles['prices']['items'] === ['sku', 'cost', 'price', 'specialprice', 'margin', 'currency', 'taxid', 'specialpricefrom', 'specialpriceuntil', 'listprice', 'listpricecurrency', 'listpriceunit', 'listpricedate'] && $profiles['prices']['options'] === ['parentsku', 'sku', 'set', 'title', 'price', 'taxrate', 'priceruleamount', 'priceruleaction', 'currency'], 'prices profile: '.json_encode($profiles['prices']));
	referenceCheck($profiles['text']['items'] === ['sku', 'title', 'subtitle', 'shoptitle', 'description', 'shopdescription', 'shopdescriptionshort', 'metatitle', 'metadescription'] && $profiles['status']['items'] === ['sku', 'lifecycle', 'discontinuedate'], 'text and status profiles');
	referenceCheck(!array_intersect(['cost', 'margin', 'notes', 'info', 'priceruleamount', 'priceruleaction'], array_merge(...array_values($profiles['ai']), ...array_values($profiles['text']), ...array_values($profiles['technical']))), 'no purchase data or price conditions in AI, text or technical profiles');
	// Export-only columns are described apart from the import fields, and no import reads them.
	$exportOnly = array_column($reference['sheets']['items']['export_only'] ?? [], null, 'name');
	referenceCheck(array_keys($exportOnly) === $listPrices && !array_filter($exportOnly, static fn($entry) => $entry['import'] !== ['csv' => false, 'excel' => false] || $entry['template']), 'list prices are described as export-only columns');
	referenceCheck(array_keys(array_filter($reference['sheets'], static fn($definition) => isset($definition['export_only']))) === ['items', 'attributes'] && !array_filter($reference['sheets']['attributes']['export_only'], static fn($entry) => $entry['template']), 'export-only columns on another sheet');
	// The manufacturer price list is its own page: its template holds exactly the columns the page reads, its examples are
	// synthetic, and the header the page asks for is described.
	$pricelist = $reference['pricelist'];
	$priceColumns = ['sku', 'manufacturersku', 'gtin', 'listprice', 'levy', 'currency', 'title'];
	referenceCheck($pricelist['product_import'] === false && array_column($pricelist['fields'], 'name') === $priceColumns && $pricelist['required_columns'] === ['listprice'], 'price list columns');
	referenceCheck(array_column($pricelist['header'], 'name') === ['title', 'manufacturerid', 'version', 'pricedate', 'currency', 'priceunit', 'basis'] && $pricelist['header'][6]['values'] === ['net'], 'price list header');
	foreach(array_merge($pricelist['fields'], $pricelist['header']) as $entry) referenceCheck($entry['label']['de'] !== '' && $entry['label']['en'] !== '' && (!isset($entry['empty']) || isset($reference['conventions']['empty'][$entry['empty']])), 'price list '.$entry['name'].' labels or empty behaviour');
	$priceTemplate = referenceCsv($source.'/templates/pricelist.csv');
	$priceExamples = referenceCsv($source.'/templates/examples/pricelist.csv');
	referenceCheck($priceTemplate === [$priceColumns] && $priceExamples[0] === $priceColumns && count($priceExamples) > 1, 'price list template');
	foreach(array_slice($priceExamples, 1) as $row) referenceCheck(preg_match('/^(?:DEMO-\d+)?$/D', $row[0]) && preg_match('/^\d+(?:,\d{1,4})?$/D', $row[3]) && ($row[0] !== '' || $row[1] !== ''), 'price list example row '.json_encode($row));
	// Structures left out of the exchange exist, are named once and appear in no profile.
	$outside = array_column($reference['outside'], 'name');
	referenceCheck(count($outside) === count(array_unique($outside)) && !in_array('supplierterms', $outside, true) && !array_diff(['itemalias', 'pricelist', 'itemprice', 'item.producerid', 'itemlifecyclelog', 'productimportlog'], $outside), 'structures outside the exchange');
	foreach($reference['outside'] as $entry) {
		referenceCheck($entry['title']['de'] !== '' && $entry['title']['en'] !== '' && $entry['maintained']['de'] !== '' && $entry['notes']['en'] !== '', $entry['name'].' outside entry texts');
		$column = explode('.', $entry['name'])[1] ?? null;
		if($column !== null) foreach($profiles as $profile => $profileSheets) foreach($profileSheets as $columns) referenceCheck(!in_array($column, $columns, true), $profile.' holds '.$entry['name']);
	}
	// The read-only templates sheet of the full export: the columns of the export, never imported, in no profile or template.
	$templateSheet = $reference['read_only']['templates'];
	referenceCheck($templateSheet['title']['de'] === 'Merkmalsvorlagen' && $templateSheet['import'] === false && $templateSheet['csv'] === 'templates.csv' && $templateSheet['profiles'] === ['full'] && !isset($reference['sheets']['templates']) && !isset($profiles['full']['templates']), 'templates sheet read only');
	referenceCheck(array_column($templateSheet['fields'], 'name') === ['technicalgroup', 'settitle', 'title', 'attrkey', 'datatype', 'unitcode', 'choices', 'visibility', 'multivalue', 'filterable', 'comparable', 'conditionkind', 'conditionkey'], 'templates sheet columns');
	foreach($templateSheet['fields'] as $entry) referenceCheck($entry['label']['de'] !== '' && $entry['label']['en'] !== '', 'templates '.$entry['name'].' labels');
	referenceCheck(str_contains(file_get_contents($source.'/field-reference.md'), '## Merkmalsvorlagen (`templates`, nur lesbar)'), 'templates section in the reference');
	// The read-only sheets of the AI export: per item the missing public template attributes (also in JSON Lines) and the
	// hints on every column.
	referenceCheck(array_keys($reference['read_only']) === ['templates', 'gaps', 'hints'], 'every read-only sheet is described');
	$gapSheet = $reference['read_only']['gaps'];
	referenceCheck($gapSheet['title'] === ['de' => 'Lücken', 'en' => 'Gaps'] && $gapSheet['import'] === false && $gapSheet['csv'] === 'gaps.csv' && $gapSheet['jsonl'] === 'gaps' && $gapSheet['profiles'] === ['ai']
		&& $templateSheet['jsonl'] === null && !isset($reference['sheets']['gaps']) && !isset($profiles['ai']['gaps']), 'gaps sheet read only');
	referenceCheck(array_column($gapSheet['fields'], 'name') === ['sku', 'attrkey', 'settitle', 'title', 'datatype', 'unitcode', 'choices'], 'gaps sheet columns');
	foreach($gapSheet['fields'] as $entry) referenceCheck($entry['label']['de'] !== '' && $entry['label']['en'] !== '' && ($entry['notes'] === null || ($entry['notes']['de'] !== '' && $entry['notes']['en'] !== '')), 'gaps '.$entry['name'].' labels and notes');
	referenceCheck(array_column($gapSheet['fields'], 'reference', 'name')['sku'] === 'item.sku' && array_column($gapSheet['fields'], 'values', 'name')['datatype'] === ['text', 'number', 'boolean', 'enum'], 'gaps sku and data types');
	referenceCheck(str_contains(file_get_contents($source.'/field-reference.md'), '## Lücken (`gaps`, nur lesbar)'), 'gaps section in the reference');
	$hintSheet = $reference['read_only']['hints'];
	referenceCheck($hintSheet['title'] === ['de' => 'Hinweise', 'en' => 'Hints'] && $hintSheet['import'] === false && $hintSheet['csv'] === 'hints.csv' && $hintSheet['jsonl'] === null && $hintSheet['profiles'] === ['ai'] && $hintSheet['table'] === null
		&& array_column($hintSheet['fields'], 'name') === ['sheet', 'column', 'label', 'note'], 'hints sheet read only with its columns');
	foreach($hintSheet['fields'] as $entry) referenceCheck($entry['label']['de'] !== '' && $entry['label']['en'] !== '', 'hints '.$entry['name'].' labels');
	referenceCheck(str_contains(file_get_contents($source.'/field-reference.md'), '## Hinweise (`hints`, nur lesbar)'), 'hints section in the reference');
	// The export hints: every column of the import sheets with labels and notes in both languages, no read-only sheet.
	$hints = require $hintsFile;
	$notes = json_decode(file_get_contents($source.'/field-notes.json'), true, 512, JSON_THROW_ON_ERROR);
	referenceCheck(array_keys($hints) === array_keys($reference['sheets']) && !isset($hints['templates']), 'hints for the import sheets only: '.implode(', ', array_keys($hints)));
	$noted = [];
	foreach($reference['sheets'] as $sheet => $definition) {
		$columns = array_column(array_merge($definition['fields'], $definition['export_only'] ?? []), 'name');
		referenceCheck(array_slice(array_keys($hints[$sheet]), 0, count($columns)) === $columns, $sheet.' hints name its columns in order');
		foreach($hints[$sheet] as $name => $hint) {
			referenceCheck($hint['label']['de'] !== '' && $hint['label']['en'] !== '' && ($hint['note'] === null || ($hint['note']['de'] !== '' && $hint['note']['en'] !== '' && $hint['note']['de'] !== $hint['note']['en'])), $sheet.'.'.$name.' hint in German and English');
			if(isset($notes['notes'][$sheet.'.'.$name])) { referenceCheck($hint['note'] === $notes['notes'][$sheet.'.'.$name], $sheet.'.'.$name.' note'); $noted[] = $sheet.'.'.$name; }
		}
	}
	sort($noted);
	$keys = array_keys($notes['notes']);
	sort($keys);
	referenceCheck($noted === $keys, 'every note reaches a hint: '.implode(', ', array_diff($keys, $noted)));
	$translated = array_filter(array_keys($hints['items']), static fn($name) => str_ends_with($name, ':{language}'));
	referenceCheck(array_values($translated) === ['shoptitle:{language}', 'shopdescriptionshort:{language}', 'shopdescription:{language}', 'metatitle:{language}', 'metadescription:{language}']
		&& $hints['items']['shoptitle:{language}']['label'] === ['de' => $hints['items']['shoptitle']['label']['de'].' (Übersetzung)', 'en' => $hints['items']['shoptitle']['label']['en'].' (translation)'], 'translation columns: '.implode(', ', $translated));
	// A note without its English text stops the generation and the check: a copy of the generator with changed notes.
	$tree = $directory.'/tree';
	mkdir($tree.'/tools', 0700, true);
	mkdir($tree.'/docs/product-data', 0700, true);
	mkdir($tree.'/out', 0700);
	foreach(['application', 'install', 'languages', 'library', 'vendor'] as $name) symlink($root.'/'.$name, $tree.'/'.$name);
	copy($root.'/tools/product-data-reference.php', $tree.'/tools/product-data-reference.php');
	copy($source.'/examples.json', $tree.'/docs/product-data/examples.json');
	$changed = $notes;
	unset($changed['notes']['items.sku']['en']);
	file_put_contents($tree.'/docs/product-data/field-notes.json', json_encode($changed, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
	foreach([['--check', '--out='.$tree.'/out'], ['--out='.$tree.'/out']] as $arguments) {
		exec(escapeshellarg(PHP_BINARY).' '.escapeshellarg($tree.'/tools/product-data-reference.php').' '.implode(' ', array_map('escapeshellarg', $arguments)).' 2>&1', $output, $code);
		referenceCheck($code === 1 && str_contains(implode("\n", $output), 'items.sku') && !glob($tree.'/out/*'), 'a note without English text is reported, nothing written: '.implode("\n", $output));
		$output = [];
	}
	echo "PASS product data reference ({$checks} checks)\n";
} finally {
	exec('rm -rf '.escapeshellarg($directory));
}
