<?php
namespace App\Services;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use ZipArchive;

class ReleaseManager
{
    private const REPO='popowk/AIDrama';
    private const ZIP='AIDrama.zip';
    private const CHECKSUM='AIDrama.zip.sha256';
    private string $attemptId='';
    private const ACTIVE_STATES=['checking','downloading','verifying','extracting','migrating','activating'];

    private function root(): string
    {
        $app=realpath(base_path()) ?: base_path();
        if (!preg_match('~^(.+)/releases/v\d+\.\d+\.\d+$~D',$app,$m))
            throw new RuntimeException('网页更新仅支持已安装的 GitHub 正式版 AIDrama');
        $root=$m[1];
        if(!is_file($root.'/shared/install.lock')||!is_dir($root.'/public'))
            throw new RuntimeException('安装目录或安装状态异常');
        return $root;
    }

    private function validVersion(string $root,string $tag): bool
    {
        if(!preg_match('~^v\d+\.\d+\.\d+$~D',$tag))return false;
        $parent=realpath($root.'/releases');
        $path=$root.'/releases/'.$tag;
        if(!$parent||is_link($path))return false;
        $dir=realpath($path);
        if(!$dir||dirname($dir)!==$parent||basename($dir)!==$tag)return false;
        foreach(['VERSION','vendor/autoload.php','bootstrap/app.php','public/index.php'] as $required)
            if(!is_file($dir.'/'.$required))return false;
        return trim((string)@file_get_contents($dir.'/VERSION'))===$tag;
    }

    public function current(): string
    {
        $root=$this->root();
        $file=$root.'/shared/active-version';
        $tag=is_file($file)?trim((string)@file_get_contents($file)):'';
        if($this->validVersion($root,$tag))return $tag;
        // The public dispatcher may have recovered after the old release was
        // deleted but cannot write its repaired marker. Identify what PHP is
        // actually serving instead of returning a stale version.
        $active=basename(base_path());
        if($this->validVersion($root,$active))return $active;
        throw new RuntimeException('没有可用的完整程序版本，请重新解压正式安装包');
    }

    private function cleanup(string $root,string $active,?string $previous=null):string
    {
        try{
            $result=ReleaseCleanup::run($root,$active,$previous);
            return '；清理旧版本 '.$result['releases'].' 个、临时文件 '.$result['temporary'].' 项'
                .($result['failed']?'（部分目录不可写）':'');
        }catch(\Throwable $e){
            Log::warning('Old release cleanup skipped',['error'=>get_class($e)]);
            return '；旧文件清理暂未完成';
        }
    }

    private static function transientFailure(int $status,int $errno):bool
    {
        return in_array($status,[408,500,502,503,504],true)||
            in_array($errno,[6,7,18,28,52,55,56],true);
    }

    private function release(): array
    {
        for($attempt=1;$attempt<=2;$attempt++){
        $curl=curl_init('https://api.github.com/repos/'.self::REPO.'/releases/latest');
        curl_setopt_array($curl,[
            CURLOPT_RETURNTRANSFER=>true,CURLOPT_FOLLOWLOCATION=>false,
            CURLOPT_CONNECTTIMEOUT=>10,CURLOPT_TIMEOUT=>18,
            CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2,
            CURLOPT_HTTPHEADER=>['Accept: application/vnd.github+json'],
            CURLOPT_USERAGENT=>'AIDrama-Web-Updater/1',
        ]);
        $body=curl_exec($curl);
        $status=(int)curl_getinfo($curl,CURLINFO_HTTP_CODE);
        $errno=curl_errno($curl);
        curl_close($curl);
        if(is_string($body)&&$status===200)break;
        if($attempt===2||!self::transientFailure($status,$errno))
            throw new RuntimeException('无法读取 GitHub 最新 Release，HTTP '.$status.'，网络错误编号 '.$errno);
        usleep(500000);
        }
        $release=json_decode($body,true);
        if(!is_array($release)||!preg_match('~^v\d+\.\d+\.\d+$~D',(string)($release['tag_name']??'')))
            throw new RuntimeException('GitHub 返回的版本信息无效');
        return $release;
    }

    private function pendingMigrations(): int
    {
        // The migration list is resolved from the active code, not a static table list.
        $migrator=app('migrator');
        $files=$migrator->getMigrationFiles([database_path('migrations')]);
        $ran=\Illuminate\Support\Facades\DB::table('migrations')->pluck('migration')->all();
        return count(array_diff(array_keys($files),$ran));
    }

    public function check(): array
    {
        $current=$this->current();
        $latest=$this->release();
        $tag=(string)$latest['tag_name'];
        $newer=version_compare(substr($tag,1),substr($current,1),'>');
        $pending=$this->pendingMigrations();
        return [
            'current'=>$current,
            'latest'=>$tag,
            'available'=>$newer||$pending>0,
            'migration_only'=>!$newer&&$pending>0,
            'pending_migrations'=>$pending,
            'release_url'=>'https://github.com/'.self::REPO.'/releases/tag/'.$tag,
        ];
    }

    private function setState(string $root,string $status,string $message,string $version=''): void
    {
        $file=$root.'/shared/update-state.json';
        $tmp=$file.'.new-'.bin2hex(random_bytes(4));
        $body=json_encode([
            'status'=>$status,'message'=>$message,'version'=>$version,'attempt_id'=>$this->attemptId,
            'updated_at'=>date(DATE_ATOM),
        ],JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);
        if(file_put_contents($tmp,$body,LOCK_EX)===false)throw new RuntimeException('无法保存更新状态');
        @chmod($tmp,0600);
        if(!rename($tmp,$file))throw new RuntimeException('无法更新进度状态');
    }

    public function status(): array
    {
        $root=$this->root();
        $lock=@fopen($root.'/shared/update-process.lock','c');
        if(!$lock)throw new RuntimeException('无法读取更新进程锁');
        $free=flock($lock,LOCK_SH|LOCK_NB);
        try{
            $file=$root.'/shared/update-state.json';
            $data=is_file($file)?json_decode((string)@file_get_contents($file),true):null;
            $data=is_array($data)?$data:['status'=>'idle','message'=>'尚未执行更新'];
            // The lock, not the old progress file, proves a worker is active.
            // A worker may be acquiring the lock before writing its first state.
            $data['running']=!$free;
            if(!$free&&!in_array($data['status']??'',self::ACTIVE_STATES,true)){
                $data['status']='checking';
                $data['message']='正在确认更新任务状态';
                $data['attempt_id']='';
            }elseif($free&&in_array($data['status']??'',self::ACTIVE_STATES,true)){
                $data['status']='failed';
                $data['message']='上次更新进程已中断。请检查当前版本和数据库迁移状态后重试。';
            }
            $data['current']=$this->current();
            $data['running_version']=basename(base_path());
            return $data;
        }finally{
            if($free)flock($lock,LOCK_UN);
            fclose($lock);
        }
    }

    private function download(string $url,string $target): void
    {
        $prefix='https://github.com/'.self::REPO.'/releases/download/';
        if(!str_starts_with($url,$prefix))throw new RuntimeException('拒绝非官方的下载地址');
        $deadline=microtime(true)+(basename($target)===self::CHECKSUM?30:240);
        for($attempt=1;$attempt<=3;$attempt++){
        $remaining=(int)floor($deadline-microtime(true));
        if($remaining<1)break;
        $fp=@fopen($target,'wb');
        if(!$fp)throw new RuntimeException('无法写入更新下载缓存');
        $curl=curl_init($url);
        curl_setopt_array($curl,[
            CURLOPT_FILE=>$fp,CURLOPT_FOLLOWLOCATION=>true,CURLOPT_MAXREDIRS=>5,
            CURLOPT_CONNECTTIMEOUT=>min(12,$remaining),CURLOPT_TIMEOUT=>min(150,$remaining),
            CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2,
            CURLOPT_USERAGENT=>'AIDrama-Web-Updater/1',
        ]);
        if(defined('CURLOPT_REDIR_PROTOCOLS_STR'))
            curl_setopt($curl,CURLOPT_REDIR_PROTOCOLS_STR,'https');
        else
            curl_setopt($curl,CURLOPT_REDIR_PROTOCOLS,CURLPROTO_HTTPS);
        $ok=curl_exec($curl);
        $status=(int)curl_getinfo($curl,CURLINFO_HTTP_CODE);
        $errno=curl_errno($curl);
        curl_close($curl);fclose($fp);
        if($ok&&$status===200)return;
        @unlink($target);
        if(!self::transientFailure($status,$errno)||$attempt===3)
            throw new RuntimeException('下载 GitHub 安装包失败，HTTP '.$status.'，网络错误编号 '.$errno);
        usleep(500000);
        }
        throw new RuntimeException('GitHub 安装包下载超出重试时限，未切换程序版本');
    }

    private function inspectZip(string $file): ZipArchive
    {
        $z=new ZipArchive;
        if($z->open($file)!==true)throw new RuntimeException('安装包 ZIP 无法打开');
        if($z->numFiles>30000)throw new RuntimeException('安装包文件数量异常');
        $size=0;
        for($i=0;$i<$z->numFiles;$i++) {
            $meta=$z->statIndex($i);
            $p=(string)($meta['name']??'');
            if($p===''||str_starts_with($p,'/')||str_contains($p,'\\')||
                str_contains($p,"\0")||preg_match('~(^|/)\.\.?(/|$)~',$p)||
                str_starts_with($p,'shared/')||str_starts_with($p,'public/storage/')||
                str_starts_with($p,'public/.')||
                preg_match('~^public/.*\.(?:env|sql|sqlite|log|bak|zip|ini)$~i',$p))
                throw new RuntimeException('安装包含有不安全的公开文件或路径');
            $size+=(int)($meta['size']??0);
            if($size>2147483648)throw new RuntimeException('安装包解压体积超限');
            if($z->getExternalAttributesIndex($i,$os,$attrs) &&
               $os===ZipArchive::OPSYS_UNIX && (($attrs>>16)&0170000)===0120000)
                throw new RuntimeException('安装包不能包含软链接');
        }
        return $z;
    }

    public function apply(?string $attemptId=null): array
    {
        $root=$this->root();
        $lock=@fopen($root.'/shared/update-process.lock','c');
        if(!$lock)throw new RuntimeException('无法打开更新进程锁');
        $claimed=false;
        for($try=0;$try<3;$try++){
            if(flock($lock,LOCK_EX|LOCK_NB)){$claimed=true;break;}
            usleep(50000);
        }
        if(!$claimed){
            fclose($lock);
            return $this->status();
        }
        // Also honor the original CLI lock during rolling upgrades.
        $legacyLock=@fopen($root.'/update.lock','c');
        if(!$legacyLock||!flock($legacyLock,LOCK_EX|LOCK_NB)){
            if($legacyLock)fclose($legacyLock);
            flock($lock,LOCK_UN);fclose($lock);
            return $this->status();
        }
        $this->attemptId=$attemptId??bin2hex(random_bytes(16));
        ignore_user_abort(true);
        if(function_exists('set_time_limit'))@set_time_limit(360);
        $tag='';
        try {
            $this->setState($root,'checking','检查最新正式版本');
            $current=$this->current();
            $release=$this->release();
            $tag=(string)$release['tag_name'];
            $newer=version_compare(substr($tag,1),substr($current,1),'>');
            if(!$newer && $this->pendingMigrations()===0)
                return $this->finish($root,'done','已经是最新正式版本，数据库结构也已更新'.$this->cleanup($root,$current),$current);
            if(!$newer)$tag=$current;
            $assets=[];
            foreach(($release['assets']??[]) as $asset)
                $assets[$asset['name']??'']=$asset['browser_download_url']??'';
            if($newer && (empty($assets[self::ZIP])||empty($assets[self::CHECKSUM])))
                throw new RuntimeException('最新 Release 缺少 ZIP 或 SHA256 校验文件');
            $dir=$root.'/releases/'.$tag;
            if($newer && !is_dir($dir)) {
                $temp=$root.'/shared/tmp/update-'.bin2hex(random_bytes(8));
                if(!is_dir($temp)&&!mkdir($temp,0750,true)&&!is_dir($temp))
                    throw new RuntimeException('无法创建私有下载目录');
                $archive=$temp.'/AIDrama.zip';
                $checksum=$temp.'/AIDrama.zip.sha256';
                $this->setState($root,'downloading','正在下载完整更新包',$tag);
                $this->download($assets[self::ZIP],$archive);
                $this->download($assets[self::CHECKSUM],$checksum);
                $this->setState($root,'verifying','正在验证安装包的 SHA256',$tag);
                $line=trim((string)file_get_contents($checksum));
                if(!preg_match('/^([a-fA-F0-9]{64})\s+\*?AIDrama\.zip$/D',$line,$m) ||
                    !hash_equals(strtolower($m[1]),hash_file('sha256',$archive)))
                    throw new RuntimeException('安装包校验失败，未切换程序版本');
                $z=$this->inspectZip($archive);
                $unpack=$temp.'/unpacked';
                if(!mkdir($unpack,0750,true)||!$z->extractTo($unpack))
                    throw new RuntimeException('安装包解压失败');
                $z->close();
                $stage=$unpack.'/releases/'.$tag;
                foreach(['VERSION','artisan','bootstrap/app.php','vendor/autoload.php','database/migrations'] as $required)
                    if(!file_exists($stage.'/'.$required))throw new RuntimeException('完整安装包缺少 '.$required);
                if(trim((string)file_get_contents($stage.'/VERSION'))!==$tag)
                    throw new RuntimeException('安装包内部版本号不匹配');
                $this->setState($root,'extracting','正在预备新版本程序',$tag);
                if(!rename($stage,$dir))throw new RuntimeException('无法保存新版本代码');
                @unlink($archive);@unlink($checksum);
            }
            if(!is_file($dir.'/vendor/autoload.php')||
                !is_file($dir.'/bootstrap/app.php')||
                !is_file($dir.'/public/app.css')||
                trim((string)@file_get_contents($dir.'/VERSION'))!==$tag)
                throw new RuntimeException('待更新版本文件不完整，拒绝切换');

            // Explicit administrator click authorizes pending migrations.
            // Existing MySQL data is never deleted by this updater.
            $this->setState($root,'migrating','正在应用新版本数据库迁移。升级前建议已备份数据库',$tag);
            $result=Artisan::call('migrate',[
                '--path'=>$dir.'/database/migrations',
                '--realpath'=>true,'--force'=>true,'--no-interaction'=>true,
            ]);
            if($result!==0)throw new RuntimeException('数据库迁移失败，未切换当前程序版本');

            if(!$newer)
                return $this->finish($root,'done','当前版本缺失的数据表已补齐，项目数据已保留'.$this->cleanup($root,$current),$current);
            // The new release must be able to build Laravel manifests even when
            // releases/ is read-only to the PHP-FPM user. Preflight private
            // per-release cache before switching the active marker.
            $bootstrapCache=$root.'/shared/storage/framework/cache/bootstrap/'.$tag;
            if(!is_dir($bootstrapCache) &&
                !@mkdir($bootstrapCache,0750,true) &&
                !is_dir($bootstrapCache))
                throw new RuntimeException('无法创建新版 Laravel 私有缓存目录，已保留旧版');
            if(!is_writable($bootstrapCache))
                throw new RuntimeException('新版 Laravel 私有缓存不可写，已保留旧版');
            $this->setState($root,'activating','正在同步网站入口并切换正式版本',$tag);
            // Refresh the stable document-root entry on every approved update.
            // Stage outside public/ and atomically rename, so users never receive
            // half-written PHP code and previous releases stay addressable.
            $entry=$dir.'/deploy/dispatcher.php';
            if(!is_file($entry))
                throw new RuntimeException('新版本缺少网站入口文件，拒绝切换');
            $entryNext=$root.'/shared/.public-index-'.bin2hex(random_bytes(6));
            if(!copy($entry,$entryNext))
                throw new RuntimeException('无法预备网站入口文件，请检查 shared 目录权限');
            @chmod($entryNext,0644);
            if(!rename($entryNext,$root.'/public/index.php')) {
                @unlink($entryNext);
                throw new RuntimeException('无法更新网站入口，请检查 public/index.php 写入权限');
            }
            if(function_exists('opcache_invalidate'))
                @opcache_invalidate($root.'/public/index.php',true);
            $marker=$root.'/shared/active-version';
            $next=$root.'/shared/active-version.new-'.bin2hex(random_bytes(4));
            if(file_put_contents($next,$tag."\n",LOCK_EX)===false)
                throw new RuntimeException('无法写入版本标记');
            @chmod($next,0600);
            if(!rename($next,$marker))throw new RuntimeException('版本标记切换失败');
            @file_put_contents($root.'/previous-release',$current,LOCK_EX);
            $css=$root.'/public/app-css-'.bin2hex(random_bytes(4));
            if(copy($dir.'/public/app.css',$css))
                if(!rename($css,$root.'/public/app.css'))@unlink($css);
            // Synchronize the stable CLI updater as well as the web dispatcher.
            $updater=$dir.'/deploy/update.php';
            if(is_file($updater)&&is_dir($root.'/deploy')){
                $staged=$root.'/deploy/update.staged-'.bin2hex(random_bytes(4)).'.php';
                if(@copy($updater,$staged)){
                    @chmod($staged,0640);
                    if(!@rename($staged,$root.'/deploy/update.php'))@unlink($staged);
                }
            }
            return $this->finish($root,'done','已更新到 '.$tag.'，保留上一版本'.$this->cleanup($root,$tag,$current),$tag);
        } catch(\Throwable $e) {
            $incident=bin2hex(random_bytes(5));
            DiagnosticLog::record('system_update',$incident,$e,['stage'=>'apply']);
            try {
                Log::error('AIDrama system update failed',[
                    'incident'=>$incident,
                    'target_version'=>$tag,
                    'error_type'=>get_class($e),
                    'exception'=>$e,
                ]);
            } catch(\Throwable $logError) {
                error_log('[AIDrama] update failure '.$incident.' '.get_class($e).
                    ' in '.$e->getFile().':'.$e->getLine());
            }
            // Never expose database internals or third-party response bodies
            // in the update UI. The private Laravel log has full diagnostics.
            $message=$e instanceof RuntimeException
                ?$e->getMessage()
                :'更新中出现服务器错误，编号 '.$incident.'，请检查 Laravel 日志';
            $this->setState($root,'failed',$message,$tag);
            throw new RuntimeException($message,0,$e);
        } finally {
            flock($legacyLock,LOCK_UN);fclose($legacyLock);
            flock($lock,LOCK_UN);
            fclose($lock);
        }
    }

    private function finish(string $root,string $state,string $message,string $tag): array
    {
        $this->setState($root,$state,$message,$tag);
        return ['status'=>$state,'message'=>$message,'version'=>$tag,'attempt_id'=>$this->attemptId];
    }
}
