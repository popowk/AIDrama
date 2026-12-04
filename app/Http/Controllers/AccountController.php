<?php
namespace App\Http\Controllers;

use App\Services\AccountContext;
use App\Services\ScopedSettings;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

final class AccountController
{
    private static function open():bool
    {
        return DB::table('settings')->where('key','accounts.registration_open')->value('value')==='1';
    }

    public function loginPage()
    {
        return view('login',['configured'=>is_file(storage_path('app/private/admin.hash')),'registrationOpen'=>self::open()]);
    }

    public function login(Request $request)
    {
        $v=$request->validate(['username'=>'nullable|string|max:64','password'=>'required|string|max:1024']);
        $name=strtolower(trim((string)($v['username']??'')));
        $password=$v['password'];$account=null;$valid=false;
        if($name===''||$name==='admin'){
            $hash=@file_get_contents(storage_path('app/private/admin.hash'));
            $stored=is_string($hash)?trim($hash):'';
            $valid=str_starts_with($stored,'sha256$')
                ?password_verify(hash('sha256',$password),substr($stored,7))
                :($stored!==''&&password_verify($password,$stored));
        }else{
            $account=DB::table('accounts')->where('username',$name)->first();
            // Perform password verification even on a nonexistent account.
            $hash=$account?->password_hash??'$2y$12$eImiTXuWVxfM37uY4JANjQeD2E5vyXRx8eAsBA5rXfXnSWWGdM0Ae';
            $valid=password_verify(hash('sha256',$password),$hash)&&$account&&$account->enabled;
        }
        if($account&&$account->must_change_password&&
            (!$account->password_reset_expires_at||\Illuminate\Support\Carbon::parse($account->password_reset_expires_at)->isPast()))$valid=false;
        if(!$valid)return back()->withErrors(['password'=>'账号或密码错误，或账号已停用'])->withInput(['username'=>$name]);
        $request->session()->invalidate();
        $request->session()->regenerateToken();
        if($account){
            $request->session()->put('aidrama.account_id',(int)$account->id);
            $request->session()->put('aidrama.session_version',(int)$account->session_version);
        }else $request->session()->put('aidrama.admin',true);
        return redirect()->route($account&&$account->must_change_password?'account.password':'home');
    }

    public function registerPage(Request $request)
    {
        $token=$request->query('invite','');
        if(!is_string($token))abort(404);
        $group=null;
        if($token!==''){
            if(!preg_match('/^[a-f0-9]{64}$/D',$token))abort(404);
            $invite=DB::table('account_invites')->where('token_hash',hash('sha256',$token))
                ->whereNull('used_at')->whereNull('revoked_at')->where('expires_at','>',now())->first()??abort(404);
            $group=DB::table('account_groups')->where('id',$invite->group_id)->first()??abort(404);
        }elseif(!self::open())abort(403,'公开注册已关闭');
        return view('register',compact('token','group'));
    }

    public function register(Request $request)
    {
        $name=$request->input('username');
        if(is_string($name))$request->merge(['username'=>strtolower(trim($name))]);
        if(!$request->filled('invite')&&!self::open())abort(403,'公开注册已关闭');
        $v=$request->validate([
            'username'=>['required','string','regex:/^[a-z0-9][a-z0-9_.-]{2,63}$/D','not_in:admin','unique:accounts,username'],
            'password'=>'required|string|min:10|max:128|confirmed',
            'invite'=>'nullable|string|regex:/^[a-f0-9]{64}$/D',
        ]);
        $id=DB::transaction(static function()use($v){
            $token=(string)($v['invite']??'');$invite=null;$group=null;
            if($token!==''){
                $invite=DB::table('account_invites')->where('token_hash',hash('sha256',$token))
                    ->whereNull('used_at')->whereNull('revoked_at')->where('expires_at','>',now())->lockForUpdate()->first();
                if(!$invite)throw ValidationException::withMessages(['invite'=>'邀请链接已失效']);
                $group=DB::table('account_groups')->where('id',$invite->group_id)->lockForUpdate()->first();
                if(!$group)throw ValidationException::withMessages(['invite'=>'邀请分组已失效']);
            }elseif(!self::open())abort(403,'公开注册已关闭');
            $id=DB::table('accounts')->insertGetId([
                'username'=>$v['username'],'password_hash'=>password_hash(hash('sha256',$v['password']),PASSWORD_DEFAULT),
                'group_id'=>$group?->id,
                'text_source'=>ScopedSettings::groupReady($group?->id,'text')?'group':'personal',
                'image_source'=>ScopedSettings::groupReady($group?->id,'image')?'group':'personal',
                'enabled'=>true,'session_version'=>1,'created_at'=>now(),'updated_at'=>now(),
            ]);
            if($invite)DB::table('account_invites')->where('id',$invite->id)->update([
                'used_at'=>now(),'used_by'=>$id,'updated_at'=>now(),
            ]);
            return $id;
        });
        $request->session()->invalidate();$request->session()->regenerateToken();
        $request->session()->put('aidrama.account_id',$id);
        $request->session()->put('aidrama.session_version',1);
        return redirect()->route('home');
    }

    public function passwordPage()
    {
        $account=AccountContext::account()??abort(403);
        return view('account-password',compact('account'));
    }

    public function changePassword(Request $request)
    {
        $identity=AccountContext::account()??abort(403);
        $v=$request->validate([
            'current_password'=>'required|string|max:1024',
            'password'=>'required|string|min:10|max:128|confirmed|different:current_password',
        ]);
        $version=DB::transaction(static function()use($identity,$v){
            $account=DB::table('accounts')->where('id',$identity->id)->lockForUpdate()->first()??abort(403);
            if(!$account->enabled||(int)$account->session_version!==(int)$identity->session_version)
                abort(403);
            if($account->must_change_password&&(!$account->password_reset_expires_at||
                \Illuminate\Support\Carbon::parse($account->password_reset_expires_at)->isPast()))
                abort(403,'临时密码已过期');
            if(!password_verify(hash('sha256',$v['current_password']),$account->password_hash))
                throw ValidationException::withMessages(['current_password'=>'当前密码错误']);
            $version=(int)$account->session_version+1;
            DB::table('accounts')->where('id',$account->id)->update([
                'password_hash'=>password_hash(hash('sha256',$v['password']),PASSWORD_DEFAULT),
                'must_change_password'=>false,'password_reset_expires_at'=>null,
                'session_version'=>$version,'updated_at'=>now(),
            ]);
            return $version;
        });
        $request->session()->invalidate();$request->session()->regenerateToken();
        $request->session()->put('aidrama.account_id',(int)$identity->id);
        $request->session()->put('aidrama.session_version',$version);
        return redirect()->route('home')->with('ok','密码已更新');
    }

    public function source(Request $request)
    {
        $account=AccountContext::account()??abort(403);
        $v=$request->validate(['kind'=>['required',Rule::in(['text','image'])],'source'=>['required',Rule::in(['personal','group'])]]);
        if($v['source']==='group'&&!ScopedSettings::groupReady($account->group_id,$v['kind']))
            return back()->withErrors(['source'=>'分组尚未配置该模型']);
        DB::table('accounts')->where('id',$account->id)->update([
            $v['kind'].'_source'=>$v['source'],'updated_at'=>now(),
        ]);
        return back()->with('ok','模型来源已切换');
    }
}
