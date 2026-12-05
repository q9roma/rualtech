<?php
namespace App\Admin\Ai;

/** Corroborate whole assertions, never detached numbers, labels or a bare yes/no. */
final class CatalogEvidenceConsensus {
    public static function rows(string $text):array {
        return self::assertions(app(CatalogSpecificationSchema::class)->lines($text),$text);
    }
    /** Extract complete labelled assertions from neutral table containers, not loose numbers.
     * Keep conditional/variant parent headings intact: dropping them would change the claim.
     */
    private static function assertions(array $rows,string $text):array {
        $result=$rows;
        $schema=app(CatalogSpecificationSchema::class);$rules=config('catalog-specifications.attributes');$axes=[];
        foreach($rows as $row){$key=$schema->key($row['label'],$rules);
            if(!in_array($key,['case_width','case_height','case_depth'],true))continue;
            $value=$schema->normalize($row['value'],$rules[$key],$row['label']);
            if($value!==null)$axes[$key][$value]=$row['quote'];
        }
        if(count($axes)===3 && !array_filter($axes,fn($values)=>count($values)!==1)){
            $values=[];$quotes=[];foreach(['case_width','case_height','case_depth'] as $key){$values[]=str_replace(' мм','',array_key_first($axes[$key]));$quotes[]=reset($axes[$key]);}
            $result[]=['label'=>'Габариты (Ш×В×Г)','value'=>implode(' × ',$values).' мм','quote'=>implode("\n",$quotes)];
        }
        foreach($rows as $row){
            if(!preg_match('/^(?:wireless|data rate|hardware(?: specifications| features)?|software specifications|specifications|technical parameters|беспроводная связь|характеристики|технические характеристики)$/iu',trim($row['label'])))continue;
            $parts=preg_split('/[ \t]{2,}/u',trim($row['value']));
            if(count($parts)<2)continue;
            $nested=[];$seen=[];
            foreach($parts as $part){
                if(!preg_match('/^([^:：]{2,100})[:：]\s*(\S[^:：]*)$/u',$part,$match)){$nested=[];break;}
                $label=trim($match[1]);$key=mb_strtolower($label);
                if(isset($seen[$key])){$nested=[];break;}
                $seen[$key]=true;
                // The quote is only this assertion, never its uncorroborated siblings.
                $nested[]=['label'=>$label,'value'=>trim($match[2]),'quote'=>$part];
            }
            $result=[...$result,...$nested];
        }
        // A labelled prose assertion can corroborate a table cell. Bare capacities,
        // headings and lists of variants are not assertions about the selected item.
        foreach(preg_split('/\R|(?<=[.!?])\s+(?=\p{Lu})/u',$text) as $line){
            if(str_contains($line,'|') || preg_match('/^\s*[-*#]|\b(?:not|without|optional|up to|if|supports|supporting)\b/iu',$line))continue;
            // Compact spec strings explicitly name the property through its unit
            // or label. Keep each literal fragment, not the unverified whole line.
            if(!preg_match('/до\s+\d|не\s|или|опцион|\d\s*[-–\/]\s*\d/iu',$line)){
                if(preg_match_all('/\bBluetooth\s+(?:(?:версии?|version)\s+)?([1-9]\.\d)(?!\d|\.\d)/iu',$line,$versions,PREG_SET_ORDER))
                    foreach($versions as $version)$result[]=['label'=>'Версия Bluetooth','value'=>$version[1],'quote'=>$version[0]];
                foreach([
                    ['/(?:\b\d{3,5}\s*RPM\b|\b\d{3,5}\s*об\/мин)/iu','Скорость вращения','/(\d+)/'],
                    ['/\b\d+(?:[.,]\d+)?\s*(?:MB|МБ)\s+(?:Buffer|буфер)\b/iu','Объём буфера','/(\d+(?:[.,]\d+)?)\s*(MB|МБ)/iu'],
                    ['/\b(?:Hard[ -]Drive|HDD|SSD)\s+\d+(?:[.,]\d+)?\s*(?:TB|GB)\b/iu','Объём накопителя','/(\d+(?:[.,]\d+)?)\s*(TB|GB)/iu'],
                ] as [$pattern,$label,$valuePattern])if(preg_match_all($pattern,$line,$fragments))foreach($fragments[0] as $fragment){
                    preg_match($valuePattern,$fragment,$value);
                    $result[]=['label'=>$label,'value'=>$value[1].' '.($value[2]??'RPM'),'quote'=>$fragment];
                }
            }
            if(preg_match_all('/\b(?:with|has|offers|provides)\s+(?:an?\s+)?(\d+(?:[.,]\d+)?)\s*(TB|GB|MB)\s+(?:storage\s+)?capacity\b/iu',$line,$matches,PREG_SET_ORDER))
                foreach($matches as $match)$result[]=['label'=>'Digital Storage Capacity','value'=>$match[1].' '.$match[2],'quote'=>$match[0]];
        }
        return $result;
    }
    public static function filter(array $contexts,string $sku):array {
        return self::analyze($contexts,$sku)['contexts'];
    }
    public static function analyze(array $contexts,string $sku):array {
        $schema=app(CatalogSpecificationSchema::class);$rules=config('catalog-specifications.attributes',[]);$claims=[];$bySource=[];$variants=[];$keys=[];$comparable=[];
        foreach($contexts as $i=>$context){
            $text=preg_replace('/!\[[^\]]*\]\([^)]*\)/u','',$context['excerpt']);
            $publisher=CatalogEvidencePolicy::publisher($context['url']);
            foreach(self::rows($text) as $row){
                $label=trim($row['label']," \t*#-:");$value=trim($row['value']," \t*");
                if(CatalogIdentity::matches($sku,$value)||preg_match('/^(?:sku|артикул|brand|бренд|manufacturer|производитель|модель|model)$/iu',$label))continue;
                $rule=$schema->rule($label,$rules);$normalized=$schema->normalize($value,$rule,$label);
                if($normalized===null)continue;
                $key=$schema->key($label,$rules);$claim=$key.'|'.mb_strtolower($normalized);
                $variants[$key][mb_strtolower($normalized)]=true;$keys[$claim]=$key;
                // Different literal phrasings (SATA / 6Gb/s SATA) are not proof of a
                // contradiction. Compare values only where the schema defines semantics.
                $comparable[$key]=$rule['type']!=='literal' || $key===$schema->key('Цвет',$rules);
                $claims[$claim][$publisher]=true;$bySource[$i][$claim]=$row['quote'];
            }
            foreach(preg_split('/\R/u',$text) as $line){
                $line=trim($line);
                if(mb_strlen($line)<15||mb_strlen($line)>1000||str_contains($line,'|')||str_contains($line,':')
                    ||preg_match('/^[-*#]|https?:|\]\(|^\d|^\s*(?:нет|есть|yes|no)\s*$/iu',$line))continue;
                $residual=trim(preg_replace(CatalogIdentity::pattern($sku),'',$line));
                // Repeated navigation/commerce prose is not a product assertion.
                if(!CatalogIdentity::matches($sku,$line)||mb_strlen($residual)<40||!preg_match('/[.!?]$/u',$line))continue;
                if(preg_match('/купить|заказ|цен[ауые]|оптов|отзыв|достав|корзин|buy|order|price|shipping|review/iu',$line))continue;
                $claim='sentence|'.mb_strtolower(preg_replace('/\s+/u',' ',$line));
                $claims[$claim][$publisher]=true;$bySource[$i][$claim]=$line;
            }
        }
        $result=[];$conflicts=[];$disputed=array_filter($variants,fn($values,$key)=>count($values)>1 && ($comparable[$key]??false),ARRAY_FILTER_USE_BOTH);
        foreach($contexts as $i=>$context){$kept=[];
            foreach($bySource[$i]??[] as $claim=>$quote){
                if(isset($disputed[$keys[$claim]??''])){$conflicts[$context['url']]=true;continue;}
                if(count($claims[$claim]??[])>=2)$kept[$quote]=true;
            }
            if($kept)$result[]=[...$context,'excerpt'=>implode("\n",array_keys($kept))];
        }
        return ['contexts'=>$result,'conflicting_sources'=>array_keys($conflicts)];
    }
}
