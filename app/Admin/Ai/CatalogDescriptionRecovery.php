<?php
namespace App\Admin\Ai;

use App\Models\Product;

/** Recovery decisions never promote unverified material into product facts. */
final class CatalogDescriptionRecovery
{
    public function localOnly():bool
    {
        return (bool)preg_match('/без (?:внешнего )?(?:поиска|интернета)|не ищи|только.{0,30}(?:карточк|данны|названи)/iu',
            (string)request()->attributes->get('catalog_user_instruction',''));
    }

    public function shouldSearch(Product $product,array $state):bool
    {
        if(!$this->localOnly() && request()->attributes->get('catalog_description_refresh_sources'))return true;
        if(CatalogResearchProgress::reusable($product,$state))return false;
        if($this->localOnly() || array_filter($state['research_sources']??[],fn($s)=>
            ($s['product_id']??null)===$product->id && !($s['identity_only']??false)))return false;
        // A failed previous turn must not permanently disable automatic research.
        // The request guard and the shared negative cache bound repeat calls.
        $key='catalog_description_research_attempted.'.$product->id;
        if(request()->attributes->get($key))return false;
        request()->attributes->set($key,true);
        return true;
    }

    public function identityDraft(Product $product):?\App\Admin\Descriptions\DescriptionDraft
    {
        // A failed automatic research is not a completed description. The name-only
        // option is reserved for an explicit request to work without sources.
        if(!$this->localOnly())return null;
        $name=trim(strip_tags((string)$product->name));
        if($name==='' || trim((string)$product->brand)==='' || trim((string)$product->sku)==='')return null;
        $descriptive=trim(str_ireplace([(string)$product->brand,(string)$product->sku],'',$name));
        if(!$this->localOnly() && (mb_strlen($descriptive)<20 || preg_match_all('/\pL{3,}/u',$descriptive)<2))return null;
        // Do not spend a model call expanding a name into unverified specifications.
        // The existing approval flow receives a deliberately minimal, editable draft.
        $draft=rtrim($name," .\t\n\r").'.';
        return new \App\Admin\Descriptions\DescriptionDraft('ready',$draft,'demo',
            'Ограниченный черновик только из названия в карточке. Внешние характеристики не подтверждены; новые свойства не добавлены. Дополните и проверьте текст перед применением. Описание товара не сохранено.',
            [],25,[$draft]);
    }

    public function missing(Product $product,array $state):array
    {
        $result=$state['research_results'][$product->id]??[];
        $reason=match(true){
            ($result['status']??'')==='not_configured'=>'search_not_configured',
            ($result['status']??'')==='needs_identity'=>'needs_identity',
            !empty($result['diagnostics'])=>'search_incomplete',
            empty($result['counts']['read_pages']) && !empty($result['usage']['failed_pages'])=>'source_read_failed',
            in_array('conflicting_claims',$state['research_validation'][$product->id]['reasons']??[],true)=>'conflicting_facts',
            !empty($result['usage']['failed_pages'])=>'search_incomplete',
            isset($result['counts']['read_pages']) && !$result['counts']['read_pages']=>'no_sources',
            default=>'unconfirmed_facts',
        };
        $message=match($reason){
            'search_not_configured'=>'Интернет-поиск не подключён. Подключите поиск или добавьте проверенные характеристики в карточку.',
            'needs_identity'=>'Для проверки источников нужны бренд и полный артикул модификации. Уточните их в карточке и повторите поиск.',
            'source_read_failed'=>'Найденные страницы не удалось прочитать. Это сбой доступа к источникам, а не подтверждение отсутствия сведений. Повторите поиск источников для этого товара.',
            'search_incomplete'=>'Поиск или чтение источников завершились не полностью. Повторите поиск источников для этого товара.',
            'conflicting_facts'=>'Источники противоречат друг другу по характеристикам выбранной модификации. Спорные сведения исключены; уточните их по документации производителя или внесите проверенные характеристики в карточку.',
            'no_sources'=>'Поиск не дал читаемых материалов для выбранной модификации. Проверьте полный артикул или добавьте проверенные характеристики из документации в карточку.',
            default=>'Подтверждённых содержательных сведений для этой модификации пока нет. Уточните бренд и полный артикул, повторите поиск источников либо добавьте проверенные характеристики в карточку.',
        };
        $summary=$result['evidence_summary']??null;
        return ['reason'=>$reason,'missing'=>array_values(array_filter([$summary,$message]))];
    }
}
