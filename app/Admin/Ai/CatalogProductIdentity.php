<?php
namespace App\Admin\Ai;
use App\Models\Product;

/** Catalog SKU and manufacturer identifiers are distinct namespaces. No brand-specific patterns. */
final class CatalogProductIdentity {
    public static function brand(string $brand):string {
        $clean=preg_replace('/(?:[,\s]+(?:incorporated|inc|corporation|corp|limited|ltd|llc)\.?)\s*$/iu','',trim($brand));
        return trim($clean)!==''?trim($clean):trim($brand);
    }
    public static function brandMatches(string $brand,string $text):bool {
        $normalize=fn($s)=>trim(preg_replace('/[^\pL\pN]+/u',' ',mb_strtolower($s)));
        $name=$normalize(self::brand($brand));
        return $name!=='' && str_contains(' '.$normalize($text).' ',' '.$name.' ');
    }
    public static function unbrandedSku(Product $p):?string {
        $sku=trim((string)$p->sku);$brand=trim((string)$p->brand);
        if($brand==='' || !preg_match('/^'.preg_quote($brand,'/').'\s+(.+)$/iu',$sku,$match))return null;
        $code=preg_replace('/\s+/u','',$match[1]);
        return preg_match('/^[a-z0-9.\/-]{4,}$/i',$code) && preg_match('/[a-z]/i',$code) && preg_match('/\d/',$code)?$code:null;
    }
    public static function codes(Product $p):array {
        // Compatibility targets identify other products, never this component.
        $name=preg_split('/\b(?:for\s+(?:expanding|use|installation|servers?)|compatible\s+with|compatibility)\b|совместим(?:ость|ый|ая|ые|о|а|ы)?\s+(?:с|для)|для\s+(?:расширения|установки\s+в|серверов)/iu',(string)$p->name)[0];
        preg_match_all('/(?<![A-Za-z0-9])[A-Za-z0-9][A-Za-z0-9.\/-]{3,}(?![A-Za-z0-9])/u',$name,$matches);
        $codes=[];
        foreach($matches[0] as $code){$code=rtrim($code,'.');
            if(strcasecmp($code,(string)$p->sku)===0||!preg_match('/[a-z]/i',$code)||!preg_match('/\d/',$code))continue;
            // Wire gauge/category are shared specifications; RJ45-20 may be a literal model.
            if(preg_match('/^(?:AWG\d+|CAT\d+[A-Z]?|RJ\d+)$/i',$code))continue;
            if(preg_match('/^RJ\d+-\d+$/i',$code)){$codes[strtoupper($code)]=$code;continue;}
            // Architecture and licence-pack notation describe many unrelated
            // software products; they can never establish a model bridge.
            if(preg_match('/^(?:(?:16|32|64|128)[-_]?bit|x86(?:[-_]64)?|x64|arm64|\d+(?:pk|pack|core|cores))$/i',$code))continue;
            if(preg_match('/^(?:802\.\d+[a-z0-9.\/-]*|wi-?fi\d*[a-z]*)$/i',$code))continue;
            // Port versions/counts are specifications, not manufacturer model codes.
            if(preg_match('/^(?:USB(?:-[AC])?|HDMI|DP|SATA|PCIE)[\d.x-]*$|^\d+(?:[.,]\d+)?[x×]\d+$/i',$code))continue;
            if(preg_match('/^(?:PC[2-5]-\d+|\d+RPM)$/i',$code))continue;
            if(preg_match('/\d+(?:[.,]\d+)?(?:GB|TB|MB)(?:\/|$)/i',$code)&&substr_count($code,'/')>=2)continue;
            if(preg_match('/^(?:DDR|USB|HDMI|RGB|IPS|LCD|LED|ECC|SATA|PCIE|RJ|C13|DP)\d|^\d+(?:[.,]\d+)?(?:GB|TB|MB|HZ|GHZ|MHZ|VA|AH|W|V|MM|CM|M|INCH)(?:\b|\/)|^\d+[x×]\d+/i',$code))continue;
            $codes[strtoupper($code)]=$code;
        }
        $codes=array_values($codes);
        if($canonical=self::unbrandedSku($p))$codes[]=$canonical;
        // A literal multiword model may carry a colour suffix in the ordering SKU.
        // Use its base only on manufacturer pages through the existing model bridge.
        $named=trim(preg_replace('/\s+(?:black|white|grey|gray|silver)$/iu','',trim((string)$p->sku)));
        if($named!==trim((string)$p->sku) && str_contains($named,' ') && preg_match('/[a-z]/i',$named) && preg_match('/\d/',$named)
            && CatalogIdentity::matches($named,(string)$p->name))$codes[]=$named;
        usort($codes,fn($a,$b)=>strlen($b)<=>strlen($a));
        if(!$codes && preg_match('/^\d+(?:-\d+)+$/',(string)$p->sku)){
            // Some manufacturers name the product with several words while the
            // ordering SKU is numeric. Preserve that literal catalog model.
            $name=trim(str_ireplace((string)$p->sku,'',(string)$p->name));
            if(preg_match('/'.preg_quote((string)$p->brand,'/').'\s+([a-z0-9][a-z0-9 -]+)/i',$name,$match)){
                $model=trim(preg_replace('/\s+(?:black|white|grey|gray|silver)$/iu','',trim($match[1])));
                if(preg_match('/\d/',$model)&&preg_match('/[a-z]/i',$model)&&mb_strlen($model)>=4)$codes[]=$model;
            }
        }
        return $codes;
    }
    public static function primary(Product $p):string {
        $sku=trim((string)$p->sku);return self::unbrandedSku($p)??(ctype_digit($sku)?(self::codes($p)[0]??$sku):$sku);
    }
    public static function query(Product $p,bool $fallback=false,bool $manufacturer=false):string {
        $identifier=self::primary($p);
        // Manufacturer pages commonly use the named model instead of a regional
        // ordering SKU. Discovery may use it; admission still checks the bridge.
        if($manufacturer){
            $identifier=self::codes($p)[0]??$identifier;
            if(preg_match('/\s/u',$identifier))$identifier=trim(preg_replace('/\s+(?:black|white|grey|gray|silver)$/iu','',$identifier));
        }
        $name=trim(preg_replace('/\s+/u',' ',(string)$p->name));
        // Keep the whole identifier; technical numerals in the title are never substituted for it.
        return mb_substr(trim(self::brand((string)$p->brand).' "'.$identifier.'"'.($manufacturer?' specifications product description':($fallback?' '.mb_substr($name,0,140).' specifications характеристики':''))),0,300);
    }
}
