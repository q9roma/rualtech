<?php
namespace App\Admin\Ai;

use Carbon\CarbonImmutable;

final class CatalogPriceDate
{
    public static function detect(string $name,string $path,?int $modified=null): ?array
    {
        $dates=[];
        preg_match_all('/(?<!\d)(20\d{2})[._-](\d{2})[._-](\d{2})(?!\d)/u',$name,$iso,PREG_SET_ORDER);
        foreach($iso as $m) if(checkdate((int)$m[2],(int)$m[3],(int)$m[1])) $dates[]="$m[1]-$m[2]-$m[3]";
        preg_match_all('/(?<!\d)(\d{2})[._-](\d{2})[._-](20\d{2})(?!\d)/u',$name,$ru,PREG_SET_ORDER);
        foreach($ru as $m) if(checkdate((int)$m[2],(int)$m[1],(int)$m[3])) $dates[]="$m[3]-$m[2]-$m[1]";
        $dates=array_values(array_unique($dates));
        if(count($dates)>1) return null;
        if(count($dates)===1) return self::valid($dates[0],'filename');
        $zip=new \ZipArchive;
        if($zip->open($path)===true) {
            try { $stat=$zip->statName('docProps/core.xml');
                if($stat && $stat['size']<65536) {
                    $xml=$zip->getFromName('docProps/core.xml');
                    if($xml && !str_contains(strtoupper($xml),'<!DOCTYPE')) {
                        $previous=libxml_use_internal_errors(true);
                        try { $root=simplexml_load_string($xml,\SimpleXMLElement::class,LIBXML_NONET);
                            foreach(['modified','created'] as $key) {
                                $nodes=$root!==false ? $root->xpath('//*[local-name()="'.$key.'"]') : [];
                                if($nodes && preg_match('/^(\d{4}-\d{2}-\d{2})T/',(string)$nodes[0],$m) && ($date=self::valid($m[1],'workbook_'.$key))) return $date;
                            }
                        } finally {libxml_clear_errors();libxml_use_internal_errors($previous);}
                    }
                }
            } finally {$zip->close();}
        }
        if($modified) { try {return self::valid(CarbonImmutable::createFromTimestampMs($modified,'Europe/Moscow')->toDateString(),'file_modified');} catch(\Throwable){} }
        return null;
    }
    private static function valid(string $date,string $source): ?array {
        try { $d=CarbonImmutable::createFromFormat('!Y-m-d',$date,'Europe/Moscow');
            return $d && $d->format('Y-m-d')===$date && $date<=(now('Europe/Moscow')->toDateString()) && $date>='2000-01-01' ? ['date'=>$date,'source'=>$source] : null;
        } catch(\Throwable) { return null; }
    }
}
