<?php
namespace App\Admin\Ai;
final class CatalogIdentity {
    public static function pattern(string $code):string {
        // Permit separator typography only; never remove model or regional suffixes.
        $parts=preg_split('/[\s_\-]+/u',trim($code));
        return '/(?<![\pL\pN-])'.implode('[\s_\-]+',array_map(fn($p)=>str_replace('\\/','[\\/_]',preg_quote($p,'/')),$parts)).'(?![\pL\pN-])/iu';
    }
    public static function matches(string $code,string $text):bool{return (bool)preg_match(self::pattern($code),$text);}
    public static function hasOtherVariants(string $sku,string $text):bool {
        if(!preg_match('/^([a-z]{1,6}(?:\d+-|[-_])?)\d/i',$sku,$prefix))return false;
        // URL slugs are not model assertions: /M2PRO/ may label "M2 PRO".
        // Preserve visible link text so an actually named rival still conflicts.
        $text=preg_replace('/\[([^\]\r\n]*)\]\(https?:\/\/[^\s)]+\)/u','$1',$text);
        $text=preg_replace('/https?:\/\/[^\s<>]+/u','',$text);
        // A multi-part SKU (RZ700D BK) is one identifier, not a rival RZ700D.
        $text=preg_replace(self::pattern($sku),'',$text);
        $base=preg_split('/\s+/u',trim($sku))[0];
        // Manufacturer part numbers are a separate identifier namespace.
        $text=preg_replace('/^\s*\|?\s*(?:P\/N|Part Number)\s*(?:\||:)\s*[^|\r\n]+\|?\s*$/imu','',$text);
        preg_match_all('/(?<![\pL\pN])'.preg_quote($prefix[1],'/').'\d[a-z0-9.\/-]*/iu',$text,$codes);
        foreach($codes[0] as $code)if(strcasecmp(rtrim($code,'.'),$base)!==0)return true;
        return false;
    }
    // Keep only independently readable lines; never guess columns of flattened tables.
    public static function isolate(string $sku,string $text):string {
        $lines=preg_split('/\R/u',$text);$kept=[];$skipTable=false;
        foreach($lines as $line){
            $table=str_starts_with(trim($line),'|');
            if(!$table)$skipTable=false;
            if(self::hasOtherVariants($sku,$line)){if($table)$skipTable=true;continue;}
            if(!$skipTable)$kept[]=$line;
        }
        $clean=trim(implode("\n",$kept));
        return self::matches($sku,$clean)?$clean:'';
    }
}
