<?php
namespace App\Http\Controllers\Concerns;

use App\Services\StoryboardEngine;
use App\Services\StoryboardTable;
use App\Services\ProjectSnapshots;
use App\Services\ScriptExpansionEngine;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/** Storyboard generation jobs, expansion, retry and canonical asset reuse. */
trait ManagesGeneration
{
    public function generate(int $id) {
        $project=$this->project($id);
        // Do not sever an in-flight paid image task's asset ID while replacing
        // the shot/asset lists. Finish or resolve image jobs first.
        if(DB::table('assets')->where('project_id',$id)
            ->where('image_status','generating')->exists())
            return redirect()->to(route('project.show',$id).'#assets-panel')
                ->withErrors(['assets'=>'还有图片正在生成，请先完成或处理图片任务，再重新生成分镜与资产。']);
        if(trim((string)$project->script)==='' ||
            (($project->input_kind??'script')==='storyboard' && ($project->storyboard_dirty??false)))
            return redirect()->to(route('project.show',$id).'#script-editor')
                ->withErrors(['script'=>'请先根据最新分镜表格逐镜扩写剧本，或选择完整剧本模式并保存。']);
        $created=DB::transaction(function() use($id) {
            $project=DB::table('projects')->where('id',$id)->lockForUpdate()->first();
            if (!$project) abort(404);
            if(DB::table('assets')->where('project_id',$id)
                ->where('image_status','generating')->exists())return 'image_busy';
            $running=DB::table('generation_jobs')->where('project_id',$id)
                ->whereIn('status',['queued','running'])->orderByDesc('id')->first();
            if($running) {
                $stale=($running->started_at ?? $running->created_at);
                if($stale && \Illuminate\Support\Carbon::parse($stale)->isAfter(now()->subMinutes(8))) return false;
                DB::table('generation_jobs')->where('id',$running->id)->update([
                    'status'=>'failed','error_message'=>'上一任务超出等待期限，可重新提交。',
                    'finished_at'=>now(),'updated_at'=>now(),
                ]);
            }
            DB::table('generation_jobs')->insert([
                'project_id'=>$id,'status'=>'queued','attempts'=>0,'error_message'=>null,
                'request_script'=>$project->script,'request_style'=>$project->style,
                'request_shot_limit'=>$project->shot_limit,
                'request_mode'=>$project->script_mode??'auto',
                'request_video_mode'=>$project->video_mode??'short',
                'request_background_music'=>(bool)($project->allow_background_music??false),
                'request_ratio'=>$project->frame_ratio??'landscape',
                'request_style_preset'=>$project->style_preset??'custom',
                'created_at'=>now(),'updated_at'=>now(),
            ]);
            DB::table('projects')->where('id',$id)->update(['status'=>'generating','updated_at'=>now()]);
            return true;
        });
        if($created==='image_busy')
            return redirect()->to(route('project.show',$id).'#assets-panel')
                ->withErrors(['assets'=>'图片任务仍在执行，已保留现有分镜和资产，请先等待图片完成。']);
        // Use a stable fragment to defeat browser scroll restoration to the
        // previous large asset preview after a POST/redirect/reload cycle.
        return redirect()->to(route('project.show',$id).'#generation-state')
            ->with('ok',$created
                ? '已提交文本模型生成任务。页面会显示处理状态；模型响应较慢时无需重复点击。'
                : '已有生成任务正在处理，请查看页面任务状态。');
    }
    public function expandStoryboard(int $id) {
        $project=$this->project($id);
        if(($project->input_kind??'script')!=='storyboard')
            return redirect()->to(route('project.show',$id).'#script-editor')
                ->withErrors(['storyboard_source'=>'请先选择“分镜表格”并保存。']);
        try { StoryboardTable::parse((string)$project->storyboard_source); }
        catch(RuntimeException $e) {
            return redirect()->to(route('project.show',$id).'#script-editor')
                ->withErrors(['storyboard_source'=>$e->getMessage()]);
        }
        $created=DB::transaction(function()use($id){
            $p=DB::table('projects')->where('id',$id)->lockForUpdate()->first();
            $running=DB::table('generation_jobs')->where('project_id',$id)
                ->whereIn('status',['queued','running'])->orderByDesc('id')->first();
            if($running) {
                $stale=$running->started_at??$running->created_at;
                if($stale && \Illuminate\Support\Carbon::parse($stale)->isAfter(now()->subMinutes(8)))return false;
                DB::table('generation_jobs')->where('id',$running->id)->update([
                    'status'=>'failed','error_message'=>'上一任务超时，可重新提交。',
                    'finished_at'=>now(),'updated_at'=>now(),
                ]);
            }
            DB::table('generation_jobs')->insert([
                'project_id'=>$id,'status'=>'queued','kind'=>'expand',
                'attempts'=>0,'request_script'=>$p->script??'',
                'request_storyboard'=>$p->storyboard_source,
                'request_style'=>$p->style,'request_shot_limit'=>$p->shot_limit,
                'request_mode'=>$p->script_mode??'auto',
                'request_ratio'=>$p->frame_ratio??'landscape',
                'request_style_preset'=>$p->style_preset??'custom',
                'created_at'=>now(),'updated_at'=>now(),
            ]);
            DB::table('projects')->where('id',$id)->update(['status'=>'generating','updated_at'=>now()]);
            return true;
        });
        return redirect()->to(route('project.show',$id).'#generation-state')
            ->with('ok',$created?'已开始逐镜扩写剧本，生成后将返回剧本编辑区。':'已有生成任务正在处理。');
    }

    public function saveSegments(Request $request,int $id) {
        $project=$this->project($id);
        if($project->status==='generating') {
            if($request->expectsJson())
                return response()->json(['message'=>'生成期间不能编辑分段剧本。'],409);
            return redirect()->to(route('project.show',$id).'#script-editor')
                ->withErrors(['script'=>'生成期间不能编辑分段剧本。']);
        }
        $segments=json_decode((string)($project->script_segments??'[]'),true)?:[];
        if(!$segments)abort(404);
        $v=$request->validate([
            'parts'=>'required|array|size:'.count($segments),
            'parts.*'=>'required|string|max:20000',
        ]);
        foreach($segments as $i=>&$segment)
            $segment['script']=trim((string)($v['parts'][$i]??''));
        unset($segment);
        $combined=StoryboardTable::combine($segments);
        if(mb_strlen($combined)>100000) {
            if($request->expectsJson())
                return response()->json(['message'=>'完整剧本超过 100000 字符，请缩短分段剧本。'],422);
            return redirect()->to(route('project.show',$id).'#script-segments')
                ->withErrors(['parts'=>'完整剧本超过 100000 字符，请缩短分段剧本。']);
        }
        DB::table('projects')->where('id',$id)->update([
            'script'=>$combined,'storyboard_dirty'=>false,
            'script_segments'=>json_encode($segments,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES),
            'updated_at'=>now(),
        ]);
        if($request->expectsJson())return response()->json([
            'ok'=>true,'message'=>'逐镜剧本已保存并同步到完整剧本',
            'script'=>$combined,'has_script'=>true,
        ]);
        return redirect()->to(route('project.show',$id).'#script-segments')->with('ok','逐镜剧本已保存并同步到完整剧本');
    }

    public function generationStatus(int $id) {
        $project=$this->project($id);
        $job=DB::table('generation_jobs')->where('project_id',$id)->orderByDesc('id')->first();
        if($job && $job->status==='running' && $job->started_at &&
           \Illuminate\Support\Carbon::parse($job->started_at)->isBefore(now()->subMinutes(8))) {
            DB::table('generation_jobs')->where('id',$job->id)->where('status','running')->update([
                'status'=>'failed','finished_at'=>now(),
                'error_message'=>'模型响应超时或处理被服务器中断，请检查接口设置后重新生成。',
                'updated_at'=>now(),
            ]);
            DB::table('projects')->where('id',$id)->where('status','generating')->update([
                'status'=>'error','updated_at'=>now(),
            ]);
            $job=DB::table('generation_jobs')->where('id',$job->id)->first();
        }
        return response()->json([
            'project_status'=>$project->status==='generating'&&$job&&$job->status==='failed'?'error':$project->status,
            'status'=>$job?->status??'none',
            'kind'=>$job?->kind??'shots',
            'attempts'=>$job?->attempts??0,
            'error'=>$job?->status==='failed'?$job->error_message:null,
            'can_retry'=>$job?->status==='failed',
            'created_at'=>$job?->created_at,
            'started_at'=>$job?->started_at,
            'finished_at'=>$job?->finished_at,
        ]);
    }
    public function runGeneration(int $id,StoryboardEngine $engine,?ScriptExpansionEngine $expander=null) {
        $this->project($id);
        // Lock/claim exactly one pending job; never run concurrent model calls for one project.
        $job=DB::table('generation_jobs')->where('project_id',$id)
            ->orderByDesc('id')->first();
        if(!$job) return response()->json(['status'=>'none'],404);
        if($job->status!=='queued') return response()->json(['status'=>$job->status],202);
        $claimed=DB::table('generation_jobs')->where('id',$job->id)
            ->where('status','queued')->update([
                'status'=>'running','attempts'=>DB::raw('attempts + 1'),
                'started_at'=>now(),'updated_at'=>now(),
            ]);
        if(!$claimed) return response()->json(['status'=>'running'],202);
        // PHP processing continues if the browser refreshes while waiting.
        ignore_user_abort(true);
        if(function_exists('set_time_limit'))@set_time_limit(360);
        $stage='model';
        try {
            if(($job->kind??'shots')==='expand') {
                $expander ??= new ScriptExpansionEngine();
                $segments=$expander->expand(
                    (string)($job->request_storyboard??''),
                    (string)$job->request_style,(int)$job->request_shot_limit,
                    (string)($job->request_ratio??'landscape'),
                    (string)($job->request_style_preset??'custom')
                );
                $stage='persist';
                DB::transaction(function()use($id,$job,$segments){
                    $current=DB::table('generation_jobs')->where('id',$job->id)->lockForUpdate()->first();
                    if(!$current||$current->status!=='running')
                        throw new RuntimeException('扩写任务已过期，结果不会覆盖当前剧本。');
                    DB::table('projects')->where('id',$id)->update([
                        'script'=>StoryboardTable::combine($segments),
                        'storyboard_dirty'=>false,
                        'script_segments'=>json_encode($segments,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES),
                        'status'=>DB::table('shots')->where('project_id',$id)->exists()?'ready':'draft',
                        'updated_at'=>now(),
                    ]);
                    DB::table('generation_jobs')->where('id',$job->id)->update([
                        'status'=>'done','finished_at'=>now(),'updated_at'=>now(),
                    ]);
                });
                return response()->json(['status'=>'done','kind'=>'expand','segments'=>count($segments)]);
            }
            $engine->setMode((string)($job->request_mode??'auto'));
            $engine->setVideoMode((string)($job->request_video_mode??'short'));
            $engine->setCreativeContext((string)($job->request_ratio??'landscape'),
                (string)($job->request_style_preset??'custom'));
            $engine->setExistingAssets(DB::table('assets')->where('project_id',$id)
                ->where('is_archived',false)->orderBy('id')->limit(60)
                ->get(['id','type','name','description','voice_description']));
            $result=$engine->generate($job->request_script,$job->request_style,(int)$job->request_shot_limit);
            $stage='persist';
            DB::transaction(function() use($id,$job,$result) {
                $current=DB::table('generation_jobs')->where('id',$job->id)->lockForUpdate()->first();
                if(!$current || $current->status!=='running')
                    throw new RuntimeException('此生成任务已过期，结果不会覆盖当前分镜。');
                // A committed database snapshot is created in the SAME
                // transaction before replacing existing rows. Any failure
                // rolls back both the new rows and the snapshot.
                ProjectSnapshots::capture($id,'before_regeneration',$job->id);
                $previous=DB::table('assets')->where('project_id',$id)->get()
                    ->keyBy(static fn($a)=>$a->type.'|'.$a->name);
                DB::table('shots')->where('project_id',$id)->delete();
                DB::table('assets')->where('project_id',$id)->delete();
                $shotAssetNames=[];
                foreach ($result['shots'] as $i=>$shot) {
                    $idOfShot=DB::table('shots')->insertGetId([
                        'project_id'=>$id,'sequence'=>$i+1,'title'=>$shot['title'],
                        'visual'=>$shot['visual'],'dialogue'=>$shot['dialogue'],
                        'action_before'=>$shot['action_before'],
                        'on_screen_text'=>$shot['on_screen_text']??null,
                        'delivery'=>$shot['delivery']??'on_camera',
                        'duration_seconds'=>$shot['duration_seconds'],'prompt'=>$shot['prompt'],
                        'asset_selection_mode'=>is_array($shot['asset_names']??null)?'ai':'auto',
                        'created_at'=>now(),'updated_at'=>now(),
                    ]);
                    if(is_array($shot['asset_names']??null))
                        $shotAssetNames[$idOfShot]=$shot['asset_names'];
                }
                $included=[];
                $aliases=[];
                $oldById=$previous->keyBy('id');
                foreach($result['assets'] as $asset) {
                    $originalName=$asset['name'];
                    $key=$asset['type'].'|'.$originalName;
                    $old=$previous->get($key);
                    $suggestedId=(int)($asset['existing_asset_id']??0);
                    unset($asset['existing_asset_id']);
                    // An exact name takes priority. For changed names, require an
                    // explicit same-project ID AND a conservative character alias.
                    // Never guess equivalence between product models or variants.
                    if(!$old && $suggestedId>0 && $asset['type']==='character'){
                        $candidate=$oldById->get($suggestedId);
                        if($candidate && $candidate->type==='character' &&
                            !$candidate->is_archived &&
                            $candidate->source_kind==='generate' &&
                            ($asset['source_kind']??'generate')==='generate' &&
                            self::isCharacterAlias((string)$candidate->name,$originalName)){
                            $old=$candidate;
                            $asset['name']=$old->name;
                            $key=$asset['type'].'|'.$asset['name'];
                        }
                    }
                    $aliases[$originalName][$asset['name']]=$asset['name'];
                    if(isset($included[$key]))continue;
                    $included[$key]=true;
                    if($old){
                        $asset['id']=$old->id;
                        // A stable character identity must not drift when
                        // regenerating a storyboard for the same project.
                        // Existing reference media retain their matching
                        // descriptions, and existing voice settings stay fixed.
                        if(($asset['type']==='character'||!empty($old->file_path)||
                            ($old->image_task_id&&$old->image_status==='generating')) &&
                            trim((string)$old->description)!=='')
                            $asset['description']=$old->description;
                        if($asset['type']==='character'&&trim((string)$old->voice_description)!=='')
                            $asset['voice_description']=$old->voice_description;
                        $asset['frame_ratio']=$old->frame_ratio??'inherit';
                        $asset['is_archived']=(bool)($old->is_archived??false);
                        $asset['prompt_override']=(bool)($old->prompt_override??false);
                        if($asset['prompt_override'])$asset['prompt']=$old->prompt;
                    }
                    if($old &&
                        ($old->file_path || ($old->image_task_id && $old->image_status==='generating')) &&
                        ($old->source_kind==='upload' || ($asset['source_kind']??'generate')==='generate')) {
                        // Reuse authentic uploaded assets and recover still-running
                        // remote image tasks after a storyboard regeneration.
                        // Never treat an AI output as a customer original.
                        $asset['file_path']=$old->file_path;
                        $asset['source_kind']=$old->source_kind==='upload'?'upload':($asset['source_kind']??'generate');
                        $asset['image_status']=$old->image_status;
                        foreach(['image_task_id','image_remote_status','image_started_at',
                                 'image_poll_after','image_resume_attempted','image_error','image_config_fingerprint'] as $field)
                            $asset[$field]=$old->$field;
                    }
                    DB::table('assets')->insert($asset+[
                        'project_id'=>$id,'created_at'=>now(),'updated_at'=>now(),
                    ]);
                }
                // Keep archived assets recoverable even when the new model
                // omits them. Continue retaining genuine uploaded brand assets.
                foreach($previous as $key=>$old) {
                    if(isset($included[$key]))continue;
                    $archived=(bool)($old->is_archived??false);
                    if(!$archived&&($old->source_kind!=='upload'||!$old->file_path))continue;
                    DB::table('assets')->insert([
                        'id'=>$old->id,'project_id'=>$id,'type'=>$old->type,'name'=>$old->name,
                        'description'=>$old->description,'prompt'=>$old->prompt,
                        'prompt_override'=>(bool)($old->prompt_override??false),
                        'is_archived'=>$archived,
                        'voice_description'=>$old->voice_description,
                        'source_kind'=>$old->source_kind,'image_status'=>$old->image_status,
                        'frame_ratio'=>$old->frame_ratio??'inherit',
                        'file_path'=>$old->file_path,
                        'image_task_id'=>$old->image_task_id??null,
                        'image_remote_status'=>$old->image_remote_status??null,
                        'image_started_at'=>$old->image_started_at??null,
                        'image_poll_after'=>$old->image_poll_after??null,
                        'image_resume_attempted'=>$old->image_resume_attempted??false,
                        'image_error'=>$old->image_error??null,
                        'image_config_fingerprint'=>$old->image_config_fingerprint??null,
                        'created_at'=>now(),'updated_at'=>now(),
                    ]);
                }
                // Preserve AI suggestions as stable asset IDs (not fragile
                // names) so the user can later override each shot by checkbox.
                if($shotAssetNames){
                    $candidates=DB::table('assets')->where('project_id',$id)
                        ->where('is_archived',false)->get(['id','name'])->groupBy('name');
                    foreach($shotAssetNames as $shotId=>$names){
                        $ids=[];
                        foreach($names as $name)
                            foreach($aliases[$name]??[$name] as $canonicalName)
                                foreach($candidates->get($canonicalName,collect()) as $assetRow)
                                    $ids[(int)$assetRow->id]=(int)$assetRow->id;
                        foreach($ids as $assetId)
                            DB::table('shot_asset_links')->insert([
                                'shot_id'=>$shotId,'asset_id'=>$assetId,
                                'created_at'=>now(),'updated_at'=>now(),
                            ]);
                    }
                }
                DB::table('generation_jobs')->where('id',$job->id)->update([
                    'status'=>'done','finished_at'=>now(),'updated_at'=>now(),
                ]);
                DB::table('projects')->where('id',$id)->update([
                    'status'=>'ready','detected_mode'=>$result['script_mode']??null,
                    'updated_at'=>now(),
                ]);
            });
            return response()->json(['status'=>'done','shots'=>count($result['shots'])]);
        } catch(\Throwable $e) {
            $incident=bin2hex(random_bytes(6));
            // Never send SQL, provider response bodies, URLs or headers to the browser.
            $code=0;
            for($cause=$e;$cause!==null;$cause=$cause->getPrevious()){
                if(method_exists($cause,'getHandlerContext')){
                    $context=$cause->getHandlerContext();
                    if(!empty($context['errno'])){$code=(int)$context['errno'];break;}
                }
                if(preg_match('/cURL error (\d+)/i',$cause->getMessage(),$match)){
                    $code=(int)$match[1];break;
                }
            }
            if($e instanceof \Illuminate\Database\QueryException||$stage==='persist'&&$e instanceof \PDOException){
                $safe='保存生成结果时数据库操作失败，原分镜和资产已保留。请检查数据库结构和服务器日志。';
            }elseif($code||$e instanceof \Illuminate\Http\Client\ConnectionException){
                $reason=match($code){
                    5,6=>'DNS 解析失败',7=>'连接失败',28=>'连接或响应超时',
                    35,51,58,60,77,83,90,91=>'TLS 握手或证书验证失败',
                    52,55,56=>'远端连接中断',
                    1,3,4,43,48,49=>'请求组件或 cURL 选项不兼容',
                    default=>'网络连接失败',
                };
                $safe='模型请求失败：'.$reason.($code?'（cURL '.$code.'）':'').'。请检查接口及服务器网络。';
            }elseif(get_class($e)===RuntimeException::class||$e instanceof \App\Services\ModelQuotaExceeded){
                $safe=mb_substr($e->getMessage(),0,220);
            }else{
                $safe=$stage==='persist'?'保存生成结果时发生程序错误，原分镜和资产已保留。':
                    '模型请求或响应处理发生程序异常，请检查模型配置及服务器日志。';
            }
            $safe.=' 诊断编号 '.$incident;
            \App\Services\DiagnosticLog::record('generation',$incident,$e,[
                'project_id'=>$id,'job_id'=>$job->id,'kind'=>$job->kind??'shots','stage'=>$stage,'curl_errno'=>$code,
                'sql_state'=>$e instanceof \Illuminate\Database\QueryException?(string)$e->getCode():'',
            ]);
            try{
                Log::warning('Storyboard generation failed',[
                    'incident'=>$incident,'project_id'=>$id,'job_id'=>$job->id,
                    'kind'=>$job->kind??'shots','stage'=>$stage,'exception'=>get_class($e),
                    'source'=>basename($e->getFile()).':'.$e->getLine(),'curl_errno'=>$code,
                    'sql_state'=>$e instanceof \Illuminate\Database\QueryException?(string)$e->getCode():null,
                    'php'=>PHP_VERSION,
                ]);
            }catch(\Throwable $loggingError){
                error_log('[AIDrama] generation incident '.$incident.' '.get_class($e).' '.basename($e->getFile()).':'.$e->getLine());
            }
            DB::transaction(function() use($id,$job,$safe) {
                $changed=DB::table('generation_jobs')->where('id',$job->id)
                    ->where('status','running')->update([
                        'status'=>'failed','error_message'=>$safe,
                        'finished_at'=>now(),'updated_at'=>now(),
                    ]);
                if($changed) DB::table('projects')->where('id',$id)->update([
                    'status'=>'error','updated_at'=>now(),
                ]);
            });
            return response()->json(['status'=>'failed','error'=>$safe]);
        }
    }
    /** Retry the SAME saved request parameters, not newly edited text. */
    private static function isCharacterAlias(string $old,string $new):bool
    {
        // Whitespace differences and a one-character Chinese surname prefix
        // are conservative possibilities only when the model also supplied
        // the matching existing ID. Do not collapse costume/age variants.
        $a=preg_replace('/\\s+/u','',trim($old));
        $b=preg_replace('/\\s+/u','',trim($new));
        if(!$a||!$b)return false;
        if($a===$b)return true;
        if(!preg_match('/^\\p{Han}{2,4}$/u',$a)||!preg_match('/^\\p{Han}{2,4}$/u',$b))return false;
        if(mb_strlen($a)>mb_strlen($b))[$a,$b]=[$b,$a];
        return mb_strlen($b)===mb_strlen($a)+1 &&
            mb_substr($b,1)===$a &&
            str_contains('赵钱孙李周吴郑王冯陈褚卫蒋沈韩杨朱秦尤许何吕施张孔曹严华金魏陶姜谢邹喻柏水窦章云苏潘葛奚范彭郎鲁韦昌马苗凤花方任袁柳唐罗薛伍余米贝姚孟顾尹江钟黄叶刘胡高林徐郭梁宋谢邓肖曾萧田董袁潘于蒋蔡余杜',mb_substr($b,0,1));
    }

    public function retryGeneration(Request $request,int $id)
    {
        try {
            $result=DB::transaction(function()use($id){
                $project=DB::table('projects')->where('id',$id)->lockForUpdate()->first();
                if(!$project)abort(404);
                $last=DB::table('generation_jobs')->where('project_id',$id)
                    ->orderByDesc('id')->lockForUpdate()->first();
                if(!$last)throw new RuntimeException('没有可以重试的生成任务');
                if($last->status==='running'&&$last->started_at&&
                    \Illuminate\Support\Carbon::parse($last->started_at)
                        ->isBefore(now()->subMinutes(8))){
                    DB::table('generation_jobs')->where('id',$last->id)
                        ->where('status','running')->update([
                            'status'=>'failed','finished_at'=>now(),
                            'error_message'=>'上一任务超时，需要手动重试。',
                            'updated_at'=>now(),
                        ]);
                    $last->status='failed';
                }
                if($last->status==='queued')
                    return ['ok'=>true,'status'=>'queued','message'=>'任务仍在等待执行，已继续使用原任务'];
                if($last->status!=='failed')
                    throw new RuntimeException('当前任务尚未失败，无需重新提交。请查看任务状态。');
                $other=DB::table('generation_jobs')->where('project_id',$id)
                    ->where('id','!=',$last->id)
                    ->whereIn('status',['queued','running'])->exists();
                if($other)throw new RuntimeException('此项目仍有其他生成任务在执行，请完成后再重试');
                $payload=[
                    'project_id'=>$id,'status'=>'queued',
                    'kind'=>$last->kind??'shots','attempts'=>0,
                    'error_message'=>null,'created_at'=>now(),'updated_at'=>now(),
                ];
                foreach((array)$last as $field=>$value)
                    if(str_starts_with($field,'request_'))$payload[$field]=$value;
                $newId=DB::table('generation_jobs')->insertGetId($payload);
                DB::table('projects')->where('id',$id)->update([
                    'status'=>'generating','updated_at'=>now(),
                ]);
                return [
                    'ok'=>true,'status'=>'queued','job_id'=>$newId,
                    'message'=>'已使用上一次任务的剧本和参数重新排队，不会覆盖已有分镜',
                ];
            });
            if($request->expectsJson())return response()->json($result);
            return redirect()->to(route('project.show',$id).'#generation-state')
                ->with('ok',$result['message']);
        }catch(RuntimeException $e){
            if($request->expectsJson())return response()->json([
                'ok'=>false,'message'=>$e->getMessage()
            ],409);
            return redirect()->to(route('project.show',$id).'#generation-state')
                ->withErrors(['generation'=>$e->getMessage()]);
        }
    }
}
