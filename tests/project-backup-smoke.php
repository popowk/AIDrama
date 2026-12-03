<?php
declare(strict_types=1);
require dirname(__DIR__).'/vendor/autoload.php';
$app=require dirname(__DIR__).'/bootstrap/app.php';
$app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Services\ProjectBackup;
use App\Services\ProjectSnapshots;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

function checkBackup(bool $ok,string $message):void {
    if(!$ok)throw new RuntimeException('Project backup: '.$message);
}
$storage=Storage::disk('local');
$project=DB::table('projects')->insertGetId([
    'name'=>'备份 CI','script'=>'原始剧本','style'=>'3D国风动画','status'=>'ready',
    'shot_limit'=>30,'script_mode'=>'mixed','frame_ratio'=>'portrait',
    'created_at'=>now(),'updated_at'=>now(),
]);
$restoredId=null;$foreignId=null;$archive=null;$invalid=null;
try{
    $image=base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+/4p8AAAAASUVORK5CYII=');
    $oldPath='projects/'.$project.'/assets/'.bin2hex(random_bytes(16)).'.png';
    $newPath='projects/'.$project.'/assets/'.bin2hex(random_bytes(16)).'.png';
    $missingPath='projects/'.$project.'/assets/'.bin2hex(random_bytes(16)).'.png';
    $storage->put($oldPath,$image);$storage->put($newPath,$image);
    $makeShot=static fn($title)=>DB::table('shots')->insertGetId([
        'project_id'=>$project,'sequence'=>1,'title'=>$title,'visual'=>'画面内容',
        'dialogue'=>'原台词','duration_seconds'=>8,'asset_selection_mode'=>'manual',
        'created_at'=>now(),'updated_at'=>now(),
    ]);
    $makeAsset=static fn($name,$path)=>DB::table('assets')->insertGetId([
        'project_id'=>$project,'type'=>'character','name'=>$name,'description'=>'固定外貌',
        'voice_description'=>'固定声音','source_kind'=>'generate','image_status'=>'ready',
        'file_path'=>$path,'prompt_override'=>true,'prompt'=>'手动提示词','created_at'=>now(),'updated_at'=>now(),
    ]);
    $link=static fn($s,$a)=>DB::table('shot_asset_links')->insert([
        'shot_id'=>$s,'asset_id'=>$a,'created_at'=>now(),'updated_at'=>now(),
    ]);
    $prompt=static fn($s,$text)=>DB::table('shot_prompt_results')->insert([
        'shot_id'=>$s,'target'=>'kling','prompt'=>$text,'fingerprint'=>str_repeat('b',64),
        'created_at'=>now(),'updated_at'=>now(),
    ]);
    $oldShot=$makeShot('历史镜头');$oldAsset=$makeAsset('历史人物',$oldPath);
    $link($oldShot,$oldAsset);$prompt($oldShot,'历史平台提示词');
    DB::transaction(fn()=>ProjectSnapshots::capture($project));
    DB::table('shots')->where('project_id',$project)->delete();
    DB::table('assets')->where('project_id',$project)->delete();
    $shot=$makeShot('当前镜头');$asset=$makeAsset('当前人物',$newPath);
    $missing=$makeAsset('缺失人物',$missingPath);
    DB::table('assets')->where('id',$missing)->update(['is_archived'=>true]);
    $link($shot,$asset);$prompt($shot,'当前平台提示词');
    DB::table('assets')->where('id',$asset)->update(['image_task_id'=>'old-provider-task','image_remote_status'=>'success']);
    $archive=ProjectBackup::export($project);
    $zip=new ZipArchive();
    checkBackup($zip->open($archive)===true,'export is readable ZIP');
    $manifest=json_decode($zip->getFromName('manifest.json'),true,512,JSON_THROW_ON_ERROR);
    checkBackup($zip->numFiles===3&&count($manifest['history'])===1&&count($manifest['missing_images'])===1,
        'export includes unique current/history originals and declares missing files');
    checkBackup(!isset($manifest['settings'])&&!isset($manifest['current']['assets'][0]['image_task_id']),
        'export contains no global settings or old provider task IDs');
    $zip->close();
    $result=ProjectBackup::restore($archive);$restoredId=$result['id'];
    checkBackup($restoredId!==$project&&$result['missing_images']===1,'restore creates a new project');
    $restored=DB::table('projects')->where('id',$restoredId)->first();
    checkBackup($restored->script==='原始剧本'&&$restored->frame_ratio==='portrait'&&(int)$restored->shot_limit===30,
        'project settings and script survive');
    $newShot=DB::table('shots')->where('project_id',$restoredId)->first();
    $newAsset=DB::table('assets')->where('project_id',$restoredId)->where('name','当前人物')->first();
    checkBackup($newShot->id!==$shot&&$newAsset->id!==$asset&&$newAsset->image_task_id===null&&
        str_starts_with($newAsset->file_path,'projects/'.$restoredId.'/assets/')&&
        $storage->get($newAsset->file_path)===$image&&$newAsset->voice_description==='固定声音',
        'fresh IDs, exact original bytes and no resumed provider tasks');
    checkBackup(DB::table('shot_asset_links')->where('shot_id',$newShot->id)->where('asset_id',$newAsset->id)->exists(),
        'manual references remapped');
    $p=DB::table('shot_prompt_results')->where('shot_id',$newShot->id)->first();
    checkBackup($p->prompt==='当前平台提示词'&&$p->fingerprint===str_repeat('0',64)&&$p->claim_token===null,
        'saved prompt preserved and marked for revalidation');
    $m=DB::table('assets')->where('project_id',$restoredId)->where('name','缺失人物')->first();
    checkBackup($m->file_path===null&&$m->image_status==='error'&&(bool)$m->is_archived,
        'missing image clearly marked, folded state preserved');
    $history=DB::table('project_snapshots')->where('project_id',$restoredId)->first();
    // Simulate reuse of a historical-only ID by a different project, e.g.
    // after a MySQL 5.7 restart. Restoring must remap rather than overwrite.
    $historyData=json_decode($history->payload,true,512,JSON_THROW_ON_ERROR);
    $foreignId=DB::table('projects')->insertGetId([
        'name'=>'独立项目','status'=>'ready','created_at'=>now(),'updated_at'=>now(),
    ]);
    $collisionShot=$historyData['shots'][0]['id'];
    $collisionAsset=$historyData['assets'][0]['id'];
    DB::table('shots')->insert([
        'id'=>$collisionShot,'project_id'=>$foreignId,'sequence'=>1,'title'=>'独立镜头',
        'visual'=>'独立画面','duration_seconds'=>3,'created_at'=>now(),'updated_at'=>now(),
    ]);
    DB::table('assets')->insert([
        'id'=>$collisionAsset,'project_id'=>$foreignId,'type'=>'prop','name'=>'独立资产',
        'created_at'=>now(),'updated_at'=>now(),
    ]);
    ProjectSnapshots::restore($restoredId,(int)$history->id);
    checkBackup(DB::table('shots')->where('id',$collisionShot)->value('title')==='独立镜头'&&
        DB::table('assets')->where('id',$collisionAsset)->value('name')==='独立资产',
        'historical ID collision never changes another project');
    $h=DB::table('shots')->where('project_id',$restoredId)->first();
    $a=DB::table('assets')->where('project_id',$restoredId)->first();
    checkBackup($h->title==='历史镜头'&&$h->id!==$oldShot&&$a->name==='历史人物'&&
        $storage->get($a->file_path)===$image&&DB::table('shot_asset_links')->where('shot_id',$h->id)->where('asset_id',$a->id)->exists()&&
        DB::table('shot_prompt_results')->where('shot_id',$h->id)->value('prompt')==='历史平台提示词',
        'historical-only IDs, originals, links and prompts remain restorable');
    checkBackup(DB::table('shots')->where('id',$shot)->value('title')==='当前镜头'&&
        $storage->get($newPath)===$image,'original project untouched');

    $invalid=tempnam(sys_get_temp_dir(),'aidrama-bad-');
    $z=new ZipArchive();$z->open($invalid,ZipArchive::OVERWRITE);
    $z->addFromString('../escape.php','invalid');$z->close();
    $before=DB::table('projects')->count();$blocked=false;
    try{ProjectBackup::restore($invalid);}catch(RuntimeException $e){$blocked=true;}
    checkBackup($blocked&&DB::table('projects')->count()===$before,'unsafe ZIP rejected without project creation');
    copy($archive,$invalid);
    $z=new ZipArchive();$z->open($invalid);
    $z->addFromString('images/'.basename($newPath),str_repeat('x',strlen($image)));$z->close();
    $blocked=false;
    try{ProjectBackup::restore($invalid);}catch(RuntimeException $e){$blocked=true;}
    checkBackup($blocked&&DB::table('projects')->count()===$before,'tampered image rejected and import rolled back');
    DB::table('assets')->where('id',$asset)->update(['image_status'=>'generating']);
    $blocked=false;
    try{ProjectBackup::export($project);}catch(RuntimeException $e){$blocked=true;}
    checkBackup($blocked,'active image tasks prevent backup');
    echo "Portable project backup, history, exact originals, stale prompts and unsafe archives passed\n";
}finally{
    foreach(array_filter([$restoredId,$foreignId,$project]) as $id){
        DB::table('projects')->where('id',$id)->delete();
        $storage->deleteDirectory('projects/'.$id);
    }
    foreach(array_filter([$archive,$invalid]) as $path)if(is_file($path))unlink($path);
}
