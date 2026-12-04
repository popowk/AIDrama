<?php
declare(strict_types=1);
require dirname(__DIR__).'/app/Services/ReleaseCleanup.php';
use App\Services\ReleaseCleanup;

function checkCleanup(bool $ok,string $message):void{
    if(!$ok)throw new RuntimeException('Release cleanup: '.$message);
}
$root=sys_get_temp_dir().'/aidrama-cleanup-'.bin2hex(random_bytes(8));
$make=static function(string $relative,string $contents='fixture')use($root):void{
    $path=$root.'/'.$relative;
    if(!is_dir(dirname($path)))mkdir(dirname($path),0750,true);
    file_put_contents($path,$contents);
};
$release=static function(string $tag)use($make):void{
    foreach(['VERSION','vendor/autoload.php','bootstrap/app.php','public/index.php'] as $file)
        $make('releases/'.$tag.'/'.$file,$file==='VERSION'?$tag:"<?php\n");
};
try{
    foreach(['v0.1.1','v0.1.2','v0.1.3','v0.1.4','v0.1.5'] as $tag)$release($tag);
    $make('shared/install.lock');
    $make('shared/active-version','v0.1.4');
    $make('previous-release','v0.1.3');
    $make('shared/.env','private config');
    $make('shared/storage/app/private/projects/1/assets/original.png');
    $make('shared/storage/framework/cache/bootstrap/v0.1.1/config.php');
    $make('shared/storage/framework/cache/bootstrap/v0.1.3/config.php');
    $make('shared/storage/framework/cache/bootstrap/v0.1.4/config.php');
    $make('releases/v0.0.1/VERSION','v0.0.1');
    $make('shared/tmp/update-0123456789abcdef/unpacked/fixture');
    $make('shared/tmp/update-fedcba9876543210/unpacked/fixture');
    $make('shared/tmp/user-backup/fixture');
    $make('tmp/stage-0123456789ab/fixture');
    $make('tmp/v0.1.1.zip');
    $make('tmp/user-backup.zip');
    $past=time()-90000;
    foreach(['shared/tmp/update-0123456789abcdef','tmp/stage-0123456789ab','tmp/v0.1.1.zip'] as $file)touch($root.'/'.$file,$past);
    symlink($root.'/shared/storage/app/private',$root.'/releases/v0.1.1/private-link');
    symlink($root.'/shared/storage/app/private',$root.'/shared/tmp/update-aaaaaaaaaaaaaaaa');
    $bad=ReleaseCleanup::run($root,'v0.1.5');
    checkCleanup(array_sum($bad)===0,'wrong active marker blocks all deletions');
    $first=ReleaseCleanup::run($root,'v0.1.4','v0.1.3');
    checkCleanup($first['releases']===0&&$first['temporary']===3,'first scan grants grace to old versions and removes only expired updater temp files');
    checkCleanup(is_dir($root.'/releases/v0.1.1')&&is_dir($root.'/releases/v0.1.2'),'grace period preserves eligible old code');
    touch($root.'/shared/release-cleanup/v0.1.1',$past);
    touch($root.'/shared/release-cleanup/v0.1.2',$past);
    $second=ReleaseCleanup::run($root,'v0.1.4','v0.1.3');
    checkCleanup($second['releases']===2&&$second['cache']===1,'expired old releases and only associated bootstrap cache removed');
    foreach(['releases/v0.1.3','releases/v0.1.4','releases/v0.1.5','releases/v0.0.1',
        'shared/.env','shared/storage/app/private/projects/1/assets/original.png',
        'shared/storage/framework/cache/bootstrap/v0.1.3/config.php',
        'shared/storage/framework/cache/bootstrap/v0.1.4/config.php',
        'shared/tmp/update-fedcba9876543210','shared/tmp/user-backup','tmp/user-backup.zip'] as $file)
        checkCleanup(file_exists($root.'/'.$file),'preserve '.$file);
    checkCleanup(is_link($root.'/shared/tmp/update-aaaaaaaaaaaaaaaa'),'do not follow symlinked temp directory');
    checkCleanup(ReleaseCleanup::run($root,'v0.1.4')['releases']===0,'repeat cleanup is idempotent');
    echo "Release cleanup grace, active/rollback/newer protection, temp files and symlink safety passed\n";
}finally{
    if(is_dir($root)){
        $iter=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST);
        foreach($iter as $file){if($file->isLink()||!$file->isDir())unlink($file->getPathname());else rmdir($file->getPathname());}
        rmdir($root);
    }
}
