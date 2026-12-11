<?php

class Items_Service_SelectionCandidates
{
	public const LIMIT = 100;
	public const PAGE_SIZE = 25;
	private Zend_Db_Adapter_Abstract $db;
	private object $implementation;

	public function __construct(private int $owner, private int $shop, string $method = Items_Service_SelectionMethods::COOLING, ?Items_Service_SelectionMethods $methods = null)
	{
		$this->db = Zend_Db_Table::getDefaultAdapter(); $this->implementation = ($methods ?? new Items_Service_SelectionMethods())->implementation($method);
	}

	public static function ids($values): array
	{
		if(!is_array($values) || count($values) > 1000) throw new InvalidArgumentException('SELECTION_INPUT');
		$out = []; foreach($values as $value) { $id = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]); if(!$id) throw new InvalidArgumentException('SELECTION_INPUT'); $out[] = $id; }
		return array_values(array_unique($out));
	}

	public function query(): Zend_Db_Select
	{
		return $this->db->select()->from(['i' => 'item'], ['id','sku','title','shopcatid'])
			->joinInner(['g' => 'category'], "g.id = i.shopcatid AND g.clientid = i.clientid AND g.shopid = i.shopid AND g.activated = 1 AND g.deleted = 0 AND g.type = 'shop'", [])
			->where('i.clientid = ?', $this->owner)->where('i.shopid = ?', $this->shop)->where('i.deleted = 0')->where('i.shopenabled = 1');
	}

	public function selection(array $ids, array $categories, bool $strict = true): Zend_Db_Select
	{
		if($categories && $strict) {
			$valid = $this->db->fetchCol($this->db->select()->from('category',['id'])->where('clientid = ?', $this->owner)->where('shopid = ?', $this->shop)->where("type = 'shop'")->where('activated = 1')->where('deleted = 0')->where('id IN (?)', $categories));
			if(array_diff($categories,$valid)) throw new DomainException('SELECTION_ITEMS');
		}
		$where = [];
		if($ids) $where[] = $this->db->quoteInto('i.id IN (?)',$ids);
		if($categories) $where[] = '('.$this->db->quoteInto('i.shopcatid IN (?)',$categories).' AND '.$this->implementation->candidateCondition().')';
		return $this->query()->where($where ? implode(' OR ',$where) : '1 = 0');
	}

	public function diagnostics(array $rows): array { return $this->implementation->diagnostics($rows,$this->owner); }

	public function browse(array $selected, array $browse): array
	{
		$selected = self::ids($selected); $query = is_scalar($browse['query'] ?? '') ? mb_substr(trim((string)($browse['query'] ?? '')),0,100) : '';
		$category = filter_var($browse['category'] ?? 0,FILTER_VALIDATE_INT,['options' => ['min_range' => 0]]);
		$select = $this->query()->where($this->implementation->candidateCondition());
		if($query !== '') $select->where("LOCATE(?, CONCAT_WS(' ', i.sku, i.title)) > 0",$query);
		if($category) $select->where('i.shopcatid = ?',$category);
		$total = (int)$this->db->fetchOne((clone $select)->reset(Zend_Db_Select::COLUMNS)->columns('COUNT(*)'));
		$pages = max(1,(int)ceil($total/self::PAGE_SIZE)); $page = max(1,min($pages,(int)($browse['page'] ?? 1)));
		$items = $this->db->fetchAll($select->order(['i.sku','i.id'])->limit(self::PAGE_SIZE,($page-1)*self::PAGE_SIZE));
		$eligible = $selected ? array_column($this->db->fetchAll($this->query()->where('i.id IN (?)',$selected)),null,'id') : [];
		$owned = $selected ? array_column($this->db->fetchAll($this->db->select()->from('item',['id','sku','title'])->where('clientid = ?',$this->owner)->where('id IN (?)',$selected)),null,'id') : [];
		$selectedRows = []; foreach($selected as $id) $selectedRows[] = ($owned[$id] ?? ['id' => $id,'sku' => '#'.$id,'title' => '']) + ['available' => isset($eligible[$id])];
		$inspect = array_column($items,null,'id') + (count($selected) <= self::LIMIT ? $eligible : []);
		$categories = self::ids($browse['categories'] ?? []);
		$count = (int)$this->db->fetchOne($this->selection($selected,$categories,false)->reset(Zend_Db_Select::COLUMNS)->columns('COUNT(*)'));
		$choices = $this->db->fetchAll("SELECT id,title FROM category WHERE clientid = ? AND shopid = ? AND type = 'shop' AND activated = 1 AND deleted = 0 ORDER BY title",[$this->owner,$this->shop]);
		foreach(array_diff($categories,array_column($choices,'id')) as $id) $choices[] = ['id' => $id,'title' => '#'.$id,'unavailable' => true];
		return ['items' => $items,'selected' => $selectedRows,'diagnostics' => $this->diagnostics(array_values($inspect)),'categories' => $choices,
			'browse' => ['query' => $query,'category' => $category,'page' => $page,'pages' => $pages,'total' => $total,'categories' => $categories,'selection_count' => $count]];
	}
}
