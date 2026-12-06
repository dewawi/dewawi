<?php

if (PHP_SAPI !== 'cli' || !isset($root,$output) || !str_starts_with($output,'/tmp/dewawi-positionset-review-')) { http_response_code(404); exit; }
// Historical comparison only: the frozen engine is extracted outside the application checkout.
$legacy=$output.'/legacy'; mkdir($legacy,0700);
$archive=proc_open(['git','-C',$root,'archive','33903c24','library/Tcpdf'],[0=>['file','/dev/null','r'],1=>['pipe','w'],2=>['pipe','w']],$archivePipes);
$extract=proc_open(['tar','-xf','-','-C',$legacy],[0=>['pipe','r'],1=>['file','/dev/null','w'],2=>['pipe','w']],$extractPipes);
stream_copy_to_stream($archivePipes[1],$extractPipes[0]); fclose($archivePipes[1]); fclose($extractPipes[0]);
$error=stream_get_contents($archivePipes[2]).stream_get_contents($extractPipes[2]); fclose($archivePipes[2]); fclose($extractPipes[2]);
$archiveExit=proc_close($archive); $extractExit=proc_close($extract);
if ($archiveExit !== 0 || $extractExit !== 0) throw new RuntimeException('Historical PDF baseline is unavailable: '.$error);
require_once $legacy.'/library/Tcpdf/config/tcpdf_config.php';
require_once $legacy.'/library/Tcpdf/tcpdf.php';
