<?php

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
error_reporting(E_ALL & ~E_DEPRECATED);
set_include_path(dirname(__DIR__, 2).'/library'.PATH_SEPARATOR.get_include_path());
require_once 'Zend/Loader/Autoloader.php';
Zend_Loader_Autoloader::getInstance()->registerNamespace('DEEC_');
$checks = 0;
function decimalCheck(bool $value, string $message): void { global $checks; $checks++; if (!$value) throw new RuntimeException($message); }
function decimalValue($value, $locale, array $options = []) { return DEEC_Filter::applyAll(['value' => $value], ['value' => $options + ['type' => 'decimal', 'precision' => 4, 'preserveZero' => true]], $locale)['value']; }
class DecimalSaveFixture extends DEEC_Model_DbTable_Entity
{
    public array $stored = [42 => ['id' => 42, 'price' => '10.0000', 'technical' => '1.234'], 43 => ['id' => 43, 'price' => '999.9999', 'issued' => 1]];
    public int $writes = 0;
    public function __construct() {}
    public function updateById(int $id, array $data): void { $this->stored[$id] = array_replace($this->stored[$id], $data); $this->writes++; }
    public function getById(int $id): ?array { return $this->stored[$id] ?? null; }
}
foreach (['de_DE', 'en_US', new Zend_Locale('de_DE'), new Zend_Locale('en_US')] as $locale) {
    $de = str_starts_with((string)$locale, 'de');
    foreach ([[$de ? '1.234,5678' : '1,234.5678', 1234.5678], [$de ? '-1.234,5678' : '-1,234.5678', -1234.5678], [$de ? '1234,5678' : '1234.5678', 1234.5678], [$de ? ',5' : '.5', .5], ['0', 0.0], [0, 0.0], [1234.5678, 1234.5678], [1.234, 1.234], ['+12', 12.0], [$de ? '1.234' : '1,234', 1234.0], [$de ? '1,234' : '1.234', 1.234], [$de ? '1.234,56785' : '1,234.56785', 1234.5679], [$de ? '1.234,5678 €' : '€1,234.5678', 1234.5678]] as [$input, $expected]) {
        decimalCheck(DEEC_Filter::isValidDecimal($input, $locale), (string)$locale.': valid decimal rejected');
        decimalCheck(decimalValue($input, $locale) === $expected, (string)$locale.': incorrect decimal');
    }
    foreach ([' ', "\u{00a0}", "\u{202f}"] as $space) {
        $input = $space.'-1'.$space.'234'.$space.'567'.($de ? ',89' : '.89').$space;
        decimalCheck(decimalValue($input, $locale) === -1234567.89, 'Space grouping or trim changed');
    }
    foreach (['12abc', '12/34', '1-2', '--12', '1e3', '12%', '12€34', '€12€', '(12)', '1 23', "12\0", "12\xff", ['12'], true, INF, NAN, str_repeat('9', 400), $de ? '1,234.5678' : '1.234,5678', $de ? '12.34' : '12,34', $de ? '1.234 567,89' : '1,234 567.89'] as $invalid) {
        decimalCheck(!DEEC_Filter::isValidDecimal($invalid, $locale), 'Invalid input accepted');
        decimalCheck(decimalValue($invalid, $locale) === null, 'Invalid input was repaired into a number');
    }
    decimalCheck(decimalValue(null, $locale) === null && decimalValue('', $locale) === null, 'Empty/null decimal changed');
    decimalCheck(decimalValue('0', $locale, ['preserveZero' => false]) === null, 'Zero-to-null convention changed');
    Zend_Registry::set('Zend_Locale', $locale);
    $form = new DEEC_Form();
    $form->addElement(['name' => 'price', 'type' => 'text', 'format' => ['type' => 'decimal', 'precision' => 4]]);
    $form->addElement(['name' => 'technical', 'type' => 'number', 'format' => ['type' => 'decimal', 'precision' => 4]]);
    $input = ['price' => $de ? '1.234,5678' : '1,234.5678', 'technical' => '1.234'];
    decimalCheck($form->isValid($input), 'Active UI locale not applied to a normal full form');
    $values = $form->getFilteredValues();
    decimalCheck($values === ['price' => 1234.5678, 'technical' => 1.234], 'Full form confused native number and localized text');
    decimalCheck($form->isValidPartial($input) && $form->getFilteredValuesPartial($input) === $values, 'Auto-save and full form disagree');
    $stored = ['price' => '1234.5678', 'technical' => '1.234']; $snapshot = $stored;
    $display = DEEC_Display::rowToFormValues($form, $stored, $locale);
    // Native number fields use machine values; localized text is formatted for editing.
    decimalCheck($display['price'] === $input['price'], 'Stored price was not displayed in its UI locale');
    decimalCheck($display['technical'] === '1.234', 'Native number display became localized');
    decimalCheck(DEEC_Display::fromRow($form, $stored, null, $locale) === $display, 'AJAX and full-form display disagree');
    decimalCheck($form->isValid($display) && $form->getFilteredValues() === $values, 'Display/full-form round trip lost digits');
    decimalCheck($form->isValidPartial(['price' => $display['price']]) && $form->getFilteredValuesPartial(['price' => $display['price']])['price'] === 1234.5678, 'Display/edit round trip lost price digits');
    decimalCheck($stored === $snapshot, 'Display mutated stored values');
    decimalCheck(decimalValue('1.234', null) === 1.234 && decimalValue('1.234', false) === 1.234, 'Canonical values depend on UI registry');
    decimalCheck(decimalValue('1,234', null) === null && decimalValue('1.234,56', null) === null, 'Missing locale guessed a grouping convention');
    decimalCheck(decimalValue('1234.5678', $locale, ['locale' => false]) === 1234.5678, 'Explicit machine schema ignored');
    $db = new DecimalSaveFixture(); $historical = $db->stored[43]; $service = new DEEC_Service_FormSaveService();
    foreach ([false, true] as $partial) {
        $result = $service->save($form, $db, 42, $input, $partial);
        decimalCheck($result['ok'] && $result['values']['price'] === 1234.5678 && $db->stored[42]['technical'] === 1.234, 'Save service lost localized or canonical digits');
        decimalCheck(json_decode(json_encode($result, JSON_THROW_ON_ERROR), true)['values']['price'] === 1234.5678, 'JSON API result lost precision');
    }
    $before = $db->stored; $writes = $db->writes;
    $result = $service->save($form, $db, 42, ['price' => '12/34']);
    decimalCheck(!$result['ok'] && $db->stored === $before && $db->writes === $writes, 'Invalid input reached persistence');
    decimalCheck($db->stored[43] === $historical, 'Saving another row changed a historical amount');
}
echo 'PASS: '.$checks." localized/canonical decimals, malformed inputs, precision, full form, autosave and stored display checks\n";
