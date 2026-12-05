import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { fileURLToPath } from 'node:url';

const root = fileURLToPath(new URL('../', import.meta.url));
const php = process.platform === 'win32' ? `${root}.tools/php84/php.exe` : 'php';
const directions = JSON.parse(execFileSync(php, ['-r', 'echo json_encode(require "config/directions.php");'], { cwd: root, encoding: 'utf8' }));
const navigation = { home: '/', services: '/services', catalog: '/products', blog: '/blog', pages: [] };
const cards = Object.entries(directions).map(([slug, item]) => ({ slug, ...item, url: `/services/${slug}` }));
const endpoint = process.env.SERVICE_SSR_URL || 'http://127.0.0.1:13714/render';
async function render(props, query = '') {
    const response = await fetch(endpoint, { method: 'POST', headers: { 'Content-Type': 'application/json' }, signal: AbortSignal.timeout(15000), body: JSON.stringify({ component: 'services/direction', url: props.directionUrl + query, version: null, clearHistory: false, encryptHistory: false, props: { ...props, navigation, contactUrl: '/contact', commerceEnabled: false } }) });
    assert.equal(response.status, 200);
    const { body } = await response.json();
    assert.equal(typeof body, 'string');
    assert.equal((body.match(/<h1[ >]/g) || []).length, 1, 'Exactly one page title');
    return body;
}
for (const [slug, item] of Object.entries(directions)) {
    const props = { ...item, directionKey: slug, directionUrl: `/services/${slug}`, selectedCollection: '', sections: item.groups.map(group => ({ ...group, total: 0, products: [], pagination: null, url: `/services/${slug}?collection=${group.key}` })), directions: cards.filter(card => card.slug !== slug) };
    const empty = await render(props);
    assert.equal((empty.match(/class="service-scenario /g) || empty.match(/class="[^"]*service-scenario[ "']/g) || []).length, 3, slug);
    assert.equal((empty.match(/<details>/g) || []).length, 3, slug);
    assert.ok(empty.includes('Подбор по запросу') && empty.includes('Добавить контакты'), slug);
    assert.ok(empty.includes(item.brief), slug);
    assert.ok(empty.includes('id="on-request"'), slug);
    for (const group of item.groups) assert.ok(empty.includes(group.title), `${slug}: missing ${group.key}`);
    const section = props.sections[0];
    const product = { id: 1, name: 'SSR: тестовая позиция', url: '/products/ssr-fixture', category: null, brand: null, sku: 'SSR', image: null, images: [], formattedPrice: 'По запросу', availability: 'on_request' };
    const populated = { ...props, sections: [{ ...section, total: 25, products: [product] }, ...props.sections.slice(1)] };
    if (slug === 'servers-storage') {
        populated.sections[1] = { ...props.sections[1], total: 1, products: [product] };
        populated.exampleBundle = { formattedTotal: '100,00 ₽', items: [{ sku: 'DS423', label: 'NAS', quantity: 1, product }] };
    }
    const preview = await render(populated);
    assert.ok(preview.includes('Вся подборка') && preview.includes('SSR: тестовая позиция'), slug);
    assert.ok(preview.includes(`href="${section.url.replaceAll('&', '&amp;')}"`), slug);
    if (slug === 'servers-storage') assert.ok(preview.includes('К NAS подберём диски и ИБП'), 'Preserve server bundle');
    const collection = await render({ ...populated, selectedCollection: section.key, sections: [{ ...populated.sections[0], pagination: { current_page: 2, last_page: 2, prev_page_url: section.url, next_page_url: null } }, ...props.sections.slice(1)] }, `?collection=${section.key}&page=2`);
    assert.ok(collection.includes('aria-label="Пагинация"') && collection.includes('aria-current="page"'), slug);
    assert.ok(!collection.includes('id="service-scenarios-title"') && !collection.includes('<details>'), 'Collection stays focused on products');
    console.log(`${slug}: empty page, populated preview, collection pagination — OK`);
}
