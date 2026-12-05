import { build } from 'esbuild';
import { resolve } from 'node:path';
import { pathToFileURL } from 'node:url';

const outfile=resolve('storage/framework/price-flow-tests/render-check.mjs');
await build({stdin:{resolveDir:process.cwd(),loader:'tsx',contents:String.raw`
import React from 'react';
import assert from 'node:assert/strict';
import { renderToStaticMarkup } from 'react-dom/server';
import { PhotoQueueContent } from './resources/js/pages/Admin/PhotoQueue';
const base={uploadId:'session-B',tasks:{data:[],total:0,current_page:1,last_page:1,prev_page_url:null,next_page_url:null},filters:{search:'',status:''},lastRun:null,assigned:0,existing:2,assignedImageCount:0};
const render=props=>renderToStaticMarkup(React.createElement(PhotoQueueContent,{...base,...props})).replace(/<!--.*?-->/g,'');
const empty=render({counts:{not_started:5},total:5,completed:0});
assert.match(empty,/Поиск ещё не запускался/);assert.match(empty,/Обработано 0 из 0 выбранных товаров/);
assert.doesNotMatch(empty,/Поиск завершён/);
const partial=render({counts:{review:1,failed:1,not_started:3},total:5,completed:2});
assert.match(partial,/Обработано 2 из 2 выбранных товаров/);assert.match(partial,/Ошибки/);
assert.match(partial,/Назначены в этой сессии: 0 товаров \(0 изображений\)/);
assert.match(partial,/Существующие фото: 2 товаров/);
const active=render({counts:{processing:1,not_started:4},total:5,completed:0});
assert.match(active,/Ищем фотографии/);assert.match(active,/Обработано 0 из 1 выбранных товаров/);
const global=render({uploadId:undefined,counts:{review:2},total:2,completed:2});
assert.match(global,/Общая очередь считает задания всех сессий/);assert.match(global,/из 2 заданий/);
console.log('PASS: not started, selected subset, partial errors, existing media, product/task units');
`},bundle:true,platform:'node',format:'esm',packages:'external',outfile,loader:{'.svg':'file','.png':'file','.ico':'file'}});
await import(pathToFileURL(outfile).href);
