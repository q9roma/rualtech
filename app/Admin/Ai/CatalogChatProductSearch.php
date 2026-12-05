<?php
namespace App\Admin\Ai;
use App\Models\Product;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
final class CatalogChatProductSearch {
    public function start(array $filters,array &$state):array {
        $id=(string)Str::uuid();
        $service=app(\App\Admin\Search\CatalogProductQuery::class);
        $filters=$service->normalize($filters);
        $state['product_searches'][$id]=['filters'=>$filters,'ids'=>$service->ids($filters),'cursor'=>0,'page_size'=>$filters['limit']??5,'has_more'=>true];
        return $this->next($id,0,$state);
    }
    public function next(string $id,int $cursor,array &$state):?array {
        $search=$state['product_searches'][$id]??null;
        if(!$search) throw ValidationException::withMessages(['search_id'=>'Поиск не найден в этом диалоге.']);
        if($cursor<$search['cursor']) return null; // Retry of an already consumed cursor: no duplicate page.
        if($cursor!==$search['cursor']) throw ValidationException::withMessages(['cursor'=>'Курсор не соответствует сохранённому поиску.']);
        if(!$search['has_more']) return null;
        $service=app(\App\Admin\Search\CatalogProductQuery::class);
        if(!isset($search['filters'])) {
            // Existing chats used a product ID cursor and a maximum ID snapshot.
            // Keep that cursor contract so saved links and retries remain valid.
            if(!isset($search['max_id'])) throw ValidationException::withMessages(['search_id'=>'Формат поиска обновлён. Повторите поиск с нужными условиями.']);
            $search['filters']=$service->normalize(['query'=>$search['query']??'','without_description'=>(bool)($search['without_description']??false)]);
            $search['ids']=$service->ids($search['filters'],$service->base($search['filters'])->where('id','<=',$search['max_id']));
            $search['legacy_id_cursor']=true;
        }
        // Retired quality filters cannot silently broaden saved searches.
        $search['filters']=$service->normalize($search['filters']);
        $offset=!empty($search['legacy_id_cursor'])?count(array_filter($search['ids'],fn($productId)=>$productId<=$cursor)):$cursor;
        $result=$service->page($search['filters'],$search['ids'],$offset,$search['page_size']);
        $hasMore=$result['has_more'];$page=$result['products'];
        $products=array_map(fn($p)=>[...app(CatalogChatTools::class)->card($p),
            'description_origin'=>\App\Admin\Search\CatalogText::forProduct($p)['origin']],$page);
        $next=!empty($search['legacy_id_cursor'])?($search['ids'][$result['cursor']-1]??$cursor):$result['cursor'];
        $search['page_ids'][(string)$cursor]=array_column($products,'id');
        $state['product_searches'][$id]=[...$search,'cursor'=>$next,'page_size'=>5,'has_more'=>$hasMore];
        $state['selection']=array_column($products,'id');
        $state['known_ids']=array_slice(array_values(array_unique([...($state['known_ids']??[]),...$state['selection']])),-30);
        $card=['kind'=>'products','products'=>$products,'total'=>$result['total'],'applied_filters'=>$result['applied_filters'],'limitations'=>$result['limitations'],'limited'=>false,'pagination'=>['search_id'=>$id,'cursor'=>$next,'has_more'=>$hasMore],
            'note'=>$hasMore?'Порядок относится к этой порции товаров. «Показать ещё» загружает следующую порцию без обращения к ИИ.':''];
        $state['loaded_product_context']=$card;
        return $card;
    }
}
