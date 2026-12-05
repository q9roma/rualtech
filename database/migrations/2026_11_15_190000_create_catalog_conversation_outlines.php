<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
    public function up():void { Schema::create('catalog_conversation_outlines',function(Blueprint $table){
        $table->uuid('conversation_id')->primary();
        $table->foreign('conversation_id')->references('id')->on('catalog_conversations')->cascadeOnDelete();
        $table->longText('blocks');
    }); }
    public function down():void { Schema::dropIfExists('catalog_conversation_outlines'); }
};
