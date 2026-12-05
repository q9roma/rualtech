<?php
namespace App\Admin\Ai;

final class CatalogPdfTable {
    public static function text(string $bytes,string $sku):string {
        $pdf=(new \Smalot\PdfParser\Parser())->parseContent($bytes);$out=[];
        foreach(array_slice($pdf->getPages(),0,8) as $page){
            CatalogExecution::checkpoint();
            $text=self::fromPositions($page->getDataTm(),$sku);if($text!=='')$out[]=$text;
        }
        return implode("\n",$out);
    }
    public static function fromPositions(array $items,string $sku):string {
        $rows=[];
        foreach($items as $item){
            [$matrix,$text]=$item;$text=preg_replace('/\s+/u',' ',$text);
            if($text===''||!isset($matrix[4],$matrix[5]))continue;
            $y=(float)$matrix[5];$key=null;
            foreach(array_keys($rows) as $existing)if(abs((float)$existing-$y)<1.5){$key=$existing;break;}
            $key??=(string)$y;$rows[$key][]=['x'=>(float)$matrix[4],'text'=>$text];
        }
        $columns=[];$selected=null;
        foreach($rows as &$row){usort($row,fn($a,$b)=>$a['x']<=>$b['x']);
            $cells=[];$previous=null;
            foreach($row as $piece){
                if($previous===null||$piece['x']-$previous['x']>max(10,mb_strlen($previous['text'])*4+6))$cells[]=$piece;
                else {$last=array_key_last($cells);$cells[$last]['text'].=(mb_strlen($previous['text'])>1?' ':'').$piece['text'];}
                $previous=$piece;
            }
            $row=array_values(array_filter(array_map(fn($c)=>['x'=>$c['x'],'text'=>trim($c['text'])],$cells),fn($c)=>$c['text']!==''));
            foreach($row as $i=>$cell)if(strcasecmp($cell['text'],$sku)===0){
                // Column anchors come only from complete sibling identifiers on the same row.
                $anchors=array_values(array_filter($row,fn($c)=>preg_match('/^[A-Z]{1,6}\d[A-Z0-9-]{4,}$/i',$c['text'])));
                if(count($anchors)<2)continue;
                foreach($anchors as $j=>$anchor)if(strcasecmp($anchor['text'],$sku)===0){$columns=$anchors;$selected=$j;}
            }
        }unset($row);
        if($selected===null)return '';
        $left=$selected===0?$columns[0]['x']-15:($columns[$selected-1]['x']+$columns[$selected]['x'])/2;
        $right=isset($columns[$selected+1])?($columns[$selected]['x']+$columns[$selected+1]['x'])/2:INF;
        $labelRight=$columns[0]['x']-15;
        uksort($rows,fn($a,$b)=>(float)$b<=>(float)$a);$out=[];
        foreach($rows as $row){
            $label=implode(' ',array_column(array_filter($row,fn($c)=>$c['x']<$labelRight),'text'));
            $value=implode(' ',array_column(array_filter($row,fn($c)=>$c['x']>=$left&&$c['x']<$right),'text'));
            if($label===''||$value===''||mb_strlen($label)>150||mb_strlen($value)>150||CatalogIdentity::hasOtherVariants($sku,$value))continue;
            $out[]='| '.$label.' | '.$value.' |';
        }
        $result=implode("\n",$out);
        return CatalogIdentity::matches($sku,$result)?$result:'';
    }
}
