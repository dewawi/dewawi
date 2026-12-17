<?php
// Required from inquiry-conversion-db.php after selection-supply-db.php. The printed quote of an inquiry with premium package,
// panel, maintenance, an open piping price and three glycol containers (list 09): the machine text without markup, every
// combination of pdfshowprices and pdfshowoptions (no amount at all without prices, also not in the option list), package
// contents neither charged nor offered again, an open price printed as on request instead of free, no internal detail;
// after clarification the quote is finalized and its reprint keeps the original text after master data changes.
(function() use ($db,$check,$send,$take,$real,$realHeader,$issues,$recalculate,$option,$work) {
	$m = 'ZZZ-MEDIA-2100';
	$rows = array_merge($real('09'),[[$m,'Hydraulik – Wärmeträger','EG20','Ethylenglykol 30 % 20 l','135.80','accessory','Glykolgebinde','1','fluid_supply:ethylene_glycol_water; fluid_ready:30/mass; pack:20l; quantity','','','','']]);
	$import = function(array $rows) use ($db,$realHeader): array {
		$stream = fopen('php://temp','w+'); foreach(array_merge([$realHeader],$rows) as $row) fputcsv($stream,$row,';','"',''); rewind($stream);
		try { return (new Items_Model_DbTable_Itemopt(['db' => $db]))->setClientId(500)->importCsv($stream,';'); } finally { fclose($stream); }
	};
	$import($rows);
	$draft = $take($send('eg',$m,['PREM','RP','WVT','PIPE','EG20*3']));
	$quoteId = (int)$draft['id']; $machine = $draft['positions'][$m];
	$check(array_column($draft['rows'],'sku') === [$m,'PREM','RP','WVT','PIPE','EG20'] && (float)$draft['quote']['subtotal'] === 34977.4 && (float)$draft['positions']['EG20']['quantity'] === 3.0,'Premium inquiry with containers: '.json_encode([array_column($draft['rows'],'sku'),$draft['quote']['subtotal']]));
	// The technical machine text is plain text with one line per value.
	$check(!preg_match('/<\/?[a-z][^>]*>|&[a-z]+;|&#/i',(string)$machine['description']) && preg_match('/^Auslegungsdaten[^\n]*\n.+:.+\n.+:/mu',(string)$machine['description']),'Technical machine text with markup: '.json_encode($machine['description'],JSON_UNESCAPED_UNICODE));
	$text = function(int $prices, int $options) use ($db,$quoteId): string {
		$db->update('quote',['pdfshowprices' => $prices,'pdfshowoptions' => $options],['id = ?' => $quoteId]);
		$pdf = (new DEEC_Pdf())->generate(['module' => 'sales','controller' => 'quote','documentId' => $quoteId,'output' => 'file']);
		return preg_replace('/\s+/u',' ',shell_exec('pdftotext '.escapeshellarg($pdf['path']).' - 2>/dev/null') ?: '');
	};
	$internal = '/Angefragt|Heute:|Abweichung|fluid_supply|technicalref|_selection|bergcold|shopinquiry|\.php|\/media\/|\/home\/|Quelle|Datensatz/u';
	foreach([[1,1],[1,0],[0,1],[0,0]] as [$prices,$options]) {
		$printed = $text($prices,$options); $label = ' (prices '.$prices.', options '.$options.'): ';
		$check($printed !== '' && str_contains($printed,'Premium-Paket') && str_contains($printed,'Hydraulische Verrohrung') && str_contains($printed,'Gebinde: 3 × 20 l = 60 l') && str_contains($printed,'Auslegungsdaten')
			&& !preg_match('/<\/?(?:p|br|strong)\b|&lt;|&gt;|&amp;/i',$printed) && !preg_match($internal,$printed),'Printed quote text, markup or internal details'.$label.substr($printed,0,2000));
		// Contents of the chosen package are neither charged nor offered as optional extras.
		$check(!preg_match('/Pumpe IP3.{0,40}2\.350|Entlüftungsventil ETV.{0,40}90,00/u',$printed) && substr_count($printed,'Entlüftungsventil ETV') <= 1,'Package contents charged or offered again'.$label.$printed);
		$check(str_contains($printed,'Optionale Ausstattung') === (bool)$options,'Option list'.$label.$printed);
		if($prices) {
			$check(str_contains($printed,'34.977,40') && str_contains($printed,'407,40') && substr_count($printed,'1 auf Anfrage auf Anfrage') === 1 && !preg_match('/(?<![\d.,])0,00 € 0,00 €/u',$printed)
				&& (!$options || str_contains($printed,'1.200,00')),'Prices, the open piping price or option prices'.$label.$printed);
		} else {
			$check(!preg_match('/€|EUR|12\.600|15\.270|6\.390|1\.200|1\.790|1\.420|310,00|135,80|407,40|34\.977|auf Anfrage|Preis/u',$printed),'Amount or price state without prices'.$label.$printed);
		}
	}
	// One value per printed line: the title of the design data ends its line.
	$db->update('quote',['pdfshowprices' => 1,'pdfshowoptions' => 0],['id = ?' => $quoteId]);
	$draftPdf = (new DEEC_Pdf())->generate(['module' => 'sales','controller' => 'quote','documentId' => $quoteId,'output' => 'file'])['path'];
	$raw = shell_exec('pdftotext '.escapeshellarg($draftPdf).' - 2>/dev/null') ?: '';
	// Optional copies of the synthetic draft and original for a visual review outside the repository.
	$shots = getenv('DEWAWI_QUOTE_PRINT_SHOTS'); if($shots && is_dir($shots)) copy($draftPdf,$shots.'/quote-draft.pdf');
	$check(preg_match('/vorbehalten\)\n/u',$raw) && preg_match('/^Einsatzbereich: Prozesskühlung$/mu',$raw) && preg_match('/^Benötigte Kühlleistung: 20 kW$/mu',$raw),'Design data not printed line by line: '.substr($raw,0,1500));
	// Finalization is refused until the piping price is decided; free texts stay untouched by the check.
	technicalContext(50,500);
	(new Sales_Model_DbTable_Quotepos())->setClientId(500)->addPosition(['parentid' => $quoteId,'itemid' => 0,'possetid' => 0,'sku' => '','title' => '','description' => 'Lieferung frei Baustelle','price' => 0,'taxrate' => 19,'quantity' => 1,'total' => 0,'currency' => 'EUR','uom' => '']);
	$check(array_map(fn($issue) => explode(':',$issue)[0],$issues($quoteId)) === ['DOCUMENT_VALIDATION_POSITION_PRICE_REQUIRED'],'Open piping price not the only issue: '.json_encode($issues($quoteId)));
	$db->update('quotepos',['price' => 500,'total' => 500],['id = ?' => $draft['positions']['PIPE']['id']]); $recalculate($quoteId);
	$check($issues($quoteId) === [] && (float)$db->fetchOne('SELECT subtotal FROM quote WHERE id = ?',[$quoteId]) === 35477.4,'Clarified quote still blocked: '.json_encode($issues($quoteId)));
	$db->update('quote',['pdfshowprices' => 1,'pdfshowoptions' => 1],['id = ?' => $quoteId]);
	technicalContext(50,500);
	$increment = $db->fetchOne('SELECT COUNT(*) FROM increment WHERE clientid = 500') ? null : $db->insert('increment',['clientid' => 500,'quoteid' => 9100] + array_fill_keys(['contactid','creditnoteid','deliveryorderid','invoiceid','purchaseorderid','quoterequestid','reminderid','salesorderid','shoporderid'],1));
	$language = (string)$db->fetchOne('SELECT language FROM quote WHERE id = ?',[$quoteId]);
	$filename = $db->fetchOne('SELECT COUNT(*) FROM filename WHERE clientid = 500 AND language = ?',[$language]) ? null : $db->insert('filename',['clientid' => 500,'language' => $language,'quote' => 'Angebot-%NUMBER%.pdf']
		+ array_fill_keys(['creditnote','deliveryorder','invoice','purchaseorder','quoterequest','reminder','salesorder'],'Dokument-%NUMBER%.pdf'));
	$db->beginTransaction();
	try { $issued = (new Sales_Service_DocumentFinalizeService())->finalize($db->fetchRow('SELECT * FROM quote WHERE id = ?',[$quoteId]),'quote'); $db->commit(); }
	catch(Throwable $e) { $db->rollBack(); throw $e; }
	$original = (new DEEC_Pdf())->generate(['module' => 'sales','controller' => 'quote','documentId' => $quoteId,'output' => 'file','createOriginal' => true]);
	if($shots && is_dir($shots)) copy($original['path'],$shots.'/quote-final.pdf');
	$bytes = file_get_contents($original['path']); $originalText = shell_exec('pdftotext '.escapeshellarg($original['path']).' - 2>/dev/null');
	$check(!empty($issued['quoteid']) && (int)$issued['state'] === 105 && str_contains($originalText,'35.477,40') && str_contains($originalText,'500,00') && str_contains($originalText,'Premium-Paket') && !str_contains($originalText,'auf Anfrage'),'Finalized quote print: '.$originalText);
	$machinePrice = $db->fetchOne('SELECT price FROM item WHERE clientid = ? AND sku = ?',[500,$m]); $setTitle = $db->fetchOne('SELECT title FROM itemoptset WHERE id = ?',[$option('P2')['optsetid']]);
	// Today's option titles, group titles and prices and the machine price do not change the reprint.
	$db->update('itemopt',['title' => 'Premium-Paket 2027','price' => '16990.0000'],['clientid = ?' => 500,'sku = ?' => 'PREM','id = ?' => $option('PREM')['id']]);
	$db->update('itemopt',['title' => 'Pumpe P2 neu','price' => '1290.0000'],['id = ?' => $option('P2')['id']]);
	$db->update('itemoptset',['title' => 'Kreislaufpumpen 2027'],['id = ?' => $option('P2')['optsetid']]);
	$db->update('item',['price' => '13100.0000'],['clientid = ?' => 500,'sku = ?' => $m]);
	$reprint = (new DEEC_Pdf())->generate(['module' => 'sales','controller' => 'quote','documentId' => $quoteId,'output' => 'file']);
	$check($reprint['path'] === $original['path'] && file_get_contents($reprint['path']) === $bytes && shell_exec('pdftotext '.escapeshellarg($reprint['path']).' - 2>/dev/null') === $originalText
		&& !str_contains($originalText,'2027') && !str_contains($originalText,'Pumpe P2 neu'),'Reprint changed with master data');
	// Restore list 09 and the machine price; remove the test quote, its file and any counters created here.
	$db->update('itemoptset',['title' => $setTitle],['id = ?' => $option('P2')['optsetid']]); $db->update('item',['price' => $machinePrice],['clientid = ?' => 500,'sku = ?' => $m]); $import($real('09'));
	unlink($original['path']);
	$db->delete('quotepos',['parentid = ?' => $quoteId]); $db->update('shopinquirydata',['quoteid' => null,'status' => 'new'],['quoteid = ?' => $quoteId]); $db->delete('quote',['id = ?' => $quoteId]);
	if($increment !== null) $db->delete('increment',['clientid = ?' => 500]);
	if($filename !== null) $db->delete('filename',['clientid = ?' => 500,'language = ?' => $language]);
	echo "PASS: printed inquiry quote with premium package, maintenance, open piping and three glycol containers: plain machine text, four combinations of prices and option list (no amount without prices, contents neither charged nor offered), open price on request instead of free, no internal details, finalization after clarification, identical reprint after option, group and machine price changes\n";
})();
