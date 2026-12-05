<?php
namespace App\Admin\Ai;

use App\Models\Product;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;

/** Bounded, on-demand recovery of a read receipt, never a bulk audit import. */
final class CatalogKnowledgeProvenance {
    public function recover(Product $p,array $source): ?array {
        $disk=Storage::disk('local');$files=array_filter($disk->files('catalog-research'),fn($f)=>str_ends_with($f,'.enc'));
        usort($files,fn($a,$b)=>$disk->lastModified($b)<=>$disk->lastModified($a));
        $bytes=0;$cutoff=now()->subDays(config('catalog-knowledge.ttl_days'));
        foreach(array_slice($files,0,500) as $file){
            $size=$disk->size($file);$bytes+=$size;if($bytes>16*1024*1024)break;if($size>2200000)continue;
            try{$audit=decrypt($disk->get($file));$at=Carbon::parse($audit['time']??'invalid');}catch(\Throwable){continue;}
            if(($audit['endpoint']??'')!=='extract' || ($audit['http_status']??0)!==200 || $at->isFuture() || $at->lt($cutoff))continue;
            foreach($audit['response']['results']??[] as $row){
                if(($row['url']??null)!==$source['url'])continue;
                $raw=strip_tags((string)($row['raw_content']??''));
                $lines=array_filter(preg_split('/\R/u',$source['text']??''),fn($l)=>trim($l)!=='');
                if(!$lines || array_filter($lines,fn($l)=>!str_contains($raw,trim($l))))continue;
                $quote=null;
                if(($source['identity_basis']??'')==='official_sku_url_and_matching_heading'){
                    $normal=fn($v)=>trim(preg_replace('/[^\pL\pN]+/u',' ',mb_strtolower($v)));
                    $heading=$normal(str_ireplace($p->sku,'',explode('|',$source['title'])[0]));
                    if(mb_strlen($heading)<12 || count(explode(' ',$heading))<3)continue;
                    foreach(preg_split('/\R/u',$raw) as $line)if(str_contains($normal($line),$heading)){$quote=trim($line);break;}
                    if(!$quote)continue;
                }
                return [...$source,'fetched_at'=>$at->toIso8601String(),'identity_quote'=>$quote,
                    'provenance'=>['kind'=>'historical_extract_audit','audit_file'=>basename($file),'audit_hash'=>hash('sha256',$disk->get($file)),
                        'excerpt_hash'=>hash('sha256',$source['text']),'recovered_at'=>now()->toIso8601String()]];
            }
        }
        return null;
    }
}
