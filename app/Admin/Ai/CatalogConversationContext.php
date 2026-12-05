<?php
namespace App\Admin\Ai;

use App\Models\Product;
use Illuminate\Support\Facades\Gate;

/** Bounded, verbatim user instructions. No model summaries or inferred product facts. */
final class CatalogConversationContext
{
    public static function capture(string $text,array &$state):void
    {
        $ids=$state['selection']??[];
        if(count($ids)!==1)return;
        $p=Product::find($ids[0]);if(!$p)return;Gate::authorize('view',$p);
        $identity=app(CatalogEvidencePolicy::class)->identity($p);
        $memory=$state['editor_context'][$p->id]??[];
        if(($memory['identity']??null)!==$identity)$memory=['identity'=>$identity,'instructions'=>[]];
        // Only explicit editing requests/constraints; ordinary questions and model answers are not instructions.
        if(preg_match('/описан|черновик|перепиши|сократи|добавь|убери|не упоминай|не используй|используй|тон|аудитори|обращайся|сохрани|без\s+/iu',$text)){
            // Explicitly named dimensions can be replaced deterministically without a paid summarizer.
            $dimension=preg_match('/\bтон\b/iu',$text)?'tone':(preg_match('/аудитори/iu',$text)?'audience':null);
            $previous=$dimension?($memory['dimensions'][$dimension]??null):null;
            $memory['instructions']=array_values(array_filter($memory['instructions'],fn($old)=>$old!==$text && $old!==$previous));
            if($dimension)$memory['dimensions'][$dimension]=$text;
            $memory['instructions'][]=mb_substr($text,0,1000);
            while(count($memory['instructions'])>24 || mb_strlen(implode("\n",$memory['instructions']))>12000)array_shift($memory['instructions']);
        }
        $state['editor_context'][$p->id]=$memory;
        if($id=$state['conversation_id']??null)\Illuminate\Support\Facades\DB::transaction(function()use($id,$state){
            $c=\App\Models\CatalogConversation::where('user_id',auth()->id())->lockForUpdate()->find($id);
            if(!$c)return;$saved=$c->state;$saved['editor_context']=$state['editor_context'];$c->update(['state'=>$saved]);
        });
    }

    public static function merge(array $instructions):array
    {
        $result=[];
        foreach($instructions as $text){
            $key=preg_match('/\bтон\b/iu',$text)?'tone':(preg_match('/аудитори/iu',$text)?'audience':hash('sha256',$text));
            unset($result[$key]);$result[$key]=$text;
        }
        return array_values($result);
    }

    public static function instructions(array $state,int $id):array
    {
        $p=Product::find($id);if(!$p)return [];Gate::authorize('view',$p);
        $memory=$state['editor_context'][$id]??[];
        return ($memory['identity']??null)===app(CatalogEvidencePolicy::class)->identity($p)?($memory['instructions']??[]):[];
    }
}
