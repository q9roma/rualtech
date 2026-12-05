<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('catalog_description_assessments',function(Blueprint $t){
            $t->id(); $t->foreignId('product_id')->constrained()->cascadeOnDelete();
            $t->string('text_version',64); $t->string('rubric_version',80); $t->string('text_origin',20);
            $t->string('status',24)->default('needs_review'); $t->json('report');
            $t->foreignId('assessor_id')->nullable()->constrained('users')->nullOnDelete();
            $t->foreignId('reviewer_id')->nullable()->constrained('users')->nullOnDelete();
            $t->json('decision')->nullable(); $t->timestamp('reviewed_at')->nullable(); $t->unsignedInteger('revision')->default(1); $t->timestamps();
            $t->unique(['product_id','text_version','rubric_version'],'description_assessment_version');
        });
        Schema::create('catalog_quality_batches',function(Blueprint $t){
            $t->uuid('id')->primary(); $t->foreignId('user_id')->constrained()->cascadeOnDelete();
            $t->string('request_key',80); $t->string('status',24)->default('queued'); $t->json('filters');
            $t->unsignedInteger('max_items'); $t->decimal('budget',12,4)->default(0); $t->decimal('spent',12,4)->default(0);
            $t->string('rubric_version',80); $t->timestamps(); $t->unique(['user_id','request_key']);
        });
        Schema::create('catalog_quality_batch_items',function(Blueprint $t){
            $t->id(); $t->foreignUuid('batch_id')->constrained('catalog_quality_batches')->cascadeOnDelete();
            $t->unsignedBigInteger('product_id'); $t->string('text_version',64); $t->string('status',24)->default('pending');
            $t->unsignedInteger('attempts')->default(0); $t->unsignedBigInteger('assessment_id')->nullable();
            $t->string('error')->nullable(); $t->timestamps(); $t->unique(['batch_id','product_id']);
        });
    }
    public function down(): void
    {
        Schema::dropIfExists('catalog_quality_batch_items'); Schema::dropIfExists('catalog_quality_batches'); Schema::dropIfExists('catalog_description_assessments');
    }
};
