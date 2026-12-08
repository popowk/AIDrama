<?php
declare(strict_types=1);
require dirname(__DIR__).'/vendor/autoload.php';

use App\Services\ModelEndpoint;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\CurlFactory;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Promise\FulfilledPromise;
use GuzzleHttp\Psr7\Response;

function verifyTransport(bool $ok,string $message):void{
    if(!$ok)throw new RuntimeException('Model transport regression: '.$message);
}

// Unlike Http::fake, this goes through the actual Guzzle cURL option
// validation and native handle initialization. No curl_exec, no network
// transfer, no customer credentials and no paid model requests.
$factory=new CurlFactory(0);
$initialized=0;
$handler=HandlerStack::create(static function($request,array $options)use($factory,&$initialized){
    verifyTransport(($options['proxy']??null)==='','explicit direct connection overrides environment proxy');
    verifyTransport(($options['verify']??null)===true,'TLS certificate checks remain enabled');
    verifyTransport(!isset($options['curl'][CURLOPT_PROXY]),'no raw proxy option conflicts with Guzzle-managed transport');
    $easy=$factory->create($request,$options);
    try{
        verifyTransport($easy->handle instanceof CurlHandle,'native cURL handle initialized');
        $initialized++;
        return new FulfilledPromise(new Response(200,['Content-Type'=>'application/json'],'{}'));
    }finally{$factory->release($easy);}
});
$client=new Client(['handler'=>$handler]);
foreach(['https://1.1.1.1/v1','https://api.openai.com/v1'] as $base){
    $endpoint=ModelEndpoint::parse($base);
    $options=ModelEndpoint::options($endpoint);
    if($endpoint['ip']===null)
        verifyTransport(!empty($options['curl'][CURLOPT_RESOLVE]),'validated DNS pin retained');
    $options['allow_redirects']=false;
    $options['headers']=['Authorization'=>'Bearer ci-only-key'];
    $options['connect_timeout']=3;
    $options['timeout']=5;
    $client->get($base.'/models',$options);
    $client->post($base.'/chat/completions',$options+['json'=>['model'=>'ci-only','messages'=>[]]]);
}
$sink=\GuzzleHttp\Psr7\Utils::streamFor(fopen('php://temp','w+b'));
$client->get('https://api.openai.com/files/ci-image.png',ModelEndpoint::options(
    ModelEndpoint::parse('https://api.openai.com/v1'))+[
    'allow_redirects'=>false,'stream'=>false,'sink'=>$sink,'timeout'=>5,
]);
verifyTransport($initialized===5,'GET, POST and bounded download transport initialized');
echo 'Real cURL handler initialization passed; Guzzle '.\Composer\InstalledVersions::getPrettyVersion('guzzlehttp/guzzle')."\n";
