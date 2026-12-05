<?php
namespace App\Admin;

use App\Models\{CatalogConversation,CatalogPriceUpload};
use Illuminate\Support\Facades\DB;
use Illuminate\Http\Exceptions\HttpResponseException;

class CatalogImportSession
{
    public function state(string $conversation): array
    {
        $binding=DB::table('catalog_import_sessions')->where('conversation_id',$conversation)->first();
        $files=CatalogPriceUpload::where('conversation_id',$conversation)->where('user_id',auth()->id())->orderBy('created_at')->orderBy('id')->get();
        $id=$binding?->import_id??$files->first()?->id;
        $file=$files->firstWhere('id',$id);
        return ['occupied'=>$id!==null,'import_id'=>$id,'can_upload_new'=>$id===null,
            'can_retry_upload'=>$file && !$file->archived_at && in_array($file->status,['uploading','failed'],true),
            'status'=>$file?->archived_at?'archived':($file?->status??($id?'removed':'empty')),
            'legacy_multiple'=>$files->count()>1,'new_conversation_required'=>$id!==null];
    }

    public function fail(string $conversation,string $code,string $message): never
    {
        throw new HttpResponseException(response()->json(['message'=>$message,'code'=>$code,'import_session'=>$this->state($conversation)],409));
    }

    /** Caller holds a transaction. Lock the stable conversation, not an absent file row. */
    public function claim(string $conversation,?string $requested): array
    {
        CatalogConversation::where('user_id',auth()->id())->whereKey($conversation)->lockForUpdate()->firstOrFail();
        $binding=DB::table('catalog_import_sessions')->where('conversation_id',$conversation)->lockForUpdate()->first();
        // Also covers legacy fixtures/imports inserted after the migration.
        if(!$binding){
            $first=CatalogPriceUpload::where('conversation_id',$conversation)->where('user_id',auth()->id())->orderBy('created_at')->orderBy('id')->first();
            if($first){DB::table('catalog_import_sessions')->insert(['conversation_id'=>$conversation,'import_id'=>$first->id,'created_at'=>now()]);$binding=(object)['import_id'=>$first->id];}
        }
        $id=$requested??$binding?->import_id??(string)\Illuminate\Support\Str::uuid();
        $existing=CatalogPriceUpload::whereKey($id)->lockForUpdate()->first();
        if($existing && ($existing->conversation_id!==$conversation || $existing->user_id!==auth()->id()))abort(404);
        if($binding && $binding->import_id!==$id && !$existing)$this->fail($conversation,'import_session_occupied','В этом диалоге уже был прайс. Для другого файла создайте новый диалог.');
        if($binding && !$existing && $binding->import_id===$id)$this->fail($conversation,'import_session_closed','Файл этой сессии удалён. Для нового прайса создайте новый диалог.');
        if(!$binding)DB::table('catalog_import_sessions')->insert(['conversation_id'=>$conversation,'import_id'=>$id,'created_at'=>now()]);
        return [$id,$existing];
    }
}
