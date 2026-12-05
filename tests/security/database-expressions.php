<?php

if (PHP_SAPI !== 'cli') exit(2);
error_reporting(E_ALL & ~E_DEPRECATED);
$root = dirname(__DIR__, 2);
$overlay = getenv('DEWAWI_TEST_OVERLAY') ?: $root;
set_include_path($overlay.'/library'.PATH_SEPARATOR.$root.'/library'.PATH_SEPARATOR.get_include_path());
require_once 'Zend/Loader/Autoloader.php';
Zend_Loader_Autoloader::getInstance()->registerNamespace('DEEC_');
$checks = 0;
function check(bool $condition, string $message): void {
    global $checks;
    if (!$condition) throw new RuntimeException($message);
    $checks++;
}
function rejected(callable $action, string $message): void {
    try { $action(); }
    catch (Zend_Db_Select_Exception $expected) { check(true, $message); return; }
    throw new RuntimeException('Unsafe expression accepted: '.$message);
}
class ExpressionAdapter extends Zend_Db_Adapter_Pdo_Mysql {
    protected function _connect() { throw new RuntimeException('Real database access forbidden'); }
    public function describeTable($tableName, $schemaName = null) {
        return ['id' => ['SCHEMA_NAME' => null, 'TABLE_NAME' => 'fixture', 'COLUMN_NAME' => 'id', 'COLUMN_POSITION' => 1, 'DATA_TYPE' => 'int', 'DEFAULT' => null, 'NULLABLE' => false, 'PRIMARY' => true, 'PRIMARY_POSITION' => 1, 'IDENTITY' => true]];
    }
}
class ExpressionTable extends Zend_Db_Table_Abstract {
    protected $_name = 'fixture';
    public array $queries = [];
    protected function _fetch(Zend_Db_Table_Select $select) { $this->queries[] = $select->assemble(); return []; }
}
class ExpressionGrouping extends DEEC_List_Query {
    public function apply($select, array $params, array $config): void {
        $this->applyGrouping($select, $config);
        $this->applyOrdering($select, $this->normalizeParams($params), $config);
    }
}
$adapter = new ExpressionAdapter(['host' => 'unused', 'username' => 'unused', 'password' => 'unused', 'dbname' => 'unused']);
$table = new ExpressionTable(['db' => $adapter]);
$attacks = ['SLEEP(1)', 'ABS(id)', 'IF(1=1,SLEEP(1),0)', 'SLEEP/**/(1)'];
foreach ($attacks as $attack) {
    foreach (['order', 'group'] as $method) {
        rejected(fn() => $adapter->select()->from('fixture')->$method($attack), $method.': '.$attack);
        rejected(fn() => $adapter->select()->from('fixture')->$method(['id', $attack]), $method.' array: '.$attack);
    }
    foreach (['fetchAll', 'fetchRow'] as $method) rejected(fn() => $table->$method(null, $attack), $method.': '.$attack);
}
check(!$table->queries, 'Rejected expressions reached the database fetch');
foreach (['fetchAll', 'fetchRow'] as $method) {
    $table->$method(null, ['id DESC']);
    check(str_contains(end($table->queries), 'ORDER BY `fixture`.`id` DESC') || str_contains(end($table->queries), 'ORDER BY `id` DESC'), $method.' lost a valid column');
    $table->$method(null, new Zend_Db_Expr('ABS(id) DESC'));
    check(str_contains(end($table->queries), 'ORDER BY ABS(id) DESC'), $method.' lost an explicit trusted expression');
}
$sql = $adapter->select()->from('fixture')->group(new Zend_Db_Expr('YEAR(created)'))->order(new Zend_Db_Expr('MAX(id) DESC'))->assemble();
check(str_contains($sql, 'GROUP BY YEAR(created)') && str_contains($sql, 'ORDER BY MAX(id) DESC'), 'Explicit trusted SQL expressions changed');
$config = ['alias' => 'f', 'group' => 'f.id', 'orders' => ['modified' => 'f.id', 'recent' => new Zend_Db_Expr('COALESCE(f.modified,f.created)')]];
$attacks[] = 'id DESC, SLEEP(1)';
foreach ($attacks as $attack) {
    foreach ([$attack, [], new Zend_Db_Expr($attack)] as $input) {
        $select = $adapter->select()->from(['f' => 'fixture']);
        (new ExpressionGrouping())->apply($select, ['order' => $input, 'group' => $input, 'sort' => $attack], $config);
        $sql = $select->assemble();
        check(str_contains($sql, 'GROUP BY `f`.`id`') && str_contains($sql, 'ORDER BY `f`.`id` DESC') && !str_contains($sql, 'SLEEP'), 'Request input escaped the server-defined ordering/grouping map');
    }
}
$select = $adapter->select()->from(['f' => 'fixture']);
(new ExpressionGrouping())->apply($select, ['order' => 'recent', 'sort' => 'asc'], $config);
check(str_contains($select->assemble(), 'ORDER BY COALESCE(f.modified,f.created) ASC'), 'Trusted configured expression lost');
check(!Zend_Db_Select::getStringExpressionsAllowed(), 'Global unsafe expression mode enabled');
echo 'PASS: '.$checks." direct, table-fetch, grouping and ordering expression security checks\n";
