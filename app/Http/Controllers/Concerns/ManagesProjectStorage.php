<?php
namespace App\Http\Controllers\Concerns;

use App\Services\ProjectSnapshots;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/** Project exports, backup/restore, snapshot recovery and image cleanup. */
trait ManagesProjectStorage
{
    public function restoreSnapshot(Request $request,int $id,int $snapshot)
    {
        try {
            $result=ProjectSnapshots::restore($id,$snapshot);
            $message='历史版本恢复成功：'.$result['shots'].' 个镜头、'.$result['assets'].' 个资产。';
            if($result['missing_images']>0)
                $message.='有 '.$result['missing_images'].' 张历史图片文件不在存储中，请重新上传。';
            if($request->expectsJson())
                return response()->json(['ok'=>true,'message'=>$message]+$result);
            return redirect()->to(route('project.show',$id).'#generation-history')
                ->with('ok',$message);
        }catch(RuntimeException $e){
            if($request->expectsJson())return response()->json([
                'ok'=>false,'message'=>$e->getMessage()
            ],409);
            return redirect()->to(route('project.show',$id).'#generation-history')
                ->withErrors(['snapshot'=>$e->getMessage()]);
        }
    }

    public function cleanupImages(Request $request,int $id)
    {
        $v=$request->validate(['apply'=>'required|boolean']);
        try{return response()->json(\App\Services\ProjectImageCleanup::run($id,(bool)$v['apply']))->header('Cache-Control','private, no-store');}
        catch(RuntimeException $e){return response()->json(['message'=>$e->getMessage()],409);}
    }

    public function backup(int $id) {
        try{
            $path=\App\Services\ProjectBackup::export($id);
        }catch(\Throwable $e){
            if($e instanceof \Symfony\Component\HttpKernel\Exception\HttpException)throw $e;
            report($e);
            return back()->withErrors(['backup'=>$e instanceof RuntimeException&&!($e instanceof \Illuminate\Database\QueryException)?$e->getMessage():'项目备份失败，请检查服务器存储和日志。']);
        }
        return response()->download($path,'aidrama-project-'.$id.'.zip',[
            'Content-Type'=>'application/zip','Cache-Control'=>'private, no-store',
            'X-Content-Type-Options'=>'nosniff',
        ])->deleteFileAfterSend(true);
    }
    public function restoreBackup(Request $request) {
        $v=$request->validate(['backup'=>'required|file|max:263168']);
        try{
            $result=\App\Services\ProjectBackup::restore($v['backup']->getPathname());
        }catch(\Throwable $e){
            report($e);
            return back()->withErrors(['backup'=>$e instanceof RuntimeException&&!($e instanceof \Illuminate\Database\QueryException)?$e->getMessage():'备份恢复失败，请检查备份格式和服务器日志。']);
        }
        return redirect()->route('project.show',$result['id'])->with('ok',
            '已恢复为新项目，原项目未改动。'.($result['missing_images']?'备份中有 '.$result['missing_images'].' 张缺失原图，请检查素材。':''));
    }
    public function export(int $id) {
        $project=$this->project($id);
        $shots=DB::table('shots')->where('project_id',$id)->orderBy('sequence')->get();
        $assets=DB::table('assets')->where('project_id',$id)->get();
        $json=json_encode(['project'=>$project,'shots'=>$shots,'assets'=>$assets],
            JSON_UNESCAPED_UNICODE|JSON_PRETTY_PRINT|JSON_INVALID_UTF8_SUBSTITUTE);
        return response($json,200,['Content-Type'=>'application/json; charset=utf-8',
            'Content-Disposition'=>'attachment; filename="aidrama-project-'.$id.'.json"']);
    }
}
