<?php
namespace App\Http\Controllers;

use App\Services\DiagnosticLog;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;

final class DiagnosticController
{
    public function index(Request $request)
    {
        $query=$request->query('q','');
        $query=is_string($query)?mb_substr(trim($query),0,100):'';
        $category=$request->query('category','');
        $category=is_string($category)&&in_array($category,['model_discovery','generation','image','system_update','application'],true)?$category:'';
        $unavailable=false;
        try{$rows=DiagnosticLog::recent($query,$category);}
        catch(\Throwable $e){$rows=[];$unavailable=true;}
        if(!$rows&&preg_match('/^[a-f0-9]{10,24}$/D',$query)){
            try{
                $old=DiagnosticLog::legacy($query);
                if($old&&($category===''||$category===$old['category']))$rows=[$old];
            }catch(\Throwable $ignored){}
        }
        $page=max(1,LengthAwarePaginator::resolveCurrentPage());
        $logs=new LengthAwarePaginator(array_slice($rows,($page-1)*50,50),count($rows),50,$page,[
            'path'=>route('admin.logs'),'query'=>array_filter(['q'=>$query,'category'=>$category]),
        ]);
        return response()->view('admin-logs',compact('logs','query','category','unavailable'))
            ->header('Cache-Control','private, no-store');
    }

    public function clear(Request $request)
    {
        $v=$request->validate(['scope'=>'required|in:expired,all']);
        try{DiagnosticLog::clear($v['scope']==='all');}
        catch(\Throwable $e){return redirect()->route('admin.logs')->withErrors(['logs'=>'日志清理失败，请检查私有日志目录权限。']);}
        return redirect()->route('admin.logs')->with('ok',$v['scope']==='all'?'诊断日志已清空':'已清理超过 7 天的诊断日志');
    }
}
