# Storefront agent instructions

This file applies to the standalone storefront repository.

## V1, V2 and V5 — owner-agreed version names

All agents must use these names consistently:

- **V1 — прежний сайт**: the previous design and functionality. Its local source checkout is `D:/codex/cmteh`. On hosting it has been replaced by V2; the exact prior V1 extension is retained for rollback.
- **V2 — поисковая версия** is the search-first presentation in `D:/codex/CMTEH.RU/V2-search`. V5 replaced it on the test host on 22 December 2026. Its release history remains in `versions.V2.hosting`.
- **V5 — Ночная смена** (formerly Studio 01) covers the `shift` homepage, catalog and internal pages. The OpenCart extension lives in `Studio/opencart/extension/cmteh`. Read `Studio/README.md`. The running local copy at `D:/codex/CMTEH.RU/Studio` uses port 3196. Check which copy you are testing and sync only the intended changes before committing. Preserve the separate `axis` and `desk` concepts.
- https://test.cmteh.ru/ serves **V5** with indexing disabled. The owner's request to change V5 includes deployment to https://test.cmteh.ru/ and verification of the published result. After checks and integration into main, deploy without requesting separate confirmation. Preserve noindex and a verified rollback path. Respect any explicit limit to a local change, mockup or PR. Record verified URLs, deployment and rollback information in `D:/codex/CMTEH.RU/versions.json` under `versions.V5.hosting`. The production domain, DNS and engine migration are out of scope.
- A request naming a version applies only to that version. Do not transfer changes between versions without an explicit instruction. If a new request's target cannot be determined from its text and active context, clarify it before changing a version.
- V2 work must preserve V1's source checkout, local runtime and retained rollback copy. Shared source changes must retain V1's existing default behavior unless the owner explicitly authorizes changing it.
- Local V2 uses a separate runtime, port, test database and private storage. Do not copy production secrets or customer data.
- Preserve existing search, catalog, brands, product and warehouse offers, cart, list/file quote workflows and information pages. V2 changes presentation, not the available business functionality.
- V2's accepted homepage has search as the main element, a subtle grayscale excavator technical drawing, partner logos below search, and a compact gray link **«Проценить список или файл»**. The large colorful list-upload banner was rejected.
- The working application is OpenCart under `opencart/extension/cmteh`; the root Next.js application is a reference, not the deployed application.

Keep these definitions in this repository so agents in fresh clones and worktrees receive the same version boundaries. Local paths identify the owner's current workspace; consult the version registry for actual runtime addresses.

<!-- autopilot:start -->
## V5 · Тексты и поисковая выдача

В `Studio/opencart/extension/cmteh/system/` метод `StorefrontPages::view()` собирает модель страницы. `StorefrontCopy.php` подставляет тексты из `storefront-copy.json` при чтении известных старых значений. Изменённые редактором поля CMS сохраняют приоритет. Вложенные разделы сравниваются целиком. `StorefrontSeo.php` отвечает за метаданные и JSON-LD, `Storefront::llms()` — за `/llms.txt`.

## Проверки в PowerShell

Из `Studio` проверяем подстановки и сохранность правок редактора. Без расширения PHP `mbstring` этот тест падает.

```powershell
$ex = php -r "echo dirname(PHP_BINARY);"
php -d "extension_dir=$ex/ext" -d extension=mbstring opencart/tests/storefront-copy.php
```

Из активной Studio при работающем сайте — `npm --prefix source test`. Для проверки контактов можно сверить исходный HTML и JSON-LD на [главной](http://127.0.0.1:3196/?studio=shift) с [llms.txt](http://127.0.0.1:3196/llms.txt) без JavaScript.

Из корня репозитория запускается существующая проверка перед публикацией.

```powershell
$env:CMS_SOURCE_ROOT = 'D:/codex/temp/cmteh-opencart-cms-reference-gate'
node scripts/verify-local.mjs
```

## Правка без автопилота

Сводка работы находится в `Studio/.autopilot/PROGRESS.md`. Перед ручной правкой можно сопоставить её с историей изменений нужного файла.

## История git

В сообщениях коммитов `Autopilot-Run` обозначает запуск, `Requirements` перечисляет связанные требования. Из корня репозитория так можно найти изменения по R04.

```powershell
git log --format='%h %s%n%b' --all-match --grep='^Autopilot-Run: 2026-12-22-v5-seo-geo$' --grep='^Requirements: .*R04' -- Studio
```
<!-- autopilot:end -->

## Primary rule

The storefront is **headless and design-swappable**.

A design/redesign task MUST NOT change commerce behavior, data contracts, Directus integration, URLs, query semantics, request/lead logic, storage keys, or API routes unless the user explicitly asks for those changes.

Think in four layers:

1. **Data** — Directus / commerce APIs / mock adapters.
2. **Domain** — product, brand, category, RFQ/request behavior.
3. **View model** — stable data passed into UI components.
4. **Presentation** — layout, typography, colors, spacing, animation, imagery.

A normal redesign should touch layer 4 only.

## Protected storefront contracts

Do not casually change:

- `lib/directus.ts`
- `lib/catalog.ts`
- `lib/types.ts`
- `hooks/**` — search, request storage/import and lead submission behavior
- `app/api/**`
- Directus endpoint paths
- product/brand route params
- `smtechno-request` localStorage key
- request idempotency behavior
- product identity/search semantics
- URL structure

If a design cannot be implemented without changing one of these, stop and explain why before editing it.

## Design surfaces

For design work, prefer changing only:

- `app/theme.css` — canonical visual tokens
- `app/globals.css`
- `components/Header.tsx`
- `components/Footer.tsx`
- presentational components such as ProductCard/SearchBox
- page composition in `app/**/page.tsx`
- static visual assets

Keep data reads and writes intact.

## One design system, all pages

Every route must use the same visual language:

- header
- footer
- typography
- color tokens
- radius
- spacing
- buttons
- form controls
- product cards
- empty/error/loading states

Do not invent a new header or unrelated visual system per page.

## Desktop and mobile are mandatory

Every redesign must be reviewed at minimum at:

- 1440px desktop
- 1024px tablet
- 390px mobile

Mobile is not a shrunken desktop. Navigation, catalog, filters, forms, product page, and request flow may recompose while preserving the same data and routes.

## CMS-driven content

Do not hard-code business data into visual components if it belongs in CMS or catalog data.

Examples:

- product name
- SKU/article
- brand
- price
- availability
- images
- descriptions
- SEO
- company contacts
- page content

A design must accept the same dynamic values even when text lengths, image aspect ratios, prices, or stock states differ.

## Redesign workflow

When the user says "change the design", "new visual style", "make it like X", or similar:

1. Read this file and `DESIGN-CONTRACT.md`.
2. Inspect the current design and the user's reference.
3. Preserve all protected contracts.
4. Define/update visual tokens.
5. Redesign shared components first.
6. Apply the system to every route.
7. Verify desktop + mobile.
8. Verify long/short content and missing images.
9. Verify search, brand links, product links, request list, and forms still work.
10. Report any business/data change separately from visual changes.

## Definition of a safe design-only change

A design-only PR should ideally show:

- no changes under `app/api/**`
- no changes to Directus schema or CMS
- no changes to database/infrastructure
- no changes to data adapters unless explicitly required
- visual/component/page-layout files only

## Local checks

Follow the local verification policy in README.md: run `node scripts/verify-local.mjs` from the repository root before pushing or merging into `main`. Do not add GitHub Actions or CI-specific browser matrices. Keep only short critical Chromium E2E journeys, backend/route integration coverage and a minimal set of domain unit tests; avoid tests of source strings, visual markup and helper call counts. Additional browser/visual checks are scoped to the change, not a permanent copy of every test in every browser.

## Dynamic-data stress cases

Any design must remain usable with:

- SKU of 4 to 40+ characters
- title of 20 to 160+ characters
- price hidden / fixed / on request
- in stock / on request / out of stock
- no image
- portrait image
- wide image
- 0, 1, or many specifications
- long descriptions
- 1 to many brands/categories
- empty search results
- 100k+ product catalog

## Never do this

- clone data into UI files just to make a design easier
- create brand-specific duplicated page code when a dynamic route can serve all brands
- duplicate desktop and mobile apps
- put Directus tokens in client code
- redesign by replacing real UI with screenshots
- rewrite the commerce layer during a visual-only task
