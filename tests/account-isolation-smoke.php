<?php
declare(strict_types=1);
require dirname(__DIR__).'/vendor/autoload.php';
$app=require dirname(__DIR__).'/bootstrap/app.php';
$app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Http\Controllers\AccountController;
use App\Http\Controllers\StudioController;
use App\Http\Middleware\RequireAccount;
use App\Http\Middleware\RequireAdmin;
use App\Services\AccountContext;
use App\Services\ScopedSettings;
use App\Services\PromptPresets;
use App\Services\ModelDiscovery;
use App\Services\ProjectBackup;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

function checkAccounts(bool $ok,string $message):void{
    if(!$ok)throw new RuntimeException('Accounts: '.$message);
}
function accountRequest(string $url='/',string $method='GET',array $input=[],array $session=[]):Request{
    $r=Request::create($url,$method,$input,[],[],['HTTP_ACCEPT'=>'application/json']);
    $store=new Store('aidrama-test',new ArraySessionHandler(120));
    $store->start();$store->put($session);
    $r->setLaravelSession($store);
    $route=app('router')->getRoutes()->match($r);
    $r->setRouteResolver(static fn()=>$route);
    app()->instance('request',$r);
    return $r;
}
function sessionFor(int $id,int $version=1):array{
    return ['aidrama.account_id'=>$id,'aidrama.session_version'=>$version];
}
function invokeAccount(Request $r,callable $next){
    return (new RequireAccount())->handle($r,$next);
}
function expectHttp(int $code,callable $fn):void{
    try{$r=$fn();if(is_object($r)&&method_exists($r,'getStatusCode')){
        checkAccounts($r->getStatusCode()===$code,'HTTP response '.$code);return;
    }}
    catch(HttpExceptionInterface $e){checkAccounts($e->getStatusCode()===$code,'HTTP exception '.$code);return;}
    throw new RuntimeException('Expected HTTP '.$code);
}
$original=app('request');
$keys=['accounts.registration_open','ai.text.api_base','ai.text.api_key','ai.text.model','prompt.script.reference','prompt.script.mode'];
$previous=DB::table('settings')->whereIn('key',$keys)->get();
$ids=[];$projects=[];$group=null;$zip=null;
$tag=bin2hex(random_bytes(5));
try{
    $put=static fn($key,$value)=>DB::table('settings')->updateOrInsert(['key'=>$key],['value'=>$value,'updated_at'=>now()]);
    $put('accounts.registration_open','0');
    $put('ai.text.api_base','https://api.openai.com/v1');
    $put('ai.text.api_key',Crypt::encryptString('legacy-admin-secret'));
    $put('ai.text.model','admin-model');
    $put('prompt.script.reference','全局提示词');
    $put('prompt.script.mode','reference');
    $controller=new AccountController();
    $params=['username'=>'public-'.$tag,'password'=>'Test-account-123!','password_confirmation'=>'Test-account-123!'];
    expectHttp(403,fn()=>$controller->register(accountRequest('/register','POST',$params)));
    $put('accounts.registration_open','1');
    $r=accountRequest('/register','POST',$params+['group_id'=>999,'role'=>'admin','text_source'=>'group']);
    $controller->register($r);
    $public=(int)$r->session()->get('aidrama.account_id');$ids[]=$public;
    checkAccounts($public>0&&!$r->session()->get('aidrama.admin',false),'public registration cannot self-promote');
    $user=DB::table('accounts')->where('id',$public)->first();
    checkAccounts($user->group_id===null&&$user->text_source==='personal'&&$user->image_source==='personal','public account is ungrouped and personal');
    checkAccounts(password_verify(hash('sha256',$params['password']),$user->password_hash),'registration password securely hashed');

    $group=DB::table('account_groups')->insertGetId(['name'=>'Group '.$tag,'created_at'=>now(),'updated_at'=>now()]);
    foreach(['api_base'=>'https://api.openai.com/v1','api_key'=>Crypt::encryptString('group-secret'),'model'=>'group-model'] as $key=>$value)
        DB::table('group_model_settings')->insert(['group_id'=>$group,'key'=>'ai.text.'.$key,'value'=>$value,'created_at'=>now(),'updated_at'=>now()]);
    $token=bin2hex(random_bytes(32));
    DB::table('account_invites')->insert(['group_id'=>$group,'token_hash'=>hash('sha256',$token),'expires_at'=>now()->addDays(7),'created_at'=>now(),'updated_at'=>now()]);
    $put('accounts.registration_open','0');
    $invite=['username'=>'invite-'.$tag,'password'=>'Test-invite-123!','password_confirmation'=>'Test-invite-123!','invite'=>$token];
    $r=accountRequest('/register','POST',$invite);
    $controller->register($r);
    $member=(int)$r->session()->get('aidrama.account_id');$ids[]=$member;
    $user=DB::table('accounts')->where('id',$member)->first();
    checkAccounts((int)$user->group_id===(int)$group&&$user->text_source==='group'&&$user->image_source==='personal','invite selects only configured group models');
    $blocked=false;
    try{$controller->register(accountRequest('/register','POST',array_replace($invite,['username'=>'reuse-'.$tag])));}
    catch(ValidationException $e){$blocked=true;}
    checkAccounts($blocked,'single use invite cannot be reused');

    $newProject=static fn($owner,$name)=>DB::table('projects')->insertGetId([
        'account_id'=>$owner,'name'=>$name,'script'=>'测试剧本','status'=>'ready','created_at'=>now(),'updated_at'=>now(),
    ]);
    $legacy=$newProject(null,'Legacy '.$tag);$projects[]=$legacy;
    $own=$newProject($public,'Public '.$tag);$projects[]=$own;
    $shared=$newProject($member,'Member '.$tag);$projects[]=$shared;
    $r=accountRequest('/','GET',[],sessionFor($public));
    invokeAccount($r,static function()use($own){
        checkAccounts(AccountContext::projects()->pluck('id')->all()==[$own],'public account sees only its project');
        checkAccounts(ScopedSettings::models()===[],'public never inherits administrator model key');
        checkAccounts(PromptPresets::active('script')==='全局提示词','global prompt inherited');
        PromptPresets::save('script','custom','个人参考','个人提示词');
        checkAccounts(PromptPresets::active('script')==='个人提示词','personal prompt override');
        return response('ok');
    });
    $r=accountRequest('/','GET',[],sessionFor($member));
    invokeAccount($r,static function()use($shared){
        checkAccounts(AccountContext::projects()->pluck('id')->all()==[$shared],'group membership does not share projects');
        checkAccounts(ScopedSettings::model('ai.text.model')==='group-model','effective model comes from group');
        checkAccounts(Crypt::decryptString(ScopedSettings::model('ai.text.api_key'))==='group-secret','server can use group secret');
        checkAccounts(ScopedSettings::models(true)===[],'group secret never enters personal scope');
        checkAccounts(PromptPresets::active('script')==='全局提示词','other account prompt not changed');
        Http::fake();
        $blocked=false;
        try{(new ModelDiscovery())->discover('text','https://api.openai.com/v1',null);}
        catch(RuntimeException $e){$blocked=true;}
        checkAccounts($blocked,'model discovery cannot use shared key');
        Http::assertNothingSent();
        $r=accountRequest('/settings','POST',['kind'=>'text','api_base'=>'https://api.openai.com/v1','model'=>'personal-model'],sessionFor(AccountContext::id()));
        return invokeAccount($r,static function($request){
            $res=(new StudioController())->saveSettings($request);
            checkAccounts($res->getStatusCode()===422,'personal settings require own key, even at group endpoint');
            return $res;
        });
    });
    foreach([$legacy,$shared] as $foreign)
        foreach(['/projects/'.$foreign,'/projects/'.$foreign.'/export','/projects/'.$foreign.'/backup','/projects/'.$foreign.'/assets/123/file','/projects/'.$foreign.'/assets/123/thumbnail','/projects/'.$foreign.'/assets/123/download'] as $url)
            expectHttp(404,fn()=>invokeAccount(accountRequest($url,'GET',[],sessionFor($public)),fn()=>response('unexpected')));
    foreach(['/projects/'.$shared.'/generation/run','/projects/'.$shared.'/assets/123/generate','/projects/'.$shared.'/assets/cleanup','/projects/'.$shared.'/shots/123/prompt'] as $url)
        expectHttp(404,fn()=>invokeAccount(accountRequest($url,'POST',[],sessionFor($public)),fn()=>response('unexpected')));
    // Numeric Laravel throttles share an IP signature unless a prefix
    // is specified. Polling and previews must not consume a paid action,
    // login or update bucket. Normal/reference generation share one cap.
    $buckets=[];
    foreach(app('router')->getRoutes() as $route){
        foreach($route->gatherMiddleware() as $middleware){
            if(!preg_match('/^throttle:\d+,1(?:,(.*))?$/D',$middleware,$match))continue;
            $bucket=$match[1]??'';
            checkAccounts($bucket!=='','route has independent throttle bucket: '.$route->getName());
            $buckets[$bucket][]=$route->getName();
        }
    }
    foreach($buckets as $bucket=>$names){
        sort($names);
        checkAccounts(count($names)===1||($bucket==='asset.generate:'&&$names===['asset.generate','asset.generateReference']),
            'only intentional image generation bucket may be shared');
    }
    foreach(app('router')->getRoutes() as $route){
        if(str_starts_with($route->uri(),'projects/')){
            checkAccounts(in_array(RequireAccount::class,$route->gatherMiddleware(),true),'all project routes use account guard: '.$route->uri());
        }
        if(str_starts_with($route->uri(),'updates')||str_starts_with($route->uri(),'accounts')||str_starts_with($route->uri(),'admin'))
            checkAccounts(in_array(RequireAdmin::class,$route->gatherMiddleware(),true),'admin-only route: '.$route->uri());
    }
    expectHttp(403,fn()=>invokeAccount(accountRequest('/updates','GET',[],sessionFor($member)+['aidrama.admin'=>true]),
        fn($r)=>(new RequireAdmin())->handle($r,fn()=>response('unexpected'))));
    // A changed provider must not cause a pending task to be re-submitted
    // against a different group's endpoint or key.
    $pending=DB::table('assets')->insertGetId([
        'project_id'=>$shared,'type'=>'scene','name'=>'Remote task','source_kind'=>'generate',
        'image_status'=>'generating','image_task_id'=>'aidrama-'.bin2hex(random_bytes(16)),
        'image_config_fingerprint'=>str_repeat('a',64),'image_remote_status'=>'submitting',
        'image_started_at'=>now(),'created_at'=>now(),'updated_at'=>now(),
    ]);
    $r=accountRequest('/projects/'.$shared.'/assets/'.$pending.'/status','GET',[],sessionFor($member));
    invokeAccount($r,static function()use($shared,$pending){
        $res=(new \App\Http\Controllers\AssetController())->status($shared,$pending);
        $data=$res->getData(true);
        checkAccounts($data['status']==='error'&&str_contains($data['error'],'模型配置已改变'),'changed model profile blocks remote task request');
        checkAccounts(DB::table('assets')->where('id',$pending)->value('image_task_id')!==null,'old task ID retained');
        Http::assertNothingSent();
        return $res;
    });
    // Same-group membership grants only model access, never project access.
    DB::table('accounts')->where('id',$public)->update(['group_id'=>$group,'text_source'=>'group']);
    expectHttp(404,fn()=>invokeAccount(accountRequest('/projects/'.$shared,'GET',[],sessionFor($public)),fn()=>response('unexpected')));
    DB::table('accounts')->where('id',$public)->update(['group_id'=>null,'text_source'=>'personal']);
    $r=accountRequest('/','GET',[],['aidrama.admin'=>true]);
    invokeAccount($r,static function()use($legacy){
        checkAccounts(AccountContext::admin()&&AccountContext::projects()->where('id',$legacy)->exists(),'legacy admin still authenticated and owns old projects');
        checkAccounts(ScopedSettings::model('ai.text.model')==='admin-model','legacy model untouched');
        checkAccounts(PromptPresets::active('script')==='全局提示词','global prompt unchanged');
        return response('ok');
    });
    $r=accountRequest('/projects/'.$own,'GET',[],sessionFor($public));
    invokeAccount($r,static function()use($own,$public,&$projects,&$zip){
        $zip=ProjectBackup::export($own);
        $result=ProjectBackup::restore($zip);$projects[]=$result['id'];
        checkAccounts((int)DB::table('projects')->where('id',$result['id'])->value('account_id')===$public,'restored project owned by importing account');
        return response('ok');
    });
    // Separate group and member daily caps. Personal calls remain independent.
    DB::table('account_groups')->where('id',$group)->update([
        'text_daily_limit'=>2,'member_text_daily_limit'=>1,'image_daily_limit'=>1,'member_image_daily_limit'=>1,
    ]);
    DB::table('accounts')->where('id',$public)->update(['group_id'=>$group,'text_source'=>'group']);
    DB::table('accounts')->where('id',$member)->update(['image_source'=>'group']);
    foreach(['api_base'=>'https://api.openai.com/v1','api_key'=>Crypt::encryptString('group-image-key'),
        'model'=>'gpt-image-1','delivery'=>'chatgpt2api_tasks'] as $key=>$value)
        DB::table('group_model_settings')->insert([
            'group_id'=>$group,'key'=>'ai.image.'.$key,'value'=>$value,'created_at'=>now(),'updated_at'=>now(),
        ]);
    $reserve=static function($account,$kind,$task=null){
        $r=accountRequest('/','GET',[],sessionFor($account));
        return invokeAccount($r,static function()use($kind,$task){
            \App\Services\ModelUsage::reserve($kind,$task);
            return response('ok');
        });
    };
    $reserve($member,'text');
    $blocked=false;
    try{$reserve($member,'text');}catch(\App\Services\ModelQuotaExceeded $e){$blocked=str_contains($e->getMessage(),'个人');}
    checkAccounts($blocked,'member shared text daily cap enforced');
    $reserve($public,'text');
    $blocked=false;
    try{$reserve($public,'text');}catch(\App\Services\ModelQuotaExceeded $e){$blocked=str_contains($e->getMessage(),'分组今日');}
    checkAccounts($blocked,'group shared text daily cap enforced');
    $r=accountRequest('/','GET',[],sessionFor($member));
    invokeAccount($r,static function(){
        Http::swap(new \Illuminate\Http\Client\Factory());
        Http::fake();
        $blocked=false;
        try{(new \App\Services\StoryboardEngine())->generate('测试剧本','测试风格',15);}
        catch(\App\Services\ModelQuotaExceeded $e){$blocked=true;}
        checkAccounts($blocked,'actual text provider path is blocked by exhausted quota');
        Http::assertNothingSent();
        return response('ok');
    });
    // Idempotent provider POST can be retried using the exact task ID even
    // after daily budget is exhausted; a new ID is denied before network I/O.
    $task='aidrama-'.bin2hex(random_bytes(16));
    $r=accountRequest('/','GET',[],sessionFor($member));
    invokeAccount($r,static function()use($task,$shared){
        $project=DB::table('projects')->where('id',$shared)->first();
        $asset=(object)['id'=>1,'project_id'=>$shared,'type'=>'scene','name'=>'测试场景','description'=>'测试画面',
            'source_kind'=>'generate','frame_ratio'=>'landscape','prompt_override'=>false];
        Http::swap(new \Illuminate\Http\Client\Factory());
        Http::fake(fn()=>Http::response(['id'=>$task,'status'=>'queued'],200));
        $engine=new \App\Services\ChatgptImageTasks();
        $engine->submit($task,$project,$asset);
        $engine->submit($task,$project,$asset);
        $blocked=false;
        try{$engine->submit('aidrama-'.bin2hex(random_bytes(16)),$project,$asset);}
        catch(\App\Services\ModelQuotaExceeded $e){$blocked=true;}
        checkAccounts($blocked,'new async image task rejected at limit');
        Http::assertSentCount(2);
        checkAccounts(DB::table('model_usage')->where('operation_key',$task)->count()===1,'same async task counted only once');
        checkAccounts(\App\Services\ModelUsage::ownSummary()['image']['remaining']===0,'remaining group quota reported');
        return response('ok');
    });
    DB::table('accounts')->where('id',$public)->update(['text_source'=>'personal']);
    $reserve($public,'text');
    checkAccounts(DB::table('model_usage')->where('account_id',$public)->whereNull('group_id')->count()===1,
        'personal model usage does not consume group quota');
    checkAccounts(DB::table('model_usage')->where('group_id',$group)->where('kind','text')->count()===2,
        'group usage excludes personal requests');
    // A password reset invalidates every old session and blocks model calls
    // and project access until the account chooses a new password.
    $r=accountRequest('/accounts/'.$member.'/reset-password','POST',[],['aidrama.admin'=>true]);
    $reset=invokeAccount($r,static fn($r)=>(new RequireAdmin())->handle($r,
        static fn()=>(new \App\Http\Controllers\AccountAdminController())->resetPassword($member)));
    $temporary=$reset->getSession()->get('temporary_password')['password'];
    checkAccounts(is_string($temporary)&&strlen($temporary)===32,'temporary password generated securely');
    $account=DB::table('accounts')->where('id',$member)->first();
    checkAccounts($account->must_change_password&&(int)$account->session_version===2&&
        password_verify(hash('sha256',$temporary),$account->password_hash),'password reset stores only hash and rotates session version');
    expectHttp(401,fn()=>invokeAccount(accountRequest('/','GET',[],sessionFor($member)),fn()=>response('unexpected')));
    expectHttp(403,fn()=>invokeAccount(accountRequest('/projects/'.$shared,'GET',[],sessionFor($member,2)),fn()=>response('unexpected')));
    $r=accountRequest('/account/password','POST',[
        'current_password'=>$temporary,'password'=>'New-password-456!','password_confirmation'=>'New-password-456!',
    ],sessionFor($member,2));
    invokeAccount($r,static fn($r)=>(new AccountController())->changePassword($r));
    $account=DB::table('accounts')->where('id',$member)->first();
    checkAccounts(!$account->must_change_password&&$account->password_reset_expires_at===null&&(int)$account->session_version===3&&
        password_verify(hash('sha256','New-password-456!'),$account->password_hash),'change password removes temporary state and invalidates reset credential');
    expectHttp(401,fn()=>invokeAccount(accountRequest('/','GET',[],sessionFor($member,2)),fn()=>response('unexpected')));
    $r=accountRequest('/projects/'.$shared,'GET',[],sessionFor($member,3));
    invokeAccount($r,static fn()=>response('ok'));
    DB::table('accounts')->where('id',$public)->update(['enabled'=>false,'session_version'=>2]);
    expectHttp(401,fn()=>invokeAccount(accountRequest('/','GET',[],sessionFor($public)),fn()=>response('unexpected')));
    echo "Account registration, one-use invitations, project privacy, scoped secrets, admin controls and restore ownership passed\n";
}finally{
    app()->instance('request',$original);
    foreach($projects as $id)DB::table('projects')->where('id',$id)->delete();
    if($zip&&is_file($zip))unlink($zip);
    if($ids){
        DB::table('model_usage')->whereIn('account_id',$ids)->delete();
        DB::table('accounts')->whereIn('id',$ids)->delete();
    }
    if($group)DB::table('account_groups')->where('id',$group)->delete();
    DB::table('settings')->whereIn('key',$keys)->delete();
    foreach($previous as $entry)DB::table('settings')->insert((array)$entry);
}
