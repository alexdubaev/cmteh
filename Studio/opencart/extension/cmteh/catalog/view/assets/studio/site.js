const reduced = matchMedia('(prefers-reduced-motion: reduce)');
const home = document.querySelector('body.studio[data-screen="home"]');
const variant = ['shift','axis','desk'].find(key=>home?.classList.contains(key));
// WebKit can keep :focus-visible on the opener when a touch-opened dialog closes.
// Track the interaction without changing native focus, including focus restoration.
if (document.body.matches('.studio.shift')) {
  const body = document.body;
  document.addEventListener('pointerdown', () => {
    body.toggleAttribute('data-pointer-focus', true);
  }, {capture: true, passive: true});
  document.addEventListener('keydown', event => {
    // Typing with the on-screen keyboard is still part of the touch interaction.
    if (event.key === 'Tab' || !event.target.matches?.('input, textarea, [contenteditable]')) {
      body.removeAttribute('data-pointer-focus');
    }
  }, true);
}
try {
  if (variant) sessionStorage.setItem('cmteh-studio', variant);
  else {
    const saved = sessionStorage.getItem('cmteh-studio');
    if (['shift','axis','desk'].includes(saved)) for(const a of document.querySelectorAll('a[href="/"]')) a.href='/?studio='+saved;
  }
} catch {}
if(variant) for(const a of document.querySelectorAll('a[href="/"]')) a.href='/?studio='+variant;

// Some catalogue originals contain symmetric black studio bars. Clip only
// verified solid columns and leave the full resolution source untouched.
if (variant === 'shift' || (!home && document.querySelector('[data-shift-style]'))) {
  const placeholder = '/extension/cmteh/catalog/view/assets/studio/part-placeholder.svg';
  if (document.body.matches('.studio.shift')) document.addEventListener('error', event => {
    const img = event.target;
    if (!(img instanceof HTMLImageElement) || img.getAttribute('src') === placeholder ||
        !img.closest('.product-art,.part-picture,.item-shot,.item-mini,.item-zoom,.item-pic,.request-line,.suggestion-item,.list-sku')) return;
    img.removeAttribute('srcset');
    img.src = placeholder;
    img.alt = 'Фото пока нет';
  }, true);
  const probe = document.createElement('canvas');
  probe.height = 32;
  const ctx = probe.getContext('2d', {willReadFrequently:true});
  const observers = new WeakMap();
  const inspect = img => {
    if (!(img instanceof HTMLImageElement) ||
        !img.closest('.suggestion-item,.product-art,.part-picture,.item-shot,.item-mini,.item-zoom,.item-pic,.unit-tiles,.request-line,.cart-item,.cart-line')) return;
    img.style.removeProperty('clip-path');
    img.style.removeProperty('scale');
    observers.get(img)?.disconnect();
    observers.delete(img);
    if (!ctx || !img.naturalHeight || !img.currentSrc.startsWith(location.origin + '/') ||
        !/\/(api\/assets|image\/)/.test(img.currentSrc)) return;
    const w = probe.width = Math.min(1200,img.naturalWidth);
    let pixels;
    try {
      ctx.drawImage(img,0,0,w,32);
      pixels = ctx.getImageData(0,0,w,32).data;
    } catch { return; }
    function dark(x) {
      for(let y=0;y<32;y++) {
        const i=(y*w+x)*4;
        if(pixels[i+3]<250 || Math.max(pixels[i],pixels[i+1],pixels[i+2])>28) return false;
      }
      return true;
    }
    let left=0,right=0;
    while(left<w/3 && dark(left)) left++;
    while(right<w/3 && dark(w-1-right)) right++;
    // Enlarge only a centred detail surrounded by verified white space.
    // The full-size viewer always keeps the original framing.
    if (!left && !right && img.closest('.item-shot[data-zoom],.item-mini')) {
      let margin = 16;
      for (let y=0;y<32;y++) for (let x=0;x<w;x++) {
        const i=(y*w+x)*4;
        if (pixels[i+3] && Math.min(pixels[i],pixels[i+1],pixels[i+2]) < 245) {
          margin=Math.min(margin,y,31-y,32*x/w,32*(w-1-x)/w);
        }
      }
      if (margin>=4 && margin<16) img.style.scale=String(Math.min(2.4,14/(16-margin)));
      return;
    }
    if(left<3 || left>=w/3 || Math.abs(left-right)>2) return;
    const inset=100*(left+0.5)/w;
    const resize = () => {
      const width = Math.min(img.clientWidth, img.clientHeight * img.naturalWidth / img.naturalHeight);
      const edge = (img.clientWidth - width) / 2 + width * inset / 100;
      img.style.clipPath = 'inset(0 ' + Math.ceil(edge) + 'px)';
    };
    const observer = new ResizeObserver(resize);
    observers.set(img,observer);
    observer.observe(img);
    resize();
  };
  document.addEventListener('load',e=>inspect(e.target),true);
  document.querySelectorAll('main img').forEach(img=>{if(img.complete) inspect(img)});
}

const yard = document.querySelector('[data-yard]');
if (yard) runYard(yard);

function runYard(stage) {
  const film=stage.querySelector('.yard-film');
  const shots=[...film.querySelectorAll('.shot')];
  const buttons=[...stage.querySelectorAll('[data-shot]')];
  const jump=stage.querySelector('[data-jump]');
  const play=stage.querySelector('[data-weather]');
  const cycleMs=180000;
  let current=0, paused=reduced.matches, inView=true, covered=false, last=0, t=0, id=0;
  let w=0,h=0,scale,x0,y0;
  const canvas=film.querySelector('canvas');
  // The graphics card draws the fog (fog.mjs). A phone gets fewer frames: the drift is slow and the battery lasts longer.
  let createFog=null, fog=null, noFog=false, late=[];
  const interval=matchMedia('(pointer:coarse),(max-width:640px)').matches?48:32;
  function size(){
    const resolution=Math.min(1,1080/film.clientWidth);
    w=canvas.width=Math.round(film.clientWidth*resolution);
    h=canvas.height=Math.round(film.clientHeight*resolution);
    scale=Math.max(w/2043,h/770);const mobile=matchMedia('(max-width:640px)').matches;
    x0=(w-2043*scale)*(mobile?.88:.55);y0=(h-770*scale)*(mobile?.50:.52);
    wake();
  }
  // Without hardware graphics, or when frames come far too late, the still photo stays.
  function giveUp(){
    noFog=true;
    fog?.clear();
    fog=null;
    play.style.visibility='hidden';
    wake();
  }
  function draw(now){
    id=0;
    if(!createFog || noFog || paused || covered || document.hidden || !inView || current!==0)return;
    if(last && now-last<interval){wake();return}
    if(!(fog??=createFog(canvas))){giveUp();return}
    if(last && late && late.push(now-last)===30){
      if(late.sort((a,b)=>a-b)[15]>120){giveUp();return}
      late=null;
    }
    // Suspend the clock while hidden. No reset, crossfade or duplicated end frame.
    if(last)t=(t+now-last)%cycleMs;
    last=now;
    fog.draw(t/cycleMs,x0,y0,scale);
    wake();
  }
  function wake(){
    if(!createFog || noFog || paused || covered || document.hidden || !inView || current!==0){
      if(id)cancelAnimationFrame(id);
      last=id=0;
    }else if(!id)id=requestAnimationFrame(draw);
  }
  function state(){
    play.setAttribute('aria-pressed',String(!paused));play.title=paused?'Включить дымку и свет':'Остановить анимацию';
    play.setAttribute('aria-label',play.title);
    if(paused)fog?.clear();wake();
  }
  function switchTo(i){
    if(i===current)return;
    const last=shots[current], next=shots[i], button=buttons[i];
    for(const s of shots){s.getAnimations().forEach(a=>a.cancel());s.classList.toggle('live',s===next)}
    current=i;
    stage.classList.toggle('detail',i!==0);
    buttons.forEach((b,j)=>b.setAttribute('aria-pressed',String(i===j)));
    jump.href=button.dataset.path;
    jump.firstChild.textContent=i?button.textContent.trim()+' в каталоге ':'Открыть каталог ';
    play.style.visibility=i||noFog?'hidden':'visible';
    if(!reduced.matches){
      next.animate([{clipPath:'polygon(90% 0,100% 0,100% 100%,100% 100%)',opacity:1},{clipPath:'polygon(-18% 0,100% 0,100% 100%,0 100%)',opacity:1}],{duration:880,easing:'cubic-bezier(.15,.77,.24,1)'});
      last.animate([{opacity:1},{opacity:0}],{duration:740});
      jump.animate([{opacity:0,translate:'0 12px'},{opacity:1,translate:'0 0'}],{duration:480});
    }
    wake();
  }
  buttons.forEach((b,i)=>b.onclick=()=>switchTo(i));
  if(!reduced.matches){
    const easing='cubic-bezier(.16,1,.3,1)';
    for (const [i,el] of [...stage.querySelectorAll('h1,.st-find,.st-quick')].entries()){
      el.animate([{opacity:.1,translate:'0 22px'},{opacity:1,translate:'0 0'}],{duration:670,delay:i*65,easing,fill:'backwards'});
    }
  }
  play.onclick=()=>{paused=!paused;state()};
  reduced.addEventListener('change',()=>{paused=reduced.matches;state()});
  new IntersectionObserver(([entry])=>{inView=entry.isIntersecting;wake()}).observe(stage);
  document.addEventListener('visibilitychange',wake);
  // The open catalogue menu hides the scene. Leave the processor to the menu until it has closed.
  const menu=document.querySelector('.catalog-menu');
  let resume=0;
  menu?.addEventListener('toggle',()=>{
    clearTimeout(resume);
    if(menu.open){covered=true;wake()}
    else resume=setTimeout(()=>{covered=false;wake()},340);
  });
  // The system may take the graphics card away, for example after sleep. Start again when it returns.
  canvas.addEventListener('webglcontextlost',event=>{event.preventDefault();fog=null;createFog=null;wake()});
  canvas.addEventListener('webglcontextrestored',load);
  function load(){
    import('./fog.mjs?v=1').then(module=>{createFog=module.createFog;wake()},giveUp);
  }
  new ResizeObserver(size).observe(film);size();state();load();
}
const tender = document.querySelector('.tender');
if (tender) {
  const box = tender.querySelector('#parts-list-text');
  const input = tender.querySelector('#parts-list-file');
  const counter = document.createElement('div');
  counter.className='line-count';
  const lines = document.createElement('span');
  const shortcut = document.createElement('kbd');
  shortcut.textContent='Ctrl + Enter';
  counter.append(lines,shortcut);
  const footer=tender.querySelector('.sheet-foot');
  const clear=footer?.querySelector('[data-clear-sheet]');
  if(footer){
    const stage=tender.closest('.drawing');
    const opener=stage.querySelector('[data-open-sheet]');
    const search=stage.querySelector('#header-article-search');
    const small=matchMedia('(max-width:1050px)');
    const hint=()=>{search.placeholder=small.matches?'Артикул или список':'Введите артикул или вставьте список из Excel'};
    hint();
    small.addEventListener('change',hint);
    const textMode=tender.querySelector('[name=list-source][value=text]');
    function sheet(open){
      tender.hidden=!open;
      stage.classList.toggle('bulk',open);
      opener.setAttribute('aria-expanded',String(open));
      const heading=stage.querySelector('#parts-heading');
      heading.classList.toggle('visually-hidden',open);
      stage.querySelector('.st-find').hidden=open;
      stage.querySelector('.st-quick').hidden=open;
      const field=open?(textMode.checked?box:input):search;
      field.focus({preventScroll:true});
      if(stage.getBoundingClientRect().top<0)stage.scrollIntoView({block:'start',behavior:'instant'});
    }
    opener.addEventListener('click',event=>{
      if(event.metaKey||event.ctrlKey||event.shiftKey||event.altKey)return;
      event.preventDefault();
      sheet(true);
    });
    tender.querySelector('[data-back-search]').onclick=()=>sheet(false);
    search.addEventListener('paste',event=>{
      const value=event.clipboardData?.getData('text/plain')?.replace(/(?:\r?\n)+$/,'');
      if(!value||!/[\t\n\r]/.test(value))return;
      event.preventDefault();
      textMode.click();
      sheet(true);
      // Keep the existing draft and put the new rows after it.
      const prefix=box.value && !box.value.endsWith('\n')?'\n':'';
      box.setRangeText(prefix+value,box.value.length,box.value.length,'end');
      box.dispatchEvent(new Event('input',{bubbles:true}));
      box.scrollTop=box.scrollHeight;
    });
    footer.prepend(counter);
    clear.addEventListener('click',()=>{
      box.value='';
      box.dispatchEvent(new Event('input',{bubbles:true}));
      box.focus();
    });
    // Match native Excel tab stops to the divider, including when resized.
    const column=tender.querySelector('.sheet-cols span');
    const align=()=>{box.style.tabSize=column.getBoundingClientRect().width+'px'};
    new ResizeObserver(align).observe(column);
    align();
    tender.querySelector('#quote-details').addEventListener('toggle',event=>{
      if(event.target.open && event.target.contains(document.activeElement)){
        event.target.scrollIntoView({block:'start',behavior:'instant'});
      }
    });
  }else box.after(counter);
  const update=()=>{
    const count=box.value.split(/\r?\n/).filter(s=>s.trim()).length;
    if(footer){
      clear.hidden=!box.value;
      footer.querySelector('#list-example').hidden=!!count;
      lines.textContent=count?'Строк в списке — '+count:'';
      return;
    }
    lines.textContent=count?'Строк в списке — '+count:'Можно перетащить файл сюда';
  };
  box.addEventListener('input',update);update();
  box.addEventListener('keydown',e=>{
    if((e.ctrlKey||e.metaKey)&&e.key==='Enter'){
      e.preventDefault();
      tender.querySelector('[data-check-list]').click();
    }
  });
  const drag=e=>{
    if(!e.dataTransfer.types.includes('Files'))return;
    e.preventDefault();
    e.dataTransfer.dropEffect='copy';
    tender.classList.add('dragging');
  };
  tender.addEventListener('dragover',drag);
  tender.addEventListener('dragleave',e=>{
    if(!tender.contains(e.relatedTarget))tender.classList.remove('dragging');
  });
  tender.addEventListener('drop',e=>{
    tender.classList.remove('dragging');
    if(!e.dataTransfer.files.length)return;
    e.preventDefault();
    if(e.dataTransfer.files.length!==1){
      lines.textContent='Для проверки перетащите один файл.';
      return;
    }
    tender.querySelector('[name=list-source][value=file]').click();
    input.files=e.dataTransfer.files;
    input.dispatchEvent(new Event('change',{bubbles:true}));
  });
}

for (const form of document.querySelectorAll('form.stock-size')) {
  form.addEventListener('change', () => form.requestSubmit());
}
