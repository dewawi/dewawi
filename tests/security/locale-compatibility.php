<?php

if (PHP_SAPI !== 'cli') exit(2);
error_reporting(E_ALL & ~E_DEPRECATED);
$root = dirname(__DIR__, 2);
$overlay = getenv('DEWAWI_TEST_OVERLAY') ?: $root;
set_include_path($overlay.'/library'.PATH_SEPARATOR.$root.'/library'.PATH_SEPARATOR.get_include_path());
require_once 'Zend/Loader/Autoloader.php';
Zend_Loader_Autoloader::getInstance()->registerNamespace('DEEC_');
// Avoid sharing CLDR data cached by a different installed framework version.
Zend_Locale_Data::disableCache(true);
date_default_timezone_set('Europe/Berlin');
$checks = 0;
function checkLocale(bool $condition, string $message): void {
    global $checks;
    if (!$condition) throw new RuntimeException($message);
    $checks++;
}
$locales = array_values(array_filter(scandir($root.'/languages'), static fn($name) => is_dir($root.'/languages/'.$name) && $name[0] !== '.'));
sort($locales);
checkLocale($locales === ['de_DE', 'en_US'], 'Supported application languages changed; extend the compatibility matrix');
$results = [];
foreach ($locales as $locale) {
    $de = $locale === 'de_DE';
    $form = new DEEC_Form();
    $form->setLocale($locale);
    $form->addElement(['name' => 'price', 'type' => 'text', 'format' => ['type' => 'decimal', 'precision' => 4]]);
    $form->addElement(['name' => 'day', 'type' => 'text', 'format' => ['type' => 'date', 'pattern' => 'Y-m-d', 'displayPattern' => $de ? 'd.m.Y' : 'm/d/Y']]);
    $row = ['price' => '1234.5678', 'day' => '2026-12-05'];
    $before = $row;
    $number = $de ? '1.234,5678' : '1,234.5678';
    checkLocale(DEEC_Display::fromRow($form, $row, ['price'], $locale)['price'] === $number, $locale.': AJAX price display changed');
    checkLocale(DEEC_Display::rowToFormValues($form, $row, $locale)['price'] === $number, $locale.': full-form price display changed');
    checkLocale(abs(Zend_Locale_Format::getNumber($number, ['locale' => $locale]) - 1234.5678) < 0.000001, $locale.': Zend number parsing changed');
    $input = ['price' => $number, 'day' => $de ? '05.12.2026' : '12/05/2026'];
    checkLocale($form->isValid($input), $locale.': full-form validation failed');
    $filtered = $form->getFilteredValues();
    checkLocale($filtered['price'] === 1234.5678 && $filtered['day'] === '2026-12-05', $locale.': stored full-form values changed');
    checkLocale($form->isValidPartial($input) && $form->getFilteredValuesPartial($input) === $filtered, $locale.': auto-save differs from full-form validation');
    foreach (['12abc', ['12'], '--12'] as $invalid) checkLocale(!$form->isValidPartial(['price' => $invalid]), $locale.': malformed price accepted');
    checkLocale(!$form->isValidPartial(['day' => $de ? '31.02.2026' : '02/31/2026']), $locale.': invalid calendar date accepted');
    $currency = (new Zend_Currency('EUR', $locale))->toCurrency(1234.56);
    checkLocale($currency === ($de ? "1.234,56\u{00a0}€" : '€1,234.56'), $locale.': currency amount changed');
    $date = new Zend_Date('2026-12-05 16:07:08', 'yyyy-MM-dd HH:mm:ss', $locale);
    $short = $date->toString(Zend_Date::DATE_SHORT, $locale);
    checkLocale($short === ($de ? '05.12.26' : '12/5/26'), $locale.': short date changed');
    checkLocale((new Zend_Date($short, Zend_Date::DATE_SHORT, $locale))->toString('yyyy-MM-dd') === '2026-12-05', $locale.': date round trip changed');
    $time = $date->toString(Zend_Date::TIME_SHORT, $locale);
    $modern = version_compare(Zend_Version::VERSION, '1.26.0', '>=');
    checkLocale($time === ($de ? '16:07' : ($modern ? "4:07\u{202f}PM" : '4:07 PM')), $locale.': unexpected CLDR time format');
    $parsedTime = Zend_Locale_Format::getTime($time, ['locale' => $locale, 'date_format' => $de ? 'HH:mm' : 'h:mm a']);
    checkLocale((int)$parsedTime['hour'] === 16 && (int)$parsedTime['minute'] === 7, $locale.': time round trip changed');
    $datetime = $date->toString(Zend_Date::DATETIME_SHORT, $locale);
    checkLocale($datetime === ($de ? ($modern ? '05.12.26, 16:07' : '05.12.26 16:07') : '12/5/26, '.$time), $locale.': unexpected CLDR date/time format');
    checkLocale($row === $before, $locale.': display mutated stored values');
    $results[$locale] = ['number' => $number, 'currency' => $currency, 'date' => $short, 'time' => $time, 'datetime' => $datetime];
}
echo json_encode(['zend' => Zend_Version::VERSION, 'checks' => $checks, 'formats' => $results], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE)."\n";
echo "PASS: $checks locale compatibility checks (".implode(', ', $locales).")\n";
