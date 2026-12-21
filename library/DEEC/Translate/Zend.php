<?php

// Lets forms built on Zend_Form (imports, downloads, positions) translate labels, descriptions and options with the
// application catalogue, validator messages included. Texts that are no key, such as country names or stored titles,
// stay as they are.
class DEEC_Translate_Zend extends Zend_Translate_Adapter
{
	private DEEC_Translate $catalogue;

	public function __construct(DEEC_Translate $catalogue)
	{
		$this->catalogue = $catalogue;
	}

	// Messages of the validators these forms use, answered with the application's validation texts.
	private const VALIDATORS = [
		'Zend_Validate_NotEmpty' => ['isEmpty' => 'VALIDATION_REQUIRED', 'notEmptyInvalid' => 'VALIDATION_INVALID'],
		'Zend_Validate_InArray' => ['notInArray' => 'VALIDATION_OPTION'],
		'Zend_Validate_Float' => ['notFloat' => 'VALIDATION_NUMBER', 'floatInvalid' => 'VALIDATION_NUMBER'],
		'Zend_Validate_Callback' => ['callbackValue' => 'VALIDATION_INVALID', 'callbackInvalid' => 'VALIDATION_INVALID'],
		'Zend_Validate_File_Count' => ['fileCountTooMany' => 'VALIDATION_FILE_COUNT_MAX', 'fileCountTooFew' => 'VALIDATION_FILE_REQUIRED'],
		'Zend_Validate_File_Size' => ['fileSizeTooBig' => 'VALIDATION_FILE_SIZE', 'fileSizeNotFound' => 'VALIDATION_FILE_UPLOAD'],
		'Zend_Validate_File_Extension' => ['fileExtensionFalse' => 'VALIDATION_FILE_TYPE', 'fileExtensionNotFound' => 'VALIDATION_FILE_UPLOAD'],
		'Zend_Validate_File_Upload' => ['fileUploadErrorNoFile' => 'VALIDATION_FILE_REQUIRED', 'fileUploadErrorIniSize' => 'VALIDATION_FILE_SIZE',
			'fileUploadErrorFormSize' => 'VALIDATION_FILE_SIZE', 'fileUploadErrorPartial' => 'VALIDATION_FILE_UPLOAD', 'fileUploadErrorNoTmpDir' => 'VALIDATION_FILE_UPLOAD',
			'fileUploadErrorCantWrite' => 'VALIDATION_FILE_UPLOAD', 'fileUploadErrorExtension' => 'VALIDATION_FILE_UPLOAD', 'fileUploadErrorAttack' => 'VALIDATION_FILE_UPLOAD',
			'fileUploadErrorFileNotFound' => 'VALIDATION_FILE_UPLOAD', 'fileUploadErrorUnknown' => 'VALIDATION_FILE_UPLOAD'],
	];

	private ?array $templates = null;

	public function translate($messageId, $locale = null)
	{
		$key = $this->key($messageId);
		return $key === null ? $messageId : $this->catalogue->t($key);
	}

	public function isTranslated($messageId, $original = false, $locale = null)
	{
		return is_string($messageId) && $this->catalogue->has($messageId);
	}

	private function key($messageId): ?string
	{
		if (!is_string($messageId)) return null;
		if ($this->catalogue->has($messageId)) return $messageId;
		// Validators pass their English default text; a text set with setMessage() is no default and stays as it is.
		$this->templates ??= $this->templates();
		return $this->templates[$messageId] ?? null;
	}

	private function templates(): array
	{
		$map = [];
		foreach (self::VALIDATORS as $class => $keys) {
			$defaults = (new ReflectionClass($class))->getDefaultProperties()['_messageTemplates'];
			foreach ($keys as $messageKey => $key) if ($this->catalogue->has($key)) $map[$defaults[$messageKey]] = $key;
		}
		return $map;
	}

	public function getLocale()
	{
		return $this->catalogue->getLocale();
	}

	protected function _loadTranslationData($data, $locale, array $options = [])
	{
		return [];
	}

	public function toString()
	{
		return 'DEEC';
	}
}
