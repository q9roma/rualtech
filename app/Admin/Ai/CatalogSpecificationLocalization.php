<?php
namespace App\Admin\Ai;

/** Translate complete vocabulary items, never substrings of model/technology names. */
final class CatalogSpecificationLocalization {
    public function value(string $value,string $name=''):string {
        if(in_array($name,['Модель','Артикул','Технология','Сенсор','Стандарт','Интерфейс'],true))return $value;
        $words=config('catalog-specifications.value_translations',[]);
        foreach(array_values($words) as $translated){$words[mb_strtolower($translated)]=$translated;$words[str_replace('ё','е',mb_strtolower($translated))]=$translated;}
        $translate=fn(string $part)=>$words[mb_strtolower(trim($part))]??trim($part);
        if(isset($words[mb_strtolower($value)]))return $translate($value);
        // Preserve qualifiers and separators: Yes (Low / Med / High) is not just Yes.
        $parts=preg_split('/([(),;\/])/u',$value,-1,PREG_SPLIT_DELIM_CAPTURE);
        foreach($parts as &$part)if(!preg_match('/^[(),;\/]$/u',$part)){
            $part=preg_replace_callback('/^(\s*)(.*?)(\s*)$/us',fn($m)=>$m[1].$translate($m[2]).$m[3],$part);
        }
        return implode('',$parts);
    }
}
