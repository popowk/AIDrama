<?php
namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use ZipArchive;

final class ShotMaterialPackage
{
    public static function create(object $project,object $shot,string $target,PromptBuilder $builder):string
    {
        $refs=ShotAssetSelection::references($project,$shot);
        $ids=array_column($refs,'id');
        $saved=DB::table('shot_prompt_results')->where('shot_id',$shot->id)
            ->where('target',$target)->first();
        // Never silently generate or export a stale prompt alongside different images.
        if(!$saved||!is_string($saved->prompt)||trim($saved->prompt)===''||
            $saved->fingerprint!==$builder->fingerprint($project,$shot,$target,$ids))
            throw new RuntimeException('请先保存当前镜头和参考资产选择，再生成此平台的适配提示词后下载。');
        if(count($refs)>100)throw new RuntimeException('本镜参考资产过多，请减少选中项后下载。');

        $storage=Storage::disk('local');
        $assets=DB::table('assets')->where('project_id',$project->id)
            ->where('is_archived',false)->whereIn('id',$ids)->get()->keyBy('id');
        $root=realpath($storage->path('projects/'.$project->id.'/assets'));
        $files=[];$manifest=[];$total=0;
        foreach($refs as $ref){
            $asset=$assets->get($ref['id']);
            $relative=(string)($asset->file_path??'');
            $prefix='projects/'.$project->id.'/assets/';
            $path=$root&&str_starts_with($relative,$prefix)&&
                preg_match('~^projects/[0-9]+/assets/[a-f0-9]{32}\.(png|jpg|webp)$~D',$relative)
                ?realpath($storage->path($relative)):false;
            $entry=['name'=>$ref['name'],'type'=>$ref['type'],'file'=>null];
            if($path&&str_starts_with($path,$root.DIRECTORY_SEPARATOR)&&is_file($path)&&is_readable($path)){
                $size=filesize($path);
                if($size===false||$size>20*1024*1024||($total+=$size)>256*1024*1024)
                    throw new RuntimeException('素材包超过安全大小限制，请减少选中图片。');
                $safe=trim(mb_substr((string)preg_replace('/[\\\\\/\x00-\x1F\x7F:*?"<>|]+/u','_', $ref['name']),0,80),'. ');
                $kind=['character'=>'人物','scene'=>'场景','prop'=>'道具'][$ref['type']]??'素材';
                $name='参考图/'.$kind.'/'.$ref['id'].'-'.($safe?:'资产').'.'.pathinfo($relative,PATHINFO_EXTENSION);
                $files[$name]=$path;
                $entry['file']=$name;
            }
            $manifest[]=$entry;
        }
        $description="镜头：".$shot->title."\n平台：".$target."\n时长：".$shot->duration_seconds." 秒\n";
        $description.="请将参考图实际上传至目标视频平台，素材包不会代为上传。\n";
        foreach($manifest as $entry)
            $description.=$entry['name']."：".($entry['file']??'缺少参考原图，请补充后再使用')."\n";
        $temp=tempnam($storage->path(''),'shot-package-');
        if($temp===false)throw new RuntimeException('无法创建私有素材包，请检查存储权限。');
        $zip=new ZipArchive();
        $opened=false;
        try{
            if($zip->open($temp,ZipArchive::OVERWRITE)!==true)
                throw new RuntimeException('无法创建 ZIP 素材包。');
            $opened=true;
            if(!$zip->addFromString('提示词.txt',$saved->prompt)||
               !$zip->addFromString('素材说明.txt',$description))
                throw new RuntimeException('无法写入素材包文本。');
            foreach($files as $name=>$path){
                if(!$zip->addFile($path,$name)||!$zip->setCompressionName($name,ZipArchive::CM_STORE))
                    throw new RuntimeException('无法写入参考原图。');
            }
            $ok=$zip->close();
            $opened=false;
            if(!$ok)throw new RuntimeException('无法完成素材包。');
            return $temp;
        }catch(\Throwable $e){
            if($opened){try{@$zip->close();}catch(\Throwable $ignored){}}
            @unlink($temp);
            throw $e;
        }
    }
}
