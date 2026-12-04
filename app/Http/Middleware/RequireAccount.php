<?php
namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

final class RequireAccount
{
    public function handle(Request $request,Closure $next):Response
    {
        $request->attributes->set('aidrama.is_admin',false);
        $request->attributes->remove('aidrama.account');
        $request->attributes->remove('aidrama.effective_models');
        $id=$request->session()->get('aidrama.account_id');
        if($id!==null){
            $account=DB::table('accounts')->where('id',$id)->first();
            if(!$account||!$account->enabled||($account->must_change_password&&(!$account->password_reset_expires_at||\Illuminate\Support\Carbon::parse($account->password_reset_expires_at)->isPast()))||(int)$account->session_version!==(int)$request->session()->get('aidrama.session_version',0)){
                $request->session()->invalidate();
                $request->session()->regenerateToken();
                return $request->expectsJson()?response()->json(['message'=>'请重新登录'],401):redirect()->route('login');
            }
            unset($account->password_hash);
            $request->attributes->set('aidrama.account',$account);
            if($account->must_change_password&&!$request->routeIs('account.password','account.password.save','logout'))
                return $request->expectsJson()?response()->json(['message'=>'请先修改临时密码'],403):redirect()->route('account.password');
        }elseif($request->session()->get('aidrama.admin',false)===true){
            $request->attributes->set('aidrama.is_admin',true);
        }else{
            return $request->expectsJson()?response()->json(['message'=>'请先登录'],401):redirect()->route('login');
        }
        // Every project endpoint uses the same route parameter, including
        // private thumbnails, snapshots, exports and paid model requests.
        $project=$request->route('id');
        if($project!==null){
            $owner=$request->attributes->get('aidrama.account')?->id;
            abort_unless(DB::table('projects')->where('id',$project)->where('account_id',$owner)->exists(),404);
        }
        return $next($request);
    }
}
