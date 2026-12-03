<?php
namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

/** Only immutable generated/uploaded asset filenames, never arbitrary storage paths. */
final class ProjectImageCleanup
{
    private const RETENTION_DAYS=30;
    private const MAX_FILES=200;

    public static function run(int $id,bool $apply=false):array
    {
        return DB::transaction(static function()use($id,$apply){
            $project=DB::table('projects')->where('id',$id)->lockForUpdate()->first()??abort(404);
            if($project->status==='generating'||
                DB::table('generation_jobs')->where('project_id',$id)->whereIn('status',['queued','running'])->exists()||
                DB::table('assets')->where('project_id',$id)->where('image_status','generating')->exists())
                throw new RuntimeException('项目仍有生成任务，完成后再清理图片。');
            $prefix='projects/'.$id.'/assets/';
            $valid=static fn(string $path):bool=>str_starts_with($path,$prefix)&&
                preg_match('~^projects/[0-9]+/assets/[a-f0-9]{32}\.(png|jpg|webp)$~D',$path)===1;
            $protected=[];
            // Include folded assets, as well as all snapshots (not just the
            // recent ones displayed by the editor). Fail closed on bad JSON.
            foreach(DB::table('assets')->where('project_id',$id)->whereNotNull('file_path')->pluck('file_path') as $path)
                $protected[$path]=true;
            foreach(DB::table('project_snapshots')->where('project_id',$id)->orderBy('id')->lazyById(25) as $snapshot){
                $data=json_decode((string)$snapshot->payload,true);
                if(!is_array($data)||!in_array($data['version']??null,[1,2],true)||
                    !is_array($data['assets']??null)||count($data['assets'])!==(int)$snapshot->asset_count)
                    throw new RuntimeException('历史版本数据异常，无法确认图片引用关系，已停止清理。');
                foreach($data['assets'] as $asset){
                    if(!is_array($asset)||(int)($asset['project_id']??0)!==$id)
                        throw new RuntimeException('历史版本资产归属异常，已停止清理。');
                    $path=$asset['file_path']??null;
                    if(is_string($path)&&$path!=='')$protected[$path]=true;
                    elseif($path!==null&&$path!=='')
                        throw new RuntimeException('历史版本图片路径异常，已停止清理。');
                }
            }

            $storage=Storage::disk('local');
            $base=realpath($storage->path(''));
            $root=realpath($storage->path($prefix));
            $result=['files'=>0,'bytes'=>0,'deleted'=>0,'deleted_bytes'=>0,'failed'=>0,
                'retention_days'=>self::RETENTION_DAYS,'limit'=>self::MAX_FILES,'limited'=>false];
            if(!$root)return $result;
            // A symlinked project directory must never widen deletion scope.
            if(!$base||$root!==$base.DIRECTORY_SEPARATOR.'projects'.DIRECTORY_SEPARATOR.$id.DIRECTORY_SEPARATOR.'assets')
                throw new RuntimeException('项目素材目录位置异常，已停止清理。');
            $cutoff=time()-self::RETENTION_DAYS*86400;
            $candidates=[];
            foreach(new \DirectoryIterator($root) as $file){
                if($file->isDot()||$file->isLink()||!$file->isFile())continue;
                $relative=$prefix.$file->getFilename();
                if(!$valid($relative)||isset($protected[$relative])||$file->getMTime()>=$cutoff)continue;
                if(count($candidates)>=self::MAX_FILES){$result['limited']=true;break;}
                $size=$file->getSize();
                $candidates[$relative]=$size;
                $result['files']++;
                $result['bytes']+=$size;
            }
            if(!$apply)return $result;
            foreach($candidates as $relative=>$size){
                $path=$storage->path($relative);
                clearstatcache(true,$path);
                // Recheck before unlinking. Newly written images use unique
                // random paths and are protected by the retention window.
                if(is_link($path)||!is_file($path)||filemtime($path)>=$cutoff||
                    DB::table('assets')->where('file_path',$relative)->exists()){
                    $result['failed']++;continue;
                }
                if(!@unlink($path)){$result['failed']++;continue;}
                $result['deleted']++;
                $result['deleted_bytes']+=$size;
                $thumb=$storage->path('thumbnails/'.hash('sha256',$relative).'-320.webp');
                if(is_file($thumb)&&!is_link($thumb)&&
                    realpath(dirname($thumb))===$base.DIRECTORY_SEPARATOR.'thumbnails')
                    @unlink($thumb);
            }
            return $result;
        });
    }
}
