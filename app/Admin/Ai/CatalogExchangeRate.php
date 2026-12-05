<?php
namespace App\Admin\Ai;
use Illuminate\Support\Facades\{Cache,Http};

/** Public daily reference rate, never a payment or a provider credential request. */
final class CatalogExchangeRate
{
    public const SOURCE='https://www.cbr.ru/scripts/XML_daily.asp';
    public const RESERVE='https://open.er-api.com/v6/latest/USD';
    public static function usdRub():?array
    {
        $today=now('Europe/Moscow');$key='catalog-fx:usd-rub:v2:'.$today->format('Y-m-d');
        $lock=null;
        try {
            if(is_array($cached=Cache::get($key)))return $cached['quote']??null;
            $lock=Cache::lock($key.':lock',15);if(!$lock->get())return null;
            if(is_array($cached=Cache::get($key)))return $cached['quote']??null;
            $quote=null;
            try {
                $response=Http::accept('application/xml')->connectTimeout(2)->timeout(4)
                    ->withOptions(['allow_redirects'=>false])->get(self::SOURCE,['date_req'=>$today->format('d/m/Y')]);
                if($response->successful())$quote=self::parse($response->body(),$today);
            } catch(\Throwable) { /* Cache unavailability for the day; do not retry per message. */ }
            if(!$quote)try {
                $response=Http::acceptJson()->connectTimeout(2)->timeout(4)
                    ->withOptions(['allow_redirects'=>false])->get(self::RESERVE);
                if($response->successful())$quote=self::parseReserve($response->body(),$today);
            } catch(\Throwable) { /* Both sources unavailable: retain the original USD estimate. */ }
            Cache::put($key,['quote'=>$quote],$today->copy()->endOfDay());
            return $quote;
        } catch(\Throwable) { return null; }
        finally {try{$lock?->release();}catch(\Throwable){}}
    }
    public static function parseReserve(string $body,\Carbon\CarbonInterface $today):?array
    {
        if(strlen($body)>100000)return null;
        $data=json_decode($body,true);
        if(!is_array($data)||($data['result']??null)!=='success'||($data['base_code']??null)!=='USD')return null;
        $time=$data['time_last_update_unix']??null;$rate=$data['rates']['RUB']??null;$base=$data['rates']['USD']??null;
        if(!is_int($time)||$time>$today->timestamp||$time<$today->timestamp-72*3600)return null;
        if(!is_numeric($base)||(float)$base!==1.0||!is_numeric($rate)||!is_finite((float)$rate)||(float)$rate<=0)return null;
        $updated=\Carbon\CarbonImmutable::createFromTimestampUTC($time);
        return ['base'=>'USD','quote'=>'RUB','rate'=>(float)$rate,'effective_date'=>$updated->format('Y-m-d'),
            'updated_at'=>$updated->toIso8601String(),'fetched_at'=>$today->toIso8601String(),
            'source'=>self::RESERVE,'basis'=>'exchangerate_api_reference_rate',
            'attribution_url'=>'https://www.exchangerate-api.com','attribution'=>'Rates By Exchange Rate API'];
    }
    public static function parse(string $body,\Carbon\CarbonInterface $today):?array
    {
        if(strlen($body)>200000 || preg_match('/<!DOCTYPE|<!ENTITY/i',$body))return null;
        $previous=libxml_use_internal_errors(true);
        try {
            $xml=simplexml_load_string($body,\SimpleXMLElement::class,LIBXML_NONET);
            if(!$xml||$xml->getName()!=='ValCurs')return null;
            $rawDate=(string)$xml['Date'];$date=\Carbon\CarbonImmutable::createFromFormat('!d.m.Y',$rawDate,'Europe/Moscow');
            if(!$date||$date->format('d.m.Y')!==$rawDate||$date->greaterThan($today)||$date->lessThan($today->copy()->startOfDay()->subDays(14)))return null;
            foreach($xml->Valute as $currency)if((string)$currency->CharCode==='USD'){
                $nominal=(string)$currency->Nominal;$value=str_replace(',','.',(string)$currency->Value);
                if(!is_numeric($nominal)||!is_numeric($value)||(float)$nominal<=0||(float)$value<=0)return null;
                $rate=(float)$value/(float)$nominal;if(!is_finite($rate))return null;
                return ['base'=>'USD','quote'=>'RUB','rate'=>$rate,'effective_date'=>$date->format('Y-m-d'),
                    'fetched_at'=>$today->toIso8601String(),'source'=>self::SOURCE,'basis'=>'cbr_reference_rate'];
            }
            return null;
        } catch(\Throwable) {return null;}
        finally {libxml_clear_errors();libxml_use_internal_errors($previous);}
    }
}
