<?php

class Shops_Form_DynamicForm extends DEEC_Form
{
	protected array $stepOrder = [];

	public function __construct(array $config, $step = null, string $csrfToken = '', string $inquiryToken = '')
	{
		$config = Shops_Model_FormConfig::normalize($config);
		$this->stepOrder = array_map('strval', array_keys($config));
		$this->setMethod('post');
 	 	$this->currentStep = $step;

		$this->addCsrfToken();
		$this->setValue('csrf_token', $csrfToken);
		$this->addElement([
			'name' => 'inquiry_token',
			'type' => 'hidden',
			'value' => $inquiryToken,
			'wrap' => false,
		]);

		foreach (($config[$step] ?? []) as $field) {
			if (!is_array($field)) continue;
			if (empty($field['name']) || empty($field['type'])) continue;

			$type = strtolower((string)$field['type']);
			$maximum = $type === 'textarea' ? 10000 : ($type === 'email' ? 254 : 1000);
			if (in_array($type, ['text', 'email', 'textarea', 'search', 'tel', 'url'], true)) {
				$field['attribs'] = is_array($field['attribs'] ?? null) ? $field['attribs'] : [];
				$configuredMaximum = (int)($field['attribs']['maxlength'] ?? 0);
				$field['attribs']['maxlength'] = $configuredMaximum > 0 ? min($maximum, $configuredMaximum) : $maximum;
			}

			$this->addElement($field);
		}

		if((string)array_key_first($config) !== (string)$step) $this->addElement([
			'name' => 'back', 'type' => 'button', 'label' => 'TOOLBAR_BACK',
			'attribs' => ['class' => 'btn btn-outline-secondary', 'data-inquiry-back' => '1'],
		]);

		$this->addElement([
			'name' => 'next',
			'type' => 'submit',
			'label' => (string)array_key_last($config) === (string)$step ? 'SHOPS_SEND_INQUIRY' : 'SHOPS_FORM_NEXT',
			'attribs' => ['class' => 'btn btn-primary'],
		]);
	}

	public function getStepOrder(): array
	{
		return $this->stepOrder;
	}

	// A checkbox label may name one link, e.g. "Ich habe die <a href="/datenschutz">Datenschutzerklärung</a> gelesen.":
	// returns its text before, link text, address (site path or https) and text after; null for any other markup.
	public static function labelLink(string $label): ?array
	{
		if(!preg_match('~^([^<>]*)<a\s+href=(["\'])([^"\'<>\s]+)\2(?:\s+(?:target|rel|title)=(["\'])[^"\'<>]*\4)*\s*>([^<>]+)</a>([^<>]*)$~iD', $label, $match)) return null;
		$url = html_entity_decode($match[3], ENT_QUOTES | ENT_HTML5, 'UTF-8');
		if(!preg_match('~^/(?!/)[^\s\\\\]*$~D', $url) && !(str_starts_with(strtolower($url), 'https://') && filter_var($url, FILTER_VALIDATE_URL))) return null;
		$text = static fn(string $value): string => html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
		return ['before' => $text($match[1]), 'text' => $text($match[5]), 'url' => $url, 'after' => $text($match[6])];
	}

	// The link of a checkbox label is rebuilt from escaped parts; every other label stays escaped text.
	protected function renderElementHtml(array $el)
	{
		$html = parent::renderElementHtml($el);
		$label = is_string($el['label'] ?? null) ? $this->translate($el['label']) : '';
		if(($el['type'] ?? '') !== 'checkbox' || !($link = self::labelLink($label))) return $html;
		$unit = !empty($el['unit']) ? ' ('.$el['unit'].')' : '';
		$escape = static fn(string $value): string => htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
		$linked = $escape($link['before']).'<a href="'.$escape($link['url']).'" target="_blank" rel="noopener">'.$escape($link['text']).'</a>'.$escape($link['after'].$unit);
		return str_replace('<span class="dw-checkbox__label">'.htmlspecialchars($label.$unit).'</span>', '<span class="dw-checkbox__label">'.$linked.'</span>', $html);
	}

	public function isValid(array $data)
	{
		$active = $this->getActiveValues($data);
		$scalarData = $active;
		$elements = $this->elements;
		$activeElements = [];
		foreach($this->elements as $name => $element) {
			if($this->isFieldActive($name, $data)) $activeElements[$name] = $element;
		}
		$this->elements = $activeElements;
		$invalidFields = [];
		foreach ($this->getElements() as $name => $element) {
			if (array_key_exists($name, $scalarData) && !is_scalar($scalarData[$name]) && $scalarData[$name] !== null) {
				unset($scalarData[$name]);
				$invalidFields[] = $name;
			}
			if($element['type'] === 'number' && is_string($scalarData[$name] ?? null) && strpos($scalarData[$name], ',') !== false
				&& Shops_Service_InquirySelection::decimal($scalarData[$name]) !== null) $scalarData[$name] = str_replace(',', '.', trim($scalarData[$name]));
		}

		$valid = parent::isValid($scalarData);
		$validated = $this->elements;
		$this->elements = $elements;
		foreach($validated as $name => $element) $this->elements[$name] = $element;
		foreach($this->elements as $name => $element) {
			if(!$this->isFieldActive($name, $data)) $this->elements[$name]['value'] = null;
		}
		foreach ($invalidFields as $name) {
			$this->errors[$name][] = 'invalid';
			$valid = false;
		}

		foreach ($this->getElements() as $name => $element) {
			if(!$this->isFieldActive($name, $data)) continue;
			if(in_array($element['type'], ['select', 'radio'], true) && isset($active[$name]) && is_scalar($active[$name]) && $active[$name] !== '' && !array_key_exists((string)$active[$name], $element['options'])) {
				$this->errors[$name][] = 'invalid';
				$valid = false;
			}
			if (!array_key_exists($name, $active)) continue;
			if (!is_scalar($active[$name]) && $active[$name] !== null) continue;
			$value = $scalarData[$name] ?? null;
			if($element['type'] === 'number' && $value !== null && $value !== '' && is_numeric($value)) {
				if(!is_finite((float)$value) || (isset($element['attribs']['data-min-exclusive']) && (float)$value <= (float)$element['attribs']['data-min-exclusive'])) {
					$this->errors[$name][] = 'min';
					$valid = false;
				}
			}
			$maximum = (int)($element['attribs']['maxlength'] ?? 0);
			if ($maximum <= 0) continue;
			$length = function_exists('mb_strlen') ? mb_strlen((string)$active[$name], 'UTF-8') : strlen((string)$active[$name]);
			if ($length > $maximum) {
				$this->errors[$name][] = 'maxlength';
				$valid = false;
			}
		}

		return $valid;
	}

	public function isFieldActive(string $name, array $data): bool
	{
		$element = $this->elements[$name];
		$parent = $element['attribs']['data-depends-on'] ?? null;
		if($parent === null) return true;
		if(!$this->isFieldActive($parent, $data)) return false;
		$trigger = $data[$parent] ?? $this->elements[$parent]['default'] ?? '';
		$values = isset($element['attribs']['data-depends-values']) ? json_decode($element['attribs']['data-depends-values'], true) : [$element['attribs']['data-depends-value']];
		return is_scalar($trigger) && in_array((string)$trigger, $values, true);
	}

	public function getActiveValues(array $data): array
	{
		$values = [];
		foreach($this->elements as $name => $element) {
			if(!$this->isFieldActive($name, $data)) continue;
			if(array_key_exists($name, $data)) $values[$name] = $data[$name];
			elseif($element['default'] !== null) $values[$name] = $element['default'];
		}
		return $values;
	}

	public function getFilteredValues(): array
	{
		$values = parent::getFilteredValues();
		$raw = $this->getValues();
		foreach($this->elements as $name => $element) {
			if($element['type'] === 'number' && ($element['format']['type'] ?? '') === 'decimal' && ($values[$name] ?? null) === null
				&& Shops_Service_InquirySelection::decimal($raw[$name] ?? null) === 0.0) $values[$name] = 0.0;
		}
		return $this->getActiveValues($values);
	}

	public function render()
	{
		$basic = $advanced = $actions = [];
		foreach($this->elements as $name => $element) {
			if(in_array($element['type'], ['submit', 'button'], true)) $actions[$name] = $element;
			elseif($element['tab'] === 'advanced') $advanced[$name] = $element;
			else $basic[$name] = $element;
		}
		$html = '';
		foreach([false => $basic, true => $advanced] as $collapsed => $elements) foreach($this->groupBySection($elements) as $section => $fields) {
			$title = $section === '__none__' ? 'Weitere Angaben (optional)' : $section;
			if($collapsed) {
				$hasErrors = (bool)array_intersect_key($this->errors, array_column($fields, null, 'name'));
				$html .= '<details class="inquiry-details"'.($hasErrors ? ' open' : '').'><summary>'.htmlspecialchars($this->translate($title)).'</summary>';
			} elseif($section !== '__none__') $html .= '<h3>'.htmlspecialchars($this->translate($title)).'</h3>';
			$html .= '<div class="dw-form-row">';
			foreach($fields as $field) $html .= $this->renderElementHtml($field);
			$html .= '</div>'.($collapsed ? '</details>' : '');
		}
		$html .= '<div class="dw-form-row inquiry-actions">';
		foreach($actions as $element) $html .= $this->renderElementHtml($element);
		return $html.'</div>';
	}
}
