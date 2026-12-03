<?php
namespace App\Http\Controllers\Concerns;

use App\Services\PromptPresets;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use RuntimeException;

/** Model configuration and prompt presets. */
trait ManagesStudioSettings
{
    public function settings() {
        $rows=DB::table('settings')->where('key','like','ai.%')->pluck('value','key');
        $prompts=[];
        foreach(PromptPresets::VISIBLE_KINDS as $kind) {
            $label=PromptPresets::LABELS[$kind];
            $prompts[$kind]=[
                'label'=>$label,'mode'=>PromptPresets::mode($kind),
                'reference'=>PromptPresets::reference($kind),
                'custom'=>PromptPresets::custom($kind),
                'source'=>PromptPresets::SOURCES[$kind],
                'source_url'=>PromptPresets::LINKS[$kind],
            ];
        }
        return view('settings',[
            'textApiBase'=>$rows['ai.text.api_base']??$rows['ai.api_base']??'https://api.openai.com/v1',
            'textModel'=>$rows['ai.text.model']??$rows['ai.model']??'',
            'textHasKey'=>!empty($rows['ai.text.api_key']??$rows['ai.api_key']??null),
            'imageApiBase'=>$rows['ai.image.api_base']??'https://api.openai.com/v1',
            'imageModel'=>$rows['ai.image.model']??'',
            'imageDelivery'=>$rows['ai.image.delivery']??'chatgpt2api_tasks',
            'imageHasKey'=>!empty($rows['ai.image.api_key']??null),
            'prompts'=>$prompts,
        ]);
    }
    public function savePromptSettings(Request $request) {
        $v=$request->validate([
            'kind'=>['required',Rule::in(array_keys(PromptPresets::LABELS))],
            'mode'=>['required',Rule::in(['reference','custom'])],
            'reference'=>'required_if:mode,reference|nullable|string|max:25000',
            'custom'=>'nullable|string|max:25000',
        ]);
        // Hidden inactive editor is omitted from the form. Preserve its
        // persisted content instead of silently clearing the other version.
        $reference=array_key_exists('reference',$v)&&$v['reference']!==null
            ?$v['reference']:PromptPresets::reference($v['kind']);
        $custom=array_key_exists('custom',$v)?($v['custom']??'')
            :PromptPresets::custom($v['kind']);
        PromptPresets::save($v['kind'],$v['mode'],$reference,$custom);
        $message='已保存「'.PromptPresets::LABELS[$v['kind']].'」提示词，后续生成会使用当前选定模式';
        if($request->expectsJson())return response()->json([
            'ok'=>true,'message'=>$message,'mode'=>$v['mode'],'kind'=>$v['kind'],
        ]);
        return back()->with('ok',$message);
    }
    public function resetPromptSettings(string $kind) {
        PromptPresets::reset($kind);
        $message='已恢复「'.PromptPresets::LABELS[$kind].'」原始参考提示词';
        if(request()->expectsJson())return response()->json([
            'ok'=>true,'message'=>$message,'kind'=>$kind,
            'mode'=>'reference','reference'=>PromptPresets::reference($kind),
        ]);
        return back()->with('ok',$message);
    }
    public function detectModels(Request $request,\App\Services\ModelDiscovery $discovery)
    {
        $v=$request->validate([
            'kind'=>['required',Rule::in(['text','image'])],
            'api_base'=>'required|url|starts_with:https://|max:250',
            'api_key'=>'nullable|string|max:2000',
        ]);
        try{
            return response()->json(
                $discovery->discover($v['kind'],$v['api_base'],$v['api_key']??null)
            );
        }catch(\Throwable $e){
            return response()->json(['error'=>$e instanceof RuntimeException
                ?$e->getMessage():'模型列表检测出现服务器错误，请检查私有日志'],422);
        }
    }

    public function saveSettings(Request $request) {
        $v=$request->validate([
            'kind'=>['required',Rule::in(['text','image'])],
            'api_base'=>'required|url|starts_with:https://|max:250',
            'model'=>'required|string|max:191',
            'api_key'=>'nullable|string|max:2000',
            'delivery'=>['nullable',Rule::in(['chatgpt2api_tasks','openai_sync'])],
        ]);
        try{
            $v['api_base']=\App\Services\ModelEndpoint::parse($v['api_base'])['base'];
        }catch(RuntimeException $e){
            $message=$e->getMessage();
            if($request->expectsJson())return response()->json(['ok'=>false,'message'=>$message],422);
            return back()->withErrors(['api_base'=>$message]);
        }
        $type=$v['kind'];
        $prefix='ai.'.$type.'.';
        DB::transaction(function() use ($v,$prefix) {
            $fields=['api_base'=>$v['api_base'],'model'=>$v['model']];
            if($v['kind']==='image')$fields['delivery']=$v['delivery']??'chatgpt2api_tasks';
            foreach($fields as $k=>$value)
                DB::table('settings')->updateOrInsert(['key'=>$prefix.$k],[
                    'value'=>$value,'updated_at'=>now(),
                ]);
            if (filled($v['api_key']??null))
                DB::table('settings')->updateOrInsert(['key'=>$prefix.'api_key'],[
                    'value'=>Crypt::encryptString($v['api_key']),'updated_at'=>now(),
                ]);
        });
        $message=($type==='text'?'文本':'图片').'模型配置已保存。API Key 仅存储加密值，未输入新密钥则保留旧值。';
        if($request->expectsJson())return response()->json([
            'ok'=>true,'message'=>$message,'kind'=>$type,
            'key_updated'=>filled($v['api_key']??null),
        ]);
        return back()->with('ok',$message);
    }
}
