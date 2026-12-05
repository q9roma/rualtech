import {build} from 'esbuild';import fs from 'node:fs';import path from 'node:path';import {pathToFileURL} from 'node:url';import React from 'react';import {renderToStaticMarkup} from 'react-dom/server';import assert from 'node:assert/strict';
const dir=fs.mkdtempSync(path.resolve('storage/app/private/chat-description-placement-'));
try {
 const out=path.join(dir,'chat.mjs');
 await build({entryPoints:['resources/js/pages/Admin/CatalogChat.tsx'],bundle:true,packages:'external',format:'esm',platform:'node',jsx:'automatic',alias:{'@':path.resolve('resources/js')},loader:{'.css':'empty','.svg':'dataurl','.png':'dataurl','.ico':'dataurl'},outfile:out,plugins:[{name:'expose-message-renderer-for-contract',setup(builder){
  builder.onLoad({filter:/pages[\\/]Admin[\\/]CatalogChat\.tsx$/},args=>({contents:fs.readFileSync(args.path,'utf8')+'\nexport {ToolCard};',loader:'tsx',resolveDir:path.dirname(args.path)}));
  builder.onResolve({filter:/^@\/components\/admin\/existing-product-description$/},()=>({path:'description-probe',namespace:'probe'}));
  builder.onLoad({filter:/.*/,namespace:'probe'},()=>({resolveDir:process.cwd(),loader:'jsx',contents:`import React from 'react';export function ExistingProductDescription({text,origin,draft}){return text?<div data-description-probe={origin}>{text}{draft}</div>:null;}`}));
 }}]});
 const {ToolCard,showAssistantAnswer}=await import(pathToFileURL(out));
 const product={id:3100,name:'Ноутбук Acer',sku:'NH.QVZCD.003',brand:'Acer',url:'/admin/products/3100',has_description:true,description_origin:'own',existing_description:'Полное текущее описание Acer. '+ 'Исходный текст. '.repeat(300),price:'380000',currency:'RUB',availability:null,stock_free:null,stock_transit:null};
 const props={showProduct:true,selectedIds:[],busy:false,onSelect:()=>{},onMore:()=>{},onApplied:()=>{},onPreview:()=>{},onSpecifications:()=>{},onSources:()=>{},onWebPhotos:()=>{},onReview:()=>{}};
 for(const card of [{kind:'specification_proposal',product},{kind:'product',product,description:'Сокращённый текст инструмента'}]){
  const html=renderToStaticMarkup(React.createElement(ToolCard,{...props,card}));
  assert.equal((html.match(/data-description-probe="own"/g)||[]).length,1);
  assert.ok(html.includes(product.existing_description));
  assert.ok(!html.includes('Сокращённый текст инструмента'));
 }
 const proposal=[{kind:'specification_proposal',proposal_id:'server-proposal',product}];
 assert.equal(showAssistantAnswer('Пригодных характеристик не найдено. Предоставьте дополнительные исходные материалы. Товар не изменён.',proposal),false);
 assert.equal(showAssistantAnswer('Пригодных характеристик не найдено. Можно добавить своё поле вручную. Товар не изменён.',proposal),false);
 assert.equal(showAssistantAnswer('Пригодных характеристик не найдено. Важное отдельное пояснение.',proposal),true);
 assert.equal(showAssistantAnswer('Пригодных характеристик не найдено. Товар не изменён.',[]),true);
 const source=fs.readFileSync('resources/js/pages/Admin/CatalogChat.tsx','utf8');
 const preview=source.slice(source.indexOf('function ChatProductPreview'),source.indexOf('function DraftEditor'));
 assert.match(preview,/data\?\.product\.description_origin==='supplier'&&data\.product\.existing_description/);
 assert.doesNotMatch(preview,/data\?\.product\.existing_description&&/);
 console.log('Message placement passed: proposal/read_product pass full own text exactly once; preview inserts supplier only.');
} finally {fs.rmSync(dir,{recursive:true,force:true});}
