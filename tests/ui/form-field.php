<?php

// The FormField view helper renders elements of older Zend forms in the shared field layout: a translated label tied to
// its control, a description and refused values linked for screen readers, names and IDs unchanged, values escaped, and a
// refused hidden value (an expired form token) still said as an alert. Run: php tests/ui/form-field.php
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
error_reporting(E_ALL & ~E_DEPRECATED);

$root = dirname(__DIR__, 2);
set_include_path("$root/library" . PATH_SEPARATOR . get_include_path());
require_once 'Zend/Loader/Autoloader.php';
Zend_Loader_Autoloader::getInstance()->registerNamespace('DEEC_');
Zend_Session::$_unitTestEnabled = true;
require_once "$root/application/modules/items/forms/Import.php";

$checks = 0;
$failures = [];
function check(bool $condition, string $message): void
{
	global $checks, $failures;
	$checks++;
	if (!$condition) $failures[] = $message;
}

function xpath(string $html): DOMXPath
{
	$dom = new DOMDocument();
	libxml_use_internal_errors(true);
	$dom->loadHTML('<?xml encoding="UTF-8"><body>' . $html . '</body>');
	libxml_clear_errors();
	return new DOMXPath($dom);
}

foreach (['de_DE' => ['Feldtrennzeichen', 'Ungültige Eingabe.'], 'en_US' => ['Field delimiter', 'Invalid input.']] as $locale => [$label, $refused]) {
	$catalogue = new DEEC_Translate($locale);
	$catalogue->loadModule('items');
	Zend_Registry::set('DEEC_Translate', $catalogue);
	Zend_Form::setDefaultTranslator(new DEEC_Translate_Zend($catalogue));
	$view = new Zend_View();
	$view->addHelperPath("$root/application/views/helpers", 'Zend_View_Helper');
	$form = new Items_Form_Import();
	$form->addElement('checkbox', 'existing', ['label' => 'ITEMS_IMPORT_EXISTING']);
	$form->setView($view);

	// Untouched form: labels tied to their controls, the description linked, the token a bare hidden field.
	$form->getElement('file')->setDescription('<b>8M</b>');
	$x = xpath($view->FormField($form->getElement('separator'), 'dw-field--col-4'));
	check($x->query('//div[@class="dw-field dw-field--col-4"]/label[@class="dw-label"][@for="separator"]')->item(0)?->textContent === $label, "$locale select label missing or untranslated");
	check($x->query('//select[@id="separator"][@name="separator"][contains(@class, "dw-select")]')->length === 1, "$locale select name, id or class changed");
	$x = xpath($view->FormField($form->getElement('file')));
	check($x->query('//input[@type="file"][@id="file"][@aria-describedby="file-description"]')->length === 1, "$locale file not linked to its description");
	check($x->query('//div[@id="file-description"]')->item(0)?->textContent === '<b>8M</b>' && $x->query('//b')->length === 0, "$locale description not escaped");
	$x = xpath($view->FormField($form->getElement('existing')));
	check($x->query('//label[@class="dw-checkbox"][@for="existing"]/input[@type="checkbox"][@name="existing"]')->length === 1
		&& $x->query('//input[@type="hidden"][@name="existing"][@value="0"]')->length === 1, "$locale checkbox label or its unchecked value missing");
	$x = xpath($view->FormField($form->getElement('import_csrf')));
	check($x->query('//input[@type="hidden"][@name="import_csrf"]')->length === 1 && $x->query('//div | //label')->length === 0, "$locale token is not a bare hidden field");
	$x = xpath($view->FormField($form->getElement('submit')));
	check($x->query('//input[@type="submit"][contains(@class, "dw-btn--primary")]')->length === 1, "$locale submit not a primary button");

	// Refused values: the message next to its field, and a refused token as an alert instead of a silent page.
	check(!$form->isValid(['import_csrf' => 'invalid', 'separator' => '', 'delimiter' => 'double']), "$locale refused input accepted");
	$x = xpath($view->FormField($form->getElement('separator')));
	check($x->query('//select[@aria-invalid="true"][@aria-describedby="separator-error"]')->length === 1 && $x->query('//div[@id="separator-error"][@class="dw-field__error"]')->length === 1, "$locale refused select not linked to its message");
	$x = xpath($view->FormField($form->getElement('import_csrf')));
	check($x->query('//div[@class="dw-field__error"][@role="alert"]')->item(0)?->textContent === $refused, "$locale refused token not said: " . $x->document->saveHTML());
}

foreach ($failures as $failure) echo "FAIL $failure\n";
echo ($failures ? 'FAIL' : 'PASS') . ": $checks FormField label, description, checkbox, hidden, submit and refused value checks\n";
exit($failures ? 1 : 0);
