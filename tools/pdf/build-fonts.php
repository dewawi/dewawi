<?php

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
// Explicit offline build; Composer scripts and HTTP requests never generate fonts.
require dirname(__DIR__,2).'/vendor/autoload.php';
$output = rtrim($argv[1] ?? '', '/');
if ($output === '' || $output[0] !== '/' || file_exists($output) || realpath(dirname($output)) !== dirname($output)) throw new InvalidArgumentException('Choose a new output directory with a canonical existing parent');
$source = __DIR__.'/font-sources';
$expected = json_decode(file_get_contents($source.'/sources.json'),true,512,JSON_THROW_ON_ERROR);
foreach ($expected['files'] as $path => $sha256) if (hash_file('sha256',$source.'/'.$path) !== $sha256) throw new RuntimeException('Font source checksum mismatch: '.$path);
mkdir($output,0755);
$scratch = $output.'/.source'; mkdir($scratch,0700);
try {
    foreach ($expected['ttf_programs'] as $name => $sha256) {
        $bytes = gzuncompress(file_get_contents($source.'/'.$name.'.z'));
        if ($bytes === false || hash('sha256',$bytes) !== $sha256) throw new RuntimeException('Original TTF program checksum mismatch: '.$name);
        $path = $scratch.'/'.$name.'.ttf';
        if (file_put_contents($path,$bytes) !== strlen($bytes)) throw new RuntimeException('Font source write failed');
        new Com\Tecnick\Pdf\Font\Import($path,$output);
    }
    foreach (glob($source.'/core/*.afm') as $path) new Com\Tecnick\Pdf\Font\Import($path,$output);
} finally {
    foreach (glob($scratch.'/*.ttf') as $path) unlink($path);
    rmdir($scratch);
}
$hashes = [];
foreach (glob($output.'/*') as $path) $hashes[basename($path)] = hash_file('sha256',$path);
ksort($hashes);
foreach (array_keys($expected['files']) as $path) {
    if (str_starts_with($path,'notices/')) $relative = substr($path,8);
    elseif (in_array($path,['core/LICENSE','core/README.md','core/VERSION'],true)) $relative = $path;
    else continue;
    $target = $output.'/licenses/'.$relative;
    if (!is_dir(dirname($target))) mkdir(dirname($target),0755,true);
    if (!copy($source.'/'.$path,$target)) throw new RuntimeException('Font notice copy failed');
}
file_put_contents($output.'/sources.json',json_encode(['engine'=>'tecnickcom/tc-lib-pdf 8.90.1','importer'=>'tecnickcom/tc-lib-pdf-font 4.10.2','sources'=>$expected,'generated'=>$hashes],JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES)."\n");
echo 'PASS: '.count($expected['ttf_programs']).' unchanged TTF programs and '.count(glob($source.'/core/*.afm'))." core font faces imported offline\n";
