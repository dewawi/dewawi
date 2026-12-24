<?php

/**
 * DEEC_Form – Element configuration
 *
 * Goal:
 * - One consistent schema for all forms:
 *	a) DynamicForm (DB JSON)
 *	b) Forms built directly in PHP
 * - `attribs` contains ONLY real HTML attributes (plus data-* / aria-*)
 * - `unit` / `default` are NOT HTML attributes and must stay top-level
 *
 * ------------------------------------------------------------------
 * A) Allowed top-level keys per element
 * ------------------------------------------------------------------
 * Required:
 * - name (string)		Unique field name
 * - type (string)		e.g. text, number, email, select, textarea, checkbox, hidden, submit, button
 *
 * Optional (meta / rendering):
 * - label (string|null)		Label key/text (passed through translate())
 * - description (string)	   Help text under the field
 * - info (string)			  Additional info text
 * - unit (string|null)		 Unit shown in label (e.g. "kW") -> NOT an HTML attribute
 * - default (mixed|null)	   Default value -> NOT an HTML attribute
 * - value (mixed|null)		 Current value (usually set by setValues())
 * - required (bool)			Mapped internally to attribs['required']
 * - options (array)			For select/radio/multicheckbox
 * - source (string|null)	   Option source key for Options helper, e.g. "country"
 * - filter (bool)			  Marks element as list/filter parameter
 * - toolbar (string)		   Toolbar area: actions, search, meta, filters, category
 * - col (int|null)			 Grid width 1..12
 * - wrap (bool)				Render wrapper div or not
 * - tab (string)			   Tab key
 * - section (string|null)	  Section grouping headline
 * - order (int)				Sort order
 * - format (array|null)		Filter schema for getFilteredValues()
 * - icon (string|false)		Opt in to button presentation; existing icon key or false
 * - iconFormat (string)		png (default) or svg with an explicit semantic icon key
 * - variant (string)		Button variant: default, primary, danger, ghost
 * - size (string)			Button size: sm, md, touch (HTML field size stays in attribs)
 * - iconOnly (bool)			Hide button text without removing its translated accessible name
 *
 * Optional (multi / child rows):
 * - module (string)			Module for multi row form/entity
 * - controller (string)		Controller/entity for multi row form/entity
 * - fields (array)			   Optional field names rendered for each row
 * - rows (array)			   Existing child rows
 *
 * Optional (logic / JS):
 * - depends_on (string)		Mapped internally to attribs['data-depends-on']
 * - depends_value (string|array) Mapped to data-depends-value or data-depends-values
 *
 * Optional (HTML attributes):
 * - attribs (array)			ONLY real HTML attributes:
 *								- allowlist (see buildAttribs):
 *								id, class, placeholder, readonly, disabled,
 *								min, max, step, pattern, minlength, maxlength,
 *								autocomplete, autofocus, multiple, size,
 *								rows, cols, accept, inputmode, spellcheck, title,
 *								checked, tabindex, rel, list
 *								- always allowed: data-* and aria-*
 *
 * ------------------------------------------------------------------
 * B) Rules / conventions
 * ------------------------------------------------------------------
 * 1) `attribs` must be an array. If not array -> ignored.
 * 2) `unit` and `default` must NOT be inside `attribs`. They will be removed if found.
 * 3) `required` is provided as top-level bool and becomes HTML attribute `required`.
 * 4) min/max/step/pattern belong into `attribs` (real HTML attributes).
 * 5) depends_on/depends_value become data-* attributes.
 * 6) Unknown keys are discarded (strict mode) to keep the contract stable.
 * 7) `source` is used by the Options helper to load options dynamically.
 * 8) `filter => true` marks fields for list/filter usage.
 * 9) `toolbar` groups elements for toolbar rendering.
 * 10) Multi elements may use module/controller/fields/rows.
 *
 * Example:
 * [
 *	'name' => 'kuehlleistung',
 *	'type' => 'number',
 *	'label' => 'Required cooling capacity',
 *	'unit' => 'kW',
 *	'default' => 20,
 *	'required' => true,
 *	'attribs' => ['min'=>1,'max'=>1500,'step'=>0.1,'placeholder'=>'e.g. 20'],
 *	'col' => 6,
 * ]
 * ------------------------------------------------------------------
 * C) Recommended key order
 * ------------------------------------------------------------------
 * Use the same key order in all form classes to keep diffs readable.
 *
 * Recommended order:
 * 1) name
 * 2) type
 * 3) label
 * 4) default
 * 5) options
 * 6) source
 * 7) filter
 * 8) toolbar
 * 9) col
 * 10) wrap
 * 11) required
 * 12) format
 * 13) attribs
 *
 * Examples:
 *
 * Toolbar button:
 * [
 *	'name' => 'add',
 *	'type' => 'button',
 *	'label' => 'TOOLBAR_NEW',
 *	'wrap' => false,
 *	'attribs' => ['class' => 'add'],
 * ]
 *
 * Toolbar keyword input:
 * [
 *	'name' => 'keyword',
 *	'type' => 'text',
 *	'default' => '',
 *	'wrap' => false,
 *	'format' => ['type' => 'string'],
 *	'attribs' => ['class' => 'keyword'],
 * ]
 *
 * Toolbar clear button:
 * [
 *	'name' => 'clear',
 *	'type' => 'button',
 *	'wrap' => false,
 *	'attribs' => [
 *		'class' => 'clear',
 *		'rel' => 'keyword',
 *	],
 * ]
 *
 * Toolbar filter:
 * [
 *	 'name' => 'paymentstatus',
 *	 'type' => 'select',
 *	 'label' => 'PROCESSES_PAYMENT_STATUS',
 *	 'default' => '0',
 *	 'options' => [
 *		 '0' => 'TOOLBAR_ALL',
 *		 'waitingForPayment' => 'PROCESSES_WAITING_FOR_PAYMENT',
 *		 'paymentCompleted' => 'PROCESSES_PAYMENT_COMPLETED',
 *	 ],
 *	 'filter' => true,
 *	 'toolbar' => 'filters',
 *	 'wrap' => false,
 *	 'format' => ['type' => 'string'],
 * ]
 *
 * Toolbar elements should normally use `wrap => false`.
 * Form fields should normally keep the default `wrap => true`.
 */

class DEEC_Form
{
	private const BUTTON_SVG_ICONS = [
		'add' => 'add', 'edit' => 'edit', 'save' => 'save', 'delete' => 'delete',
		'copy' => 'copy', 'view' => 'view', 'download' => 'download', 'upload' => 'upload',
		'send' => 'send', 'search' => 'search', 'close' => 'close', 'clear' => 'close',
		'filter' => 'filter', 'reset' => 'reset', 'apply' => 'apply',
		'cancel' => 'cancel', 'pdf' => 'pdf', 'export' => 'export', 'select' => 'select', 'up' => 'up', 'down' => 'down',
		'tags' => 'tags', 'pin' => 'pin', 'map' => 'map', 'ungroup' => 'ungroup', 'email' => 'email',
	];

	/**
	 * Central presentation of standard actions, keyed by the action class that also selects the
	 * JavaScript handler and formerly the PNG icon: [SVG icon, accessible name for icon-only buttons].
	 * An action class must keep one meaning system-wide; other meanings set an explicit icon.
	 */
	private const STANDARD_BUTTON_ACTIONS = [
		'add' => ['add', 'TOOLBAR_NEW'], 'edit' => ['edit', 'TOOLBAR_EDIT'], 'view' => ['view', 'TOOLBAR_VIEW'],
		'copy' => ['copy', 'TOOLBAR_COPY'], 'delete' => ['delete', 'TOOLBAR_DELETE'], 'cancel' => ['cancel', 'TOOLBAR_CANCEL'],
		'save' => ['save', 'TOOLBAR_SAVE'], 'apply' => ['apply', 'TOOLBAR_APPLY'], 'select' => ['select', 'TOOLBAR_SELECT'],
		'filter' => ['filter', 'TOOLBAR_FILTER'], 'reset' => ['reset', 'TOOLBAR_RESET'], 'clear' => ['clear', 'CLEAR'],
		'pdf' => ['pdf', 'TOOLBAR_DOWNLOAD_PDF'], 'export' => ['export', 'TOOLBAR_EXPORT'], 'tags' => ['tags', 'TOOLBAR_EDIT_TAGS'],
		'up' => ['up', 'TOOLBAR_MOVE_UP'], 'down' => ['down', 'TOOLBAR_MOVE_DOWN'],
	];

	/** Buttons kept on their legacy presentation while standard icons are used; null when not opted in. */
	private ?array $standardButtonExceptions = null;

	protected $mode = 'edit';
	protected array $readonlyEditableFields = [];
	protected $method = 'post';
	protected $locale = null;
	protected $elements = [];
	protected $errors = [];
	protected $translator = null;
	protected $permission = null;

	protected $multiContext = [
		'id' => 0,
		'module' => '',
		'controller' => '',
	];

	public function setMode(string $mode): self
	{
		$this->mode = ($mode === 'readonly') ? 'readonly' : 'edit';
		return $this;
	}

	public function getMode(): string
	{
		return $this->mode;
	}

	public function setReadonlyEditableFields(array $fields): self
	{
		$this->readonlyEditableFields = $fields;
		return $this;
	}

	public function isReadonly(): bool
	{
		return $this->mode === 'readonly';
	}

	protected function getPermission(): DEEC_Permission
	{
		if ($this->permission === null) {
			$user = Zend_Registry::isRegistered('User')
				? (array)Zend_Registry::get('User')
				: [];

			$this->permission = new DEEC_Permission($user);
		}

		return $this->permission;
	}

	protected function getCurrentRequest(): ?Zend_Controller_Request_Abstract
	{
		if (!class_exists('Zend_Controller_Front')) {
			return null;
		}

		$request = Zend_Controller_Front::getInstance()->getRequest();

		return $request instanceof Zend_Controller_Request_Abstract
			? $request
			: null;
	}

	protected function canRenderElement(array $el): bool
	{
		if (!$this->isPermissionElement($el)) {
			return true;
		}

		if (($el['name'] ?? '') === 'delete' || str_starts_with((string)($el['name'] ?? ''), 'delete-')) {
			$request = $this->getCurrentRequest();
			$attrs = (array)($el['attribs'] ?? []);
			$module = (string)($attrs['data-module'] ?? ($request ? $request->getModuleName() : ''));
			$controller = (string)($attrs['data-controller'] ?? ($request ? $request->getControllerName() : ''));
			if (in_array($controller, ['position', 'positionset'], true)) $controller = (string)($attrs['data-parent'] ?? ($request ? $request->getParam('parent', '') : ''));
			$supported = in_array($controller, DEEC_Controller_Action::getDeleteTargets()[$module] ?? [], true)
				|| in_array([$module, $controller], [['contacts', 'attachment'], ['default', 'media']], true);
			if (!$supported || (($el['name'] ?? '') === 'delete' && in_array([$module, $controller], [['sales', 'deliveryorder'], ['contacts', 'inquiry']], true))
				|| !$this->getPermission()->hasDeletePermission(new Zend_Controller_Request_Simple('delete', $controller, $module))) return false;
		}

		$action = $this->getElementAction($el);

		if ($action === '') {
			return true;
		}

		$attribs = is_array($el['attribs'] ?? null)
			? $el['attribs']
			: [];

		return $this->canRenderAction(
			$action,
			(string)($attribs['data-module'] ?? ''),
			(string)($attribs['data-controller'] ?? '')
		);
	}

	protected function isPermissionElement(array $el): bool
	{
		$type = (string)($el['type'] ?? '');
		$attribs = is_array($el['attribs'] ?? null)
			? $el['attribs']
			: [];

		if (in_array($type, ['button', 'submit'], true)) {
			return true;
		}

		if (!empty($attribs['data-action'])) {
			return true;
		}

		return !empty($el['toolbar']);
	}

	protected function canRenderAction(
		string $action,
		string $module = '',
		string $controller = ''
	): bool {
		if ($action === '') {
			return true;
		}

		$permission = $this->getPermission();

		if ($permission->getPermissionForAction($action) === null) {
			return true;
		}

		$request = $this->getCurrentRequest();

		if (!$request) {
			return true;
		}

		if ($module === '') {
			$module = $request->getModuleName();
		}

		if (!$permission->hasModule($module)) {
			return true;
		}

		if ($controller === '') {
			$controller = $request->getControllerName();
		}

		$controller = $permission->resolveController(new Zend_Controller_Request_Simple($action, $controller, $module));

		return $permission->hasElementPermission(
			$module,
			$controller,
			$action
		);
	}

	protected function getElementAction(array $el): string
	{
		$attribs = is_array($el['attribs'] ?? null)
			? $el['attribs']
			: [];

		if (!empty($attribs['data-action'])) {
			return (string)$attribs['data-action'];
		}

		return (string)($el['name'] ?? '');
	}

	protected function applyModeToAttribs(array $el, array $attribs): array
	{
		if (!$this->isReadonly() || in_array($el['name'], $this->readonlyEditableFields, true)) {
			return $attribs;
		}

		$type = (string)($el['type'] ?? 'text');

		// hidden niemals sperren
		if ($type === 'hidden') {
			return $attribs;
		}

		// Buttons in readonly nicht aktiv
		if (in_array($type, ['button', 'submit'], true)) {
			$attribs['disabled'] = 'disabled';
			return $attribs;
		}

		// textartige Felder
		if (in_array($type, ['text', 'email', 'number', 'date', 'textarea'], true)) {
			$attribs['readonly'] = 'readonly';
			return $attribs;
		}

		// select / checkbox / radio / multicheckbox
		$attribs['disabled'] = 'disabled';
		return $attribs;
	}

	public function getTranslator()
	{
		if ($this->translator) return $this->translator;
		if (class_exists('Zend_Registry') && Zend_Registry::isRegistered('DEEC_Translate')) {
			$this->translator = Zend_Registry::get('DEEC_Translate');
		}

		return $this->translator;
	}

	public function setTranslator(DEEC_Translate $translator): self
	{
		$this->translator = $translator;
		return $this;
	}

	public function translate(string $key, array $args = []): string
	{
		$t = $this->getTranslator();
		if ($t && method_exists($t, 't')) {
			return $t->t($key, $args);
		}
		return $key;
	}

	protected function translateError($code): string
	{
		switch ((string)$code) {
			case 'required':
				return $this->translate('VALIDATION_REQUIRED');
			case 'email':
				return $this->translate('VALIDATION_EMAIL');
			case 'number':
				return $this->translate('VALIDATION_NUMBER');
			case 'min':
				return $this->translate('VALIDATION_MIN');
			case 'max':
				return $this->translate('VALIDATION_MAX');
			case 'maxlength':
				return $this->translate('VALIDATION_MAX_LENGTH');
			case 'pattern':
				return $this->translate('VALIDATION_PATTERN');
			default:
				return $this->translate('VALIDATION_INVALID');
		}
	}

	public function addCsrfToken(string $name = 'csrf_token'): void
	{
		// falls schon vorhanden: nicht doppelt
		if (isset($this->elements[$name])) return;

		$this->addElement([
			'name' => $name,
			'type' => 'hidden',
			'value' => bin2hex(random_bytes(16)),
			'wrap' => false,
		]);
	}

	public function setMethod($method) { $this->method = $method ?: 'post'; }

	public function setLocale($locale): void
	{
		$this->locale = $locale;
	}

	public function getLocale()
	{
		return $this->locale ?? (Zend_Registry::isRegistered('Zend_Locale') ? Zend_Registry::get('Zend_Locale') : null);
	}

	public function setMultiContext(
		int $id,
		string $module,
		string $controller
	): self {
		$this->multiContext = [
			'id' => max(0, $id),
			'module' => trim($module),
			'controller' => trim($controller),
		];

		return $this;
	}

	public function getMultiContext(): array
	{
		return $this->multiContext;
	}

	public function addElement(array $cfg)
	{
		$cfg = $this->normalizeElementConfig($cfg);
		if ($cfg === null) return;

		$name = $cfg['name'];

		$this->elements[$name] = [
			'type' => $cfg['type'],
			'name' => $name,
			'label' => $cfg['label'],
			'description' => $cfg['description'],
			'info' => $cfg['info'],
			'unit' => $cfg['unit'],
			'value' => $cfg['value'],
			'default' => $cfg['default'],
			'options' => $cfg['options'],
			'attribs' => $cfg['attribs'],
			'format' => $cfg['format'],
			'col' => $cfg['col'],
			'tab' => $cfg['tab'],
			'section' => $cfg['section'],
			'order' => $cfg['order'],
			'wrap' => $cfg['wrap'],
			'source' => $cfg['source'],
			'filter' => $cfg['filter'],
			'toolbar' => $cfg['toolbar'],
			'module' => $cfg['module'] ?? '',
			'controller' => $cfg['controller'] ?? '',
			'rows' => $cfg['rows'] ?? [],
			'fields' => $cfg['fields'] ?? [],
		] + array_intersect_key($cfg, array_flip(['icon', 'iconFormat', 'variant', 'size', 'iconOnly']));
	}

	/**
	* Normalisiert strikt auf das erlaubte Schema.
	* Gibt null zurück, wenn config unbrauchbar ist.
	*/
	protected function normalizeElementConfig(array $cfg): ?array
	{
		$name = isset($cfg['name']) ? trim((string)$cfg['name']) : '';
		$type = isset($cfg['type']) ? trim((string)$cfg['type']) : '';

		if ($name === '' || $type === '') return null;

		// allowlist: nur diese top-level keys werden akzeptiert
		$allowedKeys = [
			'name','type',
			'label','description','info','unit',
			'default','value',
			'required',
			'options',
			'attribs',
			'depends_on','depends_value',
			'format',
			'col','tab','section','order','wrap',
			'source',
			'filter','toolbar',
			'icon','iconFormat','variant','size','iconOnly',
			'module','controller','rows','fields',
		];

		$clean = [];
		foreach ($allowedKeys as $k) {
			if (array_key_exists($k, $cfg)) {
				$clean[$k] = $cfg[$k];
			}
		}

		// defaults
		$clean['label'] = isset($clean['label']) ? (string)$clean['label'] : null;
		$clean['description'] = isset($clean['description']) ? (string)$clean['description'] : '';
		$clean['info'] = isset($clean['info']) ? (string)$clean['info'] : '';
		$clean['unit'] = isset($clean['unit']) ? (string)$clean['unit'] : '';
		$clean['default'] = array_key_exists('default', $clean) ? $clean['default'] : null;
		$clean['value'] = array_key_exists('value', $clean) ? $clean['value'] : null;
		$clean['required'] = !empty($clean['required']);

		if (in_array($clean['type'], ['multi', 'tags'], true)) {
			$clean['rows'] = is_array($clean['rows'] ?? null) ? $clean['rows'] : [];
			$clean['fields'] = is_array($clean['fields'] ?? null)
				? array_values(
					array_filter(
						$clean['fields'],
						static function ($field): bool {
							return is_string($field)
								&& trim($field) !== '';
						}
					)
				)
				: [];
			$clean['module'] = trim(
				(string)($clean['module'] ?? '')
			);

			$clean['controller'] = trim(
				(string)($clean['controller'] ?? '')
			);
		}

		$clean['col'] = isset($clean['col']) ? (int)$clean['col'] : null;
		if ($clean['col'] !== null && ($clean['col'] < 1 || $clean['col'] > 12)) {
			$clean['col'] = null;
		}

		$clean['tab'] = isset($clean['tab']) ? (string)$clean['tab'] : 'overview';
		$clean['section'] = isset($clean['section']) ? (string)$clean['section'] : null;
		$clean['order'] = isset($clean['order']) ? (int)$clean['order'] : 1;
		$clean['wrap'] = array_key_exists('wrap', $clean) ? (bool)$clean['wrap'] : true;
		$clean['format'] = (isset($clean['format']) && is_array($clean['format'])) ? $clean['format'] : null;
		$clean['source'] = isset($clean['source']) ? $clean['source'] : null;
		$clean['filter'] = !empty($clean['filter']);
		$clean['toolbar'] = isset($clean['toolbar']) ? (string)$clean['toolbar'] : '';

		// options für Auswahl-Elemente
		if (in_array(($clean['type'] ?? ''), ['select', 'radio', 'multicheckbox'], true)) {
			$opts = $clean['options'] ?? [];
			if (!is_array($opts)) $opts = [];
			$clean['options'] = $opts;
		} else {
			$clean['options'] = [];
		}

		// attribs strict bauen (nur HTML / data- / aria-)
		$attribs = $this->buildAttribs($clean['attribs'] ?? []);

		// unit/default gehören nicht in attribs -> sicher entfernen
		unset($attribs['unit'], $attribs['default']);

		// required mapping -> attribs['required']
		if ($clean['required']) {
			$attribs['required'] = 'required';
		}

		// depends -> data-*
		if (!empty($clean['depends_on'])) {
			$attribs['data-depends-on'] = (string)$clean['depends_on'];
		}
		if (array_key_exists('depends_value', $clean) && $clean['depends_value'] !== null && $clean['depends_value'] !== '') {
			if(is_array($clean['depends_value'])) {
				$attribs['data-depends-values'] = json_encode(array_map('strval', $clean['depends_value']));
			} else {
				$attribs['data-depends-value'] = (string)$clean['depends_value'];
			}
		}

		$clean['attribs'] = $attribs;

		// final
		$clean['name'] = $name;
		$clean['type'] = $type;

		return $clean;
	}

	public function addOptions(string $elementName, array $options, string $mode = 'merge'): void
	{
		if ($elementName === '' || empty($options)) return;
		if (!isset($this->elements[$elementName])) return;

		// ensure element has options array
		if (!isset($this->elements[$elementName]['options']) || !is_array($this->elements[$elementName]['options'])) {
			$this->elements[$elementName]['options'] = [];
		}

		// normalize option keys to string (select values are strings in HTML)
		$normalized = [];
		foreach ($options as $k => $v) {
			$normalized[(string)$k] = $v;
		}

		$current = $this->elements[$elementName]['options'];

		switch ($mode) {
			case 'replace':
				$this->elements[$elementName]['options'] = $normalized;
				break;

			case 'prepend':
				// new options first, keep existing keys if they already exist (existing wins)
				// if you want new to win, swap the + order
				$this->elements[$elementName]['options'] = $normalized + $current;
				break;

			case 'merge':
			default:
				// keep existing keys, add new ones only if key not already present
				// (like zend addMultiOptions behavior)
				$this->elements[$elementName]['options'] = $current + $normalized;
				break;
		}
	}

	public function addMultiOptions(array $optionsByElement, string $mode = 'merge'): void
	{
		if (empty($optionsByElement)) return;

		foreach ($optionsByElement as $elementName => $options) {
			if (!is_string($elementName)) continue;
			if (!is_array($options)) continue;

			// nur wenn das Element existiert
			if (!isset($this->elements[$elementName])) continue;

			$this->addOptions($elementName, $options, $mode);
		}
	}

	public function isValid(array $data)
	{
		$this->errors = [];
		$this->setValues($data);

		foreach ($this->elements as $el) {
			$name = $el['name'];
			$type = $el['type'];
			$val = $data[$name] ?? null;

			// required
			if (isset($el['attribs']['required']) && ($val === null || $val === '')) {
				$this->errors[$name][] = 'required';
				continue;
			}
			if ($val === null || $val === '') continue;
			if (!$this->validateValueShape($el, $val) || !$this->validateFormattedValue($el, $val)) {
				$this->errors[$name][] = 'invalid';
				continue;
			}

			// email
			$isEmail = $type === 'email' || (($el['format']['type'] ?? '') === 'email');

			if($isEmail && !DEEC_Filter::isValidEmail($val)) {
				$this->errors[$name][] = 'email';
			}

			// number + min/max
			if ($type === 'number') {
				if (!is_numeric($val)) {
					$this->errors[$name][] = 'number';
				} else {
					$f = (float)$val;
					if (isset($el['attribs']['min']) && $f < (float)$el['attribs']['min']) $this->errors[$name][] = 'min';
					if (isset($el['attribs']['max']) && $f > (float)$el['attribs']['max']) $this->errors[$name][] = 'max';
				}
			}

			// checkbox
			if ($type === 'checkbox') {
				// was kommt an?
				$valRaw = $data[$name] ?? null;
				$isTrue = in_array((string)$valRaw, ['1','on','true'], true);

				if (isset($el['attribs']['required']) && !$isTrue) {
					$this->errors[$name][] = 'required';
				}
				// Checkbox ist vollständig geprüft – nächste Schleifenrunde
				continue;
			}

			// pattern
			if (!empty($el['attribs']['pattern'])) {
				$pat = $el['attribs']['pattern'];
				// escape delimiter and anchor the regex
				$delim = '~';
				$safe = $delim . '^' . str_replace($delim, '\\' . $delim, $pat) . '$' . $delim . 'u';
				if (@preg_match($safe, '') !== false) {
					if (!preg_match($safe, (string)$val)) {
						$this->errors[$name][] = 'pattern';
					}
				}
			}
		}
		return empty($this->errors);
	}

	protected function validateValueShape(array $element, $value): bool
	{
		$type = (string)($element['type'] ?? '');
		if(in_array($type, ['select', 'radio'], true)) return is_scalar($value);
		if($type === 'multicheckbox') return is_array($value);
		return true;
	}

	protected function validateFormattedValue(array $element, $value): bool
	{
		$format = $element['format'] ?? null;
		if(!is_array($format) || empty($format['type'])) return true;

		switch($format['type']) {
			case 'decimal':
				return DEEC_Filter::isValidDecimal($value, $element['type'] === 'number' ? false : ($format['locale'] ?? $this->getLocale()));

			case 'int':
				return is_scalar($value) && filter_var((string)$value, FILTER_VALIDATE_INT) !== false;

			case 'date':
			case 'datetime':
				if(!is_scalar($value)) return false;
				$result = DEEC_Filter::applyAll(['value' => $value], ['value' => $format], $this->getLocale());
				return $result['value'] !== null;
		}

		return true;
	}

	public function isValidPartial(array $data): bool
	{
		$this->errors = [];
		$this->setValues($data);

		foreach ($this->elements as $el) {
			$name = $el['name'];

			if (!array_key_exists($name, $data)) continue; // nicht gepostet => skip

			// readonly: nie blockieren (weil kommt evtl. aus js), aber auch nie speichern
			if (!empty($el['attribs']['readonly'])) continue;

			$type = $el['type'];
			$val = $data[$name] ?? null;

			if (isset($el['attribs']['required']) && ($val === null || $val === '')) {
				$this->errors[$name][] = 'required';
				continue;
			}
			if ($val === null || $val === '') continue;
			if (!$this->validateValueShape($el, $val) || !$this->validateFormattedValue($el, $val)) {
				$this->errors[$name][] = 'invalid';
				continue;
			}

			if ($type === 'email' && !filter_var($val, FILTER_VALIDATE_EMAIL)) {
				$this->errors[$name][] = 'email';
			}

			if ($type === 'number') {
				if (!is_numeric($val)) {
					$this->errors[$name][] = 'number';
				} else {
					$f = (float)$val;
					if (isset($el['attribs']['min']) && $f < (float)$el['attribs']['min']) $this->errors[$name][] = 'min';
					if (isset($el['attribs']['max']) && $f > (float)$el['attribs']['max']) $this->errors[$name][] = 'max';
				}
			}

			if ($type === 'checkbox') {
				$isTrue = in_array((string)$val, ['1','on','true'], true);
				if (isset($el['attribs']['required']) && !$isTrue) {
					$this->errors[$name][] = 'required';
				}
				continue;
			}

			if (!empty($el['attribs']['pattern'])) {
				$pat = $el['attribs']['pattern'];
				$delim = '~';
				$safe = $delim . '^' . str_replace($delim, '\\' . $delim, $pat) . '$' . $delim . 'u';
				if (@preg_match($safe, '') !== false && !preg_match($safe, (string)$val)) {
					$this->errors[$name][] = 'pattern';
				}
			}
		}

		return empty($this->errors);
	}

	// nur echte HTML-Attribute (plus aria-* / data-*)
	protected function buildAttribs($attribs): array
	{
		if (!is_array($attribs)) return [];

		$allowed = [
			'id','class','placeholder','readonly','disabled',
			'min','max','step','pattern','minlength','maxlength',
			'autocomplete','autofocus','multiple','size',
			'rows','cols','accept','inputmode','spellcheck','title',
			'checked','tabindex','rel','list',
		];

		$out = [];

		foreach ($attribs as $k => $v) {
			$key = (string)$k;

			if ($key === '') continue;

			// data-* / aria-* immer
			if (strpos($key, 'data-') === 0 || strpos($key, 'aria-') === 0) {
				$out[$key] = $v;
				continue;
			}

			if (in_array($key, $allowed, true)) {
				$out[$key] = $v;
			}
		}

		return $out;
	}

	public function getErrors() { return $this->errors; }

	public function getElement(string $name)
	{
		return $this->elements[$name] ?? null;
	}

	public function getElements(){ return $this->elements; }

	public function removeElement(string $name): void { unset($this->elements[$name]); }

	public function getValue(string $name)
	{
		$el = $this->getElement($name);
		return $el['value'] ?? null;
	}

	public function getValues()
	{
		$out = [];
		foreach ($this->elements as $el) {
			if (in_array($el['type'], ['submit', 'tags'], true)) continue;
			if ($el['name'] === 'csrf_token') continue; // usually skip
			$out[$el['name']] = $el['value'];
		}
		return $out;
	}

	public function setValue(string $name, $value): void
	{
		if (!isset($this->elements[$name])) {
			return;
		}

		$this->elements[$name]['value'] = $value;
	}

	public function setValues(array $values): void
	{
		foreach ($values as $name => $value) {
			$this->setValue($name, $value);
		}
	}

	public function setElementData(string $name, array $patch): self
	{
		if (!isset($this->elements[$name])) {
			// silently ignore
			return $this;
		}

		if (array_key_exists('rows', $patch)) {
			$this->elements[$name]['rows'] = is_array($patch['rows']) ? $patch['rows'] : [];
			unset($patch['rows']);
		}

		$this->elements[$name] = array_replace_recursive($this->elements[$name], $patch);
		return $this;
	}

	public function getDefault(string $name = null)
	{
		// 1) wenn element name gegeben ist -> default dieses elements
		if ($name !== null) {
			$el = $this->getElement($name);
			if (!$el) return null;

			// bevorzugt: eigenes default feld
			if (array_key_exists('default', $el) && $el['default'] !== null && $el['default'] !== '') {
				return $el['default'];
			}

			// fallback: attrib default (falls legacy code sowas setzt)
			if (!empty($el['attribs']) && is_array($el['attribs']) && array_key_exists('default', $el['attribs'])) {
				$d = $el['attribs']['default'];
				if ($d !== null && $d !== '') return $d;
			}

			// optional fallback: bei select erstes option-key
			if (($el['type'] ?? '') === 'select' && !empty($el['options']) && is_array($el['options'])) {
				$firstKey = array_key_first($el['options']);
				return $firstKey !== null ? (string)$firstKey : null;
			}

			return null;
		}

		// 2) ohne name: alle defaults als array (praktisch für debug / bulk)
		$out = [];
		foreach ($this->elements as $elName => $el) {
			$out[$elName] = $this->getDefault((string)$elName);
		}
		return $out;
	}

	public function getElementSources(): array
	{
		$out = [];
		foreach ($this->elements as $name => $el) {
			if (!empty($el['source'])) $out[$name] = $el['source'];
		}
		return $out;
	}

	public function render()
	{
		$h = "<div class=\"dw-form-row\">\n";
		foreach ($this->elements as $el) {
			$h .= $this->renderElementHtml($el) . "\n";
		}
		$h .= "</div>\n";
		return $h;
	}

	public function renderForm(array $cfg = []): string
	{
		$csrf = strtolower($this->method) === 'post' && Zend_Registry::isRegistered('RequestCsrfToken') ? DEEC_Session::csrfField() : '';
		$formId = $cfg['id'] ?? 'form';
		$activeTab = $cfg['activeTab'] ?? null; // z.B. "#tabDetails" oder "details"
		$tabsCfg = $cfg['tabs'] ?? [];

		// activeTab normalisieren: "#tabDetails" -> "details"
		$activeKey = null;
		if (is_string($activeTab) && $activeTab !== '') {
			$t = ltrim($activeTab, '#');
			if (stripos($t, 'tab') === 0) {
				$t = substr($t, 3); // "Details"
			}
			$activeKey = strtolower($t); // "details"
		}

		// Tabs ohne show oder show=true
		$tabs = [];
		foreach ($tabsCfg as $key => $t) {
			$show = $t['show'] ?? true;
			if ($show) {
				$tabs[$key] = $t;
			}
		}

		if (!$tabs) {
			// fallback: einfach alle Elemente
			return '<form id="'.htmlspecialchars($formId).'" method="'.htmlspecialchars($this->method).'"'.($csrf !== '' ? ' data-dewawi-csrf="true"' : '').'>' . $csrf
				. $this->render()
				. '</form>';
		}

		// wenn kein active gesetzt -> erstes tab
		if (!$activeKey || !isset($tabs[$activeKey])) {
			$activeKey = array_key_first($tabs);
		}

		// Elemente pro Tab einsammeln (nur die ohne html-tab)
		$elementsByTab = [];
		foreach ($this->elements as $el) {
			$tab = $el['tab'] ?? 'overview';
			$tab = (string)$tab;
			$elementsByTab[$tab][] = $el;
		}

		// pro Tab sortieren nach 'order' (und stabil nach name)
		/*foreach ($elementsByTab as $tab => &$list) {
			usort($list, function ($a, $b) {
				$oa = (int)($a['order'] ?? 0);
				$ob = (int)($b['order'] ?? 0);
				if ($oa === $ob) {
					return strcmp((string)$a['name'], (string)$b['name']);
				}
				return $oa <=> $ob;
			});
		}
		unset($list);*/

		// NAV
		$nav = '<div class="dw-tabs">';
		$nav .= '<ul class="dw-tabs__nav">';
		foreach ($tabs as $key => $t) {
			$titleKey = $t['title'] ?? $key;
			$title = htmlspecialchars($this->translate((string)$titleKey));
			$isActive = ($key === $activeKey);

			$aAttrs = '';
			if (!empty($t['a_attrs']) && is_array($t['a_attrs'])) {
				foreach ($t['a_attrs'] as $ak => $av) {
					$aAttrs .= ' ' . htmlspecialchars((string)$ak) . '="' . htmlspecialchars((string)$av) . '"';
				}
			}

			$nav .= '<li class="dw-tabs__item'.($isActive ? ' is-active' : '').'">'
				. '<a class="dw-tabs__link" href="#tab'.htmlspecialchars($key).'"'.$aAttrs.'>'.$title.'</a>'
				. '</li>';
		}
		$nav .= '</ul>';
		$nav .= '</div>';

		// CONTENT
		$content = '<div class="dw-tab-panels">';
		foreach ($tabs as $key => $t) {
			$isActive = ($key === $activeKey);
			$content .= '<div id="tab'.htmlspecialchars($key).'" class="dw-tab-panel'.($isActive ? ' is-active' : '').'">';

			// Wenn html gesetzt => direkt ausgeben (Attributes/Options/Ledger/Images/Files)
			if (isset($t['html'])) {
				$content .= (string)$t['html'];
				$content .= '</div>';
				continue;
			}

			$tabFormId = $formId . '-' . $key . '-form';

			// Optional html around the fields of a tab, e.g. a status summary above its settings.
			$content .= (string)($t['before'] ?? '');
			$content .= '<form'
				. ' id="' . htmlspecialchars($tabFormId) . '"'
				. ' enctype="application/x-www-form-urlencoded"'
				. ' action=""'
				. ' method="' . htmlspecialchars($this->method) . '"'
				. ($csrf !== '' ? ' data-dewawi-csrf="true"' : '')
				. '>' . $csrf;
			$content .= '<div class="dw-form-layout">';

			// Spaltenkonfig
			if (!empty($t['cols']) && is_array($t['cols'])) {
				foreach ($t['cols'] as $col) {
					$colClass = $col['class'] ?? 'dw-form-layout__col';
					$content .= '<div class="'.htmlspecialchars($colClass).'">';

					if (!empty($col['fields']) && is_array($col['fields'])) {
						foreach ($col['fields'] as $item) {
							$content .= $this->renderTabItem($item);
						}
					} else {
						foreach (($elementsByTab[$key] ?? []) as $el) {
							$content .= $this->renderElementHtml($el);
						}
					}

					$content .= '</div>';
				}
			} else {
				// Keine cols: automatisch nach section gruppieren
				$tabEls = $elementsByTab[$key] ?? [];
				$bySection = $this->groupBySection($tabEls);

				foreach ($bySection as $secKey => $list) {

					if ($secKey !== '__none__') {
						$content .= '<h4>' . htmlspecialchars($this->translate((string)$secKey)) . '</h4>';
					}

					// eigene Row pro Section (sauberes Bootstrap Grid)
					$content .= '<div class="dw-form-row">';

					foreach ($list as $el) {
						$content .= $this->renderElementHtml($el);
					}

					$content .= '</div>';
				}
			}

			$content .= '</div></form>';
			$content .= (string)($t['after'] ?? '');
			$content .= '</div>';
		}
		$content .= '</div>';

		return $nav . $content;
	}

	/**
	 * Helper um in cols['fields'] nicht nur fieldnames, sondern auch heading/hr/html zu erlauben.
	 * items:
	 * - "sku"
	 * - ['heading' => 'ITEMS_PRICES']
	 * - ['hr' => true]
	 * - ['html' => '<div>...</div>']
	 */
	protected function renderTabItem($item): string
	{
		if (is_string($item)) {
			return $this->renderElement($item);
		}
		if (!is_array($item)) {
			return '';
		}

		if (!empty($item['heading'])) {
			$h = htmlspecialchars($this->translate((string)$item['heading']));
			return '<h4>'.$h.'</h4>';
		}
		if (!empty($item['hr'])) {
			return '<hr>';
		}
		if (array_key_exists('html', $item)) {
			return (string)$item['html'];
		}
		if (!empty($item['field'])) {
			return $this->renderElement((string)$item['field']);
		}
		return '';
	}

	public function renderElementRow(string $name, array $row = [], array $ctx = []): string
	{
		$el = $this->getElement($name);

		if (!$el) {
			return '';
		}

		$tmp = $el;

		if (array_key_exists($name, $row)) {
			$tmp['value'] = $row[$name];
		}

		$tmp['attribs'] = is_array($tmp['attribs'] ?? null)
			? $tmp['attribs']
			: [];

		$rowId = isset($row['id'])
			? (string)$row['id']
			: '';

		$module = (string)($ctx['module'] ?? '');
		$controller = (string)($ctx['controller'] ?? '');
		$ordering = isset($row['ordering'])
			? (string)$row['ordering']
			: '';

		$tmp['attribs']['id'] = $this->buildRowElementHtmlId($module, $controller, $rowId, $name);

		if ($rowId !== '') {
			$tmp['attribs']['data-id'] = $rowId;
		}

		if ($ordering !== '') {
			$tmp['attribs']['data-ordering'] = $ordering;
		}

		if ($controller !== '') {
			$tmp['attribs']['data-controller'] = $controller;
		}

		if ($module !== '') {
			$tmp['attribs']['data-module'] = $module;
		}

		return $this->renderElementHtml($tmp);
	}

	public function renderElementWithAttribs(string $name, array $attribs = []): string
	{
		$el = $this->getElement($name);

		if (!$el) {
			return '';
		}

		$tmp = $el;
		$tmp['attribs'] = array_merge($tmp['attribs'] ?? [], $this->buildAttribs($attribs));

		return $this->renderElementHtml($tmp);
	}

	/**
	* convenience: render only a subset in original order
	*/
	public function renderElementsRow(array $names, array $row = [], array $ctx = []): string
	{
		$h = '';
		foreach ($names as $n) {
			$n = (string)$n;
			if ($n === '') continue;
			$h .= $this->renderElementRow($n, $row, $ctx);
		}
		return $h;
	}

	protected function groupBySection(array $elements): array
	{
		// Ergebnis: [sectionKey => [el, el, ...]]
		// sectionKey: '__none__' für keine section
		$out = [];
		foreach ($elements as $el) {
			$sec = $el['section'] ?? null;
			$sec = is_string($sec) ? trim($sec) : $sec;

			$key = ($sec === null || $sec === '') ? '__none__' : $sec;
			if (!isset($out[$key])) $out[$key] = [];
			$out[$key][] = $el;
		}

		// innerhalb jeder section nach order (und name) sortieren
		/*foreach ($out as &$list) {
			usort($list, function ($a, $b) {
				$oa = (int)($a['order'] ?? 0);
				$ob = (int)($b['order'] ?? 0);
				if ($oa === $ob) return strcmp((string)$a['name'], (string)$b['name']);
				return $oa <=> $ob;
			});
		}
		unset($list);*/

		return $out;
	}

	public function getFormatSchema(): array
	{
		$schema = [];
		foreach ($this->elements as $name => $el) {
			if (!empty($el['format']) && is_array($el['format'])) {
				$schema[$name] = $el['format'];
				if ($el['type'] === 'number' && ($schema[$name]['type'] ?? '') === 'decimal') $schema[$name]['locale'] = false;
			}
		}
		return $schema;
	}

	public function getFilteredValues(): array
	{
		$values = $this->getValues();
		$schema = $this->getFormatSchema();

		// zentrale engine
		return DEEC_Filter::applyAll($values, $schema, $this->getLocale());
	}

	public function getFilteredValuesPartial(array $data): array
	{
		$values = [];
		foreach ($this->getPostedFieldNames($data) as $name) {
			$el = $this->elements[$name];

			// readonly nie speichern
			if (!empty($el['attribs']['readonly'])) continue;

			$values[$name] = $data[$name];
		}

		$schema = array_intersect_key($this->getFormatSchema(), $values);

		return DEEC_Filter::applyAll($values, $schema, $this->getLocale());
	}

	public function getPostedFieldNames(array $data): array
	{
		$names = [];
		foreach ($data as $k => $v) {
			if (isset($this->elements[$k]) && $this->elements[$k]['type'] !== 'tags') $names[] = $k;
		}
		return $names;
	}

	public function getFilterElements(): array
	{
		$out = [];

		foreach ($this->elements as $name => $el) {
			if (!empty($el['filter'])) {
				$out[$name] = $el;
			}
		}

		return $out;
	}

	public function getToolbarElements(string $area): array
	{
		$out = [];

		foreach ($this->elements as $name => $el) {
			if (($el['toolbar'] ?? '') === $area) {
				$out[$name] = $el;
			}
		}

		return $out;
	}

	public function getParamElements(): array
	{
		$out = [];

		foreach ($this->elements as $name => $el) {
			if (in_array($el['type'] ?? '', ['button', 'submit'], true)) {
				continue;
			}

			if ($name === 'csrf_token') {
				continue;
			}

			$out[$name] = $el;
		}

		return $out;
	}

	public function renderElement(string $name): string
	{
		$el = $this->getElement($name);
		if (!$el) return '';
		return $this->renderElementHtml($el);
	}

	protected function renderElementHtml(array $el)
	{
		$nameRaw = (string)$el['name'];

		if ($nameRaw === '') {
			return '';
		}

		if (!$this->canRenderElement($el)) {
			return '';
		}

		$nameEsc = htmlspecialchars($nameRaw);

		$type = (string)($el['type'] ?? 'text');
		if ($type === '') $type = 'text';

		if ($type === 'multi') {
			return $this->renderMultiElementHtml($el);
		}
		if ($type === 'tags') return $this->renderTagElementHtml($el);

		// ------------------------------------------------------------
		// Value resolution ("0" must NOT fallback to default)
		// ------------------------------------------------------------
		$hasExplicitValue = array_key_exists('value', $el) && $el['value'] !== null && $el['value'] !== '';
		if ($hasExplicitValue) {
			$val = $el['value'];
		} else {
			$hasDefault = array_key_exists('default', $el) && $el['default'] !== null && $el['default'] !== '';
			$val = $hasDefault ? $el['default'] : '';
		}

		$hasError = !empty($this->errors[$nameRaw]);

		// ------------------------------------------------------------
		// Build base attributes
		// - use attribs ONLY from element (already filtered by addElement/buildAttribs)
		// - ensure id/name/type exist
		// ------------------------------------------------------------
		$attribs = [];
		if (!empty($el['attribs']) && is_array($el['attribs'])) {
			$attribs = $el['attribs'];
		}

		// enforce correct id/name/type (element contract)
		if ($type !== 'button') {
			$attribs['id'] = $this->getElementHtmlId($el);
		}
		$attribs['name'] = $attribs['name'] ?? $nameRaw;

		if (!empty($el['toolbar']) && array_key_exists('default', $el) && $el['default'] !== null) {
			$attribs['data-default'] = is_array($el['default'])
				? Zend_Json::encode(array_values($el['default']))
				: (string)$el['default'];
		}

		// for textarea/select we will remove/ignore 'type' later
		$attribs['type'] = $attribs['type'] ?? $type;

		// CSS class handling
		$cls = trim((string)($attribs['class'] ?? ''));

		// label optional
		$labelKey = $el['label'] ?? null;
		$hasLabel = is_string($labelKey) && trim($labelKey) !== '';

		$labelTxt = $hasLabel ? $this->translate($labelKey) : '';
		$unitTxt = ($hasLabel && !empty($el['unit'])) ? ' (' . $el['unit'] . ')' : '';

		$forId = htmlspecialchars((string)($attribs['id'] ?? $nameRaw));
		$labelHtml = $hasLabel
			? '<label class="dw-label" for="'.$forId.'">'.htmlspecialchars($labelTxt . $unitTxt).'</label>'
			: '';

		$baseClass = '';
		if ($type === 'textarea') {
			$baseClass = 'dw-textarea';
		} elseif ($type === 'select') {
			$baseClass = 'dw-select';
		} elseif (!in_array($type, ['hidden', 'submit', 'button', 'checkbox'], true)) {
			$baseClass = 'dw-input';
		}

		if ($baseClass !== '' && strpos($cls, $baseClass) === false) {
			$cls = trim($cls . ' ' . $baseClass);
		}

		if ($hasError && strpos($cls, 'is-invalid') === false) {
			$cls = trim($cls . ' is-invalid');
		}

		$attribs = $this->applyModeToAttribs($el, $attribs);

		$attribs['class'] = trim($cls);

		// ------------------------------------------------------------
		// Convert attribs to HTML string
		// - boolean true => attribute="attribute"
		// - boolean false => skip attribute
		// ------------------------------------------------------------
		$attrs = '';
		foreach ($attribs as $k => $v) {
			if ($v === false || $v === null) continue;

			$key = (string)$k;

			// allow boolean attributes
			if ($v === true) {
				$attrs .= ' ' . htmlspecialchars($key) . '="' . htmlspecialchars($key) . '"';
				continue;
			}

			$attrs .= ' ' . htmlspecialchars($key) . '="' . htmlspecialchars((string)$v) . '"';
		}

		// Description / info / errors
		$desc = !empty($el['description'])
			? '<div class="dw-field__description">'.htmlspecialchars($this->translate((string)$el['description'])).'</div>'
			: '';

		$info = !empty($el['info'])
			? '<div class="dw-field__info">'.htmlspecialchars((string)$el['info']).'</div>'
			: '';

		$errorHtml = '';
		if ($hasError) {
			$msgs = [];
			foreach ((array)$this->errors[$nameRaw] as $code) {
				$msgs[] = $this->translateError($code);
			}
			$errorHtml = '<div class="dw-field__error">'
				. htmlspecialchars(implode(' ', $msgs))
				. '</div>';
		}

		// ------------------------------------------------------------
		// Wrapper handling
		// ------------------------------------------------------------
		$wrap = array_key_exists('wrap', $el) ? (bool)$el['wrap'] : true;

		$wrapperClasses = '';
		$colClass = '';

		$wrapperClasses = '';
		if ($wrap) {
			$wrapperClasses = 'dw-field dw-field--col-12';
			if (!empty($el['col']) && (int)$el['col'] >= 1 && (int)$el['col'] <= 12) {
				$wrapperClasses = 'dw-field dw-field--col-' . (int)$el['col'];
			}
		}

		// ------------------------------------------------------------
		// Render by type
		// ------------------------------------------------------------

		$wrapperAttributes = '';
		if(isset($attribs['data-depends-on'])) {
			$wrapperClasses .= ' dependent-field';
			$wrap = true;
			$valueKey = isset($attribs['data-depends-values']) ? 'data-depends-values' : 'data-depends-value';
			$wrapperAttributes = ' data-depends-on="'.htmlspecialchars((string)$attribs['data-depends-on'], ENT_QUOTES, 'UTF-8').'" '.$valueKey.'="'.htmlspecialchars((string)$attribs[$valueKey], ENT_QUOTES, 'UTF-8').'"';
		}

		if ($type === 'hidden') {
			$hiddenAttribs = $attribs;
			$hiddenAttribs['type'] = 'hidden';
			$hiddenAttribs['name'] = $nameRaw;
			$hiddenAttribs['value'] = (string)$val;

			unset($hiddenAttribs['class']);

			$hidden = '<input' . $this->renderHtmlAttribs($hiddenAttribs) . '>';
			return $wrapperAttributes !== '' ? '<div class="dependent-field"'.$wrapperAttributes.'>'.$hidden.'</div>' : $hidden;
		}

		if ($type === 'button' || $type === 'submit') {
			$btnAttribs = $attribs;

			if ($type === 'button' && !empty($el['toolbar']) && empty($btnAttribs['data-action'])) {
				$btnAttribs['data-action'] = $nameRaw;
			}

			unset($btnAttribs['id']);

			$btnText = $hasLabel
				? $labelTxt . $unitTxt
				: ($type === 'submit' ? $this->translate('SUBMIT') : '');

			$classes = $this->normalizeCssClasses(
				(string)($btnAttribs['class'] ?? '')
			);

			$classes[] = 'dw-btn';

			if ($type === 'button' && $btnText === '') {
				$classes[] = 'dw-btn--icon';
			} else {
				$classes[] = 'dw-btn--action';
			}

			$btnAttribs['class'] = implode(
				' ',
				array_values(array_unique($classes))
			);

			$btnAttribs['type'] = $type;

			$presentation = $this->resolveButtonPresentation($el);
			$standardName = $presentation['standardName'] ?? null;
			unset($presentation['standardName']);

			if ($type === 'button' && $btnText === '' && empty($btnAttribs['aria-label'])) {
				$btnAttribs['aria-label'] = $this->translate(
					(string)($el['label'] ?: ($standardName ?? strtoupper($nameRaw)))
				);
			}
			// Icon-only buttons presented by the standard mapping name themselves in a tooltip as well (Delete keeps its B17 form without title).
			if ($standardName && $standardName !== 'TOOLBAR_DELETE' && !empty($presentation['iconOnly']) && empty($btnAttribs['title']) && !array_intersect_key($el, array_flip(['icon', 'iconFormat']))) {
				$btnAttribs['title'] = $btnAttribs['aria-label'] ?? ($btnText !== '' ? $btnText : $this->translate($standardName));
			}

			$presentation['legacy'] = !$presentation;
			$presentation['text'] = $btnText;
			if (!$presentation['legacy'] && ($el['value'] !== null || $el['default'] !== null)) {
				$btnAttribs['value'] = (string)$val;
			}
			$button = $this->renderButtonHtml($presentation, $btnAttribs);

			return $wrap
				? '<div class="' . $wrapperClasses . '"' . $wrapperAttributes . '>' . $button . '</div>'
				: $button;
		}

		if ($type === 'textarea') {
			// textarea must not have type=""
			// rebuild attrs without type
			$taAttribs = $attribs;
			unset($taAttribs['type']);

			$taAttrs = '';
			foreach ($taAttribs as $k => $v) {
				if ($v === false || $v === null) continue;
				$key = (string)$k;
				if ($v === true) $v = $key;
				$taAttrs .= ' ' . htmlspecialchars($key) . '="' . htmlspecialchars((string)$v) . '"';
			}

			$field = $labelHtml
				. "<textarea$taAttrs>".htmlspecialchars((string)$val)."</textarea>"
				. $errorHtml . $desc . $info;

			return $wrap ? '<div class="'.$wrapperClasses.$colClass.'"'.$wrapperAttributes.'>'.$field.'</div>' : $field;
		}

		if ($type === 'select') {
			// select must not have type=""
			$selAttribs = $attribs;
			unset($selAttribs['type']);

			$selAttrs = '';
			foreach ($selAttribs as $k => $v) {
				if ($v === false || $v === null) continue;
				$key = (string)$k;
				if ($v === true) $v = $key;
				$selAttrs .= ' ' . htmlspecialchars($key) . '="' . htmlspecialchars((string)$v) . '"';
			}

			$opts = '';
			if (($el['name'] ?? '') === 'tagid' && explode(':', (string)($el['source'] ?? ''))[0] === 'tag'
				&& is_scalar($val) && (string)$val !== '' && (string)$val !== '0' && !array_key_exists((string)$val, (array)($el['options'] ?? []))) {
				$opts .= '<option value="'.htmlspecialchars((string)$val).'" selected>'.htmlspecialchars($this->translate('TAGS_UNAVAILABLE').' #'.$val).'</option>';
			}
			foreach ((array)($el['options'] ?? []) as $optValue => $optLabel) {
				// allow list-style options: ["A","B"] -> values 0/1; or associative
				$ov = (string)$optValue;
				$ol = is_string($optLabel) ? $optLabel : (string)$optLabel;

				$valueEsc = htmlspecialchars($ov);
				$isTagName = explode(':', (string)($el['source'] ?? ''))[0] === 'tag' && ctype_digit($ov) && (int)$ov > 0;
				$labelEsc = htmlspecialchars($isTagName ? $ol : $this->translate($ol));

				$sel = ((string)$val === (string)$ov) ? ' selected' : '';
				$opts .= "<option value=\"$valueEsc\"$sel>$labelEsc</option>";
			}

			$field = $labelHtml
				. "<select$selAttrs>$opts</select>"
				. $errorHtml . $desc . $info;

			return $wrap ? '<div class="'.$wrapperClasses.$colClass.'"'.$wrapperAttributes.'>'.$field.'</div>' : $field;
		}

		if ($type === 'checkbox') {
			$raw = $hasExplicitValue ? $el['value'] : ($el['default'] ?? null);
			$isChecked = in_array((string)$raw, ['1','on','true'], true);

			$cbAttribs = $attribs;
			$cbAttribs['type'] = 'checkbox';

			$cbCls = trim((string)($cbAttribs['class'] ?? ''));
			if ($cbCls === '') {
				$cbAttribs['class'] = '';
			}

			$cbAttrs = '';
			foreach ($cbAttribs as $k => $v) {
				if ($v === false || $v === null) continue;
				$key = (string)$k;
				if ($v === true) $v = $key;
				$cbAttrs .= ' ' . htmlspecialchars($key) . '="' . htmlspecialchars((string)$v) . '"';
			}

			$checkbox = '<input type="hidden" name="'.$nameEsc.'" value="0">';
			$checkbox .= '<label class="dw-checkbox">';
			$checkbox .= '<input'.$cbAttrs.' value="1"'.($isChecked ? ' checked' : '').'>';
			if ($hasLabel) {
				$checkbox .= '<span class="dw-checkbox__label">'.htmlspecialchars($labelTxt . $unitTxt).'</span>';
			}
			$checkbox .= '</label>';
			$checkbox .= $errorHtml . $desc . $info;

			return $wrap ? '<div class="'.$wrapperClasses.'"'.$wrapperAttributes.'>'.$checkbox.'</div>' : $checkbox;
		}

		if ($type === 'radio') {
			$selected = ($val === null || $val === '') ? ($el['default'] ?? '') : $val;

			$field = $labelHtml;
			$field .= '<div class="dw-choice-group dw-choice-group--radio">';

			foreach ((array)($el['options'] ?? []) as $optValue => $optLabel) {
				$checked = ((string)$selected === (string)$optValue);

				$field .= '<label class="dw-choice">';
				$field .= '<input type="radio"'
					. ' name="'.$nameEsc.'"'
					. ' value="'.htmlspecialchars((string)$optValue).'"'
					. (isset($attribs['required']) ? ' required' : '')
					. (isset($attribs['disabled']) ? ' disabled' : '')
					. (isset($attribs['data-default']) ? ' data-default="'.htmlspecialchars((string)$attribs['data-default']).'"' : '')
					. ($checked ? ' checked' : '')
					. '>';
				$field .= '<span>'.htmlspecialchars($this->translate((string)$optLabel)).'</span>';
				$field .= '</label>';
			}

			$field .= '</div>';
			$field .= $errorHtml . $desc . $info;

			return $wrap ? '<div class="'.$wrapperClasses.$colClass.'"'.$wrapperAttributes.'>'.$field.'</div>' : $field;
		}

		if ($type === 'multicheckbox') {
			$selected = is_array($val) ? $val : [];
			if (empty($selected) && !empty($el['default']) && is_array($el['default'])) {
				$selected = $el['default'];
			}

			$selectedMap = [];
			foreach ($selected as $selectedValue) {
				$selectedMap[(string)$selectedValue] = true;
			}

			$field = $labelHtml;
			$field .= '<div class="dw-choice-group dw-choice-group--checkbox">';
			$field .= '<input type="hidden" name="'.$nameEsc.'[]" value="">';

			foreach ((array)($el['options'] ?? []) as $optValue => $optLabel) {
				$checked = isset($selectedMap[(string)$optValue]);

				$field .= '<label class="dw-choice">';
				$field .= '<input type="checkbox"'
					. ' name="'.$nameEsc.'[]"'
					. ' value="'.htmlspecialchars((string)$optValue).'"'
					. (isset($attribs['data-default']) ? ' data-default="'.htmlspecialchars((string)$attribs['data-default']).'"' : '')
					. ($checked ? ' checked' : '')
					. '>';
				$field .= '<span>'.htmlspecialchars($this->translate((string)$optLabel)).'</span>';
				if (!empty($el['toolbar']) && !empty($el['filter'])) {
					$field .= '<a href="#" class="dw-choice-only"'
						. ' data-action="filter-check-only"'
						. ' data-value="'.htmlspecialchars((string)$optValue).'">'
						. htmlspecialchars($this->translate('TOOLBAR_ONLY'))
						. '</a>';
				}
				$field .= '</label>';
			}

			$field .= '</div>';
			$field .= $errorHtml . $desc . $info;

			return $wrap ? '<div class="'.$wrapperClasses.$colClass.'"'.$wrapperAttributes.'>'.$field.'</div>' : $field;
		}

		// ------------------------------------------------------------
		// Default: text/email/number/etc.
		// ------------------------------------------------------------
		$valueAttr = ' value="'.htmlspecialchars((string)$val).'"';

		$field = $labelHtml
			. "<input$attrs$valueAttr>"
			. $errorHtml . $desc . $info;

		return $wrap ? '<div class="'.$wrapperClasses.$colClass.'"'.$wrapperAttributes.'>'.$field.'</div>' : $field;
	}

	public function getMultiElements(): array
	{
		$out = [];
		foreach ($this->elements as $name => $el) {
			if (in_array($el['type'] ?? '', ['multi', 'tags'], true)) {
				$out[$name] = $el;
			}
		}
		return $out;
	}

	protected function renderTagElementHtml(array $el): string
	{
		$context = $this->getMultiContext();
		$module = $context['module'];
		if (!in_array($module, ['contacts', 'items'], true)) return '';
		$e = static fn($value) => htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
		$permission = new DEEC_Permission((array)Zend_Registry::get('User'));
		$controller = Application_Model_DbTable_Tag::internalController($module);
		$add = !$this->isReadonly() && $context['id'] > 0 && $permission->hasActionPermission($module, $controller, 'add');
		$remove = !$this->isReadonly() && $permission->hasActionPermission($module, $controller, 'delete');
		$removeButton = $this->renderButtonHtml(['text' => $this->translate('TAGS_REMOVE'), 'icon' => 'close', 'iconFormat' => 'svg', 'iconOnly' => true, 'size' => 'sm'], ['data-tag-remove' => '1']);
		$listId = 'tag-results-' . $module . '-' . (int)$context['id'];
		$html = '<div class="dw-tag-picker" data-tag-picker data-module="'.$e($module).'" data-parentid="'.(int)$context['id'].'"'
			.' data-remove="'.($remove ? '1' : '0').'" data-create-label="'.$e($this->translate('TAGS_CREATE')).'"'
			.' data-assigned-label="'.$e($this->translate('TAGS_ASSIGNED')).'"'
			.' data-remove-label="'.$e($this->translate('TAGS_REMOVE')).'" data-invalid-label="'.$e($this->translate('TAGS_INVALID')).'"'
			.' data-error="'.$e($this->translate('MESSAGES_SAVE_FAILED')).'" data-search-error="'.$e($this->translate('MESSAGES_REQUEST_FAILED')).'">';
		if ($remove) $html .= '<template data-tag-remove-template>'.$removeButton.'</template>';
		$html .= '<h4>'.$e($this->translate($el['label'] ?? 'TAGS_TITLE')).'</h4><div class="dw-tag-picker__assigned" data-tag-assigned>';
		foreach ($el['rows'] ?? [] as $row) {
			$valid = isset($row['tag']) && $row['tag'] !== '';
			if ($valid) {
				try { Application_Model_DbTable_Tag::normalizeName((string)$row['tag']); }
				catch (DomainException $error) { $valid = false; }
			}
			$html .= '<span class="dw-tag-picker__tag" data-assignment-id="'.(int)$row['id'].'" data-tag-id="'.(int)$row['tagid'].'">'
				.'<span>'.$e($valid ? $row['tag'] : $this->translate('TAGS_INVALID').' #'.(int)$row['id']).'</span>';
			if ($remove) $html .= $removeButton;
			$html .= '</span>';
		}
		$html .= '</div>';
		if (Application_Model_DbTable_Tag::canManage($module)) $html .= '<p><a href="'.$e(Zend_Controller_Front::getInstance()->getBaseUrl().'/admin/internaltag/index?catalog='.$module).'">'.$e($this->translate('TAGS_MANAGE')).'</a></p>';
		if ($add) {
			$html .= '<div class="dw-tag-picker__search"><label for="'.$listId.'-input">'.$e($this->translate('TAGS_SEARCH_CREATE')).'</label>'
				.'<div class="dw-tag-picker__input"><input id="'.$listId.'-input" type="search" data-tag-search autocomplete="off"'
				.' aria-controls="'.$listId.'" aria-expanded="false" aria-autocomplete="list" role="combobox">'
				.$this->renderButtonHtml(['text' => $this->translate('TAGS_CANCEL'), 'icon' => false], ['data-tag-cancel' => '1']).'</div>'
				.'<ul id="'.$listId.'" class="dw-tag-picker__results" role="listbox" aria-label="'.$e($this->translate('TAGS_TITLE')).'" data-tag-results hidden></ul></div>';
		}
		$html .= '<div data-tag-status role="status" aria-live="polite"></div></div>';
		return $this->wrapByColIfNeeded($html, $el);
	}

	protected function renderMultiElementHtml(array $el): string
	{
		$name = (string)$el['name'];
		$labelKey = (string)($el['label'] ?? '');
		$module = (string)($el['module'] ?? '');
		$controller = (string)($el['controller'] ?? '');
		$rows = is_array($el['rows'] ?? null)
			? $el['rows']
			: [];

		if ($module === '' || $controller === '') {
			return '';
		}

		$multiContext = $this->getMultiContext();

		$parentId = (int)$multiContext['id'];
		$parentModule = (string)$multiContext['module'];
		$parentController = (string)$multiContext['controller'];

		$rowForm = $this->makeRowFormForMulti(
			$module,
			$controller
		);

		$this->applyOptionsIfAvailable($rowForm);

		$html = '';

		if ($labelKey !== '') {
			$html .= '<h4>'
				. htmlspecialchars(
					$this->translate($labelKey),
					ENT_QUOTES,
					'UTF-8'
				)
				. '</h4>';
		}

		$html .= '<div'
			. ' id="' . $this->escapeHtmlId($name . '-container') . '"'
			. ' class="dw-multiform-context"'
			. ' data-parentid="' . $parentId . '"'
			. ' data-parent-module="' . htmlspecialchars($parentModule, ENT_QUOTES, 'UTF-8') . '"'
			. ' data-parent-controller="' . htmlspecialchars($parentController, ENT_QUOTES, 'UTF-8') . '"'
			. '>';

		$html .= '<div'
			. ' class="dw-multiform"'
			. ' data-module="' . htmlspecialchars($module, ENT_QUOTES, 'UTF-8') . '"'
			. ' data-controller="' . htmlspecialchars($controller, ENT_QUOTES, 'UTF-8') . '"'
			. '>';

		$html .= '<div'
			. ' id="' . $this->escapeHtmlId($name) . '"'
			. ' class="dw-multiform__list"'
			. '>';

		foreach ($rows as $row) {
			if (!is_array($row) || empty($row['id'])) {
				continue;
			}

			$html .= $rowForm->renderMultiItem(
				$name,
				$row,
				[
					'module' => $module,
					'controller' => $controller,
					'fields' => $el['fields'] ?? [],
				]
			);
		}

		$html .= '</div>';

		$html .= '<div class="dw-multiform__footer">';

		if (
			$parentId > 0
			&& $parentModule !== ''
			&& $parentController !== ''
		) {
			$html .= $this->renderMultiActionButton(
				'add',
				'multi-add',
				[
					'data-module' => $module,
					'data-controller' => $controller,
					'aria-label' => $this->translate('TOOLBAR_ADD'),
				]
			);
		}

		$html .= '</div>';

		$html .= '</div>';
		$html .= '</div>';

		return $this->wrapByColIfNeeded($html, $el);
	}

	protected function makeRowFormForMulti(
		string $module,
		string $controller
	): DEEC_Form {
		$className = DEEC_Util::formClassFromModuleController(
			$module,
			$controller
		);

		if (!class_exists($className)) {
			throw new RuntimeException(
				'Multi row form class not found: ' . $className
			);
		}

		$form = new $className();

		if (!$form instanceof DEEC_Form) {
			throw new RuntimeException(
				'Multi row form must extend DEEC_Form: ' . $className
			);
		}

		$form->setMode($this->getMode());
		return $form;
	}

	public function renderMultiRow(
		string $elementName,
		array $row
	): string {
		$element = $this->getElement($elementName);

		if (
			!$element
			|| ($element['type'] ?? '') !== 'multi'
			|| empty($row['id'])
		) {
			return '';
		}

		$module = (string)(
			$element['module'] ?? ''
		);

		$controller = (string)(
			$element['controller'] ?? ''
		);

		if ($module === '' || $controller === '') {
			return '';
		}

		$rowForm = $this->makeRowFormForMulti(
			$module,
			$controller
		);

		$this->applyOptionsIfAvailable($rowForm);

		return $rowForm->renderMultiItem(
			$elementName,
			$row,
			[
				'module' => $module,
				'controller' => $controller,
				'fields' => $element['fields'] ?? [],
			]
		);
	}

	public function renderMultiItem(
		string $name,
		array $row,
		array $ctx = []
	): string {
		if (empty($row['id'])) {
			return '';
		}

		$rowId = (string)$row['id'];
		$module = (string)($ctx['module'] ?? '');
		$controller = (string)($ctx['controller'] ?? '');

		$this->setMultiContext((int)$rowId, $module, $controller);

		foreach ($this->getMultiElements() as $multiName => $multiElement) {
			$this->setElementData($multiName, [
				'rows' => is_array($row[$multiName] ?? null) ? $row[$multiName] : [],
			]);
		}

		$fields = is_array($ctx['fields'] ?? null)
			&& $ctx['fields']
				? $ctx['fields']
				: array_keys($this->getElements());

		$html = '<div'
			. ' id="' . $this->escapeHtmlId($name . '-' . $rowId) . '"'
			. ' class="dw-multiform__item"'
			. ' data-id="' . htmlspecialchars($rowId, ENT_QUOTES, 'UTF-8') . '"'
			. ' data-module="' . htmlspecialchars($module, ENT_QUOTES, 'UTF-8') . '"'
			. ' data-controller="' . htmlspecialchars($controller, ENT_QUOTES, 'UTF-8') . '"'
			. '>';

		$html .= '<div class="dw-multiform__fields">';

		foreach ($fields as $fieldName) {
			$fieldName = (string)$fieldName;

			if (!$this->getElement($fieldName)) {
				continue;
			}

			$html .= $this->renderElementRow(
				$fieldName,
				$row,
				[
					'module' => $module,
					'controller' => $controller,
				]
			);
		}

		$html .= '</div>';

		$html .= '<div class="dw-multiform__actions">';

		$emailElement = $this->getElement('email');
		$email = $row['email'] ?? null;

		if (
			$emailElement
			&& ($emailElement['type'] ?? '') !== 'multi'
			&& is_scalar($email)
			&& trim((string)$email) !== ''
		) {
			$html .= '<a'
				. ' class="dw-btn dw-btn--icon email"'
				. ' href="mailto:' . htmlspecialchars((string)$row['email'], ENT_QUOTES, 'UTF-8') . '"'
				. ' aria-label="E-Mail"'
				. '></a>';
		}

		$html .= $this->renderAdditionalMultiActions($row, $ctx);

		$html .= $this->renderMultiActionButton(
			'delete',
			'delete',
			[
				'data-id' => $rowId,
				'data-module' => $module,
				'data-controller' => $controller,
				'aria-label' => $this->translate('TOOLBAR_DELETE'),
			]
		);

		$html .= '</div>';
		$html .= '</div>';

		return $html;
	}

	protected function renderAdditionalMultiActions(array $row, array $ctx): string
	{
		return '';
	}

	/**
	 * Present every button without explicit metadata through STANDARD_BUTTON_ACTIONS, also buttons added later
	 * (e.g. export). Names in $except keep their legacy presentation because their action contract is unresolved.
	 */
	protected function useStandardButtonIcons(array $except = []): void
	{
		$this->standardButtonExceptions = $except;
	}

	public function usesStandardButtonIcons(): bool
	{
		return $this->standardButtonExceptions !== null;
	}

	/** Effective presentation metadata of a button: explicit metadata first, then the standard action class. */
	public function getButtonPresentation(string $name): array
	{
		$presentation = isset($this->elements[$name]) ? $this->resolveButtonPresentation($this->elements[$name]) : [];
		unset($presentation['standardName']);
		return $presentation;
	}

	protected function resolveButtonPresentation(array $el): array
	{
		$presentation = array_intersect_key($el, array_flip(['icon', 'iconFormat', 'variant', 'size', 'iconOnly']));
		$class = (string)($el['attribs']['class'] ?? '');
		$action = array_values(array_intersect($this->normalizeCssClasses($class), array_keys(self::STANDARD_BUTTON_ACTIONS)))[0] ?? null;
		if ($presentation) {
			// Explicit SVG metadata showing the standard icon of its action class also gets the standard accessible name.
			if ($action !== null && ($presentation['iconFormat'] ?? '') === 'svg' && ($presentation['icon'] ?? null) === self::STANDARD_BUTTON_ACTIONS[$action][0]) {
				$presentation['standardName'] = self::STANDARD_BUTTON_ACTIONS[$action][1];
			}
			return $presentation;
		}
		if ($action === null || $this->standardButtonExceptions === null || in_array($el['name'], $this->standardButtonExceptions, true)
			|| !in_array($el['type'] ?? '', ['button', 'submit'], true)) {
			return [];
		}

		$iconOnly = !is_string($el['label'] ?? null) || trim($el['label']) === '' || preg_match('/(^|\s)nolabel(\s|$)/', $class) === 1;
		return [
			'icon' => self::STANDARD_BUTTON_ACTIONS[$action][0],
			'iconFormat' => 'svg',
			'iconOnly' => $iconOnly,
			'size' => $iconOnly && empty($el['toolbar']) ? 'sm' : 'md',
			'standardName' => self::STANDARD_BUTTON_ACTIONS[$action][1],
		];
	}

	/** Render presentation only; callers retain authorization, translation and action routing. */
	public function renderButtonHtml(array $presentation, array $attribs = []): string
	{
		$tag = $presentation['tag'] ?? 'button';
		if (!in_array($tag, ['button', 'a'], true)) throw new InvalidArgumentException('Unsupported button tag');
		$text = (string)($presentation['text'] ?? '');
		$labelHtml = htmlspecialchars($text, ENT_QUOTES, 'UTF-8');
		$content = $labelHtml;

		if (!empty($presentation['legacy'])) {
			if (!empty($presentation['wrapLabel']) && $text !== '') $content = '<span>' . $content . '</span>';
		} else {
			$classes = $this->normalizeCssClasses((string)($attribs['class'] ?? ''));
			$variant = $presentation['variant'] ?? (in_array('dw-btn--primary', $classes, true) ? 'primary' : 'default');
			$size = $presentation['size'] ?? 'md';
			if (!in_array($variant, ['default', 'primary', 'danger', 'ghost'], true)) throw new InvalidArgumentException('Unsupported button variant');
			if (!in_array($size, ['sm', 'md', 'touch'], true)) throw new InvalidArgumentException('Unsupported button size');

			$icons = ['add', 'edit', 'view', 'copy', 'settings', 'delete', 'cancel', 'clear', 'reset', 'apply', 'save', 'email', 'close', 'details', 'positions', 'back', 'pdf', 'get', 'daterange', 'select', 'up', 'down', 'filter'];
			$iconFormat = $presentation['iconFormat'] ?? 'png';
			if (!in_array($iconFormat, ['png', 'svg'], true)) throw new InvalidArgumentException('Unsupported button icon format');
			if ($iconFormat === 'svg') {
				if (!array_key_exists('icon', $presentation)) throw new InvalidArgumentException('SVG buttons need an explicit semantic icon');
				$icons = array_keys(self::BUTTON_SVG_ICONS);
				$icon = $presentation['icon'];
			} else {
				$icon = $presentation['icon'] ?? (array_values(array_intersect($classes, $icons))[0] ?? false);
			}
			if ($icon !== false && !in_array($icon, $icons, true)) throw new InvalidArgumentException('Unsupported button icon');
			$iconOnly = (bool)($presentation['iconOnly'] ?? ($text === ''));
			if ($iconOnly) {
				if (trim((string)($attribs['aria-label'] ?? '')) === '' && trim((string)($attribs['aria-labelledby'] ?? '')) === '') $attribs['aria-label'] = $text;
				$hasName = trim((string)($attribs['aria-label'] ?? '')) !== '' || trim((string)($attribs['aria-labelledby'] ?? '')) !== '';
				if (!$hasName || $icon === false) throw new InvalidArgumentException('Icon-only buttons need an icon and an accessible name');
			}

			$classes = array_diff($classes, ['dw-btn--icon', 'dw-btn--action', 'dw-btn--default', 'dw-btn--primary', 'dw-btn--secondary', 'dw-btn--danger', 'dw-btn--ghost', 'dw-btn--sm', 'dw-btn--md', 'dw-btn--touch']);
			$classes = array_merge($classes, ['dw-btn', 'dw-btn--control', 'dw-btn--' . $variant, 'dw-btn--' . $size, $iconOnly ? 'dw-btn--icon' : 'dw-btn--action']);
			$attribs['class'] = implode(' ', array_unique($classes));
			if ($tag === 'button') {
				$attribs['type'] = $attribs['type'] ?? 'button';
				if (!in_array($attribs['type'], ['button', 'submit', 'reset'], true)) throw new InvalidArgumentException('Unsupported button type');
			} else {
				if (!empty($attribs['disabled'])) {
					$attribs['aria-disabled'] = 'true';
					$attribs['tabindex'] = '-1';
				}
				unset($attribs['disabled']);
			}

			$content = $icon !== false ? $this->renderButtonIcon($icon, $iconFormat) : '';
			if (!$iconOnly) $content .= '<span class="dw-btn__label">' . $labelHtml . '</span>';
		}

		return '<' . $tag . $this->renderHtmlAttribs($attribs) . '>' . $content . '</' . $tag . '>';
	}

	/** Emit once per document (also in iframes); never include symbols in AJAX fragments. */
	public function renderButtonSymbols(): string
	{
		return file_get_contents(dirname(__DIR__, 2) . '/images/icons/dewawi.svg');
	}

	protected function renderButtonIcon(string $icon, string $format = 'png'): string
	{
		if ($format === 'svg') {
			return '<svg class="dw-btn__icon dw-btn__icon--svg" viewBox="0 0 24 24" aria-hidden="true" focusable="false"><use href="#dw-icon-' . self::BUTTON_SVG_ICONS[$icon] . '"></use></svg>';
		}
		return '<span class="dw-btn__icon dw-btn__icon--' . $icon . '" aria-hidden="true"></span>';
	}

	protected function renderHtmlAttribs(array $attribs): string
	{
		$html = '';

		foreach ($attribs as $key => $value) {
			if ($value === false || $value === null) {
				continue;
			}

			$key = (string)$key;

			if ($value === true) {
				$value = $key;
			}

			$html .= ' '
				. htmlspecialchars($key, ENT_QUOTES, 'UTF-8')
				. '="'
				. htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8')
				. '"';
		}

		return $html;
	}

	protected function getElementHtmlId(array $el): string
	{
		$attribs = is_array($el['attribs'] ?? null)
			? $el['attribs']
			: [];

		if (!empty($attribs['id'])) {
			return (string)$attribs['id'];
		}

		$name = (string)($el['name'] ?? '');

		if ($name === '') {
			return '';
		}

		$scope = $this->getRenderScope();

		if ($scope === '') {
			return $name;
		}

		return $scope . '-' . $name;
	}

	protected function getRenderScope(): string
	{
		$className = get_class($this);
		$classScope = $this->normalizeHtmlId($className);

		$recordId = $this->getRecordId();

		if ($recordId === '') {
			return $classScope;
		}

		return $classScope . '-' . $recordId;
	}

	protected function getRecordId(): string
	{
		if (!isset($this->elements['id'])) {
			return '';
		}

		$value = $this->elements['id']['value'] ?? null;

		if ($value === null || $value === '') {
			return '';
		}

		return $this->normalizeHtmlId((string)$value);
	}

	protected function normalizeHtmlId(string $value): string
	{
		$value = preg_replace(
			'/[^a-zA-Z0-9_-]+/',
			'-',
			$value
		);

		return strtolower(trim((string)$value, '-'));
	}

	protected function normalizeCssClasses(string $classes): array
	{
		$items = preg_split(
			'/\s+/',
			trim($classes),
			-1,
			PREG_SPLIT_NO_EMPTY
		);

		if (!$items) {
			return [];
		}

		return array_values(
			array_filter(
				$items,
				static function (string $class): bool {
					return $class !== 'nolabel';
				}
			)
		);
	}

	protected function escapeHtmlId(string $value): string
	{
		return htmlspecialchars(
			$this->normalizeHtmlId($value),
			ENT_QUOTES,
			'UTF-8'
		);
	}

	protected function renderMultiActionButton(
		string $iconClass,
		string $action,
		array $attribs = []
	): string {
		if ($this->isReadonly()) return '';
		$attribs = array_merge(
			[
				'type' => 'button',
				'class' => 'dw-btn dw-btn--icon ' . $iconClass,
				'data-action' => $action,
			],
			$attribs
		);

		return '<button'
			. $this->renderHtmlAttribs($attribs)
			. '></button>';
	}

	protected function buildRowElementHtmlId(
		string $module,
		string $controller,
		string $rowId,
		string $fieldName
	): string {
		$parts = array_filter(
			[
				$module,
				$controller,
				$rowId,
				$fieldName,
			],
			static function ($value): bool {
				return $value !== '';
			}
		);

		return $this->normalizeHtmlId(
			implode('-', $parts)
		);
	}

	protected function applyOptionsIfAvailable(DEEC_Form $form): void
	{
		// Zend Helper "Options" verfügbar?
		if (!class_exists('Zend_Controller_Action_HelperBroker')) return;

		try {
			$helper = Zend_Controller_Action_HelperBroker::getStaticHelper('Options');
		} catch (Exception $e) {
			return;
		}

		if ($helper && method_exists($helper, 'applyFormOptions')) {
			$helper->applyFormOptions($form);
		}
	}

	protected function wrapByColIfNeeded(string $html, array $el): string
	{
		$col = (int)($el['col'] ?? 0);

		if ($col > 0) {
			return '<div class="dw-field dw-field--col-' . (int)$col . '">' . $html . '</div>';
		}

		return '<div class="dw-field dw-field--col-12">' . $html . '</div>';
	}
}
