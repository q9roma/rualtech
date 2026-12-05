import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import { transform } from 'esbuild';

const source = (await readFile('resources/js/components/admin/source-provider.tsx', 'utf8'))
    .replace(/^import (\w+) from '[^']+';/gm, (_, name) => `const ${name} = '${name}';`);
const { code } = await transform(source, { loader: 'tsx', format: 'cjs', jsxFactory: 'element' });
const module = { exports: {} };
const element = (type, props, ...children) => ({ type, props, children: children.flat(Infinity) });
new Function('module', 'exports', 'element', code)(module, module.exports, element);
const render = source => module.exports.SourceProvider({ source });
assert.equal(render({}), null);
assert.equal(render({ retrieval: { provider: 'deepseek' }, model: 'deepseek' }), null);
assert.equal(render({ search_provider: 'unknown' }), null);
assert.equal(render({ search_provider: 'yandex', retrieval: { provider: 'deepseek' } }).children[0].props.alt, 'Найдено через Яндекс');
const both = render({ search_provider: 'deepseek', search_providers: ['deepseek', 'yandex'] });
assert.equal(both.children.length, 2);
assert.deepEqual(both.children.map(child => child.props.alt), ['Найдено через DeepSeek', 'Найдено через Яндекс']);
console.log('Source logos: saved discovery only, unknown/legacy omitted, fetch ignored, multiple providers deduplicated.');
