<?php

// Upload, preview, confirmation and withdrawal of manufacturer price lists on the import page. Nothing is written before the
// confirmed preview; the calling route supplies the ACL check for item imports, this page the right for purchase prices.
class Items_Service_PriceListPage
{
	private Zend_Controller_Action $controller;

	public function __construct(Zend_Controller_Action $controller) { $this->controller = $controller; }

	public function run(): void
	{
		$view = $this->controller->view;
		$view->priceListPage = true;
		if(!Items_Service_PriceList::allowed()) { $view->importError = 'MESSAGES_ACCESS_DENIED'; return; }
		$service = new Items_Service_PriceList();
		$view->form = $form = new Items_Form_PriceList();
		$form->file->setLabel($view->translate('FILE'));
		$form->manufacturerid->setMultiOptions(['' => $view->translate('ITEMS_PRICELIST_SELECT')] + $service->manufacturers());
		$currencies = $service->currencies();
		$form->currency->setMultiOptions(array_combine($currencies, $currencies));
		$upload = new Items_Service_WorkbookUpload('pricelist');
		$request = $this->controller->getRequest();
		try {
			if($request->isPost()) $this->post($request->getPost(), $form, $upload, $service);
			// A recurring list starts from the header of the earlier one; the user checks version and price date.
			elseif($from = filter_var($request->getQuery('from'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]])) {
				$form->populate($next = $service->next($from));
				$view->priceListNext = $next['title'];
			}
			// The manufacturer named by the link of its documents is chosen if it is one of the tenant's (KO VM-145).
			elseif(isset($service->manufacturers()[$id = (int)$request->getQuery('manufacturerid')])) $form->manufacturerid->setValue($id);
		} catch(Items_Service_ImportValidation $e) {
			$upload->invalidate();
			(new Items_Service_ImportReport($this->controller))->show($e);
		} catch(InvalidArgumentException | DomainException $e) {
			$upload->invalidate();
			$view->importError = $e->getMessage();
		} catch(Throwable $e) {
			$upload->invalidate();
			error_log('Price list import failed: '.$e->getMessage());
			$view->importError = 'ITEMS_EXCEL_FAILED';
		}
		$view->priceLists = $service->lists();
	}

	private function post(array $data, Items_Form_PriceList $form, Items_Service_WorkbookUpload $upload, Items_Service_PriceList $service): void
	{
		$view = $this->controller->view;
		$step = $data['step'] ?? 'upload';
		if($step !== 'upload') {
			// Later steps carry only the token; the header was checked with the upload and stays with it.
			if(!$form->import_csrf->isValid($data['import_csrf'] ?? null)) throw new InvalidArgumentException('ITEMS_EXCEL_EXPIRED');
		} elseif(!$form->isValid($data)) { $form->populate($data); return; }
		(new Items_Service_ImportReport($this->controller))->clear();
		if($step === 'cancel') { $upload->clear(); return; }
		if($step === 'withdraw') {
			$service->withdraw((int)filter_var($data['pricelist'] ?? 0, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'default' => 0]]));
			$upload->clear();
			$view->priceListWithdrawn = true;
			return;
		}
		if(!in_array($step, ['upload', 'confirm'], true)) throw new InvalidArgumentException('ITEMS_EXCEL_EXPIRED');
		if($step === 'upload') {
			$header = $service->header($data);
			$upload->store($form->upload() + ['area' => 'pricelist', 'separator' => $data['separator'] === 'semicolon' ? ';' : ',', 'enclosure' => $data['delimiter'] === 'single' ? "'" : '"', 'header' => $header]);
		}
		$confirmed = $step === 'confirm' ? $upload->confirmation(is_string($data['confirmation'] ?? null) ? $data['confirmation'] : '') : null;
		[$rows, $errors, $source, $view->priceListWarnings, $view->priceListColumns] = $this->rows($upload);
		$header = $source['header'];
		$view->priceListHeader = $header + ['manufacturer' => $service->manufacturers()[$header['manufacturerid']] ?? '', 'filename' => $source['name']];
		if($confirmed) {
			$view->priceListResult = $service->save($rows, $header, $source['sha256'], $source['name'], $confirmed['fingerprint']);
			$upload->clear();
			return;
		}
		$upload->invalidate();
		$preview = $service->preview($rows, $header, $source['sha256'], $errors);
		$upload->preview([], ['fingerprint' => $preview['fingerprint']]);
		$view->priceListPreview = $preview;
		$view->confirmation = $upload->nonce();
	}

	// The price sheet of the stored upload with the errors of unreadable cells and the columns read under a usual name; the
	// file's own SHA-256 identifies it.
	private function rows(Items_Service_WorkbookUpload $upload): array
	{
		$reader = Items_Service_PriceList::reader();
		$workbook = $upload->read([], [Items_Service_PriceList::class, 'known'], $reader);
		$sheet = $reader->mapping($workbook)['pricelist'] ?? '';
		if($sheet === '') throw new InvalidArgumentException('ITEMS_PRICELIST_SHEET');
		$rows = $reader->rows($workbook, ['pricelist' => $sheet])['pricelist'];
		$source = $upload->source();
		if(!isset($source['header'])) throw new InvalidArgumentException('ITEMS_EXCEL_EXPIRED');
		return [$rows, $workbook['sheets'][$sheet]['errors'] ?? [], $source, $workbook['warnings'] ?? [], $workbook['sheets'][$sheet]['renamed'] ?? []];
	}
}
