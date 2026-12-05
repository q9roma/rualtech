<?php
namespace App\Admin\Ai;

final class CatalogEvidenceTable {
    /** Product catalogues often put each variant in its own heading, not a table. */
    public static function section(string $text,string $sku):string {
        // Repeated model headings on a single-product page are not variant
        // boundaries; choosing one used to discard the following specification table.
        if(!CatalogIdentity::hasOtherVariants($sku,$text))return $text;
        $lines=preg_split('/\R/u',$text);$sections=[];
        foreach($lines as $index=>$line){
            if(!preg_match('/^\s*(#{1,6})\s+(.+)$/u',$line,$heading)||!CatalogIdentity::matches($sku,$heading[2])||CatalogIdentity::hasOtherVariants($sku,$heading[2]))continue;
            $level=strlen($heading[1]);$end=$index+1;
            while($end<count($lines)){
                if(preg_match('/^\s*(#{1,6})\s+/u',$lines[$end],$next)&&strlen($next[1])<=$level)break;
                $end++;
            }
            $section=implode("\n",array_slice($lines,$index,$end-$index));
            if(!CatalogIdentity::hasOtherVariants($sku,$section))$sections[]=$section;
        }
        if(!$sections)return $text;
        usort($sections,fn($a,$b)=>strlen($b)<=>strlen($a));
        return $sections[0];
    }
    /** Project a multi-model Markdown table onto the uniquely identified SKU column. */
    public static function select(string $text,string $sku):string {
        return preg_replace_callback('/(?:^[ \t]*\|[^\r\n]*\|[ \t]*(?:\R|$)){2,}/m',function($match)use($sku){
            $lines=preg_split('/\R/u',trim($match[0]));$rows=array_map(fn($line)=>array_map('trim',explode('|',trim($line," \t|"))),$lines);
            $columns=[];$width=null;
            foreach($rows as $cells){
                if(count($cells)<3)continue;
                foreach(array_slice($cells,1,null,true) as $index=>$cell)if(CatalogIdentity::matches($sku,$cell)){$columns[$index]=true;$width=count($cells);}
            }
            if(count($columns)!==1)return $match[0];
            $column=array_key_first($columns);$selected=[];
            foreach($rows as $cells){
                if(count($cells)!==$width || preg_match('/^[-: ]+$/',$cells[0]))continue;
                $value=$cells[$column];
                if(CatalogIdentity::hasOtherVariants($sku,$value))continue;
                $selected[]='| '.$cells[0].' | '.$value.' |';
            }
            return implode("\n",$selected)."\n";
        },$text);
    }
}
