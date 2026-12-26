<?php

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

// Run with: php tests/documents/lifecycle.php (in-memory database, no real writes).
error_reporting(E_ALL & ~E_DEPRECATED);
ini_set('display_errors', '1');
$root = dirname(__DIR__, 2);
set_include_path($root . '/library' . PATH_SEPARATOR . get_include_path());
spl_autoload_register(static function (string $class) use ($root): void {
    if ($path = stream_resolve_include_path(str_replace('_', '/', $class) . '.php')) {
        require_once $path;
        return;
    }
    $parts = explode('_', $class);
    if (count($parts) >= 3) {
        $module = array_shift($parts);
        $base = $module === 'Application' ? '/application/' : '/application/modules/' . strtolower($module) . '/';
        $path = $root . $base . strtolower(array_shift($parts)) . 's/' . implode('/', $parts) . '.php';
        if (is_file($path)) require_once $path;
    }
});

$checks = 0;
function check(bool $condition, string $message): void
{
    global $checks;
    if (!$condition) throw new RuntimeException($message);
    $checks++;
}

function lifecyclePosition(string $controller, int $documentId, array $changes = []): array
{
    return array_replace([
        'id' => 1, 'clientid' => 7, 'deleted' => 0, 'parentid' => $documentId,
        'possetid' => 0, 'masterid' => null, 'ordering' => 1, 'sku' => 'TEST-1', 'title' => 'Test position',
        'description' => '', 'price' => '100.0000', 'taxrate' => '19.0000', 'quantity' => '1.0000',
        'uom' => 'pcs', 'currency' => 'EUR',
    ], $changes);
}

function lifecycleWhereMatches($where, array $row): bool
{
    foreach ((array)$where as $condition) {
        $condition = preg_replace('/^AND /', '', $condition);
        if ($condition[0] === '(' && substr($condition, -1) === ')') $condition = substr($condition, 1, -1);
        if ($condition === 'quoteid IS NULL OR quoteid = 0') {
            if (($row['quoteid'] ?? null) !== null && $row['quoteid'] != 0) return false;
            continue;
        }
        if (!preg_match('/^([a-z]+) = (.*)$/', $condition, $match)) throw new RuntimeException('Unsupported fixture predicate');
        if ((string)($row[$match[1]] ?? '') !== trim($match[2], " '")) return false;
    }
    return true;
}

class LifecycleTestAdapter extends Zend_Db_Adapter_Pdo_Mysql
{
    public array $rows = [];
    public array $writes = [];
    public array $incrementLocks = [];
    public ?Closure $beforeUpdate = null;
    private ?array $transactionSnapshot = null;
    private int $lastId = 100;
    protected function _connect() {}
    protected function _quote($value) { return Zend_Db_Adapter_Abstract::_quote($value); }
    public function getConnection()
    {
        return new class($this->transactionSnapshot !== null) {
            public function __construct(private bool $active) {}
            public function inTransaction() { return $this->active; }
        };
    }
    public function beginTransaction()
    {
        if ($this->transactionSnapshot !== null) throw new RuntimeException('Nested fixture transaction');
        $this->transactionSnapshot = [$this->rows, $this->writes];
        return $this;
    }
    public function commit() { $this->transactionSnapshot = null; return $this; }
    public function rollBack()
    {
        if ($this->transactionSnapshot === null) throw new RuntimeException('No fixture transaction');
        [$this->rows, $this->writes] = $this->transactionSnapshot;
        $this->transactionSnapshot = null;
        return $this;
    }
    public function describeTable($tableName, $schemaName = null)
    {
        $metadata = [];
        $columns = array_keys($this->rows[$tableName][0] ?? lifecyclePosition('fixture', 1));
        foreach ($columns as $column) {
            $metadata[$column] = ['COLUMN_NAME' => $column, 'DATA_TYPE' => 'varchar', 'PRIMARY' => $column === 'id', 'PRIMARY_POSITION' => 1, 'IDENTITY' => $column === 'id'];
        }
        return $metadata;
    }
    public function query($sql, $bind = [])
    {
        if (!$sql instanceof Zend_Db_Table_Select || $bind) throw new RuntimeException('Unexpected database access');
        $sql->assemble();
        $from = $sql->getPart(Zend_Db_Select::FROM);
        $table = reset($from)['tableName'];
        if ($table === 'increment') $this->incrementLocks[] = $sql->getPart(Zend_Db_Select::FOR_UPDATE);
        $rows = array_values(array_filter($this->rows[$table], static fn($row) => lifecycleWhereMatches($sql->getPart(Zend_Db_Select::WHERE), $row)));
        if ($limit = $sql->getPart(Zend_Db_Select::LIMIT_COUNT)) $rows = array_slice($rows, 0, $limit);
        return new class($rows) {
            public function __construct(private array $rows) {}
            public function fetchAll($mode) { return $this->rows; }
        };
    }
    public function insert($table, array $bind)
    {
        $bind += ['id' => ++$this->lastId, 'deleted' => 0, $table . 'id' => null];
        $this->rows[$table][] = $bind;
        $this->writes[] = [$table, $bind];
        return 1;
    }
    public function update($table, array $bind, $where = '')
    {
        if ($callback = $this->beforeUpdate) {
            $this->beforeUpdate = null;
            $callback();
        }
        $affected = 0;
        foreach ($this->rows[$table] as &$row) {
            if (!lifecycleWhereMatches($where, $row)) continue;
            $row = array_replace($row, $bind);
            $affected++;
        }
        if ($affected) $this->writes[] = [$table, $bind];
        return $affected;
    }
    public function lastInsertId($tableName = null, $primaryKey = null) { return $this->lastId; }
}

class LifecycleTestController extends DEEC_Controller_DocumentAction
{
    public function __construct(Zend_Controller_Request_Abstract $request, Zend_Controller_Response_Abstract $response, array $invokeArgs = []) { $this->_date = date('Y-m-d H:i:s'); }
    public function generateData(array $row, string $source, string $target): ?array
    {
        $config = $this->getDocumentGenerateConfig($source, $target);
        return $config ? $this->prepareGeneratedDocumentData($row, $source, $target, $config) : null;
    }
    public function generateConfig(string $source, string $target): ?array { return $this->getDocumentGenerateConfig($source, $target); }
}

$adapter = new LifecycleTestAdapter(['host' => 'unused', 'username' => 'unused', 'password' => 'unused', 'dbname' => 'unused']);
Zend_Db_Table::setDefaultAdapter($adapter);
Zend_Registry::set('Client', ['id' => 7]);
Zend_Registry::set('User', ['id' => 42]);
$modules = ['Sales' => ['quote', 'salesorder', 'invoice', 'deliveryorder', 'creditnote', 'reminder'], 'Purchases' => ['quoterequest', 'purchaseorder']];
$fields = [
    'id' => 1, 'clientid' => 7, 'contactid' => 12, 'deleted' => 0, 'title' => 'Document fixture',
    'subject' => 'Keep subject', 'notes' => 'Keep internal notes', 'total' => '119.0000',
    'header' => 'Keep introduction', 'footer' => 'Keep terms', 'currency' => 'EUR', 'language' => 'de_DE',
    'state' => 106, 'completed' => 1, 'completeddate' => '2026-09-09 12:00:00', 'completedby' => 17,
    'cancelled' => 1, 'cancelleddate' => '2026-09-10 12:00:00', 'cancelledby' => 18,
    'filename' => 'old-original.pdf', 'pinned' => 1, 'locked' => 17, 'lockedtime' => '2026-09-10 12:00:00',
    'created' => '2026-09-01 12:00:00', 'createdby' => 17, 'modified' => '2026-09-10 12:00:00', 'modifiedby' => 18,
];
// These document fixtures have no revision relationships.
$adapter->rows['documentrevision'] = [];
$adapter->rows['shopinquirydata'] = $adapter->rows['itemoptset'] = $adapter->rows['itemopt'] = []; // no inquiry equipment or item options here
$adapter->rows['increment'] = [['id' => 1, 'clientid' => 7]];
$adapter->rows['filename'] = [['id' => 1, 'clientid' => 7, 'language' => 'de_DE']];
$adapter->rows['contact'] = [
    ['id' => 12, 'contactid' => 12, 'clientid' => 7, 'deleted' => 0],
    ['id' => 99, 'contactid' => 99, 'clientid' => 8, 'deleted' => 0],
];

// Copy real document rows, then finalize the resulting drafts using the real services.
foreach ($modules as $module => $controllers) {
    foreach ($controllers as $controller) {
        $source = $fields + [$controller . 'id' => 999, $controller . 'date' => '2026-09-09'];
        $adapter->rows[$controller] = [$source];
        $adapter->rows['increment'][0][$controller . 'id'] = 1000;
        $adapter->rows['filename'][0][$controller] = $controller . '_%NUMBER%.pdf';
        $class = $module . '_Model_DbTable_' . ucfirst($controller);
        $table = new $class();
        $copyId = $table->copyById(1);
        $copy = $table->getById($copyId);
        $adapter->rows[$controller . 'pos'] = [lifecyclePosition($controller, $copyId, ['quantity' => 0, 'price' => 0])];
        check(empty($copy[$controller . 'id']) && empty($copy[$controller . 'date']), 'Copy retained its own document identity');
        check($copy['state'] === 100 && $copy['completed'] === 0 && $copy['completeddate'] === null && $copy['completedby'] === 0, 'Copy retained completion metadata');
        check($copy['cancelled'] === 0 && $copy['cancelleddate'] === null && $copy['cancelledby'] === 0, 'Copy retained cancellation metadata');
        check($copy['filename'] === null, 'Copy retained original PDF association');
        foreach (['subject', 'notes', 'header', 'footer', 'total', 'contactid'] as $field) {
            check($copy[$field] === $source[$field], 'Copy lost business data: ' . $field);
        }
        check($table->getById(1) === $source, 'Copy changed source');

        $serviceClass = $module . '_Service_DocumentFinalizeService';
        $service = new $serviceClass();
        $adapter->beginTransaction();
        $finalized = $service->finalize($copy, $controller);
        $adapter->commit();
        check(end($adapter->incrementLocks) === true, 'Finalization read an unlocked counter');
        check($adapter->rows['increment'][0][$controller . 'id'] === 1001, 'Finalization changed the existing number sequence');
        check($finalized[$controller . 'id'] === 1000 && $finalized['completed'] === 1, 'Finalization did not issue copied draft');
        check($finalized['completeddate'] >= $copy['created'] && $finalized['completedby'] === 42, 'Finalization retained an old timestamp or actor');
        check($finalized['filename'] === $controller . '_1000.pdf', 'Finalization reused source PDF filename');
        $writes = count($adapter->writes);
        check($service->finalize($finalized, $controller) === $finalized && count($adapter->writes) === $writes, 'Repeated finalization changed metadata');
        check($service->finalize($source, $controller) === $source && count($adapter->writes) === $writes, 'Finalization changed issued source');

        foreach (['clientid' => 8, 'deleted' => 1] as $field => $value) {
            $adapter->rows[$controller][0] = array_replace($source, [$field => $value]);
            try {
                $table->copyById(1);
                throw new LogicException('Inaccessible document was copied');
            } catch (RuntimeException $expected) {
                check($expected->getMessage() === 'Record not found', 'Unexpected copy access error');
            }
            check(count($adapter->writes) === $writes, 'Denied copy changed data');
        }
        $adapter->rows[$controller][0] = $source;
    }
}

// All three services require a transaction for drafts and preserve existing identities.
foreach (['Sales' => 'invoice', 'Purchases' => 'purchaseorder', 'Processes' => 'process'] as $module => $name) {
    $draft = array_replace($fields, [$name . 'id' => null, $name . 'date' => null, 'state' => 100, 'completed' => 0, 'filename' => null]);
    $adapter->rows[$name] = [$draft];
    $adapter->rows[$name . 'pos'] = [lifecyclePosition($name, 1)];
    $adapter->rows['increment'][0][$name . 'id'] = 4321;
    $adapter->rows['filename'][0][$name] = $name . '_%NUMBER%.pdf';
    $class = $module . '_Service_DocumentFinalizeService';
    $service = new $class();
    $before = $adapter->rows;
    try {
        $service->finalize($draft, $name);
        throw new LogicException('Finalization accepted an ineffective counter lock');
    } catch (RuntimeException $expected) {
        check($expected->getMessage() === 'Increment lock requires an active transaction', 'Unexpected transaction error');
    }
    check($adapter->rows === $before, 'Finalization without a transaction changed data');
    $adapter->beginTransaction();
    $finalized = $service->finalize($draft, $name);
    check(end($adapter->incrementLocks) === true && $finalized[$name . 'id'] === 4321, 'Service did not lock and reuse the existing counter');
    $adapter->rollBack();
    check($adapter->rows === $before, 'Rollback retained a partial finalization or advanced counter');
}

// Finalization validation blocks only errors and runs before number allocation or status changes.
Zend_Registry::set('User', ['id' => 42]);
$service = new Sales_Service_DocumentFinalizeService();
$draft = array_replace($fields, [
    'invoiceid' => null, 'invoicedate' => null, 'state' => 100, 'completed' => 0,
    'completeddate' => null, 'completedby' => 0, 'cancelled' => 0, 'filename' => null,
]);
$adapter->rows['invoice'] = [$draft];
$adapter->rows['invoicepos'] = [lifecyclePosition('invoice', 1)];
$adapter->rows['increment'][0]['invoiceid'] = 7000;
$adapter->rows['filename'][0]['invoice'] = 'invoice_%NUMBER%.pdf';

foreach ([
    'missing customer' => [array_replace($draft, ['contactid' => null]), $adapter->rows['invoicepos']],
    'cross-tenant customer' => [array_replace($draft, ['contactid' => 99]), $adapter->rows['invoicepos']],
    'missing currency' => [array_replace($draft, ['currency' => '']), $adapter->rows['invoicepos']],
    'missing language' => [array_replace($draft, ['language' => '']), $adapter->rows['invoicepos']],
    'missing position' => [$draft, []],
    'invalid quantity' => [$draft, [lifecyclePosition('invoice', 1, ['quantity' => 'invalid'])]],
    'invalid price' => [$draft, [lifecyclePosition('invoice', 1, ['price' => 'invalid'])]],
] as $case => [$invalidDraft, $positions]) {
    $adapter->rows['invoice'] = [$invalidDraft];
    $adapter->rows['invoicepos'] = $positions;
    $before = $adapter->rows;
    $writes = count($adapter->writes);
    $adapter->beginTransaction();
    try {
        $service->finalize($invalidDraft, 'invoice');
        throw new LogicException('Finalization accepted ' . $case);
    } catch (DEEC_Document_ValidationException $expected) {
        check($expected->getValidation()['canFinalize'] === false, 'Validation exception did not contain blocking errors');
    }
    $adapter->rollBack();
    check($adapter->rows === $before, 'Failed finalization changed document data or number sequence: ' . $case);
    check(count($adapter->writes) === $writes, 'Failed finalization wrote data: ' . $case);
}

// Zero values and free positions are valid; their optional notes remain non-blocking and grouped.
$validator = new DEEC_Document_FinalizeValidator();
foreach ([
    'zero quantity' => ['quantity' => 0],
    'zero price' => ['price' => 0],
    'zero quantity and price' => ['quantity' => 0, 'price' => 0],
    'negative quantity' => ['quantity' => -1],
    'free position' => ['itemid' => 0, 'sku' => '', 'title' => 'Individual project position', 'uom' => ''],
    'text position' => ['itemid' => 0, 'sku' => '', 'title' => 'Section heading', 'price' => null, 'taxrate' => null, 'quantity' => null, 'uom' => ''],
] as $case => $changes) {
    $adapter->rows['invoice'] = [$draft];
    $adapter->rows['invoicepos'] = [lifecyclePosition('invoice', 1, $changes)];
    $validation = $validator->validate($draft, 'sales', 'invoice');
    check($validation['canFinalize'], 'Valid position was blocked: ' . $case);
}
$adapter->rows['invoicepos'] = [
    lifecyclePosition('invoice', 1, ['quantity' => 0, 'price' => 0]),
    lifecyclePosition('invoice', 1, ['id' => 2, 'quantity' => 0, 'price' => 0]),
];
$validation = $validator->validate($draft, 'sales', 'invoice');
$messages = array_column($validation['warnings'], 'message');
check(count(array_keys($messages, 'DOCUMENT_VALIDATION_ZERO_QUANTITY', true)) === 1, 'Zero quantity warnings were not grouped');
check(count(array_keys($messages, 'DOCUMENT_VALIDATION_ZERO_PRICE', true)) === 1, 'Zero price warnings were not grouped');
$adapter->rows['invoicepos'] = [lifecyclePosition('invoice', 1, ['sku' => '', 'title' => '', 'description' => ''])];
check(!$validator->validate($draft, 'sales', 'invoice')['canFinalize'], 'Empty position counted as business content');

// Items without a maintained price are named per position; only sizing quotes are blocked.
$adapter->rows['item'] = [
    ['id' => 31, 'clientid' => 7, 'deleted' => 0, 'sku' => 'TEST-1', 'price' => null, 'specialprice' => null, 'cost' => null],
    ['id' => 32, 'clientid' => 7, 'deleted' => 0, 'sku' => 'TEST-1', 'price' => '250.0000', 'specialprice' => null, 'cost' => '150.0000'],
    ['id' => 33, 'clientid' => 8, 'deleted' => 0, 'sku' => 'TEST-1', 'price' => null, 'specialprice' => null, 'cost' => null],
    ['id' => 34, 'clientid' => 7, 'deleted' => 0, 'sku' => 'TEST-1', 'price' => '0.0000', 'specialprice' => '90.0000', 'cost' => '0.0000'],
];
$adapter->rows['itemopt'] = [
    ['id' => 1, 'parentid' => 31, 'itemid' => 31, 'clientid' => 7, 'deleted' => 0, 'sku' => 'OPT-1', 'price' => '-1.0000'],
    ['id' => 2, 'parentid' => 31, 'itemid' => 31, 'clientid' => 7, 'deleted' => 0, 'sku' => 'OPT-2', 'price' => '0.0000'],
    ['id' => 3, 'parentid' => 31, 'itemid' => 31, 'clientid' => 8, 'deleted' => 0, 'sku' => 'OPT-3', 'price' => '-1.0000'],
];
$adapter->rows['shopinquirydata'] = [['id' => 5, 'clientid' => 8, 'quoteid' => 1, 'deleted' => 0, 'data' => '{}']];
$quoteDraft = array_replace($draft, ['quoteid' => null]);
$priceIssues = static function (array $validation): array {
    $issues = [];
    foreach (['errors', 'warnings'] as $kind) foreach ($validation[$kind] as $issue) if (in_array($issue['message'], ['DOCUMENT_VALIDATION_POSITION_PRICE_MISSING', 'DOCUMENT_VALIDATION_POSITION_PRICE_REQUIRED', 'DOCUMENT_VALIDATION_ZERO_PRICE'], true)) $issues[] = $kind . ':' . $issue['message'] . ':' . implode(',', $issue['args']);
    return $issues;
};
$adapter->rows['quotepos'] = [
    lifecyclePosition('quote', 1, ['itemid' => 31, 'price' => 0]),
    lifecyclePosition('quote', 1, ['id' => 2, 'itemid' => 32, 'price' => 0]),
    lifecyclePosition('quote', 1, ['id' => 3, 'itemid' => 33, 'price' => 0]),
    lifecyclePosition('quote', 1, ['id' => 4, 'itemid' => 34, 'price' => 0]),
    lifecyclePosition('quote', 1, ['id' => 5, 'itemid' => 31, 'price' => 120]),
    lifecyclePosition('quote', 1, ['id' => 6, 'itemid' => 31, 'masterid' => 1, 'sku' => 'OPT-1', 'price' => 0]),
    lifecyclePosition('quote', 1, ['id' => 7, 'itemid' => 31, 'masterid' => 1, 'sku' => 'OPT-2', 'price' => 0]),
    lifecyclePosition('quote', 1, ['id' => 8, 'itemid' => 31, 'masterid' => 1, 'sku' => 'OPT-3', 'price' => 0]),
];
$configurationIssues = static fn(array $validation): array => array_map(static fn(array $issue): string => $issue['args'][0], array_values(array_filter($validation['errors'], static fn(array $issue): bool => $issue['message'] === 'DOCUMENT_VALIDATION_POSITION_CONFIGURATION')));
$optionPositions = array_splice($adapter->rows['quotepos'], 5);
$validation = $validator->validate($quoteDraft, 'sales', 'quote');
check($validation['canFinalize'], 'Regular quote with an unpriced item was blocked');
check($priceIssues($validation) === ['warnings:DOCUMENT_VALIDATION_POSITION_PRICE_MISSING:1', 'warnings:DOCUMENT_VALIDATION_POSITION_PRICE_MISSING:4', 'warnings:DOCUMENT_VALIDATION_ZERO_PRICE:'], 'Missing item price was not distinguished from deliberate free positions');
// A chosen option without a sales price (OPT-1 on request) blocks every quote; a code of another client is no option of
// this item and, without a price, stays to be clarified instead of looking free.
$adapter->rows['quotepos'] = array_merge($adapter->rows['quotepos'], $optionPositions);
$validation = $validator->validate($quoteDraft, 'sales', 'quote');
check(!$validation['canFinalize'] && $priceIssues($validation) === ['errors:DOCUMENT_VALIDATION_POSITION_PRICE_REQUIRED:6', 'warnings:DOCUMENT_VALIDATION_POSITION_PRICE_MISSING:1', 'warnings:DOCUMENT_VALIDATION_POSITION_PRICE_MISSING:4', 'warnings:DOCUMENT_VALIDATION_ZERO_PRICE:'] && $configurationIssues($validation) === ['8'], 'Open option price or unknown option code of a regular quote: ' . json_encode([$priceIssues($validation), $configurationIssues($validation)]));
$adapter->rows['shopinquirydata'][] = ['id' => 6, 'clientid' => 7, 'quoteid' => 1, 'deleted' => 0, 'data' => '{}'];
$validation = $validator->validate($quoteDraft, 'sales', 'quote');
check(!$validation['canFinalize'] && $priceIssues($validation) === ['errors:DOCUMENT_VALIDATION_POSITION_PRICE_REQUIRED:1', 'errors:DOCUMENT_VALIDATION_POSITION_PRICE_REQUIRED:4', 'errors:DOCUMENT_VALIDATION_POSITION_PRICE_REQUIRED:6', 'warnings:DOCUMENT_VALIDATION_ZERO_PRICE:'], 'Sizing quote offered an unpriced item for free');
$adapter->rows['quotepos'][0]['price'] = '1500.0000';
$adapter->rows['quotepos'][3]['price'] = '900.0000';
check(!$validator->validate($quoteDraft, 'sales', 'quote')['canFinalize'], 'On-request option was finalized without a price');
$adapter->rows['quotepos'][5]['price'] = '150.0000';
$adapter->rows['quotepos'][7]['price'] = '80.0000';
check($validator->validate($quoteDraft, 'sales', 'quote')['canFinalize'], 'Priced sizing quote stayed blocked');
$adapter->rows['shopinquirydata'][1]['deleted'] = 1;
// A purchase document names no missing sales price. An item without a purchase price at 0 blocks the binding order; an
// item with a purchase price (also 0) deliberately at 0 and an item of another client stay free positions.
$adapter->rows['purchaseorderpos'] = [
    lifecyclePosition('purchaseorder', 1, ['itemid' => 31, 'price' => 0]),
    lifecyclePosition('purchaseorder', 1, ['id' => 2, 'ordering' => 2, 'itemid' => 32, 'price' => 0]),
    lifecyclePosition('purchaseorder', 1, ['id' => 3, 'ordering' => 3, 'itemid' => 34, 'price' => 0]),
    lifecyclePosition('purchaseorder', 1, ['id' => 4, 'ordering' => 4, 'itemid' => 33, 'price' => 0]),
];
$purchaseIssues = static fn(array $validation): array => array_map(static fn(array $issue): string => $issue['message'] . ':' . implode(',', $issue['args']), array_values(array_filter($validation['errors'], static fn(array $issue): bool => $issue['message'] === 'DOCUMENT_VALIDATION_POSITION_PURCHASE_PRICE_REQUIRED')));
$validation = $validator->validate($draft, 'purchases', 'purchaseorder');
check(!in_array('DOCUMENT_VALIDATION_POSITION_PRICE_MISSING', array_column($validation['warnings'], 'message'), true), 'Sales price note appeared on a purchase document');
check(!$validation['canFinalize'] && $purchaseIssues($validation) === ['DOCUMENT_VALIDATION_POSITION_PURCHASE_PRICE_REQUIRED:1'], 'Uncosted item at 0 not refused on a purchase order: ' . json_encode($purchaseIssues($validation)));
$adapter->rows['purchaseorderpos'][0]['price'] = '80.0000';
check($purchaseIssues($validator->validate($draft, 'purchases', 'purchaseorder')) === [], 'Priced position of an uncosted item still refused');

// Structured dates and quote validity remain optional.
foreach ([
    ['sales', 'invoice', array_replace($draft, ['deliverydate' => null])],
    ['sales', 'deliveryorder', array_replace($draft, ['deliveryorderid' => null, 'deliverydate' => null])],
    ['sales', 'quote', array_replace($draft, ['quoteid' => null, 'deliverydate' => null])],
] as [$module, $controller, $dateDraft]) {
    $adapter->rows[$controller . 'pos'] = [lifecyclePosition($controller, 1)];
    check($validator->validate($dateDraft, $module, $controller)['canFinalize'], 'Optional date blocked ' . $controller);
}
$invoiceDateValidation = $validator->validate(array_replace($draft, ['deliverydate' => null]), 'sales', 'invoice');
check(in_array('DOCUMENT_VALIDATION_INVOICE_SERVICE_DATE_MISSING', array_column($invoiceDateValidation['warnings'], 'message'), true), 'Invoice service date note missing');

// Delivery dates are recommendations for logistical documents and never block finalization.
$purchaseDraft = array_replace($fields, [
    'purchaseorderid' => null, 'purchaseorderdate' => null, 'deliverydate' => null,
    'state' => 100, 'completed' => 0, 'completeddate' => null, 'completedby' => 0,
    'cancelled' => 0, 'filename' => null,
]);
$adapter->rows['purchaseorder'] = [$purchaseDraft];
$adapter->rows['purchaseorderpos'] = [lifecyclePosition('purchaseorder', 1, ['quantity' => 0, 'price' => 0])];
$adapter->rows['increment'][0]['purchaseorderid'] = 8000;
$adapter->rows['filename'][0]['purchaseorder'] = 'purchaseorder_%NUMBER%.pdf';
$validation = (new DEEC_Document_FinalizeValidator())->validate($purchaseDraft, 'purchases', 'purchaseorder');
check($validation['status'] === 'warning' && $validation['canFinalize'], 'Delivery date warning blocked finalization');
$adapter->beginTransaction();
$finalized = (new Purchases_Service_DocumentFinalizeService())->finalize($purchaseDraft, 'purchaseorder');
$adapter->commit();
check($finalized['purchaseorderid'] === 8000 && $finalized['completed'] === 1, 'Warning-only document was not finalized');

// Existing issued documents remain idempotent even if current draft rules would reject their historical data.
$issued = array_replace($draft, ['invoiceid' => 6000, 'contactid' => null, 'completed' => 1, 'state' => 105]);
$adapter->rows['invoice'] = [$issued];
$adapter->rows['invoicepos'] = [];
$writes = count($adapter->writes);
check($service->finalize($issued, 'invoice') === $issued && count($adapter->writes) === $writes, 'Issued document was revalidated or changed');

// Cover every configured continuation, including source rows that refer to an older target.
$controller = new LifecycleTestController(new Zend_Controller_Request_Simple(), new Zend_Controller_Response_Http());
$sources = array_merge(...array_values($modules));
$targets = array_merge($sources, ['process']);
$relations = [];
foreach ($sources as $name) {
    $relations[$name . 'id'] = 999;
    $relations[$name . 'date'] = '2026-09-09';
}
foreach ($sources as $source) {
    foreach ($targets as $target) {
        $original = $fields + $relations;
        $generated = $controller->generateData($original, $source, $target);
        if ($generated === null) continue;
        check(!array_key_exists('id', $generated) && !array_key_exists('filename', $generated) && empty($generated[$target . 'id']) && empty($generated[$target . 'date']), 'Continuation retained target identity or PDF association');
        check($generated['state'] === 100 && $generated['completed'] === 0 && $generated['completeddate'] === null && $generated['completedby'] === 0, 'Continuation retained completion metadata');
        check($generated['cancelled'] === 0 && $generated['cancelleddate'] === null && $generated['cancelledby'] === 0, 'Continuation retained cancellation metadata');
        check($generated['notes'] === $fields['notes'] && $generated['total'] === $fields['total'], 'Continuation changed unrelated values');
        $config = $controller->generateConfig($source, $target);
        foreach ($relations as $field => $value) {
            if ($field === $target . 'id' || $field === $target . 'date' || in_array($field, $config['unset'] ?? [], true)) continue;
            check($generated[$field] === $value, 'Continuation lost an existing source reference');
        }
        check($original === $fields + $relations, 'Continuation mutated source');
    }
}

// Public automatic generation records no invented user and cannot reissue a saved quote.
Zend_Registry::set('SiteContext', new DEEC_Site_Context(['id' => 11, 'clientid' => 7]));
foreach ([[], ['id' => 42]] as $user) {
    Zend_Registry::set('User', $user);
    $draft = array_replace($fields, ['quoteid' => null, 'quotedate' => '2026-08-01', 'state' => 100, 'completed' => 0, 'completeddate' => null, 'completedby' => 0, 'cancelled' => 0, 'cancelleddate' => null, 'cancelledby' => 0, 'filename' => null]);
    $adapter->rows['quote'] = [$draft];
    $table = new Shops_Model_DbTable_Quote();
    $table->saveQuote(1, 1001, 'new-quote.pdf');
    $saved = $table->getQuote(1);
    check($saved['quoteid'] === 1001 && $saved['completed'] === 1 && $saved['state'] === 105, 'Shop quote was not completed');
    check($saved['completeddate'] >= $draft['created'] && $saved['completedby'] === ($user['id'] ?? 0), 'Shop quote completion metadata missing');
    check($saved['quotedate'] === $draft['quotedate'], 'Shop finalization overwrote document date');
    $writes = count($adapter->writes);
    $table->saveQuote(1, 2002, 'different.pdf');
    check($table->getQuote(1) === $saved && count($adapter->writes) === $writes, 'Shop quote was reissued');

    foreach (['clientid' => 8, 'deleted' => 1] as $field => $value) {
        $adapter->rows['quote'] = [array_replace($draft, [$field => $value])];
        try {
            $table->saveQuote(1, 1001, 'new-quote.pdf');
            throw new LogicException('Inaccessible shop quote was issued');
        } catch (RuntimeException $expected) {
            check($expected->getMessage() === 'Could not find quote 1', 'Unexpected shop quote access error');
        }
        check(count($adapter->writes) === $writes, 'Denied shop finalization changed data');
    }

    $adapter->rows['quote'] = [$draft];
    $winner = array_replace($draft, ['quoteid' => 3003, 'filename' => 'winner.pdf', 'completed' => 1, 'completeddate' => '2026-10-01 12:00:00', 'completedby' => 17]);
    $adapter->beforeUpdate = static function () use ($adapter, $winner): void { $adapter->rows['quote'] = [$winner]; };
    $table->saveQuote(1, 1001, 'new-quote.pdf');
    check($table->getQuote(1) === $winner && count($adapter->writes) === $writes, 'Concurrent shop finalization was overwritten');

    $legacy = array_replace($draft, ['quoteid' => 1001]);
    $adapter->rows['quote'] = [$legacy];
    $table->saveQuote(1, 2002, 'different.pdf');
    check($table->getQuote(1) === $legacy && count($adapter->writes) === $writes, 'Legacy completion data was silently backfilled');

    $adapter->rows['quote'] = [array_replace($draft, ['quoteid' => 0, 'quotedate' => null])];
    $table->saveQuote(1, 1001, 'new-quote.pdf');
    check($table->getQuote(1)['quotedate'] === date('Y-m-d'), 'Shop quote without document date did not receive today\'s date');
}

echo 'PASS: ' . $checks . " document lifecycle checks; copy, continuation, finalization and tenant isolation\n";
