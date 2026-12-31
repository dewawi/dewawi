<?php

// Product data profiles: the import columns of each sheet in template order and the columns each export profile
// contains. The field reference generator, the templates and the product export read them only here. Profiles carry no
// rights; the export checks those.
class Items_Service_ProductProfiles
{
	const PROFILES = ['full', 'ai', 'general', 'technical', 'prices', 'text', 'status'];

	const SHEETS = ['items' => 'item', 'attributes' => 'itematr', 'options' => 'itemopt', 'relations' => 'itemrelation', 'documents' => 'libraryuse', 'suppliers' => 'itemsupplier', 'terms' => 'supplierterms'];

	// A download also carries its facts (Application_Service_Documents::DOWNLOAD_FACTS); an image has none.
	const MEDIA = ['image{n}url', 'image{n}title', 'image{n}ordering', 'media{n}url', 'media{n}title', 'media{n}ordering', 'media{n}doctype', 'media{n}language', 'media{n}revision', 'media{n}validfrom', 'media{n}validuntil'];

	// Names and paths that the import resolves to a stored reference; a profile holds one without its target, which the
	// export adds beside it only for references without a unique name (VM-66).
	const ALIASES = ['manufacturer' => 'manufacturerid', 'tax' => 'taxid', 'uom' => 'uomid', 'brand' => 'brandid', 'series' => 'seriesid', 'category' => 'catid', 'shopcategory' => 'shopcatid'];

	// Columns no profile exports: the discount the import applies to a price, which nothing stores, and the eBay listing
	// columns, whose import recreates the listing without its policies and publication state.
	const IMPORT_ONLY = ['dewawidiscount', 'ebayuserid', 'ebaycategory1', 'ebaycategory2', 'ebaystorecategory1', 'ebaystorecategory2'];

	// Export-only columns of the items sheet in the full and prices profiles: the current manufacturer list price
	// (Items_Service_PriceList::current()). The import does not read them; list prices change only through a price list.
	const LIST_PRICES = ['listprice', 'listpricecurrency', 'listpriceunit', 'listpricedate'];
	// The column of the AI profile with the public text of a released reference condition (AttributeConditions::publicText()).
	const CONDITION_TEXT = 'conditiontext';

	// Purchase data, internal notes and customer or supplier price conditions on every sheet.
	const AI_EXCLUDED = ['cost', 'margin', 'notes', 'info', 'priceruleamount', 'priceruleaction'];

	// The AI profile as a fixed allowlist: a new import column reaches it only by a reviewed change here, never by a new
	// table column. It is the full profile without AI_EXCLUDED and without the internal working fields (stock keeping,
	// reorder level, warehouse, shop, shipping class, marketplace categories, pinning), with names instead of stored IDs on the items
	// sheet as in the general profile and for the manufacturer of attributes and options (VM-55), so that an outside reader
	// understands every column.
	const AI = [
		'items' => ['id', 'sku', 'gtin', 'title', 'subtitle', 'shoptitle', 'ebaytitle', 'amazontitle', 'shopenabled', 'albiseligible', 'ebayenabled', 'amazonenabled', 'type', 'video', 'description', 'shopdescription', 'shopdescriptionshort', 'shopdescriptionmini', 'ebaydescription', 'amazondescription', 'minquantity', 'orderquantity', 'deliverytime', 'deliverytimeoos', 'price', 'specialprice', 'specialpricefrom', 'specialpriceuntil', 'currency', 'manufacturersku', 'manufacturergtin', 'ctn', 'origincountry', 'originregion', 'length', 'width', 'height', 'weight', 'packlength', 'packwidth', 'packheight', 'packweight', 'lifecycle', 'discontinuedate', 'manufacturer', 'tax', 'uom', 'brand', 'series', 'category', 'shopcategory', 'variantof', 'slug', 'image{n}url', 'image{n}title', 'image{n}ordering', 'media{n}url', 'media{n}title', 'media{n}ordering', 'media{n}doctype', 'media{n}language', 'media{n}revision', 'media{n}validfrom', 'media{n}validuntil'],
		'attributes' => ['sku', 'set', 'title', 'value', 'image', 'description', 'price', 'taxrate', 'quantity', 'total', 'currency', 'uom', 'manufacturer', 'manufacturersku', 'attrkey', 'instancekey', 'datatype', 'unitcode', 'condition'],
		'options' => ['parentsku', 'sku', 'set', 'title', 'image', 'description', 'price', 'taxrate', 'quantity', 'total', 'currency', 'uom', 'manufacturer', 'manufacturersku', 'deliverymode', 'configgroup', 'recommended', 'technicalref', 'includes', 'excludes', 'requires'],
		'relations' => ['sku', 'type', 'relatedsku', 'validfrom', 'validuntil'],
	];

	// The common columns of the templates, with names instead of IDs.
	const GENERAL = [
		'items' => ['sku', 'variantof', 'gtin', 'title', 'subtitle', 'type', 'description', 'cost', 'price', 'currency', 'manufacturersku', 'ctn', 'origincountry', 'length', 'width', 'height', 'weight', 'lifecycle', 'discontinuedate', 'brandid', 'seriesid', 'manufacturer', 'tax', 'uom', 'category', 'modelnames'],
		'attributes' => ['sku', 'set', 'title', 'value', 'description', 'uom'],
		'options' => ['parentsku', 'sku', 'set', 'title', 'description', 'price', 'deliverymode', 'configgroup', 'recommended', 'technicalref', 'includes', 'excludes', 'requires'],
		'relations' => ['sku', 'type', 'relatedsku', 'validfrom', 'validuntil', 'note'],
		'documents' => ['sku', 'document', 'version', 'public', 'ordering'],
		'suppliers' => ['sku', 'supplier', 'suppliersku', 'isdefault', 'cost', 'currency', 'minorderqty', 'deliverydays', 'validfrom', 'validuntil', 'notes'],
		'terms' => ['supplier', 'manufacturer', 'brand', 'category', 'type', 'value', 'currency', 'validfrom', 'validuntil', 'notes'],
	];

	// Technical item columns and the technical part of the attributes: no attribute prices or price conditions.
	const TECHNICAL = [
		'items' => ['sku', 'length', 'width', 'height', 'weight', 'packlength', 'packwidth', 'packheight', 'packweight', 'ctn', 'origincountry', 'originregion', 'manufacturerid', 'manufacturersku', 'manufacturergtin', 'modelnames'],
		'attributes' => ['sku', 'set', 'title', 'value', 'image', 'description', 'uom', 'manufacturerid', 'manufacturersku', 'attrkey', 'instancekey', 'datatype', 'unitcode', 'condition'],
	];

	// Prices with the keys that identify their rows.
	const PRICES = [
		'items' => ['sku', 'cost', 'price', 'specialprice', 'specialpricefrom', 'specialpriceuntil', 'margin', 'currency', 'taxid'],
		'attributes' => ['sku', 'set', 'title', 'price', 'taxrate', 'priceruleamount', 'priceruleaction', 'currency'],
		'options' => ['parentsku', 'sku', 'set', 'title', 'price', 'taxrate', 'priceruleamount', 'priceruleaction', 'currency'],
	];

	// The texts DEWAWI shows or searches, with the meta title and description of the item page; unused marketplace texts,
	// the mini description (no page shows it) and the video stay out.
	const TEXT = ['sku', 'title', 'subtitle', 'shoptitle', 'description', 'shopdescription', 'shopdescriptionshort', 'metatitle', 'metadescription'];

	const STATUS = ['sku', 'lifecycle', 'discontinuedate'];

	// The read-only sheet of the full workbook and CSV export (Items_Service_ProductArchive::READ_ONLY): the attribute
	// templates of the technical groups of the exported items, one row per template line (PD-02 P4). Templates are kept
	// on their page only; the import never writes the sheet. choices are the stored codes and labels of a choice (enum).
	// The read-only sheet of the AI export (PIM-132 K6): per item the public lines of the template of its technical group
	// that it has no value for, so that a reader sees what to fill in and which codes a choice allows (choices: a JSON list
	// of the codes, without labels). Internal lines and the names of groups and templates stay out; the import never reads
	// the sheet.
	const GAP_COLUMNS = ['sku', 'attrkey', 'settitle', 'title', 'datatype', 'unitcode', 'choices'];
	// The read-only hints of the AI export: the editing rules, then label and note of every column of the file
	// (application/modules/items/data/field-hints.php) in the language of the user.
	const HINT_COLUMNS = ['sheet', 'column', 'label', 'note'];

	const TEMPLATE_COLUMNS = ['technicalgroup', 'settitle', 'title', 'attrkey', 'datatype', 'unitcode', 'choices', 'visibility', 'multivalue', 'filterable', 'comparable', 'conditionkind', 'conditionkey'];

	// Translated website texts (Items_Service_ItemText, the texts for every website of a language) as columns
	// `<field>:<language>` directly after their field, one per website language even when empty. The AI profile carries
	// the shop texts without the meta texts; other profiles carry none.
	const TRANSLATED = ['full' => Items_Service_ItemText::FIELDS, 'text' => Items_Service_ItemText::FIELDS, 'ai' => ['shoptitle', 'shopdescriptionshort', 'shopdescription']];

	// $itemColumns are the columns of the item table in their stored order.
	public static function columns(string $sheet, array $itemColumns): array
	{
		return array_values(array_unique(match($sheet) {
			'items' => array_merge(['id'], array_diff($itemColumns, Items_Model_DbTable_Item::IMPORT_EXCLUDED), array_diff(Items_Model_DbTable_Item::IMPORT_ALIASES, ['id']), [Items_Service_AliasImport::COLUMN], self::MEDIA),
			'attributes' => self::named(array_merge(['sku', 'set'], Items_Model_DbTable_Itematr::IMPORT_FIELDS, ['setvisibility', 'dewawidiscount'])),
			'options' => self::named(array_merge(['parentsku', 'sku', 'set'], Items_Model_DbTable_Itemopt::IMPORT_FIELDS, Items_Service_OptionRules::FIELDS, ['dewawidiscount'])),
			'relations' => Items_Service_RelationImport::FIELDS,
			'documents' => Application_Service_DocumentList::FIELDS,
			'suppliers' => Items_Service_SupplierImport::FIELDS,
			'terms' => Items_Service_TermImport::FIELDS,
			default => throw new InvalidArgumentException('Unknown product data sheet'),
		}));
	}

	// Attribute or option columns with each name (Items_Model_DbTable_Itematr::IMPORT_NAMES) before its ID column.
	private static function named(array $columns): array
	{
		foreach(Items_Model_DbTable_Itematr::IMPORT_NAMES as $alias => [$field]) array_splice($columns, array_search($field, $columns, true), 0, [$alias]);
		return $columns;
	}

	// The columns of a profile in the order of $columns (the columns() of the sheet); a sheet outside the profile is refused.
	public static function profile(string $profile, string $sheet, array $columns): array
	{
		if(!in_array($sheet, self::sheets($profile), true)) throw new InvalidArgumentException('Sheet outside the product data profile');
		// The full profile exports stored values: IDs instead of names, the whole lists of attributes and options.
		$full = array_diff($columns, self::IMPORT_ONLY, array_keys(match($sheet) { 'items' => self::ALIASES, 'attributes', 'options' => Items_Model_DbTable_Itematr::IMPORT_NAMES, default => [] }));
		$result = array_values(match($profile) {
			'full' => $full,
			'ai' => array_intersect(array_diff($columns, self::IMPORT_ONLY), self::AI[$sheet]),
			'general' => array_intersect($columns, self::GENERAL[$sheet]),
			'technical' => array_intersect($columns, self::TECHNICAL[$sheet]),
			'prices' => array_intersect($columns, self::PRICES[$sheet]),
			'text' => array_intersect($columns, self::TEXT),
			'status' => array_intersect($columns, self::STATUS),
		});
		if($sheet === 'items' && in_array($profile, ['full', 'prices'], true)) return array_merge($result, self::LIST_PRICES);
		if($sheet !== 'attributes') return $result;
		// Origin and check of attribute values (PE-7a) leave only with the full profile, for reading; the AI profile names a
		// released reference condition also by the text the website shows (PIM-132 E-5). The import ignores both.
		if($profile === 'full') return array_merge($result, array_diff(Items_Model_DbTable_Itematr::EXPORT_ONLY, [self::CONDITION_TEXT]));
		if($profile === 'ai') array_splice($result, array_search('condition', $result, true) + 1, 0, [self::CONDITION_TEXT]);
		return $result;
	}

	// The stored attribute values the AI profile leaves out besides the ones that are not public (PIM-132 VM-114, E-5), by
	// id: a value at a reference condition that is not released, as on the website (Items_Service_AttributeVisibility::
	// conditionShown()); other values of its key, also one without a point, follow their own rule. $values are rows of
	// itematr with id, conditionid and the release (Items_Service_AttributeVisibility::CONDITION_FIELD, missing = not
	// released); the import of an AI file keeps these values.
	public static function aiOmitted(array $values): array
	{
		$omitted = [];
		foreach($values as $value) if(!Items_Service_AttributeVisibility::conditionShown('ai', $value)) $omitted[(int)$value['id']] = true;
		return $omitted;
	}

	// $columns of the items sheet with the translation columns of the given language codes after their field.
	public static function translations(string $profile, array $columns, array $languages): array
	{
		$result = [];
		foreach($columns as $column) {
			$result[] = $column;
			if(in_array($column, self::TRANSLATED[$profile] ?? [], true)) foreach($languages as $language) $result[] = $column.':'.$language;
		}
		return $result;
	}

	// The field and language of a translation column, null for any other column.
	public static function translation(string $column): ?array
	{
		if(!preg_match('/^([a-z]+):([a-z]{2,3}(?:_[A-Z]{2})?)$/D', $column, $match) || !in_array($match[1], Items_Service_ItemText::FIELDS, true)) return null;
		return ['field' => $match[1], 'language' => $match[2]];
	}

	public static function sheets(string $profile): array
	{
		return match($profile) {
			// Documents of the library, the suppliers and their terms are internal: only the full profile names them (never the AI
			// profile); suppliers and terms only with the rights to view purchase prices and contacts (Items_Service_ProductExport::plan()).
			'full' => array_keys(self::SHEETS),
			'ai', 'general' => ['items', 'attributes', 'options', 'relations'],
			'prices' => ['items', 'attributes', 'options'],
			'technical' => ['items', 'attributes'],
			'text', 'status' => ['items'],
			default => throw new InvalidArgumentException('Unknown product data profile'),
		};
	}
}
