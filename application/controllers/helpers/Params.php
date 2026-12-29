<?php

class Application_Controller_Action_Helper_Params extends Zend_Controller_Action_Helper_Abstract
{
	public function getParams($toolbar, $options = [])
	{
		$request = $this->getRequest();
		$params = [];

		foreach ($toolbar->getParamElements() as $name => $element) {
			$value = $this->readValue($request, $toolbar, $name, $element);
			$value = $this->normalizeValue($value, $element);

			$params[$name] = $value;
			$toolbar->setValue($name, $value);
		}

		$params['limit'] = $request->isPost()
			? $request->getPost('limit', 25)
			: $request->getCookie('limit', 25);

		$params['page'] = $request->isPost()
			? $request->getPost('page', 1)
			: 1;

		$this->applyDateRange($params, $toolbar);
		$this->applyPagination($params);

		return $params;
	}

	protected function readValue($request, $toolbar, string $name, array $element)
	{
		$default = $toolbar->getDefault($name);

		if ($name === 'from' && empty($default)) {
			$default = date('Y-m-d', strtotime('-1 month'));
		}

		if ($name === 'to' && empty($default)) {
			$default = date('Y-m-d');
		}

		if ($request->isPost()) {
			if (($element['type'] ?? '') === 'multicheckbox') {
				return $request->getPost($name, []);
			}

			return $request->getPost($name, $default);
		}

		$params = $request->getParams();

		if (array_key_exists($name, $params)) {
			return $request->getParam($name, $default);
		}

		return $request->getCookie($name, $default);
	}

	protected function normalizeValue($value, array $element)
	{
		$type = $element['type'] ?? 'text';

		if ($type === 'multicheckbox') {
			return $this->normalizeArrayValue($value);
		}

		if (is_array($value)) {
			return array_values(array_filter($value, static function ($item) {
				return $item !== null && $item !== '';
			}));
		}

		return is_string($value) ? trim($value) : $value;
	}

	protected function normalizeArrayValue($value): array
	{
		if (is_array($value)) {
			return array_values(array_filter($value, static function ($item) {
				return $item !== null && $item !== '';
			}));
		}

		if (is_string($value) && $value !== '') {
			try {
				$decoded = Zend_Json::decode($value);

				if (is_array($decoded)) {
					return array_values(array_filter($decoded, static function ($item) {
						return $item !== null && $item !== '';
					}));
				}
			} catch (Exception $e) {
				return [$value];
			}

			return [$value];
		}

		return [];
	}

	// The from/to dates of a named period, counted from today or from the timestamp $now. Calendar months use 'first/last
	// day of', because strtotime('-1 month') overflows at month ends (31.12. would give December).
	public function getDateRange($dateRange, ?int $now = null)
	{
		$now ??= time();
		$day = static fn(string $format, string $relative = 'today'): string => date($format, strtotime($relative, $now));
		[$from, $to] = match ($dateRange) {
			'today' => [$day('Y-m-d'), $day('Y-m-d')],
			'yesterday' => [$day('Y-m-d', '-1 day'), $day('Y-m-d', '-1 day')],
			'last7days' => [$day('Y-m-d', '-7 days'), $day('Y-m-d')],
			'last14days' => [$day('Y-m-d', '-14 days'), $day('Y-m-d')],
			'last30days' => [$day('Y-m-d', '-30 days'), $day('Y-m-d')],
			'thisMonth' => [$day('Y-m-01'), $day('Y-m-t')],
			'lastMonth' => [$day('Y-m-d', 'first day of last month'), $day('Y-m-d', 'last day of last month')],
			'last12Months' => [$day('Y-m-d', 'first day of -11 months'), $day('Y-m-d')],
			'thisYear' => [$day('Y-01-01'), $day('Y-12-31')],
			'lastYear' => [$day('Y-01-01', '-1 year'), $day('Y-12-31', '-1 year')],
			default => [$day('Y-m-d', '-1 month'), $day('Y-m-d')],
		};

		return [
			'from' => $from,
			'to' => $to,
		];
	}

	protected function applyDateRange(array &$params, $toolbar): void
	{
		if (empty($params['daterange']) || $params['daterange'] === 'custom' || $params['daterange'] === 'all') {
			return;
		}

		$dateRange = $this->getDateRange($params['daterange']);

		$params['from'] = $dateRange['from'];
		$params['to'] = $dateRange['to'];

		$toolbar->setValue('from', $params['from']);
		$toolbar->setValue('to', $params['to']);
	}

	protected function applyPagination(array &$params): void
	{
		$params['page'] = isset($params['page']) ? (int)$params['page'] : 1;

		if ($params['page'] <= 0) {
			$params['page'] = 1;
		}

		$params['limit'] = isset($params['limit']) ? (int)$params['limit'] : 25;

		if ($params['limit'] <= 0) {
			$params['limit'] = 25;
		}

		if ($params['limit'] > 100) {
			$params['limit'] = 100;
		}

		$params['offset'] = ($params['page'] - 1) * $params['limit'];
	}
}
