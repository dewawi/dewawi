<?php

class Sales_Model_List_Quotes extends DEEC_List
{
	protected function buildColumns()
	{
		return [
			[
				'name' => 'quoteid',
				'label' => 'QUOTES_QUOTE_ID',
				'type' => 'link',
				'class' => 'dw-col-id',
				'empty_hide' => true,
			],
			[
				'name' => 'title',
				'label' => 'QUOTES_TITLE',
				'type' => 'link',
				'fallback_field' => 'id',
			],
			[
				'name' => 'contact',
				'label' => 'QUOTES_CONTACT',
				'type' => 'contact',
				'url' => [
					'module' => 'contacts',
					'controller' => 'contact',
					'action' => 'edit',
					'id_field' => 'cid',
				],
			],
			[
				'name' => 'billing_address',
				'label' => 'QUOTES_BILLING_ADDRESS',
				'type' => 'address',
				'fields' => [
					'billingstreet',
					'billingpostcode',
					'billingcity',
				],
			],
			[
				'name' => 'notes',
				'label' => 'QUOTES_NOTES',
				'type' => 'editable_note',
				'empty_label' => 'TOOLBAR_NEW',
			],
			[
				'name' => 'quotedate',
				'label' => 'QUOTES_QUOTE_DATE',
				'type' => 'date',
				'format' => 'd.m.Y',
			],
			[
				'name' => 'total',
				'label' => 'QUOTES_TOTAL',
				'type' => 'currency',
				'secondary_field' => 'subtotal',
				'summary' => 'sum',
				'summary_currency_field' => 'currency',
			],
			[
				'name' => 'monitoring',
				'label' => 'QUOTES_MONITORING',
				'type' => 'callback',
				'class' => 'dw-col-monitoring',
				'callback' => function ($item, $column, $list) {
					return $this->renderMonitoringCell($item);
				},
			],
			[
				'name' => 'state',
				'label' => 'QUOTES_STATE',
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
					[
						'name' => 'cancel',
						'show' => function ($item, $element, $list) {
							return $list->isCancellable($item);
						},
					],
					['name' => 'delete'],
					['name' => 'pdf'],
				],
			],
		];
	}

	/**
	 * Monitoring cell: one status badge with its date, the next step, the essential details, further facts and
	 * direct links. State, priority and next action come from Sales_Service_QuoteMonitoring; this only presents them.
	 */
	private function renderMonitoringCell($item): string
	{
		$status = (string)$this->getFieldValue($item, 'monitoring_status', '');
		if($status === '') return '';
		if($status === 'draft') return $this->monitoring([$this->status('QUOTES_MONITORING_DRAFT', 'default')]);
		if($status === 'cancelled') return $this->monitoring([$this->status('QUOTES_MONITORING_CANCELLED', 'default')]);

		$followupDate = $this->formatMonitoringDate($this->getFieldValue($item, 'monitoring_followup_date'));
		$followup = $followupDate === '' ? null : [
			'future' => ['QUOTES_MONITORING_FOLLOWUP_NOT_DUE', 'info'],
			'today' => ['QUOTES_MONITORING_FOLLOWUP_TODAY', 'warning'],
			'overdue' => ['QUOTES_MONITORING_FOLLOWUP_OVERDUE', 'cancelled'],
		][(string)$this->getFieldValue($item, 'monitoring_followup_state')];
		$followupText = $followupDate !== '' ? $this->translate('QUOTES_MONITORING_FOLLOWUP_DATE', [$followupDate]) : '';
		$task = $this->getMonitoringTask($item, $status);
		$feedback = (bool)$this->getFieldValue($item, 'monitoring_feedback_id', 0);
		$responded = $feedback && $this->getFieldValue($item, 'monitoring_feedback_responded');
		$open = $feedback && $this->getFieldValue($item, 'monitoring_feedback_has_open', false);
		$response = $responded ? $this->getResponse($item) : null;
		$action = (string)$this->getFieldValue($item, 'monitoring_action', '');
		$lastsent = $this->formatMonitoringDate($this->getFieldValue($item, 'monitoring_lastsent'));
		$lines = [];
		$facts = [];

		// Primary status and its details; information shown here is not repeated below.
		if($status === 'continued' || $status === 'followup_draft') {
			$lines[] = $status === 'continued'
				? $this->status('QUOTES_MONITORING_CONTINUED', 'completed')
				: $this->status('QUOTES_MONITORING_REVIEW_FOLLOWUP', 'warning');
			$lines[] = $this->line('details', $this->renderFollowups($item));
		} elseif($status === 'feedback_response') {
			$tone = $response['tone'];
			if($action === 'review_task') $tone = 'warning';
			$lines[] = $this->status($response['label'], $tone);
			// Awaiting a decision is what the response itself says; every other next step is shown.
			$actionKey = [
				'next_step' => 'QUOTES_MONITORING_NEXT_STEP',
				'contact' => 'QUOTES_MONITORING_CONTACT',
				'review' => 'QUOTES_MONITORING_REVIEW',
				'review_decline' => 'QUOTES_MONITORING_REVIEW_DECLINE',
				'review_task' => 'QUOTES_MONITORING_REVIEW_TASK',
			][$action] ?? '';
			if($actionKey !== '') $lines[] = '<div class="dw-monitoring__action">' . $this->text($actionKey) . '</div>';
			$lines[] = $this->line('details', $response['details']);
			$response = null;
		} elseif($task && in_array($status, ['scheduled', 'scheduled_due'], true)) {
			$lines[] = $this->status($task['label'], $task['tone'], $task['due']);
			$lines[] = $this->line('details', [$task['link'], $task['responsible']]);
			$task = null;
		} elseif($status === 'not_sent') {
			$lines[] = $this->status('QUOTES_MONITORING_CHECK_SEND', 'warning');
		} elseif($followup && $followup[1] !== 'info') {
			// Sent or response requested, follow-up due: the due follow-up is the next step.
			$lines[] = $this->status($followup[0], $followup[1], $followupText);
			$followup = null;
		} elseif($status === 'feedback_open') {
			$lines[] = $this->status('QUOTES_MONITORING_FEEDBACK_OPEN', 'info', $followupText);
			$open = false;
			$followup = null;
		} else {
			// Sent, follow-up not yet due: the badge carries the sending date, the follow-up date comes next.
			$lines[] = $this->status('QUOTES_MONITORING_SENT', 'info', $lastsent);
			$lines[] = $this->line('details', [$this->escape($followupText)]);
			$lastsent = '';
			$followup = null;
		}

		// Further facts: remaining follow-up, task and response, then the sending state.
		if($followup) $facts[] = $followup[1] === 'info' ? $this->escape($followupText) : $this->flag($followup[0], $followup[1]) . ' ' . $this->escape($followupText);
		if($task) $facts = array_merge($facts, [$this->flag($task['label'], $task['tone']), $task['link'], $task['due'] !== '' ? $this->escape($task['due']) : '', $task['responsible']]);
		if($response) $facts[] = $this->flag($response['label'], 'default');
		if($open) $facts[] = $this->text('QUOTES_MONITORING_FEEDBACK_OPEN');

		if($lastsent !== '') {
			$facts[] = $this->text('QUOTES_MONITORING_SENT_AT', [$lastsent]);
		} elseif(!$this->getFieldValue($item, 'monitoring_sentcount', 0) && !in_array($status, ['continued', 'followup_draft'], true)) {
			$facts[] = $this->text('QUOTES_MONITORING_NOT_SENT');
		}
		$days = $this->getFieldValue($item, 'monitoring_open_days');
		if($days !== null && $status !== 'feedback_response' && $this->getFieldValue($item, 'monitoring_sent_days') === null) {
			$facts[] = $this->text('QUOTES_MONITORING_OPEN_DAYS', [(int)$days]);
		}
		$lines[] = $this->line('facts', $facts);

		// Direct links under the same conditions as before: request a response, read it, plan a follow-up task.
		$links = [];
		if($status === 'sent' || $followupDate !== '') $links[] = $this->renderFeedbackLink($item);
		if($responded) {
			$url = $this->getView()->url(['module' => 'sales', 'controller' => 'quote', 'action' => 'view',
				'id' => (int)$this->getFieldValue($item, 'id', 0), 'history' => 1], null, true) . '#quote-feedback-history';
			$links[] = '<a href="' . $this->escapeAttr($url) . '">' . $this->text('QUOTES_MONITORING_VIEW_RESPONSE') . '</a>';
		}
		if(in_array($status, ['sent', 'not_sent'], true) || $followupDate !== '') $links[] = $this->renderCreateTaskLink($item);
		$lines[] = $this->line('links', $links);

		return $this->monitoring($lines);
	}

	private function renderFollowups($item): array
	{
		$links = [];

		$documents = [
			[
				'controller' => 'salesorder',
				'id' => 'monitoring_salesorder_internal_id',
				'number' => 'monitoring_salesorderid',
				'label' => 'QUOTES_MONITORING_SALESORDER',
			],
			[
				'controller' => 'invoice',
				'id' => 'monitoring_invoice_internal_id',
				'number' => 'monitoring_invoiceid',
				'label' => 'QUOTES_MONITORING_INVOICE',
			],
			[
				'controller' => 'deliveryorder',
				'id' => 'monitoring_deliveryorder_internal_id',
				'number' => 'monitoring_deliveryorderid',
				'label' => 'QUOTES_MONITORING_DELIVERYORDER',
			],
		];

		foreach($documents as $document) {
			$id = (int)$this->getFieldValue($item, $document['id'], 0);
			$number = (string)$this->getFieldValue($item, $document['number'], '');

			if($id <= 0) continue;

			$url = $this->buildUrl($item, [
				'module' => 'sales',
				'controller' => $document['controller'],
				'action' => 'view',
				'id_field' => $document['id'],
			]);

			$label = $this->translate($document['label']);
			if($number !== '') $label .= ' ' . $number;

			$links[] = '<a href="' . $this->escapeAttr($url) . '">' . $this->escape($label) . '</a>';
		}

		return $links;
	}

	private function getMonitoringTask($item, string $status): ?array
	{
		$id = (int)$this->getFieldValue($item, 'monitoring_task_id', 0);
		if($id <= 0) return null;

		$dueState = (string)$this->getFieldValue($item, 'monitoring_task_due_state', 'undated');
		$tone = ['future' => 'info', 'today' => 'warning', 'overdue' => 'cancelled'][$dueState] ?? 'default';
		// After a final follow-up document the task is no longer a quote follow-up.
		$label = $status === 'continued'
			? (['today' => 'QUOTES_MONITORING_OPEN_TASK_TODAY', 'overdue' => 'QUOTES_MONITORING_OPEN_TASK_OVERDUE'][$dueState] ?? 'QUOTES_MONITORING_OPEN_TASK')
			: (['future' => 'QUOTES_MONITORING_SCHEDULED_PLANNED', 'today' => 'QUOTES_MONITORING_SCHEDULED_DUE', 'overdue' => 'QUOTES_MONITORING_SCHEDULED_OVERDUE'][$dueState] ?? 'QUOTES_MONITORING_SCHEDULED_UNDATED');

		$url = $this->getView()->url([
			'module' => 'tasks',
			'controller' => 'task',
			'action' => 'edit',
			'id' => $id,
		], null, true);

		$title = trim((string)$this->getFieldValue($item, 'monitoring_task_title', ''));
		$dueDate = $this->formatMonitoringDate($this->getFieldValue($item, 'monitoring_task_duedate'));

		$responsibleId = (int)$this->getFieldValue($item, 'monitoring_task_responsible', 0);
		$user = $this->getContext('user', []);
		$name = '';
		if($responsibleId > 0 && $responsibleId === (int)$this->getFieldValue($item, 'responsibleid', 0)) $name = trim((string)$this->getFieldValue($item, 'responsible', ''));
		if($name === '' && $responsibleId > 0 && $responsibleId === (int)($user['id'] ?? 0)) $name = trim((string)($user['name'] ?? ''));

		return [
			'label' => $label,
			'tone' => $tone,
			'due' => $dueDate !== '' ? $this->translate('QUOTES_MONITORING_TASK_DUE', [$dueDate]) : '',
			'link' => '<a class="dw-monitoring__title" href="' . $this->escapeAttr($url) . '">' . $this->escape($title !== '' ? $title : $this->translate('QUOTES_MONITORING_TASK')) . '</a>',
			'responsible' => $name !== '' ? $this->text('QUOTES_MONITORING_TASK_RESPONSIBLE', [$name]) : '',
		];
	}

	// The customer's latest answer: a short internal label, its tone and the reason and message as details.
	private function getResponse($item): array
	{
		$status = (string)$this->getFieldValue($item, 'monitoring_feedback_status', '');
		[$label, $tone] = [
			'interested' => ['QUOTES_MONITORING_RESPONSE_INTERESTED', 'completed'],
			'question' => ['QUOTES_MONITORING_RESPONSE_QUESTION', 'warning'],
			'pending' => ['QUOTES_MONITORING_RESPONSE_PENDING', 'info'],
			'declined' => ['QUOTES_MONITORING_RESPONSE_DECLINED', 'warning'],
		][$status] ?? ['QUOTES_MONITORING_FEEDBACK_RECEIVED', 'info'];

		$reason = $this->getFeedbackLabel('reasons', (string)$this->getFieldValue($item, 'monitoring_feedback_reason', ''));
		$message = trim((string)$this->getFieldValue($item, 'monitoring_feedback_message', ''));

		return [
			'label' => $label,
			'tone' => $tone,
			'details' => [
				$reason !== '' ? $this->escape($reason) : '',
				$message !== '' ? '<span class="dw-monitoring__message">' . $this->escape($this->truncate($message, 80)) . '</span>' : '',
			],
		];
	}

	private function renderCreateTaskLink($item): string
	{
		$quoteId = (int)$this->getFieldValue($item, 'quoteid', 0);
		$contactId = (int)$this->getFieldValue($item, 'cid', 0);

		$sourceId = $this->getFieldValue($item, 'monitoring_followup_date') ? (int)$this->getFieldValue($item, 'id', 0) : 0;
		if($quoteId <= 0 || ($sourceId <= 0 && $contactId <= 0)) return '';

		$params = [
			'module' => 'tasks',
			'controller' => 'task',
			'action' => 'add',
			'contactid' => $contactId,
			'quoteid' => $quoteId,
		];
		if($sourceId > 0) $params = ['module' => 'tasks', 'controller' => 'task', 'action' => 'add', 'sourcequote' => $sourceId];
		$url = $this->getView()->url($params, null, true);

		// Creating a task is a mutation: posted with the CSRF token like the other create actions.
		return '<a data-method="post" href="' . $this->escapeAttr($url) . '">' . $this->text('QUOTES_MONITORING_CREATE_TASK') . '</a>';
	}

	private function renderFeedbackLink($item): string
	{
		$id = (int)$this->getFieldValue($item, 'id', 0);
		if($id <= 0) return '';

		$url = $this->getView()->url([
			'module' => 'sales',
			'controller' => 'quote',
			'action' => 'view',
			'id' => $id,
			'feedback' => 1,
		], null, true);

		return '<a href="' . $this->escapeAttr($url) . '">' . $this->text('QUOTES_MONITORING_SEND_FEEDBACK') . '</a>';
	}

	private function getFeedbackLabel(string $group, string $value): string
	{
		if($value === '') return '';

		$config = (new DEEC_Feedback())->getTypeConfig(DEEC_Feedback::TYPE_QUOTE);
		$key = $config[$group][$value] ?? '';

		return $key !== '' ? $this->translate($key) : $value;
	}

	private function monitoring(array $lines): string
	{
		return '<div class="dw-monitoring">' . implode('', $lines) . '</div>';
	}

	// The one status badge of the cell; its date follows on the same line where the width allows.
	private function status(string $labelKey, string $tone, string $date = ''): string
	{
		$html = '<span class="dw-badge dw-badge--' . $this->escapeAttr($tone) . '">' . $this->text($labelKey) . '</span>';
		if($date !== '') $html .= '<span class="dw-monitoring__date">' . $this->escape($date) . '</span>';

		return '<div class="dw-monitoring__status">' . $html . '</div>';
	}

	// Related values (HTML) on one wrapping line; empty values are left out.
	private function line(string $type, array $items): string
	{
		$items = array_filter($items, static fn($value) => $value !== '');
		if(!$items) return '';

		return '<div class="dw-monitoring__' . $type . '"><span>' . implode('</span><span>', $items) . '</span></div>';
	}

	// Secondary state in text form: the label carries the meaning, the tone only emphasizes due and overdue items.
	private function flag(string $labelKey, string $tone): string
	{
		return '<span class="dw-monitoring__flag dw-monitoring__flag--' . $this->escapeAttr($tone) . '">' . $this->text($labelKey) . '</span>';
	}

	private function text(string $key, array $args = []): string
	{
		return $this->escape($this->translate($key, $args));
	}

	private function formatMonitoringDate($date): string
	{
		if(!$date) return '';

		$timestamp = strtotime((string)$date);

		return $timestamp ? date('d.m.Y', $timestamp) : '';
	}

	private function truncate(string $value, int $length): string
	{
		if(mb_strlen($value) <= $length) return $value;

		return rtrim(mb_substr($value, 0, $length - 3)) . '...';
	}
}
