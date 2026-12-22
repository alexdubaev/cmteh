import assert from 'node:assert/strict';
import { createRequire } from 'node:module';
import { resolve, join } from 'node:path';
import { readFile, mkdir } from 'node:fs/promises';
const base = new URL(process.env.CMTEH_BROWSER_BASE || 'http://127.0.0.1:3170');
assert.ok(base.protocol === 'http:' && ['127.0.0.1','localhost','[::1]'].includes(base.hostname) && !base.username && !base.password, 'Isolated local runtime required');
const require = createRequire(resolve(process.env.CMTEH_BROWSER_TOOLING || 'D:/codex/cmteh', 'package.json'));
const { chromium } = require('playwright');
const browser = await chromium.launch();
const context = await browser.newContext({ baseURL: base.href });
// Isolate decorative third-party fonts so functional admin tests stay local.
await context.route(url => ['fonts.googleapis.com', 'fonts.gstatic.com'].includes(url.hostname), route => route.abort());
const publicContext = await browser.newContext({ baseURL: base.href });
const page = await context.newPage();
const shop = await publicContext.newPage();
page.setDefaultTimeout(10000);
shop.setDefaultTimeout(10000);
const password = (await readFile(process.env.CMTEH_ADMIN_PASSWORD_FILE, 'utf8')).trim();
const suffix = Date.now().toString(36) + Math.random().toString(36).slice(2,6);
const own = [];
let token;
let homeRestore;
let siteRestore;
let creation = 0;
const editor = (type, extra='') => `/admin/index.php?route=extension/cmteh/module/cmteh_catalog&user_token=${token}&type=${type}${extra}`;
const edit = async (type,id) => page.goto(editor(type, '&id='+encodeURIComponent(id)));
const field = name => page.locator(`#cmteh-editor [name="${name}"]`);
const save = async () => {
  await page.locator('#cmteh-editor > button[type=submit]').click();
  await page.waitForLoadState('domcontentloaded');
  const errors = await page.locator('.alert-danger').allTextContents();
  assert.equal(errors.length,0, 'Named form save rejected: '+errors.join(' ').slice(0,350));
  await page.getByText('Запись сохранена', {exact:true}).waitFor();
};
const rich = async (name,text) => {
  const body = page.frameLocator(`#cke_field-${name} iframe`).locator('body');
  await body.fill(text);
};
const create = async (type, values) => {
  const identity = `${suffix}-${++creation}`;
  const id = `browser-${type}-${identity}`;
  const slug = `browser-${type}-${identity}`;
  await page.goto(editor(type,'&new=1'));
  await field('id').evaluate((node,value)=>node.value=value,id);
  if (await field('slug').count()) await field('slug').fill(slug);
  for (const [name,value] of Object.entries(values)) {
    const input = field(name);
    if (await input.evaluate(node=>node.tagName==='SELECT')) await input.selectOption(value); else await input.fill(value);
  }
  await save();
  own.push({type,id,slug});
  return {type,id,slug};
};
const remove = async record => {
  await edit(record.type,record.id);
  await page.getByText('Удаление записи',{exact:true}).click();
  await page.locator('[data-delete-form] [name=confirm_delete]').check();
  await page.locator('[data-delete-form] button[type=submit]').click();
  await page.getByText(/Запись удалена/).waitFor();
};
const selectHome = async (name,slugs) => {
  const group = page.locator(`[data-selection="${name}"]`);
  while (await group.locator('[data-selection-remove]').count()) await group.locator('[data-selection-remove]').first().click();
  for (const slug of slugs) {
    await group.locator('[data-selection-add]').click();
    await group.locator('select').last().selectOption(slug);
  }
};
const captureHome = async () => ({
  id: await field('id').inputValue(),
  modes: Object.fromEntries(await Promise.all(['brands_mode','categories_mode','categories_limit'].map(async name=>[name,await field(name).inputValue()]))),
  brands: await page.locator('[data-selection=brand_slugs] select').evaluateAll(nodes=>nodes.map(node=>node.value)),
  categories: await page.locator('[data-selection=category_slugs] select').evaluateAll(nodes=>nodes.map(node=>node.value)),
  blocks: await page.locator('[name^="home_blocks["]').evaluateAll(nodes=>nodes.map(node=>({name:node.name,value:node.value,checked:node.checked,type:node.type})))
});
const restoreHome = async () => {
  if (!homeRestore) return;
  await edit('home',homeRestore.id);
  for (const [name,value] of Object.entries(homeRestore.modes)) {
    if (name === 'categories_limit') await field(name).fill(value); else await field(name).selectOption(value);
  }
  await selectHome('brand_slugs',homeRestore.brands); await selectHome('category_slugs',homeRestore.categories);
  for (const entry of homeRestore.blocks) {
    if (entry.type === 'checkbox') await field(entry.name).setChecked(entry.checked); else await field(entry.name).fill(entry.value);
  }
  if (homeRestore.probeFields) for (const [name,value] of Object.entries(homeRestore.probeFields)) await field(name).fill(value);
  await save(); homeRestore=null;
};
const restoreSite = async () => {
  if (!siteRestore) return;
  await edit('site',siteRestore.id);
  await field('phone').fill(siteRestore.phone);
  if (siteRestore.map !== undefined) await field('yandex_map_embed').fill(siteRestore.map);
  // The test adds one social row after all stored rows; remove exactly that row.
  const rows=page.locator('[data-collection=social_links] [data-collection-row]');
  if (await rows.count() > siteRestore.socialCount) await rows.last().locator('[data-collection-remove]').click();
  await save(); siteRestore=null;
};
const openFirst = async type => {
  await page.goto(editor(type));
  await page.locator('tbody a[href*="cmteh_catalog"]').first().click();
};
const homeRenderingBoundary = async () => {
  const failures=[];
  const observe=(condition,message)=>{ if (!condition) failures.push(message); };
  await shop.goto('/');
  const products=shop.locator('[data-preview=all] .product-card');
  const articles=shop.locator('.articles-home-section .article-card');
  const productCount=await products.count(); const articleCount=await articles.count();
  observe(productCount===6,`Home must render six published product cards, got ${productCount}`);
  observe(articleCount===2,`Home must render two published article cards, got ${articleCount}`);
  for (const [cards,selector,prefix] of [[products,'.part-link','/product/'],[articles,'h3 a','/articles/']]) {
    for (const card of await cards.all()) {
      observe(await card.isVisible(),'Home card must be visible');
      const href=await card.locator(selector).getAttribute('href');
      observe(href?.startsWith(prefix),'Home card must link to its published record');
      if (href?.startsWith(prefix)) observe((await publicContext.request.get(href)).status()===200,'Home card target must be published');
    }
  }
  await openFirst('home'); homeRestore=await captureHome();
  homeRestore.probeFields={brands_title:await field('brands_title').inputValue()};
  const textProbe=`<span data-cmteh-text-probe="${suffix}">Local markup probe</span>`;
  try {
    await field('brands_title').fill(textProbe); await save();
    await shop.addInitScript(()=>{ window.__cmtehHomeProbe=false; });
    await shop.goto('/');

    observe(await shop.locator('#brands h2').textContent()===textProbe,'Stored home text must render literally');
    observe(await shop.locator('[data-cmteh-text-probe]').count()===0,'Stored home text must not create a markup element');
    observe(await shop.evaluate(()=>window.__cmtehHomeProbe)===false,'Stored home text probe must never execute');
  } finally { await restoreHome(); }
  assert.deepEqual(failures,[],'Home rendering boundary: '+failures.join('; '));
  if (process.env.CMTEH_BROWSER_EVIDENCE) {
    await mkdir(process.env.CMTEH_BROWSER_EVIDENCE,{recursive:true});
    const previousViewport=shop.viewportSize();
    for (const [width,height] of [[1440,1000],[390,844]]) {
      await shop.setViewportSize({width,height}); await shop.goto('/');
      await shop.screenshot({path:join(process.env.CMTEH_BROWSER_EVIDENCE,`home-corrected-${width}.png`),fullPage:true});
    }
    await shop.setViewportSize(previousViewport);
  }
  console.log('PASS home rendering: six product cards and two article cards link to published records; stored home text stays literal without markup, handlers or execution; existing home restored');
};
const reviewClosure = async () => {
  const category=await create('category',{title:'Категория проверки '+suffix,h1:'Заголовок категории '+suffix,status:'published'});
  await page.reload(); assert.equal(await field('h1').inputValue(),'Заголовок категории '+suffix);
  await shop.goto('/category/'+category.slug); assert.equal(await shop.locator('main h1').textContent(),'Заголовок категории '+suffix);
  console.log('PASS review category H1: reload and public heading');
  const altProbe=`Local alt " onload="window.__cmtehHomeProbe=true" data-cmteh-attribute-probe="${suffix}`;
  const article=await create('article',{cover_image_path:'catalog/demo/canon_eos_5d_1.jpg',image_alt:altProbe,title:'Статья проверки '+suffix,excerpt:'Анонс проверки '+suffix,status:'published'});
  await page.reload(); assert.equal(await field('excerpt').inputValue(),'Анонс проверки '+suffix);
  await shop.goto('/articles/'+article.slug); assert.equal(await shop.locator('.info-article h1 + p').textContent(),'Анонс проверки '+suffix);
  const cover = shop.locator('.info-article img');
  assert.equal(await cover.getAttribute('alt'), altProbe);
  assert.equal(await shop.locator('[data-cmteh-attribute-probe], .info-article img[onload]').count(), 0);
  assert.equal(await shop.evaluate(()=>window.__cmtehHomeProbe), false);
  console.log('PASS review article excerpt and literal cover alt without handlers or execution');
  const brand=await create('brand',{name:'Бренд проверки '+suffix,status:'published'});
  const product=await create('product',{title:'Товар проверки '+suffix,seo_title:'Товар проверки '+suffix,sku:'00000042',brand_slug:brand.slug,price_status:'on_request',status:'published'});
  const nativeLink=await page.getByText('Открыть штатную форму OpenCart',{exact:true}).getAttribute('href');
  await page.goto(nativeLink); await page.locator('a[href="#tab-data"]').click(); await page.locator('[name=model]').fill('Independent-'+suffix);
  await page.locator('a[href="#tab-seo"]').click();
  for (const input of await page.locator('[name^="product_seo_url["]').all()) await input.fill(product.slug);
  const saved=page.waitForResponse(response=>response.request().method()==='POST' && response.url().includes('catalog/product.save'));
  await page.locator('button[form="form-product"][type=submit]').click();
  assert.ok((await (await saved).json()).success,'Native model change must save');
  await edit('product',product.id); await field('short_description').fill('Изменение описания '+suffix); await save(); await page.reload();
  assert.equal(await field('sku').inputValue(),'00000042');
  await page.goto(nativeLink); assert.equal(await page.locator('[name=model]').inputValue(),'Independent-'+suffix,'CMS save preserves independent native model');
  await openFirst('site'); siteRestore={id:await field('id').inputValue(),phone:await field('phone').inputValue(),socialCount:await page.locator('[data-collection=social_links] [data-collection-row]').count()};
  await page.locator('[data-collection=social_links] [data-collection-add]').click();
  const social=page.locator('[data-collection=social_links] [data-collection-row]').last();
  await social.locator('[data-column=label]').fill('Проверка соцссылки'); await social.locator('[data-column=url]').fill('https://example.org/review-'+suffix); await save();
  await shop.goto('/'); assert.equal(await shop.locator('.footer-social-links').getAttribute('aria-label'),'Социальные сети');
  await restoreSite();
  for (const record of [product,brand,article,category]) { await remove(record); own.splice(own.indexOf(record),1); }
  console.log('PASS review closure: category H1 and article excerpt reach storefront after reload; native model survives CMS save; social navigation label is Russian');
};
const contactsMap = async () => {
  await openFirst('site');
  siteRestore={id:await field('id').inputValue(),phone:await field('phone').inputValue(),map:await field('yandex_map_embed').inputValue(),socialCount:await page.locator('[data-collection=social_links] [data-collection-row]').count()};
  const contactNames=['phone','email','city','address','working_hours'];
  const contacts=await Promise.all(contactNames.map(async name=>[name,await field(name).inputValue()]));
  const src='https://api-maps.yandex.ru/frame/v1/-/CVh7YBYg?lang=ru_RU';
  // Assert the actual iframe boundary deterministically, without depending on vendor network availability.
  await publicContext.route(url=>url.hostname==='api-maps.yandex.ru' && url.pathname.startsWith('/frame/v1/-/'),route=>route.fulfill({contentType:'text/html',body:'<!doctype html><html lang="ru"><meta charset="utf-8"><title>Local map frame probe</title><body style="font:20px sans-serif;background:#e5e7eb;padding:32px">Яндекс Карты · локальная проверка iframe</body></html>'}));
  const embed='<div style="position:relative"><a href="https://yandex.ru/maps/">Яндекс Карты</a><iframe src="'+src+'" width="560" height="400" frameborder="0"></iframe></div>';
  await field('yandex_map_embed').fill(embed);
  await save(); await page.reload();
  assert.equal(await field('yandex_map_embed').inputValue(),src,'Pasted wrapper reloads as canonical URL');
  for (const [name,value] of contacts) assert.equal(await field(name).inputValue(),value,'Map save preserves contact '+name);
  if (process.env.CMTEH_BROWSER_EVIDENCE) {
    await mkdir(process.env.CMTEH_BROWSER_EVIDENCE,{recursive:true});
    await field('yandex_map_embed').locator('..').screenshot({path:join(process.env.CMTEH_BROWSER_EVIDENCE,'contacts-map-admin-field.png')});
  }
  for (const width of [1440,390]) {
    await shop.setViewportSize({width,height:900}); await shop.goto('/contacts');
    const map=shop.locator('iframe[title="Офис на Яндекс Картах"]');
    await map.scrollIntoViewIfNeeded(); await map.waitFor({state:'visible'});
    assert.equal(await map.getAttribute('src'),src);
    assert.equal(await map.locator('xpath=ancestor::details').count(),0,'Map remains outside collapsed contact details');
    assert.ok(await map.evaluate(node=>Boolean(node.compareDocumentPosition(document.querySelector('.info-card form[data-lead=contact]')) & Node.DOCUMENT_POSITION_PRECEDING)),'In V5 the contact form precedes the office map');
    assert.ok(await shop.locator('.info-where .info-place').isVisible(), 'Office address is visible next to the map');
    assert.ok(await shop.locator('.info-card form[data-lead=contact]').count(),'Existing contact form remains present');
    const box=await map.boundingBox(); assert.ok(box.width>250 && box.height >= (width === 390 ? 300 : 320) && box.height <= 900,'Map is responsive at '+width);
    const card=await shop.locator('.info-where').boundingBox(); assert.ok(box.width>card.width-50,'Map fills contact card at '+width);
    assert.ok(await shop.evaluate(()=>document.documentElement.scrollWidth<=innerWidth),'No horizontal overflow at '+width);
    if (process.env.CMTEH_BROWSER_EVIDENCE) await shop.screenshot({path:join(process.env.CMTEH_BROWSER_EVIDENCE,'contacts-map-'+width+'.png'),fullPage:true});
  }
  await field('yandex_map_embed').fill('<script src="https://api-maps.yandex.ru/services/constructor/1.0/js/"></script>');
  await page.locator('#cmteh-editor > button[type=submit]').click();
  await page.getByRole('alert').filter({hasText:'вставьте iframe-код'}).waitFor();
  await edit('site',siteRestore.id); assert.equal(await field('yandex_map_embed').inputValue(),src,'Rejected code leaves saved map unchanged');
  await field('yandex_map_embed').fill(''); await save(); await page.reload();
  assert.equal(await field('yandex_map_embed').inputValue(),'');
  await shop.reload(); assert.equal(await shop.locator('iframe[title="Офис на Яндекс Картах"]').count(),0,'Clearing removes public map');
  await restoreSite();
  console.log('PASS contacts map: native admin paste/save/reload, canonical URL, preserved contacts, responsive public iframe, script rejection and clear (vendor frame stubbed)');
};
try {
  await page.goto('/admin/');
  await page.locator('[name=username]').fill(process.env.CMTEH_ADMIN_USERNAME || 'cmteh-admin');
  await page.locator('[name=password]').fill(password);
  await page.locator('#form-login button[type=submit]').click();
  await page.waitForURL(/user_token=/);
  token = new URL(page.url()).searchParams.get('user_token');
  await contactsMap();
  if (process.env.CMTEH_ADMIN_CMS_SCENARIO !== 'contacts-map') {
  await homeRenderingBoundary();
  await reviewClosure();
  if (process.env.CMTEH_ADMIN_CMS_SCENARIO !== 'review-closure') {
  await page.goto(editor('product','&new=1'));
  assert.equal(await page.locator('select[name=brand_slug]').count(),1,'Brand must be chosen from catalog records');
  assert.equal(await page.locator('[name=details]').count(),0,'No JSON editor');
  for (const type of ['brand','category']) {
    await openFirst(type);
    const id=await field('id').inputValue(); const name=type==='brand'?'name':'title';
    const before=await field(name).inputValue(); const slug=await field('slug').inputValue();
    try {
      await field(name).fill(before+' — браузерная проверка'); await save(); await page.reload();
      assert.equal(await field(name).inputValue(),before+' — браузерная проверка');
      assert.equal(await field('slug').inputValue(),slug,'Rename preserves existing URL');
      await shop.goto(`/${type}/${slug}`);
      assert.ok((await shop.locator('main').textContent()).includes(before+' — браузерная проверка'));
    } finally { await edit(type,id); await field(name).fill(before); await save(); }
  }
  console.log('PASS existing native brand/category rename, reload, storefront and URL preservation');
  const brand=await create('brand',{name:'Синтетический бренд '+suffix,status:'published'});
  const category=await create('category',{title:'Синтетическая категория '+suffix,status:'published'});
  // A second category uses an independent source ID and URL, never an existing record.
  await page.goto(editor('category','&new=1'));
  const nested={type:'category',id:'browser-child-'+suffix,slug:'browser-child-'+suffix};
  await field('id').evaluate((node,value)=>node.value=value,nested.id);
  await field('slug').fill(nested.slug); await field('title').fill('Синтетическая вложенная '+suffix);
  await field('parent_slug').selectOption(category.slug); await field('status').selectOption('published'); await save(); own.push(nested);
  await page.reload(); assert.equal(await field('parent_slug').inputValue(),category.slug);
  await shop.goto('/catalog'); assert.ok((await shop.locator('body').textContent()).includes('Синтетическая вложенная '+suffix));
  await page.goto(editor('product','&new=1'));
  const image='catalog/demo/canon_eos_5d_1.jpg';
  assert.equal((await publicContext.request.get('/image/'+image)).status(),200,'Public fixture photo available');
  const product={type:'product',id:'browser-product-'+suffix,slug:'browser-product-'+suffix};
  await field('id').evaluate((node,value)=>node.value=value,product.id);
  await field('slug').fill(product.slug); await field('title').fill('Синтетический товар '+suffix); await field('seo_title').fill('Синтетический товар '+suffix);
  await field('sku').fill('0000123456'); await field('mpn').fill('0000987654');
  await field('brand_slug').selectOption(brand.slug); await field('category_slug').selectOption(category.slug);
  await page.locator('#product-categories').selectOption([category.slug,nested.slug]);
  await field('main_image_path').fill(image); await field('price_status').selectOption('on_request');
  await field('status').selectOption('published');
  await page.locator('[data-collection=specification_items] [data-collection-add]').click();
  for (const [key,value] of Object.entries({group_name:'Синтетическая группа',name:'Размер проверки',value:'123',unit:'мм'})) await page.locator(`[data-collection=specification_items] [data-column=${key}]`).fill(value);
  await rich('full_description','Синтетическое описание '+suffix); await save(); own.push(product);
  if (process.env.CMTEH_BROWSER_EVIDENCE) { await mkdir(process.env.CMTEH_BROWSER_EVIDENCE,{recursive:true}); await page.screenshot({path:join(process.env.CMTEH_BROWSER_EVIDENCE,'admin-cms.png'),fullPage:true}); }
  await page.reload(); assert.equal(await field('sku').inputValue(),'0000123456'); assert.equal(await field('mpn').inputValue(),'0000987654');
  assert.equal(await page.locator('#product-categories option:checked').count(),2);
  assert.equal(await page.locator('[data-column=name]').first().inputValue(),'Размер проверки');
  assert.ok(await page.getByText('Открыть штатную форму OpenCart',{exact:true}).count());
  // Follow the native edit link and make a native model change; then use the CMS identity again.
  const nativeLink=await page.getByText('Открыть штатную форму OpenCart',{exact:true}).getAttribute('href');
  await page.goto(nativeLink); await page.locator('a[href="#tab-data"]').click(); await page.locator('[name=model]').fill('CMS-'+suffix);
  await page.locator('a[href="#tab-seo"]').click();
  for (const input of await page.locator('[name^="product_seo_url["]').all()) await input.fill(product.slug);
  const nativeSaved=page.waitForResponse(response=>response.request().method()==='POST' && response.url().includes('catalog/product.save'));
  await page.locator('button[form="form-product"][type=submit]').click();
  const nativeResult=await (await nativeSaved).json(); assert.ok(nativeResult.success,'Native save errors: '+Object.keys(nativeResult.error || {}).join(','));
  await page.locator('.alert-success').waitFor();
  await edit('product',product.id); assert.equal(await field('sku').inputValue(),'0000123456');
  await shop.goto('/product/'+product.slug);
  const productText=await shop.locator('main').textContent();
  assert.ok(productText.includes('0000123456') && productText.includes('0000987654') && productText.includes('Размер проверки') && productText.includes('123'));
  assert.ok(productText.toLowerCase().includes('по запросу'));
  const picture = shop.locator('.item-shot img');
  assert.ok(await picture.isVisible());
  assert.ok(await picture.evaluate(async img => { await img.decode(); return img.naturalWidth > 0; }));
  assert.ok((await picture.getAttribute('src')).endsWith(image) || (await shop.locator('.item-zoom img').getAttribute('src'))?.endsWith(image));
  await page.goto(editor('product')); await page.getByLabel('Поиск по названию, артикулу или адресу').fill('0000123456'); await page.getByRole('button',{name:'Найти',exact:true}).click();
  await page.waitForURL(url=>url.searchParams.get('search')==='0000123456');
  await page.locator(`tbody a[href*="id=${product.id}"]`).waitFor({state:'visible'});
  assert.ok(await page.locator(`tbody a[href*="id=${product.id}"]`).count());
  console.log('PASS new brand, root/nested category and product with leading zeros, photo, categories, specs, native editing and search');
  await edit('product',product.id); await field('status').selectOption('draft'); await save();
  assert.equal((await publicContext.request.get('/product/'+product.slug)).status(),404);
  await field('status').selectOption('published'); await save();
  assert.equal((await publicContext.request.get('/product/'+product.slug)).status(),200);
  const oldSlug=product.slug;
  await field('slug').fill(oldSlug+'-new');
  await page.locator('#cmteh-editor > button[type=submit]').click();
  await page.getByRole('alert').filter({hasText:'Подтвердите изменение адреса'}).waitFor();
  assert.equal(await field('slug').inputValue(),oldSlug+'-new','Rejected edit retains typed URL');
  await field('confirm_slug_change').check(); await save(); product.slug=oldSlug+'-new';
  const redirect=await publicContext.request.get('/product/'+oldSlug,{maxRedirects:0}); assert.equal(redirect.status(),301); assert.equal(new URL(redirect.headers().location,base).pathname,'/product/'+product.slug);
  console.log('PASS hide, republish and explicitly confirmed URL change with actual 301');
  const draft=await create('page',{title:'Синтетическая страница '+suffix,status:'draft'});
  await rich('content','Закрытый синтетический текст '+suffix); await save(); await page.reload();
  const preview=page.locator('iframe[title="Предпросмотр материала"]');
  await page.getByText('Предпросмотр сохранённого материала в админке',{exact:true}).click();
  await page.frameLocator('iframe[title="Предпросмотр материала"]').getByText('Закрытый синтетический текст '+suffix,{exact:true}).waitFor();
  assert.equal(await preview.getAttribute('sandbox'),'');
  const hidden=await publicContext.request.get('/'+draft.slug); assert.equal(hidden.status(),404); assert.ok(!(await hidden.text()).includes('Закрытый синтетический текст '+suffix));
  await field('status').selectOption('published'); await save();
  await shop.goto('/'+draft.slug); await shop.getByText('Закрытый синтетический текст '+suffix,{exact:true}).waitFor();
  await create('navigation',{label:'Браузерное меню '+suffix,location:'header',status:'published',internal_target:'/'+draft.slug});
  await field('internal_target').selectOption('/'+draft.slug); await save();
  await shop.goto('/'); assert.ok(await shop.locator(`.site-header a[href="/${draft.slug}"]`).count());
  console.log('PASS private authenticated draft preview, publication and internal menu selector');
  await openFirst('home'); homeRestore=await captureHome();
  await field('brands_mode').selectOption('selected'); await selectHome('brand_slugs',[brand.slug]);
  await field('categories_mode').selectOption('auto_roots'); await field('categories_limit').fill('0');
  await field('home_blocks[brands][sort_order]').fill('-100'); await save(); await page.reload();
  assert.equal(await field('categories_limit').inputValue(),'0');
  await shop.goto('/'); assert.ok(await shop.locator(`#brands a[href="/brand/${brand.slug}"]`).count());
  assert.equal(await shop.locator(`#units a[href="/category/${nested.slug}"]`).count(),0,'Nested category excluded from automatic roots');
  assert.ok(await shop.locator(`#units a[href="/category/${category.slug}"]`).count());
  await field('categories_mode').selectOption('selected'); await selectHome('category_slugs',[nested.slug,category.slug]); await save(); await page.reload();
  await shop.goto('/'); const selectedLinks=await shop.locator('#units a[href^="/category/"]').evaluateAll(nodes=>nodes.map(node=>node.getAttribute('href')));
  assert.deepEqual(selectedLinks,['/category/'+nested.slug,'/category/'+category.slug]);
  assert.equal(await field('home_blocks[brands][sort_order]').inputValue(), '-100');
  // Studio uses a fixed order of enabled sections for each design.
  assert.ok(await shop.locator('.yard').evaluate(node=>node.compareDocumentPosition(document.querySelector('#brands')) & Node.DOCUMENT_POSITION_FOLLOWING));
  await openFirst('site'); siteRestore={id:await field('id').inputValue(),phone:await field('phone').inputValue(),socialCount:await page.locator('[data-collection=social_links] [data-collection-row]').count()};
  await field('phone').fill('+7 999 111-22-33');
  await page.locator('[data-collection=social_links] [data-collection-add]').click();
  const social=page.locator('[data-collection=social_links] [data-collection-row]').last(); await social.locator('[data-column=label]').fill('Синтетическая соцссылка'); await social.locator('[data-column=url]').fill('https://example.org/browser-'+suffix);
  await save(); await page.reload(); assert.equal(await field('phone').inputValue(),'+7 999 111-22-33');
  await shop.goto('/'); assert.ok((await shop.locator('.site-header').textContent()).includes('+7 999 111-22-33')); assert.ok((await shop.locator('.site-footer').textContent()).includes('+7 999 111-22-33'));
  assert.ok(await shop.locator(`.site-footer a[href="https://example.org/browser-${suffix}"]`).count());
  if (process.env.CMTEH_BROWSER_EVIDENCE) { await mkdir(process.env.CMTEH_BROWSER_EVIDENCE,{recursive:true}); await shop.screenshot({path:join(process.env.CMTEH_BROWSER_EVIDENCE,'admin-cms-home.png'),fullPage:true}); }
  await restoreSite(); await restoreHome();
  console.log('PASS home order/modes/selected order, nested inclusion, unlimited categories and shared contacts/social links');
  for (const record of [...own].reverse()) { await remove(record); own.splice(own.indexOf(record),1); if (record.type !== 'navigation') assert.equal((await publicContext.request.get((record.type==='page'?'/':('/'+record.type+'/'))+record.slug)).status(),410); }
  console.log('PASS explicit deletion of isolated browser records and old URL410; existing content restored');
  }
  }
} catch (error) {
  let message=String(error?.message || error).replaceAll(password,'[REDACTED]').replace(/user_token=[^&\s"'<>]+/g,'user_token=[REDACTED]');
  if (token) message=message.replaceAll(token,'[REDACTED]');
  console.error(error.stack?.match(/admin-cms[.]mjs:[0-9]+:[0-9]+/g)); console.error('FAIL admin CMS: '+message.slice(0,1600)); process.exitCode=1;
} finally {
  try { await restoreSite(); await restoreHome(); for (const record of [...own].reverse()) await remove(record); }
  catch { console.error('FAIL admin CMS cleanup; isolated browser data retained for investigation'); process.exitCode=1; }
  if (token) { try { await page.goto(`/admin/index.php?route=common/logout&user_token=${token}`); } catch { process.exitCode=1; console.error('FAIL admin CMS logout'); } }
  await publicContext.close(); await context.close(); await browser.close();
}
