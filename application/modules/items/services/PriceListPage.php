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
		$view->sourceLink = Items_Service_Source::allowed();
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
		if(!in_array($step, ['upload', 'confirm', 'open'], true)) throw new InvalidArgumentException('ITEMS_EXCEL_EXPIRED');
		if($step === 'upload') {
			$header = $service->header($data);
			$upload->store($form->upload() + ['area' => 'pricelist', 'separator' => $data['separator'] === 'semicolon' ? ';' : ',', 'enclosure' => $data['delimiter'] === 'single' ? "'" : '"', 'header' => $header]);
		}
		$confirmed = $step !== 'upload' ? $upload->confirmation(is_string($data['confirmation'] ?? null) ? $data['confirmation'] : '') : null;
		[$rows, $errors, $source, $view->priceListWarnings, $view->priceListColumns] = $this->rows($upload);
		$header = $source['header'];
		$view->priceListHeader = $header + ['manufacturer' => $service->manufacturers()[$header['manufacturerid']] ?? '', 'filename' => $source['name']];
		if($step === 'open') {
			// The open rows of the preview the page shows, read again without a lock; a changed state refuses them like the
			// confirmation does. Nothing is written, and the preview stays for its confirmation.
			$preview = $service->preview($rows, $header, $source['sha256'], $errors);
			if(!hash_equals($confirmed['fingerprint'], $preview['fingerprint'])) throw new InvalidArgumentException('ITEMS_EXCEL_CHANGED');
			$this->download($preview['open'], $view->priceListHeader);
			return;
		}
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

	// The open rows as a CSV file in the columns of the product import: the own item number is left to fill in, unless the
	// list named one no item has; never for an unclear row, whose import would change the item it names. The list prices are
	// read there without effect, and line and reason say why each row stayed open.
	private function download(array $open, array $header): void
	{
		$view = $this->controller->view;
		$reason = static function(array $row) use ($view): string {
			if($row['reason'] === 'missing') return implode(' ', [$view->translate('ITEMS_PRICELIST_OPEN_missing'), ...array_map(fn(string $hint) => $view->translate('ITEMS_PRICELIST_HINT_'.$hint, [$row[$hint]]), array_keys(array_intersect_key(['similar' => true, 'supplier' => true], $row)))]);
			if($row['reason'] === 'ambiguous') return $view->translate('ITEMS_PRICELIST_OPEN_ambiguous', [implode(', ', $row['items'])]);
			return $view->translate('ITEMS_PRICELIST_CONFLICT_'.$row['reason'], [implode(', ', $row['lines'] ?? $row['lists'] ?? [])]);
		};
		$rows = array_map(static fn(array $row): array => [$row['reason'] === 'missing' ? $row['sku'] : '', $row['title'], $header['manufacturer'], $row['manufacturersku'], $row['gtin'], $row['listprice'], $row['currency'] !== '' ? mb_strtoupper($row['currency']) : $header['currency'],
			(string)$header['priceunit'], $header['pricedate'], (string)$row['line'], $reason($row)], $open);
		$csv = fopen('php://temp', 'w+');
		if($csv === false) throw new RuntimeException('Could not create the open rows file');
		try {
			DEEC_List::writeCsvRows($csv, ['sku', 'title', 'manufacturer', 'manufacturersku', 'gtin', ...Items_Service_ProductProfiles::LIST_PRICES, ...Items_Service_PriceList::OPEN_COLUMNS], $rows);
			rewind($csv);
			$bytes = stream_get_contents($csv);
		} finally { fclose($csv); }
		$this->controller->getHelper('viewRenderer')->setNoRender();
		$this->controller->getHelper('layout')->disableLayout();
		$this->controller->getResponse()->setHeader('Content-Type', 'text/csv; charset=UTF-8', true)->setHeader('Content-Disposition', 'attachment; filename="pricelist-open-rows.csv"', true)
			->setHeader('Cache-Control', 'private, no-store', true)->setHeader('X-Content-Type-Options', 'nosniff', true)->setBody($bytes);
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
