<?php
namespace App\Admin\Search;

use App\Admin\CatalogPresence;
use App\Models\Product;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\{Gate, Validator};

/** Only validated domain filters enter this service. No model-supplied SQL. */
final class CatalogProductQuery
{
    public const PRESENCE = ['any','own_present','own_missing','supplier_present','supplier_missing','supplier_only','effective_present','effective_missing'];
    public const SORTS = ['id','name','brand','sku','category','catalog_category_id','source_category','stock_free','stock_transit','slug','availability','price','is_active','created_at','updated_at'];

    public function normalize(array $input): array
    {
        $rules = ['query'=>'nullable|string|max:200','without_description'=>'sometimes|boolean',
            'description_presence'=>'sometimes|in:'.implode(',', self::PRESENCE), 'brand'=>'nullable|string|max:255',
            'category'=>'nullable|string|max:255','category_id'=>'nullable|integer|min:1','is_active'=>'sometimes|boolean',
            'source'=>'nullable|in:'.implode(',',array_keys(CatalogPresence::SOURCES)), 'current_price'=>'nullable|in:present,absent',
            'price_min'=>'nullable|numeric|min:0','price_max'=>'nullable|numeric|min:0', 'currency'=>'nullable|string|size:3',
            'sort'=>'sometimes|in:'.implode(',',self::SORTS),'direction'=>'sometimes|in:asc,desc',
            'limit'=>'sometimes|integer|min:1|max:100'];
        $data = Validator::make(['filters'=>$input], ['filters'=>'array:'.implode(',',array_keys($rules)), ...array_combine(array_map(fn($k)=>'filters.'.$k,array_keys($rules)), array_values($rules))])->validate()['filters'];
        if (isset($data['price_min']) || isset($data['price_max'])) {
            Validator::make($data,['currency'=>'required|string|size:3','price_max'=>isset($data['price_min'])?'nullable|numeric|gte:price_min':'nullable|numeric'])->validate();
        }
        $data['description_presence'] ??= !empty($data['without_description']) ? 'own_missing' : 'any';
        unset($data['without_description']);
        return array_filter($data,fn($v)=>$v!==null && $v!=='') + ['sort'=>'id','direction'=>'asc','limit'=>5];
    }

    public function base(array $filters): Builder
    {
        Gate::authorize('viewAny',Product::class);
        $q = Product::query();
        if (!empty($filters['query'])) $q->search($filters['query']);
        foreach (['brand','category','is_active','currency'] as $key) if (isset($filters[$key])) $q->where($key,$filters[$key]);
        if (isset($filters['category_id'])) $q->where('catalog_category_id',$filters['category_id']);
        if (isset($filters['price_min'])) $q->where('price','>=',$filters['price_min']);
        if (isset($filters['price_max'])) $q->where('price','<=',$filters['price_max']);
        if (isset($filters['source'])) CatalogPresence::source($q,$filters['source']);
        if (isset($filters['current_price'])) {
            $source = in_array($filters['source']??'', ['supplier-price-32','altech-price']) ? $filters['source'] : 'supplier-price-32';
            $current = CatalogPresence::current($source);
            CatalogPresence::apply($q,$source,$filters['current_price'],$current);
        }
        return $q;
    }

    public function matches(Product $p,array $filters): bool
    {
        if (!Gate::allows('view',$p)) return false;
        $presence=$filters['description_presence']??'any';
        if ($presence!=='any') {
            $own=CatalogText::normalize($p->description)!=='';
            $supplier=in_array($presence,['own_present','own_missing'])?false:CatalogText::forProduct($p)['supplier']!=='';
            if (!match($presence) {
                'own_present'=>$own,'own_missing'=>!$own,'supplier_present'=>$supplier,'supplier_missing'=>!$supplier,
                'supplier_only'=>!$own && $supplier,'effective_present'=>$own||$supplier,'effective_missing'=>!$own&&!$supplier,
            }) return false;
        }
        return true;
    }

    /** Freeze eligible IDs/order; recheck permissions and predicates on every page. */
    public function ids(array $filters, ?Builder $query=null): array
    {
        $query ??= $this->base($filters);
        $ids=[];
        foreach ($query->reorder()->orderBy($filters['sort']??'id',$filters['direction']??'asc')->orderBy('id')->cursor() as $p) {
            if ($this->matches($p,$filters)) $ids[]=$p->id;
        }
        return $ids;
    }

    public function page(array $filters,array $ids,int $offset,int $limit): array
    {
        Gate::authorize('viewAny',Product::class);
        $allowed=array_flip($this->ids($filters,$this->base($filters)->whereIn('id',$ids)));
        $products=[];$next=$offset;
        for ($i=$offset;$i<count($ids);$i++) {
            if (!isset($allowed[$ids[$i]])) {$next=$i+1;continue;}
            if (count($products)===$limit) break;
            $p=Product::find($ids[$i]);
            if ($p && Gate::allows('view',$p)) $products[]=$p;
            $next=$i+1;
        }
        return ['products'=>$products,'total'=>count($allowed),'cursor'=>$next,'has_more'=>$next<count($ids),
            'applied_filters'=>$filters,'limitations'=>$this->limitations($filters)];
    }

    public function limitations(array $filters): array
    {
        $notes=['Зафиксированы ID и порядок. Изменённые или недоступные карточки исключаются; новые товары требуют нового поиска.'];
        if(isset($filters['current_price'])) {
            $source=in_array($filters['source']??'',['supplier-price-32','altech-price'])?$filters['source']:'supplier-price-32';
            if(!CatalogPresence::current($source)['upload'])$notes[]='Актуальный полный прайс недоступен. Пустая выдача не означает отсутствие товаров.';
        }
        return $notes;
    }
}
