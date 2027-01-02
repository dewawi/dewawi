<?php

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
// Exercise the actual item/catalog views with synthetic, already authorized view payloads.
error_reporting(E_ALL & ~E_DEPRECATED);
$root = dirname(__DIR__,2);
$output = $argv[1] ?? '';
if (!preg_match('~^/tmp/dewawi-native-items-[a-zA-Z0-9_-]+$~D',$output) || file_exists($output)) throw new InvalidArgumentException('Choose a new isolated item PDF directory');
mkdir($output,0700); define('BASE_PATH',$output);
set_include_path($root.'/library'.PATH_SEPARATOR.get_include_path());
spl_autoload_register(static function($class): void { if ($file=stream_resolve_include_path(str_replace('_','/',$class).'.php')) require_once $file; });
mkdir($output.'/files/images',0700,true); mkdir($output.'/media/7/0/7/images',0700,true); mkdir($output.'/files/uploads/7/0/7',0700,true);
$image = imagecreatetruecolor(600,250); $white=imagecolorallocate($image,255,255,255); $blue=imagecolorallocate($image,20,64,96);
imagefill($image,0,0,$white); imagerectangle($image,30,40,570,210,$blue); imagestring($image,5,160,100,'SYNTHETIC PDF ITEM',$blue);
foreach (['files/images/logo.png','media/7/0/7/images/product.png','files/uploads/7/0/7/catalog.png'] as $path) imagepng($image,$output.'/'.$path);
imagedestroy($image);
$manifest=[];
foreach (['de_DE','en_US'] as $locale) {
    Zend_Registry::set('Zend_Locale',new Zend_Locale($locale));
    $translator=new DEEC_Translate($locale); $translator->loadModule('items'); Zend_Registry::set('DEEC_Translate',$translator);
    $view=new Zend_View(); $view->setScriptPath($root.'/application/modules/items/views/scripts'); $view->addHelperPath($root.'/application/views/helpers','Zend_View_Helper_');
    $view->getHelper('baseUrl')->setBaseUrl('/erp');
    $view->client=['id'=>7,'company'=>'SYNTHETIC TENANT','website'=>'https://example.invalid/'];
    $view->template=['filename'=>'','logo'=>'logo.png','website'=>'https://example.invalid/'];
    $view->item=['id'=>42,'title'=>'SYNTHETIC INDUSTRIAL CHILLER ä Ω','sku'=>'CHILLER-0042','description'=>'Native PDF technical data sheet'];
    $view->attributesByGroup=[['title'=>'Technical specifications','description'=>'Synthetic group description','attributes'=>array_map(fn($i)=>['title'=>'ATTRIBUTE-'.$i,'description'=>str_repeat('Stored specification ä Ω ', $i===7 ? 250 : 2)],range(1,45))]];
    $view->images=new Zend_Db_Table_Rowset(['data'=>[['id'=>1,'clientid'=>7,'type'=>'file','url'=>'irrelevant.pdf'],['id'=>2,'clientid'=>7,'type'=>'image','url'=>'product.png']]]);
    $view->action='download';
    ob_start(); $bytes=$view->render('item/pdf.phtml'); $extra=ob_get_clean();
    if ($extra !== '') throw new RuntimeException('Unexpected item output');
    file_put_contents($output.'/'.$locale.'-item.pdf',$bytes);
    $view->action='preview'; $preview=$view->render('item/pdf.phtml');
    if (!str_contains($preview,'/erp/cache/item/7/42/preview.pdf') || !is_file($output.'/cache/item/7/42/preview.pdf')) throw new RuntimeException('Item preview storage changed');
    $view->action='download';
    $manifest[]=['file'=>$locale.'-item.pdf','tokens'=>['CHILLER-0042','ATTRIBUTE-1','ATTRIBUTE-45'],'images'=>2];
    $savedItem=$view->item; $savedAttributes=$view->attributesByGroup;
    $view->item=array_replace($view->item,['title'=>null,'sku'=>null,'description'=>null]);
    $nullableAttributes=$view->attributesByGroup;
    foreach ($nullableAttributes as &$group) {
        $group['title']=null; $group['description']=null;
        foreach ($group['attributes'] as &$attribute) $attribute['description']=null;
        unset($attribute);
    }
    unset($group); $view->attributesByGroup=$nullableAttributes;
    $nullableBefore=serialize([$view->item,$view->attributesByGroup]);
    $bytes=$view->render('item/pdf.phtml');
    if (serialize([$view->item,$view->attributesByGroup]) !== $nullableBefore) throw new RuntimeException('Nullable item fields were rewritten');
    $file=$locale.'-item-null.pdf'; file_put_contents($output.'/'.$file,$bytes);
    $manifest[]=['file'=>$file,'tokens'=>[$view->translate('ITEMS_TECHNICAL_DATA'),'ATTRIBUTE-1','ATTRIBUTE-45'],'images'=>2];
    $view->item=$savedItem; $view->attributesByGroup=$savedAttributes;
    foreach ([false,true] as $recursive) {
        $view->itemlist=['id'=>42,'title'=>'SYNTHETIC PRICE LIST','subtitle'=>'Local catalog ä Ω','image'=>'catalog.png'];
        $categories=[10=>['title'=>'Main category','description'=>'<p>Stored category HTML ä Ω</p>','image'=>'','footer'=>''],11=>['title'=>'CHILLERS','description'=>'<p>Stored chiller description</p>','image'=>'catalog.png','footer'=>'Stored category footer'],12=>['title'=>'PUMPS','description'=>'','image'=>'','footer'=>'']];
        if ($recursive) $categories[10]['childs']=[11,12];
        $items=[]; $attributes=[]; $options=[];
        for ($i=1;$i<=57;$i++) {
            $category=$recursive ? ($i<=7 ? 11 : 12) : 10;
            $items[]=['id'=>$i,'catid'=>$category,'sku'=>'ITEM-'.$i,'title'=>'Synthetic item '.$i,'price'=>$i===1 ? '0.00 EUR' : $i.'.1234 EUR'];
            $attributes[$i]=[['title'=>'Power','description'=>'Stored attribute '.$i]];
            if ($i<=7) for($j=1;$j<=40;$j++) $options[$category][$i][]=['sku'=>'OPTION-'.$j,'title'=>'Stored option '.$j,'optsetid'=>$i,'price'=>[$j%4===0 ? -2 : ($j%3===0 ? -1 : ($j%2===0 ? 0 : 123.4567))][0]];
        }
        $view->itemlists=[10=>$items]; $view->itemAttributes=$attributes; $view->itemOptions=$options;
        $view->itemOptionSets=$recursive ? [11=>[['title'=>'Equipment matrix','ids'=>array_combine(range(1,7),range(1,7))]]] : [];
        $view->options=['categories'=>$categories];
        $view->params=[10=>['rows'=>[['type'=>'row','name'=>'sku','label'=>'SKU','width'=>30],['type'=>'row','name'=>'title','label'=>'Product','width'=>80],['type'=>'attribute','name'=>'Power','label'=>'Power','width'=>35],['type'=>'row','name'=>'price','label'=>'Price','width'=>30]]]];
        $view->footers=new Zend_Db_Table_Rowset(['data'=>[['width'=>90,'text'=>'SYNTHETIC CATALOG FOOTER']]]);
        $before=serialize([$view->itemlists,$view->itemAttributes,$view->itemOptions,$view->itemOptionSets]);
        $bytes=$view->render('itemlist/pdf.phtml');
        if ($before !== serialize([$view->itemlists,$view->itemAttributes,$view->itemOptions,$view->itemOptionSets])) throw new RuntimeException('Item rendering changed input values');
        $file=$locale.'-catalog-'.($recursive?'recursive':'flat').'.pdf'; file_put_contents($output.'/'.$file,$bytes);
        $view->action='preview'; $preview=$view->render('itemlist/pdf.phtml');
        if (!str_contains($preview,'/erp/cache/itemlist/7/42/preview.pdf') || !is_file($output.'/cache/itemlist/7/42/preview.pdf')) throw new RuntimeException('Catalog preview storage changed');
        $view->action='download';
        $manifest[]=['file'=>$file,'tokens'=>array_merge(['ITEM-1','ITEM-57','SYNTHETIC PRICE LIST'], $recursive ? array_merge(['Equipment matrix','OPTION-1','OPTION-40'], $locale === 'de_DE' ? ['STD','auf Anfrage'] : ['std.','on request']) : [$locale === 'de_DE' ? 'Auf Anfrage' : 'On request']),'images'=>2];
    }
}
file_put_contents($output.'/manifest.json',json_encode($manifest,JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE)."\n");
echo 'PASS: '.count($manifest)." real native item/catalog PDFs; DE/EN, rowset images, attributes, category recursion, rotated option matrices and stored values\n";
