<?php
namespace App\Services;

use Illuminate\Support\Facades\DB;

/** Request-local identity. Legacy administrator intentionally remains separate. */
final class AccountContext
{
    public static function account():?object
    {
        return app()->bound('request')?request()->attributes->get('aidrama.account'):null;
    }
    public static function id():?int
    {
        $account=self::account();
        return $account?(int)$account->id:null;
    }
    public static function admin():bool
    {
        return app()->bound('request')&&request()->attributes->get('aidrama.is_admin',false)===true;
    }
    public static function projects()
    {
        return DB::table('projects')->where('account_id',self::id());
    }
}
