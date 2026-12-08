<?php
declare(strict_types=1);
require dirname(__DIR__).'/vendor/autoload.php';
$app=require dirname(__DIR__).'/bootstrap/app.php';
$kernel=$app->make(\Illuminate\Contracts\Console\Kernel::class);
$kernel->bootstrap();
$code=\Illuminate\Support\Facades\Artisan::call('migrate',[
    '--path'=>database_path('migrations'),
    '--realpath'=>true,'--force'=>true,'--no-interaction'=>true,
]);
if($code!==0)throw new RuntimeException('In-process Laravel migrations cannot run with --realpath');


use App\Http\Controllers\StudioController;
use App\Services\StoryboardEngine;
use Illuminate\Support\Facades\DB;

$id=DB::table('projects')->insertGetId([
    'name'=>'CI 测试项目','script'=>'打开工厂大门，主角介绍系统。',
    'style'=>'3D国风动画','shot_limit'=>15,'status'=>'generating',
    'created_at'=>now(),'updated_at'=>now(),
]);
$jobs=DB::table('generation_jobs');
$createJob=static function(int $id) use($jobs):int {
    return $jobs->insertGetId([
        'project_id'=>$id,'status'=>'queued','attempts'=>0,
        'request_script'=>'打开工厂大门，主角介绍系统。',
        'request_style'=>'3D国风动画','request_shot_limit'=>15,
        'created_at'=>now(),'updated_at'=>now(),
    ]);
};
$task=$createJob($id);
$engine=new class extends StoryboardEngine {
    public function generate(string $script,string $style,int $limit):array {
        return [
            'shots'=>[[
                'title'=>'工厂大门','visual'=>'工厂远景','dialogue'=>'系统上线',
                'action_before'=>'打开大门','duration_seconds'=>8,'prompt'=>'3D国风动画，工厂',
            ]],
            'assets'=>[[
                'type'=>'scene','name'=>'厂房','description'=>'宽敞厂房',
                'prompt'=>'厂房的场景概念图','voice_description'=>null,
            ]],
        ];
    }
};
$controller=new StudioController();
$response=$controller->runGeneration($id,$engine);
$data=json_decode((string)$response->getContent(),true);
if($data['status']!=='done' ||
   DB::table('generation_jobs')->where('id',$task)->value('status')!=='done' ||
   DB::table('shots')->where('project_id',$id)->count()!==1 ||
   DB::table('assets')->where('project_id',$id)->count()!==1 ||
   DB::table('projects')->where('id',$id)->value('status')!=='ready')
    throw new RuntimeException('Async task success path did not commit');
DB::table('projects')->where('id',$id)->update(['status'=>'generating']);
$failed=$createJob($id);
$engineError=new class extends StoryboardEngine {
    public function generate(string $script,string $style,int $limit):array {
        throw new RuntimeException('AI HTTP 503; please retry');
    }
};
$result=$controller->runGeneration($id,$engineError);
$error=json_decode((string)$result->getContent(),true);
if($error['status']!=='failed' ||
   DB::table('generation_jobs')->where('id',$failed)->value('status')!=='failed' ||
   DB::table('shots')->where('project_id',$id)->count()!==1 ||
   DB::table('projects')->where('id',$id)->value('status')!=='error')
    throw new RuntimeException('Async task failure did not preserve existing shots');
$controller->generationStatus($id);
// Expansion must preserve previous shots and source data and update only script.
DB::table('projects')->where('id',$id)->update([
    'status'=>'generating','input_kind'=>'storyboard',
    'storyboard_source'=>"镜号\t画面\t台词\n1\t大棚门口\t先查看现场",
]);
$expandId=DB::table('generation_jobs')->insertGetId([
    'project_id'=>$id,'kind'=>'expand','status'=>'queued','attempts'=>0,
    'request_script'=>'','request_storyboard'=>"镜号\t画面\t台词\n1\t大棚门口\t先查看现场",
    'request_style'=>'3D国风动画','request_shot_limit'=>15,
    'created_at'=>now(),'updated_at'=>now(),
]);
$expander=new class extends \App\Services\ScriptExpansionEngine {
    public function expand(string $storyboard,string $style,int $limit,string $ratio='landscape',string $preset='custom',mixed $skills=null):array {
        return [['sequence'=>1,'title'=>'镜头 01','visual'=>'大棚门口',
            'dialogue'=>'先查看现场','on_screen_text'=>'',
            'script'=>"画面与动作：镜头推进到大棚门口。\n原始台词/口播：先查看现场"]];
    }
};
$expanded=$controller->runGeneration($id,$engine,$expander);
$expandedResult=json_decode((string)$expanded->getContent(),true);
$p=DB::table('projects')->where('id',$id)->first();
if($expandedResult['status']!=='done' || $expandedResult['kind']!=='expand'
    || DB::table('generation_jobs')->where('id',$expandId)->value('status')!=='done'
    || DB::table('shots')->where('project_id',$id)->count()!==1
    || $p->status!=='ready' || !str_contains($p->script,'先查看现场')
    || count(json_decode($p->script_segments,true))!==1)
    throw new RuntimeException('Storyboard expansion should preserve shots and update the script');

// Real model-response normalization, using a fake transport (no paid call).
use App\Services\ModelResponseText;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
$previous=DB::table('settings')->whereIn('key',['ai.text.api_base','ai.text.api_key','ai.text.model'])->get();
try{
    foreach(['api_base'=>'https://1.1.1.1/v1','api_key'=>Crypt::encryptString('ci-only-key'),'model'=>'ci-text'] as $field=>$value)
        DB::table('settings')->updateOrInsert(['key'=>'ai.text.'.$field],['value'=>$value,'updated_at'=>now()]);
    Http::fake(fn()=>Http::response(['choices'=>[['message'=>['content'=>json_encode([
        'script_mode'=>'mixed',
        'shots'=>[[
            'title'=>'双人交流','visual'=>['两人站在大棚门口','互相交谈'],
            'dialogue'=>[['speaker'=>'小张','text'=>'你好'],['speaker'=>'小李','content'=>'你好呀']],
            'action_before'=>['打开门'],'delivery'=>'conversation','estimated_seconds'=>8,
            'scene'=>'大棚','camera_setup'=>'中景','asset_names'=>['小张','小李'],
        ]],
        'assets'=>[['type'=>'character','name'=>'小张','description'=>['短发','蓝色外套'],'voice_description'=>['自然','清晰']]],
    ],JSON_UNESCAPED_UNICODE)]]]],200));
    $normalized=(new StoryboardEngine())->generate('小张和小李交流','写实',15);
    if($normalized['shots'][0]['dialogue']!=="小张：你好\n小李：你好呀"||
        $normalized['shots'][0]['visual']!=="两人站在大棚门口\n互相交谈"||
        $normalized['assets'][0]['description']!=="短发\n蓝色外套")
        throw new RuntimeException('Structured model response lost ordered text');
    $blocked=false;
    try{ModelResponseText::read(['unrecognized'=>['secret-test-value']],'台词');}
    catch(RuntimeException $e){$blocked=str_contains($e->getMessage(),'台词')&&!str_contains($e->getMessage(),'secret-test-value');}
    if(!$blocked)throw new RuntimeException('Unknown model structure must yield a safe field error');
}finally{
    DB::table('settings')->whereIn('key',['ai.text.api_base','ai.text.api_key','ai.text.model'])->delete();
    foreach($previous as $row)DB::table('settings')->insert((array)$row);
}
DB::table('projects')->where('id',$id)->update(['status'=>'generating']);
$diagnosticJob=$createJob($id);
$broken=new class extends StoryboardEngine {
    public function generate(string $script,string $style,int $limit):array {
        throw new TypeError('private provider secret-test-value');
    }
};
$diagnostic=$controller->runGeneration($id,$broken)->getData(true);
if($diagnostic['status']!=='failed'||!str_contains($diagnostic['error'],'诊断编号')||
    str_contains($diagnostic['error'],'secret-test-value')||
    DB::table('generation_jobs')->where('id',$diagnosticJob)->value('status')!=='failed'||
    DB::table('shots')->where('project_id',$id)->count()!==1)
    throw new RuntimeException('Unexpected generation errors must be traceable and preserve previous results');

DB::table('projects')->where('id',$id)->delete();
echo "Database-backed generation success/error transitions and old-result preservation passed\n";
