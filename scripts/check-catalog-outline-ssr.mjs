import assert from 'node:assert/strict';
import { readFile, unlink } from 'node:fs/promises';
import { fileURLToPath } from 'node:url';
import { build } from 'esbuild';
const output=new URL('./.catalog-outline-ssr-check.mjs',import.meta.url);
try {
    await build({
        stdin:{contents:`import React from 'react'; import {renderToString} from 'react-dom/server'; import {CatalogConversationOutline} from './resources/js/components/admin/catalog-conversation-outline'; export default renderToString(React.createElement(CatalogConversationOutline,{conversationId:'ssr-check',revision:'[]',onNavigate:()=>{}}));`,resolveDir:process.cwd(),loader:'tsx'},
        bundle:true,platform:'node',format:'esm',packages:'external',jsx:'automatic',
        alias:{'@':fileURLToPath(new URL('../resources/js',import.meta.url))},loader:{'.css':'empty'},outfile:fileURLToPath(output)
    });
    const {default:html}=await import(output.href);
    assert.match(html,/catalog-outline-rail/);
    assert.doesNotMatch(html,/<button|<svg|<h2|catalog-outline-menu|catalog-outline-popup/);
    const css=await readFile(new URL('../resources/css/catalog-conversation-outline.css',import.meta.url),'utf8');
    assert.doesNotMatch(css,/@media|catalog-outline-menu|\.catalog-outline-rail\s*\{[^}]*display:\s*none/);
    assert.match(css,/\.catalog-chat-history-frame\s*\{[^}]*position:\s*relative/);
    assert.match(css,/\.catalog-outline\s*\{[^}]*position:\s*absolute/);
    assert.match(css,/\.catalog-outline\s*\{[^}]*top:\s*24px;[^}]*bottom:\s*24px;[^}]*justify-content:\s*center/);
    assert.match(css,/\.catalog-outline-rail\s*\{[^}]*min-height:\s*0;[^}]*max-height:\s*100%;[^}]*overflow-y:\s*auto/);
    const page=await readFile(new URL('../resources/js/pages/Admin/CatalogChat.tsx',import.meta.url),'utf8');
    assert.match(page,/<div className="catalog-chat-history-frame"><CatalogConversationOutline/);
    assert.match(page,/<\/ScrollArea><\/div>\s*<div className="catalog-chat-composer/);
    console.log('PASS: initial SSR has no icon/button/heading; rail is centered in the history viewport, bounded for long lists, and outside composer. Browser geometry not tested.');
} finally {await unlink(output).catch(()=>{});}
