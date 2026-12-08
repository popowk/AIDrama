<?php
declare(strict_types=1);
$root=sys_get_temp_dir().'/aidrama-diagnostic-'.bin2hex(random_bytes(8));
function storage_path(string $path=''):string{
    return $GLOBALS['root'].'/'.$path;
}
require dirname(__DIR__).'/app/Services/DiagnosticLog.php';
use App\Services\DiagnosticLog;

function checkDiagnostic(bool $condition,string $message):void{
    if(!$condition)throw new RuntimeException($message);
}
try{
    $incident='aebbd096296d';
    $error=new InvalidArgumentException('Header value invalid: private-key-SECRET');
    DiagnosticLog::record('model_discovery',$incident,$error,['kind'=>'text','stage'=>'openai','curl_errno'=>0,'api_key'=>'private-key-SECRET']);
    $rows=DiagnosticLog::recent($incident);
    checkDiagnostic(count($rows)===1&&$rows[0]['exception']==='InvalidArgumentException'&&
        $rows[0]['hint']==='invalid_header'&&$rows[0]['source']!=='','diagnostic metadata was not recorded');
    $path=storage_path('logs/diagnostics.jsonl');
    checkDiagnostic(!str_contains(file_get_contents($path),'private-key-SECRET'),'raw secrets must never be stored');
    checkDiagnostic(count(DiagnosticLog::recent('','image'))===0,'category filter');
    $old=$rows[0];$old['time']=time()-8*86400;$old['incident']='abcdef123456';
    file_put_contents($path,json_encode($old)."\n",FILE_APPEND);
    checkDiagnostic(count(DiagnosticLog::recent())===1&&!str_contains(file_get_contents($path),'abcdef123456'),'7-day retention');
    $legacyId='123456abcdef';
    $legacy=['incident'=>$legacyId,'exception'=>'GuzzleHttp\\Exception\\ConnectException','source'=>'CurlFactory.php:99','kind'=>'text','stage'=>'openai','reason'=>'private-key-SECRET','curl_errno'=>28];
    $legacyPath=storage_path('logs/laravel.log');
    file_put_contents($legacyPath,'['.date('Y-m-d H:i:s').'] production.WARNING: Model discovery request component failed '.json_encode($legacy)." []\n");
    $historic=DiagnosticLog::legacy($legacyId);
    checkDiagnostic($historic&&$historic['legacy']&&$historic['exception']===$legacy['exception']&&$historic['curl_errno']===28,'legacy incident lookup');
    checkDiagnostic(!str_contains(json_encode($historic),'private-key-SECRET'),'legacy lookup is redacted');
    $buffer='';
    for($i=0;$i<1005;$i++){
        $row=$rows[0];$row['incident']=sprintf('%012x',$i+100);
        $buffer.=json_encode($row)."\n";
    }
    file_put_contents($path,$buffer);
    checkDiagnostic(count(DiagnosticLog::recent())===1000,'record count is bounded');
    DiagnosticLog::clear(false);
    checkDiagnostic(count(DiagnosticLog::recent())===1000,'expired cleanup preserves recent records');
    checkDiagnostic(DiagnosticLog::clear(true)===1000&&DiagnosticLog::recent()===[],'confirmed clear only clears structured log');
    checkDiagnostic(is_file($legacyPath)&&DiagnosticLog::legacy($legacyId)!==null,'legacy Laravel log remains untouched');
    echo "Diagnostic log privacy, search, retention, record cap and cleanup passed\n";
}finally{
    if(is_dir($root)){
        $iter=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST);
        foreach($iter as $file){if($file->isLink()||!$file->isDir())unlink($file->getPathname());else rmdir($file->getPathname());}
        rmdir($root);
    }
}
