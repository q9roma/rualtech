<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\{DB,Schema};

return new class extends Migration {
    public function up(): void {
        Schema::table('catalog_price_uploads',function(Blueprint $t){
            $t->string('mode')->default('full')->index();
            $t->uuid('conversation_id')->nullable()->index();
            $t->json('data')->nullable();
            $t->string('storage_directory')->nullable();
            $t->timestamp('archived_at')->nullable();
        });
        // Preserve IDs, snapshots and completed history. The old table is retained as a
        // migration backup, but all application reads/writes use the common registry.
        DB::table('catalog_chat_imports')->orderBy('id')->chunk(100,function($rows){
            foreach($rows as $row){
                $d=json_decode($row->data,true);
                DB::table('catalog_price_uploads')->insertOrIgnore([
                    'id'=>$row->id,'user_id'=>$row->user_id,'conversation_id'=>$row->conversation_id,
                    'name'=>$row->name,'price_date'=>$row->price_date,'mode'=>'partial','status'=>$row->status,
                    'file_hash'=>$d['file_hash']??str_repeat('0',64),'staged_hash'=>$d['staged_hash']??null,
                    'source_profile'=>$d['profile']??null,'rules_version'=>$d['version']??null,
                    'fingerprint'=>$d['fingerprint']??null,'summary'=>isset($d['preview']['summary'])?json_encode($d['preview']['summary']):null,
                    'storage_directory'=>$d['directory']??null,'data'=>$row->data,
                    'created_at'=>$row->created_at,'updated_at'=>$row->updated_at,
                ]);
            }
        });
    }
    public function down(): void {
        // Deliberately retain imported operations; rollback must not discard history.
        throw new RuntimeException('Registry migration requires an explicit data-preserving rollback.');
    }
};
