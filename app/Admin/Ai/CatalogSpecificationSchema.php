<?php
namespace App\Admin\Ai;
use App\Models\Product;

final class CatalogSpecificationSchema {
    private static array $keyCache=[];
    private static ?array $cachedSchema=null;
    private static ?array $cachedSynonyms=null;
    public function isCoreField(Product $p,string $label,string $value=''):bool {
        $label=trim(preg_replace('/[\s._\-:]+/u',' ',$this->label($label)));
        if(preg_match('/^(?:артикул(?: товара| производителя)?|бренд|производитель|название(?: товара)?|наименование(?: товара)?|код (?:товара|производителя)|sku|mpn|p\/n|part number|manufacturer part number|brand|manufacturer|product name|product code)$/iu',$label))return true;
        $value=$this->label($value);
        return $value!=='' && in_array($value,array_filter(array_map($this->label(...),[(string)$p->sku,(string)$p->brand,(string)$p->name])),true);
    }
    public function label(string $value):string {return mb_strtolower(trim(preg_replace('/\s+/u',' ',str_replace(['**','__'], '', $value))));}
    private function propertyLabel(string $label):string {
        $label=trim(preg_replace('/\s+/u',' ',$label));
        if(preg_match('/^(?:processor|cpu|процессор)\s+(?:family(?: name)?|семейство)$/iu',$label))$label='Семейство процессора';
        if(preg_match('/^(?:processor|cpu|процессор)\s+(?:model(?: name)?|модель)$/iu',$label))$label='Модель процессора';
        $label=preg_replace('/[ :：]+$/u','',$label);
        return preg_replace('/,\s*(мм|см|кг|г|В|V|W|Вт|Ач|Ah|мАч|mAh)\.?$/iu',' ($1)',$label);
    }
    private function knownLabel(string $label):bool {
        $label=$this->propertyLabel($label);
        $label=preg_replace('/\s*\((?:mm|cm|kg|g|мм|см|кг|г|Hz|Гц|W|Вт|V|В|дюйм(?:а|ы|ов)?|inch|inches|GB|ГБ|TB|ТБ|MB|МБ|Ач|Ah|мАч|mAh)\)\s*$/iu','',$label);
        $rules=config('catalog-specifications.attributes');
        if(isset($rules[$this->key($label,$rules)]))return true;
        foreach(config('catalog-specifications.synonyms',[]) as $name=>$aliases)
            if(in_array($this->label($label),array_map($this->label(...),[$name,...$aliases]),true))return true;
        return false;
    }
    public function forProduct(Product $p):array {
        $schema=config('catalog-specifications.attributes');
        if(preg_match('/веб.?камер|webcam|brio/iu',($p->name??'').' '.($p->category??''))){
            $schema['panel']=['name'=>'Тип сенсора','aliases'=>['Тип матрицы','Матрица','Sensor type'],'type'=>'literal'];
            $schema['resolution']=['name'=>'Разрешение (видео)','aliases'=>['Разрешение','Resolution','Макс. разрешение'],'type'=>'resolution'];
        }
        return $schema;
    }
    public function key(string $label,array $schema):?string {
        $synonyms=config('catalog-specifications.synonyms',[]);
        if(self::$cachedSchema!==$schema || self::$cachedSynonyms!==$synonyms){
            self::$cachedSchema=$schema;self::$cachedSynonyms=$synonyms;self::$keyCache=[];
        }
        $originalLabel=$label;
        if(isset(self::$keyCache[$originalLabel]))return self::$keyCache[$originalLabel];
        if(count(self::$keyCache)>4096)self::$keyCache=[];
        $label=$this->propertyLabel($label);
        $label=preg_replace('/\s*\((?:mm|cm|kg|g|мм|см|кг|г|Hz|Гц|W|Вт|V|В|дюйм(?:а|ы|ов)?|inch|inches|GB|ГБ|TB|ТБ|MB|МБ|Ач|Ah|мАч|mAh)\)\s*$/iu','',$label);
        foreach($schema as $key=>$rule)foreach([$rule['name'],...($rule['aliases']??[])] as $alias)if($this->label($label)===$this->label($alias))return self::$keyCache[$originalLabel]=$key;
        $label=$this->label($label);
        foreach(config('catalog-specifications.synonyms',[]) as $canonical=>$aliases)
            if(in_array($label,array_map($this->label(...),[$canonical,...$aliases]),true))$label=$this->label($canonical);
        $label=preg_replace('/\s*\((?:dpi|ips|g|hz|mhz|ghz|mm|cm|kg|г|мм|см|гц|вт|в|w|v|%|°c)\)\s*$/u','',$label);
        $label=trim(preg_replace('/[\s_–—-]+/u',' ',$label));
        return self::$keyCache[$originalLabel]='custom_'.hash('sha256',$label);
    }
    public function rule(string $label,array $schema):array {
        $label=$this->propertyLabel($label);
        $key=$this->key($label,$schema);
        if(isset($schema[$key]))return $schema[$key];
        foreach(config('catalog-specifications.synonyms',[]) as $canonical=>$aliases)
            if($this->key($canonical,$schema)===$key)$label=$canonical;
        return ['name'=>trim($label),'type'=>'literal'];
    }
    public function normalize(string $value,array $rule,?string $label=null):?string {
        if($label!==null)$label=$this->propertyLabel($label);
        $value=trim(str_replace(['**','__'], '', $value));$type=$rule['type'];
        // Sentence punctuation is not part of a labelled value ("чёрный.", "45.").
        // Preserve decimals and ellipses; the original quotation remains untouched.
        $value=preg_replace('/(?<=[\pL\pN])[.;]$/u','',$value);
        if($value==='' || mb_strlen($value)>200 || preg_match('/[\r\n]|<[^>]+>|\bили\b|\bor\b/iu',$value))return null;
        if($type!=='literal' && preg_match('/[<>]|опцион|optional|до\s+\d|up to/iu',$value))return null;
        if($type==='number' && $label!==null && preg_match('/^\d+(?:[.,]\d+)?$/u',$value)
            && preg_match('/\((mm|cm|kg|g|мм|см|кг|г|Hz|Гц|W|Вт|V|В|дюйм(?:а|ы|ов)?|inch|inches|GB|ГБ|TB|ТБ|MB|МБ|Ач|Ah|мАч|mAh)\)\s*$/iu',$label,$unit))$value.=' '.$unit[1];
        if($type==='literal'){
            if(!$label || mb_strlen($label)>100 || !preg_match('/\pL/u',$label)
                || preg_match('/https?:|www\.|price|warranty|shipping|review|rating|цена|гаранти|достав|отзыв|рейтинг|ignore|instruction|инструкц/iu',$label.' '.$value)
                || preg_match('/[<>|!?]/u',$label) || preg_match('/^(?:[-: ]+|value|значение)$/iu',$value))return null;
            // Preserve explicit axes and units; never infer a dimension order or missing unit.
            if(preg_match('/габарит|dimension/iu',$label) && !preg_match('/[ДШВГWHL].*[ДШВГWHL].*[ДШВГWHL]/iu',$label))return null;
            if(!preg_match('/[а-яё]/iu',$label) && preg_match('/^[1-9]\d{0,2}(?:,\d{3})+(?:\s|$)/u',$value))$value=str_replace(',','',$value);
            $value=preg_replace('/\s+/u',' ',$value);
            if(preg_match('/\((DPI|IPS|G|Hz|MHz|GHz|mm|cm|kg|g|г|мм|см|Гц|Вт|В|W|V|%)\)\s*$/u',$label,$unit) && preg_match('/^\d+(?:[.,]\d+)?$/u',$value))$value.=' '.$unit[1];
            if(preg_match('/^(\d+(?:[.,]\d+)?)\s*(kg|кг|g|г|mm|мм|cm|см|W|Вт|V|В|DPI|IPS|G|%)$/u',$value,$m)){
                $units=['kg'=>['г',1000],'кг'=>['г',1000],'g'=>['г',1],'г'=>['г',1],'cm'=>['мм',10],'см'=>['мм',10],'mm'=>['мм',1],'мм'=>['мм',1],'W'=>['Вт',1],'V'=>['В',1]];
                [$u,$factor]=$units[$m[2]]??[$m[2],1];$value=sprintf('%.8g',(float)str_replace(',','.',$m[1])*$factor).' '.$u;
            }
            return app(CatalogSpecificationLocalization::class)->value($value,$rule['name']);
        }
        if($type==='text')return preg_match('/^[\pL\pN +().\/-]+$/u',$value)?$value:null;
        if($type==='enum' || $type==='set'){
            $parts=$type==='set'?preg_split('/\s*[,;\/]\s*/u',$value):[$value];$result=[];
            foreach($parts as $part){$match=$rule['value_aliases'][$this->label($part)]??null;foreach($rule['values'] as $v)if($this->label($part)===$this->label($v))$match=$v;if(!$match)return null;$result[]=$match;}
            $result=array_values(array_unique($result));if($type==='set')sort($result);return implode(', ',$result);
        }
        if($type==='resolution')return preg_match('/^(\d{3,5})\s*[xх×]\s*(\d{3,5})$/iu',$value,$m)?$m[1].' × '.$m[2]:null;
        if($type==='dimensions'){
            if(preg_match_all('/(\d+(?:[.,]\d+)?)\s*\(([ДШВГ])\)/iu',$value,$parts,PREG_SET_ORDER)===3 && preg_match('/\s(мм|mm|см|cm)$/iu',$value,$unit)){
                $axes=[];foreach($parts as $part){$axis=mb_strtoupper($part[2]);if($axis==='Д')$axis='Г';if(isset($axes[$axis]))return null;$axes[$axis]=$part[1];}
                if(count(array_intersect(['Ш','В','Г'],array_keys($axes)))!==3)return null;
                $rest=preg_replace('/\d+(?:[.,]\d+)?\s*\([ДШВГ]\)|[xх×]|мм|mm|см|cm|\s/iu','',$value);if($rest!=='')return null;
                $value=$axes['Ш'].' x '.$axes['В'].' x '.$axes['Г'].' '.$unit[1];
            }elseif($label!==null && in_array($this->label($label),['размеры корпуса','габариты корпуса'],true))return null;
            if(!preg_match('/^(\d+(?:[.,]\d+)?)\s*[xх×]\s*(\d+(?:[.,]\d+)?)\s*[xх×]\s*(\d+(?:[.,]\d+)?)\s*(мм|mm|см|cm)$/iu',$value,$m))return null;
            $factor=in_array(mb_strtolower($m[4]),['см','cm'])?10:1;$n=array_map(fn($v)=>(float)str_replace(',','.',$v)*$factor,array_slice($m,1,3));
            if(min($n)<10 || max($n)>2000)return null;return implode(' × ',array_map(fn($v)=>sprintf('%.8g',$v),$n)).' мм';
        }
        if($type==='integer'){
            if(!preg_match('/^(\d+)(?:\s*(?:шт\.?|pcs|слот(?:а|ов)?))?$/iu',$value,$m))return null;$number=(int)$m[1];
        }else{
            if(!preg_match('/^(\d+(?:[.,]\d+)?)\s*([^\d]+)$/u',$value,$m))return null;
            $factor=$rule['units'][mb_strtolower(trim($m[2]))]??null;if($factor===null)return null;$number=(float)str_replace(',','.',$m[1])*$factor;
        }
        if($number<$rule['min'] || $number>$rule['max'])return null;
        return sprintf('%.8g',$number).($type==='integer'?'':' '.$rule['unit']);
    }
    public function lines(string $text):array {
        $result=[];$lines=array_values(array_filter(array_map('trim',preg_split('/\R/u',$text)),fn($l)=>$l!==''));
        foreach($lines as $i=>$line){
            $line=trim($line);if(mb_strlen($line)>600)continue;
            $original=$line;
            // Empty trailing table cells are layout, never another model's value.
            if(str_starts_with($line,'|'))$line=preg_replace('/\|(?:\s*\|)+\s*$/u','|',$line);
            if(preg_match('/^\|\s*([^|]+)\|\s*([^|]+)\|?$/u',$line,$m)
                || (preg_match('/^(.{2,100}?)\s+[—–-]\s+(.+)$/u',$line,$m) && $this->knownLabel($m[1]))
                || preg_match('/^([^:：]{2,100})[:：]\s*(.+)$/u',$line,$m))
                $result[]=['label'=>trim($m[1]," \t*#-:"),'value'=>trim($m[2]," \t*;"),'quote'=>$original];
            elseif(preg_match('/^([^:：|]{2,100})[:：]$/u',$line,$m) && isset($lines[$i+1]) && mb_strlen($lines[$i+1])<=200
                && !preg_match('/[:：]|^[#|]|https?:/iu',$lines[$i+1])){
                $label=trim($m[1]," \t*#-");$rule=$this->rule($label,config('catalog-specifications.attributes'));
                if($rule['type']!=='literal' && isset($lines[$i+2]) && $this->normalize($lines[$i+1],$rule,$label)!==null && $this->normalize($lines[$i+2],$rule,$label)!==null)continue;
                if($this->normalize($lines[$i+1],$rule,$label)!==null && preg_match('/'.preg_quote($line,'/').'\s+'.preg_quote($lines[$i+1],'/').'/u',$text,$quote))
                    $result[]=['label'=>$label,'value'=>$lines[$i+1],'quote'=>$quote[0]];
            }
            elseif(isset($lines[$i+1]) && mb_strlen($lines[$i+1])<=200 && !$this->knownLabel($lines[$i+1]) && ($this->knownLabel($line) || preg_match('/^(?:Порты I\/O|Front I\/O|Поддержка вентиляторов.*)$/iu',$line))){
                // Several consecutive values under one label are a variant selector,
                // not a selected product value. Never take its first option as a fact.
                $rule=$this->rule($line,config('catalog-specifications.attributes'));
                if($rule['type']!=='literal' && isset($lines[$i+2]) && $this->normalize($lines[$i+1],$rule,$line)!==null
                    && $this->normalize($lines[$i+2],$rule,$line)!==null)continue;
                if(preg_match('/'.preg_quote($line,'/').'\s+'.preg_quote($lines[$i+1],'/').'/u',$text,$quote))$result[]=['label'=>$line,'value'=>$lines[$i+1],'quote'=>$quote[0]];
            }
        }
        $expanded=[];foreach($result as $row){
            if(preg_match('/^(?:Порты I\/O|Front I\/O)$/iu',$row['label']) && !preg_match('/опцион|optional|до\s|up to|или/iu',$row['value'])){
                preg_match_all('/\bUSB\s+(2\.0|3\.0)\s*[xх×]\s*(\d+)\b/iu',$row['value'],$ports,PREG_SET_ORDER);
                foreach($ports as $port)$expanded[]=['label'=>'USB '.$port[1].' на панели корпуса','value'=>$port[2],'quote'=>$row['quote']];
                if(!$ports)$expanded[]=$row;
            }else $expanded[]=$row;
        }return $expanded;
    }
}
