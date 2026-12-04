<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up():void
    {
        // Upgrade executes inside the old release. Only additive, repeatable DDL.
        if(!Schema::hasTable('account_groups'))Schema::create('account_groups',function(Blueprint $t){
            $t->bigIncrements('id');$t->string('name',100)->unique();$t->timestamps();
        });
        if(!Schema::hasTable('accounts'))Schema::create('accounts',function(Blueprint $t){
            $t->bigIncrements('id');$t->string('username',64)->unique();
            $t->string('password_hash',255);$t->unsignedBigInteger('group_id')->nullable();
            $t->boolean('enabled')->default(true);$t->unsignedInteger('session_version')->default(1);
            $t->string('text_source',16)->default('personal');$t->string('image_source',16)->default('personal');
            $t->timestamps();
            $t->foreign('group_id')->references('id')->on('account_groups')->nullOnDelete();
        });
        if(!Schema::hasTable('account_settings'))Schema::create('account_settings',function(Blueprint $t){
            $t->unsignedBigInteger('account_id');$t->string('key',100);$t->longText('value')->nullable();$t->timestamps();
            $t->primary(['account_id','key']);
            $t->foreign('account_id')->references('id')->on('accounts')->cascadeOnDelete();
        });
        if(!Schema::hasTable('group_model_settings'))Schema::create('group_model_settings',function(Blueprint $t){
            $t->unsignedBigInteger('group_id');$t->string('key',100);$t->longText('value')->nullable();$t->timestamps();
            $t->primary(['group_id','key']);
            $t->foreign('group_id')->references('id')->on('account_groups')->cascadeOnDelete();
        });
        if(!Schema::hasTable('account_invites'))Schema::create('account_invites',function(Blueprint $t){
            $t->bigIncrements('id');$t->char('token_hash',64)->unique();$t->unsignedBigInteger('group_id');
            $t->timestamp('expires_at');$t->timestamp('used_at')->nullable();$t->timestamp('revoked_at')->nullable();
            $t->unsignedBigInteger('used_by')->nullable();$t->timestamps();
            $t->foreign('group_id')->references('id')->on('account_groups')->cascadeOnDelete();
            $t->foreign('used_by')->references('id')->on('accounts')->nullOnDelete();
        });
        if(!Schema::hasColumn('assets','image_config_fingerprint'))Schema::table('assets',function(Blueprint $t){
            $t->char('image_config_fingerprint',64)->nullable();
        });
        // NULL means the existing installation administrator owns the project.
        // No existing project, password, key or media path is rewritten.
        if(!Schema::hasColumn('projects','account_id'))Schema::table('projects',function(Blueprint $t){
            $t->unsignedBigInteger('account_id')->nullable()->index();
            $t->foreign('account_id')->references('id')->on('accounts')->restrictOnDelete();
        });
    }
    public function down():void
    {
        // Destructive downgrades would discard ownership boundaries.
        throw new RuntimeException('多用户数据不可自动降级，请先执行完整数据库备份。');
    }
};
