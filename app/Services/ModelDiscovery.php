<?php
namespace App\Services;

use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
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

        $saved=DB::table('settings')->whereIn('key',[
            'ai.'.$kind.'.api_base','ai.'.$kind.'.api_key',
            'ai.api_base','ai.api_key',
        ])->pluck('value','key');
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

        $transport=ModelEndpoint::options($endpoint);
        $all=[];$used=null;$issues=[];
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
                $issues[]=self::connectionIssue($e);
                // Alternate URL paths cannot repair a failed connection to the
                // exact same origin. Never disable TLS or retry on another host.
                break;
            }catch(\Throwable $e){
                $issues[]='请求组件异常，请检查服务器 PHP cURL 和 CA 证书配置';
                break;
            }
            $status=$response->status();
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
        if(!$used)
            throw new RuntimeException('模型列表检测未成功（'.implode('；',array_unique($issues)).'）。请核对服务商的 Base URL、密钥及模型列表权限');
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

    private static function connectionIssue(\Throwable $error):string
    {
        // Only expose classified failures, never raw request URLs, keys or
        // provider response contents.
        $code=0;
        for($e=$error;$e!==null;$e=$e->getPrevious()){
            if(method_exists($e,'getHandlerContext')){
                $context=$e->getHandlerContext();
                if(!empty($context['errno'])){$code=(int)$context['errno'];break;}
            }
            if(preg_match('/cURL error (\d+)/i',$e->getMessage(),$m)){
                $code=(int)$m[1];break;
            }
        }
        $reason=match($code){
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
