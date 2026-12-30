const {chromium}=require("playwright");const fs=require('node:fs');const assert=require("node:assert/strict");const run=async(fn)=>{let b=await chromium.launch({channel:'chrome',args:['--enable-unsafe-swiftshader']});try{await fn(b)}finally{await b.close()}};
const origin=new URL(process.env.CMTEH_STUDIO_URL || "http://127.0.0.1:3196/");
assert.equal(origin.protocol,"http:");
assert.ok(["localhost","127.0.0.1","[::1]"].includes(origin.hostname) && !origin.username && !origin.password);
const base=origin.origin+"/";
const revision=require("node:child_process").spawnSync("git",["rev-parse","HEAD"],{cwd:__dirname,encoding:"utf8"});
const scriptHash=require("node:crypto").createHash("sha256").update(fs.readFileSync(__filename)).digest("hex");
console.log("Studio",base,"checkout",revision.status===0?revision.stdout.trim():"outside Git","check.cjs SHA-256",scriptHash);
const opts={viewport:{width:1920,height:1080}};
const fresh=async (b,opt=opts)=>{const p=await b.newPage(opt);p.on('pageerror',e=>console.log('ERR',e.message.slice(0,200)));p.on('response',r=>{if(r.status()>=400)console.log('HTTP',r.status(),r.url().slice(0,150))});p.on("console",e=>{if(e.type()==='error')console.log(e.text().slice(0,150))});await p.addInitScript(()=>localStorage.setItem("smtechno-cookie-notice","1"));return p};
const load=async(p,id)=>{let r=await p.goto(base+'?studio='+id,{waitUntil:"domcontentloaded"});assert.equal(r.status(),200); await p.evaluate(async()=>{await document.fonts.ready; await Promise.all([...document.images].filter(el=>el.offsetWidth>0).map(img=>{img.loading='eager';return img.decode().catch(()=>null)}))}); await p.waitForTimeout(380)};
const view=async(p)=>p.evaluate(()=>[innerWidth,document.documentElement.scrollWidth,document.documentElement.scrollHeight,document.body.className,document.querySelectorAll('h1').length,document.querySelector('[data-shaft]')?.className]);
const ids=['shift','axis','desk'];
async function checkMist(b){
 const p=await fresh(b,{...opts,reducedMotion:'no-preference'});
 // The graphics card drops a frame once it is shown. Keep it so that the test can read it.
 await p.addInitScript(()=>{const get=HTMLCanvasElement.prototype.getContext;HTMLCanvasElement.prototype.getContext=function(type,options){return get.call(this,type,type==='webgl'?{...options,preserveDrawingBuffer:true}:options)}});
 const module=p.waitForResponse(r=>r.url().includes('/studio/fog.mjs'));
 await p.clock.install({time:new Date('2026-01-01T10:00:00Z')});
 await p.clock.pauseAt(new Date('2026-01-01T10:01:00Z'));
 await load(p,'shift');
 await (await module).finished();
 await p.evaluate(()=>import(document.querySelector('link[rel=modulepreload][href*="fog.mjs"]').href));
 await p.clock.fastForward(1200);
 await p.clock.fastForward(40);
 const canvas=p.locator('.yard-film canvas');
 const sample=(checkBoom=true)=>canvas.evaluate((el,checkBoom)=>{
   // Read from a separate surface so Chrome does not change the renderer mid-cycle.
   const copy=document.createElement('canvas');
   copy.width=el.width;copy.height=el.height;
   const ctx=copy.getContext('2d',{willReadFrequently:true});
   ctx.drawImage(el,0,0);
   const pixels=ctx.getImageData(0,0,el.width,el.height).data;
   // At desktop size the far excavator sits behind the fog. Transparent gaps
   // along its silhouette would leave a dark outline around the boom and bucket.
   if(checkBoom){
     for(let y=Math.floor(el.height*.05);y<el.height*.41;y+=4)
       for(let x=Math.floor(el.width*.93);x<el.width*.99;x+=4)
         if(!pixels[4*(y*el.width+x)+3])throw Error('Gap in fog over the excavator');
   }
   const alpha=[];
   for(let y=0;y<el.height;y+=8)for(let x=0;x<el.width;x+=8)alpha.push(pixels[4*(y*el.width+x)+3]);
   return alpha;
 },checkBoom);
 const start=await sample();
 // Compare the same fraction of a turn as the previous 120-second animation.
 const cycleMs=180000, sampleMs=cycleMs/120;
 await p.clock.fastForward(sampleMs);
 const moved=await sample();
 const changed=moved.filter((v,i)=>Math.abs(v-start[i])>15).length;
 assert(changed>start.length*.05,'Fog must move across the scene, not just pulse the lights');
 await p.clock.fastForward(120000-sampleMs);
 assert((await sample()).some((v,i)=>Math.abs(v-start[i])>15),'The fog must not repeat at the old 120s mark');
 await p.clock.fastForward(cycleMs-120000);
 assert((await sample()).every((v,i)=>v===start[i]),'The fog loop must close at 180 seconds');
 await p.locator('[data-weather]').evaluate(el=>el.click());
 await p.clock.fastForward(1000);
 assert(!(await sample(false)).some(Boolean),'Pause must restore the static photo');
 console.log('shift PASS fog motion, loop and pause');
 await p.close();
}
async function checkShiftNavigation(b) {
 const p=await fresh(b,{...opts,reducedMotion:'reduce'});
 p.setDefaultTimeout(7500);
 await load(p,'shift');
 const header=()=>p.locator('.header-inner').evaluate(el=>[...el.querySelectorAll('.brand,summary,.main-nav a,.request-link')]
   .filter(a=>a.offsetWidth).map(a=>[a.getAttribute('href'),a.offsetLeft,a.offsetTop,getComputedStyle(a).fontFamily,getComputedStyle(a).borderRadius]));
 const reference=await header();
 for(const path of ['/brands','/delivery','/payment','/about','/contacts','/articles']){
   await p.locator('.main-nav a[href="'+path+'"]').click();
   await p.waitForURL(base.slice(0,-1)+path);
   await p.evaluate(()=>document.fonts.ready);
   assert.deepEqual(await header(),reference,path);
   assert.equal(await p.locator('.main-nav [aria-current=page]').getAttribute('href'),path);
 }
 await p.locator('.catalog-menu summary').click();
 await p.locator('.catalog-menu-panel a[href="/catalog"]').click();
 const grid=p.locator('.catalog-grid');
 const rail=await p.locator('.filter-disclosure').boundingBox();
 assert(rail.x+rail.width<(await grid.boundingBox()).x);
 assert.equal(await grid.locator('.product-card').evaluateAll(cards=>new Set(cards.map(el=>el.offsetLeft)).size),7);
 assert.equal(await grid.locator('.product-art:visible').count(),await grid.locator('.product-card').count());
 assert.equal(await p.locator('.facet-form button[type=submit]').count(),0);
 const documentStart=await p.evaluate(()=>performance.timeOrigin);
 if(!await p.locator('.facet-form [name=brand][value=john-deere]').isVisible()) await p.click('.facet-group[data-group=brand] .facet-more');
 await p.check('.facet-form [name=brand][value=john-deere]');
 await p.waitForURL(url=>url.searchParams.get('brand')==='john-deere');
 assert.deepEqual(await grid.locator('.product-meta span:first-child').evaluateAll(nodes=>[...new Set(nodes.map(el=>el.textContent))]),['John Deere']);
 if(!await p.locator('.facet-form [name=category][value=belts]').isVisible()) await p.click('.facet-group[data-group=category] .facet-more');
 await p.check('.facet-form [name=category][value=belts]');
 await p.waitForURL(url=>url.searchParams.get('category')==='belts'&&url.searchParams.get('brand')==='john-deere');
 assert(await p.locator('.catalog-grid .product-title').count()>0);
 await p.selectOption('.catalog-toolbar select','title');
 await p.waitForURL(url=>url.searchParams.get('sort')==='title');
 assert.equal(await p.inputValue('.facet-form [name=category]:checked'),'belts');
 assert.equal(await p.inputValue('.facet-form [name=brand]:checked'),'john-deere');
 await p.selectOption('.facet-form [name=availability]','in_stock');
 await p.waitForURL(url=>url.searchParams.get('availability')==='in_stock');
 await p.selectOption('.facet-form [name=partType]','original');
 await p.waitForURL(url=>url.searchParams.get('partType')==='original');
 assert.equal(await p.evaluate(()=>performance.timeOrigin),documentStart);
 await p.goBack();
 await p.waitForFunction(()=>document.querySelector('.facet-form [name=partType]').value==='');
 await p.selectOption('.facet-form [name=availability]','');
 await p.waitForURL(url=>!url.searchParams.has('availability'));
 await grid.locator('[data-add-article]').first().click();
 await p.waitForFunction(()=>document.querySelector('[data-cart-count]').textContent==='1');
 await p.click('.v-mode [data-mode=list]');
 assert(await p.locator('.shift-columns').isVisible());
 await p.click('.v-mode [data-mode=tiles]');
 await p.setViewportSize({width:390,height:844});
 await p.locator('.facet-form').waitFor({state:'hidden'});
 await p.locator('.active-filters a').filter({hasText:'John Deere'}).click();
 await p.waitForURL(url=>!url.searchParams.has('brand'));
 assert.equal(new URL(p.url()).searchParams.get('category'),'belts');
 assert.equal(new URL(p.url()).searchParams.has('brand'),false);
 await p.click('.filter-disclosure > summary');
 if(!await p.locator('.facet-form [name=brand][value=john-deere]').isVisible()) await p.click('.facet-group[data-group=brand] .facet-more');
 await p.check('.facet-form [name=brand][value=john-deere]');
 await p.waitForURL(url=>url.searchParams.get('brand')==='john-deere');
 assert(await p.locator('.facet-form').isVisible());
 assert.equal(await grid.locator('.product-card').evaluateAll(cards=>new Set(cards.map(el=>el.offsetLeft)).size),2);
 await p.click('.results-jump');
 assert(!await p.locator('.facet-form').isVisible());
 await p.click('.active-filters-reset');
 await p.waitForURL(base+'catalog');
 await p.click('.menu-toggle');
 await p.click('.main-nav a[href="/contacts"]');
 await p.waitForURL(base+'contacts');
 await p.close();
 console.log('shift PASS shared header, combined filters, sorting, mobile reset and menu');
}
run(async b=>{
 await checkShiftNavigation(b);
 await checkMist(b);
 for(const id of ids){
 const p=await fresh(b,{...opts,reducedMotion:'reduce'}); p.setDefaultTimeout(7500);const errors=[];p.on('pageerror',e=>errors.push(e.message));
 await load(p,id);
 const maxBot=p.locator('.st-quick a[href="https://max.ru/id911018762027_1_bot"]');
 assert.equal(await maxBot.count(),id==='shift'?1:0);
 if(id==='shift'){
   assert.equal(await maxBot.innerText(),'Бот в MAX');
   assert(await maxBot.locator('img').evaluate(img=>img.naturalWidth>0));
   assert.equal(await maxBot.getAttribute('target'),'_blank');
   assert.match(await maxBot.getAttribute('rel'),/\bnoopener\b/);
 }
 assert.equal(await p.locator('h1').count(),1);
 assert.equal(await p.locator('footer.site-footer').count(),1);
 assert((await p.locator('main > div,main > section').count()) >= 8);
 for(const width of [320,390,640,768,820,1024,1025,1280,1366,1440,1680,1920]){
   await p.setViewportSize({width,height:width>1200?1080:844});
   assert.equal(await p.evaluate(()=>document.documentElement.scrollWidth),width,id+' width '+width);
   if(id==='shift') await maxBot.click({trial:true});
   if(width===390||width===820){
     const menu=p.locator('.catalog-menu summary');
     if(id==='shift'){
       assert(await menu.isHidden());
       await p.click('.menu-toggle');
       for(const path of ['/catalog','/parts-list','/brands','/articles']){
         await p.locator('.main-nav a[href="'+path+'"]').click({trial:true});
       }
       await p.keyboard.press('Escape');
       assert(await p.locator('.main-nav').isHidden());
       if(width===390){
         const first=p.locator('#selection .product-card').first();
         const rect=await first.boundingBox();
         const photo=await p.locator('.yard-film').boundingBox();
         const title=await p.locator('.yard h1').boundingBox();
         assert(title.y-photo.y>=220,'mobile hero leaves room for the loader above the headline');
         assert(rect.width>rect.height,'wide product cards on mobile');
         assert(await p.locator('#brands').isVisible());
         assert(await p.locator('#units').isVisible());
         assert((await p.locator('#brands').boundingBox()).y < rect.y);
         assert((await p.locator('#units').boundingBox()).y > rect.y);
         await p.locator('#units a[href="/category/engine"]').click({trial:true});
         const copy=first.locator('.part-code [data-copy]');
         const code=first.locator('.part-code strong');
         await p.context().grantPermissions(['clipboard-write'],{origin:origin.origin});
         const codeWidth=(await code.boundingBox()).width;
         await copy.click();
         await first.locator('.copy-article-feedback:not(:empty)').waitFor({state:'attached'});
         assert.equal(await first.locator('.copy-article-feedback').textContent(),'Артикул скопирован');
         assert.equal((await code.boundingBox()).width,codeWidth,'copy feedback does not squeeze the SKU');
         assert.equal((await first.boundingBox()).height,rect.height,'copy feedback does not grow the card');
         await p.evaluate(()=>scrollTo(0,0));
       }
       continue;
     }
     await menu.click();
     await p.locator('.catalog-menu-panel a[href="/brand/john-deere"]').click({trial:true});
     await p.locator('.catalog-menu-panel a[href="/category/belts"]').click({trial:true});
     await menu.click();
   }
 }
 await p.evaluate(()=>scrollTo(0,document.documentElement.scrollHeight));
 assert(await p.locator('footer.site-footer').evaluate(el=>el.getBoundingClientRect().bottom<=1081)); 
 await p.evaluate(()=>scrollTo(0,0));
 if(id==='shift'){
    await p.locator('[data-shot=engine]').click();
    assert.equal(await p.getAttribute('[data-jump]','href'),'/category/engine');
    assert.match(await p.locator('[data-jump]').innerText(),/Двигатель в каталоге/);
    await p.locator('[data-shot=all]').click();
    await p.locator('main [data-open-quick]').click();
    assert(await p.locator('dialog[open]').count());
    await p.keyboard.press('Escape');
 }
 assert.equal(await p.locator('#units a[href*="/category/"]').count(),11);
 assert.equal(await p.locator('.v-logos a').count(),3);
 if(id==='shift'){
  assert.equal(await p.locator('#brands .v-amount').count(),0);
  await p.locator('#selection .maker-tabs a[href*="maker=john-deere"]').click();
  await p.waitForSelector('[data-preview="john-deere"]');
  assert.equal(await p.locator('[data-preview="john-deere"] .product-card:visible').count(),6);
  await p.locator('#selection .stock-size select').selectOption('25');
  await p.waitForURL(/take=25/);
  assert.equal(await p.locator('[data-preview="john-deere"] .product-card').count(),25);
  await p.locator('#selection .stock-links a').first().click();
  await p.waitForURL(/john-deere#selection/);
  await p.locator('#selection .maker-tabs a[href*="maker=all"]').click();
  await p.waitForSelector('[data-preview="all"]');
 }else{
 await p.locator('[data-maker-tab="john-deere"]').click(); assert.equal(await p.locator('[data-preview="john-deere"] .product-card:visible').count(),6);
 await p.locator('[data-maker-tab="all"]').click();
 }
 if(id==='shift'||id==='axis'){
  const items=p.locator('[data-preview="all"] article.product-card');
  assert.equal(await items.count(),6);
  assert.equal(await items.locator('.part-picture[href^="/product/"]').count(),6);
  assert.equal(await items.locator('.part-code [data-copy]').count(),6);
  if(id==='shift') assert(await items.evaluateAll(cards=>cards.every(card=>{
   const title=card.querySelector('.part-link').href;
   return card.querySelector('.part-code a')?.href===title && card.querySelector('.part-picture').href===title;
  })));
  assert.equal(await items.locator('.part-order .card-action').count(),6);
  assert.equal(await items.evaluateAll(nodes=>new Set(nodes.map(n=>n.offsetLeft)).size),6);
 }
 if(id==='shift'){
  assert.equal(await p.locator('#units .st-unit[href*="/category/"] :is(.pic,.night-part)').count(),11);
  assert.equal(await p.getAttribute('[data-weather]','aria-pressed'),'false');
 }
 if(id==='axis') {
  assert.equal(await p.locator('[data-shaft],script[src*="shaft.js"]').count(),0);
  assert.equal(await p.locator('.tender').isVisible(),false);
  await p.click('[data-open-sheet]');
  await p.fill('#parts-list-text','Артикул\tКоличество\n1F-2771\t2\nDZ100212\t3');
  const sent=p.waitForRequest(r=>r.url().endsWith('/api/list-check'));
  await p.press('#parts-list-text','Control+Enter');
  assert.deepEqual((await sent).postDataJSON().rows,[{article:'1F-2771',quantity:2},{article:'DZ100212',quantity:3}]);
  await p.waitForSelector('[data-result-row]');
  assert.equal(await p.locator('[data-result-row]').count(),2);
  await p.click('[data-edit-list]');
  await p.click('[data-clear-sheet]');
  await p.click('[data-back-search]');
  assert.equal(await p.locator('.tender').isVisible(),false);
 }
 await p.fill('#header-article-search','1F2771');
 await p.waitForSelector('#search-options [role=option]');
 if(id==='shift'){
  assert.equal(await p.locator('#search-options .suggestion-code').first().textContent(),'1F-2771');
  assert(await p.locator('#search-options .suggestion-item b').first().isVisible());
 }
 await p.keyboard.press('Escape');
 await p.click('.st-find button[type=submit]');
 await p.waitForURL(/catalog\?q=1F2771/);
 const match=p.locator('main a.product-title').first();
 assert((await match.textContent()).includes('1F-2771')); await match.click();
 await p.waitForURL(/\/product\//);
 if(id==='shift'){
  await p.setViewportSize({width:390,height:844});
  await p.evaluate(()=>document.fonts.ready);
  const blocks=await p.evaluate(()=>['.item-id','.item-gallery','.item-order','.item-overview'].map(sel=>document.querySelector(sel).getBoundingClientRect().toJSON()));
  for(let i=1;i<blocks.length;i++) assert(blocks[i].top>=blocks[i-1].bottom);
  await p.setViewportSize({width:1920,height:1080});
 }
 await p.locator(':is(.product-info,.item-order) [data-product-id]').first().click();
 await p.waitForFunction(()=>[...document.querySelectorAll('[data-cart-count]')].some(b=>b.textContent.includes('1')));
 await p.locator('.site-header .request-link').click();await p.waitForURL('**/request');await p.getByText('1F-2771',{exact:true}).first().waitFor();
 await p.locator('a.brand').click();await p.waitForURL('**/?studio='+id);
 await p.locator('[data-maker="john-deere"]').first().click();await p.waitForURL('**/brand/john-deere');assert((await p.locator('h1').textContent()).includes('John Deere'));
 await load(p,id);await p.locator('#units a[href="/category/transmission"]').click();await p.waitForURL('**/category/transmission');
 assert((await p.locator('h1').textContent()).includes('Трансмиссия'));
 assert.deepEqual(errors,[]);console.log(id,'PASS search > product > basket > return, tabs, brand and category');await p.close();
 }
 for(const v of ['desktop','mobile']){
 const p=await fresh(b,v==='desktop'?opts:{viewport:{width:390,height:844},isMobile:true,hasTouch:true});
 p.setDefaultTimeout(6500);await load(p,'desk');
 await p.fill('#parts-list-text','1F2771;2\nDZ100212;3\nXXX777;1');await p.press('#parts-list-text','Control+Enter');await p.waitForSelector('[data-result-row]');
 assert.equal(await p.locator('[data-result-row]').count(),3);assert.equal(await p.locator('[data-result-row] button').count(),2);assert.equal(await p.evaluate(()=>document.documentElement.scrollWidth),p.viewportSize().width);
 await p.locator('.list-actions [data-open-quote]').click();await p.waitForSelector('[data-quote-form] :is(#quote-phone)');assert.equal(await p.evaluate(()=>document.documentElement.scrollWidth),p.viewportSize().width);
 await load(p,'desk');
 await p.locator('.tender').evaluate(el=>{const dataTransfer=new DataTransfer();dataTransfer.items.add(new File(['1F2771;2\nDZ100212;3'],'list.csv',{type:'text/csv'}));el.dispatchEvent(new DragEvent('drop',{bubbles:true,dataTransfer}))});
 await p.click('[data-check-list]');await p.waitForSelector('[data-result-row]');assert.equal(await p.locator('[data-result-row]').count(),2);
 console.log(v,'PASS drop CSV');await p.close();
 }
})
