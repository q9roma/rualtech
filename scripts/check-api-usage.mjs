// Render the real component with an inline popover stub: checks labels/data, not browser layout.
import { build } from 'esbuild';
import fs from 'node:fs';
import path from 'node:path';
import { pathToFileURL } from 'node:url';
import React from 'react';
import { renderToStaticMarkup } from 'react-dom/server';
import assert from 'node:assert/strict';

const parent = path.resolve('storage/app/private');
fs.mkdirSync(parent, { recursive: true });
const temporary = fs.mkdtempSync(path.join(parent, 'api-usage-check-'));
try {
    const out = path.join(temporary, 'component.mjs');
    await build({
        entryPoints: ['resources/js/components/admin/catalog-api-usage.tsx'], bundle: true, packages: 'external',
        format: 'esm', platform: 'node', jsx: 'automatic', alias: { '@': path.resolve('resources/js') },
        loader: { '.css': 'empty', '.svg':'file', '.png':'file', '.ico':'file' }, outfile: out,
        plugins: [{ name: 'inline-popover-for-text-check', setup(builder) {
            builder.onResolve({ filter: /^@\/components\/ui\/popover$/ }, () => ({ path: 'popover', namespace: 'text-check' }));
            builder.onLoad({ filter: /.*/, namespace: 'text-check' }, () => ({ resolveDir: process.cwd(), contents: `
                import React from 'react';
                export const Popover = ({children}) => React.createElement(React.Fragment,null,children);
                export const PopoverTrigger = Popover;
                export const PopoverContent = ({children}) => React.createElement('div',null,children);
            ` }));
        } }],
    });
    const { CatalogApiUsage, ApiMoneyText } = await import(pathToFileURL(out));
    const base = {service:'reg',tool:'chat.completions',destination:'ai.reg.cloud',model:'deepseek-v4.1-flash',requests:1,
        failed_requests:0,unpriced_requests:0,known_cost_rub:1.5,estimated_cost_rub:1.5,input_tokens:1000,output_tokens:500,credits:0};
    const render = rows => renderToStaticMarkup(React.createElement(CatalogApiUsage, { usage: {
        rows, requests:rows.reduce((sum,row)=>sum+row.requests,0),failed_requests:0,unpriced_requests:0,known_cost_rub:0,estimated_cost_rub:0,currency:'RUB',
    }}));
    const plain = html => html.replace(/<[^>]*>/g, '').replaceAll('&#x27;', "'");
    const mixedMoney=renderToStaticMarkup(React.createElement(ApiMoneyText,{value:'Частично ≈ 12,00 ₽ + < 0,01 USD'}));
    assert.equal(mixedMoney,'Частично ≈ <span class="catalog-api-money">12,00 ₽</span> + <span class="catalog-api-money">&lt; 0,01 USD</span>');
    assert.equal(renderToStaticMarkup(React.createElement(ApiMoneyText,{value:'1\u00a0234,50 ₽'})),'<span class="catalog-api-money">1\u00a0234,50 ₽</span>');
    assert.equal(renderToStaticMarkup(React.createElement(ApiMoneyText,{value:'Стоимость не рассчитана'})),'Стоимость не рассчитана');
    const usageCss=fs.readFileSync('resources/css/catalog-api-usage.css','utf8');
    assert.match(usageCss,/\.catalog-api-money\s*\{[^}]*white-space:nowrap/);
    assert.match(usageCss,/\.catalog-api-row-heading\s*\{[^}]*flex-wrap:wrap/);
    assert.equal(render([]), '');
    assert.equal(render([{...base,requests:0,known_cost_rub:0,estimated_cost_rub:0}]), '');
    const emptyUsage={rows:[],requests:0,failed_requests:0,unpriced_requests:0,known_cost_rub:0,estimated_cost_rub:0,currency:'RUB'};
    assert.equal(renderToStaticMarkup(React.createElement(CatalogApiUsage,{usage:emptyUsage,scope:'conversation'})), '');
    assert.notEqual(renderToStaticMarkup(React.createElement(CatalogApiUsage,{usage:{...emptyUsage,unrecorded_turns:1,estimated_cost_rub:null}})), '');
    const unknown = {...base,service:'yandex',tool:'web.search',model:null,estimated_cost_rub:null,known_cost_rub:0,unpriced_requests:1};
    const partial = render([base,unknown]);
    assert.match(partial,/data-slot="scroll-area-viewport"/);
    assert.match(partial,/aria-label="Подробности использования API"/);
    assert.doesNotMatch(partial,/data-orientation="horizontal"/);
    assert.match(plain(partial), /Частично ≈ 1,50 ₽/);
    assert.match(plain(partial), /Нет оценки/);
    assert.doesNotMatch(plain(partial), /\?/);
    const known = plain(render([base]));
    assert.match(known, /≈ 1,50 ₽/);assert.doesNotMatch(known, /Частично|Нет оценки|не рассчитана/);
    const noPrice = plain(render([unknown]));
    assert.match(noPrice, /Нет оценки/);assert.match(render([unknown]), /disabled/);assert.doesNotMatch(render([unknown]), /Расчёт стоимости/);assert.doesNotMatch(noPrice, /0 ₽|\?/);
    const deepseek={...base,service:'deepseek',model:'deepseek-flash',known_cost_rub:0,estimated_cost_rub:null,known_cost_usd:0.0000924,usd_requests:1,cache_hit_tokens:800,cache_miss_tokens:200,pricing:[{source:'https://api-docs.deepseek.com/quick_start/pricing/',checked_at:'2026-11-22',currency:'USD',cache_hit_per_million_usd:0.003,cache_miss_per_million_usd:0.15,output_per_million_usd:0.6,band:'off_peak'}]};
    assert.match(plain(render([deepseek])),/&lt; 0,01 USD/);assert.match(plain(render([deepseek])),/Расчёт стоимости/);assert.doesNotMatch(plain(render([deepseek])),/Нет оценки/);
    assert.match(plain(render([deepseek,base,unknown])),/Частично ≈ 1,50 ₽ \+ &lt; 0,01 USD/);
    assert.match(plain(render([{...deepseek,known_cost_usd:1.234567}])),/1,23 USD/);
    assert.match(plain(render([{...deepseek,known_cost_usd:0}])),/0 USD/);
    assert.match(plain(render([{...deepseek,known_cost_usd:0.0000000001}])),/&lt; 0,01 USD/);
    const rub={...deepseek,known_cost_rub:0.069788,estimated_cost_rub:0.069788,unconverted_cost_usd:0,unconverted_usd_requests:0,pricing:deepseek.pricing.map(rate=>({...rate,exchange_rate:{rate:93.05,effective_date:'2026-11-21',fetched_at:'2026-11-22T12:00:00+03:00',source:'https://www.cbr.ru/scripts/XML_daily.asp'}}))};
    const rubHtml=render([rub]);const rubTrigger=rubHtml.split('</button>')[0];assert.match(rubTrigger,/0,07 ₽/);assert.doesNotMatch(rubTrigger,/USD/);assert.match(plain(rubHtml),/Курс ЦБ: 1 USD = 93,05 ₽/);assert.match(plain(rubHtml),/Исходная стоимость: &lt; 0,01 USD/);
    const reserve={...rub,pricing:rub.pricing.map(rate=>({...rate,exchange_rate:{...rate.exchange_rate,basis:'exchangerate_api_reference_rate',source:'https://open.er-api.com/v6/latest/USD'}}))};
    const reserveHtml=render([reserve]);assert.match(plain(reserveHtml),/Справочный курс ExchangeRate-API/);assert.ok(reserveHtml.includes('href="https://www.exchangerate-api.com"'));assert.doesNotMatch(plain(reserveHtml),/Курс ЦБ/);
    const mixedFx=plain(render([rub,deepseek]));assert.match(mixedFx,/0,07 ₽ \+ &lt; 0,01 USD/);
    const free = plain(render([{...base,estimated_cost_rub:0,known_cost_rub:0}]));
    assert.match(free, /0 ₽/);assert.doesNotMatch(free, /Нет оценки|Учтено/);
    const withSources = render([base,{...base,service:'website',requests:9,destination:'source.example'},
        {...base,service:'wikidata',requests:4},{...unknown,service:'tavily',requests:2}]);
    assert.match(withSources, /Использование API: 3 обращений/);
    assert.match(withSources, /DeepSeek через REG.ru/);assert.match(withSources, /deepseek-[^"/]+\.ico/);assert.match(withSources, /tavily-[^"/]+\.svg/);
    assert.doesNotMatch(withSources, /source\.example|wikidata/);
    assert.equal(renderToStaticMarkup(React.createElement(CatalogApiUsage, {})), '');
    console.log('API usage regression passed: partial/known/unknown/zero prices, no question marker, API-only counts, logos and permissions.');
} finally {
    // Only remove the temporary directory created above, inside the intended private workspace.
    assert.equal(path.dirname(temporary), parent);
    fs.rmSync(temporary, { recursive: true, force: true });
}
