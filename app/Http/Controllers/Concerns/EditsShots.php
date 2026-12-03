<?php
namespace App\Http\Controllers\Concerns;

use App\Services\PromptBuilder;
use App\Services\ShotPromptResults;
use App\Services\ShotMaterialPackage;
use App\Services\ShotAssetSelection;
use App\Services\ShotText;
use App\Services\ShotDelivery;
use Illuminate\Validation\ValidationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use RuntimeException;

/** Shot editing, selected references, adapted prompts and material packages. */
trait EditsShots
{
    private function validateShotText(array $parts):void
    {
        $errors=[];
        if(trim((string)$parts['visual'])==='')$errors['shot_content']=['请输入镜头画面描述'];
        if(mb_strlen((string)$parts['visual'])>20000)
            $errors['shot_content']=['画面描述不能超过 20000 字'];
        if(mb_strlen((string)$parts['dialogue'])>20000)
            $errors['shot_content']=['台词不能超过 20000 字'];
        if(mb_strlen((string)$parts['action_before'])>5000)
            $errors['shot_content']=['开口前动作不能超过 5000 字'];
        if($errors)throw \Illuminate\Validation\ValidationException::withMessages($errors);
    }

    private function updatedShotDelivery(object $saved,array $parts):string
    {
        $spoken=trim((string)$parts['dialogue']);
        if($spoken==='')return 'none';
        if(trim((string)($saved->dialogue??''))===$spoken &&
            in_array($saved->delivery??'',['on_camera','conversation','voiceover'],true))
            return $saved->delivery;
        if(in_array($saved->delivery??'',['conversation','voiceover'],true))
            return $saved->delivery;
        return ShotDelivery::normalize('on_camera',$spoken,(string)$parts['visual']);
    }

    public function saveShot(Request $request,int $id,int $shot) {
        $project=$this->project($id);
        if($project->status==='generating') {
            $message='正在生成新的分镜，请完成后再保存，以免修改被覆盖。';
            if($request->expectsJson())return response()->json(['message'=>$message],409);
            return redirect()->to(route('project.show',$id).'#shot-'.$shot)
                ->withErrors(['shot'=>$message]);
        }
        if (!DB::table('shots')->where('id',$shot)->where('project_id',$id)->exists()) abort(404);
        $single=$request->exists('shot_content');
        if($single){
            $v=$request->validate([
                'title'=>'required|string|max:191',
                'shot_content'=>'required|string|max:45000',
                'on_screen_text'=>'nullable|string|max:5000',
                'duration_seconds'=>'required|integer|min:1|max:'.$project->shot_limit,
            ]);
            $original=DB::table('shots')->where('id',$shot)->where('project_id',$id)->first();
            $parts=ShotText::parse($v['shot_content'],$original);
            $this->validateShotText($parts);
            unset($v['shot_content']);
            $v=array_merge($v,$parts);
            $v['delivery']=$this->updatedShotDelivery($original,$parts);
        }else{
            // Backward-compatible machine and legacy editor payloads.
            $v=$request->validate([
                'title'=>'required|string|max:191','visual'=>'required|string|max:20000',
                'dialogue'=>'nullable|string|max:20000','action_before'=>'nullable|string|max:5000',
                'on_screen_text'=>'nullable|string|max:5000',
                'delivery'=>['sometimes',Rule::in(['on_camera','conversation','voiceover','none'])],
                'duration_seconds'=>'required|integer|min:1|max:'.$project->shot_limit,
            ]);
        }
        DB::table('shots')->where('id',$shot)->update($v+['updated_at'=>now()]);
        if($request->expectsJson()){
            $saved=DB::table('shots')->where('id',$shot)->where('project_id',$id)->first();
            return response()->json([
                'ok'=>true,'message'=>'镜头已保存',
                'title'=>$v['title'],'duration_seconds'=>(int)$v['duration_seconds'],
                'shot_content'=>ShotText::format($saved),
                'references'=>ShotAssetSelection::references($project,$saved),
            ]);
        }
        return redirect()->to(route('project.show',$id).'#shot-'.$shot)->with('ok','镜头已保存');
    }
    public function saveShotAssets(Request $request,int $id,int $shot)
    {
        $this->project($id);
        if(!DB::table('shots')->where('project_id',$id)->where('id',$shot)->exists())abort(404);
        $values=$request->validate([
            'asset_ids'=>'present|array|max:100',
            'asset_ids.*'=>'integer|min:1',
        ]);
        try{
            $chosen=ShotAssetSelection::save($id,$shot,$values['asset_ids'],'manual');
            return response()->json([
                'ok'=>true,'message'=>'已保存本镜参考资产',
                'selected_ids'=>$chosen,'mode'=>'manual',
            ]);
        }catch(RuntimeException $e){
            return response()->json(['ok'=>false,'message'=>$e->getMessage()],409);
        }
    }

    public function recognizeShotAssets(Request $request,int $id,int $shot)
    {
        $project=$this->project($id);
        $item=DB::table('shots')->where('project_id',$id)->where('id',$shot)->first();
        if(!$item)abort(404);
        if($project->status==='generating')
            return response()->json(['ok'=>false,'message'=>'分镜生成过程中不能重新识别资产'],409);
        if($request->exists('shot_content')){
            $edited=$request->validate([
                'title'=>'required|string|max:191',
                'shot_content'=>'required|string|max:45000',
                'duration_seconds'=>'required|integer|min:1|max:'.$project->shot_limit,
            ]);
            $parts=ShotText::parse($edited['shot_content'],$item);
            $this->validateShotText($parts);
            $item=clone $item;
            $item->title=$edited['title'];
            foreach($parts as $field=>$value)$item->$field=$value;
            $item->delivery=$this->updatedShotDelivery(
                DB::table('shots')->where('id',$shot)->first(),$parts
            );
        }elseif($request->has('visual')){
            $edited=$request->validate([
                'title'=>'required|string|max:191','visual'=>'required|string|max:20000',
                'duration_seconds'=>'required|integer|min:1|max:'.$project->shot_limit,
            ]);
            $item=clone $item;
            foreach($edited as $field=>$value)$item->$field=$value;
        }
        try{
            $suggested=ShotAssetSelection::recommend($project,$item);
            $chosen=ShotAssetSelection::save($id,$shot,$suggested,'ai');
            return response()->json([
                'ok'=>true,'message'=>'AI 已识别本镜参考资产，可继续勾选调整',
                'selected_ids'=>$chosen,'mode'=>'ai',
            ]);
        }catch(RuntimeException $e){
            return response()->json(['ok'=>false,'message'=>$e->getMessage()],422);
        }
    }

    public function prompt(int $id,int $shot,Request $request,PromptBuilder $builder) {
        $project=$this->project($id);
        $item=DB::table('shots')->where('id',$shot)->where('project_id',$id)->first();
        if (!$item) abort(404);
        $v=$request->validate([
            'target'=>['required',Rule::in(['kling','seedance','stable-diffusion'])],
        ]);
        // Use the current editor values when provided, without changing the
        // saved shot. This avoids generating stale prompts for unsaved edits.
        if($request->exists('shot_content')){
            $editing=$request->validate([
                'title'=>'required|string|max:191',
                'shot_content'=>'required|string|max:45000',
                'duration_seconds'=>'required|integer|min:1|max:'.$project->shot_limit,
            ]);
            $parts=ShotText::parse($editing['shot_content'],$item);
            $this->validateShotText($parts);
            $item=clone $item;
            $item->title=$editing['title'];
            $item->duration_seconds=$editing['duration_seconds'];
            foreach($parts as $field=>$value)$item->$field=$value;
            $item->delivery=$this->updatedShotDelivery(
                DB::table('shots')->where('id',$shot)->first(),$parts
            );
        }elseif($request->has('visual')){
            $editing=$request->validate([
                'title'=>'required|string|max:191',
                'visual'=>'required|string|max:20000',
                'action_before'=>'nullable|string|max:5000',
                'dialogue'=>'nullable|string|max:20000',
                'delivery'=>['sometimes',Rule::in(['on_camera','conversation','voiceover','none'])],
                'duration_seconds'=>'required|integer|min:1|max:'.$project->shot_limit,
            ]);
            $item=clone $item;
            foreach($editing as $field=>$value)$item->$field=$value;
        }
        // The checkbox set is authoritative even if the user clicked
        // generate immediately after changing a selection.
        $selection=null;
        if($request->boolean('asset_ids_present')){
            $chosen=$request->validate([
                'asset_ids'=>'sometimes|array|max:100',
                'asset_ids.*'=>'integer|min:1',
            ]);
            $selection=ShotAssetSelection::activeIds($id,$chosen['asset_ids']??[]);
        }
        try {
            return response()->json(ShotPromptResults::generate($builder,$project,$item,$v['target'],$selection));
        }catch(RuntimeException $e){
            return response()->json(['message'=>$e->getMessage()],422);
        }
    }
    public function downloadShotMaterials(int $id,int $shot,Request $request,PromptBuilder $builder)
    {
        $project=$this->project($id);
        $item=DB::table('shots')->where('project_id',$id)->where('id',$shot)->first()??abort(404);
        $v=$request->validate(['target'=>['required',Rule::in(['kling','seedance','stable-diffusion'])]]);
        if($project->status==='generating')abort(409,'分镜生成中，请完成后下载。');
        try{
            $path=ShotMaterialPackage::create($project,$item,$v['target'],$builder);
        }catch(RuntimeException $e){
            abort(409,$e->getMessage());
        }
        return response()->download($path,'shot-'.$item->sequence.'-'.$v['target'].'.zip',[
            'Content-Type'=>'application/zip','Cache-Control'=>'private, no-store',
            'X-Content-Type-Options'=>'nosniff',
        ])->deleteFileAfterSend(true);
    }
}
