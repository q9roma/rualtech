import { build } from 'esbuild';
import { pathToFileURL } from 'node:url';
import { resolve } from 'node:path';

const outfile = resolve('storage/app/private/description-claims-render-check.mjs');
await build({
    stdin: { contents: String.raw`
import React from 'react';
import {existsSync,readFileSync,writeFileSync} from 'node:fs';
import { renderToStaticMarkup } from 'react-dom/server';
import assert from 'node:assert/strict';
import { DescriptionConfidence, DescriptionReviewContent, descriptionClaims } from './resources/js/components/admin/description-confidence';
import { ProductDescriptionAssistant } from './resources/js/components/admin/product-description-assistant';
const render = props => renderToStaticMarkup(React.createElement(DescriptionConfidence, props));
const legacy = render({draft:'Корпус поддерживает 180 мм.',uncertain:['180 мм.']});
assert.doesNotMatch(legacy,/Проверка не выполнена/);
assert.match(legacy,/aria-label="Требует проверки:/);
assert.doesNotMatch(legacy,/<details/);
assert.match(legacy,/title="Требует проверки:/);
assert.ok(descriptionClaims('Новый текст.',null,['Старая фраза']).some(c=>c.text==='Старая фраза'&&!c.matched));
const unknown=render({draft:'Текст без метаданных.'});assert.match(unknown,/data-description-review="general"/);assert.doesNotMatch(unknown,/aria-label="Требует проверки:/);
assert.match(render({draft:'Исправленный.',originalText:'Прежний.',uncertain:['Прежний.']}),/Текст изменён/);
const assessment={version:1,state:'current',text:'Предел 180 мм.',claims:[{text:'Предел 180 мм.',status:'contradicted',matched:true,reason:'В источнике указан предел 165 мм.',evidence:[{id:'source',url:'https://example.org/spec',quote:'Предел 165 мм.'}]}]};
const modern=render({draft:assessment.text,assessment});
assert.match(modern,/Противоречит источникам/);
const panel=renderToStaticMarkup(React.createElement(DescriptionReviewContent,{review:{claims:assessment.claims,index:0,unknown:false,stale:false}}));
assert.match(panel,/href="https:\/\/example.org\/spec"/);
assert.match(panel,/В источнике указан предел 165 мм/);
assert.doesNotMatch(modern,/<details/);
assert.doesNotMatch(render({draft:'Изменённый текст.',assessment}),/aria-label="Противоречит источникам:/);
const form=renderToStaticMarkup(React.createElement(ProductDescriptionAssistant,{configuredMode:'ai',productId:1,name:'Корпус',brand:'',specifications:[],onApply:()=>{},initialDraft:{product_id:1,draft:'Предел 180 мм.',mode:'ai',notice:'',facts:{name:'Корпус',brand:'',specifications:[]},uncertain:['180 мм.']}}));
assert.doesNotMatch(form,/Проверка не выполнена/);
assert.match(form,/aria-label="Требует проверки:/);
const broadText='Первое предложение. Второе предложение.';
const broadAssessment={version:1,state:'current',text:broadText,claims:broadText.split(' ').length?[
{text:'Первое предложение.',status:'needs_review',matched:true,reason:'Проверка не охватила всё предложение.',evidence:[]},
{text:'Второе предложение.',status:'needs_review',matched:true,reason:'Проверка не охватила всё предложение.',evidence:[]}
]:[]};
const broadMarkup=render({draft:broadText,assessment:broadAssessment});
assert.match(broadMarkup,/Оценка не сохранена/);assert.doesNotMatch(broadMarkup,/aria-label="Требует проверки:/);
const conflictMarkup=render({draft:broadText,assessment:{...broadAssessment,claims:[...broadAssessment.claims,{text:'Первое',status:'contradicted',matched:true,reason:'В источнике указано другое.',evidence:[]}]}});
assert.match(conflictMarkup,/aria-label="Противоречит источникам:/);
assert.doesNotMatch(render({draft:'Текст.',originalText:'Текст.',confidence:82}),/82%/);
const rated={...assessment,review_status:'completed',source_coverage:{score:50,method:'supported_text_characters',supported_characters:5,total_characters:10},confidence_rating:{version:1,score:84,reason:'Совпадает с материалами выбранной модели.',text_hash:'hash',sources_hash:'sources',source_ids:['source']}};
assert.match(render({draft:assessment.text,assessment:rated}),/50%/);
const changedRating=render({draft:'Изменено.',assessment:rated});assert.doesNotMatch(changedRating,/84%/);assert.match(changedRating,/Текст изменён/);
assert.match(render({draft:assessment.text,assessment:{...rated,confidence_rating:{...rated.confidence_rating,score:null,reason:'Проверка не завершена.'}}}),/50%/);
assert.doesNotMatch(render({draft:'Новый.',originalText:'Старый.',confidence:82}),/82%/);
assert.doesNotMatch(render({draft:'Текст.',confidence:null}),/0%|100%/);
assert.doesNotMatch(broadMarkup,/Подробнее|<details/);
const twoClaims=[
{text:'Кулер 180 мм',status:'contradicted',matched:true,reason:'Высота ограничена 165 мм.',evidence:[{id:'cooler',url:'https://example.org/cooler',quote:'Максимум 165 мм'}]},
{text:'Два USB',status:'needs_review',matched:true,reason:'Количество разъёмов расходится.',evidence:[{id:'usb',url:'https://example.org/usb',quote:'Один USB'}]}
];
const selectPanel=index=>renderToStaticMarkup(React.createElement(DescriptionReviewContent,{review:{claims:twoClaims,index,unknown:false,stale:false}}));
const firstPanel=selectPanel(0),secondPanel=selectPanel(1);
assert.match(firstPanel,/Высота ограничена 165 мм/);assert.match(firstPanel,/example.org\/cooler/);assert.doesNotMatch(firstPanel,/example.org\/usb/);
assert.match(secondPanel,/Количество разъёмов расходится/);assert.match(secondPanel,/example.org\/usb/);assert.doesNotMatch(secondPanel,/Высота ограничена 165 мм|example.org\/cooler/);
const timeoutPanel=renderToStaticMarkup(React.createElement(DescriptionReviewContent,{review:{claims:broadAssessment.claims,index:1,unknown:false,stale:false}}));
assert.match(timeoutPanel,/общий пробел проверки/);assert.doesNotMatch(timeoutPanel,/Основание|Проверяемая цитата отсутствует|<blockquote/);
const fixturePath='storage/app/private/description-review-real-fixture.json';
if(existsSync(fixturePath)){
 const fixture=JSON.parse(readFileSync(fixturePath,'utf8'));const actual=render(fixture);
 assert.match(actual,/data-description-review="general"/);assert.doesNotMatch(actual,/border-l-2 border-primary/);assert.match(actual,/Оценка не сохранена/);
 assert.doesNotMatch(actual,/0%|100%/);
 writeFileSync('storage/app/private/description-review-real-render.html',actual);
}
const doubt=render({draft:'USB.',assessment:{version:1,state:'current',text:'USB.',review_status:'completed',source_coverage:{score:0,method:'supported_text_characters',supported_characters:0,total_characters:3},claims:[{text:'USB.',status:'needs_review',matched:true,reason:'Разъём не указан.',evidence:[]}]}});
assert.match(doubt,/description-review-uncertain/);assert.match(doubt,/aria-label="Требует проверки: USB/);assert.match(doubt,/title="Требует проверки: Разъём не указан/);
assert.match(doubt,/<span role="button" tabindex="0"/);assert.doesNotMatch(doubt,/<button[^>]*description-review-uncertain/);
const mixedText='Подключение USB, корпус алюминиевый, масса 100 г.';
const mixed=render({draft:mixedText,assessment:{version:1,state:'current',text:mixedText,claims:[
 {text:'Подключение USB',status:'confirmed',matched:true,reason:'Указано в источнике.',evidence:[{id:'usb',quote:'USB'}]},
 {text:'корпус алюминиевый',status:'needs_review',matched:true,reason:'Материал не указан.',evidence:[]},
 {text:'масса 100 г',status:'contradicted',matched:true,reason:'В источнике 120 г.',evidence:[{id:'mass',quote:'120 г'}]}
]}});
assert.equal((mixed.match(/description-review-uncertain/g)||[]).length,2);
assert.match(mixed,/title="Требует проверки: Материал не указан/);assert.match(mixed,/title="Противоречит источникам: В источнике 120 г/);
assert.match(mixed,/<span>Подключение USB, <\/span>/);
const failure=render({draft:'USB.',assessment:{version:1,state:'current',text:'USB.',review_status:'failed',review_error:'provider_unavailable',source_coverage:null,claims:[]}});assert.match(failure,/Сервис оценки не ответил/);assert.doesNotMatch(failure,/0%|100%/);
console.log('PASS: legacy, unknown, unmatched, stale, current evidence, disclosure linkage, product form');
`, resolveDir: process.cwd(), loader: 'tsx' },
    bundle: true, platform: 'node', format: 'esm', packages: 'external', outfile,
    loader: {'.css':'empty','.svg':'file','.png':'file','.ico':'file'},
});
await import(pathToFileURL(outfile).href);

