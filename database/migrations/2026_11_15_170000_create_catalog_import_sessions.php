<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\{DB,Schema};

return new class extends Migration {
    public function up(): void {
        Schema::create('catalog_import_sessions',function(Blueprint $t){
            $t->uuid('conversation_id')->primary();
            // A durable reservation, deliberately not cascade-linked to the file.
            $t->uuid('import_id');
            $t->timestamp('created_at')->nullable();
        });
        foreach(['catalog_price_uploads','catalog_chat_imports'] as $table){
            DB::table($table)->whereNotNull('conversation_id')->orderBy('created_at')->orderBy('id')->get(['conversation_id','id','created_at'])->each(function($row){
                DB::table('catalog_import_sessions')->insertOrIgnore(['conversation_id'=>$row->conversation_id,'import_id'=>$row->id,'created_at'=>$row->created_at]);
            });
        }
    }
    public function down(): void {throw new RuntimeException('Session reservations must be preserved; use a reviewed migration.');}
};
