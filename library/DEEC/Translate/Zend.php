<?php

// Lets forms built on Zend_Form (imports, downloads, positions) translate labels, descriptions and options with the
// application catalogue. Texts that are no key, such as country names or stored titles, stay as they are.
class DEEC_Translate_Zend extends Zend_Translate_Adapter
{
	private DEEC_Translate $catalogue;

	public function __construct(DEEC_Translate $catalogue)
	{
		$this->catalogue = $catalogue;
	}

	public function translate($messageId, $locale = null)
	{
		return $this->isTranslated($messageId) ? $this->catalogue->t($messageId) : $messageId;
	}

	public function isTranslated($messageId, $original = false, $locale = null)
	{
		return is_string($messageId) && $this->catalogue->has($messageId);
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
