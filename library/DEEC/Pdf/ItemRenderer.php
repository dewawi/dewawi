<?php

class DEEC_Pdf_ItemRenderer extends DEEC_Pdf_Renderer
{
	private array $columns = [];
	private array $matrixItems = [];
	private int $matrixCount = 0;

	public function item(Zend_View $view): void
	{
		$this->translate = fn($key) => $view->translate($key);
		$this->baseUrl = (string)$view->baseUrl();
		$item = $view->item;
		$logo = BASE_PATH.'/files/images/'.($view->template['logo'] ?? '');
		$website = (string)(!empty($view->template['website']) ? $view->template['website'] : ($view->client['website'] ?? ''));
		if (is_file($logo)) $this->image($logo,145,10,50,0,0,$website);
		$height = $this->text($item['title'],15,50,180,20,'B','C');
		$this->line(60,54+$height,150,54+$height);
		if (is_array($view->images) && isset($view->images['url'])) {
			$image = BASE_PATH.'/files/images/'.$view->images['url'];
			if (is_file($image)) $this->image($image,60,90,90);
		} else {
			$owner = (string)$view->client['id'];
			$media = BASE_PATH.'/media/'.$owner[0].'/'.($owner[1] ?? '0').'/'.$owner.'/images/';
			foreach ($view->images as $image) {
				if (($image['type'] ?? '') !== 'image' || empty($image['url']) || !is_file($media.$image['url'])) continue;
				$this->image($media.$image['url'],60,90,90); break;
			}
		}
		$this->newPage();
		$this->text(mb_strtoupper($this->label('ITEMS_DATA_SHEET'),'UTF-8'),20,20,175,10,'B');
		$height = $this->text($this->label('ITEMS_TECHNICAL_DATA'),20,25,175,15,'B');
		$this->line(20,29+$height,90,29+$height);
		$this->y = 40;
		$this->flow($item['sku'],20,40);
		$this->flow($item['title'],20,40);
		$this->flow($item['description'],20,180);
		$this->flow($this->label('DOCUMENTS_SALES_PERSON'),20,175); $this->y += 8;
		foreach ($view->attributesByGroup as $group) {
			$this->room(18);
			$this->flow($group['title'],20,175,12,'B');
			if (!empty($group['description'])) $this->flow($group['description'],20,175,12,'B');
			$this->y += 3;
			// The public wording of a released reference condition stands with the title (Items_Service_DocumentAttributes).
			foreach ($group['attributes'] as $attribute) $this->row([$attribute['title'].(($attribute['condition'] ?? null) === null ? '' : ' ('.$attribute['condition'].')'),$attribute['description']],[60,110],9);
			$this->y += 4;
		}
	}

	public function catalog(Zend_View $view): void
	{
		$this->translate = fn($key) => $view->translate($key);
		$this->baseUrl = (string)$view->baseUrl();
		$list = $view->itemlist;
		$client = (string)$view->client['id'];
		$uploads = BASE_PATH.'/files/uploads/'.$client[0].'/'.($client[1] ?? '0').'/'.$client.'/';
		$logo = BASE_PATH.'/files/images/'.($view->template['logo'] ?? '');
		$website = (string)(!empty($view->template['website']) ? $view->template['website'] : ($view->client['website'] ?? ''));
		if (is_file($logo)) $this->image($logo,65,65,80,0,0,$website);
		$height = $this->text($list['title'],50,100,110,14,'B','C');
		if (!empty($list['subtitle'])) {
			$height += $this->text($list['subtitle'],50,100+$height,110,10,'B','C');
			$this->line(50,104+$height,160,104+$height);
		}
		if (!empty($list['image']) && is_file($uploads.$list['image'])) $this->image($uploads.$list['image'],65,150,80);
		$this->newPage();
		$categories = $view->options['categories'];
		foreach ($view->itemlists as $categoryId => $items) {
			if (isset($categories[$categoryId]['childs'])) $this->categories($categories[$categoryId]['childs'],$categories,$items,$view,$uploads,$view->params[$categoryId]['rows']);
			else $this->category($categoryId,$categories,$items,$view,$uploads,null);
		}
		$pages = $this->page->getPages(); $count = count($pages);
		foreach ($pages as $id => $page) {
			$this->setCurrentPage($id);
			if ($id === 0) {
				$this->text(sprintf($this->label('ITEMS_CATALOG_DISCLAIMER'),$view->client['company']),15,278,185,8,'','C');
				$this->text(sprintf($this->label('ITEMS_CATALOG_TERMS'),$view->client['website']),15,282,185,8,'','C');
				continue;
			}
			if (is_file($logo)) $this->image($logo,155,10,40,0,15,$website);
			$height = $this->text($list['title'],20,10,130,14,'B');
			if (!empty($list['subtitle'])) {
				$height += $this->text($list['subtitle'],20,10+$height,130,10,'B');
				$this->line(20,14+$height,90,14+$height);
			}
			$x = 12;
			foreach ($view->footers as $footer) {
				$width = $footer->width ?: 40;
				$this->text($footer->text,$x,270,$width,7); $x += $width;
			}
			$font = $this->font->insert($this->pon,'helvetica','I',8);
			$this->page->addContent($font['out'].$this->getTextCell(txt:$this->label('DOCUMENTS_PAGE').' '.($id+1).'/'.$count,posx:15,posy:287,width:180,halign:'C',drawcell:false));
		}
	}

	private function categories(array $ids, array $categories, $items, Zend_View $view, string $uploads, array $columns): void
	{
		foreach ($ids as $id) {
			if (isset($categories[$id]['childs'])) {
				$this->categoryHeading($categories[$id],$uploads);
				$this->categories($categories[$id]['childs'],$categories,$items,$view,$uploads,$columns);
			} else $this->category($id,$categories,$items,$view,$uploads,$columns);
		}
	}

	private function categoryHeading(array $category, string $uploads): void
	{
		$this->columns = []; $this->matrixItems = [];
		if ($this->y > 150) $this->newPage();
		$this->flow($category['title'],20,175,16,'B');
		if (!empty($category['image']) && is_file($uploads.$category['image'])) $this->image($uploads.$category['image'],150,$this->y-5,50);
		if (!empty($category['description'])) { $this->y += 2; $this->html($category['description'],20,120,8); $this->y += 2; }
	}

	private function category(int $id, array $categories, $items, Zend_View $view, string $uploads, ?array $columns): void
	{
		$category = $categories[$id];
		$recursive = $columns !== null;
		if ($recursive) $this->categoryHeading($category,$uploads);
		else {
			$this->flow($category['title'],20,175,12,'B');
			if (!empty($category['description'])) { $this->html($category['description'],20,120); $this->y += 4; }
			$columns = [['type'=>'row','name'=>'sku','label'=>$this->label('DOCUMENTS_SKU'),'width'=>30],['type'=>'row','name'=>'title','label'=>$this->label('DOCUMENTS_DESCRIPTION'),'width'=>80],['type'=>'attribute','name'=>'','label'=>'','width'=>35],['type'=>'row','name'=>'price','label'=>$this->label('DOCUMENTS_PRICE_SINGLE'),'width'=>30]];
		}
		$this->columns = $columns; $this->headers();
		$selected = [];
		foreach ($items as $item) {
			if ((int)$item['catid'] !== $id) continue;
			$selected[] = $item;
			$cells = [];
			foreach ($columns as $column) {
				$value = '';
				if ($column['type'] === 'row') {
					$value = (string)$item[$column['name']];
					if ($column['name'] === 'price' && str_starts_with($value,'0')) $value = $this->label('ITEMS_CATALOG_ON_REQUEST');
				} elseif ($recursive) {
					foreach ($view->itemAttributes[$item['id']] ?? [] as $attribute) if ($attribute['title'] === $column['name']) $value = $attribute['description'];
				} else $value = $view->itemAttributes[$item['id']][0]['description'] ?? '';
				$cells[] = $value;
			}
			$this->row($cells,array_column($columns,'width'),$recursive ? 7 : 8);
		}
		$this->columns = []; $this->y += 4;
		if ($recursive && !empty($category['footer'])) { $this->flow($category['footer'],18,175); $this->y += 4; }
		if ($recursive && $selected) $this->options($id,$selected,$view);
		$this->y += 6;
	}

	protected function newPage(): void
	{
		parent::newPage();
		if ($this->columns || $this->matrixItems) $this->headers();
	}

	private function headers(): void
	{
		if ($this->matrixItems) {
			$width = 112/$this->matrixCount;
			$height = $this->matrixCount > 5 ? $width+22 : 7;
			$x = 83;
			foreach ($this->matrixItems as $item) {
				if ($this->matrixCount > 5) {
					$y = $this->y+$width+18;
					$font = $this->face(8,'B');
					$this->page->addContent($this->graph->getStartTransform().$this->graph->getRotation(90,$x,$y).$font['out'].$this->getTextCell(txt:$item['sku'],posx:$x,posy:$y,width:20,height:$width,halign:'C',drawcell:false).$this->graph->getStopTransform());
				} else $this->text($item['sku'],$x,$this->y,$width,8,'B','C',0,$height,'S');
				$x += $width;
			}
			$this->y += $height;
		} else $this->row(array_column($this->columns,'label'),array_column($this->columns,'width'),8,true);
	}

	private function row(array $cells, array $widths, float $size, bool $heading = false): void
	{
		$lines = [];
		foreach ($cells as $i => $value) $lines[] = $this->layout((string)$value,(float)$widths[$i]-3,$size,$heading ? 'B' : '');
		$length = max(1,...array_map('count',$lines));
		$pitch = $size*1.25*25.4/72;
		$height = max(6,$length*$pitch+2);
		if ($heading && $this->y+$height > 269) { $this->newPage(); return; }
		if (!$heading) {
			$header = $this->matrixItems ? ($this->matrixCount > 5 ? 112/$this->matrixCount+22 : 7) : 6;
			$this->room($height <= 239-$header ? $height : 6);
		}
		for ($offset=0; $offset<$length;) {
			$available = (int)floor((269-$this->y-2)/$pitch);
			if ($available < 1) { $this->newPage(); continue; }
			$count = min($available,$length-$offset); $height = max(6,$count*$pitch+2); $x = 20;
			if ($this->y+$height > 269) { $this->newPage(); continue; }
			foreach ($widths as $i => $width) {
				$this->page->addContent($this->graph->getRect($x,$this->y,$width,$height,'S',['lineWidth'=>0.1]));
				$this->text(implode("\n",array_slice($lines[$i],$offset,$count)),$x+2,$this->y,$width-3,$size,$heading ? 'B' : '','L',1,$height);
				$x += $width;
			}
			$this->y += $height; $offset += $count;
		}
	}

	private function options(int $category, array $items, Zend_View $view): void
	{
		foreach ($view->itemOptionSets[$category] ?? [] as $set) {
			$participants = array_values(array_filter($items,fn($item)=>isset($view->itemOptions[$category][$item['id']])));
			if (!$participants) continue;
			$this->room(60);
			$this->flow($set['title'],20,150,12,'B');
			$this->matrixItems = $participants; $this->matrixCount = count($items); $this->headers();
			$options = array_map(fn($item)=>array_values(array_filter($view->itemOptions[$category][$item['id']],fn($option)=>(bool)array_search($option['optsetid'],$set['ids']))),$participants);
			$widths = array_merge([15,48],array_fill(0,count($participants),112/count($items)));
			foreach ($options[0] as $i => $option) {
				$cells = [$option['sku'],$option['title']];
				foreach ($options as $itemOptions) {
					if (!isset($itemOptions[$i])) { $cells[] = ''; continue; }
					$price = floor((int)$itemOptions[$i]['price']);
					$cells[] = $price === -1.0 ? '-' : ($price === -2.0 ? $this->label('ITEMS_CATALOG_OPTION_ON_REQUEST') : ($price === 0.0 ? $this->label('ITEMS_CATALOG_OPTION_STANDARD') : (string)$price));
				}
				$this->row($cells,$widths,7);
			}
			$this->matrixItems = []; $this->y += 4;
		}
	}
}
