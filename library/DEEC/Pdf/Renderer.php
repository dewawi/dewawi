<?php

require_once dirname(__DIR__, 3).'/vendor/autoload.php';
if (!defined('K_PATH_FONTS')) define('K_PATH_FONTS', dirname(__DIR__, 2).'/PdfFonts/');
class DEEC_Pdf_Renderer extends Com\Tecnick\Pdf\Tcpdf
{
	protected function recordText(string $text, float $x, float $y, float $width, float $height): void {}
	private string $family = 'freesans';
	protected string $baseUrl = '';
	protected float $y = 30;
	private bool $table = false;
	private array $payload = [];
	private bool $footerFlow = false;
	private ?int $htmlStartPage = null;
	private array $numbers = [];
	protected $translate;

	public function __construct(string $title = '', array $resourcePaths = [], array $markupPaths = [])
	{
		parent::__construct(subsetfont: true, fileOptions: ['allowedHosts' => [], 'allowedPaths' => array_merge([rtrim(K_PATH_FONTS, '/')],$resourcePaths), 'markupAllowedPaths' => $markupPaths]);
		$this->setCreator('DEWAWI');
		$this->setTitle($title);
		$this->setDefaultCellPadding(0,0,0,0);
		$this->setDefaultCellMargin(0,0,0,0);
		$this->enableWordBreakFallback(true);
		$this->newPage();
	}

	public function bytes(): string { return $this->getOutPDFString(); }

	public function fragment(string $html): void
	{
		$this->family = 'dejavusans';
		$this->html($html);
	}

	public function mark(string $text): void
	{
		foreach ($this->page->getPages() as $id => $page) {
			$this->setCurrentPage($id);
			$font = $this->font->insert($this->pon,'dejavusans','B',$id === 0 ? 12 : 10);
			$out = $this->graph->getStartTransform().$font['out'].$this->color->getPdfFillColor('#2d2d2d');
			$out .= $this->graph->getRect(15,1,180,9,'S',['lineWidth'=>0.15,'lineColor'=>'#969696']);
			$out .= $this->getTextCell(txt:$text,posx:15,posy:1,width:180,height:9,halign:'C',drawcell:false);
			$this->page->addContent($out.$this->graph->getStopTransform());
		}
	}

	public function render(array $payload, callable $translate): void
	{
		$this->payload = $payload;
		$this->baseUrl = (string)($payload['meta']['baseUrl'] ?? '');
		$this->translate = $translate;
		$this->setDefaultCellPadding(0, 0, 0, 0);
		$this->setDefaultCellMargin(0, 0, 0, 0);
		$this->enableWordBreakFallback(true);
		$cover = !empty($payload['settings']['showCover']);
		$sections = [];
		if ($cover) {
			$tocY = $this->cover();
			$first = null;
			foreach ($payload['positions'] as $position) if (!$position->masterid) { $first = $position; break; }
			$item = $first ? ($payload['extra']['items'][(int)$first->itemid] ?? []) : [];
			if (!empty($item['shopdescription'])) {
				$this->newPage(); $sections['product'] = $this->page->getPageID()+1;
				$this->flow(trim($first->sku.' '.$first->title) ?: 'Produkt',15,180,15,'B'); $this->y += 4;
				$this->html($item['shopdescription']);
				$sections['product_end'] = $this->page->getPageID()+1;
			}
			if (!empty($payload['settings']['showIncludedOptions'])) $this->options(true, $sections);
			$this->newPage();
			if (!empty($payload['document']['header'])) { $this->html($payload['document']['header'],15,175); $this->y += 4; }
		} else $this->compactHeader();
		$sections['offer'] = $this->page->getPageID()+1;
		if (count($payload['positions']) || $payload['positionSets']) {
			$this->table = true;
			$this->tableHeader();
			$this->positions();
		}
		$this->table = false;
		$sections['offer_end'] = $this->page->getPageID()+1;
		if (!empty($payload['settings']['showTotals']) || !empty($payload['settings']['showFooter'])) {
			$sections['terms'] = $this->totals();
			$sections['terms_end'] = $this->page->getPageID()+1;
		}
		if (!empty($payload['settings']['showOptions'])) $this->options(false, $sections);
		if (!empty($payload['settings']['showImages'])) $this->gallery($sections);
		if ($cover) $this->toc($tocY, $sections);
		if (!empty($payload['settings']['showHeader'])) $this->footers();
	}

	private function date($date): ?string
	{
		if (empty($date) || $date === '0000-00-00') return null;
		try { return (new DateTime($date))->format('d.m.Y'); }
		catch (Exception $error) { return null; }
	}

	protected function label(string $key): string { return ($this->translate)($key); }

	protected function face(float $size = 9, string $style = ''): array
	{
		$font = $this->font->insert($this->pon, $this->family, $style, $size);
		$this->page->addContent($font['out']);
		return $font;
	}

	protected function newPage(): void
	{
		$this->addPage(['format' => 'A4', 'autobreak' => false,
			'margin' => ['PL' => 15, 'PR' => 15, 'PT' => 30, 'HB' => 26, 'CT' => 30, 'CB' => 28, 'FT' => 24, 'PB' => 10]]);
		$this->y = 30;
		if (!$this->font->hasCurrentFont()) {
			$font = $this->font->insert($this->pon, 'helvetica', '', 10);
			$this->page->addContent($font['out']);
		}
		if ($this->table) $this->tableHeader();
	}

	protected function room(float $height): void
	{
		if ($this->y + $height > 269) $this->newPage();
		if ($this->y + $height > 269) throw new RuntimeException('PDF block exceeds available page height');
	}

	protected function layout(?string $text, float $width, float $size = 9, string $style = ''): array
	{
		$text = (string)$text;
		$this->face($size, $style);
		$ords = []; $dimensions = [];
		$this->prepareText($text, $ords, $dimensions);
		return array_map(fn($line) => implode('', $this->uniconv->ordArrToChrArr(array_slice($ords, $line['pos'], $line['chars']))),
			$this->splitLines($ords, $dimensions, $this->toPoints($width)));
	}

	protected function text(?string $text, float $x, float $y, float $width, float $size = 9, string $style = '', string $align = 'L', float $padding = 0, float $height = 0, string $fit = ''): float
	{
		if ($text === null || $text === '') return 0;
		$font = $this->face($size, $style);
		$leading = max(0,$size*1.25*25.4/72-$this->toUnit($font['height']));
		$cell = self::ZEROCELL;
		$cell['padding']['T'] = $this->toPoints($padding);
		$out = $this->getTextCell(txt: $text, posx: $x, posy: $y, width: $width, height: $height, linespace: $leading, valign: 'T', halign: $align, cell: $cell, drawcell: false, fit: $fit);
		$box = $this->getLastCellBBox();
		$this->page->addContent($out);
		$this->recordText($text,$x,$y,$width,$box['h']);
		return $box['h'];
	}

	protected function flow(?string $text, float $x, float $width, float $size = 9, string $style = ''): void
	{
		$pitch = $size * 1.25 * 25.4 / 72;
		foreach ($this->layout($text, $width, $size, $style) as $line) {
			$this->room($pitch);
			$this->text($line, $x, $this->y, $width, $size, $style);
			$this->y += $pitch;
		}
	}

	protected function html(?string $html, float $x = 15, float $width = 180, float $size = 9, string $style = ''): void
	{
		$html = (string)$html;
		if (trim($html) === '') return;
		$dom = new DOMDocument();
		$dom->loadHTML('<?xml encoding="utf-8" ?>'.$html,LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
		foreach ($dom->getElementsByTagName('img') as $image) {
			$source = $image->getAttribute('src');
			if ($source !== '') $this->localMarkupImage($source);
		}
		$this->face($size, $style);
		$this->htmlStartPage = null;
		$this->page->enableAutoPageBreak(true);
		try {
			$this->addHTMLCell($html, $x, $this->y, $width);
			$end = $this->getLastHTMLCellEnd();
			$this->setCurrentPage($end['page']);
			$this->y = $end['y'];
		} finally {
			foreach ($this->page->getPages() as $id => $page) $this->page->enableAutoPageBreak(false, $id);
		}
	}

	protected function renderHTMLCellFragments(array &$hrc, float &$tpx, float &$tpy, float &$tpw, float &$tph, callable $appendFragment): void
	{
		parent::renderHTMLCellFragments($hrc, $tpx, $tpy, $tpw, $tph, function(string $fragment) use ($appendFragment): void {
			// Font selection alone does not start a TOC section on this page.
			if ($this->htmlStartPage === null && preg_match('/\b(?:Tj|TJ|Do)\b/', $fragment)) $this->htmlStartPage = $this->page->getPageID()+1;
			$appendFragment($fragment);
		});
	}

	protected function keepHTMLBlockTogether(array &$hrc, int $key, array &$elm, float &$tpx, float &$tpy, float &$tpw, float &$tph, array &$nobrstack, callable $appendFragment): void
	{
		if ($this->footerFlow && !$nobrstack && $hrc['tablestack'] === [] && in_array($elm['value'], ['p','h1','h2','h3','h4','h5','h6'], true)
			&& !isset($elm['style']['break-inside']) && !isset($elm['style']['page-break-inside']) && empty($elm['attribute']['nobr'])) {
			$height = $this->estimateHTMLNobrHeight($hrc, $key, $tpw > 0 ? $tpw : $hrc['cellctx']['maxwidth']);
			$line = $this->getHTMLLineAdvance($hrc, $key);
			if ($elm['value'] !== 'p' || $height <= 6*$line) {
				// Reserve two following lines for headings; long paragraphs remain splittable.
				if ($elm['value'] !== 'p') $height += $elm['margin']['T'] + $elm['margin']['B'] + $elm['padding']['T'] + $elm['padding']['B'] + 2*$line;
				if ($height <= $this->page->getRegion()['RH']) $appendFragment($this->breakHTMLIfHeightDoesNotFit($hrc, $height, $tpx, $tpy, $tpw, $tph, $appendFragment));
			}
		}
		parent::keepHTMLBlockTogether($hrc, $key, $elm, $tpx, $tpy, $tpw, $tph, $nobrstack, $appendFragment);
	}

	protected function line(float $x1, float $y1, float $x2, float $y2): void
	{
		$this->page->addContent($this->graph->getLine($x1, $y1, $x2, $y2, ['lineWidth' => 0.15, 'lineColor' => 'black']));
	}

	protected function image(string $path, float $x, float $y, float $width, float $height = 0, float $maxHeight = 0, string $link = ''): void
	{
		$available = $maxHeight > 0 ? min($maxHeight,269-$y) : 269-$y;
		if (strtolower(pathinfo($path,PATHINFO_EXTENSION)) === 'svg') {
			if (!$height) {
				$size = $this->getSVGSize($this->getRawSVGData($path,false));
				$height = $width*$size['height']/$size['width'];
				if ($height > $available) { $width *= $available/$height; $height = $available; }
			}
			$this->page->addContent($this->getSetSVG($this->addSVG($path,$x,$y,$width,$height,297)));
		} else {
			$id = $this->image->add($path);
			[$iw, $ih] = getimagesize($path);
			if (!$height) {
				$height = $width*$ih/$iw;
				if ($height > $available) { $width *= $available/$height; $height = $available; }
			}
			$this->page->addContent($this->image->getSetImage($id, $x, $y, $width, $height, 297));
		}
		if ($link !== '') $this->page->addAnnotRef($this->setLink($x,$y,$width,$height,$link));
	}

	private function logo(float $x = 145, float $y = 10, float $width = 50, float $maxHeight = 0): void
	{
		if (empty($this->payload['template']['logo'])) return;
		$file = BASE_PATH.'/files/images/'.$this->payload['template']['logo'];
		if (is_file($file)) $this->image($file, $x, $y, $width, 0, $maxHeight, (string)($this->payload['template']['website'] ?? ''));
	}

	private function compactHeader(bool $cover = false): void
	{
		$doc = $this->payload['document'];
		$controller = $this->payload['meta']['controller'];
		$this->logo();
		$this->text(mb_strtoupper($this->label(mb_strtoupper($controller))), 20, $cover ? 20 : 25, 100, 15, 'B');
		$companyY = $cover ? 20+15*1.25*25.4/72+22 : 50;
		$company = (string)($this->payload['template']['company'] ?? '');
		$companyHeight = max(4,count($this->layout($company,70,7))*7*1.25*25.4/72);
		$this->text($company,20,$companyY,70,7,'','L',0,$companyHeight);
		$this->line(20,$companyY+$companyHeight,90,$companyY+$companyHeight);
		$y = $companyY+$companyHeight+4;
		$address = [];
		foreach (['billingname1','billingname2','billingdepartment','billingstreet'] as $field) if (!empty($doc[$field])) $address[] = $doc[$field];
		$city = trim(($doc['billingpostcode'] ?? '').' '.($doc['billingcity'] ?? ''));
		if ($city !== '') $address[] = $city;
		if (!empty($doc['billingcountry'])) $address[] = $this->label($doc['billingcountry']);
		foreach ($address as $value) {
			$height = count($this->layout($value,70,10))*10*1.25*25.4/72;
			$y += $this->text($value,20,$y,70,10,'','L',0,$height);
		}
		$info = [
			'DOCUMENTS_'.mb_strtoupper($controller).'_ID' => ($doc[$controller.'id'] ?? '') ?: ' - - - - - ',
			'DOCUMENTS_'.mb_strtoupper($controller).'_DATE' => $this->date($doc[$controller.'date'] ?? null) ?: ' - - - - - ',
			'DOCUMENTS_CUSTOMER_ID' => $doc['contactid'] ?? '',
			'DOCUMENTS_DELIVERY_DATE' => $this->date($doc['deliverydate'] ?? null),
			'DOCUMENTS_SALES_PERSON' => ($doc['responsible'] ?? '') ?: ' - - - - - ',
		];
		if (empty($info['DOCUMENTS_DELIVERY_DATE'])) unset($info['DOCUMENTS_DELIVERY_DATE']);
		if (!empty($doc['vatin'])) $info = array_slice($info,0,3,true) + ['DOCUMENTS_VATIN'=>$doc['vatin']] + array_slice($info,3,null,true);
		$infoY = 40;
		foreach ($info as $key => $value) {
			$h = max(5, $this->text($this->label($key), 130, $infoY, 30), $this->text((string)$value, 160, $infoY, 35));
			$infoY += $h;
		}
		if (!$cover && (!empty($doc['shippingname1']) || !empty($doc['shippingstreet']) || !empty($doc['shippingcity']))) {
			$infoY += 2;
			$infoY += $this->text($this->label('DOCUMENTS_SHIPPING_ADDRESS').':',130,$infoY,55,9,'B');
			$shipping = [];
			foreach (['shippingname1','shippingname2','shippingdepartment','shippingstreet'] as $field) if (!empty($doc[$field])) $shipping[] = $doc[$field];
			$city = trim(($doc['shippingpostcode'] ?? '').' '.($doc['shippingcity'] ?? ''));
			if ($city !== '') $shipping[] = $city;
			if (!empty($doc['shippingcountry'])) $shipping[] = $this->label($doc['shippingcountry']);
			if (!empty($doc['shippingphone'])) $shipping[] = $this->label('DOCUMENTS_PHONE').': '.$doc['shippingphone'];
			$infoY += $this->text(implode("\n",$shipping),130,$infoY,55);
		}
		$this->y = $cover ? max($y + 20, $infoY + 8) : max($y + 12, $infoY + 4);
		if (!$cover) foreach (['quote', 'salesorder'] as $source) if (!empty($doc[$source.'id'])) {
			$this->flow(sprintf($this->label('DOCUMENTS_'.($source === 'quote' ? 'QUOTE' : 'SALES_ORDER').'_ID_%s_FROM_%s'),$doc[$source.'id'],$doc[$source.'date']),20,175,9,'B'); $this->y += 2;
		}
		if (!$cover) $this->html($doc['header'] ?? '', 20, 175, 8, 'B');
		if (!$cover) $this->y += 2;
	}

	protected function tableHeader(): void
	{
		$prices = !empty($this->payload['settings']['showPrices']);
		$columns = $prices ? [[15,10,'POSITION'],[25,98,'DESCRIPTION'],[123,10,'QUANTITY'],[133,12,'UOM'],[145,25,'PRICE_SINGLE'],[170,25,'PRICE_TOTAL']]
			: [[15,10,'POSITION'],[25,25,'SKU'],[50,95,'DESCRIPTION'],[145,25,'QUANTITY'],[170,25,'UOM']];
		$height = 5;
		if ($this->y + $height > 269) { $this->newPage(); return; }
		$y = $this->y;
		$this->line(15,$y,195,$y);
		foreach ($columns as [$x,$width,$key]) $this->text($this->label('DOCUMENTS_'.$key),$x,$y,$width,8,'B','L',0,$height,'S');
		$this->line(15,$y+$height,195,$y+$height);
		$this->y += $height;
	}

	private function positions(): void
	{
		$sets = $this->payload['positionSets'];
		$rows = is_array($this->payload['positions']) ? $this->payload['positions'] : iterator_to_array($this->payload['positions']);
		$groups = $sets ? array_fill_keys(array_keys($sets), []) : [0 => []];
		$children = [];
		foreach ($rows as $position) {
			if ($position->masterid) { $children[(int)$position->masterid][] = $position; continue; }
			$groups[$sets ? (int)$position->possetid : 0][] = $position;
		}
		$number = 1;
		foreach ($groups as $id => $positions) {
			if ($sets) {
				$title = $id === 0 ? $this->label('DOCUMENTS_UNGROUPED') : ($sets[$id]['title'] ?: $this->label('DOCUMENTS_POSITION_SET'));
				$this->room(count($this->layout($title,180,10,'B')) * 4.5 + 20);
				$this->flow($title,15,180,10,'B'); $this->y += 2;
			}
			foreach ($positions as $position) {
				$this->numbers[(int)$position->id] = (string)$number;
				$this->position($position,(string)$number);
				$x = !empty($this->payload['settings']['showPrices']) ? 25 : 50;
				$width = !empty($this->payload['settings']['showPrices']) ? 98 : 95;
				if (!empty($this->payload['settings']['showAttributes'])) $this->attributes($position,$x,$width);
				if (!empty($this->payload['settings']['showOptions'])) $this->includedForPosition($position,$x,$width);
				foreach ($children[(int)$position->id] ?? [] as $i => $child) $this->position($child,$number.'.'.($i+1),true);
				$gap = (!empty($children[(int)$position->id]) ? 8.5 : 9) * 1.25 * 25.4 / 72;
				$this->recordText(' ',15,$this->y-2,180,$gap+2);
				$this->line(15,$this->y+$gap,195,$this->y+$gap); $this->y += $gap+1;
				$number++;
			}
			if ($sets && !empty($this->payload['settings']['showPrices'])) $this->amount($this->label('DOCUMENTS_GROUP_SUBTOTAL'),$sets[$id]['subtotal']);
		}
	}

	private function position($position, string $number, bool $child = false): void
	{
		$prices = !empty($this->payload['settings']['showPrices']);
		$indent = $child ? 8 : 0;
		$size = $child ? 8.5 : 9;
		$x = ($prices ? 25 : 50) + $indent;
		$width = ($prices ? 98 : 95) - $indent;
		$image = !$child && !empty($this->payload['settings']['showPositionImages']) ? $this->positionImage($position) : null;
		$imageX = $x;
		if ($image) { $x += 28; $width -= 28; }
		$lines = [];
		foreach ([[$position->sku,''],[$position->title,'B'],[$this->plain($position->description),'']] as $field => [$text,$style]) {
			if (!$prices && $field === 0) continue;
			foreach ($this->layout(trim((string)$text),$width,$size,$style) as $i => $line) $lines[] = [$line,$style,$i === 0 ? 2 : 0];
		}
		$pitch = $size * 1.25 * 25.4 / 72;
		$fixed = [[15,10,$number,'C'],[145,25,(string)$position->quantity,'C'],[170,25,(string)$position->uom,'C']];
		$open = isset($this->payload['openPrices'][(int)$position->id]) ? $this->label('DOCUMENTS_OPTION_ON_REQUEST') : null;
		if ($prices) $fixed = [[15,10,$number,'C'],[123,10,(string)$position->quantity,'C'],[133,12,(string)$position->uom,'C'],[145,25,$open ?? (string)$position->price,'C'],[170,25,$open ?? (string)$position->total,'C']];
		else $fixed[] = [25+$indent,25-$indent,(string)$position->sku,'C'];
		$fixedHeight = 0;
		foreach ($fixed as [$cx,$cw,$text,$align]) $fixedHeight = max($fixedHeight,count($this->layout($text,$cw,$size))*$pitch);
		$totalHeight = max(array_sum(array_map(fn($line)=>$pitch+$line[2],$lines)),$fixedHeight+2,$image ? 27 : 0);
		// Keep an ordinary row together; split only content taller than a fresh page.
		$this->room($totalHeight <= 230 ? $totalHeight : max(3*$pitch,$fixedHeight)+2);
		$startY = $this->y;
		$startPage = $this->page->getPageID();
		if ($image) $this->image($image,$imageX,$startY+2,25,25);
		foreach ($fixed as [$cx,$cw,$text,$align]) $this->text($text,$cx,$startY,$cw,$size,'',$align,2,$pitch+2);
		$this->y = $startY;
		foreach ($lines as [$line,$style,$padding]) {
			$this->room($pitch+$padding);
			$this->text($line,$x,$this->y,$width,$size,$style,'L',$padding,$pitch+$padding);
			$this->y += $pitch+$padding;
		}
		if ($this->page->getPageID() === $startPage) $this->y = max($this->y,$startY+max($fixedHeight+2,$image ? 27 : 0));
	}

	private function amount(string $title, string $value): void
	{
		$height = max(6,count($this->layout($title,140))*4,count($this->layout($value,40))*4);
		$this->room($height);
		$this->text($title,15,$this->y,140);
		$this->text($value,155,$this->y,40,9,'','R');
		$this->y += $height;
	}

	private function summary(array $sets): ?int
	{
		if (count(array_filter(array_keys($sets))) < 2) return null;
		$this->room(20);
		$start = $this->page->getPageID()+1;
		$this->flow($this->label('DOCUMENTS_GROUP_SUMMARY'),15,180,10,'B');
		foreach ($sets as $id => $set) $this->amount($id === 0 ? $this->label('DOCUMENTS_UNGROUPED') : ($set['title'] ?: $this->label('DOCUMENTS_POSITION_SET')),$set['subtotal']);
		return $start;
	}

	private function localMarkupImage(string $source): string
	{
		if ($this->markupFile->isAllowedFile($source)) return $source;
		$url = parse_url($source);
		if ($url === false || (!empty($url['scheme']) && !in_array(strtolower($url['scheme']),['http','https'],true))) throw new RuntimeException('PDF image resource is not authorized');
		if (!empty($url['host'])) {
			$host = parse_url('http://'.($_SERVER['HTTP_HOST'] ?? $_SERVER['SERVER_NAME'] ?? ''),PHP_URL_HOST);
			if (!$host || strcasecmp($url['host'],$host) !== 0) throw new RuntimeException('PDF image resource is not authorized');
		}
		$path = rawurldecode($url['path'] ?? '');
		if ($this->baseUrl !== '' && str_starts_with($path,$this->baseUrl.'/')) $path = substr($path,strlen($this->baseUrl));
		$path = preg_replace('~^(?:\.\.?/)+~','',$path);
		$local = BASE_PATH.'/'.ltrim($path,'/');
		if (!$this->markupFile->isAllowedFile($local)) throw new RuntimeException('PDF image resource is not authorized');
		return $local;
	}

	public function addSVG(string $img, float $posx = 0.0, float $posy = 0.0, float $width = 0.0, float $height = 0.0, float $pageheight = 0.0, bool $useMarkupResources = false): int
	{
		if ($useMarkupResources && !str_starts_with($img,'@')) $img = $this->localMarkupImage($img);
		return parent::addSVG($img,$posx,$posy,$width,$height,$pageheight,$useMarkupResources);
	}

	protected function addMarkupImage(string $source): int { return parent::addMarkupImage($this->localMarkupImage($source)); }
	protected function addMarkupImageResized(string $source, int $width, int $height): int { return parent::addMarkupImageResized($this->localMarkupImage($source),$width,$height); }

	private function footerHtml(string $html): string
	{
		if (trim($html) === '') return '';
		$dom = new DOMDocument();
		$dom->loadHTML('<?xml encoding="utf-8" ?><div>'.$html.'</div>', LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
		$container = $dom->getElementsByTagName('div')->item(0);
		$changed = false;
		while ($node = $container->firstChild) {
			if ($node instanceof DOMText && trim(str_replace("\xc2\xa0", ' ', $node->textContent)) === '') {
				$container->removeChild($node); continue;
			}
			if (!$node instanceof DOMElement || $node->tagName !== 'p' || $node->hasAttributes()
				|| trim(str_replace("\xc2\xa0", ' ', $node->textContent)) !== '') break;
			// Only discard plain leading editor placeholders; retain styled spacers and internal blanks.
			foreach ($node->getElementsByTagName('*') as $child) if (!in_array($child->tagName, ['br','span'], true) || $child->hasAttributes()) break 2;
			$container->removeChild($node); $changed = true;
		}
		if (!$changed) return $html;
		return implode('', array_map(fn($node) => $dom->saveHTML($node), iterator_to_array($container->childNodes)));
	}

	private function totals(): int
	{
		$doc = $this->payload['document'];
		$sets = $this->payload['positionSets'];
		$start = null;
		if (!empty($this->payload['settings']['showPrices']) && ($this->payload['settings']['showTotals'] ?? true)) {
			$start = $this->summary($sets);
			$values = [[$this->label('DOCUMENTS_SUBTOTAL'),$doc['subtotal'] ?? '']];
			$groups = $doc['taxgroups'] ?? [];
			$formattedRate = !$groups;
			if (!$groups) $groups = [($doc['taxrate'] ?? '') => ($doc['taxes'] ?? '')];
			$locale = DEEC_Translate::normalizeLocale((string)($doc['language'] ?? ''),(string)Zend_Registry::get('Zend_Locale'));
			foreach ($groups as $rate => $value) {
				$label = $this->label('DOCUMENTS_TAXES');
				if ($rate !== '') $label .= ' ('.($formattedRate ? $rate : Zend_Locale_Format::toNumber($rate,['precision'=>2,'locale'=>$locale])).'%)';
				$values[] = [$label,$value];
			}
			$values[] = [$this->label('DOCUMENTS_TOTAL'),$doc['total'] ?? ''];
			if (!empty($doc['prepayment_raw']) && !empty($doc['balance'])) {
				$values[] = [$this->label('DOCUMENTS_PREPAYMENT'),'- '.$doc['prepayment']];
				$values[] = [$this->label('DOCUMENTS_BALANCE'),$doc['balance']];
			}
			$heights = array_map(fn($row)=>max(6,count($this->layout($row[0],39,9,'B'))*4+2,count($this->layout($row[1],24,9,'B'))*4+2),$values);
			// Keeps the hint on an open price below the box on the same page.
			$needed = array_sum($heights)+4+(!empty($this->payload['openPrices']) ? 6 : 0);
			$this->room($needed);
			$start = $start ?? $this->page->getPageID()+1;
			$this->y += 4;
			$top = $this->y;
			$this->line(120,$top,195,$top);
			foreach ($values as $i => [$title,$value]) {
				if ($i === count($groups)+1) $this->line(120,$this->y,195,$this->y);
				$this->text($title,123,$this->y+1,39,9,'B');
				$this->text($value,168,$this->y+1,24,9,'B','R');
				$this->y += $heights[$i];
			}
			$this->line(120,$top,120,$this->y); $this->line(195,$top,195,$this->y);
			$this->line(120,$this->y,195,$this->y);
			// A chosen option of a draft whose price is still open is not part of the total.
			if (!empty($this->payload['openPrices'])) { $this->y += 1.5; $this->flow($this->label('DOCUMENTS_TOTAL_KNOWN_ONLY'),120,75,8); }
		}
		if (!empty($this->payload['settings']['showFooter'])) {
			$html = $this->footerHtml($doc['footer'] ?? ($this->payload['template']['footer'] ?? ''));
			if ($html !== '') {
				$this->y += 4;
				$this->footerFlow = true;
				try { $this->html($html); }
				finally { $this->footerFlow = false; }
				$start = $start ?? $this->htmlStartPage;
			}
		}
		return $start ?? $this->page->getPageID()+1;
	}

	private function positionImage($position): ?string
	{
		$client = (string)$this->payload['clientId'];
		$base = BASE_PATH.'/media/'.$client[0].'/'.($client[1] ?? '0').'/'.$client.'/images/';
		foreach ($this->payload['extra']['media'][(int)$position->itemid] ?? [] as $image) {
			$url = (array)$image;
			if (!empty($url['url']) && is_file($base.$url['url'])) return $base.$url['url'];
		}
		return null;
	}

	private function attributes($position, float $x, float $width): void
	{
		foreach ($this->payload['attributesByGroup'][(int)$position->id] ?? [] as $set) {
			$this->y += 2;
			$this->flow($set['title'] ?? '',$x,$width,9,'B');
			$this->flow($set['description'] ?? '',$x,$width);
			foreach ($set['attributes'] ?? [] as $attribute) {
				$value = trim((string)($attribute['description'] ?? ''));
				if ($value === '') continue;
				// The public wording of the released reference condition of the value (Items_Service_DocumentAttributes).
				$condition = ($attribute['condition'] ?? null) === null ? '' : ' ('.$attribute['condition'].')';
				if (str_contains($value,'|')) {
					$this->flow($attribute['title'].$condition.':',$x,$width,9,'B');
					foreach (array_filter(array_map('trim',explode('|',$value))) as $line) $this->flow('• '.$line,$x+5,$width-5);
				} else $this->flow('– '.$attribute['title'].': '.$value.$condition,$x,$width);
			}
			$this->y += 2;
		}
	}

	// Position and option texts are printed as plain text; the simple markup of older or imported texts becomes line breaks.
	private function plain(?string $text): string
	{
		$text = (string)$text;
		if (!preg_match('~</?(?:p|br|div|strong|b|em|i|u|span|ul|ol|li)\b[^>]*>~i', $text)) return $text;
		$text = preg_replace(['~<li\b[^>]*>~i', '~<(?:br\s*/?|/p|/div|/li)>~i'], ['– ', "\n"], $text);
		return trim(preg_replace("~\n{3,}~", "\n\n", html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8')));
	}

	private function included($option): bool
	{
		$price = $option->price ?? null;
		return $price === null || (is_numeric($price) && (float)$price === 0.0);
	}

	private function includedForPosition($position, float $x, float $width): void
	{
		$lines = [];
		foreach ($this->payload['optionSets'][(int)$position->id] ?? [] as $set) foreach ($this->payload['options'][(int)$position->id][$set->id] ?? [] as $option) {
			if ($this->included($option) && trim(($option->sku ?? '').' '.($option->title ?? '')) !== '') $lines[] = $option;
		}
		if (!$lines) return;
		$this->y += 2;
		$this->flow($this->label('DOCUMENTS_OPTION_INCLUDED').':',$x,$width,9,'B');
		foreach ($lines as $option) {
			$this->flow('– '.trim(($option->sku ?? '').' '.($option->title ?? '')),$x,$width);
			if (!empty($option->description)) $this->flow($this->plain($option->description),$x+5,$width-5,8);
		}
	}

	private function cover(): float
	{
		$this->compactHeader(true);
		$doc = $this->payload['document'];
		foreach (['subject'=>'QUOTES_SUBJECT','reference'=>'QUOTES_REFERENCE'] as $field=>$label) if (!empty($doc[$field])) $this->flow($this->label($label).': '.$doc[$field],20,165,12,'B');
		$this->y += 9;
		$this->flow((!empty($this->payload['template']['intro']) ? $this->payload['template']['intro'] : 'Vielen Dank für Ihre Anfrage. Im Anhang finden Sie unser Angebot.'),20,100,10);
		return max(90,$this->y+8);
	}

	private function options(bool $included, array &$sections): void
	{
		$rows = is_array($this->payload['positions']) ? $this->payload['positions'] : iterator_to_array($this->payload['positions']);
		$skus = array_map(fn($row)=>(string)$row->sku,$rows);
		$groups = [];
		foreach ($rows as $position) {
			if ($position->masterid) continue;
			foreach ($this->payload['optionSets'][(int)$position->id] ?? [] as $set) {
				$options = [];
				foreach ($this->payload['options'][(int)$position->id][$set->id] ?? [] as $option) {
					// Options of a checked quote are already the additions of this main position; elsewhere chosen codes are skipped.
					if ($this->included($option) === $included && ($included || !empty($this->payload['optionsChecked']) || empty($option->sku) || !in_array($option->sku,$skus,true))) $options[] = $option;
				}
				if ($options) $groups[] = [$position,$set,$options];
			}
		}
		if (!$groups) return;
		$this->newPage(); $sections['options'] = $sections['options'] ?? $this->page->getPageID()+1;
		if (!$included) {
			$this->flow(str_repeat('-',163),15,175,9,'B');
			$this->flow('Folgende Ausstattungen und Funktionen die nicht im Angebot enthalten sind können je nach Bedarf und Einsatzzweck der Maschine zusätzlich bestellt werden. Die Basismaschine in der Grundausstattung ist einsatzfähig und betriebsbereit.',15,175,9,'B');
			$this->flow(str_repeat('-',163),15,175,9,'B');
		}
		foreach ($groups as [$position,$set,$options]) {
			$this->room(20);
			// The visible position number tells identical machines apart.
			$number = isset($this->numbers[(int)$position->id]) ? $this->label('DOCUMENTS_POSITION').' '.$this->numbers[(int)$position->id].' – ' : '';
			$this->flow(($included ? 'Eigenschaften und bereits inkludierte Ausstattung für ' : 'Optionale Ausstattung für ').$number.$position->sku.' '.$position->title,15,175,$included ? 13 : 10,'B');
			if (!$included) {
				$this->room(8);
				$h = max($this->text($set->title ?? '',15,$this->y,145,10,'B'),$this->text('- optional -',160,$this->y,30,10,'B','R'));
				$this->y += $h;
			}
			foreach ($options as $option) {
				$price = $option->price ?? null;
				// Without prices the option list names no amount and no price state, only an unavailable option.
				$value = $included ? $this->label('DOCUMENTS_OPTION_INCLUDED') : ((is_numeric($price) && (float)$price === -2.0) ? $this->label('DOCUMENTS_OPTION_UNAVAILABLE') : (empty($this->payload['settings']['showPrices']) ? '' : ((is_numeric($price) && (float)$price === -1.0) ? $this->label('DOCUMENTS_OPTION_ON_REQUEST') : (string)$price)));
				$skuLines = $this->layout((string)($option->sku ?? ''),15);
				$titleLines = $this->layout((string)($option->title ?? ''),130,9,$included ? 'B' : '');
				$height = max(count($skuLines),count($titleLines),count($this->layout($value,30)))*4;
				$this->room($height);
				$this->text((string)($option->sku ?? ''),15,$this->y,15);
				$this->text((string)($option->title ?? ''),30,$this->y,130,9,$included ? 'B' : '');
				$this->text($value,160,$this->y,30,9,'','R'); $this->y += $height;
				if (!empty($option->description)) $this->flow($this->plain($option->description),30,120);
			}
			$this->line(15,$this->y+1,195,$this->y+1); $this->y += 4;
		}
		$sections['options_end'] = $this->page->getPageID()+1;
	}

	private function gallery(array &$sections): void
	{
		foreach ($this->payload['positions'] as $position) {
			if ($position->masterid || !$position->itemid) continue;
			$client = (string)$this->payload['clientId'];
			$base = BASE_PATH.'/media/'.$client[0].'/'.($client[1] ?? '0').'/'.$client.'/images/';
			foreach ($this->payload['extra']['media'][(int)$position->itemid] ?? [] as $image) {
				$image = (array)$image;
				if (empty($image['url']) || !is_file($base.$image['url'])) continue;
				$this->newPage(); $sections['images'] = $sections['images'] ?? $this->page->getPageID()+1;
				$this->y += 4;
				$this->flow($image['title'] ?? '',15,108,11,'B');
				$this->flow($this->label('DOCUMENTS_ILLUSTRATION_SIMILAR'),15,108,9,'B'); $this->y += 4;
				$this->image($base.$image['url'],20,$this->y,165);
				$sections['images_end'] = $this->page->getPageID()+1;
			}
		}
	}

	private function toc(float $y, array $sections): void
	{
		$this->setCurrentPage(0); $this->y = $y;
		$this->flow($this->label('DOCUMENTS_TOC_TITLE'),20,100,12,'B');
		foreach (['product'=>'DOCUMENTS_TOC_PRODUCT_DESCRIPTION','offer'=>'DOCUMENTS_TOC_SALES_OFFER','terms'=>'DOCUMENTS_TOC_TERMS','options'=>'DOCUMENTS_TOC_OPTIONS','images'=>'DOCUMENTS_TOC_IMAGES'] as $section=>$label) {
			if (!isset($sections[$section])) continue;
			$this->text($this->label($label),20,$this->y,60,10);
			$range = (string)$sections[$section];
			if (isset($sections[$section.'_end']) && $sections[$section.'_end'] !== $sections[$section]) $range .= '-'.$sections[$section.'_end'];
			$this->text('(Seite '.$range.')',80,$this->y,30,10,'','R'); $this->y += 4.5;
		}
		$doc = $this->payload['document']; $user = $this->payload['responsibleUser'] ?? [];
		if (!empty($doc['responsible'])) {
			$this->y += 12;
			$this->flow($this->label('DOCUMENTS_RESPONSIBLE_TITLE'),20,90,11,'B'); $this->y += 2;
			$this->flow($doc['responsible'],20,90,10,'B');
			if (!empty($user['position'])) $this->flow($user['position'],20,90); $this->y += 2;
			foreach (['phone','mobile','email'] as $field) if (!empty($user[$field])) $this->flow($this->label('DOCUMENTS_'.strtoupper($field)).': '.$user[$field],20,90);
			$this->y += 2; $this->flow($this->label('DOCUMENTS_RESPONSIBLE_TEXT'),20,90);
		}
		if (!empty($this->payload['settings']['showImages'])) {
			foreach ($this->payload['positions'] as $position) {
				if (!$position->masterid && ($file = $this->positionImage($position))) { $this->image($file,120,110,85); break; }
			}
		}
	}

	private function footers(): void
	{
		$pages = $this->page->getPages(); $count = count($pages);
		foreach ($pages as $id => $page) {
			$this->setCurrentPage($id);
			if ($id > 0) {
				$doc = $this->payload['document']; $type = $this->payload['meta']['controller'];
				$this->text($this->label('DOCUMENTS_'.mb_strtoupper($type).'_ID').' '.$doc[$type.'id'].'   '.$this->label('DOCUMENTS_'.mb_strtoupper($type).'_DATE').' '.$this->date($doc[$type.'date'] ?? null).'   '.$this->label('DOCUMENTS_CUSTOMER_ID').' '.$doc['contactid'],15,20,130,8);
				$this->line(15,25,195,25); $this->logo(150,10,45,15);
			}
			$columns = [];
			foreach ($this->payload['extra']['footers'] ?? [] as $footer) {
				$column = (int)($footer['column'] ?? 0);
				if ($column <= 0) continue;
				if (!isset($columns[$column])) $columns[$column] = ['width'=>(float)($footer['width'] ?? 0),'lines'=>[]];
				$text = trim((string)($footer['text'] ?? ''));
				if ($text !== '') $columns[$column]['lines'][] = $text;
			}
			ksort($columns); $x = 10;
			foreach ($columns as $column) {
				$width = $column['width'] ?: 40;
				$this->text(implode("\n\n",$column['lines']),$x,273,$width,7);
				$x += $width+1;
			}
			$this->text($this->label('DOCUMENTS_PAGE').' '.($id+1).' / '.$count,15,287,180,8,'I','C');
		}
	}
}
