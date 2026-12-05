<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
    public function up(): void {
        Schema::table('catalog_conversations', function (Blueprint $table) {
            $table->string('type', 40)->default('general')->index();
        });
        Schema::create('catalog_description_backlog_items', function (Blueprint $table) {
            $table->id();
            $table->uuid('conversation_id');
            $table->foreign('conversation_id')->references('id')->on('catalog_conversations')->cascadeOnDelete();
            $table->foreignId('product_id')->constrained()->cascadeOnDelete();
            $table->string('status', 20)->default('queued');
            $table->uuid('execution_id')->nullable()->index();
            $table->uuid('draft_token')->nullable();
            $table->string('error', 300)->nullable();
            $table->timestamps();
            $table->unique(['conversation_id', 'product_id'], 'description_backlog_product');
            $table->index(['conversation_id', 'status', 'id'], 'description_backlog_queue');
        });
    }
    public function down(): void {
        Schema::dropIfExists('catalog_description_backlog_items');
        Schema::table('catalog_conversations', fn (Blueprint $table) => $table->dropColumn('type'));
    }
};
