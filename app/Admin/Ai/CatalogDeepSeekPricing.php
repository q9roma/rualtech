<?php
namespace App\Admin\Ai;

use Illuminate\Http\Client\Response;

/** Scalar billing evidence only. Never retain response text, prompts or credentials. */
final class CatalogDeepSeekPricing
{
    public static function quote(array $row, ?Response $response, string $startedAt): array
    {
        $config=config('catalog-api-pricing.deepseek');
        $pricing=['currency'=>'USD','source'=>$config['source'],'checked_at'=>$config['checked_at'],
            'version'=>$config['version'],'requested_at'=>$startedAt,'model'=>$row['model'], 'basis'=>'provider_usage'];
        $result=['estimated_cost_usd'=>null,'pricing'=>$pricing,'cache_hit_tokens'=>null,'cache_miss_tokens'=>null];
        if(in_array($row['tool'],['web.search','web.fetch'],true)) {
            $result['pricing']['per_successful_request_usd']=$config['request_usd'];
            $result['pricing']['basis']='standalone_nonempty_response';
            // HTTP errors are explicitly unbilled. A connection failure can occur after success: unknown.
            if(!$response)return $result;
            if(!$response->successful())return [...$result,'estimated_cost_usd'=>0.0];
            if($response->status()!==200)return $result;
            $value=$response->json($row['tool']==='web.search'?'results':'content');
            if($row['tool']==='web.search' && !is_array($value))return $result;
            if($row['tool']==='web.fetch' && !is_string($value))return $result;
            $billable=is_array($value)?count($value)>0:trim($value)!=='';
            return [...$result,'estimated_cost_usd'=>$billable?(float)$config['request_usd']:0.0];
        }
        if(!$response || !$response->successful() || $row['tool']!=='chat.completions')return $result;
        $number=fn($v)=>is_numeric($v)&&is_finite((float)$v)&&(float)$v>=0?(float)$v:null;
        $hit=$number($response->json('usage.prompt_cache_hit_tokens'));
        $miss=$number($response->json('usage.prompt_cache_miss_tokens'));
        $input=$row['input_tokens'];$output=$row['output_tokens'];
        if($input!==null && $hit!==null && $miss===null && $hit<=$input)$miss=$input-$hit;
        if($input!==null && $miss!==null && $hit===null && $miss<=$input)$hit=$input-$miss;
        $result['cache_hit_tokens']=$hit;$result['cache_miss_tokens']=$miss;
        $rates=$config['models'][strtolower($row['model']??'')]??null;
        if(!$rates){$result['unpriced_reasons']=['missing_model_tariff'];return $result;}
        $utc=\Carbon\CarbonImmutable::parse($startedAt)->utc();$hour=$utc->hour;
        $peak=$utc->isWeekday() && (($hour>=1&&$hour<4)||($hour>=6&&$hour<10));
        // Without a verified Chinese holiday calendar, peak windows are an explicit upper estimate.
        $factor=$peak?2:1;
        $result['pricing'] += ['band'=>$peak?'peak_upper_bound':'off_peak','time_basis'=>'request_start_utc',
            'cache_hit_per_million_usd'=>$rates[0]*$factor,'cache_miss_per_million_usd'=>$rates[1]*$factor,
            'output_per_million_usd'=>$rates[2]*$factor];
        if($input===null||$output===null||$hit===null||$miss===null||abs($hit+$miss-$input)>0.001){
            $result['unpriced_reasons']=['missing_or_inconsistent_cache_usage'];return $result;
        }
        $result['estimated_cost_usd']=($hit*$rates[0]+$miss*$rates[1]+$output*$rates[2])*$factor/1000000;
        return $result;
    }
}
