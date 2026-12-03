<?php
namespace App\Services;

use Illuminate\Support\Facades\DB;
use RuntimeException;

final class ShotPromptResults
{
    public static function forShots(array $ids):array
    {
        $result=[];
        foreach(DB::table('shot_prompt_results')->whereIn('shot_id',$ids)
            ->whereNotNull('prompt')->get(['shot_id','target','prompt']) as $row)
            $result[(string)$row->shot_id][$row->target]=$row->prompt;
        return $result;
    }

    public static function generate(PromptBuilder $builder,object $project,object $shot,
        string $target,?array $selection):array
    {
        $fingerprint=$builder->fingerprint($project,$shot,$target,$selection);
        $key=['shot_id'=>$shot->id,'target'=>$target];
        DB::table('shot_prompt_results')->insertOrIgnore($key+[
            'created_at'=>now(),'updated_at'=>now(),
        ]);
        $query=static fn()=>DB::table('shot_prompt_results')->where($key);
        $row=$query()->first();
        if($row && $row->fingerprint===$fingerprint && is_string($row->prompt))
            return ['target'=>$target,'prompt'=>$row->prompt,'cached'=>true];
        $token=bin2hex(random_bytes(16));
        // No transaction or row lock is held across the remote model call.
        // Expire a crashed worker only after the model's 145-second timeout.
        $claimed=$query()->where(function($q){
            $q->whereNull('claim_token')->orWhere('claimed_at','<',now()->subMinutes(5));
        })->update(['claim_token'=>$token,'claimed_at'=>now()]);
        if(!$claimed)
            throw new RuntimeException('该镜头正在生成此平台的提示词，请勿重复提交。');
        try{
            // Another worker may have completed between the read and claim.
            $row=$query()->first();
            if($row && $row->fingerprint===$fingerprint && is_string($row->prompt))
                return ['target'=>$target,'prompt'=>$row->prompt,'cached'=>true];
            $prompt=$builder->generate($project,$shot,$target,$selection);
            if(trim($prompt)==='')throw new RuntimeException('文本模型没有返回有效视频提示词');
            // A settings/asset change during the request must not poison the cache.
            if($builder->fingerprint($project,$shot,$target,$selection)===$fingerprint)
                $query()->where('claim_token',$token)->update([
                    'fingerprint'=>$fingerprint,'prompt'=>$prompt,'updated_at'=>now(),
                ]);
            return ['target'=>$target,'prompt'=>$prompt,'cached'=>false];
        }finally{
            $query()->where('claim_token',$token)->update([
                'claim_token'=>null,'claimed_at'=>null,
            ]);
        }
    }
}
