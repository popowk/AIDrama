<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
    public function up():void
    {
        foreach(['text_daily_limit'=>500,'image_daily_limit'=>100,'member_text_daily_limit'=>100,'member_image_daily_limit'=>20] as $column=>$default)
            if(!Schema::hasColumn('account_groups',$column))Schema::table('account_groups',function(Blueprint $t)use($column,$default){
                $t->unsignedInteger($column)->default($default);
            });
        if(!Schema::hasColumn('accounts','must_change_password'))Schema::table('accounts',function(Blueprint $t){
            $t->boolean('must_change_password')->default(false);
        });
        if(!Schema::hasColumn('accounts','password_reset_expires_at'))Schema::table('accounts',function(Blueprint $t){
            $t->timestamp('password_reset_expires_at')->nullable();
        });
        if(!Schema::hasTable('model_usage'))Schema::create('model_usage',function(Blueprint $t){
            $t->bigIncrements('id');
            $t->unsignedBigInteger('account_id');$t->unsignedBigInteger('group_id')->nullable();
            $t->date('usage_day');$t->string('kind',8);$t->string('operation_key',80);
            $t->timestamp('created_at');
            $t->unique(['account_id','operation_key']);
            $t->index(['group_id','usage_day','kind']);
            $t->index(['account_id','usage_day','kind']);
            $t->foreign('account_id')->references('id')->on('accounts')->restrictOnDelete();
            $t->foreign('group_id')->references('id')->on('account_groups')->restrictOnDelete();
        });
    }
    public function down():void
    {
        throw new RuntimeException('不能自动删除账号额度与用量记录。');
    }
};
