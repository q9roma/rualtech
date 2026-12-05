<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
    public function up():void {Schema::create('catalog_conversations',function(Blueprint $table){
        $table->uuid('id')->primary();$table->foreignId('user_id')->constrained()->cascadeOnDelete();
        $table->string('title',160);$table->longText('state');$table->longText('history');$table->longText('drafts');$table->timestamps();
        $table->index(['user_id','updated_at']);
    });}
    public function down():void {Schema::dropIfExists('catalog_conversations');}
};
