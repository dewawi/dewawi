<?php

// Runs only within product-import-db.php and its disposable socket/schema.
if(!isset($socket) || !str_starts_with($socket, '/tmp/dewawi-attribute-import-db-')) throw new RuntimeException('Isolated import socket required');

function rejectedReport($model, string $csv): array
{
	global $adapter;
	$before = productSnapshot(); $writes = $adapter->writes;
	try { productCsv($model, $csv); throw new RuntimeException('Invalid report fixture was accepted'); }
	catch(Items_Service_ImportValidation $e) {
		checkImport($before === productSnapshot() && $adapter->writes === $writes && !$adapter->getConnection()->inTransaction(), 'Rejected report caused persistent changes or attempted writes');
		return $e->report();
	}
}
foreach(['REPORT-AMBIGUOUS-A', 'REPORT-AMBIGUOUS-B'] as $sku) {
	foreach([1, 2] as $unused) $adapter->insert('item', ['sku' => $sku, 'clientid' => 7, 'catid' => 0, 'shopid' => 0]);
}
$csv = "sku;price;shopid;shopcategory;manufacturer;currency;type;image1url;media1url;description\nPRODUCT;bad;1;Catalog > Missing;Missing maker;USD;invalid;absent.png;absent.pdf;\"First\nSecond\"\nREPORT-AMBIGUOUS-A;bad;0;Retained path;;EUR;;;;\nREPORT-AMBIGUOUS-B;10;0;Retained path;;EUR;;;;\nREPORT-VALID;10;0;Retained path;;EUR;;;;\n";
$report = rejectedReport($itemDb, $csv);
checkImport($report['total'] === 4 && $report['checked'] === 4 && $report['affected'] === 3 && $report['saved'] === 0 && $report['complete'], 'Consolidated report counts are inaccurate');
$first = array_values(array_filter($report['errors'], static fn($e) => $e['record'] === 2));
checkImport(count($first) >= 7 && array_diff(['price', 'shopcategory', 'manufacturer', 'currency', 'type', 'image1url', 'media1url'], array_column($first, 'field')) === [], 'Independent same-row errors were not collected');
$ambiguous = array_values(array_filter($report['errors'], static fn($e) => $e['reason'] === 'ambiguous_sku'));
checkImport(array_column($ambiguous, 'identifier') === ['REPORT-AMBIGUOUS-A', 'REPORT-AMBIGUOUS-B'] && array_column($ambiguous, 'record') === [3, 4] && array_column($ambiguous, 'physicalLine') === [4, 5], 'Ambiguous existing SKUs or multiline record locations were lost');
$categoryError = array_values(array_filter($first, static fn($e) => $e['field'] === 'shopcategory'))[0];
checkImport($categoryError['reason'] === 'category_missing' && $categoryError['context'] === ['segment' => 'Missing', 'shop' => '1'], 'Category report lost its failing segment/shop context');
checkImport($itemDb->getItemBySKU('REPORT-VALID') === null, 'A valid row was imported alongside invalid rows');
$report = rejectedReport($itemDb, "sku;shopcategory\nREPORT-AMBIGUOUS-A;Catalog > Devices\n;Catalog > Devices\n");
checkImport($report['checked'] === 2 && $report['errorCount'] === 2 && array_unique(array_column($report['errors'], 'field')) === ['sku'], 'Unresolved item identity produced misleading inherited category errors');
$report = rejectedReport($itemDb, "sku;price;shopcategory\n".str_repeat('S', 256).";bad;Catalog > Devices\n");
checkImport($report['errorCount'] === 2 && array_column($report['errors'], 'field') === ['sku', 'price'], 'Invalid SKU format produced misleading inferred-category errors or suppressed independent fields');
$report = rejectedReport($itemDb, "sku;price\nREPORT-DUPLICATE;1\nreport-duplicate;bad\nACCENT-REPORT;1\nÁCCENT-REPORT;1\n");
checkImport($report['affected'] === 4 && count(array_filter($report['errors'], static fn($e) => $e['reason'] === 'duplicate_sku')) === 4 && in_array('decimal', array_column($report['errors'], 'reason'), true), 'Collation-equivalent duplicates were not reported on all affected rows');
$adapter->insert('manufacturer', ['id' => 30, 'name' => 'Report ambiguous maker', 'clientid' => 7]);
$adapter->insert('manufacturer', ['id' => 31, 'name' => 'Report ambiguous maker', 'clientid' => 7]);
$report = rejectedReport($itemDb, "sku;shopid;shopcategory;manufacturer\nPRODUCT;1;Ambiguous retained path;Report ambiguous maker\nNEW;1;Missing category;Missing maker\n");
checkImport(array_diff(['category_ambiguous', 'category_missing', 'reference_ambiguous', 'reference_missing'], array_column($report['errors'], 'reason')) === [], 'Missing and ambiguous references were not distinguished');
$report = rejectedReport($itemDb, "sku;shopid;shopcategory;shopenabled;manufacturerid\nPRODUCT;0;Retained missing category;1;2\nNEW;2;Foreign path;1;2\n");
checkImport(in_array('visibility', array_column($report['errors'], 'reason'), true) && count(array_filter($report['errors'], static fn($e) => $e['field'] === 'manufacturerid')) === 2, 'Visibility consistency or cross-tenant reference checks were weakened');
checkImport(!array_filter($report['errors'], static fn($e) => $e['field'] === 'shopcategory'), 'An unavailable/zero shop produced misleading dependent category errors');
$report = rejectedReport($itemDb, "sku;shopid;shopcategory;shopenabled\nPRODUCT;-1;Retained path;0\n");
checkImport($report['errors'][0]['field'] === 'shopid' && $report['errors'][0]['reason'] === 'reference_invalid' && count($report['errors']) === 1, 'Negative shop ID bypassed reference validation or triggered dependent errors');
$report = rejectedReport($itemDb, "sku;price\nPRODUCT;1;extra\nNEW;bad\n");
checkImport($report['checked'] === 2 && $report['total'] === 2 && array_diff(['structure', 'decimal'], array_column($report['errors'], 'reason')) === [], 'A readable structural error hid later data errors');
$report = rejectedReport($itemDb, "sku;_invalid;_line;price\nPRODUCT;1;999;bad\n");
checkImport($report['affected'] === 1 && $report['errors'][0]['record'] === 2, 'Source columns overrode internal validation metadata');
$report = rejectedReport($itemDb, "sku;title\nPRODUCT;Readable\nNEW;\"unterminated\n");
checkImport(!$report['complete'] && $report['checked'] === 0 && $report['total'] === 1 && in_array('fatal_parser', array_column($report['errors'], 'reason'), true), 'Fatal CSV parsing was treated as completed row validation');
$report = rejectedReport($optionDb, "parentsku;sku;title\nREPORT-AMBIGUOUS-A;OPTION-A;Option one\nREPORT-AMBIGUOUS-B;OPTION-B;Option two\n");
checkImport($report['checked'] === 2 && $report['errorCount'] === 2 && array_column($report['errors'], 'reason') === ['ambiguous_sku', 'ambiguous_sku'] && array_unique(array_column($report['errors'], 'field')) === ['parentsku'], 'Option SKUs hid ambiguous existing parent identities');
$report = rejectedReport($optionDb, "parentsku;title;price;currency\nPRODUCT;Bad price;not-a-price;USD\nMISSING;Dependent;10;EUR\n");
checkImport($report['checked'] === 2 && $report['affected'] === 2 && in_array('decimal', array_column($report['errors'], 'reason'), true), 'Option row collection/dependencies failed');
$report = rejectedReport($attributeDb, "sku;title;value;description\nFORM_CALC;referenzleistung;bad;\nMISSING;Other;10;Text\n");
checkImport($report['checked'] === 2 && $report['affected'] === 2 && in_array('formcalc', array_column($report['errors'], 'reason'), true), 'FORM_CALC or attribute parent validation changed');

$largeErrors = "sku;price\n";
for($index = 0; $index <= Items_Service_ImportValidation::MAX_ERRORS; $index++) $largeErrors .= 'REPORT-LIMIT-'.$index.";bad\n";
$report = rejectedReport($itemDb, $largeErrors);
checkImport(!$report['complete'] && $report['checked'] < $report['total'] && $report['errorCount'] <= Items_Service_ImportValidation::MAX_ERRORS + 1 && end($report['errors'])['reason'] === 'fatal_limit', 'Large error reports were unbounded or claimed complete validation');

$report = rejectedReport($itemDb, "sku;price;dewawidiscount\nPRODUCT;bad;bad\n");
checkImport(array_diff(['price', 'dewawidiscount'], array_column($report['errors'], 'field')) === [], 'Invalid price suppressed an independent discount format error');
$report = rejectedReport($attributeDb, "sku;title;price;quantity;currency;manufacturerid;priceruleaction;dewawidiscount\nPRODUCT;Independent fields;bad;bad;USD;2;invalid;101\n");
checkImport(array_diff(['price', 'quantity', 'currency', 'manufacturerid', 'priceruleaction', 'dewawidiscount'], array_column($report['errors'], 'field')) === [], 'Independent attribute field errors were lost');
$report = rejectedReport($optionDb, "parentsku;title;price;currency;manufacturerid;dewawidiscount\nPRODUCT;;bad;USD;2;101\n");
checkImport(array_diff(['title', 'price', 'currency', 'manufacturerid', 'dewawidiscount'], array_column($report['errors'], 'field')) === [], 'Independent option field errors were lost');

// Report retention is bounded and does not outlive replacement, cancellation or expiry.
$lifecycle = new Items_Service_ImportValidation([['_line' => 2, 'sku' => 'REPORT-LIFECYCLE']]);
$lifecycle->add(['_line' => 2, 'sku' => 'REPORT-LIFECYCLE', 'price' => 'bad'], 'price', 'decimal');
$reports = new Items_Service_ImportReport($controller);
$reports->show($lifecycle);
$reportSession = new Zend_Session_Namespace('ItemImportReport');
$firstToken = $reportSession->report['token'];
$reports->show($lifecycle);
checkImport($firstToken !== $reportSession->report['token'] && $reportSession->report['context'] === [7, 11, 'item'], 'New report did not replace its session/context binding');
$expiredReport = $reportSession->report; $expiredReport['expires'] = time() - 1; $reportSession->report = $expiredReport;
new Items_Service_ImportReport($controller);
checkImport(!isset($reportSession->report), 'Expired report was retained');
$reports->show($lifecycle); $reports->clear();
checkImport(!isset($reportSession->report), 'Report cleanup failed');

// Database and unexpected programming failures escape the data-error collector.
$badAdapter = new Zend_Db_Adapter_Pdo_Mysql(['host' => 'localhost', 'unix_socket' => dirname($socket).'/missing.sock', 'username' => 'root', 'password' => '', 'dbname' => 'dewawi_attribute_import_test']);
$badModel = new Items_Model_DbTable_Item(['db' => $badAdapter]);
try { productCsv($badModel, "sku;price\nPRODUCT;10\n"); throw new RuntimeException('Database failure was swallowed'); }
catch(Zend_Db_Exception $e) { checkImport(true, 'Database errors remain fatal'); }
$report = new Items_Service_ImportValidation();
try { $report->capture(['_line' => 2], 'price', static function() { throw new InvalidArgumentException('Unexpected programming failure'); }); throw new RuntimeException('Programming failure was swallowed'); }
catch(InvalidArgumentException $e) { checkImport(!$report->hasErrors() && $e->getMessage() === 'Unexpected programming failure', 'Programming errors became ordinary validation errors'); }
echo "PASS: consolidated validation, ambiguous/collation SKUs, independent fields, references, multiline records, parser/database failures and zero-write rejection\n";
