<?php
namespace App\Http\Controllers;

use App\Services\ModelEndpoint;
use App\Services\ModelUsage;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use RuntimeException;

final class AccountAdminController
{
    public function index(Request $request)
    {
        $groups=DB::table('account_groups')->orderBy('name')->get(['id','name']);
        $search=$request->query('q','');
        $search=is_string($search)?mb_substr(trim($search),0,64):'';
        $filter=$request->query('group','');
        $filter=is_string($filter)&&($filter==='none'||ctype_digit($filter))?$filter:'';
        $status=$request->query('status','');
        $status=is_string($status)&&in_array($status,['enabled','disabled'],true)?$status:'';
        $query=DB::table('accounts')->leftJoin('account_groups','accounts.group_id','=','account_groups.id')
            ->select('accounts.id','accounts.username','accounts.group_id','accounts.enabled','accounts.created_at',
                'accounts.text_source','accounts.image_source','account_groups.name as group_name');
        if($search!=='')$query->whereRaw("accounts.username LIKE ? ESCAPE '!'",['%'.strtr($search,['!'=>'!!','%'=>'!%','_'=>'!_']).'%']);
        if($filter==='none')$query->whereNull('accounts.group_id');
        elseif($filter!=='')$query->where('accounts.group_id',(int)$filter);
        if($status!=='')$query->where('accounts.enabled',$status==='enabled');
        $accounts=$query->orderByDesc('accounts.id')->paginate(50)->appends(array_filter([
            'q'=>$search,'group'=>$filter,'status'=>$status,
        ],static fn($value)=>$value!==''));
        $userUsage=ModelUsage::today()->whereIn('account_id',$accounts->getCollection()->pluck('id'))
            ->selectRaw('account_id, kind, group_id, COUNT(*) as total')->groupBy('account_id','kind','group_id')
            ->get()->groupBy('account_id');
        $accounts->getCollection()->each(static function($account)use($userUsage){
            $account->usage=['text'=>['personal'=>0,'group'=>0],'image'=>['personal'=>0,'group'=>0]];
            foreach($userUsage[$account->id]??[] as $row)
                $account->usage[$row->kind][$row->group_id===null?'personal':'group']+=(int)$row->total;
        });
        $registrationOpen=DB::table('settings')->where('key','accounts.registration_open')->value('value')==='1';
        // A legacy bookmark remains usable, including old invite POST redirects.
        if(session()->has('invite_url'))return $this->groups($request);
        return view('accounts',compact('groups','accounts','registrationOpen','search','filter','status'));
    }

    public function groups(Request $request)
    {
        $groups=DB::table('account_groups')->orderBy('name')->get();
        $profiles=DB::table('group_model_settings')->get()->groupBy('group_id')->map(
            static fn($rows)=>$rows->pluck('value','key')->all());
        $groupUsage=ModelUsage::today()->whereNotNull('group_id')->selectRaw('group_id, kind, COUNT(*) as total')
            ->groupBy('group_id','kind')->get()->groupBy('group_id');
        $members=DB::table('accounts')->whereNotNull('group_id')->selectRaw('group_id, COUNT(*) as total')
            ->groupBy('group_id')->pluck('total','group_id');
        $groups->each(static function($g)use($profiles,$groupUsage,$members){
            $row=$profiles[$g->id]??[];
            $g->models=[];
            foreach(['text','image'] as $kind){
                $prefix='ai.'.$kind.'.';
                $g->models[$kind]=['base'=>$row[$prefix.'api_base']??'','model'=>$row[$prefix.'model']??'',
                    'has_key'=>!empty($row[$prefix.'api_key']),'delivery'=>$row[$prefix.'delivery']??'chatgpt2api_tasks'];
            }
            $g->usage=($groupUsage[$g->id]??collect())->pluck('total','kind')->all();
            $g->members=(int)($members[$g->id]??0);
        });
        $invites=DB::table('account_invites')->join('account_groups','account_invites.group_id','=','account_groups.id')
            ->select('account_invites.id','account_invites.expires_at','account_invites.used_at','account_invites.revoked_at','account_groups.name as group_name')
            ->orderByDesc('account_invites.id')->limit(50)->get();
        $selected=$request->query('group','');
        $selected=is_string($selected)&&ctype_digit($selected)?(int)$selected:0;
        return view('admin-groups',compact('groups','invites','selected'));
    }

    public function registration(Request $request)
    {
        $v=$request->validate(['open'=>'required|boolean']);
        DB::table('settings')->updateOrInsert(['key'=>'accounts.registration_open'],
            ['value'=>$v['open']?'1':'0','updated_at'=>now()]);
        return back()->with('ok','注册设置已保存');
    }

    public function createGroup(Request $request)
    {
        $v=$request->validate(['name'=>'required|string|max:100|unique:account_groups,name']);
        $id=DB::table('account_groups')->insertGetId(['name'=>$v['name'],'created_at'=>now(),'updated_at'=>now()]);
        return redirect()->route('admin.groups',['group'=>$id])->with('ok','分组已建立');
    }

    public function renameGroup(Request $request,int $group)
    {
        abort_unless(DB::table('account_groups')->where('id',$group)->exists(),404);
        $v=$request->validate(['name'=>['required','string','max:100',Rule::unique('account_groups','name')->ignore($group)]]);
        DB::table('account_groups')->where('id',$group)->update(['name'=>$v['name'],'updated_at'=>now()]);
        return back()->with('ok','分组已保存');
    }

    public function model(Request $request,int $group)
    {
        abort_unless(DB::table('account_groups')->where('id',$group)->exists(),404);
        $v=$request->validate([
            'kind'=>['required',Rule::in(['text','image'])],
            'api_base'=>'required|url|starts_with:https://|max:250','model'=>'required|string|max:191',
            'api_key'=>'nullable|string|max:2000',
            'delivery'=>['nullable',Rule::in(['chatgpt2api_tasks','openai_sync'])],
        ]);
        try{$base=ModelEndpoint::parse($v['api_base'])['base'];}
        catch(RuntimeException $e){throw ValidationException::withMessages(['api_base'=>$e->getMessage()]);}
        DB::transaction(static function()use($group,$v,$base){
            DB::table('account_groups')->where('id',$group)->lockForUpdate()->first()??abort(404);
            $prefix='ai.'.$v['kind'].'.';
            $old=DB::table('group_model_settings')->where('group_id',$group)->pluck('value','key');
            if(!filled($v['api_key']??null)&&
                (empty($old[$prefix.'api_key'])||$base!==($old[$prefix.'api_base']??null)))
                throw ValidationException::withMessages(['api_key'=>'请为此接口填写 API Key']);
            $values=['api_base'=>$base,'model'=>$v['model']];
            if($v['kind']==='image')$values['delivery']=$v['delivery']??'chatgpt2api_tasks';
            if(filled($v['api_key']??null))$values['api_key']=Crypt::encryptString($v['api_key']);
            foreach($values as $key=>$value)
                DB::table('group_model_settings')->upsert([[
                    'group_id'=>$group,'key'=>$prefix.$key,'value'=>$value,'created_at'=>now(),'updated_at'=>now(),
                ]],['group_id','key'],['value','updated_at']);
        });
        return redirect()->route('admin.groups',['group'=>$group])->with('ok','分组模型已保存');
    }

    public function limits(Request $request,int $group)
    {
        $v=$request->validate([
            'name'=>['sometimes','required','string','max:100',Rule::unique('account_groups','name')->ignore($group)],
            'text_daily_limit'=>'required|integer|min:0|max:100000',
            'image_daily_limit'=>'required|integer|min:0|max:100000',
            'member_text_daily_limit'=>'required|integer|min:0|max:100000',
            'member_image_daily_limit'=>'required|integer|min:0|max:100000',
        ]);
        DB::transaction(static function()use($group,$v){
            DB::table('account_groups')->where('id',$group)->lockForUpdate()->first()??abort(404);
            DB::table('account_groups')->where('id',$group)->update($v+['updated_at'=>now()]);
        });
        return redirect()->route('admin.groups',['group'=>$group])->with('ok','分组已保存');
    }

    public function resetPassword(int $account)
    {
        $temporary=bin2hex(random_bytes(16));
        $username=DB::transaction(static function()use($account,$temporary){
            $row=DB::table('accounts')->where('id',$account)->lockForUpdate()->first()??abort(404);
            DB::table('accounts')->where('id',$account)->update([
                'password_hash'=>password_hash(hash('sha256',$temporary),PASSWORD_DEFAULT),
                'must_change_password'=>true,'password_reset_expires_at'=>now()->addHours(24),
                'session_version'=>(int)$row->session_version+1,'updated_at'=>now(),
            ]);
            return $row->username;
        });
        return back()->with('temporary_password',['username'=>$username,'password'=>$temporary]);
    }

    public function invite(int $group)
    {
        abort_unless(DB::table('account_groups')->where('id',$group)->exists(),404);
        $token=bin2hex(random_bytes(32));
        DB::table('account_invites')->insert([
            'token_hash'=>hash('sha256',$token),'group_id'=>$group,'expires_at'=>now()->addDays(7),
            'created_at'=>now(),'updated_at'=>now(),
        ]);
        return redirect()->route('admin.groups',['group'=>$group])->with('invite_url',route('register',['invite'=>$token]));
    }

    public function revoke(int $invite)
    {
        DB::table('account_invites')->where('id',$invite)->whereNull('used_at')->whereNull('revoked_at')
            ->update(['revoked_at'=>now(),'updated_at'=>now()]);
        return back()->with('ok','邀请已撤销');
    }

    public function account(Request $request,int $account)
    {
        $v=$request->validate(['group_id'=>'nullable|integer|exists:account_groups,id','enabled'=>'required|boolean']);
        DB::transaction(static function()use($account,$v){
            $old=DB::table('accounts')->where('id',$account)->lockForUpdate()->first()??abort(404);
            $group=$v['group_id']??null;
            $changed=(int)$group!==(int)$old->group_id;
            $update=['group_id'=>$group,'enabled'=>(bool)$v['enabled'],'updated_at'=>now()];
            if($changed){
                foreach(['text','image'] as $kind)
                    $update[$kind.'_source']=$group&&\App\Services\ScopedSettings::groupReady((int)$group,$kind)?'group':'personal';
            }
            if($changed||(bool)$old->enabled!==(bool)$v['enabled'])
                $update['session_version']=(int)$old->session_version+1;
            DB::table('accounts')->where('id',$account)->update($update);
        });
        return back()->with('ok','账号已保存');
    }
}
