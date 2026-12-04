<?php
declare(strict_types=1);
require dirname(__DIR__).'/vendor/autoload.php';
$app=require dirname(__DIR__).'/bootstrap/app.php';
$app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();
set_exception_handler(static function(\Throwable $e):void{
    fwrite(STDERR,'Model discovery smoke failed: '.$e->getMessage()."\n");
    exit(1);
});

use App\Services\ModelDiscovery;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

function verifyModel(bool $ok,string $what):void
{
    if(!$ok)throw new RuntimeException('Model detection regression: '.$what);
}
$service=new ModelDiscovery();
config()->set('app.key','base64:'.base64_encode(str_repeat('z',32)));
app()->forgetInstance('encrypter');
$base='https://api.openai.com/v1';
DB::table('settings')->updateOrInsert(['key'=>'ai.image.api_base'],[
    'value'=>$base,'updated_at'=>now(),
]);
DB::table('settings')->updateOrInsert(['key'=>'ai.image.api_key'],[
    'value'=>Crypt::encryptString('saved-image-key'),'updated_at'=>now(),
]);

// Probe with saved encrypted key, then explicit unsaved key. No model call or
// settings write should happen; only /models is requested.
$seen=[];
Http::fake(function($request)use(&$seen){
    $seen[]=[
        'url'=>$request->url(),
        'authorization'=>$request->header('Authorization')[0]??'',
        'method'=>$request->method(),
    ];
    return Http::response([
        'object'=>'list',
        'data'=>[
            ['id'=>'gpt-4.1'],['id'=>'gpt-image-2'],['id'=>'gpt-image-1'],
            ['id'=>'deepseek-chat'],['id'=>'gemini-3-pro-image'],
        ],
    ],200);
});
$images=$service->discover('image',$base,null);
verifyModel(in_array('gpt-image-2',$images['models'],true),'image model classification');
verifyModel(!in_array('deepseek-chat',$images['models'],true),'image dropdown prioritizes image models');
verifyModel(count($images['all_models'])===5,'all providers remain selectable');
verifyModel($seen[0]['method']==='GET'&&$seen[0]['url']===$base.'/models','standard GET /v1/models request');
verifyModel($seen[0]['authorization']==='Bearer saved-image-key','saved encrypted key used on matching URL');
$text=$service->discover('text',$base,'temporary-unsaved-key');
verifyModel(in_array('deepseek-chat',$text['models'],true)&&
    !in_array('gpt-image-1',$text['models'],true),'text model classification');
verifyModel($seen[1]['authorization']==='Bearer temporary-unsaved-key','temporary key used only for detection');

// The transient key must never overwrite the encrypted stored key.
$encrypted=DB::table('settings')->where('key','ai.image.api_key')->value('value');
verifyModel(Crypt::decryptString($encrypted)==='saved-image-key','detection does not save probe key');

$blocked=false;
try{$service->discover('image','https://attacker.example/v1',null);}
catch(RuntimeException $e){$blocked=str_contains($e->getMessage(),'密钥');}
verifyModel($blocked,'saved API key cannot be sent to a changed origin');

$blocked=false;
try{$service->discover('text','http://127.0.0.1/v1','unsafe');}
catch(RuntimeException $e){$blocked=true;}
verifyModel($blocked,'reject private HTTP model probe before request');

$blocked=false;
try{$service->discover('image','https://127.0.0.1/v1','unsafe');}
catch(RuntimeException $e){$blocked=true;}
verifyModel($blocked,'reject loopback HTTPS model probe before request');


// Direct public IP and a custom HTTPS port are legitimate model origins.
// HTTP is faked: no real API key or chargeable model request is used here.
$service->discover('text','https://1.1.1.1:8443/v1/','ci-key');
verifyModel(end($seen)['url']==='https://1.1.1.1:8443/v1/models','custom HTTPS port and public IP');
$service->discover('text','https://1.1.1.1','ci-key');
verifyModel(end($seen)['url']==='https://1.1.1.1/models','empty API base path');
$service->discover('text','https://api.openai.com:8443/v1','ci-key');
verifyModel(end($seen)['url']==='https://api.openai.com:8443/v1/models','domain with custom port');
$before=count($seen);
foreach([
    'https://10.1.1.1:8443/v1','https://169.254.169.254/v1',
    'https://100.64.0.1/v1','https://192.168.0.1/v1',
    'https://[::1]:8443/v1','https://[::ffff:7f00:1]/v1',
    'https://224.1.1.1/v1','https://127.1/v1','https://2130706433/v1',
    'https://api.openai.com/v1?key=foo','https://name:pass@api.openai.com/v1',
    'https://api.openai.com/v1#fragment','http://1.1.1.1:8080/v1',
    'https://api.openai.com:65536/v1','https://api.openai.com/v1/../api',
] as $unsafe){
    $blocked=false;
    try{$service->discover('text',$unsafe,'ci-key');}
    catch(RuntimeException $e){$blocked=true;}
    verifyModel($blocked,'reject unsafe origin '.$unsafe);
}
verifyModel(count($seen)===$before,'unsafe origins cannot trigger HTTP requests');
verifyModel(\App\Services\ModelEndpoint::parse('https://api.openai.com:443/v1/')['base']===$base,
    'canonical saved address treats explicit default port and trailing slash consistently');


// Verify provider-specific paths without making external requests.
$plansFor=static fn($url,$kind='text')=>\App\Services\ModelDiscoveryRoutes::plans(
    \App\Services\ModelEndpoint::parse($url),$kind);
foreach([
    'https://api.openai.com'=>'https://api.openai.com/v1/models',
    'https://api.deepseek.com'=>'https://api.deepseek.com/models',
    'https://openrouter.ai'=>'https://openrouter.ai/api/v1/models',
    'https://api.siliconflow.cn'=>'https://api.siliconflow.cn/v1/models',
    'https://dashscope.aliyuncs.com'=>'https://dashscope.aliyuncs.com/compatible-mode/v1/models',
    'https://api.groq.com'=>'https://api.groq.com/openai/v1/models',
    'https://ark.cn-beijing.volces.com'=>'https://ark.cn-beijing.volces.com/api/v3/models',
    'https://api.moonshot.cn/v1/chat/completions'=>'https://api.moonshot.cn/v1/models',
    'https://1.1.1.1:8443/v1/models'=>'https://1.1.1.1:8443/v1/models',
] as $input=>$url)
    verifyModel($plansFor($input)[0]['url']===$url,'provider route '.$input);
$gemini=$plansFor('https://generativelanguage.googleapis.com/v1beta');
verifyModel(count($gemini)===2&&$gemini[0]['url']==='https://generativelanguage.googleapis.com/v1beta/openai/models'
    &&$gemini[1]['protocol']==='gemini','Google compatible and native discovery');
verifyModel(\App\Services\ModelDiscoveryRoutes::headers('gemini','ci-key')===['x-goog-api-key'=>'ci-key'],
    'Gemini key header is not a URL query parameter');
verifyModel(\App\Services\ModelDiscoveryRoutes::ids([
    'models'=>[['name'=>'models/gemini-flash','supportedGenerationMethods'=>['generateContent']],
        ['name'=>'models/embedding','supportedGenerationMethods'=>['embedContent']]],
],'gemini','text')===['gemini-flash'],'native Gemini model response');
$anthropic=$plansFor('https://api.anthropic.com');
verifyModel($anthropic[0]['protocol']==='anthropic'&&!$anthropic[0]['compatible'],
    'native Claude listing must not promise OpenAI generation compatibility');
verifyModel(\App\Services\ModelDiscoveryRoutes::headers('anthropic','ci-key')['x-api-key']==='ci-key',
    'Anthropic native auth');

Http::swap(new \Illuminate\Http\Client\Factory());
$probePaths=[];
Http::fake(function($request)use(&$probePaths){
    $probePaths[]=$request->url();
    if($request->url()==='https://1.1.1.1:8443/api/v1/models')
        return Http::response(['models'=>[['name'=>'gateway-chat'],['model'=>'gateway-image']]],200);
    return Http::response(['error'=>'not found'],404);
});
$adapted=$service->discover('text','https://1.1.1.1:8443','ci-only-key');
verifyModel($probePaths===[
    'https://1.1.1.1:8443/models','https://1.1.1.1:8443/v1/models',
    'https://1.1.1.1:8443/api/v1/models',
]&&$adapted['api_base']==='https://1.1.1.1:8443/api/v1'
    &&$adapted['models']===['gateway-chat'],'bounded same-origin route fallback and base URL adaptation');

Http::swap(new \Illuminate\Http\Client\Factory());
$failedCalls=0;
Http::fake(function($request)use(&$failedCalls){
    $failedCalls++;
    throw new \Illuminate\Http\Client\ConnectionException('cURL error 60: certificate verify failed, secret-test-value');
});
try{
    $service->discover('text','https://1.1.1.1/v1','ci-only-key');
    verifyModel(false,'TLS failure must not report successful detection');
}catch(RuntimeException $e){
    verifyModel(str_contains($e->getMessage(),'cURL 60')&&str_contains($e->getMessage(),'证书')
        &&!str_contains($e->getMessage(),'secret-test-value')&&$failedCalls===1,
        'safe classified TLS error without retry or leaking raw diagnostic text');
}

Http::swap(new \Illuminate\Http\Client\Factory());
$redirectCalls=0;
Http::fake(function($request)use(&$redirectCalls){
    $redirectCalls++;
    return Http::response('',302,['Location'=>'https://attacker.example/models']);
});
try{
    $service->discover('text','https://1.1.1.1','ci-only-key');
    verifyModel(false,'redirect must not be accepted');
}catch(RuntimeException $e){
    verifyModel($redirectCalls===1&&str_contains($e->getMessage(),'HTTP 302'),
        'redirect is blocked, no forwarding of bearer token');
}

// Non-ConnectionException errors used to be misleadingly reported as CA failures.
Http::swap(new \Illuminate\Http\Client\Factory());
Http::fake(function(){
    throw new \RuntimeException('cURL error 60: private raw diagnostic secret-test-value');
});
try{
    $service->discover('text','https://1.1.1.1/v1','ci-only-key');
    verifyModel(false,'request exception cannot become successful detection');
}catch(RuntimeException $e){
    verifyModel(str_contains($e->getMessage(),'cURL 60')&&
        str_contains($e->getMessage(),'诊断编号')&&
        !str_contains($e->getMessage(),'secret-test-value'),'classify wrapped curl failure without leaking raw details');
}
Http::swap(new \Illuminate\Http\Client\Factory());
Http::fake(function(){throw new \InvalidArgumentException('private component failure secret-test-value');});
try{
    $service->discover('text','https://1.1.1.1/v1','ci-only-key');
    verifyModel(false,'malformed component cannot become successful detection');
}catch(RuntimeException $e){
    verifyModel(str_contains($e->getMessage(),'组件兼容性')&&str_contains($e->getMessage(),'诊断编号')&&
        !str_contains($e->getMessage(),'secret-test-value')&&!str_contains($e->getMessage(),'CA 证书'),
        'generic component failure is not misclassified as CA');
}
Http::swap(new \Illuminate\Http\Client\Factory());
Http::fake();
try{
    $service->discover('text','https://1.1.1.1/v1',"Bearer test-key");
    verifyModel(false,'invalid authorization header must be rejected');
}catch(RuntimeException $e){
    verifyModel(str_contains($e->getMessage(),'纯密钥')&&!str_contains($e->getMessage(),'test-key'),
        'malformed key is rejected without exposure');
}
verifyModel(Http::recorded()->isEmpty(),'invalid key must not send HTTP request');

echo "Model /v1/models discovery, kind-aware selector, saved-key origin pinning and unsaved-key safety passed\n";
