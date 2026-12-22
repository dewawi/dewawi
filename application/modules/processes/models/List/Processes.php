<?php

class Processes_Model_List_Processes extends DEEC_List
{
	// Next steps of the processes of the page (Processes_Service_NextSteps), read once on first use.
	private ?array $nextSteps = null;

	protected function buildColumns()
	{
		return [
			[
				'name' => 'id',
				'label' => 'PROCESSES_PROCESS_ID',
				'type' => 'link',
				'class' => 'dw-col-id',
				'empty_hide' => true,
			],
			[
				'name' => 'title',
				'label' => 'PROCESSES_TITLE',
				'type' => 'link',
				'fallback_field' => 'id',
			],
			[
				'name' => 'contact',
				'label' => 'PROCESSES_CONTACT',
				'type' => 'contact',
				'url' => [
					'module' => 'contacts',
					'controller' => 'contact',
					'action' => 'edit',
					'id_field' => 'cid',
				],
			],
			[
				'name' => 'nextstep',
				'label' => 'PROCESSES_NEXT_STEP',
				'type' => 'callback',
				'class' => 'dw-col-monitoring dw-col-next-step',
				'callback' => fn($item, $column, $list) => $list->renderNextStep($item),
				'export_callback' => fn($item, $column, $list) => $list->nextStepText($item),
			],
			[
				'name' => 'notes',
				'label' => 'PROCESSES_NOTES',
				'type' => 'editable_note',
				'class' => 'dw-col-notes-wide',
				'empty_label' => 'TOOLBAR_NEW',
			],
			[
				'name' => 'delivery',
				'label' => 'PROCESSES_DELIVERY',
				'type' => 'delivery',
				'class' => 'dw-col-delivery',
				'option_key' => 'deliverystatus',
				'format' => 'd.m.Y',
				'editable' => function ($item, $element, $list) {
					return !$list->isReadonly($item);
				},
				'state_map' => [
					'deliveryIsWaiting' => 'warning',
					'partialDelivered' => 'info',
					'deliveryCompleted' => 'completed',
				],
			],
			[
				'name' => 'payment',
				'label' => 'PROCESSES_PAYMENT',
				'type' => 'payment',
				'class' => 'dw-col-payment',
				'option_key' => 'paymentstatus',
				'summary' => [
					'type' => 'sum',
					'field' => 'total',
					'currency_field' => 'currency',
				],
				'editable' => function ($item, $element, $list) {
					return !$list->isReadonly($item);
				},
				'state_map' => [
					'waitingForPayment' => 'warning',
					'prepaymentReceived' => 'info',
					'paymentCompleted' => 'completed',
				],
			],
			[
				'name' => 'state',
				'label' => 'PROCESSES_STATE',
				'type' => 'state_badge',
				'option_key' => 'states',
				'class' => 'dw-col-state state',
				'editable' => function ($item, $element, $list) {
					return !$list->isReadonly($item);
				},
				'state_map' => [
					'100' => 'created',
					'101' => 'in-process',
					'102' => 'check',
					'103' => 'delete',
					'104' => 'released',
					'105' => 'completed',
					'106' => 'cancelled',
				],
			],
			[
				'name' => 'pin',
				'label' => '',
				'type' => 'pin',
			],
			[
				'name' => 'actions',
				'label' => '',
				'type' => 'actions',
				'elements' => [
					[
						'name' => 'view',
						'show' => function ($item, $element, $list) {
							return $list->isReadonly($item);
						},
					],
					[
						'name' => 'edit',
						'show' => function ($item, $element, $list) {
							return !$list->isReadonly($item);
						},
					],
					['name' => 'copy'],
					['name' => 'delete'],
					['name' => 'pdf'],
				],
			],
		];
	}

	// The open task of the process due first, as a monitoring cell (css/ui.css): its title as link, overdue or due today
	// marked, its day and the number of more.
	public function renderNextStep($item): string
	{
		$step = $this->nextStep($item);
		if (!$step) return '';
		$task = $step['task'];
		$url = $this->getView()->url(['module' => 'tasks', 'controller' => 'task', 'action' => $task['action'], 'id' => $task['id']], 'default', true);
		$title = trim($task['title']) !== '' ? $task['title'] : $this->translate('DOCUMENT_CONTEXT_TASK') . ' ' . $task['id'];
		$badge = ['overdue' => ['cancelled', 'DOCUMENT_CONTEXT_OVERDUE'], 'today' => ['warning', 'DOCUMENT_CONTEXT_DUE_TODAY']][$task['due']] ?? null;
		$meta = array_filter([$task['due'] === 'undated' ? '' : DateTimeImmutable::createFromFormat('!Y-m-d', $task['duedate'])->format('d.m.Y'),
			$step['more'] > 0 ? sprintf($this->translate('DOCUMENT_CONTEXT_MORE_TASKS'), $step['more']) : '']);
		return '<div class="dw-monitoring"><div class="dw-monitoring__status">'
			. ($this->getContext('action') === 'select' ? $this->escape($title) : '<a class="dw-monitoring__title" href="' . $this->escapeAttr($url) . '">' . $this->escape($title) . '</a>')
			. ($badge ? ' <span class="dw-badge dw-badge--' . $badge[0] . '">' . $this->escape($this->translate($badge[1])) . '</span>' : '') . '</div>'
			. ($meta ? '<div class="dw-monitoring__facts">' . $this->escape(implode(' · ', $meta)) . '</div>' : '') . '</div>';
	}

	public function nextStepText($item): string
	{
		$step = $this->nextStep($item);
		if (!$step) return '';
		return trim($step['task']['title'] . ($step['task']['due'] === 'undated' ? '' : ' (' . $step['task']['duedate'] . ')'));
	}

	private function nextStep($item): ?array
	{
		if ($this->nextSteps === null) {
			// A rowset is read through toArray(): iterating it here would move the iterator the list itself renders with.
			$items = $this->getItems() ?: [];
			$rows = [];
			foreach (is_object($items) && method_exists($items, 'toArray') ? $items->toArray() : $items as $row) {
				$row = is_array($row) ? $row : (method_exists($row, 'toArray') ? $row->toArray() : get_object_vars($row));
				if ((int)($row['id'] ?? 0) > 0) $rows[] = $row;
			}
			$this->nextSteps = (new Processes_Service_NextSteps())->forProcesses($rows);
		}
		return $this->nextSteps[(int)$this->getFieldValue($item, 'id', 0)] ?? null;
	}
}
