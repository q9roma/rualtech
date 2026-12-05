import { build } from 'esbuild';
import { resolve } from 'node:path';
import { pathToFileURL } from 'node:url';
import { createServer } from 'node:http';
import { readFileSync, mkdirSync, writeFileSync } from 'node:fs';
import { execFileSync } from 'node:child_process';

mkdirSync('storage/framework/price-flow-tests',{recursive:true});
const fixture=execFileSync(process.env.PHP_BINARY || '.tools/php84/php.exe',['-r',`require 'vendor/autoload.php'; $states=[]; foreach(['queued','preparing','ready','applying','failed','stale','completed'] as $status) {$upload=new App\\Models\\CatalogPriceUpload(['status'=>$status,'summary'=>['rows'=>1]]); $states[$status]=App\\Admin\\CatalogPriceNavigation::state($upload);} echo json_encode($states);`]);
writeFileSync('storage/framework/price-flow-tests/stepper-fixtures.json',fixture);
const page=readFileSync('resources/js/pages/admin/CatalogPrice.tsx','utf8');
if(page.includes('<Checkbox') || page.includes('Проверьте сравнение, затем подтвердите применение'))throw new Error('Ritual confirmation/instructions returned');
const outfile=resolve('storage/framework/price-flow-tests/stepper-check.mjs');
await build({stdin:{resolveDir:process.cwd(),loader:'tsx',contents:String.raw`
import React from 'react';
import { renderToStaticMarkup as renderMarkup } from 'react-dom/server';
import { SidebarProvider } from './resources/js/components/ui/sidebar';
const renderToStaticMarkup=(node)=>renderMarkup(<SidebarProvider>{node}</SidebarProvider>);
import { readFileSync,writeFileSync } from 'node:fs';
import assert from 'node:assert/strict';
import { CatalogPriceStepper } from './resources/js/components/admin/catalog-price-stepper';
import { PriceApplyPlan,PriceReviewSources,PriceReviewFilters } from './resources/js/components/admin/catalog-price-review';
import { CatalogToolbar } from './resources/js/components/admin/catalog-search-panel';
import { Tabs,TabsList,TabsTrigger,TabsContent } from './resources/js/components/ui/tabs';
import { AdminPageHeader } from './resources/js/components/admin/page-header';
import { priceSelection,priceOutcomeCounts } from './resources/js/lib/catalog-price-review';
const summary={updated:506,created_drafts:48,existing_untouched:950,held:2667,stock_cleared_missing:151,storefront_changed:610};
const defaultTabs=renderToStaticMarkup(<Tabs defaultValue="one"><TabsList><TabsTrigger value="one">One</TabsTrigger></TabsList><TabsContent value="one">Panel</TabsContent></Tabs>);
assert.match(defaultTabs,/data-variant="default"/);assert.ok(!defaultTabs.includes('data-variant="line"'));
const header=renderToStaticMarkup(<AdminPageHeader title="Сравнение" context={<div>file-context-marker</div>} navigation={<div>stepper-marker</div>}/>);
assert.ok(header.indexOf('file-context-marker')<header.indexOf('admin-page-heading-navigation'),'file context belongs above navigation');
assert.ok(!header.slice(header.indexOf('admin-page-heading-navigation')).includes('file-context-marker'));
const plan=renderToStaticMarkup(<PriceApplyPlan id="new" summary={summary} anomalies={[{key:'missing',label:'Нет в новом',count:420},{key:'data',label:'Ошибки данных',count:97}]}/>);
const plain=plan.replace(/<[^>]*>/g,'').replace(/\s+/g,' ');
assert.match(plain,/506строк/);assert.match(plain,/48строк/);assert.match(plain,/151 товаров/);assert.match(plain,/610 товаров/);assert.ok(!plan.includes('420'));assert.match(plan,/operation=updated/);assert.match(plan,/anomaly=data/);
assert.equal(priceOutcomeCounts({...summary,excluded:5,request_only:2}).skipped,2674);
// Changing a global view clears stale scope; outcome tabs keep category/search.
const stale={category:'12',subcategory:'13',compare_search:'server',operation:'updated',membership:'appeared',anomaly:'data',reason:'old'};
assert.deepEqual({...stale,...priceSelection('membership','missing')},{category:'',subcategory:'',compare_search:'',operation:'',membership:'missing',anomaly:'',reason:''});
assert.deepEqual({...stale,...priceSelection('anomaly','price')},{category:'',subcategory:'',compare_search:'',operation:'',membership:'',anomaly:'price',reason:''});
assert.equal({...stale,...priceSelection('outcome','created_drafts')}.category,'12');
assert.equal({...stale,...priceSelection('outcome','created_drafts')}.reason,'');
const filters=renderToStaticMarkup(<PriceReviewFilters categories={[]} counts={{all:4171,updated:506}} operation="updated" membership="" anomaly="" hasBaseline missing={420} appeared={446} onChange={()=>{}}/>);
assert.match(filters,/aria-current="true"/);assert.match(filters,/506/);assert.match(filters,/Фильтры состава файлов и проверок/);
assert.ok(!filters.includes('data-slot="select-trigger"'),'composition/check selectors are not permanent toolbar actions');
const selected=renderToStaticMarkup(<PriceReviewFilters categories={[]} counts={{all:4171,skipped:2667}} operation="skipped" hasBaseline onChange={()=>{}}><CatalogToolbar filter={null} search="" onSearch={()=>{}} onSubmit={()=>{}} onReset={()=>{}} total={2667} showTotal={false}/></PriceReviewFilters>);
assert.equal((selected.replace(/\s/g,'').match(/2667/g)||[]).length,1,'selected outcome count is not repeated inside search');
assert.match(selected,/Сбросить/);
const missingFilters=renderToStaticMarkup(<PriceReviewFilters categories={[]} counts={{all:4171}} anomaly="missing" hasBaseline onChange={()=>{}}/>);
assert.match(missingFilters,/Цены и остатки — из предыдущего прайса/);
assert.ok(!missingFilters.includes('aria-current="true"'),'special file view does not select All rows');
assert.ok(!filters.includes('role="tab"'),'horizontal outcome tabs removed');
assert.equal((filters.match(/data-slot="sidebar-menu-button"/g)||[]).length,5);
const selectedResults=renderToStaticMarkup(<PriceReviewFilters categories={[]} counts={{all:1,updated:1}} operation="updated" hasBaseline current={{id:'new',name:'new-source.xlsx',price_date:'2026-11-19'}} baseline={{id:'old',name:'old-source.xlsx',price_date:'2026-11-11'}} onChange={()=>{}} results={<div>unique-result-marker</div>}/>);
assert.equal((selectedResults.match(/unique-result-marker/g)||[]).length,1);
assert.equal((selectedResults.match(/old-source.xlsx/g)||[]).length,1);
assert.match(selectedResults,/price-comparison-sidebar/);
assert.equal((selectedResults.match(/new-source.xlsx/g)||[]).length,1);
assert.ok(!selectedResults.includes('19.11.2026'));assert.ok(!selectedResults.includes('11.11.2026'));const sources=renderToStaticMarkup(<PriceReviewSources current={{id:'new',name:'new.xlsx',price_date:'2026-11-19'}} baseline={null}/>);
assert.match(sources,/Сравниваемые файлы/);assert.match(sources,/Нет предыдущего прайса для сравнения/);assert.ok(!sources.includes('membership=missing'));
const states=JSON.parse(readFileSync('storage/framework/price-flow-tests/stepper-fixtures.json','utf8'));
let sections=plan+filters+sources;
for(const [status,navigation] of Object.entries(states)){
 const markup=renderToStaticMarkup(<CatalogPriceStepper id={'fixture-'+status} navigation={navigation}/>);
 for(const [step,value] of Object.entries(navigation.steps)){
  const url='?section='+step;
  if(value.enabled)assert.ok(markup.includes(url),status+' must link '+step);
  else assert.ok(!markup.includes(url),status+' must not link '+step);
 }
 assert.match(markup,/aria-current="step"/);
 if(status!=='completed')assert.match(markup,/Фотографии доступны после успешного применения прайса/);
 sections+='<section aria-label="'+status+'" style="margin-bottom:32px"><h2>'+status+'</h2><div class="admin-page-heading-navigation">'+markup+'</div><p class="text-sm leading-5 text-muted-foreground">'+(navigation.steps.apply.reason||navigation.steps.photos.reason||'Фотографии необязательны. Можно перейти к результату без фото.')+'</p></section>';
}
const manifest=JSON.parse(readFileSync('public/build/manifest.json','utf8'));
const entry=manifest['resources/css/admin.css'];
const css=readFileSync('public/build/'+entry.file,'utf8');
writeFileSync('storage/framework/price-flow-tests/stepper.html','<!doctype html><html lang="ru"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Проверка этапов прайса</title><style>'+css+'</style><body class="admin-app-shell"><main style="padding:24px;max-width:1100px">'+sections+'</main></body></html>');
console.log('PASS: real server states produce only allowed links; blocked stages have accessible explanations');
`},bundle:true,platform:'node',format:'esm',packages:'external',outfile});
await import(pathToFileURL(outfile).href);
if(process.argv.includes('--serve'))createServer((req,res)=>{
    res.setHeader('Content-Type','text/html; charset=utf-8');res.end(readFileSync('storage/framework/price-flow-tests/stepper.html'));
}).listen(8137,'127.0.0.1',()=>console.log('Stepper fixture: http://127.0.0.1:8137'));
