<?php

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
// Synthetic resources and a short-write stream; no database or external services.
error_reporting(E_ALL & ~E_DEPRECATED);
$root=dirname(__DIR__,2);
$output=$argv[1] ?? '';
if (!preg_match('~^/tmp/dewawi-native-contracts-[a-zA-Z0-9_-]+$~D',$output) || file_exists($output)) throw new InvalidArgumentException('Choose a new isolated native contract directory');
mkdir($output,0700); define('BASE_PATH',$output);
require $root.'/library/DEEC/Pdf/Renderer.php'; require $root.'/library/DEEC/Pdf.php';
mkdir($output.'/owned',0700); mkdir($output.'/foreign',0700);
$image=imagecreatetruecolor(32,24); $white=imagecolorallocate($image,255,255,255); $black=imagecolorallocate($image,0,0,0);
imagefill($image,0,0,$white); imageline($image,0,0,31,23,$black);
imagepng($image,$output.'/owned/opaque.png'); imagejpeg($image,$output.'/owned/photo.jpg'); imagegif($image,$output.'/owned/palette.gif');
imagealphablending($image,false); imagesavealpha($image,true); imagefill($image,0,0,imagecolorallocatealpha($image,255,255,255,80)); imagepng($image,$output.'/owned/alpha.png'); imagedestroy($image);
copy($output.'/owned/opaque.png',$output.'/foreign/image.png'); symlink($output.'/foreign/image.png',$output.'/owned/escape.png');
file_put_contents($output.'/owned/vector.svg','<svg xmlns="http://www.w3.org/2000/svg" width="32" height="24"><rect width="32" height="24" fill="#123456"/></svg>');
$_SERVER['HTTP_HOST']='fixture.invalid';
$checks=0;
function nativeCheck(bool $condition,string $message): void { global $checks; $checks++; if (!$condition) throw new RuntimeException($message); }
class NativeContractPdf extends DEEC_Pdf_Renderer
{
    public function draw(string $path, string $link = ''): void { $this->image($path,15,50,20,0,0,$link); }
    public function context(string $base): void { $this->baseUrl=$base; }
}
function nativePdf(): NativeContractPdf { return new NativeContractPdf('Native contract',[BASE_PATH.'/owned'],[BASE_PATH.'/owned']); }
foreach (['opaque.png','photo.jpg','palette.gif','alpha.png','vector.svg'] as $name) {
    $pdf=nativePdf(); $pdf->draw($output.'/owned/'.$name); $bytes=$pdf->bytes();
    nativeCheck(str_starts_with($bytes,'%PDF-') && str_ends_with(rtrim($bytes),'%%EOF'),'Approved image failed');
    file_put_contents($output.'/'.$name.'.pdf',$bytes);
}
$pdf=nativePdf(); $pdf->draw($output.'/owned/opaque.png','https://example.invalid/logo');
file_put_contents($output.'/linked-logo.pdf',$pdf->bytes());
$process=proc_open(['pdfinfo','-url',$output.'/linked-logo.pdf'],[1=>['pipe','w'],2=>['pipe','w']],$pipes);
$links=stream_get_contents($pipes[1]); fclose($pipes[1]); $errors=stream_get_contents($pipes[2]); fclose($pipes[2]);
nativeCheck(proc_close($process) === 0 && str_contains($links,'https://example.invalid/logo'),'Logo hyperlink lost: '.$errors);
foreach (['/owned/vector.svg','/owned/opaque.png','../owned/opaque.png','../../owned/opaque.png','/erp/owned/opaque.png?cache=1','https://fixture.invalid/erp/owned/opaque.png'] as $source) {
    $pdf=nativePdf(); $pdf->context('/erp'); $pdf->fragment('<p>APPROVED ä Ω €</p><img src="'.$source.'" width="32" height="24">');
    nativeCheck(str_starts_with($pdf->bytes(),'%PDF-'),'Authorized local URL failed');
}
foreach ([$output.'/foreign/image.png',$output.'/owned/escape.png','../foreign/image.png','/erp/foreign/image.png','https://external.invalid/owned/opaque.png','http://127.0.0.1:1/image.png','data:image/png;base64,AAAA'] as $source) {
    $pdf=nativePdf(); $pdf->context('/erp'); $rejected=false;
    try { $pdf->fragment('<img src="'.$source.'">'); } catch (Throwable $error) { $rejected=true; }
    nativeCheck($rejected,'Unauthorized image resource accepted: '.$source);
}
$pdf=nativePdf();
nativeCheck(!$pdf->file->isAllowedFile(__FILE__) && !$pdf->markupFile->isAllowedFile($root.'/composer.json'),'Application or working directory implicitly trusted');
nativeCheck(!$pdf->file->isAllowedUrl('https://fixture.invalid/image.png') && !$pdf->markupFile->isAllowedUrl('http://127.0.0.1/image.png'),'Remote resource access enabled');
$denied=false; try { $pdf->draw($output.'/foreign/image.png'); } catch (Throwable $error) { $denied=true; }
nativeCheck($denied,'Direct image read crossed authorized roots');
$position=(object)['id'=>1,'masterid'=>null,'itemid'=>0,'possetid'=>0,'sku'=>'DUPLICATE-42','title'=>'DUPLICATE-42','description'=>'DUPLICATE-42','quantity'=>'1','uom'=>'each','price'=>'0','total'=>'0'];
$pdf=nativePdf(); $pdf->render(['meta'=>['module'=>'sales','controller'=>'invoice'],'document'=>['invoiceid'=>1,'contactid'=>1],'template'=>[],'positions'=>[$position],'positionSets'=>[],'settings'=>['showPrices'=>false],'extra'=>[],'clientId'=>0],fn($key)=>$key);
file_put_contents($output.'/same-fields.pdf',$pdf->bytes());
$process=proc_open(['pdftotext','-raw',$output.'/same-fields.pdf','-'],[1=>['pipe','w'],2=>['pipe','w']],$pipes);
$text=stream_get_contents($pipes[1]); fclose($pipes[1]); $errors=stream_get_contents($pipes[2]); fclose($pipes[2]);
nativeCheck(proc_close($process) === 0 && substr_count(preg_replace('/\s+/u','',$text),'DUPLICATE-42') === 3,'Equal SKU/title/description were suppressed in no-price output: '.$errors);
$duplicateHeaders=[];
for ($lines=45; $lines<=75; $lines++) {
    $pdf=nativePdf();
    $payload=['meta'=>['module'=>'sales','controller'=>'invoice'],'document'=>['invoiceid'=>1,'contactid'=>1,'header'=>str_repeat('Header line<br>',$lines)],'template'=>[],'positions'=>[$position],'positionSets'=>[],'settings'=>['showPrices'=>false],'extra'=>[],'clientId'=>0];
    $pdf->render($payload,fn($key)=>$key === 'DOCUMENTS_POSITION' ? 'Position' : $key);
    $path=$output.'/header-flow-'.$lines.'.pdf'; file_put_contents($path,$pdf->bytes());
    $process=proc_open(['pdftotext','-layout',$path,'-'],[1=>['pipe','w'],2=>['pipe','w']],$pipes);
    $text=stream_get_contents($pipes[1]); fclose($pipes[1]); $errors=stream_get_contents($pipes[2]); fclose($pipes[2]);
    if (proc_close($process) !== 0) throw new RuntimeException('Cannot inspect long-header PDF: '.$errors);
    foreach (explode("\f",$text) as $page) if (substr_count($page,'Position') > 1) $duplicateHeaders[]=$lines;
}
nativeCheck(!$duplicateHeaders,'Duplicate table heads after long HTML: '.implode(',',$duplicateHeaders));
$pdf=nativePdf();
foreach (['freesans','dejavusans'] as $i=>$family) foreach (['','B','I','BI'] as $j=>$style) {
    $font=$pdf->font->insert($pdf->pon,$family,$style,10);
    nativeCheck(($font['fakestyle'] ?? '') === '','Original font face silently synthesized');
    $pdf->page->addContent($font['out'].$pdf->getTextCell(txt:'Original '.$family.' '.$style.' ä Ω €',posx:15,posy:40+($i*4+$j)*12,width:180,halign:'L',drawcell:false));
}
$bytes=$pdf->bytes(); DEEC_Pdf::writePdfBytes($bytes,$output.'/.pdf-staging-exact');
nativeCheck(file_get_contents($output.'/.pdf-staging-exact') === $bytes && !file_exists($output.'/_pdf-staging-exact'),'Exact staging name or bytes changed');
DEEC_Pdf::assertCompletePdfFile($output.'/.pdf-staging-exact');
file_put_contents($output.'/fonts.pdf',$bytes);
class NativeShortWriteStream
{
    public $context;
    public static string $data='';
    public static bool $zero=false;
    public static bool $flush=true;
    public static int $closed=0;
    public function stream_open($path,$mode,$options,&$opened): bool { self::$data=''; return true; }
    public function stream_write(string $data): int { if (self::$zero) return 0; $length=min(7,strlen($data)); self::$data.=substr($data,0,$length); return $length; }
    public function stream_flush(): bool { return self::$flush; }
    public function stream_close(): void { self::$closed++; }
    public function stream_stat(): array { return []; }
}
stream_wrapper_register('nativewrite',NativeShortWriteStream::class);
try {
    DEEC_Pdf::writePdfBytes($bytes,'nativewrite://short');
    nativeCheck(NativeShortWriteStream::$data === $bytes && NativeShortWriteStream::$closed === 1,'Short writes lost PDF bytes or the stream');
    NativeShortWriteStream::$zero=true; $rejected=false;
    try { DEEC_Pdf::writePdfBytes($bytes,'nativewrite://zero'); } catch (RuntimeException $error) { $rejected=$error->getMessage()==='PDF staging write failed'; }
    nativeCheck($rejected && NativeShortWriteStream::$closed === 2,'Zero-byte write ignored or leaked stream');
    NativeShortWriteStream::$zero=false; NativeShortWriteStream::$flush=false; $rejected=false;
    try { DEEC_Pdf::writePdfBytes($bytes,'nativewrite://flush'); } catch (RuntimeException $error) { $rejected=$error->getMessage()==='PDF staging flush failed'; }
    nativeCheck($rejected && NativeShortWriteStream::$closed === 3,'Flush failure ignored or leaked stream');
} finally { stream_wrapper_unregister('nativewrite'); }
$before=hash_file('sha256',$output.'/.pdf-staging-exact');
foreach (['','not a PDF',"%PDF-1.4\nmissing EOF"] as $invalid) {
    $rejected=false; try { DEEC_Pdf::writePdfBytes($invalid,$output.'/.pdf-staging-exact'); } catch (RuntimeException $error) { $rejected=true; }
    nativeCheck($rejected && hash_file('sha256',$output.'/.pdf-staging-exact') === $before,'Incomplete bytes replaced existing file');
}
echo 'PASS: '.$checks." native image/resource/font/output checks; exact staging, short/failed writes and unchanged existing bytes\n";
