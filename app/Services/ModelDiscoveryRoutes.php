<?php
namespace App\Services;

/** Same-origin, read-only model discovery plans. Never forward keys to another host. */
final class ModelDiscoveryRoutes
{
    public static function plans(array $endpoint,string $kind):array
    {
        $origin=$endpoint['origin'];
        $host=$endpoint['host'];
        $path=substr($endpoint['base'],strlen($origin));
        // Users often paste the full inference or list endpoint, not a base.
        $path=preg_replace('~/(?:chat/completions|images/generations|responses|models)$~D','',$path);
        $paths=[];
        $known=[
            'api.openai.com'=>'/v1',
            'openrouter.ai'=>'/api/v1',
            'api.deepseek.com'=>'',
            'api.siliconflow.cn'=>'/v1',
            'api.siliconflow.com'=>'/v1',
            'api.moonshot.cn'=>'/v1',
            'api.moonshot.ai'=>'/v1',
            'open.bigmodel.cn'=>'/api/paas/v4',
            'api.minimaxi.com'=>'/v1',
            'api.minimax.io'=>'/v1',
            'api.groq.com'=>'/openai/v1',
            'api.mistral.ai'=>'/v1',
            'api.x.ai'=>'/v1',
            'dashscope.aliyuncs.com'=>'/compatible-mode/v1',
            'dashscope-intl.aliyuncs.com'=>'/compatible-mode/v1',
            'dashscope-us.aliyuncs.com'=>'/compatible-mode/v1',
            'ark.cn-beijing.volces.com'=>'/api/v3',
        ];
        if($host==='generativelanguage.googleapis.com'&&in_array($path,['','/v1','/v1beta','/v1beta/openai'],true)){
            return [
                ['url'=>$origin.'/v1beta/openai/models','base'=>$origin.'/v1beta/openai','protocol'=>'openai','compatible'=>true],
                ['url'=>$origin.'/v1beta/models','base'=>$origin.'/v1beta/openai','protocol'=>'gemini','compatible'=>true],
            ];
        }
        if($host==='api.anthropic.com'&&in_array($path,['','/v1','/v1/messages'],true)){
            return [['url'=>$origin.'/v1/models','base'=>$origin.'/v1','protocol'=>'anthropic','compatible'=>false]];
        }
        if($path===''&&array_key_exists($host,$known))$paths[]=$known[$host];
        $paths[]=$path;
        // Bounded fallback, without guessing arbitrary tenant paths or hosts.
        if($path==='')$paths=array_merge($paths,['/v1','/api/v1','/openai/v1']);
        elseif($path==='/api'||$path==='/openai'||$path==='/compatible-mode')$paths[]=$path.'/v1';
        elseif(!preg_match('~/(?:v[0-9]+(?:beta[0-9]*)?|v[0-9]+/openai)$~D',$path))$paths[]=$path.'/v1';
        $plans=[];
        foreach(array_slice(array_unique($paths),0,4) as $candidate){
            $plans[]=['url'=>$origin.$candidate.'/models','base'=>$origin.$candidate,'protocol'=>'openai','compatible'=>true];
        }
        return $plans;
    }

    public static function headers(string $protocol,string $key):array
    {
        return match($protocol){
            'gemini'=>['x-goog-api-key'=>$key],
            'anthropic'=>['x-api-key'=>$key,'anthropic-version'=>'2023-06-01'],
            default=>['Authorization'=>'Bearer '.$key],
        };
    }

    public static function ids(mixed $payload,string $protocol,string $kind):array
    {
        if(!is_array($payload))return [];
        $list=$payload['data']['models']??$payload['data']??$payload['models']??(array_is_list($payload)?$payload:[]);
        if(!is_array($list)||!array_is_list($list))return [];
        $ids=[];
        foreach(array_slice($list,0,1000) as $entry){
            if($protocol==='gemini'&&is_array($entry)){
                $methods=$entry['supportedGenerationMethods']??[];
                if($kind==='text'&&is_array($methods)&&$methods!==[]&&!in_array('generateContent',$methods,true))continue;
            }
            $id=is_string($entry)?$entry:(is_array($entry)?($entry['id']??$entry['model']??$entry['name']??null):null);
            if(!is_string($id))continue;
            if($protocol==='gemini')$id=preg_replace('~^models/~','',$id);
            $id=trim($id);
            if($id===''||mb_strlen($id)>191||preg_match('/[\x00-\x20\x7f]/',$id))continue;
            $ids[$id]=$id;
        }
        return array_values($ids);
    }
}
