<?php

class DEEC_List
{
	protected $view = null;
	protected $translator = null;
	protected $id = null;
	protected $module = '';
	protected $controller = '';
	protected $columns = [];
	protected $items = [];
	protected $options = [];
	protected $context = [];
	protected $toolbar = null;
	protected $toolbarInline = null;
	protected $selectable = true;
	protected $tableClass = '';
	protected $total = null;
	protected $footer = [];
	protected $pagination = [];
	protected $summary = [];
	protected bool $listFooter = false;
	protected $rowClassCallback = null;
	protected $readonlyStates = ['105', '106'];
	protected $partial = 'list/list.phtml';
	protected $emptyText = 'LIST_NO_ENTRIES_FOUND';

	public function __construct(array $config = [])
	{
		$this->setColumns($this->buildColumns());

		if ($config) {
			$this->configure($config);
		}
	}

	protected function buildColumns()
	{
		return [];
	}

	public function configure(array $config)
	{
		if (array_key_exists('id', $config)) {
			$this->setId($config['id']);
		}

		if (array_key_exists('items', $config)) {
			$this->setItems($config['items']);
		}

		if (array_key_exists('options', $config)) {
			$this->setOptions($config['options']);
		}

		if (array_key_exists('footer', $config)) {
			$this->setFooter($config['footer']);
		}

		if (array_key_exists('pagination', $config)) {
			$this->setPagination($config['pagination']);
		}

		if (array_key_exists('summary', $config)) {
			$this->setSummary($config['summary']);
		}

		if (array_key_exists('listFooter', $config)) {
			$this->setListFooter($config['listFooter']);
		}

		if (array_key_exists('view', $config)) {
			$this->setView($config['view']);
		}

		if (array_key_exists('module', $config)) {
			$this->setModule($config['module']);
		}

		if (array_key_exists('controller', $config)) {
			$this->setController($config['controller']);
		}

		if (array_key_exists('toolbarInline', $config)) {
			$this->setToolbarInline($config['toolbarInline']);
		}

		if (array_key_exists('toolbar', $config)) {
			$this->setToolbar($config['toolbar']);
		}

		if (array_key_exists('context', $config)) {
			$this->setContext($config['context']);
		}

		if (array_key_exists('selectable', $config)) {
			$this->selectable = (bool)$config['selectable'];
		}

		if (isset($config['rowClassCallback'])) {
			$this->rowClassCallback = $config['rowClassCallback'];
		}

		if (isset($config['columns'])) {
			$this->setColumns($config['columns']);
		}

		return $this;
	}

	public function setContext(array $context)
	{
		$this->context = $context;
		return $this;
	}

	public function getContext($key = null, $default = null)
	{
		if ($key === null) {
			return $this->context;
		}

		return array_key_exists($key, $this->context) ? $this->context[$key] : $default;
	}

	public function hasPermission(string $key): bool
	{
		$user = $this->getContext('user', []);

		if ($key === 'admin') {
			return !empty($user['admin']);
		}

		return false;
	}

	public function setView($view)
	{
		$this->view = $view;
		return $this;
	}

	public function getView()
	{
		return $this->view;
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

	public function getId(): string
	{
		if ($this->id) {
			return $this->id;
		}

		$module = $this->getModule();
		$controller = $this->getController();

		if ($module && $controller) {
			return $module . '-' . $controller;
		}

		return 'list';
	}

	public function setId(string $id)
	{
		$this->id = $id;
		return $this;
	}

	public function setModule($module)
	{
		$this->module = (string)$module;
		return $this;
	}

	public function getModule()
	{
		return $this->module;
	}

	public function setController($controller)
	{
		$this->controller = (string)$controller;
		return $this;
	}

	public function getController()
	{
		return $this->controller;
	}

	public function setItems($items)
	{
		$this->items = $items;
		return $this;
	}

	public function getItems()
	{
		return $this->items;
	}

	public function hasItems()
	{
		$items = $this->getItems();

		if (is_array($items)) {
			return !empty($items);
		}

		if ($items instanceof Countable) {
			return count($items) > 0;
		}

		foreach ($items as $item) {
			return true;
		}

		return false;
	}

	public function isReadonly($item, string $field = 'state'): bool
	{
		$value = (string)$this->getFieldValue($item, $field);
		$module = (string)$this->getFieldValue($item, 'module', $this->getModule());
		$controller = (string)$this->getFieldValue($item, 'controller', $this->getController());
		if ($field === 'state' && DEEC_Permission::isDocument($module, $controller)) {
			return DEEC_Permission::isDocumentReadonly($module, $controller, [
				'state' => $value,
				'completed' => $this->getFieldValue($item, 'completed'),
				'cancelled' => $this->getFieldValue($item, 'cancelled'),
				$controller . 'id' => $this->getFieldValue($item, $controller . 'id', $this->getFieldValue($item, 'document_number')),
			]);
		}

		return in_array($value, $this->readonlyStates, true);
	}

	public function isCancellable($item, string $field = 'state'): bool
	{
		return (int)$this->getFieldValue($item, $field) === 105;
	}

	public function setOptions(array $options)
	{
		$this->options = $options;
		return $this;
	}

	public function getOptions()
	{
		return $this->options;
	}

	public function getOption($key, $default = null)
	{
		return array_key_exists($key, $this->options) ? $this->options[$key] : $default;
	}

	public function setToolbarInline($toolbarInline)
	{
		$this->toolbarInline = $toolbarInline;
		return $this;
	}

	public function setToolbar($toolbar)
	{
		$this->toolbar = $toolbar;
		return $this;
	}

	public function getToolbar()
	{
		return $this->toolbar;
	}

	public function getToolbarInline()
	{
		return $this->toolbarInline;
	}

	public function setSelectable($selectable)
	{
		$this->selectable = (bool)$selectable;
		return $this;
	}

	public function isSelectable()
	{
		return $this->selectable;
	}

	public function setTableClass($tableClass)
	{
		$this->tableClass = trim((string)$tableClass);
		return $this;
	}

	public function getTableClass()
	{
		if ($this->tableClass !== '') {
			return $this->tableClass;
		}

		return 'dw-table dw-table--' . $this->getId();
	}

	public function setTotal($total)
	{
		$this->total = (int)$total;
		return $this;
	}

	public function getTotal()
	{
		if ($this->total !== null) {
			return $this->total;
		}

		$items = $this->getItems();

		if (is_object($items) && isset($items->total)) {
			return (int)$items->total;
		}

		if (is_array($items)) {
			return count($items);
		}

		if ($items instanceof Countable) {
			return count($items);
		}

		return 0;
	}

	public function setFooter(array $footer)
	{
		$this->footer = $footer;
		return $this;
	}

	public function getFooter(): array
	{
		return $this->footer;
	}

	public function setPagination(array $pagination)
	{
		$this->pagination = $pagination;
		return $this;
	}

	public function getPagination(): array
	{
		return $this->pagination;
	}

	public function getRecordCount(): int
	{
		if(array_key_exists('records', $this->pagination)) {
			return (int)$this->pagination['records'];
		}

		if($this->getTotal() === null && is_countable($this->items)) {
			return count($this->items);
		}

		return (int)$this->getTotal();
	}

	public function setSummary(array $summary)
	{
		$this->summary = $summary;
		return $this;
	}

	public function getSummary(): array
	{
		return $this->summary;
	}

	public function setListFooter(bool $enabled)
	{
		$this->listFooter = $enabled;
		return $this;
	}

	public function hasListFooter(): bool
	{
		return $this->listFooter;
	}

	public function getSummaryColumn(): ?array
	{
		foreach($this->columns as $column) {
			if(($column['summary']['type'] ?? '') === 'sum') {
				return $column;
			}
		}

		return null;
	}

	public function getPageSummary(array $column): array
	{
		$field = (string)(
			$column['summary']['field']
			?? $column['field']
			?? $column['name']
			?? ''
		);
		$currencyField = $column['summary']['currency_field'] ?? null;
		$values = [];

		foreach($this->items as $item) {
			$currency = $currencyField
				? trim((string)$this->getFieldValue($item, $currencyField, ''))
				: '';

			$values[$currency] = ($values[$currency] ?? 0.0)
				+ (float)$this->getFieldValue($item, $field, 0);
		}

		ksort($values);

		return $values;
	}

	public function renderSummaryValues(array $values): string
	{
		$parts = [];

		foreach($values as $currency => $value) {
			$parts[] = '<span class="dw-list-footer__amount">'
				. $this->renderCurrencyValue((float)$value, (string)$currency)
				. '</span>';
		}

		return implode('<span class="dw-list-footer__separator"> · </span>', $parts);
	}

	public function setRowClassCallback($callback)
	{
		$this->rowClassCallback = $callback;
		return $this;
	}

	public function getRowClassCallback()
	{
		return $this->rowClassCallback;
	}

	public function setColumns(array $columns)
	{
		$this->columns = [];

		foreach ($columns as $column) {
			$this->addColumn($column);
		}

		return $this;
	}

	public function addColumn(array $column)
	{
		$this->columns[] = $this->normalizeColumn($column);
		return $this;
	}

	protected function normalizeColumn(array $column): array
	{
		$name = isset($column['name']) ? (string)$column['name'] : '';
		$type = isset($column['type']) ? (string)$column['type'] : 'text';

		$column['type'] = $type;

		if (!isset($column['field']) && $name !== '' && !in_array($type, ['actions', 'address', 'contact', 'pin'], true)) {
			$column['field'] = $name;
		}

		if (!isset($column['editable_name']) && isset($column['field'])) {
			$column['editable_name'] = $column['field'];
		}

		if (!isset($column['class']) && $name !== '') {
			$column['class'] = 'dw-col-' . str_replace('_', '-', $name);
		}

		if ($type === 'link' && !isset($column['url'])) {
			$column['url'] = [
				'action' => 'edit',
				'id_field' => 'id',
			];
		}

		if(($column['summary'] ?? null) === 'sum') {
			$column['summary'] = ['type' => 'sum'];
		}

		if(isset($column['summary_currency_field'])) {
			$column['summary']['currency_field'] = $column['summary_currency_field'];
		}

		return $column;
	}

	public function getColumns()
	{
		return $this->columns;
	}

	public function setPartial($partial)
	{
		$this->partial = (string)$partial;
		return $this;
	}

	public function getPartial()
	{
		return $this->partial;
	}

	public function setEmptyText($emptyText)
	{
		$this->emptyText = (string)$emptyText;
		return $this;
	}

	public function getEmptyText()
	{
		return $this->emptyText;
	}

	public function writeCsv($stream): void
	{
		if(!is_resource($stream)) throw new InvalidArgumentException('CSV export requires a writable stream.');

		$columns = array_values(array_filter($this->getColumns(), static function(array $column): bool {
			$type = $column['type'] ?? 'text';
			return ($column['export'] ?? true) && !in_array($type, ['actions', 'pin'], true) && ($type !== 'callback' || is_callable($column['export_callback'] ?? null));
		}));

		$rows = (function() use ($columns) {
			foreach($this->getItems() as $item) yield array_map(fn($column) => $this->escapeCsvValue($this->getExportValue($item, $column)), $columns);
		})();

		self::writeCsvRows($stream, array_map(fn($column) => $this->getColumnLabel($column), $columns), $rows);
	}

	// CSV for Excel and RFC 4180 readers alike: UTF-8 with BOM, semicolons, no backslash escape and no formulas run from $rows.
	// $reversible marks every value that restoreFormula() reverts, for files that declare this format.
	public static function writeCsvRows($stream, array $header, iterable $rows, bool $reversible = false): void
	{
		fwrite($stream, "\xEF\xBB\xBF");
		fputcsv($stream, $header, ';', '"', '');

		foreach($rows as $row) {
			fputcsv($stream, array_map(fn($value) => self::neutralizeFormula((string)($value ?? ''), $reversible), $row), ';', '"', '');
		}
	}

	protected function getExportValue($item, array $column)
	{
		if(is_callable($column['export_callback'] ?? null)) {
			return call_user_func($column['export_callback'], $item, $column, $this);
		}

		$type = $column['type'] ?? 'text';

		if($type === 'state_badge') {
			$value = (string)$this->getDisplayValue($item, $column);
			$options = (array)$this->getOption($column['option_key'] ?? '', []);
			return isset($options[$value]) ? $this->translate($options[$value]) : $value;
		}

		if(in_array($type, ['contact', 'address', 'delivery', 'payment'], true)) {
			$fields = $column['fields'] ?? [];

			if($type === 'contact') $fields = ['contactid', 'billingname1', 'billingname2'];
			if($type === 'delivery') $fields = [$column['deliverystatus_field'] ?? 'deliverystatus', $column['deliverydate_field'] ?? 'deliverydate'];
			if($type === 'payment') $fields = [$column['paymentstatus_field'] ?? 'paymentstatus', $column['total_field'] ?? 'total'];

			$values = [];

			foreach($fields as $field) {
				$value = $this->getFieldValue($item, $field);
				if($value !== null && $value !== '') $values[] = $value;
			}

			return implode(', ', $values);
		}

		return $this->getDisplayValue($item, $column);
	}

	protected function escapeCsvValue($value): string
	{
		if(is_array($value)) $value = implode(', ', array_map('strval', $value));

		return self::neutralizeFormula((string)($value ?? ''));
	}

	// A text that a spreadsheet would run as a formula starts with an apostrophe; numbers stay as they are. With $reversible a
	// text that starts with an apostrophe gets one more, so that restoreFormula() gives back every value exactly.
	public static function neutralizeFormula(string $value, bool $reversible = false): string
	{
		if(($reversible && str_starts_with($value, "'")) || (preg_match('/^[\x00-\x20]*[=+\-@]/', $value) && !is_numeric(trim($value)) && !preg_match('/^-?\d+(?:,\d+)?$/D', trim($value)))) {
			return "'".$value;
		}

		return $value;
	}

	// The value of neutralizeFormula($value, true); only for files that declare that they were written so.
	public static function restoreFormula(string $value): string
	{
		return str_starts_with($value, "'") ? substr($value, 1) : $value;
	}

	public function render()
	{
		if (!$this->view) {
			throw new RuntimeException('DEEC_List requires a view instance.');
		}

		return (string)$this->view->partial($this->partial, null, ['table' => $this]);
	}

	public function getHeaderColspan()
	{
		$colspan = count($this->getColumns());

		if ($this->isSelectable()) {
			$colspan++;
		}

		return $colspan > 0 ? $colspan : 1;
	}

	public function getColumnLabel(array $column)
	{
		$label = isset($column['label']) ? (string)$column['label'] : '';

		if ($label === '') {
			return '';
		}

		return $this->translate($label);
	}

	public function getColumnDataLabel(array $column)
	{
		$key = isset($column['data_label']) ? (string)$column['data_label'] : '';

		if ($key === '') {
			$key = isset($column['label']) ? (string)$column['label'] : '';
		}

		if ($key === '') {
			return '';
		}

		return $this->translate($key);
	}

	public function getRowClass($item)
	{
		$classes = ['dw-row'];

		foreach ($this->getColumns() as $column) {
			if (($column['type'] ?? '') !== 'state_badge') {
				continue;
			}

			$field = (string)($column['field'] ?? 'state');
			$value = (string)$this->getFieldValue($item, $field, '');
			$stateMap = isset($column['state_map']) && is_array($column['state_map']) ? $column['state_map'] : [];

			if (isset($stateMap[$value])) {
				$classes[] = 'dw-row--' . $this->sanitizeStateClass($stateMap[$value]);
			}
		}

		$callback = $this->getRowClassCallback();

		if (is_callable($callback)) {
			$extraClass = trim((string)call_user_func($callback, $item, $this));
			if ($extraClass !== '') {
				$classes[] = $extraClass;
			}
		}

		return implode(' ', array_unique($classes));
	}

	protected function sanitizeStateClass(string $value): string
	{
		$value = strtolower(trim($value));
		$value = preg_replace('/[^a-z0-9_-]+/', '-', $value);
		$value = trim($value, '-');

		return $value !== '' ? $value : 'default';
	}

	// The column type class lets the shared list CSS size and align cells by their content (UI5).
	public function getCellClass(array $column)
	{
		$type = str_replace('_', '-', $this->sanitizeStateClass((string)($column['type'] ?? 'text')));
		return trim((string)($column['class'] ?? '') . ' dw-col--' . $type);
	}

	public function getFieldValue($item, $field, $default = null)
	{
		$field = (string)$field;

		if ($field === '') {
			return $default;
		}

		if (is_array($item) && array_key_exists($field, $item)) {
			return $item[$field];
		}

		if (is_object($item) && isset($item->$field)) {
			return $item->$field;
		}

		return $default;
	}

	public function getDisplayValue($item, array $column)
	{
		$field = isset($column['field']) ? $column['field'] : '';
		$value = $this->getFieldValue($item, $field);

		if (($value === null || $value === '') && !empty($column['fallback_field'])) {
			$value = $this->getFieldValue($item, $column['fallback_field']);
		}

		return $value;
	}

	public function renderCell($item, array $column)
	{
		$type = isset($column['type']) ? (string)$column['type'] : 'text';

		switch ($type) {
			case 'link':
				return $this->renderLinkCell($item, $column);
			case 'contact':
				return $this->renderContactCell($item, $column);
			case 'address':
				return $this->renderAddressCell($item, $column);
			case 'delivery':
				return $this->renderDeliveryCell($item, $column);
			case 'payment':
				return $this->renderPaymentCell($item, $column);
			case 'editable_note':
				return $this->renderEditableNoteCell($item, $column);
			case 'date':
				return $this->renderDateCell($item, $column);
			case 'state_badge':
				return $this->renderStateBadgeCell($item, $column);
			case 'pin':
				return $this->renderPinCell($item, $column);
			case 'actions':
				return $this->renderActionsCell($item, $column);
			case 'currency':
				return $this->renderCurrencyCell($item, $column);
			case 'callback':
				return $this->renderCallbackCell($item, $column);
			case 'number':
			case 'text':
			default:
				return $this->renderTextCell($item, $column);
		}
	}

	public function renderSelectCheckbox($item): string
	{
		$id = (string)$this->getFieldValue($item, 'id', '');

		if ($id === '') {
			return '';
		}

		return '<input type="checkbox"'
			. ' class="dw-select-id check-id"'
			. ' name="ids[]"'
			. ' value="' . $this->escapeAttr($id) . '"'
			. ' data-select-id="' . $this->escapeAttr($id) . '"'
			. ' aria-label="' . $this->escapeAttr($this->selectLabel($item)) . '">';
	}

	public function renderSelectAllCheckbox(): string
	{
		return '<input type="checkbox"'
			. ' class="checkall"'
			. ' aria-label="' . $this->escapeAttr($this->translate('TOOLBAR_SELECT_ALL')) . '">';
	}

	// Screen readers name the row a check box selects by its title, or its name for contacts.
	protected function selectLabel($item): string
	{
		$name = trim((string)$this->getFieldValue($item, 'title', '')) ?: trim((string)$this->getFieldValue($item, 'name1', ''));
		return $this->translate('TOOLBAR_SELECT') . ($name !== '' ? ': ' . $name : '');
	}

	protected function renderTextCell($item, array $column)
	{
		$value = $this->getDisplayValue($item, $column);

		if (is_array($value)) {
			return $this->renderArrayValue($value);
		}

		return $this->escape((string)$value);
	}

	protected function renderArrayValue(array $values): string
	{
		$html = [];

		foreach ($values as $value) {
			$value = trim((string)$value);

			if ($value === '') {
				continue;
			}

			$html[] = '<div class="dw-list-value">' . $this->escape($value) . '</div>';
		}

		return implode('', $html);
	}

	protected function renderLinkCell($item, array $column)
	{
		$value = $this->getDisplayValue($item, $column);

		if (!empty($column['empty_hide']) && ($value === null || $value === '')) {
			return '';
		}

		$label = $this->escape((string)$value);

		if ($this->getContext('action') === 'select') {
			return $label;
		}

		$url = $this->buildUrl($item, $column['url'] ?? []);

		return '<a href="' . $this->escapeAttr($url) . '">' . $label . '</a>';
	}

	protected function renderContactCell($item, array $column)
	{
		$contactId = $this->getFieldValue($item, 'contactid');

		if (!$contactId) {
			return '';
		}

		$url = $this->buildUrl($item, $column['url'] ?? []);
		$parts = [];
		$parts[] = '<div>' . $this->escape((string)$contactId) . '</div>';
		$parts[] = '<div>' . $this->escape((string)$this->getFieldValue($item, 'billingname1')) . '</div>';

		$billingName2 = $this->getFieldValue($item, 'billingname2');
		if ($billingName2 !== null && $billingName2 !== '') {
			$parts[] = '<div>' . $this->escape((string)$billingName2) . '</div>';
		}

		return '<a href="' . $this->escapeAttr($url) . '">' . implode('', $parts) . '</a>';
	}

	protected function renderAddressCell($item, array $column)
	{
		$fields = isset($column['fields']) && is_array($column['fields']) ? $column['fields'] : [];
		$lines = [];

		foreach ($fields as $field) {
			$value = $this->getFieldValue($item, $field);
			if ($value === null || $value === '') {
				continue;
			}
			$lines[] = '<div>' . $this->escape((string)$value) . '</div>';
		}

		return implode('', $lines);
	}

	protected function renderDeliveryCell($item, array $column)
	{
		$parts = [];

		$statusColumn = $column;
		$statusColumn['type'] = 'state_badge';
		$statusColumn['field'] = $column['deliverystatus_field'] ?? 'deliverystatus';
		$statusColumn['option_key'] = $column['option_key'] ?? 'deliverystatus';

		$parts[] = $this->renderStateBadgeCell($item, $statusColumn);

		$dateColumn = $column;
		$dateColumn['type'] = 'date';
		$dateColumn['field'] = $column['deliverydate_field'] ?? 'deliverydate';
		$dateColumn['format'] = $column['format'] ?? 'd.m.Y';

		$date = $this->renderDateCell($item, $dateColumn);

		if ($date !== '') {
			$date = $this->translate('PROCESSES_DELIVERY_DATE') . ': ' . $date;
		}

		$parts[] = '<div class="dw-delivery-date">' . $date . '</div>';

		return '<div class="dw-delivery-cell">' . implode('', $parts) . '</div>';
	}

	protected function renderPaymentCell($item, array $column)
	{
		$parts = [];

		$paymentColumn = $column;
		$paymentColumn['type'] = 'state_badge';
		$paymentColumn['field'] = $column['paymentstatus_field'] ?? 'paymentstatus';
		$paymentColumn['option_key'] = $column['option_key'] ?? 'paymentstatus';

		$parts[] = $this->renderStateBadgeCell($item, $paymentColumn);

		$totalColumn = $column;
		$totalColumn['type'] = 'currency';
		$totalColumn['field'] = $column['total_field'] ?? 'total';

		$total = $this->renderCurrencyCell($item, $totalColumn);

		if ($total !== '') {
			$total = $this->translate('PROCESSES_TOTAL') . ': ' . $total;
		}

		$parts[] = '<div class="dw-payment-total">' . $total . '</div>';

		return '<div class="dw-payment-cell">' . implode('', $parts) . '</div>';
	}

	protected function renderEditableNoteCell($item, array $column)
	{
		$field = isset($column['field']) ? (string)$column['field'] : 'notes';
		$editableName = isset($column['editable_name']) ? (string)$column['editable_name'] : $field;
		$value = (string)$this->getFieldValue($item, $field, '');
		$itemId = (int)$this->getFieldValue($item, 'id');
		$hasValue = $value !== '';
		$attrs = [
			'class' => 'editable dw-editable-note',
			'data-name' => $editableName,
			'data-module' => $this->getModule(),
			'data-controller' => $this->getController(),
			'data-id' => (string)$itemId,
			'data-value' => $value,
			'data-type' => 'textarea',
			// Opened by click or by Enter/Space; global.js handles both the same way.
			'tabindex' => '0',
			'role' => 'button',
		];

		if (!$hasValue) {
			$attrs['data-empty'] = 'true';
		}

		$label = $hasValue ? $value : $this->translate((string)($column['empty_label'] ?? 'TOOLBAR_NEW'));

		return '<div class="editableContainer"><pre' . $this->renderAttributes($attrs) . '>'
			. $this->escape($label)
			. '</pre></div>';
	}

	protected function renderDateCell($item, array $column)
	{
		$value = $this->getDisplayValue($item, $column);

		if (!$value) {
			return '';
		}

		$timestamp = strtotime((string)$value);
		if (!$timestamp) {
			return '';
		}

		$format = isset($column['format']) ? (string)$column['format'] : 'd.m.Y';
		return $this->escape(date($format, $timestamp));
	}

	protected function renderStateBadgeCell($item, array $column)
	{
		$field = isset($column['field']) ? (string)$column['field'] : 'state';
		$value = (string)$this->getFieldValue($item, $field, '');
		$stateLabelKey = '';
		$optionKey = isset($column['option_key']) ? (string)$column['option_key'] : '';
		$options = $optionKey !== '' ? (array)$this->getOption($optionKey, []) : [];

		if (isset($options[$value])) {
			$stateLabelKey = (string)$options[$value];
		}

		$label = $stateLabelKey !== '' ? $this->translate($stateLabelKey) : $value;

		$stateMap = isset($column['state_map']) && is_array($column['state_map']) ? $column['state_map'] : [];
		$stateClass = isset($stateMap[$value]) ? $this->sanitizeStateClass((string)$stateMap[$value]) : 'default';

		$badgeClass = 'dw-badge--' . $stateClass;
		$rowClass = 'dw-row--' . $stateClass;

		$editable = true;
		if (isset($column['editable']) && is_callable($column['editable'])) {
			$editable = (bool)call_user_func($column['editable'], $item, $column, $this);
		}

		if (!$editable) {
			return '<span class="dw-badge ' . $this->escapeAttr($badgeClass) . '">' . $this->escape($label) . '</span>';
		}

		$attrs = [
			'class' => 'editable dw-badge ' . $badgeClass,
			'data-name' => $field,
			'data-module' => $this->getModule(),
			'data-controller' => $this->getController(),
			'data-id' => (string)((int)$this->getFieldValue($item, 'id')),
			'data-value' => $value,
			'data-type' => 'select',
			'data-row-class' => $rowClass,
			'data-state-map' => json_encode($stateMap),
			'tabindex' => '0',
			'role' => 'button',
		];

		return '<div class="editableContainer"><span' . $this->renderAttributes($attrs) . '>'
			. $this->escape($label)
			. '</span></div>';
	}

	protected function renderPinCell($item, array $column)
	{
		$itemId = (int)$this->getFieldValue($item, 'id');
		$isPinned = (bool)$this->getFieldValue($item, 'pinned');
		$function = isset($column['function']) ? (string)$column['function'] : 'pin';

		// Toggle: constant name plus pressed state; the tooltip names the next action.
		return (new DEEC_Form())->renderButtonHtml(
			['text' => $this->translate('ATTACH'), 'icon' => 'pin', 'iconFormat' => 'svg', 'iconOnly' => true, 'size' => 'sm'],
			['type' => 'button', 'class' => 'dw-btn', 'onclick' => $function . '(' . $itemId . ')', 'aria-pressed' => $isPinned ? 'true' : 'false', 'title' => $this->translate($isPinned ? 'DETACH' : 'ATTACH')]
		);
	}

	protected function renderActionsCell($item, array $column)
	{
		$toolbarInline = $this->getToolbarInline();
		$elements = isset($column['elements']) && is_array($column['elements']) ? $column['elements'] : [];
		$html = [];

		foreach ($elements as $element) {
			$name = isset($element['name']) ? (string)$element['name'] : '';

			if ($name === 'delete' && DEEC_Permission::isDocument($this->getModule(), $this->getController()) && $this->isReadonly($item)) continue;

			if ($name === '') {
				continue;
			}

			$show = true;

			if (isset($element['show']) && is_callable($element['show'])) {
				$show = (bool)call_user_func($element['show'], $item, $element, $this);
			}

			if (!$show) {
				continue;
			}

			if ($toolbarInline && method_exists($toolbarInline, 'renderElement')) {
				$attrs = [
					'data-action' => $name,
					'data-id' => $this->getFieldValue($item, $element['id_field'] ?? $column['id_field'] ?? 'id'),
					'data-module' => $this->getFieldValue($item, $element['module_field'] ?? $column['module_field'] ?? '', $this->getModule()),
					'data-controller' => $this->getFieldValue($item, $element['controller_field'] ?? $column['controller_field'] ?? '', $this->getController()),
				];

				if (method_exists($toolbarInline, 'renderElementWithAttribs')) {
					$button = (string)$toolbarInline->renderElementWithAttribs($name, $attrs);
				} else {
					$button = preg_replace('/<button\b/', '<button' . $this->renderAttributes($attrs), (string)$toolbarInline->renderElement($name), 1);
				}

				$html[] = $button;
			}
		}

		return '<div class="dw-row-actions">' . implode('', $html) . '</div>';
	}

	protected function renderCurrencyCell($item, array $column)
	{
		$field = isset($column['field']) ? (string)$column['field'] : (string)($column['name'] ?? '');
		$value = $this->getFieldValue($item, $field);

		if ($value === null || $value === '') return '';

		$currencyCode = $this->getFieldValue($item, $column['currency_field'] ?? 'currency');
		$html = $this->renderCurrencyValue($value, (string)$currencyCode);

		if (!empty($column['secondary_field'])) {
			$secondaryValue = $this->getFieldValue($item, $column['secondary_field']);

			if ($secondaryValue !== null && $secondaryValue !== '') {
				$html .= '<br>(' . $this->renderCurrencyValue($secondaryValue, (string)$currencyCode) . ')';
			}
		}

		return $html;
	}

	// The format is set on a copy of the currency of the request, so that no row or later output takes over the currency of
	// another row.
	public function renderCurrencyValue($value, string $currencyCode = ''): string
	{
		$currencyHelper = Zend_Controller_Action_HelperBroker::getStaticHelper('Currency');
		$currency = clone $currencyHelper->getCurrency();

		if ($currencyCode) {
			$currency = $currencyHelper->setCurrency($currency, $currencyCode, 'USE_SYMBOL');
		}

		return $this->escape($currency->toCurrency($value));
	}

	protected function renderCallbackCell($item, array $column)
	{
		if (empty($column['callback']) || !is_callable($column['callback'])) {
			return '';
		}

		return (string)call_user_func($column['callback'], $item, $column, $this);
	}

	public function buildUrl($item, $config)
	{
		if (is_string($config) && $config !== '') {
			return $this->replacePlaceholders($config, $item);
		}

		if (!is_array($config) || !$this->view) {
			return '#';
		}

		$module = isset($config['module']) ? (string)$config['module'] : $this->getModule();
		$controller = isset($config['controller']) ? (string)$config['controller'] : $this->getController();
		$action = isset($config['action']) ? (string)$config['action'] : 'index';
		$idField = isset($config['id_field']) ? (string)$config['id_field'] : 'id';
		$id = $this->getFieldValue($item, $idField);

		$params = [
			'module' => $module,
			'controller' => $controller,
			'action' => $action,
		];

		if (isset($config['module_field'])) {
			$params['module'] = (string)$this->getFieldValue($item, $config['module_field'], $module);
		}

		if (isset($config['controller_field'])) {
			$params['controller'] = (string)$this->getFieldValue($item, $config['controller_field'], $controller);
		}

		if ($id !== null && $id !== '') {
			$params['id'] = $id;
		}

		return (string)$this->view->url($params);
	}

	protected function replacePlaceholders($template, $item)
	{
		return preg_replace_callback('/\{([a-zA-Z0-9_]+)\}/', function ($matches) use ($item) {
			$value = $this->getFieldValue($item, $matches[1], '');
			return rawurlencode((string)$value);
		}, (string)$template);
	}

	public function renderAttributes(array $attributes)
	{
		$parts = [];

		foreach ($attributes as $key => $value) {
			$key = (string)$key;

			if ($key === '' || $value === null) {
				continue;
			}

			$parts[] = ' ' . $this->escapeAttr($key) . '="' . $this->escapeAttr((string)$value) . '"';
		}

		return implode('', $parts);
	}

	public function escape($value)
	{
		return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
	}

	public function escapeAttr($value)
	{
		return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
	}
}
