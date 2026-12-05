<?php
namespace App\Admin\Ai;

use App\Models\{Product,CatalogConversation};

/** Read-only snapshots for editorial review. Admission here never means verified evidence. */
final class CatalogSpecificationCandidates
{
    public function collect(Product $product,array $state,array $drafts,?array $origin):array
    {
        CatalogResearchProgress::restore($product,$state);
        $sources=[];
        $contexts=!empty($origin['draft_token']) ? ($drafts[$origin['draft_token']]['generation_facts']['unverified_context']??[]) : [];
        if(!$origin)foreach($state['research_candidates']??[] as $candidate){
            if(($candidate['product_id']??null)!==$product->id)continue;
            $contexts[]=['url'=>$candidate['url']??'','excerpt'=>$candidate['text']??$candidate['snippet']??'','title'=>$candidate['title']??''];
        }
        foreach($contexts as $context){
            $url=$context['url']??'';$text=trim($context['excerpt']??'');
            if(!CatalogSupplierContext::safeUrl($url)||$text===''||mb_strlen($text)>12000)continue;
            $receipt=null;
            foreach($state['research_candidates']??[] as $candidate)if(($candidate['url']??'')===$url && ($candidate['product_id']??null)===$product->id){$receipt=$candidate;break;}
            // Exact identifier in the saved material or URL, and no competing variant.
            // A title alone is not enough to attribute arbitrary search-result prose.
            if(trim((string)$product->sku)==='' || !CatalogIdentity::matches((string)$product->sku,$text.' '.rawurldecode($url)) || $this->otherVariant((string)$product->sku,$text))continue;
            $read=!empty($receipt['fetched_at']) && !empty($receipt['text']) && str_contains($receipt['text'],$text);
            $id='candidate_'.hash('sha256',$url);
            $sources[$id]=['knowledge_id'=>$id,'url'=>$url,'title'=>$context['title']??$receipt['title']??$url,'text'=>$text,
                'scope'=>'exact_product','verification'=>'unverified','source_kind'=>$read?'read_page':'search_excerpt',
                'fetched_at'=>$read?$receipt['fetched_at']:null,
                ...array_intersect_key($receipt??[],array_flip(['search_provider','search_providers']))];
        }
        foreach(app(CatalogSupplierContext::class)->forProduct($product) as $material)foreach($material['materials'] as $field){
            $id='supplier_'.$material['provenance']['row_id'].'_'.hash('sha256',$field['field']);
            $sources[$id]=['knowledge_id'=>$id,'url'=>'','title'=>'Поставщик · '.$field['field'],'text'=>$field['text'],
                'scope'=>'exact_product','verification'=>'unverified','source_kind'=>'supplier',
                'fetched_at'=>$material['provenance']['updated_at'],'provenance'=>$material['provenance']];
        }
        return array_slice($sources,0,10,true);
    }

    private function otherVariant(string $sku,string $text):bool
    {
        if(CatalogIdentity::hasOtherVariants($sku,$text))return true;
        // Numeric manufacturer SKUs are not covered by CatalogIdentity's letter prefix rule.
        if(preg_match('/^(\d+[-_])(\d+)$/',$sku,$parts)){
            preg_match_all('/(?<![\pL\pN])'.preg_quote($parts[1],'/').'\d{'.strlen($parts[2]).'}(?!\d)/u',$text,$matches);
            foreach($matches[0] as $code)if($code!==$sku)return true;
        }
        return false;
    }

    /** Re-read the same draft's materials; never promote them to the confirmed registry. */
    public function current(Product $product,array $payload):array
    {
        $snapshots=$payload['candidate_sources']??[];
        if(!$snapshots)return [];
        $origin=$payload['candidate_origin']??null;
        if($origin){
            $conversation=CatalogConversation::where('user_id',auth()->id())->find($origin['conversation_id']);
            if(!$conversation)return [];
            return array_intersect_key($this->collect($product,$conversation->state??[],$conversation->drafts??[],!empty($origin['draft_token']) ? $origin : null),$snapshots);
        }
        // Direct tool calls may have no persisted conversation. Their immutable snapshots
        // are authenticated by the row seal. Supplier material is still checked live.
        $current=$this->collect($product,[],[],null);
        return array_intersect_key(array_replace(array_filter($snapshots,fn($s)=>$s['source_kind']!=='supplier'),$current),$snapshots);
    }

    public function decorate(array $rows,array $sources):array
    {
        $byId=collect($sources)->keyBy('knowledge_id');
        foreach($rows as &$row){
            $confirmed=false;
            foreach($row['evidence'] as &$proof){
                $source=$byId->get($proof['source_id']);
                $proof['verification']=$source['verification']??'confirmed';
                $proof['source_kind']=$source['source_kind']??'verified_registry';
                foreach(['search_provider','search_providers'] as $key)if(isset($source[$key]))$proof[$key]=$source[$key];
                if(isset($source['provenance']))$proof['provenance']=$source['provenance'];
                $confirmed=$confirmed||$proof['verification']==='confirmed';
            }unset($proof);
            $row['verification']=$confirmed?'confirmed':'unverified';
            $row['source_verification']=$row['verification'];
            $row['requires_manual_acceptance']=!$confirmed;
        }unset($row);
        return $rows;
    }

    public static function commercial(string $label,string $value=''):bool
    {
        return (bool)preg_match('/ндс|наличи|самовывоз|передача в тк|достав|склад|цена|цене|стоимост|руб|₽|отзыв|рейтинг|гаранти|бонус|корзин|заказ|купить|shipping|price|warranty/iu',$label.' '.$value);
    }

    /** Footnotes and URL fragments are not product properties, even in an official PDF. */
    public static function nonSpecification(string $label,string $value):bool
    {
        return (bool)preg_match('/https?\b|www\.|\/\//iu',$label.' '.$value)
            || (bool)preg_match('/^(?:примечани[ея]|notes?|сноски|источники|узнать больше|подробнее)(?:\b|:)/iu',trim($label))
            || (bool)preg_match('/^(?:\d+[.)]|[&*])\s/u',trim($label));
    }

    /** Extra explicit blocks in unverified pages; quotations always remain original. */
    public function lines(string $text, ?Product $product=null):array
    {
        $anchor=null;
        if($product){
            // Product-list link text is an explicit local subject. Do not guess table columns.
            $blocks=[];
            if(preg_match_all('/\[([^\]\n]+)\]\(https?:\/\/[^)]+\)/u',$text,$links,PREG_SET_ORDER))foreach($links as $link)
                if(!str_contains($link[1],'http') && CatalogIdentity::matches((string)$product->sku,$link[1]) && !CatalogIdentity::hasOtherVariants((string)$product->sku,$link[1]))$blocks[]=$link[1];
            if(count($blocks)===1)$text=$anchor=$blocks[0];
            elseif(CatalogIdentity::hasOtherVariants((string)$product->sku,$text))return [];
        }
        $rows=CatalogEvidenceConsensus::rows($text);
        $labels='Микрофон|Динамик|Пульт ДУ|Число мегапикселей матрицы|Фокусировка|Разрешение \(видео\)|Максимальная частота кадров|Функция слежения за лицом|Крепление|Тип матрицы';
        if(preg_match_all('/(?:^|\n)('.$labels.')\s*\n+([^\r\n]{1,200})/iu',$text,$matches,PREG_SET_ORDER))foreach($matches as $m)$rows[]=['label'=>$m[1]==='Тип матрицы'?'Тип сенсора':$m[1],'value'=>trim($m[2]),'quote'=>ltrim($m[0],"\r\n")];
        // Small explicit prose grammar for saved supplier/search material; no inferred facts.
        $patterns=[
            ['Формат видео','/Full\s*HD\s*\(1080p\)/iu'],
            ['Шумоподавление микрофона','/микрофон\s+с\s+шумоподавлением/iu'],
            ['Коррекция освещенности','/автоматическ\w*\s+коррекци[яи]\s+освещенности/iu'],
        ];
        foreach($patterns as [$name,$pattern])if(preg_match($pattern,$text,$m))$rows[]=['label'=>$name,'value'=>$m[0],'quote'=>$m[0]];
        // Narrow explicit prose patterns. Each candidate retains its exact contiguous quote.
        $patterns=[
            ['Число отсеков','/(\d+)-отсечное/iu',fn($m)=>$m[1]],
            ['Число отсеков','/(?:Оснащен\s+)?(\d+)\s+отсе(?:ка|ками|ков)(?!\s+с\s+использованием)/iu',fn($m)=>$m[1]],
            ['Высота в стойке','/\b(\d+U)\s+хранилище/iu',fn($m)=>$m[1]],
            ['Максимальный объём оперативной памяти','/возможностью\s+расширения\s+до\s+(\d+\s+ГБ)\s+памяти/iu',fn($m)=>preg_replace('/\s+/u',' ',$m[1])],
            ['Максимальное число отсеков с расширением','/Поддерживает\s+до\s+(\d+)\s+отсеков\s+для\s+дисков\s+(с\s+использованием\s+двух\s+RX[\w+\/]+)/iu',fn($m)=>$m[1].' ('.preg_replace('/\s+/u',' ',$m[2]).')'],
            ['Поддерживаемая файловая система','/Поддержка\s+файловой\s+системы\s+(Btrfs)/iu',fn($m)=>$m[1]],
            ['Скорость чтения','/Скорость\s+чтения\s+(более\s+\d+\s+Мбит\/с)/iu',fn($m)=>$m[1]],
            ['Уровень шума','/(?:Низкий\s+)?уровень\s+шума\s+(\d+(?:[.,]\d+)?\s+дБ)/iu',fn($m)=>$m[1]],
        ];
        foreach($patterns as [$name,$pattern,$value])if(preg_match($pattern,$text,$m)){
            // An expanded count must never masquerade as the base count.
            if($name==='Число отсеков' && preg_match('/(?:до|более)\s+$/iu',substr($text,0,strpos($text,$m[0]))))continue;
            $rows[]=['label'=>$name,'value'=>$value($m),'quote'=>$anchor??$m[0], 'condition'=>str_contains($name,'с расширением')?preg_replace('/\s+/u',' ',$m[2]):null];
        }
        if($anchor)foreach($rows as &$row)$row['quote']=$anchor;
        unset($row);
        return array_values(array_filter($rows,fn($r)=>!self::commercial($r['label'],$r['value'])&&!self::nonSpecification($r['label'],$r['value'])));
    }
}
