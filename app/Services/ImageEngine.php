<?php
namespace App\Services;

use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use RuntimeException;

class ImageEngine
{
    public static function referenceSupported():bool
    {
        $settings=DB::table('settings')->whereIn('key',[
            'ai.image.delivery','ai.image.api_base','ai.image.model',
        ])->pluck('value','key');
        return ($settings['ai.image.delivery']??'')==='openai_sync' &&
            rtrim(trim((string)($settings['ai.image.api_base']??'')),'/')==='https://api.openai.com/v1' &&
            in_array(trim((string)($settings['ai.image.model']??'')),[
                'gpt-image-1','gpt-image-1-mini','gpt-image-1.5','gpt-image-2','gpt-image-2-2026-04-21',
            ],true);
    }

    public function generate(object $project,object $asset):array
    {
        return $this->requestImage($project,$asset,null);
    }

    public function generateWithReference(object $project,object $asset):array
    {
        if(!self::referenceSupported())
            throw new RuntimeException('当前图片接口未确认支持参考图编辑，请使用普通生图。');
        if(AssetOrigin::needsUpload($asset->type,$asset->name,(string)$asset->description,$asset->source_kind))
            throw new RuntimeException('真实品牌产品和 Logo 不允许 AI 修改原图。');
        $relative=(string)($asset->file_path??'');
        $prefix='projects/'.$project->id.'/assets/';
        if(!str_starts_with($relative,$prefix)||
            !preg_match('~^projects/[0-9]+/assets/[a-f0-9]{32}\.(png|jpg|webp)$~D',$relative))
            throw new RuntimeException('当前资产没有可用的生成原图。');
        $storage=\Illuminate\Support\Facades\Storage::disk('local');
        $root=realpath($storage->path($prefix));
        $path=realpath($storage->path($relative));
        if(!$root||!$path||!str_starts_with($path,$root.DIRECTORY_SEPARATOR)||!is_file($path)||!is_readable($path))
            throw new RuntimeException('原图不存在或不可读取。');
        $size=filesize($path);
        if($size===false||$size<64||$size>20*1024*1024)
            throw new RuntimeException('参考图大小无效或超过 20MB。');
        $info=@getimagesize($path);
        $mime=$info['mime']??'';
        if(!in_array($mime,['image/png','image/jpeg','image/webp'],true))
            throw new RuntimeException('参考图格式不受支持。');
        $bytes=file_get_contents($path);
        if(!is_string($bytes)||strlen($bytes)!==$size)
            throw new RuntimeException('无法完整读取参考图。');
        return $this->requestImage($project,$asset,['bytes'=>$bytes,'mime'=>$mime,'extension'=>pathinfo($path,PATHINFO_EXTENSION)]);
    }

    private function requestImage(object $project,object $asset,?array $reference):array
    {
        if($asset->source_kind==='upload')
            throw new RuntimeException('Logo、品牌产品和真实型号必须上传原始素材，不能由 AI 重新生成。');
        $settings=DB::table('settings')->whereIn('key',[
            'ai.image.api_key','ai.image.api_base','ai.image.model',
        ])->pluck('value','key');
        $encrypted=(string)($settings['ai.image.api_key']??'');
        $model=trim((string)($settings['ai.image.model']??''));
        $base=rtrim((string)($settings['ai.image.api_base']??''),'/');
        if(!$encrypted||!$model||!$base)
            throw new RuntimeException('请先在模型设置中完整填写图片 API、模型名称和密钥');
        try {$key=Crypt::decryptString($encrypted);}
        catch(\Throwable $e){throw new RuntimeException('图片 API Key 无法解密，请重新保存密钥');}
        $endpoint=ModelEndpoint::parse($base);
        $base=$endpoint['base'];
        $transport=ModelEndpoint::options($endpoint);
        $frame=FrameProfile::effective($project,$asset);
        $size=FrameProfile::requestSize($frame,$model);
        $prompt=AssetImagePrompt::build($project,$asset);
        $client=Http::withToken($key)->acceptJson()
            ->withoutRedirecting()->withOptions($transport)->connectTimeout(15)->timeout(165);
        $payload=['model'=>$model,'prompt'=>$prompt,'n'=>1,'size'=>$size];
        if($reference!==null){
            // Explicit official Images edits request only. Never silently
            // downgrade to a second paid text-only generation on failure.
            if($base!=='https://api.openai.com/v1'||!self::referenceSupported())
                throw new RuntimeException('图片接口配置已改变，请重新确认参考图编辑。');
            if(!($asset->prompt_override??false))
                $payload['prompt'].="\n以上一张实际输入图片为外貌、结构和画风参考，保持同一资产身份，按当前提示词调整。";
            $res=$client->attach('image',$reference['bytes'],'reference.'.$reference['extension'],
                ['Content-Type'=>$reference['mime']])->post($base.'/images/edits',$payload);
        }else{
            $res=$client->asJson()->post($base.'/images/generations',$payload);
        }
        if(!$res->successful())
            throw new RuntimeException('图片模型请求失败（HTTP '.$res->status().'），请检查兼容接口、模型或余额');
        $encoded=$res->json('data.0.b64_json');
        if(!is_string($encoded)||$encoded==='')
            throw new RuntimeException('接口未返回 base64 图片；请使用支持 /images/generations 返回 b64_json 的模型');
        if(strlen($encoded)>32*1024*1024)
            throw new RuntimeException('图片响应过大，已拒绝保存');
        $bytes=base64_decode($encoded,true);
        if(!is_string($bytes)||strlen($bytes)>20*1024*1024||strlen($bytes)<64)
            throw new RuntimeException('图片数据无效或超过 20 MB 限额');
        $info=@getimagesizefromstring($bytes);
        $mime=is_array($info)?($info['mime']??''):'';
        $ext=match($mime) {
            'image/jpeg'=>'jpg','image/png'=>'png','image/webp'=>'webp',
            default=>null,
        };
        if(!$ext||$info[0]>8192||$info[1]>8192)
            throw new RuntimeException('图片格式或尺寸不受支持，仅接收 JPG、PNG、WebP');
        return ['data'=>$bytes,'extension'=>$ext,'mime'=>$mime];
    }
}
