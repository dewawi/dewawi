<?php

// Upload, preview and confirmation of the product import pages: the Excel workbook ($area null) or the CSV file of one area.
// Both run through the workbook import; nothing is written before the confirmed preview. The calling route supplies ACL checks.
class Items_Service_ImportPage
{
	private Zend_Controller_Action $controller;
	private ?string $area;

	public function __construct(Zend_Controller_Action $controller, ?string $area = null)
	{
		if($area !== null && !isset(Items_Service_ExcelImport::REQUIRED[$area])) throw new InvalidArgumentException('Unknown import area');
		$this->controller = $controller;
		$this->area = $area;
	}

	public function run(): void
	{
		$this->step();
		// The latest imports of the tenant, also right after this one; none after a failed import (possibly of the database).
		$view = $this->controller->view;
		if($view->importError === 'ITEMS_EXCEL_FAILED') return;
		$items = new Items_Model_DbTable_Item();
		$view->importLog = (new Items_Service_ImportLog($items->getAdapter(), $items->getClientId()))->recent((int)Zend_Registry::get('Client')['id']);
	}

	private function step(): void
	{
		$view = $this->controller->view;
		$view->importArea = $this->area;
		$view->form = $form = $this->area === null ? new Items_Form_WorkbookImport() : new Items_Form_Import();
		$form->file->setLabel($view->translate('FILE'));
		$form->submit->setLabel($view->translate('ITEMS_EXCEL_PREVIEW'))->setAttrib('class', 'dw-btn');
		$upload = new Items_Service_WorkbookUpload((string)$this->area);
		$request = $this->controller->getRequest();
		if(!$request->isPost()) return;
		$data = $request->getPost();
		$step = $data['step'] ?? 'upload';
		if($step !== 'upload') {
			$form->removeElement('file');
			foreach(['separator', 'delimiter'] as $name) if($form->getElement($name)) $form->getElement($name)->setRequired(false);
		}
		if(!$form->isValid($data)) { $form->populate($data); return; }
		$reports = new Items_Service_ImportReport($this->controller);
		$reports->clear();
		try {
			if($step === 'cancel') { $upload->clear(); return; }
			if(!in_array($step, ['upload', 'preview', 'confirm'], true)) throw new InvalidArgumentException('ITEMS_EXCEL_EXPIRED');
			if($step === 'upload') $upload->store($form->upload() + ($this->area === null ? [] : ['area' => $this->area, 'separator' => $data['separator'] === 'semicolon' ? ';' : ',', 'enclosure' => $data['delimiter'] === 'single' ? "'" : '"']));
			$confirmed = $step === 'confirm' ? $upload->confirmation(is_string($data['confirmation'] ?? null) ? $data['confirmation'] : '') : null;
			// Confirmation re-reads exactly the reviewed areas; posted selections never widen or change them.
			$selection = $confirmed ? Items_Service_ExcelImport::selection($confirmed['mapping']) : ($step === 'preview' && is_array($data['mapping'] ?? null) ? $data['mapping'] : []);
			$workbook = $upload->read($selection, [Items_Service_WorkbookImport::class, 'known']);
			$view->workbook = $workbook;
			$view->mapping = $mapping = (new Items_Service_ExcelImport())->mapping($workbook);
			if($step === 'confirm') {
				if($mapping !== $confirmed['mapping']) throw new InvalidArgumentException('ITEMS_EXCEL_CHANGED');
				$result = (new Items_Service_WorkbookImport())->process($workbook, $confirmed['mapping'], $confirmed['fingerprint'], (array)($confirmed['clear'] ?? []), !empty($confirmed['existing']), (array)($confirmed['modes'] ?? []));
				$view->workbookResult = $result['summary'];
				$view->workbookUnplaced = $result['unplaced'] ?? [];
				$view->workbook = null;
				$upload->clear();
			} else {
				$upload->invalidate();
				if(!Items_Service_ExcelImport::resolved($workbook['areas'])) return;
				// Empty cells keep stored values, lists are added to and unknown SKUs are allowed unless chosen otherwise for this preview.
				$view->workbookExisting = $step === 'preview' && ($data['existing'] ?? '') === '1';
				$chosen = static fn(string $name): array => $step === 'preview' && is_array($data[$name] ?? null) ? $data[$name] : [];
				$result = (new Items_Service_WorkbookImport())->process($workbook, $mapping, null, $chosen('clear'), $view->workbookExisting, $chosen('modes'));
				$upload->preview($mapping, $result);
				$view->workbookPreview = $result['summary'];
				$view->workbookRounded = $result['rounded'];
				$view->workbookChanges = $result['changes'];
				$view->workbookNotices = $result['notices'];
				$view->workbookClear = $result['clear'];
				$view->workbookModes = $result['modes'];
				$view->workbookFormulas = $result['formulas'];
				$view->workbookRetained = $result['retained'];
				$view->workbookSimilar = $result['similar'];
				$view->workbookLiteral = $result['literal'];
				$view->workbookAi = $result['ai'];
				$view->workbookPublications = $result['publications'];
				$view->confirmation = $upload->nonce();
			}
		} catch(Items_Service_ImportValidation $e) {
			$upload->invalidate();
			$reports->show($e);
		} catch(InvalidArgumentException | DomainException $e) {
			$upload->invalidate();
			$view->importError = $e->getMessage();
		} catch(Throwable $e) {
			$upload->invalidate();
			error_log('Product import failed: '.$e->getMessage());
			$view->importError = 'ITEMS_EXCEL_FAILED';
		}
	}
}
