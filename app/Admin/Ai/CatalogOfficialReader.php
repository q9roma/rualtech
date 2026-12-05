<?php
namespace App\Admin\Ai;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
final class CatalogOfficialReader {
    public function read(string $url,?string $sku=null):?array {
        $key='catalog_page_read.'.hash('sha256',$url.'|'.$sku);
        if(request()->attributes->has($key))return request()->attributes->get($key);
        $result=$this->readWithRetries($url,$sku);
        request()->attributes->set($key,$result);
        return $result;
    }
    private function readWithRetries(string $url,?string $sku):?array {
        $retries=max(0,(int)config('catalog-research.read_retries',2));
        for($attempt=0;$attempt<=$retries;$attempt++){
            if($this->readDeadline()-microtime(true)<1)return null;
            if($attempt>0){
                usleep((int)(min(1.5,0.2*(2**($attempt-1)))*1_000_000));
                CatalogExecution::checkpoint();
            }
            $retryable=false;
            $result=$this->attempt($url,$sku,$retryable);
            if($result!==null||!$retryable)return $result;
        }
        return null;
    }

    /** Streaming uses Guzzle's synchronous transport: check the shared deadline per URL. */
    public function readMany(array $urls,?string $sku=null):array {
        $urls=array_values(array_unique(array_filter($urls,fn($url)=>is_string($url)&&$url!=='')));
        $out=[];
        foreach($urls as $url)$out[$url]=$this->read($url,$sku);
        return $out;
    }

    private function readDeadline():float {
        return min(CatalogResearchBudget::deadline(),(float)request()->attributes->get('catalog_read_deadline',INF));
    }

    private function pageTimeout(float $started):float {
        $cap=(float)config('catalog-research.read_timeout_seconds',8);
        return min($cap,12-(microtime(true)-$started),$this->readDeadline()-microtime(true));
    }

    private function prepare(string $url):?array {
        $p=parse_url($url);$host=$p['host']??'';
        if(($p['scheme']??'')!=='https'||isset($p['user'])||isset($p['pass'])||(isset($p['port'])&&$p['port']!==443))return null;
        $ips=@gethostbynamel($host)?:[];
        if(!$ips || array_filter($ips,fn($ip)=>!filter_var($ip,FILTER_VALIDATE_IP,FILTER_FLAG_NO_PRIV_RANGE|FILTER_FLAG_NO_RES_RANGE)))return null;
        return ['url'=>$url,'host'=>$host,'ip'=>$ips[0]];
    }

    private function attempt(string $url,?string $sku,bool &$retryable):?array {
        $started=microtime(true);$original=$url;$retryable=false;
        for($redirect=0;$redirect<3;$redirect++){
            CatalogExecution::checkpoint();
            $p=parse_url($url);$host=$p['host']??'';
            if(($p['scheme']??'')!=='https'||isset($p['user'])||isset($p['pass'])||(isset($p['port'])&&$p['port']!==443))return null;
            $target=$this->prepare($url);
            if(!$target){$retryable=true;return null;} // DNS/private IP may be transient
            $remaining=$this->pageTimeout($started);if($remaining<1)return null;
            try{
                $response=CatalogApiUsage::send('website','read',$url,fn()=>Http::timeout($remaining)->connectTimeout(min(3,$remaining))->withOptions([
                    'allow_redirects'=>false,'stream'=>true,'read_timeout'=>$remaining,'curl'=>[CURLOPT_RESOLVE=>[$target['host'].':443:'.$target['ip']]],
                ])->get($url));
            }catch(ConnectionException){CatalogExecution::checkpoint();$retryable=true;return null;}
            catch(\Throwable){CatalogExecution::checkpoint();return null;}
            if(in_array($response->status(),[301,302,303,307,308],true)){
                $next=$response->header('Location');
                if(str_starts_with($next,'/'))$next='https://'.$target['host'].$next;
                $canonical=fn($value)=>preg_replace('/^www\./','',strtolower($value));
                if($canonical(parse_url($next,PHP_URL_HOST)??'')!==$canonical($target['host']))return null;
                $url=$next;continue;
            }
            return $this->finish($original,$url,$response,$sku,$started);
        }
        return null;
    }

    private function finish(string $original,string $finalUrl,$response,?string $sku,float $started=0.0):?array {
        if($started<=0)$started=microtime(true);
        try{
            // Parallel fetch does not follow redirects; leave null for sequential retry.
            if(in_array($response->status(),[301,302,303,307,308],true))return null;
            $type=strtolower($response->header('Content-Type'));
            $pdf=str_contains($type,'application/pdf');
            if(!$pdf&&!str_contains($type,'text/html')&&$response->successful())return null;
            $limit=$pdf?4000000:1000000;
            $stream=$response->toPsrResponse()->getBody();$html='';
            while(!$stream->eof()&&strlen($html)<=$limit){
                CatalogExecution::checkpoint();if(microtime(true)-$started>12||$this->readDeadline()-microtime(true)<0.2){$stream->close();return null;}
                $chunk=$stream->read(min(8192,$limit+1-strlen($html)));if($chunk==='')break;$html.=$chunk;
            }
            $stream->close();if(strlen($html)>$limit)return null;
            $blocked=self::antibot($response->status(),$html,$response->header('cf-mitigated'));
            if($blocked){request()->attributes->set('catalog_read_failure.'.hash('sha256',$original),['reason'=>'antibot','http_status'=>$response->status(),'detected_at'=>now()->toIso8601String()]);return null;}
            if(!$response->successful())return null;
            CatalogExecution::checkpoint();
            if(!$pdf)$html=self::utf8($html,$type);
            try{$text=$pdf?($sku!==null?CatalogPdfTable::text($html,$sku):self::pdfText($html)):self::text($html,$finalUrl);}catch(\Throwable){return null;}
            if(mb_strlen($text)<100)return null;
            return ['url'=>$original,'raw_content'=>$text,'fetched_at'=>now()->toIso8601String(),'site_identity'=>$pdf?[]:self::siteIdentity($html),'retrieval'=>['method'=>$pdf?($sku!==null?'official_pdf_column':'official_pdf_text'):'official_html','final_url'=>$finalUrl]];
        }catch(ConnectionException){CatalogExecution::checkpoint();return null;}
        catch(\Throwable){CatalogExecution::checkpoint();return null;}
    }

    public static function antibot(int $status,string $body,string $mitigation=''):bool {
        if($mitigation==='challenge')return true;
        $body=substr($body,0,100000);
        return (bool)preg_match('/cf-chl-|\/cdn-cgi\/challenge-platform|captcha-delivery\.com|verify (?:that )?you are human|подтвердите.{0,40}(?:не робот|человек)|проверка браузера/isu',$body)
            ||(str_contains(strtolower($body),'smartcaptcha') && ($status===403||preg_match('/<title[^>]*>[^<]*(?:captcha|робот|проверка)/iu',$body)))
            ||($status===403 && (bool)preg_match('/access denied|request (?:was )?blocked|automated (?:access|requests)|bot protection/iu',$body));
    }
    public static function siteIdentity(string $html):array {
        preg_match('/<title[^>]*>(.*?)<\/title>/is',$html,$title);
        $plain=html_entity_decode(strip_tags(preg_replace('/<[^>]+>/u',"\n",$html)),ENT_QUOTES|ENT_HTML5,'UTF-8');
        preg_match('/©[^\r\n]{1,240}/u',$plain,$copyright);
        return ['title'=>trim(html_entity_decode(strip_tags($title[1]??''),ENT_QUOTES|ENT_HTML5,'UTF-8')),'copyright'=>trim($copyright[0]??'')];
    }
    public static function pdfText(string $bytes):string {
        $pdf=(new \Smalot\PdfParser\Parser())->parseContent($bytes);$pages=[];
        foreach(array_slice($pdf->getPages(),0,8) as $page){CatalogExecution::checkpoint();$pages[]=$page->getText();}
        return mb_substr(implode("\n\n",$pages),0,100000);
    }
    public static function text(string $html,string $url=''):string {
        $html=self::utf8($html);
        // Remove raw script contents before libxml can reinterpret malformed HTML
        // fragments inside JavaScript strings as visible product content.
        $html=preg_replace('/<(script|style)\b[^>]*>.*?<\/\1\s*>/is','',$html);
        $dom=new \DOMDocument();$previous=libxml_use_internal_errors(true);$dom->loadHTML('<?xml encoding="UTF-8">'.$html);libxml_clear_errors();libxml_use_internal_errors($previous);
        $xpath=new \DOMXPath($dom);
        foreach($xpath->query('//script|//style|//nav|//header|//footer|//form|//noscript|//svg|//*[@role="navigation"]|//*[@role="banner"]|//*[@role="contentinfo"]') as $node)$node->parentNode?->removeChild($node);
        // Ownership references and manufacturer product links need their href;
        // stripping anchors used to make automatic discovery impossible.
        foreach($xpath->query('//a[@href]') as $node){
            $href=trim($node->getAttribute('href'));$label=trim(preg_replace('/\s+/u',' ',$node->textContent));
            if($url!=='' && $href!=='' && !preg_match('/^[a-z][a-z0-9+.-]*:/i',$href)){
                try{$href=(string)\GuzzleHttp\Psr7\UriResolver::resolve(new \GuzzleHttp\Psr7\Uri($url),new \GuzzleHttp\Psr7\Uri($href));}catch(\Throwable){$href='';}
            }
            if(CatalogSupplierContext::safeUrl($href))$node->parentNode->replaceChild($dom->createTextNode('['.($label?:$href).']('.$href.')'),$node);
        }
        foreach($xpath->query('//h1|//h2|//h3|//h4|//h5|//h6') as $node)$node->parentNode->replaceChild($dom->createTextNode("\n".str_repeat('#',(int)substr($node->nodeName,1)).' '.trim($node->textContent)."\n"),$node);
        foreach($xpath->query('//dl') as $node){
            $label=null;$rows=[];
            foreach($node->childNodes as $child){
                if($child->nodeName==='dt')$label=trim($child->textContent);
                if($child->nodeName==='dd' && $label!==null)$rows[]='| '.$label.' | '.trim(preg_replace('/\s+/u',' ',$child->textContent)).' |';
            }
            if($rows)$node->parentNode->replaceChild($dom->createTextNode("\n".implode("\n",$rows)."\n"),$node);
        }
        // Layout tables may contain the actual specification table. Flattening
        // their parent rows first destroys the nested labels and value boundaries.
        foreach($xpath->query('//tr[not(.//tr)]') as $row){$cells=[];foreach($row->childNodes as $cell)if(in_array($cell->nodeName,['td','th'],true))$cells[]=trim($cell->textContent);$row->parentNode->replaceChild($dom->createTextNode("\n| ".implode(' | ',$cells)." |\n"),$row);}
        // Many storefronts render a property row as two sibling spans, with an
        // optional empty dotted separator. Preserve that explicit DOM boundary.
        foreach($xpath->query('//div[count(span)>=2 and not(*[not(self::span)])]') as $row){
            $cells=[];foreach($row->childNodes as $cell)if($cell->nodeName==='span' && $cell->getAttribute('aria-hidden')!=='true'){
                $value=trim(preg_replace('/\s+/u',' ',$cell->textContent));if($value!=='')$cells[]=$value;
            }
            if(count($cells)!==2 || mb_strlen($cells[0])>100 || mb_strlen($cells[1])>200 || !preg_match('/\pL/u',$cells[0]))continue;
            $row->parentNode?->replaceChild($dom->createTextNode("\n| ".implode(' | ',$cells)." |\n"),$row);
        }
        $main=$xpath->query('//main')->item(0)??$dom->getElementsByTagName('body')->item(0);
        $markup=$dom->saveHTML($main);$markup=preg_replace('/<\/?(?:p|div|h[1-6]|li|br|section|article)[^>]*>/i',"\n",$markup);
        return trim(preg_replace('/[ \t]+/u',' ',html_entity_decode(strip_tags($markup),ENT_QUOTES|ENT_HTML5,'UTF-8')));
    }
    public static function utf8(string $html,string $contentType=''):string {
        if(mb_check_encoding($html,'UTF-8'))return $html;
        preg_match('/charset\s*=\s*["\x27]?([a-z0-9_-]+)/i',$contentType.' '.substr($html,0,4096),$match);
        $encoding=strtolower($match[1]??'windows-1251');
        if(!in_array($encoding,['windows-1251','cp1251','koi8-r','iso-8859-1','windows-1252'],true))return $html;
        $html=mb_convert_encoding($html,'UTF-8',$encoding);
        return preg_replace('/(charset\s*=\s*["\x27]?)[a-z0-9_-]+/i','${1}UTF-8',$html);
    }
}
