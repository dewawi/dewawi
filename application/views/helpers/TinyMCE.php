<?php

class Zend_View_Helper_TinyMCE extends Zend_View_Helper_Abstract
{
	// $options replaces single editor options of the page, e.g. the elements an e-mail text may hold.
	public function TinyMCE($locale = null, array $options = [])
	{
		$root = dirname(__DIR__, 3);
		$base = $this->view->baseUrl() . '/library/TinyMCE';
		$version = substr(hash_file('sha256', $root . '/library/TinyMCE/tinymce.min.js'), 0, 12);
		$language = substr((string)($locale ?? Zend_Registry::get('Zend_Locale')), 0, 2) === 'de' ? 'de' : 'en';
		$config = [
			'url' => $base . '/tinymce.min.js?v=' . $version,
			'sourceUrl' => $base . '/source.html',
			'options' => [
				'base_url' => $base,
				'suffix' => '.min',
				'cache_suffix' => '?v=' . $version,
				'license_key' => 'gpl',
				'language' => $language,
				'menubar' => false,
				'height' => 450,
				'promotion' => false,
				'paste_data_images' => false,
				'automatic_uploads' => false,
				'add_form_submit_trigger' => false,
				'submit_patch' => false,
				'add_unload_trigger' => false,
				'valid_elements' => 'a[href|title|id],p[id|class|style],span[id|class|style],em,div[id|class|style],h1[id|class|style],h2[id|class|style],h3[id|class|style],h4[id|class|style],h5[id|class|style],h6[id|class|style],strong/b,br,ul,ol,li,img[class|src|alt|title|width|height]',
				'valid_styles' => ['*' => 'text-align,color,background-color,font-size,font-weight,font-style,text-decoration,line-height,margin,margin-top,margin-right,margin-bottom,margin-left,padding,padding-top,padding-right,padding-bottom,padding-left,width,max-width,height'],
				'toolbar' => 'undo redo | styles | bold italic | alignleft aligncenter alignright | bullist numlist | link | code',
				'plugins' => 'lists link code',
				'contextmenu' => '',
			],
		];
		$config['options'] = array_replace($config['options'], $options);
		if ($language === 'de') $config['options']['language_url'] = $base . '/langs/de.js?v=' . substr(hash_file('sha256', $root . '/library/TinyMCE/langs/de.js'), 0, 12);
		$this->view->headScript()->appendFile($this->view->baseUrl() . '/js/editor.js?v=' . substr(hash_file('sha256', $root . '/js/editor.js'), 0, 12));
		$this->view->headScript()->appendScript('DewawiEditor.configure(' . json_encode($config, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) . ');');
	}
}
