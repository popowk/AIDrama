<?php
namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use ZipArchive;

/** Portable project-only archive; never export settings, keys, sessions or live jobs. */
final class ProjectBackup
{
    private const MAX_TOTAL=256*1024*1024;
    private const MAX_IMAGE=20*1024*1024;
    private const MAX_JSON=16*1024*1024;
    private const MAX_ENTRIES=3000;
    private const PROJECT='name script style shot_limit script_mode detected_mode frame_ratio style_preset input_kind storyboard_source script_segments storyboard_dirty video_mode allow_background_music';
    private const SHOT='sequence title visual dialogue action_before duration_seconds prompt on_screen_text delivery asset_selection_mode';
    private const ASSET='type name description prompt file_path voice_description source_kind frame_ratio is_archived prompt_override';

    private static function only(array $row,string $fields):array
    {
        $result=array_intersect_key($row,array_flip(explode(' ',$fields)));
        foreach($result as $value)if($value!==null&&!is_scalar($value))
            self::fail('备份字段类型无效。');
        return $result;
    }
    private static function rows($query):array
    {
        return $query->get()->map(static fn($r)=>(array)$r)->all();
    }
    private static function fail(string $message):never {throw new RuntimeException($message);}
    private static function safeDate(mixed $value):string
    {
        if(is_string($value)&&preg_match('/^20[0-9]{2}-[0-9]{2}-[0-9]{2} [0-9]{2}:[0-9]{2}:[0-9]{2}$/D',$value)){
            $date=\DateTimeImmutable::createFromFormat('!Y-m-d H:i:s',$value);
            if($date&&$date->format('Y-m-d H:i:s')===$value)return $value;
        }
        return now()->toDateTimeString();
    }
    private static function id(mixed $value):int
    {
        $id=filter_var($value,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
        if($id===false)self::fail('备份包含无效记录编号。');
        return $id;
    }
    private static function list(mixed $value):array
    {
        if(!is_array($value)||!array_is_list($value)||count($value)>10000)
            self::fail('备份记录结构或数量异常。');
        return $value;
    }
    private static function imageName(int $projectId,string $path):string
    {
        if(!str_starts_with($path,'projects/'.$projectId.'/assets/')||
            !preg_match('~^projects/[0-9]+/assets/[a-f0-9]{32}\.(png|jpg|webp)$~D',$path))
            self::fail('项目图片路径异常，已停止操作。');
        return 'images/'.basename($path);
    }

    private static function snapshot(array $row,int $projectId):array
    {
        $data=json_decode((string)($row['payload']??''),true,512,JSON_THROW_ON_ERROR);
        if(!is_array($data)||!in_array($data['version']??null,[1,2],true)||
            !is_array($data['project_settings']??[]))
            self::fail('历史版本格式异常。');
        $shots=self::list($data['shots']??null);
        $assets=self::list($data['assets']??null);
        if(count($shots)!==(int)($row['shot_count']??-1)||count($assets)!==(int)($row['asset_count']??-1))
            self::fail('历史版本记录数量不匹配。');
        foreach(array_merge($shots,$assets) as $record)
            if(!is_array($record)||(int)($record['project_id']??0)!==$projectId)
                self::fail('历史版本记录归属不匹配。');
        return ['reason'=>in_array($row['reason']??null,['before_regeneration','before_restore'],true)?$row['reason']:'before_regeneration',
            'created_at'=>$row['created_at']??null,
            'shots'=>$shots,'assets'=>$assets,
            'links'=>self::list($data['shot_asset_links']??[]),
            'prompts'=>self::list($data['shot_prompt_results']??[]),
            'project_settings'=>self::only($data['project_settings']??[],'detected_mode shot_limit style video_mode frame_ratio')];
    }

    private static function cleanVersion(array $version,int $projectId):array
    {
        $shots=[];$assets=[];$links=[];$prompts=[];$sequences=[];
        foreach(self::list($version['shots']??null) as $row){
            if(!is_array($row))self::fail('分镜记录无效。');
            $id=self::id($row['id']??null);
            $sequence=self::id($row['sequence']??null);
            if(isset($shots[$id])||isset($sequences[$sequence])||$sequence>10000||
                !is_string($row['title']??null)||mb_strlen($row['title'])>191||
                !is_string($row['visual']??null)||!in_array((int)($row['duration_seconds']??0),range(1,30),true))
                self::fail('分镜记录不完整或重复。');
            $sequences[$sequence]=true;
            $shots[$id]=['id'=>$id]+self::only($row,self::SHOT);
        }
        foreach(self::list($version['assets']??null) as $row){
            if(!is_array($row))self::fail('资产记录无效。');
            $id=self::id($row['id']??null);
            if(isset($assets[$id])||!in_array($row['type']??null,['character','scene','prop'],true)||
                !is_string($row['name']??null)||$row['name']===''||mb_strlen($row['name'])>191||
                !in_array($row['source_kind']??null,['upload','generate'],true))
                self::fail('资产记录不完整或重复。');
            $path=$row['file_path']??null;
            if($path!==null&&$path!==''){
                if(!is_string($path))self::fail('图片路径无效。');
                self::imageName($projectId,$path);
            }
            $assets[$id]=['id'=>$id]+self::only($row,self::ASSET);
        }
        foreach(self::list($version['links']??[]) as $row){
            if(!is_array($row))self::fail('镜头资产关联无效。');
            $s=self::id($row['shot_id']??null);$a=self::id($row['asset_id']??null);
            if(!isset($shots[$s],$assets[$a])||isset($links[$s.':'.$a]))
                self::fail('镜头资产关联缺失或重复。');
            $links[$s.':'.$a]=['shot_id'=>$s,'asset_id'=>$a];
        }
        foreach(self::list($version['prompts']??[]) as $row){
            if(!is_array($row))self::fail('平台提示词记录无效。');
            $s=self::id($row['shot_id']??null);$target=$row['target']??null;
            if(!isset($shots[$s])||!in_array($target,['kling','seedance','stable-diffusion'],true)||
                !is_string($row['prompt']??null)||trim($row['prompt'])===''||isset($prompts[$s.':'.$target]))
                self::fail('平台提示词记录不完整或重复。');
            $prompts[$s.':'.$target]=['shot_id'=>$s,'target'=>$target,'prompt'=>$row['prompt'],
                // Imported IDs and model settings may differ. Keep text but require revalidation.
                'fingerprint'=>str_repeat('0',64)];
        }
        return ['shots'=>array_values($shots),'assets'=>array_values($assets),'links'=>array_values($links),'prompts'=>array_values($prompts)];
    }

    public static function export(int $id):string
    {
        return DB::transaction(static function()use($id){
            $project=DB::table('projects')->where('id',$id)->lockForUpdate()->first()??abort(404);
            if($project->status==='generating'||
                DB::table('generation_jobs')->where('project_id',$id)->whereIn('status',['queued','running'])->exists()||
                DB::table('assets')->where('project_id',$id)->where('image_status','generating')->exists())
                self::fail('生成任务尚未完成，请完成后再备份。');
            $shots=self::rows(DB::table('shots')->where('project_id',$id)->orderBy('sequence'));
            $current=self::cleanVersion([
                'shots'=>$shots,'assets'=>self::rows(DB::table('assets')->where('project_id',$id)),
                'links'=>self::rows(DB::table('shot_asset_links')->whereIn('shot_id',array_column($shots,'id'))),
                'prompts'=>self::rows(DB::table('shot_prompt_results')->whereIn('shot_id',array_column($shots,'id'))->whereNotNull('prompt')),
            ],$id);
            $history=[];
            foreach(DB::table('project_snapshots')->where('project_id',$id)->orderBy('id')->lazyById(20) as $row){
                $snap=self::snapshot((array)$row,$id);
                $history[]=self::cleanVersion($snap,$id)+self::only($snap,'reason created_at project_settings');
                if(count($history)>1000)self::fail('历史版本数量超过备份上限。');
            }
            $storage=Storage::disk('local');
            $root=realpath($storage->path('projects/'.$id.'/assets'));
            $base=realpath($storage->path(''));
            $files=[];$missing=[];$total=0;
            foreach(array_merge([$current],$history) as $version)
                foreach($version['assets'] as $asset){
                    $relative=$asset['file_path']??null;
                    if(!$relative)continue;
                    $name=self::imageName($id,$relative);
                    if(isset($files[$name])||isset($missing[$name]))continue;
                    $path=$root?realpath($storage->path($relative)):false;
                    if(!$path||!is_file($path)){$missing[$name]=true;continue;}
                    if(!$base||$root!==$base.'/projects/'.$id.'/assets'||dirname($path)!==$root||is_link($storage->path($relative)))
                        self::fail('素材目录位置异常。');
                    $size=filesize($path);
                    if($size===false||$size>self::MAX_IMAGE||($total+=$size)>self::MAX_TOTAL||
                        count($files)>=self::MAX_ENTRIES-1)
                        self::fail('项目备份超过 256MB 或文件数量上限。');
                    $hash=hash_file('sha256',$path);
                    if(!$hash)self::fail('无法读取原图校验值。');
                    $files[$name]=['path'=>$path,'sha256'=>$hash,'bytes'=>$size];
                }
            $manifest=['format'=>'aidrama-project','version'=>1,'source_project_id'=>$id,
                'project'=>self::only((array)$project,self::PROJECT),'current'=>$current,'history'=>$history,
                'images'=>array_map(static fn($f)=>self::only($f,'sha256 bytes'),$files),
                'missing_images'=>array_keys($missing)];
            $json=json_encode($manifest,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR);
            if(strlen($json)>self::MAX_JSON||$total+strlen($json)>self::MAX_TOTAL)
                self::fail('项目备份元数据过大。');
            $tmp=tempnam($storage->path(''),'project-backup-');
            if($tmp===false)self::fail('无法创建私有备份文件。');
            $zip=new ZipArchive();$opened=false;
            try{
                if($zip->open($tmp,ZipArchive::OVERWRITE)!==true)self::fail('无法创建备份 ZIP。');
                $opened=true;
                if(!$zip->addFromString('manifest.json',$json))self::fail('无法写入备份清单。');
                foreach($files as $name=>$file)
                    if(!$zip->addFile($file['path'],$name)||!$zip->setCompressionName($name,ZipArchive::CM_STORE))
                        self::fail('无法写入备份原图。');
                $ok=$zip->close();$opened=false;
                if(!$ok)self::fail('无法完成备份。');
                return $tmp;
            }catch(\Throwable $e){
                if($opened){try{@$zip->close();}catch(\Throwable $ignored){}}
                @unlink($tmp);throw $e;
            }
        });
    }

    private static function remap(array $version,int $projectId,array $shotIds,array $assetIds,array $images,int $sourceId):array
    {
        $shots=[];$assets=[];$links=[];$prompts=[];
        foreach($version['shots'] as $row){
            $shots[]=['id'=>$shotIds[$row['id']],'project_id'=>$projectId,'created_at'=>now()->toDateTimeString(),
                'updated_at'=>now()->toDateTimeString()]+self::only($row,self::SHOT);
        }
        foreach($version['assets'] as $row){
            $old=$row['file_path']??null;
            $path=$old?($images[self::imageName($sourceId,$old)]??null):null;
            $asset=self::only($row,self::ASSET);
            $asset['file_path']=$path;
            $asset['image_status']=$path?'ready':($old?'error':'pending');
            $asset['image_error']=$old&&!$path?'备份中的参考原图缺失，请重新上传或生成':null;
            $asset['image_task_id']=null;$asset['image_remote_status']=null;
            $asset['image_started_at']=null;$asset['image_poll_after']=null;$asset['image_resume_attempted']=false;
            $assets[]=['id'=>$assetIds[$row['id']],'project_id'=>$projectId,'created_at'=>now()->toDateTimeString(),
                'updated_at'=>now()->toDateTimeString()]+$asset;
        }
        foreach($version['links'] as $row)$links[]=['shot_id'=>$shotIds[$row['shot_id']],'asset_id'=>$assetIds[$row['asset_id']]];
        foreach($version['prompts'] as $row)$prompts[]=['shot_id'=>$shotIds[$row['shot_id']]]+$row;
        return ['shots'=>$shots,'assets'=>$assets,'links'=>$links,'prompts'=>$prompts];
    }

    public static function restore(string $file):array
    {
        if(!is_file($file)||filesize($file)>self::MAX_TOTAL+1048576)self::fail('备份文件超过 256MB 上限。');
        $zip=new ZipArchive();
        if($zip->open($file,ZipArchive::RDONLY)!==true)self::fail('无法读取项目备份 ZIP。');
        $written=[];
        try{
            if($zip->numFiles>self::MAX_ENTRIES)self::fail('备份文件数量超限。');
            $entries=[];$total=0;
            for($i=0;$i<$zip->numFiles;$i++){
                $stat=$zip->statIndex($i);
                $name=$stat['name']??'';
                if(($name!=='manifest.json'&&!preg_match('~^images/[a-f0-9]{32}\.(png|jpg|webp)$~D',$name))||
                    isset($entries[$name])||($stat['size']??-1)<0||
                    $stat['size']>($name==='manifest.json'?self::MAX_JSON:self::MAX_IMAGE)||
                    ($total+=$stat['size'])>self::MAX_TOTAL)
                    self::fail('备份包含不安全路径、重复文件或超限内容。');
                if($zip->getExternalAttributesIndex($i,$os,$attr)&&$os===ZipArchive::OPSYS_UNIX&&(($attr>>16)&0170000)===0120000)
                    self::fail('备份禁止软链接。');
                $entries[$name]=$stat['size'];
            }
            $raw=$zip->getFromName('manifest.json',self::MAX_JSON+1);
            if(!is_string($raw)||strlen($raw)>self::MAX_JSON)self::fail('备份缺少项目清单。');
            $data=json_decode($raw,true,512,JSON_THROW_ON_ERROR);
            if(!is_array($data)||($data['format']??null)!=='aidrama-project'||($data['version']??null)!==1||
                !is_array($data['project']??null)||!is_array($data['current']??null)||!is_array($data['images']??null))
                self::fail('不支持的项目备份格式。');
            $sourceId=self::id($data['source_project_id']??null);
            $project=self::only($data['project'],self::PROJECT);
            if(!is_string($project['name']??null)||trim($project['name'])===''||
                !is_string($project['style']??null)||mb_strlen($project['style'])>191||
                !in_array((int)($project['shot_limit']??0),[15,30],true))
                self::fail('备份中的项目设置无效。');
            $project['name']=mb_substr($project['name'],0,184).'（恢复）';
            if(!in_array($project['style_preset']??'custom',array_keys(CreativeLibrary::styles()),true))
                $project['style_preset']='custom';
            $current=self::cleanVersion($data['current'],$sourceId);
            $history=[];
            foreach(self::list($data['history']??[]) as $snap){
                if(!is_array($snap)||!is_array($snap['project_settings']??[]))self::fail('历史版本结构异常。');
                $history[]=self::cleanVersion($snap,$sourceId)+[
                    'reason'=>in_array($snap['reason']??null,['before_regeneration','before_restore'],true)?$snap['reason']:'before_regeneration',
                    'project_settings'=>self::only($snap['project_settings']??[],'detected_mode shot_limit style video_mode frame_ratio'),
                    'created_at'=>$snap['created_at']??null,
                ];
                if(count($history)>1000)self::fail('历史版本数量超限。');
            }
            $references=[];$allShots=[];$allAssets=[];
            foreach(array_merge([$current],$history) as $version){
                foreach($version['shots'] as $row)$allShots[$row['id']]=true;
                foreach($version['assets'] as $row){
                    $allAssets[$row['id']]=true;
                    if(!empty($row['file_path']))$references[self::imageName($sourceId,$row['file_path'])]=true;
                }
            }
            if(count($allShots)+count($allAssets)>10000)self::fail('项目记录总数超限。');
            $missing=[];
            foreach(self::list($data['missing_images']??[]) as $name){
                if(!is_string($name)||!isset($references[$name])||isset($data['images'][$name]))
                    self::fail('缺失图片清单不一致。');
                $missing[$name]=true;
            }
            foreach($references as $name=>$_)
                if(!isset($data['images'][$name])&&!isset($missing[$name]))self::fail('备份缺少引用图片。');
            foreach($data['images'] as $name=>$meta){
                if(!isset($references[$name],$entries[$name])||!is_array($meta)||
                    ($meta['bytes']??null)!==$entries[$name]||
                    !is_string($meta['sha256']??null)||!preg_match('/^[a-f0-9]{64}$/D',$meta['sha256']))
                    self::fail('图片清单与 ZIP 不一致。');
            }
            if(count($entries)!==count($data['images'])+1)self::fail('备份存在未声明文件。');

            return DB::transaction(static function()use($zip,$data,$project,$current,$history,$sourceId,$allShots,$allAssets,$missing,&$written){
                $id=DB::table('projects')->insertGetId($project+['account_id'=>AccountContext::id(),'status'=>$current['shots']?'ready':'draft','created_at'=>now(),'updated_at'=>now()]);
                $storage=Storage::disk('local');$images=[];
                foreach($data['images'] as $name=>$meta){
                    $bytes=$zip->getFromName($name,self::MAX_IMAGE+1);
                    if(!is_string($bytes)||strlen($bytes)!==$meta['bytes']||!hash_equals($meta['sha256'],hash('sha256',$bytes)))
                        self::fail('备份原图校验失败。');
                    $info=@getimagesizefromstring($bytes);
                    $ext=pathinfo($name,PATHINFO_EXTENSION);
                    $mime=['png'=>'image/png','jpg'=>'image/jpeg','webp'=>'image/webp'][$ext]??null;
                    if(!$info||($info['mime']??null)!==$mime||$info[0]>8192||$info[1]>8192)
                        self::fail('备份包含无效图片。');
                    $path='projects/'.$id.'/assets/'.bin2hex(random_bytes(16)).'.'.$ext;
                    $written[]=$path;
                    if(!$storage->put($path,$bytes))self::fail('无法恢复私有图片。');
                    $images[$name]=$path;
                }
                // Reserve fresh real database IDs for every version, including
                // historical-only records. Never reuse IDs from another installation.
                $shotIds=[];$assetIds=[];$sequence=1000000;
                // Reserve historical-only IDs before current rows to keep the
                // latter above them on MySQL 5.7 after an auto-increment restart.
                $currentShotIds=array_fill_keys(array_column($current['shots'],'id'),true);
                $currentAssetIds=array_fill_keys(array_column($current['assets'],'id'),true);
                $allShots=array_diff_key($allShots,$currentShotIds)+$currentShotIds;
                $allAssets=array_diff_key($allAssets,$currentAssetIds)+$currentAssetIds;
                foreach($allShots as $old=>$_)$shotIds[$old]=DB::table('shots')->insertGetId([
                    'project_id'=>$id,'sequence'=>$sequence++,'title'=>'备份恢复','visual'=>'','duration_seconds'=>1,
                    'created_at'=>now(),'updated_at'=>now(),
                ]);
                foreach($allAssets as $old=>$_)$assetIds[$old]=DB::table('assets')->insertGetId([
                    'project_id'=>$id,'type'=>'prop','name'=>'备份恢复','created_at'=>now(),'updated_at'=>now(),
                ]);
                DB::table('shots')->where('project_id',$id)->delete();
                DB::table('assets')->where('project_id',$id)->delete();
                $v=self::remap($current,$id,$shotIds,$assetIds,$images,$sourceId);
                foreach($v['shots'] as $row)DB::table('shots')->insert($row);
                foreach($v['assets'] as $row)DB::table('assets')->insert($row);
                foreach($v['links'] as $row)DB::table('shot_asset_links')->insert($row+['created_at'=>now(),'updated_at'=>now()]);
                foreach($v['prompts'] as $row)DB::table('shot_prompt_results')->insert($row+['created_at'=>now(),'updated_at'=>now()]);
                foreach($history as $snap){
                    $v=self::remap($snap,$id,$shotIds,$assetIds,$images,$sourceId);
                    $payload=['version'=>2,'shots'=>$v['shots'],'assets'=>$v['assets'],'shot_asset_links'=>$v['links'],
                        'shot_prompt_results'=>$v['prompts'],'project_settings'=>$snap['project_settings']];
                    DB::table('project_snapshots')->insert([
                        'project_id'=>$id,'reason'=>$snap['reason'],'source_job_id'=>null,
                        'shot_count'=>count($v['shots']),'asset_count'=>count($v['assets']),
                        'payload'=>json_encode($payload,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR),
                        'created_at'=>self::safeDate($snap['created_at']??null),'updated_at'=>now(),
                    ]);
                }
                return ['id'=>$id,'missing_images'=>count($missing)];
            });
        }catch(\Throwable $e){
            foreach($written as $path)Storage::disk('local')->delete($path);
            throw $e;
        }finally{$zip->close();}
    }
}
