# Provider marks

Official site favicons and the REG.ru header wordmark, obtained on 2026-11-15. Used only beside service names; not evidence of a partnership. No third-party request is made by the UI.

These byte-for-byte copies of the existing public marks are imported by `catalog-api-usage.tsx` with Vite `?url&no-inline`. Client builds emit all six files into `public/build/assets` with content hashes. Include this source directory in source snapshots and the complete `public/build` in releases. Missing source files now fail the build. Separate files avoid depending on CSP permission for data URLs. The old public copies remain for compatibility with previously built clients.

| File | Official page that declares the asset | Asset URL |
| --- | --- | --- |
| yandex.png | https://yandex.ru | https://yastatic.net/s3/home-static/_/nova3/B5CxuyJ3.png |
| alice.svg | https://alice.yandex.ru | https://yastatic.net/s3/alicestatic/_/v2/static/media/favicon.ccd06125.svg |
| reg.svg | https://help.reg.ru | Inline SVG inside the header link to https://reg.ru (unchanged paths/viewBox); fill `#181818` copied from `._logo_thegq_94 path` in https://showcase-static.reg.ru/_nuxt/blocks/assets/sc-header-Ccnddwjo.css |
| deepseek.ico | https://www.deepseek.com | https://www.deepseek.com/favicon.ico |
| tavily.svg | https://tavily.com | https://tavily.com/icon.svg?icon.0v6b1ltlljvdd.svg |
| wikidata.png | https://www.wikidata.org/wiki/Wikidata:Main_Page | https://www.wikidata.org/static/apple-touch/wikidata.png |

Alice is available in the presentation registry for an actual `alice` provider. The current generative search endpoint is recorded as Yandex Search API and retains Yandex branding; adding a logo does not imply a new integration. DeepSeek identifies the model within a REG.ru call, not a second billed service. Unknown providers and failed logo loads use a neutral globe. Website/Wikidata source reads are excluded from the compact API view; their internal history is unchanged. All marks are decorative with empty alt text; service names remain accessible.
