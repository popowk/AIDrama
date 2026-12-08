<?php
namespace App\Services;

/** Bounded diagnostic log independent of MySQL. Never store exception messages,
 * request URLs, arguments, credentials, SQL, response bodies or script content.
 */
final class DiagnosticLog
{
    private const MAX_ROWS=1000;
    private const MAX_BYTES=4194304;
    private const RETENTION=7*86400;
    private const CATEGORIES=['model_discovery','generation','image','system_update','application'];

    private static function safeToken(mixed $value):string
    {
        return is_string($value)&&strlen($value)<=200&&preg_match('~^[A-Za-z0-9_.:\\\\-]+$~D',$value)?$value:'';
    }

    private static function row(array $data):?array
    {
        $id=$data['incident']??'';
        $category=$data['category']??'';
        $time=$data['time']??0;
        if(!is_string($id)||!preg_match('/^[a-f0-9]{10,24}$/D',$id)||
            !in_array($category,self::CATEGORIES,true)||!is_int($time)||$time<=0)return null;
        $out=['incident'=>$id,'category'=>$category,'time'=>$time];
        foreach(['kind','stage','exception','source','php','curl','sql_state','component','hint'] as $key)
            $out[$key]=self::safeToken($data[$key]??'');
        foreach(['project_id','job_id','asset_id','curl_errno','http_status'] as $key)
            $out[$key]=max(0,(int)($data[$key]??0));
        $out['legacy']=($data['legacy']??false)===true;
        return $out;
    }

    private static function locked(callable $action):mixed
    {
        $dir=storage_path('logs');
        if(!is_dir($dir)&&!@mkdir($dir,0750,true)&&!is_dir($dir))
            throw new \RuntimeException('日志目录不可写');
        $path=$dir.'/diagnostics.jsonl';
        if(is_link($path))throw new \RuntimeException('诊断日志路径异常');
        $handle=@fopen($path,'c+b');
        if(!$handle)throw new \RuntimeException('诊断日志不可写');
        try{
            @chmod($path,0600);
            if(!flock($handle,LOCK_EX))throw new \RuntimeException('无法锁定诊断日志');
            $size=fstat($handle)['size']??0;
            if($size>self::MAX_BYTES){
                fseek($handle,-self::MAX_BYTES,SEEK_END);
                fgets($handle); // skip a potentially partial first row
            }else rewind($handle);
            $rows=[];$cutoff=time()-self::RETENTION;
            while(($line=fgets($handle,8192))!==false){
                $decoded=json_decode($line,true);
                if(!is_array($decoded))continue;
                $row=self::row($decoded);
                if($row&&$row['time']>=$cutoff)$rows[]=$row;
            }
            $rows=array_slice($rows,-self::MAX_ROWS);
            [$rows,$result,$write]=$action($rows);
            if($write||$size>self::MAX_BYTES||count($rows)>=self::MAX_ROWS){
                $rows=array_slice($rows,-self::MAX_ROWS);
                $buffer='';
                foreach($rows as $row)$buffer.=json_encode($row,JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR)."\n";
                rewind($handle);
                if(!ftruncate($handle,0)||fwrite($handle,$buffer)!==strlen($buffer)||!fflush($handle))
                    throw new \RuntimeException('诊断日志写入失败');
            }
            return $result;
        }finally{flock($handle,LOCK_UN);fclose($handle);}
    }

    public static function record(string $category,string $incident,?\Throwable $error=null,array $context=[]):void
    {
        try{
            $data=$context;
            $data['category']=$category;$data['incident']=$incident;$data['time']=time();
            $data['php']=PHP_VERSION;
            $data['curl']=function_exists('curl_version')?(curl_version()['version']??''):'';
            if($error){
                $data['exception']=get_class($error);
                $data['source']=basename($error->getFile()).':'.$error->getLine();
                foreach($error->getTrace() as $frame){
                    if(!isset($frame['class'],$frame['function']))continue;
                    if(str_starts_with($frame['class'],'GuzzleHttp\\')||str_starts_with($frame['class'],'Illuminate\\Http\\')){
                        $data['component']=$frame['class'].'::'.$frame['function'];break;
                    }
                }
                // Only fixed classifications are derived from the private message.
                // No substring of a provider-controlled message is persisted.
                $message=$error->getMessage();
                $data['hint']=match(true){
                    preg_match('/header.*(?:invalid|malformed|must be)/i',$message)===1=>'invalid_header',
                    preg_match('/(?:CURLOPT|cURL option|curl_setopt)/i',$message)===1=>'curl_option',
                    preg_match('/(?:URI|URL).*(?:invalid|malformed)/i',$message)===1=>'invalid_uri',
                    preg_match('/(?:proxy|handler).*(?:invalid|must be)/i',$message)===1=>'invalid_transport',
                    $error instanceof \TypeError=>'type_error',
                    $error instanceof \ValueError=>'value_error',
                    $error instanceof \InvalidArgumentException=>'invalid_argument',
                    default=>'',
                };
            }
            $row=self::row($data);
            if(!$row)return;
            self::locked(static function(array $rows)use($row){
                $rows[]=$row;return [$rows,null,true];
            });
        }catch(\Throwable $ignored){
            // Diagnostic storage must never replace the original business error.
            error_log('[AIDrama] diagnostic log unavailable');
        }
    }

    public static function recent(string $query='',string $category=''):array
    {
        return self::locked(static function(array $rows)use($query,$category){
            $filtered=array_values(array_filter(array_reverse($rows),static function($row)use($query,$category){
                if($category!==''&&$row['category']!==$category)return false;
                if($query==='')return true;
                return str_contains(strtolower(implode(' ',array_filter($row,'is_string'))),strtolower($query));
            }));
            // Rewrites retained rows to enforce expiry even without new errors.
            return [$rows,$filtered,true];
        });
    }

    public static function clear(bool $all):int
    {
        return self::locked(static function(array $rows)use($all){
            // Expired rows have already been filtered by locked().
            return [$all?[]:$rows,$all?count($rows):0,true];
        });
    }

    /** Read-only historical search, exact incident only, limited to last 2 MiB.
     * Whitelist known metadata, do not expose framework log lines or raw messages.
     */
    public static function legacy(string $incident):?array
    {
        if(!preg_match('/^[a-f0-9]{10,24}$/D',$incident))return null;
        $path=storage_path('logs/laravel.log');
        if(!is_file($path)||is_link($path))return null;
        $fp=@fopen($path,'rb');if(!$fp)return null;
        try{
            $size=fstat($fp)['size']??0;
            if($size>2097152){fseek($fp,-2097152,SEEK_END);fgets($fp);}
            $body=stream_get_contents($fp,2097152);
            foreach(array_reverse(explode("\n",(string)$body)) as $line){
                if(!str_contains($line,$incident))continue;
                if(!preg_match('/^\[([0-9-]+ [0-9:]+)\].*?(Model discovery request component failed|Storyboard generation failed|Asset image task failed) (\{.*\})(?: \[\])?\s*$/D',$line,$m))continue;
                $ctx=json_decode($m[3],true);
                if(!is_array($ctx)||($ctx['incident']??'')!==$incident)continue;
                $ctx['category']=match($m[2]){
                    'Model discovery request component failed'=>'model_discovery',
                    'Storyboard generation failed'=>'generation',
                    default=>'image',
                };
                $ctx['time']=strtotime($m[1])?:time();$ctx['legacy']=true;
                return self::row($ctx);
            }
            return null;
        }finally{fclose($fp);}
    }
}
