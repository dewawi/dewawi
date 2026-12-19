<?php

/**
 * The selection of public media for the fields of a page (js/media-picker.js): an input with data-media-picker="image" or
 * "file" becomes a card to choose, change and remove its file. A page with such fields echoes this helper once; it
 * replaces the legacy MediaManager()/FileManager() calls there. Only for administrators (Application_Service_PublicMedia).
 */
class Zend_View_Helper_MediaPicker extends Zend_View_Helper_Abstract
{
	public function MediaPicker(): string
	{
		if (!Application_Service_PublicMedia::admin()) return '';
		$versioned = fn(string $file) => $this->view->baseUrl($file) . '?v=' . substr(hash_file('sha256', APPLICATION_PATH . '/..' . $file), 0, 12);
		$this->view->headLink()->appendStylesheet($versioned('/css/media-picker.css'));
		$this->view->headScript()->appendFile($versioned('/js/media-picker.js'));
		$labels = [];
		foreach (['choose' => 'MEDIA_CHOOSE', 'change' => 'MEDIA_CHANGE', 'add' => 'MEDIA_ADD', 'remove' => 'MEDIA_REMOVE', 'empty' => 'MEDIA_EMPTY_FIELD',
			'unavailable' => 'MEDIA_UNAVAILABLE_TITLE', 'unavailableHint' => 'MEDIA_UNAVAILABLE_HINT'] as $name => $key) $labels[$name] = (string)$this->view->translate($key);
		return '<div id="dw-media-picker" hidden data-labels="' . $this->view->escape(json_encode($labels, JSON_UNESCAPED_UNICODE)) . '"></div>';
	}
}
