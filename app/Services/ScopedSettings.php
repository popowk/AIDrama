<?php
namespace App\Services;

use Illuminate\Support\Facades\DB;

/** Model credentials are selected as an entire profile, never field-by-field. */
final class ScopedSettings
{
    public static function personal()
    {
        $id=AccountContext::id();
        return $id===null?DB::table('settings'):DB::table('account_settings')->where('account_id',$id);
    }

    public static function putPersonal(string $key,?string $value):void
    {
        $id=AccountContext::id();
        if($id===null){
            DB::table('settings')->updateOrInsert(['key'=>$key],['value'=>$value,'updated_at'=>now()]);
        }else{
            DB::table('account_settings')->upsert([[
                'account_id'=>$id,'key'=>$key,'value'=>$value,'created_at'=>now(),'updated_at'=>now(),
            ]],['account_id','key'],['value','updated_at']);
        }
    }

    public static function models(bool $personalOnly=false):array
    {
        $account=AccountContext::account();
        if(!$account)return DB::table('settings')->where('key','like','ai.%')->pluck('value','key')->all();
        // Use one coherent profile per request, even when an admin edits a group concurrently.
        if(!$personalOnly&&request()->attributes->has('aidrama.effective_models'))
            return request()->attributes->get('aidrama.effective_models');
        $personal=self::personal()->where('key','like','ai.%')->pluck('value','key')->all();
        if($personalOnly)return $personal;
        $group=$account->group_id?DB::table('group_model_settings')->where('group_id',$account->group_id)->pluck('value','key')->all():[];
        $effective=[];
        foreach(['text','image'] as $kind){
            $profile=($account->{$kind.'_source'}??'personal')==='group'?$group:$personal;
            foreach(['api_base','api_key','model','delivery'] as $field){
                $key='ai.'.$kind.'.'.$field;
                if(array_key_exists($key,$profile))$effective[$key]=$profile[$key];
            }
        }
        request()->attributes->set('aidrama.effective_models',$effective);
        return $effective;
    }

    public static function imageFingerprint():string
    {
        $rows=self::models();$values=[];
        foreach(['api_base','model','delivery'] as $field)$values[]=$rows['ai.image.'.$field]??null;
        try{$values[]=\Illuminate\Support\Facades\Crypt::decryptString((string)($rows['ai.image.api_key']??''));}
        catch(\Throwable $e){$values[]=null;}
        // Equal provider credentials remain equivalent if they are re-encrypted.
        return hash_hmac('sha256',json_encode($values,JSON_THROW_ON_ERROR),(string)config('app.key'));
    }

    public static function model(string $key):?string
    {
        return self::models()[$key]??null;
    }

    public static function prompt(string $key):?string
    {
        $value=self::personal()->where('key',$key)->value('value');
        return $value!==null||AccountContext::id()===null?$value:
            DB::table('settings')->where('key',$key)->value('value');
    }

    public static function groupReady(?int $id,string $kind):bool
    {
        if(!$id||!in_array($kind,['text','image'],true))return false;
        $rows=DB::table('group_model_settings')->where('group_id',$id)->pluck('value','key');
        foreach(['api_base','model','api_key'] as $field)
            if(empty($rows['ai.'.$kind.'.'.$field]))return false;
        return true;
    }
}
