<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up():void {
        if(!Schema::hasTable('shot_prompt_results'))
            Schema::create('shot_prompt_results',static function(Blueprint $t){
                $t->unsignedBigInteger('shot_id');
                $t->string('target',24);
                $t->char('fingerprint',64)->nullable();
                $t->longText('prompt')->nullable();
                $t->char('claim_token',32)->nullable();
                $t->timestamp('claimed_at')->nullable();
                $t->timestamps();
                $t->primary(['shot_id','target']);
                $t->foreign('shot_id')->references('id')->on('shots')->cascadeOnDelete();
            });
    }
    public function down():void {
        Schema::dropIfExists('shot_prompt_results');
    }
};
