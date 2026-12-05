import {build} from 'esbuild';import fs from 'node:fs';import path from 'node:path';import {pathToFileURL} from 'node:url';import React from 'react';import {renderToStaticMarkup} from 'react-dom/server';import assert from 'node:assert/strict';
const dir=fs.mkdtempSync(path.resolve('storage/app/private/backlog-panel-check-'));
try {
 const out=path.join(dir,'panel.mjs');await build({entryPoints:['resources/js/components/admin/description-backlog-panel.tsx'],bundle:true,packages:'external',format:'esm',platform:'node',jsx:'automatic',alias:{'@':path.resolve('resources/js')},outfile:out});
 const {DescriptionBacklogPanel}=await import(pathToFileURL(out));
 const props={conversationId:'test',available:true,onBack:()=>{},onChanged:()=>{},onOpenDraft:()=>{}};
 const main=renderToStaticMarkup(React.createElement(DescriptionBacklogPanel,props));
 assert.match(main,/aria-label="Бэклог описаний"/);assert.match(main,/Поиск товаров в бэклоге/);assert.doesNotMatch(main,/Закрыть бэклог/);
 const detail=renderToStaticMarkup(React.createElement(DescriptionBacklogPanel,{...props,detail:React.createElement('div',null,'Источник выбранного товара')}));
 assert.match(detail,/Источник выбранного товара/);assert.doesNotMatch(detail,/Вернуться к списку бэклога/);assert.match(detail,/description-backlog-list" hidden=""/);assert.match(detail,/Поиск товаров в бэклоге/);
 const chat=fs.readFileSync('resources/js/pages/Admin/CatalogChat.tsx','utf8');assert.doesNotMatch(chat,/setBacklogOpen|backlogOpen|>Бэклог<\/Button>/);assert.match(chat,/backlogMode&&<DescriptionBacklogPanel/);assert.match(chat,/!backlogMode&&detailPanels/);
 const css=fs.readFileSync('resources/css/catalog-chat.css','utf8');assert.match(css,/data-backlog='true'[^}]+catalog-chat-conversation-pane\s*\{ display:flex/);
 console.log('Backlog panel contract passed: permanent mode, no close/toggle, internal details preserve list, responsive conversation remains available.');
}finally{fs.rmSync(dir,{recursive:true,force:true});}
