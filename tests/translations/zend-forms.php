<?php

// Forms built on Zend_Form get the application catalogue through DEEC_Translate_Zend: labels and options are
// translated, validator messages appear in the user's language with their values filled in, and a message a form
// sets itself (the shop checkout) stays as it is. Run: php tests/translations/zend-forms.php
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
error_reporting(E_ALL & ~E_DEPRECATED);

$root = dirname(__DIR__, 2);
set_include_path("$root/library" . PATH_SEPARATOR . get_include_path());
require_once 'Zend/Loader/Autoloader.php';
Zend_Loader_Autoloader::getInstance()->registerNamespace('DEEC_');
Zend_Session::$_unitTestEnabled = true;
require_once "$root/application/modules/items/forms/Import.php";
require_once "$root/application/modules/contacts/forms/Import.php";

$checks = 0;
$failures = [];
function check(bool $condition, string $message): void
{
	global $checks, $failures;
	$checks++;
	if (!$condition) $failures[] = $message;
}

$expected = [
	'de_DE' => ['label' => 'Feldtrennzeichen', 'required' => 'Dieses Feld ist erforderlich.', 'option' => 'Bitte wählen Sie einen der angebotenen Werte.',
		'file' => 'Bitte wählen Sie eine Datei aus.', 'type' => 'Die Datei „a.txt“ hat keinen zulässigen Dateityp (erlaubt: csv).', 'size' => 'Die Datei „a.txt“ überschreitet die zulässige Größe.',
		'count' => 'Bitte wählen Sie höchstens 1 Datei(en) aus.', 'deec' => 'Dieses Feld ist erforderlich.'],
	'en_US' => ['label' => 'Field delimiter', 'required' => 'This field is required.', 'option' => 'Please choose one of the offered values.',
		'file' => 'Please select a file.', 'type' => 'The file “a.txt” does not have a permitted file type (allowed: csv).', 'size' => 'The file “a.txt” exceeds the permitted size.',
		'count' => 'Please select no more than 1 file(s).', 'deec' => 'This field is required.'],
];
$file = tempnam(sys_get_temp_dir(), 'dewawi-zend-forms-');
file_put_contents($file, str_repeat('x', 2048));
$second = tempnam(sys_get_temp_dir(), 'dewawi-zend-forms-');
$upload = ['name' => 'a.txt', 'type' => 'text/plain', 'tmp_name' => $file, 'size' => 2048];

try {
	foreach ($expected as $locale => $texts) {
		foreach (['items' => 'Items_Form_Import', 'contacts' => 'Contacts_Form_Import'] as $module => $class) {
			$catalogue = new DEEC_Translate($locale);
			$catalogue->loadModule($module);
			$adapter = new DEEC_Translate_Zend($catalogue);
			Zend_Form::setDefaultTranslator($adapter);
			$view = new Zend_View();
			$form = new $class();
			$form->setView($view);
			check(!$form->isValid(['separator' => '', 'delimiter' => 'bogus']), "$locale $class accepted invalid input");
			$messages = $form->getMessages();
			check(($messages['separator']['isEmpty'] ?? '') === $texts['required'], "$locale $class required message: " . json_encode($messages['separator'] ?? null, JSON_UNESCAPED_UNICODE));
			if (isset($form->delimiter)) check(($messages['delimiter']['notInArray'] ?? '') === $texts['option'], "$locale $class option message: " . json_encode($messages['delimiter'] ?? null, JSON_UNESCAPED_UNICODE));
			$html = $form->render($view);
			if ($module === 'items') check(str_contains($html, $texts['label']), "$locale $class label not translated");
			check(!preg_match('/\b[A-Z][A-Z0-9]+_[A-Z0-9_]{2,}\b/', strip_tags($html) . json_encode($messages)), "$locale $class shows a raw key");
			check($catalogue->getIssues() === [], "$locale $class recorded translation issues: " . json_encode($catalogue->getIssues()));
		}

		// File validators fill in the file name and the allowed type; the upload validator reads $_FILES when created.
		$validators = [
			'file' => function () use ($upload) { $_FILES = ['file' => $upload + ['error' => UPLOAD_ERR_NO_FILE]]; return [new Zend_Validate_File_Upload(), 'file', null]; },
			'type' => fn() => [new Zend_Validate_File_Extension('csv'), $file, $upload],
			'size' => function () use ($upload) { $_FILES = ['file' => $upload + ['error' => UPLOAD_ERR_INI_SIZE]]; return [new Zend_Validate_File_Upload(), 'file', null]; },
			'count' => fn() => [new Zend_Validate_File_Count(1), [$file, $second], null],
		];
		foreach ($validators as $name => $create) {
			[$validator, $value, $info] = $create();
			$validator->setTranslator($adapter);
			check(!$validator->isValid($value, $info), "$locale $name validator accepted the file");
			check(array_values($validator->getMessages()) === [$texts[$name]], "$locale $name message: " . json_encode($validator->getMessages(), JSON_UNESCAPED_UNICODE));
		}

		// DEEC_Form keeps its own messages from the same catalogue.
		$deec = new class extends DEEC_Form { public function message(string $code): string { return $this->translateError($code); } };
		$deec->setTranslator($catalogue);
		check($deec->message('required') === $texts['deec'], "$locale DEEC_Form required message: " . $deec->message('required'));

		// A message the form sets itself wins over the catalogue, as in the shop checkout.
		$own = (new Zend_Validate_NotEmpty())->setMessage('Bitte Namen angeben.', Zend_Validate_NotEmpty::IS_EMPTY);
		$own->setTranslator($adapter);
		$own->isValid('');
		check($own->getMessages() === ['isEmpty' => 'Bitte Namen angeben.'], "$locale own validator message replaced");
	}
} finally {
	unlink($file);
	unlink($second);
}

foreach ($failures as $failure) echo "FAIL $failure\n";
echo ($failures ? 'FAIL' : 'PASS') . ": $checks Zend form label, validator message, placeholder, DEEC_Form and own-message checks\n";
exit($failures ? 1 : 0);
