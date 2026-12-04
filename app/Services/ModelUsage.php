<?php
namespace App\Services;

use Illuminate\Support\Facades\DB;

/** A reservation measures one logical generation attempt, not tokens or money.
 * Shared asynchronous retries reuse the same durable task ID.
 */
final class ModelUsage
{
    public static function shared(string $kind):bool
    {
        $account=AccountContext::account();
        return $account&&($account->{$kind.'_source'}??'personal')==='group';
    }

    public static function reserve(string $kind,?string $taskId=null):void
    {
        if(!in_array($kind,['text','image'],true))throw new \InvalidArgumentException('Invalid model usage kind');
        $identity=AccountContext::account();
        if(!$identity)return; // installation administrator and CLI retain their original behavior
        if($taskId!==null&&($kind!=='image'||!preg_match('/^aidrama-[a-f0-9]{32}$/D',$taskId)))
            throw new \InvalidArgumentException('Invalid usage task ID');
        $operation=$taskId??'call-'.bin2hex(random_bytes(16));
        $day=now()->toDateString();
        $groupId=self::shared($kind)?(int)$identity->group_id:null;
        DB::transaction(static function()use($identity,$kind,$groupId,$operation,$day){
            // Serialize reservations for each shared group. A second member
            // cannot read the same remaining quota and exceed the group limit.
            $group=$groupId?DB::table('account_groups')->where('id',$groupId)->lockForUpdate()->first():null;
            $account=DB::table('accounts')->where('id',$identity->id)->lockForUpdate()->first();
            if(!$account||!$account->enabled||$account->must_change_password||
                (int)$account->session_version!==(int)$identity->session_version||
                $account->{$kind.'_source'}!==$identity->{$kind.'_source'}||
                (int)$account->group_id!==(int)$identity->group_id)
                throw new ModelQuotaExceeded('账号或模型来源已变更，请刷新页面后再试。');
            if($groupId&&!$group)throw new ModelQuotaExceeded('分组模型已停用。');
            if(self::shared($kind)&&!$groupId)throw new ModelQuotaExceeded('分组模型不可用。');

            $existing=DB::table('model_usage')->where('account_id',$account->id)->where('operation_key',$operation)->first();
            if($existing){
                if($existing->kind!==$kind||(int)$existing->group_id!==(int)$groupId)
                    throw new ModelQuotaExceeded('原任务的模型来源已改变，请恢复原来源后查询。');
                return;
            }
            if($group){
                $query=DB::table('model_usage')->where('group_id',$groupId)->where('usage_day',$day)->where('kind',$kind);
                // Locking reads avoid stale REPEATABLE READ snapshots on MySQL 5.7.
                $rows=(clone $query)->lockForUpdate()->get(['account_id']);
                $label=$kind==='text'?'文本':'图片';
                if($rows->count()>=(int)$group->{$kind.'_daily_limit'})
                    throw new ModelQuotaExceeded('分组今日'.$label.'模型额度已用完。');
                if($rows->where('account_id',$account->id)->count()>=(int)$group->{'member_'.$kind.'_daily_limit'})
                    throw new ModelQuotaExceeded('个人今日分组'.$label.'模型额度已用完。');
            }
            DB::table('model_usage')->insert([
                'account_id'=>$account->id,'group_id'=>$groupId,'kind'=>$kind,
                'usage_day'=>$day,'operation_key'=>$operation,'created_at'=>now(),
            ]);
        },3);
    }

    public static function today()
    {
        return DB::table('model_usage')->where('usage_day',now()->toDateString());
    }

    public static function ownSummary():array
    {
        $id=AccountContext::id();
        if(!$id)return [];
        $rows=self::today()->where('account_id',$id)->selectRaw('kind, group_id, COUNT(*) as total')
            ->groupBy('kind','group_id')->get();
        $summary=['text'=>['personal'=>0,'group'=>0],'image'=>['personal'=>0,'group'=>0]];
        foreach($rows as $row)$summary[$row->kind][$row->group_id===null?'personal':'group']+=(int)$row->total;
        $groupId=AccountContext::account()->group_id;
        $group=$groupId?DB::table('account_groups')->where('id',$groupId)->first():null;
        if($group){
            foreach(['text','image'] as $kind){
                $q=self::today()->where('group_id',$groupId)->where('kind',$kind);
                $summary[$kind]['remaining']=max(0,min(
                    (int)$group->{$kind.'_daily_limit'}-(clone $q)->count(),
                    (int)$group->{'member_'.$kind.'_daily_limit'}-$q->where('account_id',$id)->count()
                ));
            }
        }
        return $summary;
    }
}
