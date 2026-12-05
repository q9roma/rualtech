<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
    public function up(): void {
        Schema::create('catalog_knowledge_documents', function (Blueprint $t) {
            $t->id(); $t->char('content_hash',64)->unique(); $t->longText('text'); $t->unsignedInteger('bytes'); $t->timestamps();
        });
        Schema::create('catalog_knowledge_sources', function (Blueprint $t) {
            $t->id(); $t->foreignId('product_id')->constrained()->cascadeOnDelete();
            $t->foreignId('document_id')->nullable()->constrained('catalog_knowledge_documents');
            $t->char('identity',64); $t->char('record_hash',64)->unique(); $t->string('verifier_version',64);
            $t->text('url'); $t->string('title',200); $t->string('status',32); $t->string('scope',32)->nullable();
            $t->text('metadata'); $t->timestamp('discovered_at'); $t->timestamp('fetched_at')->nullable();
            $t->timestamp('verified_at')->nullable(); $t->timestamp('expires_at')->nullable(); $t->timestamps();
            $t->index(['product_id','identity','status'], 'catalog_knowledge_lookup');
        });
        Schema::create('catalog_knowledge_generations', function (Blueprint $t) {
            $t->uuid('id')->primary(); $t->foreignId('product_id')->constrained()->cascadeOnDelete();
            $t->foreignId('user_id')->constrained()->cascadeOnDelete(); $t->string('status',32);
            $t->longText('payload'); $t->timestamp('sent_at')->nullable(); $t->timestamps();
            $t->index(['product_id','user_id']);
        });
    }
    public function down(): void {
        Schema::dropIfExists('catalog_knowledge_generations'); Schema::dropIfExists('catalog_knowledge_sources'); Schema::dropIfExists('catalog_knowledge_documents');
    }
};
