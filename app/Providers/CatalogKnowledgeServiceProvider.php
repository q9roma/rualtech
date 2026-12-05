<?php
namespace App\Providers;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Facades\Event;
use Illuminate\Http\Client\Events\RequestSending;
use App\Models\CatalogKnowledgeGeneration;
class CatalogKnowledgeServiceProvider extends ServiceProvider {
    public function boot(): void {
        $this->app->extend(\App\Admin\Descriptions\DescriptionGenerator::class,fn($inner)=>config('catalog-knowledge.enabled')?new \App\Admin\Ai\KnowledgeDescriptionGenerator($inner):$inner);
        Event::listen(RequestSending::class,function(RequestSending $event){
            $id=request()->attributes->get('catalog_knowledge_generation');
            if(!$id || $event->request->url()!==\App\Admin\Ai\CatalogAiProvider::option('endpoint'))return;
            $r=CatalogKnowledgeGeneration::findOrFail($id);$payload=$r->payload;$payload['provider']=\App\Admin\Ai\CatalogAiProvider::name();
            $body=$event->request->data();$input=[];
            foreach($body['messages']??[] as $message)if(($message['role']??null)==='user')$input=json_decode($message['content'],true)??[];
            if(isset($input['description'],$input['sources'])){
                $payload['transmissions'][]=['provider'=>\App\Admin\Ai\CatalogAiProvider::name(),'phase'=>'claim_review','sent_at'=>now()->toIso8601String(),'request_hash'=>hash('sha256',$event->request->body()),'model'=>$body['model']??null,'sources'=>$input['sources']];
                $payload['attempts']=($payload['attempts']??0)+1;
                $r->update(['status'=>'sent','sent_at'=>now(),'payload'=>$payload]);
                return;
            }
            $payload['sent_unverified_context']=$input['unverified_context']??[];
            $payload['sent_contexts']=$input['verified_context']??[];
            $payload['sent_specifications']=$input['specifications']??[];
            $payload['sent_supplier_context']=$input['supplier_context']??[];
            $payload['supplier_provenance']=request()->attributes->get('catalog_supplier_provenance',[]);
            $payload['request_hash']=hash('sha256',$event->request->body());$payload['model']=$body['model']??null;
            $payload['attempts']=($payload['attempts']??0)+1;
            $payload['transmissions'][]=['provider'=>\App\Admin\Ai\CatalogAiProvider::name(),'sent_at'=>now()->toIso8601String(),'request_hash'=>$payload['request_hash'],
                'phase'=>'draft','unverified_context'=>$payload['sent_unverified_context'],'model'=>$payload['model'],'contexts'=>$payload['sent_contexts'],'specifications'=>$payload['sent_specifications'],'supplier_context'=>$payload['sent_supplier_context']];
            $r->update(['status'=>'sent','sent_at'=>now(),'payload'=>$payload]);
        });
    }
}
