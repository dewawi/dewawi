<?php
// Required from inquiry-conversion-db.php after selection-supply-db.php. The printed quote of an inquiry with premium package,
// panel, maintenance, an open piping price and three glycol containers (list 09): the machine text without markup, every
// combination of pdfshowprices and pdfshowoptions (no amount at all without prices, also not in the option list), package
// contents neither charged nor offered again, an open price printed as on request instead of free, no internal detail;
// after clarification the quote is finalized and its reprint keeps the original text after master data changes.
(function() use ($db,$check,$send,$take,$real,$realHeader,$issues,$recalculate,$option,$work) {
	$m = 'ZZZ-MEDIA-2100';
	// List 09 with the missing options and rules of the acceptance cases: P5 as a further pump, FRS and FEC as fan variants
	// (FEC excludes LTA), PREM excludes FRS, MAG excludes D3, dampers, bypass, PHEX requiring PHE, REFPIPE requiring RCN or
	// EVX, commissioning on request and three containers of EG20.
	$rows = array_map(function(array $row): array {
		if($row[2] === 'FRS') $row[6] = 'Lüfterausführung';
		if($row[2] === 'PREM') $row[10] = 'FRS';
		if($row[2] === 'MAG') $row[10] = 'D3';
		return $row;
	}, $real('09'));
	$extra = fn(string $set, string $code, string $title, string $price, string $mode, string $group = '', string $excludes = '', string $requires = '') => [$m,$set,$code,$title,$price,$mode,$group,'','','',$excludes,$requires,''];
	$rows = array_merge($rows,[$extra('Hydraulik – Kreislaufpumpen','P5','Pumpe P5','2100','factory','Kreislaufpumpe'),$extra('Regelung','FEC','EC-Verflüssigerlüfter','3110','factory','Lüfterausführung','LTA'),
		$extra('Zubehör','SD','Schwingungsdämpfer','280','accessory'),$extra('Zubehör','BYP','Bypass','450','accessory'),$extra('Hydraulik – Zubehör','D3','Druckhalteventil D3','410','accessory'),
		$extra('Wärmetauscher','PHE','Plattenwärmetauscher PHE','1900','factory'),$extra('Wärmetauscher','PHEX','Isolierung Wärmetauscher PHEX','380','factory','','','PHE'),
		$extra('Kältetechnik','RCN','Kältemittelanschluss RCN','520','factory'),$extra('Kältetechnik','EVX','Expansionsventil EVX','640','factory'),$extra('Kältetechnik','REFPIPE','Kältemittelleitung','-1','accessory','','','RCN|EVX'),
		$extra('Zubehör','IBN','Inbetriebnahme','-1','service'),
		[$m,'Hydraulik – Wärmeträger','EG20','Ethylenglykol 30 % 20 l','135.80','accessory','Glykolgebinde','1','fluid_supply:ethylene_glycol_water; fluid_ready:30/mass; pack:20l; quantity','','','','']]);
	$shots = getenv('DEWAWI_QUOTE_PRINT_SHOTS'); $shots = $shots && is_dir($shots) ? $shots : null;
	// Text of a generated quote PDF in reading order per line (whitespace normalized) and its optional equipment by visible
	// main position number.
	$pdfText = function(int $quoteId, ?string $copy = null) use ($shots): string {
		$pdf = (new DEEC_Pdf())->generate(['module' => 'sales','controller' => 'quote','documentId' => $quoteId,'output' => 'file']);
		if($copy !== null && $shots) copy($pdf['path'],$shots.'/'.$copy.'.pdf');
		return preg_replace('/\s+/u',' ',shell_exec('pdftotext -layout '.escapeshellarg($pdf['path']).' - 2>/dev/null') ?: '');
	};
	$sections = function(string $text): array {
		$parts = preg_split('/Optionale Ausstattung für Pos\. (\d+) – /u',$text,-1,PREG_SPLIT_DELIM_CAPTURE);
		$result = [];
		for($i = 1; $i < count($parts); $i += 2) $result[(int)$parts[$i]] = ($result[(int)$parts[$i]] ?? '').' '.$parts[$i+1];
		return $result;
	};
	$offers = fn(string $section, string $code): bool => (bool)preg_match('/(?<![\w-])'.preg_quote($code,'/').'(?![\w-])/u',$section);
	$hint = 'Die Summe enthält nur Positionen mit bekanntem Preis.';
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
	$text = function(int $prices, int $options) use ($db,$quoteId,$pdfText): string {
		$db->update('quote',['pdfshowprices' => $prices,'pdfshowoptions' => $options],['id = ?' => $quoteId]);
		return $pdfText($quoteId,'inquiry-draft-'.$prices.$options);
	};
	$internal = '/Angefragt|Heute:|Abweichung|fluid_supply|technicalref|_selection|bergcold|shopinquiry|\.php|\/media\/|\/home\/|Quelle|Datensatz/u';
	foreach([[1,1],[1,0],[0,1],[0,0]] as [$prices,$options]) {
		$printed = $text($prices,$options); $label = ' (prices '.$prices.', options '.$options.'): ';
		$check($printed !== '' && str_contains($printed,'Premium-Paket') && str_contains($printed,'Hydraulische Verrohrung') && str_contains($printed,'Gebinde: 3 × 20 l = 60 l') && str_contains($printed,'Auslegungsdaten')
			&& !preg_match('/<\/?(?:p|br|strong)\b|&lt;|&gt;|&amp;/i',$printed) && !preg_match($internal,$printed),'Printed quote text, markup or internal details'.$label.substr($printed,0,2000));
		// Contents of the chosen package are neither charged nor offered as optional extras.
		$check(!preg_match('/Pumpe IP3.{0,40}2\.350|Entlüftungsventil ETV.{0,40}90,00/u',$printed) && substr_count($printed,'Entlüftungsventil ETV') <= 1,'Package contents charged or offered again'.$label.$printed);
		$check(str_contains($printed,'Optionale Ausstattung') === (bool)$options && str_contains($printed,'Enthält: Pumpe IP3') && str_contains($printed,'Entlüftungsventil ETV'),'Option list or package contents'.$label.$printed);
		if($prices) {
			// The known total with the hint at the total block: the piping price is still open.
			$check(str_contains($printed,'34.977,40') && str_contains($printed,'407,40') && substr_count($printed,'1 auf Anfrage auf Anfrage') === 1 && !preg_match('/(?<![\d.,])0,00 € 0,00 €/u',$printed)
				&& substr_count($printed,$hint) === 1 && preg_match('/Gesamtbetrag 34\.977,40 €.{0,80}'.preg_quote($hint,'/').'|'.preg_quote($hint,'/').'.{0,200}34\.977,40 €/u',$printed),'Prices, the open piping price or the total hint'.$label.$printed);
		} else {
			$check(!preg_match('/€|EUR|12\.600|15\.270|6\.390|1\.200|1\.790|1\.420|2\.100|310,00|280,00|450,00|135,80|407,40|34\.977|auf Anfrage|Preis/u',$printed),'Amount or price state without prices'.$label.$printed);
		}
		// Premium package with IP3, LTA and ETV: no other package, pump or fan variant as an addition; dampers, bypass and
		// commissioning on request stay offered.
		if($options) {
			$premium = $sections($printed)[1] ?? '';
			$check(!array_filter(['MAG','P2','P3','P5','IP3','FRS','FEC','LTA','ETV','AF1P','KFA','KCF','PREM','RP','WVT','PIPE','EG20'],fn($code) => $offers($premium,$code))
				&& !array_filter(['SD','BYP','D3','IBN','PHE','RCN','EVX'],fn($code) => !$offers($premium,$code)) && !$offers($premium,'PHEX') && !$offers($premium,'REFPIPE')
				&& ($prices ? str_contains($premium,'280,00 €') && substr_count($premium,'auf Anfrage') === 1 : true),'Additions to the premium machine'.$label.$premium);
		}
	}
	// One value per printed line: the title of the design data ends its line.
	$db->update('quote',['pdfshowprices' => 1,'pdfshowoptions' => 0],['id = ?' => $quoteId]);
	$draftPdf = (new DEEC_Pdf())->generate(['module' => 'sales','controller' => 'quote','documentId' => $quoteId,'output' => 'file'])['path'];
	$raw = shell_exec('pdftotext '.escapeshellarg($draftPdf).' - 2>/dev/null') ?: '';
	$check(preg_match('/vorbehalten\)\n/u',$raw) && preg_match('/^Einsatzbereich: Prozesskühlung$/mu',$raw) && preg_match('/^Benötigte Kühlleistung: 20 kW$/mu',$raw),'Design data not printed line by line: '.substr($raw,0,1500));
	// Finalization is refused until the piping price is decided; free texts stay untouched by the check.
	technicalContext(50,500);
	(new Sales_Model_DbTable_Quotepos())->setClientId(500)->addPosition(['parentid' => $quoteId,'itemid' => 0,'possetid' => 0,'sku' => '','title' => '','description' => 'Lieferung frei Baustelle','price' => 0,'taxrate' => 19,'quantity' => 1,'total' => 0,'currency' => 'EUR','uom' => '']);
	$check(array_map(fn($issue) => explode(':',$issue)[0],$issues($quoteId)) === ['DOCUMENT_VALIDATION_POSITION_PRICE_REQUIRED'],'Open piping price not the only issue: '.json_encode($issues($quoteId)));
	$db->update('quotepos',['price' => 500,'total' => 500],['id = ?' => $draft['positions']['PIPE']['id']]); $recalculate($quoteId);
	$check($issues($quoteId) === [] && (float)$db->fetchOne('SELECT subtotal FROM quote WHERE id = ?',[$quoteId]) === 35477.4,'Clarified quote still blocked: '.json_encode($issues($quoteId)));
	foreach([[1,1],[1,0],[0,1],[0,0]] as [$prices,$options]) {
		$printed = $text($prices,$options);
		$check(!str_contains($printed,$hint) && !str_contains($printed,'auf Anfrage auf Anfrage') && ($prices ? str_contains($printed,'35.477,40') && str_contains($printed,'407,40') : !str_contains($printed,'€')) && str_contains($printed,'Gebinde: 3 × 20 l = 60 l'),
			'Clarified draft (prices '.$prices.', options '.$options.'): '.$printed);
	}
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
	if($shots) copy($original['path'],$shots.'/inquiry-final.pdf');
	$bytes = file_get_contents($original['path']); $originalText = shell_exec('pdftotext -layout '.escapeshellarg($original['path']).' - 2>/dev/null');
	$finalSections = $sections(preg_replace('/\s+/u',' ',$originalText));
	$check(!empty($issued['quoteid']) && (int)$issued['state'] === 105 && str_contains($originalText,'35.477,40') && str_contains($originalText,'500,00') && str_contains($originalText,'Premium-Paket') && substr_count($originalText,'auf Anfrage') === 1 && $offers($finalSections[1] ?? '','IBN')
		&& !str_contains($originalText,$hint) && array_keys($finalSections) === [1] && $offers($finalSections[1],'SD') && !$offers($finalSections[1],'MAG') && !$offers($finalSections[1],'P2'),'Finalized quote print: '.$originalText);
	$machinePrice = $db->fetchOne('SELECT price FROM item WHERE clientid = ? AND sku = ?',[500,$m]); $setTitle = $db->fetchOne('SELECT title FROM itemoptset WHERE id = ?',[$option('P2')['optsetid']]);
	// Today's option titles, group titles and prices and the machine price do not change the reprint; the changed titles
	// carry a token no print has (QX7), not a year, which the print date may contain (VM-230).
	$db->update('itemopt',['title' => 'Premium-Paket QX7-neu','price' => '16990.0000'],['clientid = ?' => 500,'sku = ?' => 'PREM','id = ?' => $option('PREM')['id']]);
	$db->update('itemopt',['title' => 'Pumpe P2 neu','price' => '1290.0000'],['id = ?' => $option('P2')['id']]);
	$db->update('itemoptset',['title' => 'Kreislaufpumpen QX7-neu'],['id = ?' => $option('P2')['optsetid']]);
	$db->update('item',['price' => '13100.0000'],['clientid = ?' => 500,'sku = ?' => $m]);
	$reprint = (new DEEC_Pdf())->generate(['module' => 'sales','controller' => 'quote','documentId' => $quoteId,'output' => 'file']);
	$check($reprint['path'] === $original['path'] && file_get_contents($reprint['path']) === $bytes && shell_exec('pdftotext -layout '.escapeshellarg($reprint['path']).' - 2>/dev/null') === $originalText
		&& !str_contains($originalText,'QX7') && !str_contains($originalText,'Pumpe P2 neu'),'Reprint changed with master data');
	// Restore list 09 and the machine price; remove the test quote, its file and any counters created here.
	$db->update('itemoptset',['title' => $setTitle],['id = ?' => $option('P2')['optsetid']]); $db->update('item',['price' => $machinePrice],['clientid = ?' => 500,'sku = ?' => $m]); $import($rows);

	// Identical machines in one quote, decided per visible main position from its own sub-positions: A with MAG and RP, B with
	// P5 (plus a free text RP, a sub-position of a same-named article of another client and a wish with a deviating code), C
	// with PREM and D as base machine; then requirements at D, a renamed option, a copy of A moved to the top.
	technicalContext(50,500);
	$machineId = (int)$db->fetchOne('SELECT id FROM item WHERE clientid = ? AND sku = ? AND deleted = 0',[500,$m]);
	$db->insert('item',['catid' => 0,'shopid' => 0,'clientid' => 100,'sku' => $m,'title' => 'Foreign twin','price' => '1.0000']); $foreign = (int)$db->lastInsertId();
	$positions = (new Sales_Model_DbTable_Quotepos())->setClientId(500);
	$manual = (int)(new Sales_Model_DbTable_Quote())->setClientId(500)->create(array_replace((new Sales_Service_CreateDataFactory())->build('quote',(int)$draft['quote']['contactid']),['subtotal' => 0,'taxes' => 0,'total' => 0,'pdfshowprices' => 1,'pdfshowoptions' => 1]));
	$main = fn() => (int)$positions->addPosition(['parentid' => $manual,'itemid' => $machineId,'possetid' => 0,'sku' => $m,'title' => 'Synthetic chiller 2100','description' => '','price' => 12600,'taxrate' => 19,'quantity' => 1,'total' => 12600,'currency' => 'EUR','uom' => 'Stk.']);
	$sub = function(int $master, string $code, int $itemId = -1, ?string $title = null) use ($positions,$manual,$machineId,$option) {
		$row = $option($code) ?: ['title' => $title ?? $code,'price' => 0];
		$price = max(0,(float)$row['price']);
		return (int)$positions->addPosition(['parentid' => $manual,'masterid' => $master,'itemid' => $itemId < 0 ? $machineId : $itemId,'possetid' => 0,'sku' => $code,'title' => $title ?? $row['title'],'description' => '','price' => $price,'taxrate' => 19,'quantity' => 1,'total' => $price,'currency' => 'EUR','uom' => '']);
	};
	[$a,$b,$c,$d] = [$main(),$main(),$main(),$main()];
	foreach([[$a,'MAG'],[$a,'RP'],[$b,'P5'],[$c,'PREM']] as [$master,$code]) $sub($master,$code);
	$sub($b,'RP',0,'Bedientafel laut Kundenwunsch'); $sub($b,'SD',$foreign,'Schwingungsdämpfer anderer Mandant'); $sub($b,'RP-ALT',-1,'Bedientafel alt');
	$recalculate($manual);
	$number = function(int $id) use ($db,$manual): int {
		$ids = array_map('intval',$db->fetchCol('SELECT id FROM quotepos WHERE parentid = ? AND (masterid IS NULL OR masterid = 0) AND deleted = 0 ORDER BY ordering, id',[$manual]));
		return array_search($id,$ids,true) + 1;
	};
	$expect = function(string $label, array $machines) use ($db,$manual,$pdfText,$sections,$offers,$number,$check,$hint): string {
		$printed = $pdfText($manual,'machines-'.$label); $parts = $sections($printed);
		$mains = (int)$db->fetchOne('SELECT COUNT(*) FROM quotepos WHERE parentid = ? AND (masterid IS NULL OR masterid = 0) AND deleted = 0',[$manual]);
		// Every machine has its own section; no chosen price is open, so an unchosen option on request adds no total hint.
		$check(array_keys($parts) === range(1,$mains) && !str_contains($printed,$hint),'Option sections '.$label.': '.json_encode(array_keys($parts)).' '.$printed);
		foreach($machines as [$id,$offered,$hidden]) {
			$section = $parts[$number($id)] ?? '';
			$check(!array_filter($offered,fn($code) => !$offers($section,$code)) && !array_filter($hidden,fn($code) => $offers($section,$code)),'Additions of position '.$number($id).' '.$label.': '.$section);
		}
		return $printed;
	};
	$magHidden = ['MAG','RP','P2','P3','P5','IP3','AF1P','FRS','FEC','KFA','KCF','D3','PREM','PHEX','REFPIPE'];
	$magOffered = ['LTA','ETV','SD','BYP','WVT','PIPE','IBN','PHE','RCN','EVX','EG20'];
	$p5Hidden = ['P5','P2','P3','IP3','MAG','PREM','PHEX','REFPIPE'];
	$p5Offered = ['RP','SD','FRS','FEC','LTA','D3','BYP','IBN','PHE','RCN','EVX'];
	$premHidden = ['PREM','MAG','P2','P3','P5','IP3','FRS','FEC','LTA','ETV','AF1P','KFA','KCF','PHEX','REFPIPE'];
	$premOffered = ['RP','SD','BYP','D3','WVT','IBN','PHE','RCN','EVX'];
	$baseHidden = ['PHEX','REFPIPE'];
	$baseOffered = ['MAG','PREM','P2','P3','P5','IP3','FRS','FEC','RP','SD','PHE','RCN','EVX','IBN'];
	$printed = $expect('initial',[[$a,$magOffered,$magHidden],[$b,$p5Offered,$p5Hidden],[$c,$premOffered,$premHidden],[$d,$baseOffered,$baseHidden]]);
	// RP stands at A as chosen position, the free text, foreign and deviating sub-positions stay as printed positions.
	$check(preg_match('/(?<![\d.])1\.2 RP .{0,60}Externe Bedientafel/u',$printed) && str_contains($printed,'Bedientafel laut Kundenwunsch') && str_contains($printed,'RP-ALT'),'Chosen positions of the machines: '.$printed);
	// Requirements at D only: PHEX after PHE, REFPIPE after RCN and after EVX instead; A keeps both hidden.
	$phe = $sub($d,'PHE'); $rcn = $sub($d,'RCN');
	$expect('requirements',[[$a,$magOffered,$magHidden],[$d,['PHEX','REFPIPE','EVX'],['PHE','RCN']]]);
	$positions->deletePositions([$rcn]); $evx = $sub($d,'EVX');
	$expect('alternative',[[$a,$magOffered,$magHidden],[$d,['PHEX','REFPIPE','RCN'],['PHE','EVX']]]);
	$positions->deletePositions([$phe,$evx]);
	// A renamed option shows today's title as an addition at B; the chosen position at A keeps its text.
	$db->update('itemopt',['title' => 'Bedientafel Touch'],['id = ?' => $option('RP')['id']]);
	$printed = $expect('renamed',[[$a,$magOffered,$magHidden],[$b,$p5Offered,$p5Hidden]]);
	$check(str_contains($sections($printed)[2] ?? '','Bedientafel Touch') && !str_contains($sections($printed)[1] ?? '','Bedientafel') && preg_match('/(?<![\d.])1\.2 RP .{0,60}Externe Bedientafel/u',$printed),'Renamed option: '.$printed);
	// A copy of A moved to the top: its own additions follow it, the others keep theirs at their new numbers.
	$e = $main(); $sub($e,'MAG'); $sub($e,'RP'); $recalculate($manual);
	for($i = 0; $i < 4; $i++) $positions->moveOrdering($e,'up');
	$check($number($e) === 1 && $number($a) === 2,'Copy not moved to the top: '.json_encode([$number($e),$number($a)]));
	$expect('copied',[[$e,$magOffered,$magHidden],[$a,$magOffered,$magHidden],[$b,$p5Offered,$p5Hidden],[$c,$premOffered,$premHidden],[$d,$baseOffered,$baseHidden]]);
	$db->delete('quotepos',['parentid = ?' => $manual]); $db->delete('quote',['id = ?' => $manual]); $db->delete('item',['id = ?' => $foreign]);
	$import($real('09'));
	unlink($original['path']);
	$db->delete('quotepos',['parentid = ?' => $quoteId]); $db->update('shopinquirydata',['quoteid' => null,'status' => 'new'],['quoteid = ?' => $quoteId]); $db->delete('quote',['id = ?' => $quoteId]);
	if($increment !== null) $db->delete('increment',['clientid = ?' => 500]);
	if($filename !== null) $db->delete('filename',['clientid = ?' => 500,'language = ?' => $language]);
	echo "PASS: optional equipment of identical machines decided per visible main position (chosen, contained, alternatives, exclusions in both directions, requirements with alternatives and standard, free text, foreign client, deviating code, renamed option, copy moved to the top), total hint only with open chosen prices\n";
	echo "PASS: printed inquiry quote with premium package, maintenance, open piping and three glycol containers: plain machine text, four combinations of prices and option list (no amount without prices, contents neither charged nor offered), open price on request instead of free, no internal details, finalization after clarification, identical reprint after option, group and machine price changes\n";
})();
