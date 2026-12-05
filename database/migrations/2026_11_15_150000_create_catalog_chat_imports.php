<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
    public function up(): void { Schema::create('catalog_chat_imports', function(Blueprint $t) {
        $t->uuid('id')->primary(); $t->foreignId('user_id')->constrained()->cascadeOnDelete();
        $t->uuid('conversation_id')->index(); $t->string('name'); $t->date('price_date');
        $t->string('status'); $t->json('data'); $t->timestamps();
    }); }
    public function down(): void { Schema::dropIfExists('catalog_chat_imports'); }
};
