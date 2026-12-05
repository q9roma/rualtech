<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
    public function up():void { Schema::create('catalog_specification_proposals',function(Blueprint $t){
        $t->uuid('id')->primary();$t->foreignId('user_id')->constrained()->cascadeOnDelete();$t->foreignId('product_id')->constrained()->cascadeOnDelete();
        $t->char('version',64);$t->longText('payload');$t->timestamp('expires_at');$t->timestamp('applied_at')->nullable();$t->timestamps();$t->index(['user_id','product_id']);
    }); }
    public function down():void {Schema::dropIfExists('catalog_specification_proposals');}
};
