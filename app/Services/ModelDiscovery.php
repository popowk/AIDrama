<?php
namespace App\Services;

use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Detects OpenAI-compatible /v1/models without persisting a probe key or
 * trusting redirects, private network endpoints or arbitrary provider errors.
 * Listing a model does NOT guarantee endpoint/capability/credit availability.
 */
final class ModelDiscovery
{
    public function discover(string $kind,string $base,?string $suppliedKey):array
    {
        if(!in_array($kind,['text','image'],true))
            throw new RuntimeException('模型类别无效');

        $endpoint=ModelEndpoint::parse($base);
        $base=$endpoint['base'];

        $saved=ScopedSettings::models(true);
        $storedBase=(string)($saved['ai.'.$kind.'.api_base']??'');
        if($kind==='text'&&$storedBase==='')$storedBase=(string)($saved['ai.api_base']??'');
        $key=trim((string)$suppliedKey);
        if($key==='') {
            $storedCanonical='';
            if($storedBase!==''){
                try{$storedCanonical=ModelEndpoint::parse($storedBase)['base'];}
                catch(RuntimeException $e){}
            }
            if($storedCanonical!==$base)
                throw new RuntimeException('接口地址已修改，请先填写新 API Key 后检测；保存过的密钥仅用于原来的接口地址');
            $encrypted=(string)($saved['ai.'.$kind.'.api_key']??'');
            if($kind==='text'&&$encrypted==='')$encrypted=(string)($saved['ai.api_key']??'');
            if($encrypted==='')throw new RuntimeException('请先输入 API Key 或保存模型配置后检测');
            try{$key=Crypt::decryptString($encrypted);}
            catch(\Throwable $e){throw new RuntimeException('已保存的 API Key 无法解密，请重新输入');}
        }

        // Reject malformed authorization headers before the request library
        // tries to build them. Never include the key in diagnostics.
        if(preg_match('/[^\x21-\x7e]/',$key))
            throw new RuntimeException('API Key 包含空格、换行或非 ASCII 字符，请重新复制纯密钥（不含 Bearer 前缀）');
        try{$transport=ModelEndpoint::options($endpoint);}
        catch(RuntimeException $e){throw $e;}
        catch(\Throwable $e){
            throw new RuntimeException(self::componentIssue($e,$kind,'transport'));
        }
        $all=[];$used=null;$issues=[];$lastStatus=0;
        $deadline=microtime(true)+30;
        foreach(ModelDiscoveryRoutes::plans($endpoint,$kind) as $plan){
            $remaining=(int)ceil($deadline-microtime(true));
            if($remaining<=0)break;
            try{
                $response=Http::withHeaders(ModelDiscoveryRoutes::headers($plan['protocol'],$key))
                    ->acceptJson()->withoutRedirecting()
                    ->connectTimeout(min(6,$remaining))->timeout(min(10,$remaining))
                    ->withOptions($transport)->get($plan['url']);
            }catch(\Illuminate\Http\Client\ConnectionException $e){
                $issues[]=self::componentIssue($e,$kind,$plan['protocol']);
                // Alternate URL paths cannot repair a failed connection to the
                // exact same origin. Never disable TLS or retry on another host.
                break;
            }catch(\Throwable $e){
                $issues[]=self::componentIssue($e,$kind,$plan['protocol']);
                break;
            }
            $status=$response->status();$lastStatus=$status;
            $route=(string)parse_url($plan['url'],PHP_URL_PATH);
            if(!$response->successful()){
                $issues[]=$route.'：HTTP '.$status;
                if($status===429||($status>=300&&$status<400))break;
                // Native and compatible Gemini endpoints use different auth.
                // For other providers do not spray a rejected key over routes.
                if(in_array($status,[401,403],true)&&$endpoint['host']!=='generativelanguage.googleapis.com')break;
                continue;
            }
            if(strlen($response->body())>1048576){
                $issues[]=$route.'：模型列表响应过大';
                break;
            }
            $all=ModelDiscoveryRoutes::ids($response->json(),$plan['protocol'],$kind);
            if($all!==[]){$used=$plan;break;}
            $issues[]=$route.'：未返回可识别的模型列表';
        }
        if(!$used){
            $details=implode('；',array_unique($issues));
            if(!str_contains($details,'诊断编号')){
                $incident=bin2hex(random_bytes(6));
                DiagnosticLog::record('model_discovery',$incident,null,['kind'=>$kind,'stage'=>'response','http_status'=>$lastStatus]);
                $details.='；诊断编号 '.$incident;
            }
            throw new RuntimeException('模型列表检测未成功（'.$details.'）。请核对服务商的 Base URL、密钥及模型列表权限');
        }
        $imageName=static fn(string $id):bool=>(bool)preg_match(
            '/gpt[-_.]?image|dall[-_.]?e|image|imagen|flux|seedream|ideogram|qwen[-_.]?image/i',$id
        );
        $relevant=array_values(array_filter($all,
            $kind==='image'?$imageName:static fn($name)=>!$imageName($name)));
        if(!$relevant)$relevant=$all;
        return [
            'models'=>$relevant,
            'all_models'=>$all,
            'kind'=>$kind,
            'api_base'=>$used['base'],
            'protocol'=>$used['protocol'],
            'generation_compatible'=>$used['compatible'],
            'hint'=>$used['compatible']
                ?count($all).' 个接口报告的模型；实际生成仍取决于服务商的接口能力及权限。'
                :'已检测原生 Anthropic 模型列表；当前生成模块需要 OpenAI 兼容接口，不能直接使用原生 Messages API。',
        ];
    }

    private static function componentIssue(\Throwable $error,string $kind,string $stage):string
    {
        $code=self::curlCode($error);
        $id=bin2hex(random_bytes(6));
        DiagnosticLog::record('model_discovery',$id,$error,['kind'=>$kind,'stage'=>$stage,'curl_errno'=>$code]);
        // No URLs, headers, exception messages, request bodies or credentials.
        Log::warning('Model discovery request component failed',[
            'incident'=>$id,'kind'=>$kind,'stage'=>$stage,
            'exception'=>get_class($error),'curl_errno'=>$code,
            'source'=>basename($error->getFile()).':'.$error->getLine(),
            'php'=>PHP_VERSION,'curl'=>function_exists('curl_version')?(curl_version()['version']??'unknown'):'unavailable',
            'curl_extension'=>extension_loaded('curl'),
        ]);
        if($code)$reason=self::connectionIssue($error);
        elseif(!extension_loaded('curl')||!function_exists('curl_init')||!function_exists('curl_version'))
            $reason='当前 PHP 运行环境缺少可用的 cURL 扩展';
        elseif($error instanceof \InvalidArgumentException||$error instanceof \ValueError||$error instanceof \TypeError)
            $reason='HTTP 请求参数或组件兼容性异常';
        else $reason='HTTP 请求组件异常（未确认是证书问题）';
        return $reason.'；诊断编号 '.$id;
    }

    private static function curlCode(\Throwable $error):int
    {
        for($e=$error;$e!==null;$e=$e->getPrevious()){
            if(method_exists($e,'getHandlerContext')){
                $context=$e->getHandlerContext();
                if(!empty($context['errno']))return (int)$context['errno'];
            }
            if(preg_match('/cURL error (\d+)/i',$e->getMessage(),$m))
                return (int)$m[1];
        }
        return 0;
    }

    private static function connectionIssue(\Throwable $error):string
    {
        // Only expose classified failures, never raw request URLs, keys or
        // provider response contents.
        $code=self::curlCode($error);
        $reason=match($code){
            1,3,4,43,48,49=>'cURL 请求选项或 URL 不兼容，请检查 PHP 与 libcurl 版本',
            5,6=>'DNS 解析失败',
            7=>'服务器连接失败或端口不可达',
            28=>'连接或响应超时',
            35,51,58,60,77,83,90,91=>'TLS 握手或证书验证失败，请检查证书链和服务器 CA',
            52,55,56=>'远端连接中断',
            default=>'网络连接失败，请检查服务器出站网络及 PHP cURL',
        };
        return $reason.($code?'（cURL '.$code.'）':'');
    }
}
