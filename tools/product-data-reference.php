<?php
if(PHP_SAPI !== 'cli') { http_response_code(404); exit; }

// Generates docs/product-data/field-reference.{json,md}, the import templates and the hints of the product data export
// (application/modules/items/data/field-hints.php) from the existing field definitions: install/config/structure.sql,
// the import constants of the item models and services, the item forms and the language catalogues. Hand-written
// additions come from docs/product-data/field-notes.json and examples.json. Read only: no database connection and no
// application data are touched. With --check nothing is written; the exit code is 1 when a generated file differs from
// the checked-in one or a note lacks its English text. --out=DIR writes all generated files below DIR instead (the
// inputs stay docs/product-data); the file names are fixed, no path comes from data.
error_reporting(E_ALL & ~E_DEPRECATED);
$root = dirname(__DIR__);
set_include_path($root.'/library'.PATH_SEPARATOR.get_include_path());
spl_autoload_register(static function(string $class) use ($root): void {
	if($file = stream_resolve_include_path(str_replace('_', '/', $class).'.php')) { require_once $file; return; }
	$parts = explode('_', $class);
	if(count($parts) < 3) return;
	$module = array_shift($parts);
	$file = $module === 'Application' ? $root.'/application/'.strtolower(array_shift($parts)).'s/'.implode('/', $parts).'.php' : $root.'/application/modules/'.strtolower($module).'/'.strtolower(array_shift($parts)).'s/'.implode('/', $parts).'.php';
	if(is_file($file)) require_once $file;
});
require_once $root.'/vendor/autoload.php';

const FORMAT = 'dewawi-product-data';
const FORMAT_VERSION = 1;
$options = getopt('', ['check', 'out:']);
$check = isset($options['check']);
$source = $root.'/docs/product-data';
$target = isset($options['out']) ? rtrim((string)$options['out'], '/') : $source;
if($target === '' || !is_dir($target)) { fwrite(STDERR, "Output directory not found\n"); exit(2); }
$notes = json_decode(file_get_contents($source.'/field-notes.json'), true, 512, JSON_THROW_ON_ERROR);
$examples = json_decode(file_get_contents($source.'/examples.json'), true, 512, JSON_THROW_ON_ERROR);
// Users read the notes in the export hints in their language: each one needs its German and English text.
$untranslated = array_keys(array_filter($notes['notes'] + ['translation' => $notes['translation']['notes']], static fn($note) => !is_array($note) || !is_string($note['de'] ?? null) || !is_string($note['en'] ?? null) || trim($note['de']) === '' || trim($note['en']) === ''));
if($untranslated) { fwrite(STDERR, 'Notes without German and English text: '.implode(', ', $untranslated)."\n"); exit(1); }

// Columns of the fresh-installation schema.
$tables = [];
preg_match_all('/CREATE TABLE (?:IF NOT EXISTS )?`(\w+)` \((.*?)\n\)/s', file_get_contents($root.'/install/config/structure.sql'), $matches, PREG_SET_ORDER);
foreach($matches as [, $table, $body]) foreach(explode("\n", $body) as $line) {
	if(!preg_match('/^\s*`(\w+)` (\w+)(?:\((\d+)(?:,(\d+))?\))?(.*?),?$/', $line, $column)) continue;
	$default = preg_match("/DEFAULT ('(?:[^']|'')*'|\S+)/", $column[5], $value) ? trim($value[1], "'") : null;
	$tables[$table][$column[1]] = ['sql' => $column[2], 'length' => isset($column[3]) && $column[3] !== '' ? (int)$column[3] : null, 'scale' => isset($column[4]) ? (int)$column[4] : null,
		'nullable' => !str_contains($column[5], 'NOT NULL'), 'default' => $default === 'NULL' ? null : $default];
}

// Labels: the form field labels of the item pages, translated like on those pages, else the hand-written label.
$translators = [];
foreach(DEEC_Translate::LOCALES as $locale) { $translators[$locale] = new DEEC_Translate($locale); $translators[$locale]->loadModule('items'); }
$formLabels = [];
foreach(['items' => new Items_Form_Item(), 'attributes' => new Items_Form_Itematr(), 'options' => new Items_Form_Itemopt()] as $sheet => $form) foreach($form->getElements() as $name => $element) {
	$label = is_array($element) ? ($element['label'] ?? '') : $element->getLabel();
	if($label) $formLabels[$sheet.'.'.(is_array($element) ? $element['name'] : $name)] = $label;
}
$label = static function(string $key) use ($formLabels, $notes, $translators): array {
	$source = $notes['labels'][$key] ?? $formLabels[$key] ?? null;
	if(is_array($source)) return ['de' => $source['de'], 'en' => $source['en']];
	return ['de' => $source ? $translators['de_DE']->t($source) : '', 'en' => $source ? $translators['en_US']->t($source) : ''];
};

$sheets = [
	'items' => ['table' => 'item', 'title' => ['de' => 'Artikel', 'en' => 'Items'], 'key' => 'sku', 'operation' => 'upsert',
		'columns' => Items_Service_ProductProfiles::columns('items', array_keys($tables['item']))],
	'attributes' => ['table' => 'itematr', 'title' => ['de' => 'Attribute', 'en' => 'Attributes'], 'key' => 'sku', 'operation' => 'add_list',
		'columns' => Items_Service_ProductProfiles::columns('attributes', array_keys($tables['item']))],
	'options' => ['table' => 'itemopt', 'title' => ['de' => 'Optionen', 'en' => 'Options'], 'key' => 'parentsku', 'operation' => 'add_list',
		'columns' => Items_Service_ProductProfiles::columns('options', array_keys($tables['item']))],
	'relations' => ['table' => 'itemrelation', 'title' => ['de' => 'Beziehungen', 'en' => 'Relations'], 'key' => 'sku, relatedsku, type', 'operation' => 'relation_list',
		'columns' => Items_Service_ProductProfiles::columns('relations', array_keys($tables['item']))],
	'documents' => ['table' => 'libraryuse', 'title' => ['de' => 'Unterlagen', 'en' => 'Documents'], 'key' => 'sku, document', 'operation' => 'document_list',
		'columns' => Items_Service_ProductProfiles::columns('documents', array_keys($tables['item']))],
	'suppliers' => ['table' => 'itemsupplier', 'title' => ['de' => 'Lieferanten', 'en' => 'Suppliers'], 'key' => 'sku, supplier', 'operation' => 'supplier_list',
		'columns' => Items_Service_ProductProfiles::columns('suppliers', array_keys($tables['item']))],
	'terms' => ['table' => 'supplierterms', 'title' => ['de' => 'Konditionen', 'en' => 'Supplier terms'], 'key' => 'supplier, manufacturer, brand, category, type, validfrom', 'operation' => 'term_list',
		'columns' => Items_Service_ProductProfiles::columns('terms', array_keys($tables['item']))],
];
// Export-only columns of a sheet that are no stored column of its table: the current manufacturer list price, read from
// itemprice as the product export reads it (Items_Service_ProductExport).
$exportOnly = ['items' => array_combine(Items_Service_ProductProfiles::LIST_PRICES, ['amount', 'currency', 'priceunit', 'validfrom']), 'attributes' => array_combine(Items_Model_DbTable_Itematr::EXPORT_ONLY, Items_Model_DbTable_Itematr::EXPORT_ONLY)];
$sheetKeys = ['items' => 'item', 'attributes' => 'attribute', 'options' => 'option', 'relations' => 'relation', 'documents' => 'document', 'suppliers' => 'supplier', 'terms' => 'term'];

$field = static function(string $sheet, string $name) use ($tables, $sheets, $sheetKeys, $exportOnly, $notes, $label, $examples): array {
	$table = $sheets[$sheet]['table'];
	$pattern = str_contains($name, '{n}');
	$listPrice = $sheet === 'items' ? $exportOnly[$sheet][$name] ?? null : null;
	if($listPrice) $table = 'itemprice';
	$column = $tables[$table][$listPrice ?? $name] ?? ($pattern ? $tables['media'][preg_replace('/^(?:image|media)\{n\}/', '', $name)] : null);
	$key = $sheet.'.'.$name;
	$entry = ['name' => $name, 'label' => $label($key)];
	// Data type and the values the import accepts.
	$type = 'text'; $values = null; $reference = null;
	if($column) {
		$type = match(true) {
			$column['sql'] === 'decimal' => 'decimal',
			$column['sql'] === 'tinyint' && $column['length'] === 1 => 'boolean',
			in_array($column['sql'], ['int', 'tinyint'], true) => 'integer',
			$column['sql'] === 'date' => 'date',
			default => 'text',
		};
		if($type === 'boolean') $values = ['0', '1'];
	}
	if($sheet === 'items' && isset(Items_Model_DbTable_Item::IMPORT_REFERENCES[$name])) { [$refTable, $refColumn] = Items_Model_DbTable_Item::IMPORT_REFERENCES[$name]; $reference = $refTable.'.'.$refColumn; }
	if($sheet === 'items' && isset(Items_Model_DbTable_Item::IMPORT_NAME_REFERENCES[$name])) { [$target, $refColumn] = Items_Model_DbTable_Item::IMPORT_NAME_REFERENCES[$name]; $reference = Items_Model_DbTable_Item::IMPORT_REFERENCES[$target][0].'.'.$refColumn; $type = $refColumn === 'rate' ? 'decimal' : 'text'; }
	if($sheet === 'items' && isset(Items_Model_DbTable_Item::IMPORT_CATEGORY_PATHS[$name])) { $reference = 'category.title (Pfad)'; $type = 'text'; }
	if($name === 'currency' || $name === 'listpricecurrency') $reference = 'currency.code';
	if($name === 'listpriceunit') $values = array_map('strval', Items_Service_PriceList::UNITS);
	if($name === 'id') $type = 'integer';
	if($sheet === 'items' && $name === 'type') $values = Items_Model_DbTable_Item::TYPES;
	if($sheet === 'items' && $name === 'lifecycle') $values = Items_Model_DbTable_Item::LIFECYCLES;
	if($name === 'priceruleaction') $values = Items_Service_CsvImport::PRICE_RULE_ACTIONS;
	if($name === 'deliverymode') $values = Items_Service_OptionRules::DELIVERY;
	if($name === 'dewawidiscount') $type = 'decimal';
	// Identity, data type, unit and visibility of attributes (PD-02 P1, P2); the group visibility is the level of the row's group.
	if($sheet === 'attributes' && $name === 'datatype') $values = Items_Service_AttributeIdentity::DATATYPES;
	if($sheet === 'attributes' && $name === 'unitcode') $values = array_keys(Items_Service_AttributeUnits::UNITS);
	if($sheet === 'attributes' && $name === 'origin') $values = Items_Service_AttributeReview::ORIGINS;
	if($sheet === 'attributes' && $name === 'reviewstate') $values = ['checked', 'changed', 'unchecked'];
	if($sheet === 'attributes' && in_array($name, ['visibility', 'setvisibility'], true)) $values = Items_Service_AttributeVisibility::LEVELS;
	if($sheet === 'relations' && $name === 'type') $values = Items_Service_ItemRelation::TYPES;
	if($sheet === 'relations' && in_array($name, ['sku', 'relatedsku'], true)) $reference = 'item.sku';
	// The parent of a variant is compared with the stored one only; the import never assigns it.
	if($key === 'items.variantof') $reference = 'item.sku';
	// The documents sheet names documents of the library; its facts are exported for reading only.
	if($sheet === 'documents') {
		$type = match($name) { 'document', 'ordering' => 'integer', 'public' => 'boolean', 'validfrom', 'validuntil' => 'date', default => 'text' };
		$values = $name === 'public' ? ['0', '1'] : null;
		$reference = ['sku' => 'item.sku', 'document' => 'librarydocument.id', 'version' => 'libraryversion.label'][$name] ?? null;
	}
	// The suppliers sheet names contacts by their number; yes and no are read as on the documents sheet.
	if($sheet === 'suppliers' && $name === 'sku') $reference = 'item.sku';
	if($sheet === 'suppliers' && $name === 'supplier') { $type = 'text'; $reference = 'contact.contactid'; }
	// The terms sheet names its supplier by the contact number and its scope by name, a category by its path.
	if($sheet === 'terms' && $name === 'supplier') { $type = 'text'; $reference = 'contact.contactid'; }
	if($sheet === 'terms' && isset(Items_Service_TermImport::SCOPES[$name])) { $type = 'text'; $reference = $name === 'category' ? 'category.title (Pfad)' : $name.'.name'; }
	if($sheet === 'terms' && $name === 'type') $values = Items_Service_SupplierTerms::TYPES;
	$entry += ['type' => $type, 'length' => $type === 'text' && $column ? $column['length'] : null, 'scale' => $column['scale'] ?? null, 'values' => $values, 'reference' => $reference];
	// Required columns of a sheet; a new item also needs a title.
	$required = in_array($name, Items_Service_ExcelImport::REQUIRED[$sheetKeys[$sheet]], true);
	$entry['required'] = $required ? 'always' : ($key === 'items.title' ? 'new' : 'no');
	// Export-only columns are read by the import without effect.
	$ignored = $listPrice !== null || ($sheet === 'items' && in_array($name, Items_Model_DbTable_Item::IMPORT_IGNORED, true)) || ($sheet === 'suppliers' && in_array($name, Items_Service_SupplierImport::EXPORT_ONLY, true)) || ($sheet === 'attributes' && in_array($name, Items_Model_DbTable_Itematr::EXPORT_ONLY, true)) || ($sheet === 'terms' && in_array($name, Items_Service_TermImport::EXPORT_ONLY, true));
	$entry['import'] = ['csv' => !$ignored, 'excel' => !$ignored];
	$entry['export'] = $column && !$pattern && in_array($table, DEEC_Export_Database::TABLES, true) && $name !== 'set' ? 'database' : ($pattern ? 'database (media)' : 'none');
	// Behaviour of an empty cell for an existing record. On the item sheet it keeps the stored value, unless clearing
	// the field is chosen in the preview, and a new item gets the default; eBay listing columns follow their own rules.
	$field = $sheet === 'items' ? Items_Model_DbTable_Item::importField(str_replace('{n}', '1', $name)) : $name;
	$protected = $sheet === 'items' && !in_array($field, ['sku', 'id'], true) && in_array($field, Items_Service_WorkbookImport::NEVER_CLEARED, true);
	$empty = match(true) {
		$required => 'error',
		$key === 'items.id' => 'no_check',
		$key === 'documents.version' => 'latest',
		$key === 'documents.public' || $key === 'documents.ordering' => 'keeps',
		$sheet === 'documents' => 'ignored',
		$sheet === 'suppliers' => $ignored ? 'ignored' : 'clears_null',
		$sheet === 'terms' => $ignored ? 'ignored' : (isset(Items_Service_TermImport::SCOPES[$name]) ? 'scope_all' : 'clears_null'),
		$sheet === 'attributes' && in_array($name, [...Items_Model_DbTable_Itematr::KEPT_FIELDS, 'setvisibility'], true) => 'keeps',
		$pattern && str_ends_with($name, 'url') => 'clears_list',
		$pattern && str_ends_with($name, 'ordering') => 'default',
		$name === 'dewawidiscount' || $name === 'ebayuserid' || $key === 'relations.approved' || $key === 'items.variantof' || $ignored => 'ignored',
		$key === 'relations.note' => 'keeps',
		$key === 'items.title' => 'keeps_required_new',
		$sheet === 'items' && !in_array($name, Items_Model_DbTable_Item::EBAY_LISTING, true) => Items_Service_WorkbookImport::clearable($field, ['nullable' => $tables['item'][$field]['nullable'] ?? false, 'text' => in_array($tables['item'][$field]['sql'] ?? '', ['char', 'varchar', 'tinytext', 'text', 'mediumtext', 'longtext'], true)]) ? 'keeps_unless_chosen' : 'keeps',
		$sheet === 'items' && $reference !== null && ($column['nullable'] ?? true) => 'clears_reference',
		in_array($type, ['decimal', 'date'], true) || (in_array($type, ['integer', 'boolean'], true) && ($column['nullable'] ?? false)) => 'clears_null',
		$type === 'integer' || $type === 'boolean' => 'error',
		default => 'clears_text',
	};
	// CSV files run through the workbook import, so both formats treat empty cells alike.
	$entry['empty'] = ['csv' => $empty, 'excel' => $empty];
	$entry['protected'] = $protected;
	$entry['supported'] = !in_array($key, $notes['unused'], true);
	$entry['template'] = in_array($name, Items_Service_ProductProfiles::GENERAL[$sheet], true);
	foreach($examples[$sheet] ?? [] as $row) if(($row[$name] ?? '') !== '') { $entry['example'] = (string)$row[$name]; break; }
	$entry['example'] ??= null;
	$entry['notes'] = $notes['notes'][$key]['de'] ?? null;
	return $entry;
};

$reference = ['format' => FORMAT, 'version' => FORMAT_VERSION,
	'conventions' => [
		'encoding' => 'UTF-8, byte order mark allowed',
		'csv' => ['separator' => [';', ','], 'enclosure' => ['"', "'"], 'header' => 'first row, column names as listed', 'limits' => ['bytes' => Items_Service_CsvImport::MAX_BYTES, 'rows' => Items_Service_CsvImport::MAX_ROWS, 'columns' => Items_Service_CsvImport::MAX_COLUMNS, 'cells' => Items_Service_CsvImport::MAX_CELLS]],
		'excel' => ['formats' => ['xlsx', 'xls'], 'sheet_names' => Items_Service_ExcelImport::ALIASES, 'required_columns' => Items_Service_ExcelImport::REQUIRED, 'limits' => ['bytes' => Items_Service_ExcelImport::MAX_BYTES, 'rows' => Items_Service_ExcelImport::MAX_ROWS, 'columns' => Items_Service_ExcelImport::MAX_COLUMNS, 'cells' => Items_Service_ExcelImport::MAX_CELLS]],
		'decimal' => 'point or comma, at most 4 decimal places, no thousands separator and no currency sign',
		'date' => 'YYYY-MM-DD',
		'boolean' => '0 or 1',
		'empty' => ['clears_text' => 'stores an empty text', 'clears_null' => 'removes the value', 'clears_reference' => 'removes the assignment', 'clears_list' => 'adds no entry; when replacing the list is chosen, it becomes the filled entries, so a row with every such cell empty clears the list (files stay)', 'default' => 'uses the default (position in the file)', 'error' => 'rejected', 'keeps' => 'keeps the stored value; a new item gets the default', 'keeps_required_new' => 'keeps the stored value; rejected for a new item', 'keeps_unless_chosen' => 'keeps the stored value unless clearing the field is chosen in the preview; a new item gets the default', 'no_check' => 'no check', 'ignored' => 'no effect', 'latest' => 'the newest version the user can read applies, also to later versions', 'other_key' => 'the row is matched by the other key column; a row without either is rejected', 'no_price' => 'the row gives no list price, never 0', 'no_levy' => 'the row states no recycling fee', 'list_currency' => 'the currency of the list', 'scope_all' => 'not this scope; with every scope cell empty the term applies to all items of the supplier'],
		'operations' => ['upsert' => 'an existing key updates the given columns only, an unknown key creates a record (unless only existing items are allowed); missing records are never deleted', 'add_list' => 'every item named in the file gets the listed entries, added or updated by their key (attributes: attrkey and instancekey, else group and title, FORM_CALC: title; options: group and SKU, else group and title; images and downloads: the file); columns the sheet does not contain keep the stored values; a changed attribute value is a new row in the place of the stored one, which stays as history; stored entries the file does not list are kept', 'relation_list' => 'every item named in the file gets the listed relations by item, related item and type; the row order per item and type is their order; a missing column or an empty note keeps the stored value, an empty date means no limit; the import never confirms: a new relation and one with a changed period are unconfirmed; stored relations the file does not list are kept, or removed when replacing is chosen in the preview', 'document_list' => 'every item named in the file uses the listed documents of the library by their number, at the given version or the newest; a document is published as a download of the item only with public 1, never removed from the downloads; the file never creates, changes or deletes a document, a version or a file; title, type, language and validity are facts of the library, a differing cell is a notice only; uses the file does not list are kept, or taken off when replacing is chosen in the preview', 'supplier_list' => 'every item named in the file gets the listed suppliers, identified by the contact number; only with the rights to edit purchase prices and to view contacts, otherwise the sheet is refused; an unknown, removed, foreign or ambiguous contact number is an error and the import never creates a contact; at most one usual supplier per item, which takes the mark from the others; suppliers the file does not list are kept, or taken off when replacing is chosen in the preview, except those whose contact cannot be read, which stay and are counted', 'term_list' => 'every supplier named in the file gets the listed terms, identified by supplier, scope, type and start; only with the rights to edit purchase prices and to view contacts, otherwise the sheet is refused; the supplier must supply an item of the tenant, its contact number and the scope name must resolve exactly, otherwise the row is an error; a missing column keeps the stored value; terms change no purchase price; terms the file does not list are kept, or removed as history when replacing is chosen in the preview, except those whose manufacturer, brand or category is removed or of another tenant, which no export lists', 'replace_list' => 'chosen per list in the preview: every item named in the file gets exactly the listed entries; entries not listed are kept as history and leave the list'],
		'repeat' => 'importing an unchanged file again writes nothing',
	],
	'excluded' => ['fields' => Items_Model_DbTable_Item::IMPORT_EXCLUDED, 'rule' => 'item columns that an import never writes; a file column of this name is rejected or ignored, the id column only checks the item (see items.id)'],
	'sheets' => [], 'profiles' => []];
foreach($sheets as $sheet => $definition) {
	$reference['sheets'][$sheet] = ['title' => $definition['title'], 'table' => $definition['table'], 'key' => $definition['key'], 'operation' => $definition['operation'], 'fields' => array_map(static fn($name) => $field($sheet, $name), $definition['columns'])];
	// Export-only columns are described like fields but kept apart: no import reads them.
	if(isset($exportOnly[$sheet])) $reference['sheets'][$sheet]['export_only'] = array_map(static fn($name) => $field($sheet, $name), array_keys($exportOnly[$sheet]));
}

// Export profiles, as the product export reads them (output only; the source is Items_Service_ProductProfiles).
foreach(Items_Service_ProductProfiles::PROFILES as $profile) foreach(Items_Service_ProductProfiles::sheets($profile) as $sheet) $reference['profiles'][$profile][$sheet] = Items_Service_ProductProfiles::profile($profile, $sheet, $sheets[$sheet]['columns']);
// Translation columns of the items sheet; which languages a file has depends on the tenant's websites.
$reference['translations'] = ['column' => '<field>:<language>', 'profiles' => Items_Service_ProductProfiles::TRANSLATED,
	'rule' => 'after each listed field one column per language of the tenant\'s websites that differs from its master language (the code as the website names it, e.g. en_US), even when empty; it holds the text for every website of that language, empty when not translated; texts for one website only are not exported; the import reads the columns of these languages back: a filled cell sets the text, an empty cell keeps the stored text unless its column is chosen to be cleared in the preview, a column of another language is unknown and read by nobody, and texts for one website only are never changed'];

// Manufacturer price lists: a separate page, not the product import. The file names items and their net list prices; the
// list's header (manufacturer, price date, currency, price unit) is given on the page.
$priceListNotes = $notes['pricelist'];
$priceListLabel = static function(string $source) use ($translators): array { return ['de' => $translators['de_DE']->t($source), 'en' => $translators['en_US']->t($source)]; };
$priceListForm = new Items_Form_PriceList();
$headerTypes = ['title' => ['text', 255, null, 'always'], 'manufacturerid' => ['integer', null, 'manufacturer.id', 'always'], 'version' => ['text', 64, null, 'no'], 'pricedate' => ['date', null, null, 'always'],
	'currency' => ['text', 3, 'currency.code', 'always'], 'priceunit' => ['integer', null, null, 'always'], 'basis' => ['text', null, null, 'always']];
$headerValues = ['priceunit' => array_map('strval', Items_Service_PriceList::UNITS), 'basis' => ['net']];
$priceHeader = [];
foreach($headerTypes as $name => [$type, $length, $ref, $required]) $priceHeader[] = ['name' => $name, 'label' => $priceListLabel($priceListForm->getElement($name)->getLabel()), 'type' => $type, 'length' => $length,
	'values' => $headerValues[$name] ?? null, 'reference' => $ref, 'required' => $required, 'notes' => $priceListNotes['header'][$name] ?? null];
$priceTypes = ['sku' => ['text', 'item.sku', 'other_key'], 'manufacturersku' => ['text', 'item.manufacturersku', 'other_key'], 'gtin' => ['text', 'item.gtin', 'no_check'], 'listprice' => ['decimal', null, 'no_price'], 'levy' => ['decimal', null, 'no_levy'],
	'currency' => ['text', 'currency.code', 'list_currency'], 'title' => ['text', null, 'ignored']];
if(array_keys($priceTypes) !== Items_Service_PriceList::FIELDS) throw new RuntimeException('Price list columns changed: '.implode(', ', Items_Service_PriceList::FIELDS));
$priceFields = [];
foreach($priceTypes as $name => [$type, $ref, $empty]) {
	$entry = ['name' => $name, 'label' => $priceListNotes['labels'][$name], 'type' => $type, 'length' => $type === 'text' ? 255 : null, 'scale' => $type === 'decimal' ? 4 : null, 'values' => null, 'reference' => $ref,
		'required' => in_array($name, Items_Service_PriceList::AREAS['pricelist'], true) ? 'always' : 'no', 'empty' => $empty];
	foreach($priceListNotes['examples'] as $row) if(($row[$name] ?? '') !== '') { $entry['example'] = (string)$row[$name]; break; }
	$priceFields[] = $entry + ['example' => $entry['example'] ?? null, 'notes' => $priceListNotes['notes'][$name] ?? null];
}
$reference['pricelist'] = ['title' => $priceListLabel('ITEMS_PRICELIST_IMPORT'), 'page' => $priceListNotes['page'], 'product_import' => false, 'tables' => ['pricelist', 'itemprice'],
	'formats' => ['csv', 'xlsx', 'xls'], 'sheet_names' => Items_Service_PriceList::ALIASES['pricelist'], 'required_columns' => Items_Service_PriceList::AREAS['pricelist'],
	'limits' => $reference['conventions']['excel']['limits'], 'header' => $priceHeader, 'fields' => $priceFields, 'rules' => $priceListNotes['rules']];

// Structures of items that the product data exchange deliberately leaves out, with where they are kept; each must exist.
$reference['outside'] = [];
foreach($notes['outside'] as $name => $entry) {
	[$table, $column] = array_pad(explode('.', $name, 2), 2, null);
	if(!isset($tables[$table]) || ($column !== null && !isset($tables[$table][$column]))) throw new RuntimeException('Unknown structure outside the exchange: '.$name);
	$reference['outside'][] = ['name' => $name, 'title' => $entry['title'], 'maintained' => $entry['maintained'], 'export' => in_array($table, DEEC_Export_Database::TABLES, true) ? 'database' : 'none', 'notes' => $entry['notes']];
}

// Read-only sheets of the export (Items_Service_ProductArchive::READ_ONLY): the attribute templates of the technical groups
// in the full export, one row per template line, and in the AI export the missing public attributes of each item and the
// hints on every column; every import skips them with a notice. Columns from Items_Service_ProductProfiles; labels and
// notes of the templates sheet also serve the columns of the same name on the gaps sheet.
$readOnlyField = static function(string $sheet, string $name) use ($tables, $notes): array {
	$own = $notes['read_only'][$sheet];
	$templates = $notes['read_only']['templates'];
	if($name === 'sku') return ['name' => $name, 'label' => $own['labels'][$name], 'type' => 'text', 'length' => $tables['item']['sku']['length'], 'values' => null, 'reference' => 'item.sku', 'notes' => $own['notes'][$name] ?? null];
	if($sheet === 'hints') return ['name' => $name, 'label' => $own['labels'][$name], 'type' => 'text', 'length' => null, 'values' => null, 'reference' => null, 'notes' => $own['notes'][$name] ?? null];
	$column = $tables['itematrtemplateline'][['choices' => 'allowed_json', 'technicalgroup' => ''][$name] ?? $name] ?? null;
	$type = $column && $column['sql'] === 'tinyint' && $column['length'] === 1 ? 'boolean' : 'text';
	$values = match($name) {
		'datatype' => Items_Service_AttributeTemplates::DATATYPES,
		'visibility' => Items_Service_AttributeVisibility::LEVELS,
		'unitcode' => array_keys(Items_Service_AttributeUnits::UNITS),
		'conditionkind' => array_keys(Items_Service_AttributeConditionKinds::KINDS),
		default => $type === 'boolean' ? ['0', '1'] : null,
	};
	return ['name' => $name, 'label' => $own['labels'][$name] ?? $templates['labels'][$name], 'type' => $type, 'length' => $type === 'text' && $column ? $column['length'] : null, 'values' => $values,
		'reference' => $name === 'technicalgroup' ? 'category.title (Pfad)' : null, 'notes' => $own['notes'][$name] ?? $templates['notes'][$name] ?? null];
};
$readOnlySheets = ['templates' => [['full'], null, Items_Service_ProductProfiles::TEMPLATE_COLUMNS], 'gaps' => [['ai'], 'gaps', Items_Service_ProductProfiles::GAP_COLUMNS], 'hints' => [['ai'], null, Items_Service_ProductProfiles::HINT_COLUMNS]];
if(array_keys($readOnlySheets) !== array_keys(Items_Service_ProductArchive::READ_ONLY)) throw new RuntimeException('Read-only sheets without a description: '.implode(', ', array_keys(Items_Service_ProductArchive::READ_ONLY)));
foreach($readOnlySheets as $sheet => [$profiles, $jsonl, $columns]) {
	$reference['read_only'][$sheet] = ['title' => ['de' => Items_Service_ProductArchive::READ_ONLY[$sheet], 'en' => $notes['read_only'][$sheet]['title']['en']], 'table' => $sheet === 'hints' ? null : 'itematrtemplateline',
		'profiles' => $profiles, 'csv' => $sheet.'.csv', 'jsonl' => $jsonl, 'import' => false, 'fields' => array_map(static fn($name) => $readOnlyField($sheet, $name), $columns), 'rules' => $notes['read_only'][$sheet]['rules']];
}

// Template columns: the hand-picked common columns, in the order of the reference. Each must be a supported import field.
$templateColumns = static function(string $sheet) use ($reference, $notes): array {
	$columns = array_column(array_filter($reference['sheets'][$sheet]['fields'], static fn($entry) => $entry['template']), 'name');
	if($unknown = array_diff(Items_Service_ProductProfiles::GENERAL[$sheet], $columns)) throw new RuntimeException('Unknown template columns: '.implode(', ', $unknown));
	foreach($reference['sheets'][$sheet]['fields'] as $entry) if($entry['template'] && !$entry['supported']) throw new RuntimeException('Unsupported template column: '.$entry['name']);
	return $columns;
};

$files = [];
// The hints of the product data export: label and note of every column of the import sheets in German and English,
// with the translation columns of the item texts. A PHP array, so the application never reads docs/ at runtime.
$hints = [];
foreach($reference['sheets'] as $sheet => $definition) foreach(array_merge($definition['fields'], $definition['export_only'] ?? []) as $entry) {
	$hints[$sheet][$entry['name']] = ['label' => $entry['label'], 'note' => $notes['notes'][$sheet.'.'.$entry['name']] ?? null];
}
foreach(array_unique(array_merge(...array_values(Items_Service_ProductProfiles::TRANSLATED))) as $name) {
	$hints['items'][$name.':{language}'] = ['label' => array_map(static fn($language) => sprintf($notes['translation']['label'][$language], $hints['items'][$name]['label'][$language]), ['de' => 'de', 'en' => 'en']), 'note' => $notes['translation']['notes']];
}
$php = static function(mixed $value, string $indent = '') use (&$php): string {
	if(!is_array($value)) return $value === null ? 'null' : var_export($value, true);
	$lines = [];
	foreach($value as $key => $item) $lines[] = $indent."\t".var_export($key, true).' => '.$php($item, $indent."\t").',';
	return "[\n".implode("\n", $lines)."\n".$indent.']';
};
$files['field-hints.php'] = "<?php\n\n// Generated by tools/product-data-reference.php from docs/product-data/field-notes.json and the field definitions; do\n"
	."// not edit. Sheet => column => label and note (null: none) in German and English, for the hints of the product data export.\n"
	.'return '.$php($hints).";\n";
// Generated files outside docs/product-data, unless another output directory is given.
$paths = isset($options['out']) ? [] : ['field-hints.php' => $root.'/application/modules/items/data/field-hints.php'];
$files['field-reference.json'] = json_encode($reference, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)."\n";

// Human-readable reference.
$text = static fn($value): string => str_replace(['|', "\n"], ['\\|', ' '], (string)$value);
$emptyText = ['clears_text' => 'leert', 'clears_null' => 'leert', 'clears_reference' => 'entfernt die Zuordnung', 'clears_list' => 'kein Eintrag (bei Ersetzen und alle leer: Liste leer)', 'default' => 'Standard (Position)', 'error' => 'Fehler', 'keeps' => 'behält (neu: Standard)', 'keeps_required_new' => 'behält (neu: Fehler)', 'keeps_unless_chosen' => 'behält, außer Leeren gewählt (neu: Standard)', 'no_check' => 'keine Prüfung', 'ignored' => 'ohne Wirkung', 'latest' => 'neueste Version', 'other_key' => 'Zuordnung über die andere Schlüsselspalte (beide leer: Fehler)', 'no_price' => 'kein Listenpreis (nie 0)', 'no_levy' => 'kein Beitrag angegeben', 'list_currency' => 'Währung der Liste', 'scope_all' => 'nicht dieser Bereich (alle leer: alle Artikel des Lieferanten)'];
$md = "# Feldreferenz Produktdaten\n\nErzeugt aus den Felddefinitionen des Codes (`php tools/product-data-reference.php`); nicht von Hand bearbeiten.\n"
	."Format `".FORMAT."`, Version ".FORMAT_VERSION.". Maschinenlesbar: [field-reference.json](field-reference.json).\n\n"
	."Vorlagen: [templates/](templates/) (leer) und [templates/examples/](templates/examples/) (synthetische Beispiele).\n\n"
	."Welche Version was unterstützt und was in Entwicklung ist: [Stand der Unterstützung](README.md#stand-der-unterstützung). Die Spalte „Leere Zelle“ beschreibt das heutige Verhalten.\n\n"
	."Regeln: UTF-8; CSV mit `;` oder `,`; Dezimalzahlen mit Punkt oder Komma, höchstens 4 Nachkommastellen, ohne Tausendertrennzeichen;"
	." Datum `JJJJ-MM-TT`; Ja/Nein als `1`/`0`. Nur die Spalten der Datei werden geändert. Ein unveränderter Wiederimport schreibt nichts.\n"
	."Eine leere Zelle ändert einen bestehenden Artikel nicht, außer das Leeren des Felds ist in der Vorschau gewählt (siehe Spalte „Leere Zelle“); neue Artikel erhalten Standardwerte.\n\n"
	."Nie importiert: ".implode(', ', array_map(static fn($name) => '`'.$name.'`', Items_Model_DbTable_Item::IMPORT_EXCLUDED))." (Spalte `id` nur als Prüfspalte).\n";
foreach($reference['sheets'] as $sheet => $definition) {
	$md .= "\n## ".$definition['title']['de']." (`".$sheet."`)\n\nSchlüssel `".$definition['key']."`; "
		.match($definition['operation']) { 'upsert' => 'vorhandene Datensätze werden aktualisiert, unbekannte angelegt, fehlende nie gelöscht.', 'document_list' => 'jeder genannte Artikel verwendet die aufgeführten Unterlagen der Bibliothek, erkannt an ihrer Nummer, in der angegebenen oder der neuesten Version. Nur mit `public` 1 wird eine Unterlage als Download des Artikels veröffentlicht; ein Download wird nie entfernt. Der Import legt nie Unterlagen, Versionen oder Dateien an, ändert oder löscht sie; Titel, Art, Sprache und Gültigkeit stammen aus der Bibliothek, eine abweichende Zelle ist nur ein Hinweis. Nicht aufgeführte Unterlagen bleiben; ist in der Vorschau „Ersetzen“ gewählt, werden sie vom Artikel genommen.', 'supplier_list' => 'jeder genannte Artikel erhält die aufgeführten Lieferanten, erkannt an der Kontaktnummer. Nur mit den Rechten, Einkaufspreise zu bearbeiten und Kontakte zu sehen; sonst wird das Blatt abgelehnt. Eine unbekannte, gelöschte, fremde oder mehrdeutige Kontaktnummer ist ein Fehler; der Import legt nie Kontakte an. Je Artikel höchstens ein üblicher Lieferant, der die Markierung von den anderen übernimmt. Nicht aufgeführte Lieferanten bleiben; ist in der Vorschau „Ersetzen“ gewählt, werden sie vom Artikel genommen, außer Lieferanten mit nicht lesbarem Kontakt: Diese bleiben und werden gezählt.', 'term_list' => 'jeder genannte Lieferant erhält die aufgeführten Konditionen, erkannt an Lieferant, Bereich, Art und Beginn. Nur mit den Rechten, Einkaufspreise zu bearbeiten und Kontakte zu sehen; sonst wird das Blatt abgelehnt. Der Lieferant muss Lieferant eines Artikels des Mandanten sein; Kontaktnummer und Name des Bereichs müssen eindeutig passen, sonst ist die Zeile ein Fehler. Eine fehlende Spalte behält den gespeicherten Wert. Konditionen ändern keinen Einkaufspreis. Nicht aufgeführte Konditionen bleiben; ist in der Vorschau „Ersetzen“ gewählt, werden sie entfernt (historisch erhalten), außer Konditionen mit gelöschtem oder fremdem Hersteller, Marke oder Kategorie, die kein Export nennt.', 'relation_list' => 'jeder genannte Artikel erhält die aufgeführten Beziehungen, erkannt an Artikel, Bezugsartikel und Typ; die Reihenfolge der Zeilen je Artikel und Typ ist ihre Reihenfolge. Eine fehlende Spalte und eine leere Notiz behalten den gespeicherten Wert, ein leeres Datum bedeutet unbegrenzt. Der Import bestätigt nie: Neue Beziehungen und solche mit geändertem Zeitraum sind unbestätigt. Nicht aufgeführte Beziehungen bleiben; ist in der Vorschau „Ersetzen“ gewählt, werden sie entfernt.', default => 'jeder genannte Artikel erhält die aufgeführten Einträge, ergänzt oder aktualisiert nach ihrem Schlüssel; nicht aufgeführte Einträge bleiben, Spalten, die das Blatt nicht enthält, behalten die gespeicherten Werte. Ist in der Vorschau „Ersetzen“ gewählt, erhält er genau die aufgeführte Liste; nicht aufgeführte Einträge werden historisiert.' }."\n\n"
		."| Feld | Bezeichnung | Typ | Pflicht | Werte / Referenz | Leere Zelle | Export | Beispiel | Hinweis |\n|---|---|---|---|---|---|---|---|---|\n";
	foreach(array_merge($definition['fields'], $definition['export_only'] ?? []) as $entry) {
		$typeText = $entry['type'].($entry['length'] ? ' ('.$entry['length'].')' : '').($entry['scale'] ? ' ('.$entry['scale'].' Stellen)' : '');
		$valuesText = $entry['values'] ? implode(', ', array_map(static fn($value) => '`'.$value.'`', $entry['values'])) : ($entry['reference'] ? '→ '.$entry['reference'] : '');
		$emptyCell = $emptyText[$entry['empty']['csv']].($entry['empty']['excel'] !== $entry['empty']['csv'] ? ' / '.$emptyText[$entry['empty']['excel']] : '');
		$hint = trim(($entry['supported'] ? '' : 'Ohne Nutzung in DEWAWI. ').($entry['protected'] ? 'Im Import geschützt. ' : '').($entry['notes'] ?? ''));
		$md .= '| `'.$entry['name'].'` | '.$text($entry['label']['de']).' | '.$typeText.' | '.['always' => 'ja', 'new' => 'neue Artikel', 'no' => ''][$entry['required']]
			.' | '.$text($valuesText).' | '.$emptyCell.' | '.['database' => 'DB-Export', 'database (media)' => 'DB-Export (media)', 'none' => '–'][$entry['export']].' | '.$text($entry['example'] ?? '').' | '.$text($hint)." |\n";
	}
}
$profileTitles = ['full' => 'Vollständig (verlustfreier Wiederimport, IDs statt Namen)', 'ai' => 'Externe Bearbeitung und KI (Namen statt IDs, ohne Einkaufsdaten, interne Notizen, Preiskonditionen und interne Arbeitsfelder)', 'general' => 'Allgemein (Spalten der Vorlagen)', 'technical' => 'Technisch (Attribute ohne Preise)', 'prices' => 'Preise', 'text' => 'Texte', 'status' => 'Status'];
$md .= "\n## Exportprofile\n\nSpalten je Profil und Blatt in der Reihenfolge der Vorlage; Medienspalten als Muster. Kein Profil enthält den Importrabatt `dewawidiscount` oder die eBay-Angebotsspalten (`ebayuserid`, `ebaycategory1`, `ebaycategory2`, `ebaystorecategory1`, `ebaystorecategory2`): Ihr Import legt das Angebot ohne Richtlinien und Veröffentlichungsstand neu an. Attribute, Optionen, Bilder und Downloads ergänzt der Wiederimport standardmäßig; Spalten, die ein Profil nicht enthält, bleiben dabei unverändert. "
	."Die Profile *Allgemein* (`general`) und *Technisch* (`technical`) enthalten auch Merkmalswerte an internen Betriebspunkten (Werte unter einer Bezugsbedingung), *Technisch* zusätzlich mit deren Schlüssel in `condition`; sie sind für die Arbeit im eigenen Unternehmen gedacht, nicht für Leser außerhalb. Für die Weitergabe an Dritte ist das Profil *KI* (`ai`) bestimmt: Es enthält Werte unter einer Bezugsbedingung nur, wenn diese veröffentlicht ist, mit `Schlüssel@Revision` in `condition` und dem öffentlichen Text in `conditiontext`. "
	."Die Profile Vollständig und Preise enthalten mit dem Recht für Einkaufspreise den aktuellen Listenpreis des Herstellers (`".implode('`, `', Items_Service_ProductProfiles::LIST_PRICES)."`, aus der jüngsten gültigen Herstellerpreisliste, leer ohne eine); der Import liest diese Spalten nicht, Listenpreise ändert nur eine Herstellerpreisliste.\n\n| Profil | Blatt | Spalten |\n|---|---|---|\n";
foreach($reference['profiles'] as $profile => $profileSheets) foreach($profileSheets as $sheet => $columns) $md .= '| '.$profileTitles[$profile].' (`'.$profile.'`) | `'.$sheet.'` | '.$text(implode(', ', array_map(static fn($name) => '`'.$name.'`', $columns)))." |\n";
$md .= "\nÜbersetzte Websitetexte stehen auf dem Blatt `items` direkt hinter ihrem Feld, je Sprache der Websites des Mandanten, die von seiner Stammsprache abweicht, eine Spalte `<feld>:<sprache>` (etwa `shoptitle:en_US`), auch wenn sie leer ist. Sie enthält den Text für alle Websites dieser Sprache; nur für eine Website gepflegte Texte exportiert keine Datei. "
	.implode('; ', array_map(static fn($profile) => 'Profil `'.$profile.'`: '.implode(', ', array_map(static fn($name) => '`'.$name.'`', Items_Service_ProductProfiles::TRANSLATED[$profile])), array_keys(Items_Service_ProductProfiles::TRANSLATED)))."; die übrigen Profile enthalten keine Übersetzungen.\n";
$pricelist = $reference['pricelist'];
$md .= "\n## ".$pricelist['title']['de']." (`pricelist`)\n\nEigene Seite (".$pricelist['page']['de']."), nicht Teil des Produktdatenimports. Tabellenblatt mit der Spalte `listprice`, etwa „Preisliste“; "
	."Formate ".implode(', ', $pricelist['formats']).". ".implode(' ', $pricelist['rules']['de'])."\n\nAngaben auf der Seite:\n\n| Feld | Bezeichnung | Typ | Pflicht | Werte / Referenz | Hinweis |\n|---|---|---|---|---|---|\n";
foreach($pricelist['header'] as $entry) $md .= '| `'.$entry['name'].'` | '.$text($entry['label']['de']).' | '.$entry['type'].($entry['length'] ? ' ('.$entry['length'].')' : '').' | '.['always' => 'ja', 'no' => ''][$entry['required']]
	.' | '.$text($entry['values'] ? implode(', ', array_map(static fn($value) => '`'.$value.'`', $entry['values'])) : ($entry['reference'] ? '→ '.$entry['reference'] : '')).' | '.$text($entry['notes'] ?? '')." |\n";
$md .= "\nSpalten der Datei:\n\n| Feld | Bezeichnung | Typ | Pflicht | Referenz | Leere Zelle | Beispiel | Hinweis |\n|---|---|---|---|---|---|---|---|\n";
foreach($pricelist['fields'] as $entry) $md .= '| `'.$entry['name'].'` | '.$text($entry['label']['de']).' | '.$entry['type'].($entry['scale'] ? ' ('.$entry['scale'].' Stellen)' : '').' | '.['always' => 'ja', 'no' => ''][$entry['required']]
	.' | '.$text($entry['reference'] ? '→ '.$entry['reference'] : '').' | '.$emptyText[$entry['empty']].' | '.$text($entry['example'] ?? '').' | '.$text($entry['notes'] ?? '')." |\n";
$md .= "\n## Nicht im Produktdatenaustausch\n\nDiese Daten der Artikel gehören bewusst zu keinem Blatt und keinem Exportprofil; sie werden an der genannten Stelle gepflegt.\n\n| Struktur | Inhalt | Gepflegt | Export | Hinweis |\n|---|---|---|---|---|\n";
foreach($reference['outside'] as $entry) $md .= '| `'.$entry['name'].'` | '.$text($entry['title']['de']).' | '.$text($entry['maintained']['de']).' | '.['database' => 'DB-Export', 'none' => '–'][$entry['export']].' | '.$text($entry['notes']['de'])." |\n";
foreach($reference['read_only'] as $sheet => $readOnlySheet) {
	$md .= "\n## ".$readOnlySheet['title']['de']." (`".$sheet."`, nur lesbar)\n\n".implode(' ', $readOnlySheet['rules']['de'])."\n\n| Feld | Bezeichnung | Typ | Werte / Referenz | Hinweis |\n|---|---|---|---|---|\n";
	foreach($readOnlySheet['fields'] as $entry) $md .= '| `'.$entry['name'].'` | '.$text($entry['label']['de']).' | '.$entry['type'].($entry['length'] ? ' ('.$entry['length'].')' : '')
		.' | '.$text($entry['values'] ? implode(', ', array_map(static fn($value) => '`'.$value.'`', $entry['values'])) : ($entry['reference'] ? '→ '.$entry['reference'] : '')).' | '.$text($entry['notes']['de'] ?? '')." |\n";
}
$files['field-reference.md'] = $md;

// Templates: header-only CSV files, the synthetic examples as CSV and one workbook with all sheets and a help sheet.
$csv = static function(array $header, array $rows): string {
	$stream = fopen('php://temp', 'w+');
	fputcsv($stream, $header, ';', '"', '');
	foreach($rows as $row) fputcsv($stream, array_map(static fn($name) => $row[$name] ?? '', $header), ';', '"', '');
	rewind($stream); $content = stream_get_contents($stream); fclose($stream);
	return $content;
};
$status = ['sku', 'lifecycle'];
$statusDate = $reference['profiles']['status']['items'];
$templates = ['items' => $templateColumns('items'), 'attributes' => $templateColumns('attributes'), 'options' => $templateColumns('options'), 'relations' => $templateColumns('relations'), 'documents' => $templateColumns('documents'), 'suppliers' => $templateColumns('suppliers'), 'terms' => $templateColumns('terms')];
foreach($templates as $sheet => $columns) {
	$files['templates/'.$sheet.'.csv'] = $csv($columns, []);
	$files['templates/examples/'.$sheet.'.csv'] = $csv($columns, $examples[$sheet]);
}
$files['templates/pricelist.csv'] = $csv(Items_Service_PriceList::FIELDS, []);
$files['templates/examples/pricelist.csv'] = $csv(Items_Service_PriceList::FIELDS, $priceListNotes['examples']);
$files['templates/status.csv'] = $csv($status, []);
$files['templates/status-date.csv'] = $csv($statusDate, []);
$files['templates/examples/status.csv'] = $csv($status, $examples['items']);
$files['templates/examples/status-date.csv'] = $csv($statusDate, $examples['items']);

$workbook = static function(bool $withExamples) use ($templates, $examples, $reference, $emptyText): string {
	$book = new PhpOffice\PhpSpreadsheet\Spreadsheet();
	$book->getProperties()->setCreator('DEWAWI')->setLastModifiedBy('DEWAWI')->setCreated(0)->setModified(0)->setTitle('DEWAWI Produktdaten');
	$index = 0;
	// Document and contact numbers are given per tenant, so the documents, suppliers and terms sheets come from the full
	// export, not from the workbooks.
	foreach(array_diff_key($templates, ['documents' => true, 'suppliers' => true, 'terms' => true]) as $sheet => $columns) {
		$worksheet = $index++ ? $book->createSheet() : $book->getActiveSheet();
		$worksheet->setTitle($reference['sheets'][$sheet]['title']['de']);
		$worksheet->fromArray($columns, null, 'A1');
		// Every cell is text so that numbers such as article numbers with leading zeros stay unchanged.
		if($withExamples) foreach($examples[$sheet] as $row => $values) foreach($columns as $column => $name) {
			$worksheet->setCellValueExplicit([$column + 1, $row + 2], (string)($values[$name] ?? ''), PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING);
		}
	}
	$help = $book->createSheet()->setTitle('Hilfe');
	$help->fromArray(['Nur die Spalten der Datei werden geändert; eine leere Zelle ist ein Wert. Nicht gepflegte Spalten löschen. Feldreferenz: docs/product-data/field-reference.md'], null, 'A1');
	$help->fromArray(['Blatt', 'Feld', 'Bezeichnung', 'Typ', 'Pflicht', 'Werte / Referenz', 'Leere Zelle', 'Hinweis'], null, 'A3');
	$line = 4;
	foreach($reference['sheets'] as $sheet => $definition) foreach(array_merge($definition['fields'], $definition['export_only'] ?? []) as $entry) {
		if(!$entry['supported']) continue;
		$help->fromArray([$definition['title']['de'], $entry['name'], $entry['label']['de'], $entry['type'], ['always' => 'ja', 'new' => 'neue Artikel', 'no' => ''][$entry['required']], $entry['values'] ? implode(', ', $entry['values']) : (string)$entry['reference'], $emptyText[$entry['empty']['excel']], (string)$entry['notes']], null, 'A'.$line++, true);
	}
	$book->setActiveSheetIndex(0);
	$stream = fopen('php://memory', 'w+');
	(new PhpOffice\PhpSpreadsheet\Writer\Xlsx($book))->save($stream);
	rewind($stream); $content = stream_get_contents($stream); fclose($stream);
	return $content;
};
$files['templates/product-data.xlsx'] = $workbook(false);
$files['templates/examples/product-data.xlsx'] = $workbook(true);

// The price list workbook: one price sheet, every cell text, without help sheet (the header is given on the page).
$priceWorkbook = static function(bool $withExamples) use ($priceListNotes): string {
	$book = new PhpOffice\PhpSpreadsheet\Spreadsheet();
	$book->getProperties()->setCreator('DEWAWI')->setLastModifiedBy('DEWAWI')->setCreated(0)->setModified(0)->setTitle('DEWAWI Herstellerpreisliste');
	$worksheet = $book->getActiveSheet()->setTitle('Preisliste');
	$worksheet->fromArray(Items_Service_PriceList::FIELDS, null, 'A1');
	if($withExamples) foreach($priceListNotes['examples'] as $row => $values) foreach(Items_Service_PriceList::FIELDS as $column => $name) {
		$worksheet->setCellValueExplicit([$column + 1, $row + 2], (string)($values[$name] ?? ''), PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING);
	}
	$stream = fopen('php://memory', 'w+');
	(new PhpOffice\PhpSpreadsheet\Writer\Xlsx($book))->save($stream);
	rewind($stream); $content = stream_get_contents($stream); fclose($stream);
	return $content;
};
$files['templates/pricelist.xlsx'] = $priceWorkbook(false);
$files['templates/examples/pricelist.xlsx'] = $priceWorkbook(true);

// Workbooks are compared by their cell contents, all other files byte by byte.
$cells = static function(string $content): array {
	$path = tempnam(sys_get_temp_dir(), 'dewawi-product-data-');
	file_put_contents($path, $content);
	try { $book = PhpOffice\PhpSpreadsheet\IOFactory::createReader('Xlsx')->setReadDataOnly(true)->load($path); }
	finally { unlink($path); }
	$result = [];
	foreach($book->getAllSheets() as $sheet) $result[$sheet->getTitle()] = $sheet->toArray(null, false, false, false);
	return $result;
};
$different = [];
foreach($files as $name => $content) {
	$path = $paths[$name] ?? $target.'/'.$name;
	$same = is_file($path) && (str_ends_with($name, '.xlsx') ? $cells(file_get_contents($path)) === $cells($content) : file_get_contents($path) === $content);
	if($same) continue;
	$different[] = $name;
	if($check) continue;
	if(!is_dir(dirname($path))) mkdir(dirname($path), 0775, true);
	file_put_contents($path, $content);
}
if($check && $different) { fwrite(STDERR, 'Outdated product data reference: '.implode(', ', $different)."\nRun php tools/product-data-reference.php\n"); exit(1); }
echo $check ? "Product data reference is current\n" : ($different ? 'Written: '.implode(', ', $different)."\n" : "Product data reference is current\n");
