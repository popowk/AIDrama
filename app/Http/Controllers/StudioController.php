<?php
namespace App\Http\Controllers;

use App\Services\ShotPromptResults;
use App\Services\CreativeLibrary;
use App\Services\StoryboardTable;
use App\Services\ProjectSnapshots;
use App\Services\ShotAssetSelection;
use Illuminate\Validation\ValidationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use RuntimeException;

class StudioController
{
    use Concerns\ManagesGeneration;
    use Concerns\EditsShots;
    use Concerns\ManagesStudioSettings;
    use Concerns\ManagesProjectStorage;

    public function index() {
        $projects=\App\Services\AccountContext::projects()->orderByDesc('updated_at')->paginate(20);
        $stylePresets=CreativeLibrary::styles();
        return view('dashboard',compact('projects','stylePresets'));
    }
    public function create(Request $request) {
        $v=$request->validate([
            'name'=>'required|string|max:191','script'=>'nullable|string|max:100000',
            'input_kind'=>['sometimes',Rule::in(['script','storyboard'])],
            'storyboard_source'=>'nullable|string|max:100000',
            'style'=>'nullable|string|max:191','shot_limit'=>['required',Rule::in([15,30])],
            'script_mode'=>['sometimes',Rule::in(['auto','talking','mixed'])],
            'frame_ratio'=>['sometimes',Rule::in(['landscape','portrait'])],
            'video_mode'=>['sometimes',Rule::in(['short','story'])],
            'allow_background_music'=>['sometimes','boolean'],
            'style_preset'=>['sometimes',Rule::in(array_keys(CreativeLibrary::styles()))],
        ]);
        $kind=$v['input_kind']??'script';
        $this->validateSource($kind,(string)($v['script']??''),(string)($v['storyboard_source']??''));
        $preset=$v['style_preset']??(isset($v['style'])?'custom':'guofeng_3d');
        $style=$preset==='custom'
            ?trim((string)($v['style']??''))
            :(string)(CreativeLibrary::styles()[$preset]['label']??'');
        if($style==='')
            throw \Illuminate\Validation\ValidationException::withMessages([
                'style'=>'选择自定义风格时，请填写画风名称。',
            ]);
        $id=DB::table('projects')->insertGetId([
            'account_id'=>\App\Services\AccountContext::id(),
            'name'=>$v['name'],'script'=>$v['script']??'','style'=>$style,
            'input_kind'=>$kind,'storyboard_source'=>$v['storyboard_source']??null,
            'storyboard_dirty'=>$kind==='storyboard',
            'shot_limit'=>(int)$v['shot_limit'],
            'script_mode'=>$v['script_mode']??'auto','status'=>'draft',
            'frame_ratio'=>$v['frame_ratio']??'landscape',
            'video_mode'=>$v['video_mode']??'short',
            'allow_background_music'=>$request->boolean('allow_background_music',false),
            'style_preset'=>$preset,
            'created_at'=>now(),'updated_at'=>now(),
        ]);
        return redirect()->route('project.show',$id)->with('ok','项目已建立');
    }
    private function validateSource(string $kind,string $script,string $storyboard):void {
        if($kind==='storyboard') {
            try { StoryboardTable::parse($storyboard); }
            catch(RuntimeException $e) {
                throw ValidationException::withMessages(['storyboard_source'=>$e->getMessage()]);
            }
        } elseif(trim($script)==='') {
            throw ValidationException::withMessages(['script'=>'请填写完整剧本，或选择“分镜表格”输入方式。']);
        }
    }
    private function project(int $id): object {
        return \App\Services\AccountContext::projects()->where('id',$id)->first() ?? abort(404);
    }
    public function show(int $id) {
        $project=$this->project($id);
        $shots=DB::table('shots')->where('project_id',$id)->orderBy('sequence')->get();
        $allAssets=DB::table('assets')->where('project_id',$id)->orderBy('type')->orderBy('id')->get();
        $assets=$allAssets->filter(static fn($a)=>!(bool)($a->is_archived??false))->values();
        $archivedAssets=$allAssets->filter(static fn($a)=>(bool)($a->is_archived??false))->values();
        $total=$shots->sum('duration_seconds');
        $stylePresets=CreativeLibrary::styles();
        $scriptSegments=json_decode((string)($project->script_segments??'[]'),true)?:[];
        $snapshots=ProjectSnapshots::list($id);
        $shotSelections=ShotAssetSelection::forProject($id,$shots,$allAssets);
        $shotReferences=[];
        foreach($shots as $shot){
            $selected=$shotSelections[(string)$shot->id]['selected_ids']??[];
            $shotReferences[(string)$shot->id]=ShotAssetSelection::references($project,$shot,$selected);
        }
        $savedPrompts=ShotPromptResults::forShots($shots->pluck('id')->all());
        $referenceSupported=\App\Services\ImageEngine::referenceSupported();
        return view('project',compact('project','shots','assets','total','stylePresets','scriptSegments','archivedAssets','allAssets','snapshots','shotReferences','shotSelections','savedPrompts','referenceSupported'));
    }
    public function previewStoryboard(Request $request,int $id) {
        $this->project($id);
        $v=$request->validate(['storyboard_source'=>'required|string|max:100000']);
        try { $rows=StoryboardTable::parse($v['storyboard_source']); }
        catch(RuntimeException $e) {
            throw ValidationException::withMessages(['storyboard_source'=>$e->getMessage()]);
        }
        return response()->json([
            'count'=>count($rows),
            'rows'=>array_slice($rows,0,5),
            'message'=>'成功识别 '.count($rows).' 个分镜',
        ]);
    }

    public function update(Request $request,int $id) {
        $project=$this->project($id);
        if(DB::table('projects')->where('id',$id)->value('status')==='generating')
            throw ValidationException::withMessages(['script'=>'模型正在处理剧本，请完成或重试任务后再修改。']);
        $v=$request->validate([
            'name'=>'required|string|max:191','script'=>'nullable|string|max:100000',
            'input_kind'=>['sometimes',Rule::in(['script','storyboard'])],
            'storyboard_source'=>'nullable|string|max:100000',
            'style'=>'nullable|string|max:191','shot_limit'=>['required',Rule::in([15,30])],
            'script_mode'=>['sometimes',Rule::in(['auto','talking','mixed'])],
            'frame_ratio'=>['sometimes',Rule::in(['landscape','portrait'])],
            'video_mode'=>['sometimes',Rule::in(['short','story'])],
            'allow_background_music'=>['sometimes','boolean'],
            'style_preset'=>['sometimes',Rule::in(array_keys(CreativeLibrary::styles()))],
        ]);
        $kind=$v['input_kind']??($project->input_kind??'script');
        $source=(string)($v['storyboard_source']??'');
        $this->validateSource($kind,(string)($v['script']??''),$source);
        if($kind==='storyboard' && trim($source)!==trim((string)($project->storyboard_source??''))) {
            // Keep old script and segments as a recoverable draft, but block
            // regenerating assets until this new source is expanded.
            $v['storyboard_dirty']=true;
        } elseif((string)($v['script']??'')!==(string)($project->script??'')) {
            // An edited full script is now the authoritative source.
            $v['script_segments']=null;
            $v['storyboard_dirty']=false;
        } elseif($kind!=='storyboard') {
            $v['storyboard_dirty']=false;
        }
        $v['input_kind']=$kind;
        $v['video_mode']=$v['video_mode']??($project->video_mode??'short');
        $v['allow_background_music']=$request->boolean('allow_background_music',false);
        $preset=$v['style_preset']??($project->style_preset??'custom');
        $style=$preset==='custom'
            ?trim((string)($v['style']??$project->style))
            :(string)(CreativeLibrary::styles()[$preset]['label']??'');
        if($style==='')
            throw \Illuminate\Validation\ValidationException::withMessages([
                'style'=>'选择自定义风格时，请填写画风名称。',
            ]);
        $v['style']=$style;
        $v['style_preset']=$preset;
        $previousMax=DB::table('shots')->where('project_id',$id)->max('duration_seconds')??0;
        if ($previousMax>(int)$v['shot_limit']) {
            $message='现有镜头超过选择的时长上限，请重新生成分镜。';
            if($request->expectsJson())return response()->json([
                'message'=>$message,'errors'=>['shot_limit'=>[$message]]
            ],422);
            return back()->withErrors(['shot_limit'=>$message]);
        }
        DB::table('projects')->where('id',$id)->update($v+['updated_at'=>now()]);
        if($request->expectsJson()) {
            $updated=$this->project($id);
            return response()->json([
                'ok'=>true,'message'=>'剧本设置已保存',
                'storyboard_source'=>$updated->storyboard_source??'',
                'input_kind'=>$updated->input_kind??'script',
                'storyboard_dirty'=>(bool)($updated->storyboard_dirty??false),
                'has_script'=>trim((string)$updated->script)!=='',
                'can_expand'=>($updated->input_kind??'script')==='storyboard'
                    &&$updated->status!=='generating'
                    &&trim((string)($updated->storyboard_source??''))!=='',
            ]);
        }
        return redirect()->to(route('project.show',$id).'#script-editor')->with('ok','剧本设置已保存');
    }
}
