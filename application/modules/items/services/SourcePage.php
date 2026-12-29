<?php

/**
 * The page "Herstellerunterlagen" of the item import (items/item/import?format=source): the manufacturer, its open
 * processing case, the upload of several PDFs in parts (Items_Service_SourceUpload) and the files of the case with how
 * far the background reader is. POST requests (op start, part, status, finish, cancel, files) answer JSON with codes and
 * texts only, never a path or content; the CSRF check of every POST stays with the plugin. The calling route supplies
 * the ACL check for item imports; the services check the rights of the documents and items on every request.
 */
final class Items_Service_SourcePage
{
	public function __construct(private Zend_Controller_Action $controller) {}

	public function run(): void
	{
		$view = $this->controller->view;
		$view->sourcePage = true;
		$request = $this->controller->getRequest();
		// One read file: its take-over (Items_Service_SourceTakeoverPage), also for its form steps.
		$file = (int)$request->getParam('file');
		if ($file > 0) { (new Items_Service_SourceTakeoverPage($this->controller))->run($file); return; }
		if ($request->isPost()) { $this->json($request); return; }
		if (!Items_Service_Source::allowed()) { $view->importError = 'MESSAGES_ACCESS_DENIED'; return; }
		$manufacturers = self::manufacturers();
		$manufacturer = (int)$request->getQuery('manufacturerid');
		$view->sourceManufacturers = $manufacturers;
		$view->sourceManufacturer = isset($manufacturers[$manufacturer]) ? $manufacturer : null;
		$documents = Application_Service_Documents::home();
		$view->sourceUpload = $documents && $documents->manager();
		$view->sourceLimit = Items_Service_Source::limit();
		$view->sourcePart = Items_Service_SourceUpload::PART;
		$view->sourceCase = null;
		if ($view->sourceManufacturer !== null) {
			$source = new Items_Service_Source();
			$case = $source->current($manufacturer);
			$view->sourceCase = $case ? $case + ['files' => $source->files($case['id'])] : null;
		}
	}

	// The manufacturers of the item tenant by name.
	private static function manufacturers(): array
	{
		$items = new Items_Model_DbTable_Item();
		return $items->getAdapter()->fetchPairs('SELECT id, name FROM manufacturer WHERE clientid = ? AND deleted = 0 ORDER BY ordering, name, id', [$items->getClientId()]);
	}

	private function json(Zend_Controller_Request_Http $request): void
	{
		$this->controller->getHelper('viewRenderer')->setNoRender(true);
		$this->controller->getHelper('layout')->disableLayout();
		$view = $this->controller->view;
		try {
			$answer = $this->answer($request);
			$status = 200;
		} catch (DomainException $exception) {
			$code = $exception->getMessage();
			$known = in_array($code, Items_Service_SourceUpload::CODES, true);
			$answer = ['error' => $known ? $code : 'failed', 'message' => $view->translate($known ? 'ITEMS_SOURCE_UPLOAD_' . strtoupper($code) : (str_starts_with($code, 'ITEMS_SOURCE_') || $code === 'MESSAGES_ACCESS_DENIED' ? $code : 'ITEMS_EXCEL_FAILED'))];
			$status = $code === 'forbidden' || $code === 'MESSAGES_ACCESS_DENIED' ? 403 : ($code === 'notfound' ? 404 : 422);
		}
		$this->controller->getResponse()->setHttpResponseCode($status)->setHeader('Content-Type', 'application/json; charset=utf-8', true)->setHeader('Cache-Control', 'private, no-store', true)
			->setBody(json_encode($answer, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR));
	}

	private function answer(Zend_Controller_Request_Http $request): array
	{
		$op = (string)$request->getPost('op', $request->getQuery('op', ''));
		$token = (string)($request->getHeader('X-Source-Token') ?: $request->getPost('token', ''));
		if ($op === 'files') {
			$source = new Items_Service_Source();
			$case = (int)$request->getPost('case');
			return ['html' => $this->controller->view->partial('partials/source-files.phtml', ['files' => $source->files($case)])];
		}
		if ($op === 'start') {
			$upload = new Items_Service_SourceUpload();
			$manufacturer = (int)$request->getPost('manufacturerid');
			$manufacturers = self::manufacturers();
			if (!isset($manufacturers[$manufacturer])) throw new DomainException('ITEMS_SOURCE_MANUFACTURER');
			$name = (string)$request->getPost('name');
			$size = filter_var($request->getPost('size'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
			if (!Items_Service_SourceUpload::name($name)) throw new DomainException('name');
			if ($size === false || $size > Items_Service_Source::limit()) throw new DomainException('size');
			// The first upload opens the case of the manufacturer.
			$source = new Items_Service_Source();
			$case = $source->current($manufacturer)['id'] ?? $source->create($this->controller->view->translate('ITEMS_SOURCE_CASE_TITLE', [$manufacturers[$manufacturer], (new DateTime())->format('d.m.Y')]), $manufacturer);
			return $upload->start($name, $size, $case) + ['case' => $case];
		}
		$upload = new Items_Service_SourceUpload();
		if ($op === 'part') {
			$length = $request->getServer('CONTENT_LENGTH');
			$index = filter_var($request->getHeader('X-Source-Part'), FILTER_VALIDATE_INT);
			$input = fopen('php://input', 'rb');
			try {
				return $upload->part($token, $index === false ? 0 : $index, is_numeric($length) ? (int)$length : null, $input);
			} finally {
				fclose($input);
			}
		}
		if ($op === 'status') {
			// A file refused by the background step names its reason.
			$status = $upload->status($token);
			$refused = $status['file'] === null && in_array($status['result'], Items_Service_SourceUpload::CODES, true);
			return $status + ['message' => $refused ? $this->controller->view->translate('ITEMS_SOURCE_UPLOAD_' . strtoupper($status['result'])) : null];
		}
		if ($op === 'finish') return $upload->finish($token);
		if ($op === 'cancel') { $upload->cancel($token); return ['state' => 'removed']; }
		throw new DomainException('notfound');
	}
}
