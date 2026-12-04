<?php
namespace App\Services;

/** Only run under the updater locks, after a successful activation or no-op. */
final class ReleaseCleanup
{
    private const GRACE=86400;
    private const VERSION='~^v[0-9]+\.[0-9]+\.[0-9]+$~D';

    private static function directory(string $path):bool
    {
        return !is_link($path)&&is_dir($path)&&realpath($path)===$path;
    }

    private static function complete(string $root,string $tag):bool
    {
        if(!preg_match(self::VERSION,$tag))return false;
        $dir=$root.'/releases/'.$tag;
        if(!self::directory($dir))return false;
        foreach(['VERSION','vendor/autoload.php','bootstrap/app.php','public/index.php'] as $file)
            if(!is_file($dir.'/'.$file)||is_link($dir.'/'.$file)||realpath($dir.'/'.$file)!==$dir.'/'.$file)return false;
        return trim((string)@file_get_contents($dir.'/VERSION'))===$tag;
    }

    private static function removeTree(string $dir):bool
    {
        if(!self::directory($dir))return false;
        // Do not follow symlinks, including symlinked directories.
        $iter=new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir,\FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach($iter as $child){
            $path=$child->getPathname();
            if($child->isLink()||!$child->isDir())@unlink($path);
            else @rmdir($path);
        }
        return @rmdir($dir);
    }

    private static function old(string $path,int $now):bool
    {
        $mtime=@filemtime($path);
        return $mtime!==false&&$mtime<=$now-self::GRACE;
    }

    public static function run(string $root,string $active,?string $previous=null):array
    {
        $result=['releases'=>0,'cache'=>0,'temporary'=>0,'failed'=>0];
        $root=rtrim($root,'/');
        if($root===''||!self::directory($root)||!self::directory($root.'/releases')||
            !self::directory($root.'/shared')||!is_file($root.'/shared/install.lock')||
            is_link($root.'/shared/active-version')||
            trim((string)@file_get_contents($root.'/shared/active-version'))!==$active||
            !self::complete($root,$active))return $result;

        // Never delete a newer staged release, or the newest complete lower
        // version, even if the rollback marker is missing or invalid.
        $older=[];
        foreach(glob($root.'/releases/v*',GLOB_ONLYDIR)?:[] as $dir){
            $tag=basename($dir);
            if(self::complete($root,$tag)&&version_compare($tag,$active,'<'))$older[]=$tag;
        }
        usort($older,static fn($a,$b)=>version_compare($b,$a));
        $keep=array_filter([$active,$older[0]??null,$previous]);
        $marker=$root.'/previous-release';
        if(is_file($marker)&&!is_link($marker))$keep[]=trim((string)@file_get_contents($marker));

        $now=time();
        // Record when a release first becomes eligible for deletion, not
        // its original upload date. Rapid upgrades must not delete code
        // which an earlier PHP-FPM request could still be executing.
        $state=$root.'/shared/release-cleanup';
        if(!is_dir($state))@mkdir($state,0750);
        if(!self::directory($state))return $result;
        $cache=$root.'/shared/storage/framework/cache/bootstrap';
        foreach($keep as $tag)
            if(preg_match(self::VERSION,$tag)&&is_file($state.'/'.$tag)&&!is_link($state.'/'.$tag))
                @unlink($state.'/'.$tag);
        foreach($older as $tag){
            if(in_array($tag,$keep,true))continue;
            $stamp=$state.'/'.$tag;
            if(is_link($stamp))continue;
            if(!is_file($stamp)){
                @file_put_contents($stamp,"eligible\n",LOCK_EX);
                continue;
            }
            if(!self::old($stamp,$now))continue;
            if(self::removeTree($root.'/releases/'.$tag)){
                $result['releases']++;
                if(self::directory($cache)&&self::directory($cache.'/'.$tag)){
                    if(self::removeTree($cache.'/'.$tag))$result['cache']++;
                    else $result['failed']++;
                }
                @unlink($stamp);
            }else $result['failed']++;
        }

        // Only exact updater-generated temporary names, outside user storage.
        // No arbitrary files, user backups, .env, database, logs or media.
        foreach([$root.'/shared/tmp'=>'~^update-[a-f0-9]{16}$~D',
                 $root.'/tmp'=>'~^stage-[a-f0-9]{12}$~D'] as $parent=>$pattern){
            if(!self::directory($parent))continue;
            foreach(glob($parent.'/*',GLOB_ONLYDIR)?:[] as $dir){
                if(!preg_match($pattern,basename($dir))||!self::directory($dir)||!self::old($dir,$now))continue;
                if(self::removeTree($dir))$result['temporary']++;
                else $result['failed']++;
            }
        }
        $tmp=$root.'/tmp';
        if(self::directory($tmp))foreach(glob($tmp.'/v*')?:[] as $file){
            if(!preg_match('~^v[0-9]+\.[0-9]+\.[0-9]+\.(?:zip|sha256)$~D',basename($file))||
                is_link($file)||!is_file($file)||realpath($file)!==$file||!self::old($file,$now))continue;
            if(@unlink($file))$result['temporary']++;
            else $result['failed']++;
        }
        return $result;
    }
}
