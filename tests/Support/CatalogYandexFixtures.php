<?php
namespace Tests\Support;
use App\Admin\Ai\CatalogOfficialReader;
/** Real Yandex XML adapter; only the page reader boundary is substituted. */
final class CatalogYandexFixtures {
    /** Provider-neutral recorded results, exercised through the real Yandex XML parser. */
    public static function fake(array $fixtures):object {
        $search=$fixtures['search']??null;$pages=$fixtures['pages']??null;
        unset($fixtures['search'],$fixtures['pages']);
        $resolve=function($fixture,array $body){
            $request=new \Illuminate\Http\Client\Request(new \GuzzleHttp\Psr7\Request('POST','https://fixture.example', ['Content-Type'=>'application/json'],json_encode($body)));
            $response=is_callable($fixture)?$fixture($request):$fixture;
            if($response instanceof \GuzzleHttp\Promise\PromiseInterface)$response=$response->wait();
            if(!$response instanceof \Psr\Http\Message\ResponseInterface)throw new \LogicException('Missing fixture response');
            return [json_decode((string)$response->getBody(),true)??[],$response->getStatusCode()];
        };
        if($search!==null)$fixtures['searchapi.api.cloud.yandex.net/v2/web/search']=function($request)use($search,$resolve){
            $query=$request['query']['queryText'];$body=['query'=>$query];
            preg_match_all('/(?<!-)site:([^\s)]+)/',$query,$included);if($included[1])$body['include_domains']=$included[1];
            preg_match_all('/-site:([^\s)]+)/',$query,$excluded);if($excluded[1])$body['exclude_domains']=$excluded[1];
            [$data,$status]=$resolve($search,$body);
            return \Illuminate\Support\Facades\Http::response($status===200?self::payload($data['results']??[]):$data,$status);
        };
        $reader=new class($pages,$resolve) {
            public array $read=[];
            public function __construct(private mixed $pages,private mixed $resolve){}
            public function read(string $url,?string $sku=null):?array {
                $this->read[]=$url;
                if($this->pages===null)throw new \LogicException('Missing page fixture: '.$url);
                [$data,$status]=($this->resolve)($this->pages,['urls'=>[$url]]);
                if($status!==200)return null;
                foreach($data['results']??[] as $row)if($row['url']===$url)return [...$row,'fetched_at'=>now()->toIso8601String()];
                return null;
            }
            public function readMany(array $urls,?string $sku=null):array {
                $out=[];foreach($urls as $url)$out[$url]=$this->read($url,$sku);return $out;
            }
        };
        if($pages!==null)app()->instance(CatalogOfficialReader::class,$reader);
        \Illuminate\Support\Facades\Http::fake($fixtures);return $reader;
    }
    public static function configure():void {config(['catalog-research.provider'=>'yandex','catalog-research.yandex_key'=>'test-key','catalog-research.yandex_folder'=>'test-folder','cache.default'=>'array']);}
    public static function payload(array $rows):array {
        $escape=fn($value)=>htmlspecialchars((string)$value,ENT_XML1|ENT_QUOTES,'UTF-8');$xml='<yandexsearch><response><results><group>';
        foreach($rows as $row)$xml.='<doc><url>'.$escape($row['url']).'</url><title>'.$escape($row['title']??'').'</title><passages><passage>'.$escape($row['content']??'').'</passage></passages></doc>';
        return ['rawData'=>base64_encode($xml.'</group></results></response></yandexsearch>')];
    }
    public static function reader(array $pages):object {
        $reader=new class($pages) {
            public array $read=[];
            public function __construct(private array $pages){}
            public function read(string $url,?string $sku=null):?array {
                $this->read[]=$url;if(!array_key_exists($url,$this->pages))throw new \LogicException('Unexpected fixture page: '.$url);
                $page=$this->pages[$url];
                if($page===null){request()->attributes->set('catalog_read_failure.'.hash('sha256',$url),['reason'=>'fixture_access_denied']);return null;}
                return is_array($page)?['url'=>$url,'fetched_at'=>now()->toIso8601String(),...$page]:['url'=>$url,'raw_content'=>$page,'fetched_at'=>now()->toIso8601String()];
            }
            public function readMany(array $urls,?string $sku=null):array {
                $out=[];foreach($urls as $url)$out[$url]=$this->read($url,$sku);return $out;
            }
        };app()->instance(CatalogOfficialReader::class,$reader);return $reader;
    }
}
