// All timings in seconds. A single reversible timeline drives the photographs,
// the six isolated pieces, the moving light and the callout strokes.
const pi=Math.PI,end=17.2,stops=[1.55,5.75,10.95,16.3],breaks=[0,3.55,8.35,13.55,end];
const clamp=v=>Math.min(1,Math.max(0,v)),mix=(a,b,t)=>a+(b-a)*t;
const ease=x=>x*x*x*(x*(x*6-15)+10);
const phase=(v,a,b)=>ease(clamp((v-a)/(b-a)));
const asset={
 // [centre x, centre y, label x%, label baseline%, button width%, button height%, perimeter]
 hydraulics:[335,199,17,42,30,38,'96 213 284 172 374 108 423 63 542 69 572 144 485 226 185 360 92 351'],
 electrical:[714,154,42.4,32.8,19,28,'610 66 805 55 831 111 813 218 773 246 659 248 600 197'],
 engine:[1398,230,84,49.2,25,45,'1199 91 1460 39 1607 124 1591 386 1422 427 1275 395 1203 308'],
 filters:[218,711,13.5,94.2,21,34,'76 585 321 569 354 654 341 857 88 855'],
 transmission:[736,721,44.4,94.8,33,30,'440 680 613 612 942 600 1035 634 1026 859 551 865 442 794'],
 bearings:[1369,707,82,94,26,34,'1165 594 1350 563 1571 667 1565 837 1183 837']
};
const labels={
 cut:[['Двигатель',1326,425,1223,230],['Охлаждение',1505,466,1580,338],['Трансмиссия',1039,601,836,763]],
 transmission:[['Шестерня',672,620,529,467],['Подшипник',1130,410,1037,174],['Вал',368,662,671,836]],
 engine:[['Турбокомпрессор',1291,146,1015,87],['Фильтры',1156,602,897,748],['Вентилятор',1536,475,1651,724]],
 hydraulics:[['Шток',711,592,570,399],['Гильза',1225,342,1127,130]],
 electrical:[['Шкив',829,526,626,374],['Обмотка',1197,288,1023,145]],
 filters:[['Масляный фильтр',929,355,755,220],['Складчатый элемент',1416,517,1552,784]],
 bearings:[['Ролики',851,342,733,138],['Шарики',1481,592,1620,372]]
};
function opacity(el,value){el.style.opacity=value.toFixed(3)}
function pose(el,x,y,scale){
 el.style.transform='translate3d('+x.toFixed(3)+'%,'+y.toFixed(3)+'%,0) scale('+scale.toFixed(5)+')'
}
function trace(host,key){
 host.replaceChildren();
 const ns='http://www.w3.org/2000/svg';
 const paths=[];
 for(const [text,x,y,tx,ty] of labels[key]){
  const svg=document.createElementNS(ns,'svg');svg.setAttribute('viewBox','0 0 1672 941');
  const line=document.createElementNS(ns,'path');
  const right=tx>x;
  const w=Math.min(Math.abs(tx-x)*.67,Math.abs(ty-y)*.63);
  line.setAttribute('d','M'+x+' '+y+' L'+(x+(right?w:-w))+' '+ty+' H'+tx);
  line.setAttribute('fill','none');line.setAttribute('stroke','#fafafa');line.setAttribute('stroke-width','1.65');
  line.setAttribute('pathLength','1');line.setAttribute('stroke-dasharray','1');svg.append(line);
  const pin=document.createElementNS(ns,'circle');
  pin.setAttribute('cx',x);pin.setAttribute('cy',y);pin.setAttribute('r','9');
  pin.setAttribute('fill','#ffcc05');pin.setAttribute('stroke','#151515');pin.setAttribute('stroke-width','4');svg.append(pin);
  const caption=document.createElement('span');caption.textContent=text;caption.className='film-tag';
  caption.style.left=tx/16.72+'%';caption.style.top=ty/9.41+'%';host.append(svg,caption);paths.push({line,caption,pin})
 }
 return t=>paths.forEach(({line,caption,pin},i)=>{
  const u=clamp(t*1.6-i*.26);
  opacity(pin,clamp(6*u));line.style.strokeDashoffset=1-phase(u,0,.81);opacity(caption,phase(u,.49,.95))
 })
}
function pieces(atlas,links){
 const original=atlas.querySelector('img');
 const parts=[];
 for(const key of ['body',...Object.keys(asset)]){
  const [x,y,l,b,w,h,points]=asset[key]||[814,432,0,0,0,0,'382 551 469 399 609 335 785 249 904 179 1104 208 1193 368 1203 545 1121 592 503 616 363 589'];
  const hit=links.find(el=>el.dataset.key===key);
  if(!hit && key!=='body')continue;
  if(hit){
   for(const [name,value] of Object.entries({left:l,top:b,width:w,height:h}))hit.style.setProperty('--'+name,value+'%')
  }
  const image=original.cloneNode(false);
  const mask='<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 1672 941"><filter id="f" x="-35%" y="-35%" width="170%" height="170%"><feGaussianBlur stdDeviation="13"/></filter><polygon points="'+points+'" filter="url(#f)" fill="white"/></svg>';
  image.style.maskImage='url("data:image/svg+xml,'+encodeURIComponent(mask)+'")';
  image.style.maskSize='100% 100%';
  image.style.transformOrigin=x/16.72+'% '+y/9.41+'%';
  atlas.append(image);parts.push({key,x,y,hit,image})
 }
 original.className="film-floor";opacity(original,0);return parts
}
export function attach(root){
 const q=s=>root.querySelector(s),all=s=>[...root.querySelectorAll(s)];
 const stage=q('.film'),front=q('.film-start'),inside=q('.film-cut'),detail=q('.film-macro'),atlas=q('.film-spread'),tags=q('.film-tags'),vignette=q('.film-vignette'),light=q('.film-light'),options=q('.film-options'),draft=q('.film-draft');
 const first=q('.film-intro'),second=q('.film-inside'),links=all('[data-key]'),chapters=all('[data-step]'),play=q('[data-play]');
 const parts=pieces(atlas,links),still=matchMedia('(prefers-reduced-motion: reduce)');
 const pictures=new Map(),floor=q('.film-floor');
 let chosen=root.dataset.focus,macro=null,tagMode='',tagDraw=null;
 let t=0,mode=-1,run=!still.matches,visible=false,raf=0,prev=0,fly=null,prepared=false,hover='',manual=false;
 function prepare(){
  if(prepared)return;prepared=true;
  for(const image of all('img'))image.loading='eager';
  for(let link of links){
   const image=new Image();image.alt='';image.decoding='async';image.src=link.dataset.photo;
   pictures.set(link.dataset.key,image)
  }
  select(chosen)
 }
 function select(key){
  chosen=key;
  macro=all('[data-topic]').find(el=>el.dataset.topic===key);
  detail.replaceChildren(pictures.get(key));
  for(let link of links)link.classList.toggle('current',link.dataset.key===key)
 }
 function motionText(node,o,offset){
  node.hidden=o<.005;
  if(node.hidden)return;
  opacity(node,o);node.style.transform='translateY('+offset+'px)';
  node.inert=o<.5
 }
 function draw(){
  const scanning=phase(t,2.52,4.52),opening=phase(t,7.1,9.32),zoom=phase(t,12.76,14.65);
  const partIn=phase(t,8.8,9.9),out=phase(t,12.67,13.48);
  const step=t<breaks[1]?0:t<breaks[2]?1:t<breaks[3]?2:3;
  if(mode!==step){
   mode=step;stage.dataset.stage=mode;
   chapters.forEach((b,i)=>b.setAttribute('aria-pressed',String(i===step)));
  }
  chapters.forEach((b,i)=>b.style.setProperty('--played',clamp((t-breaks[i])/(breaks[i+1]-breaks[i]))));
  const loaderIn=phase(t,0,4.5);
  opacity(front,1-phase(scanning,.985,1));
  if(scanning<1){
   pose(front,3.9*(1-loaderIn),1.6*(1-loaderIn),1.114-.114*loaderIn);
   front.style.filter='brightness('+(.67+.33*phase(t,0,1.42))+')'
  }
  opacity(inside,scanning>0?1-phase(opening,.5,.97):0);
  if(scanning>0&&opening<1){
   const edge=113-132*scanning;
   inside.style.clipPath=scanning<1?'polygon('+edge+'% 0,100% 0,100% 100%,'+(edge+17)+'% 100%)':'none';
   pose(inside,-12.1*opening,-2.16*opening,1+.023*phase(t,3.6,6.85)-.525*opening);
   draft.style.strokeDashoffset=1-phase(t,2.9,4.58);
   opacity(draft,.89*(1-phase(t,4.31,5.6)));
  }
  opacity(vignette,1-opening+zoom);
  const sweep=t<6.9?(1-scanning):phase(t,13.45,16.99);
  light.style.transform='translate3d('+(sweep*570-113)+'%,0,0)';
  opacity(light,Math.sin(pi*sweep));
  opacity(atlas,phase(opening,.32,.82)*(1-phase(zoom,.34,.86)));
  if(opening>0&&zoom<1){
   const settle=links.length===6?phase(t,9.43,10.05)*(1-phase(t,12.76,13.43)):0;
   opacity(floor,settle*(hover ? .46:1));
   const selected=parts.find(p=>p.key===chosen);
   pose(atlas,(835-selected.x)/16.72*zoom, (471-selected.y)/9.41*zoom,1+.296*zoom);
   parts.forEach(({key,x,y,hit,image},i)=>{
    if(!hit){opacity(image,(1-zoom)*(1-settle));return}
    const u=phase(t,7.62+i*.114,9.42+i*.08);
    const chosenPart=key===chosen;
    const flight=1-u;
    pose(image,((805-x)/16.72)*flight,(423-y)/9.41*flight-3*Math.sin(pi*u),.47+.53*u+(chosenPart ? .68*zoom : 0));
    opacity(image,phase(u,.01,.35)*(chosenPart?1:1-out)*(key===hover?1:1-settle));
   });
  }
  opacity(options,partIn*(1-out));options.inert=partIn<.52||out>.5;
  options.style.visibility=partIn>0&&out<1?'visible':'hidden';
  opacity(detail,phase(zoom,.26,.88));
  if(zoom>0)pose(detail,2.9*(1-zoom)-1.4*phase(t,14.58,end),1.8*(1-zoom),1+.196*(1-zoom)+.026*phase(t,14.65,end));
  const tag=t<10?'cut':chosen;
  const ink=t<10?phase(t,4.18,5.499)*(1-phase(t,6.71,7.5)):phase(t,14.27,15.77);
  if(ink>0){
   if(tagMode!==tag){tagMode=tag;tagDraw=trace(tags,tag)}
   tagDraw(ink);
   tags.style.transform=tag==='cut'?inside.style.transform:detail.style.transform
  }
  opacity(tags,clamp(ink*7));
  const a=phase(t,2.65,3.53),b=phase(t,3.49,4.4),c=phase(t,6.86,7.92),d=phase(t,13.8,14.75);
  motionText(first,1-a,-28*a);
  motionText(second,b*(1-c),28*(1-b-c));
  for(const node of all('[data-topic]'))if(node!==macro)node.hidden=true;
  if(macro)motionText(macro,d,30*(1-d));
 }
 function controls(){
  const name=run?'Пауза':t>=end?'Смотреть сначала':'Продолжить';
  play.setAttribute('aria-label',name);play.title=name;
  play.querySelector('path').setAttribute('d',run?'M5 4h5v16H5zM14 4h5v16h-5z':'M6 3L21 12L6 21Z')
 }
 function schedule(){
  if(!raf&&visible&&!document.hidden)raf=requestAnimationFrame(tick)
 }
 function tick(now){
  raf=0;if(!visible||document.hidden)return;
  const dt=prev?Math.min(.08,(now-prev)/1000):0;prev=now;
  if(fly){
   fly.elapsed+=dt;
   const v=clamp(fly.elapsed/fly.duration);
   t=mix(fly.from,fly.to,v);
   if(v===1)fly=null
  }else if(run&&!(hover&&mode===2)){
   t=Math.min(t+dt,end);
   if(t===end){run=false;controls()}
  }
  draw();
  if(fly||run&&!(hover&&mode===2))schedule();
 }
 function seek(index){
  prepare();manual=true;run=false;prev=0;hover='';
  const target=stops[index];
  if(still.matches||Math.abs(target-t)<.04){t=target;fly=null;draw()}
  else fly={from:t,to:target,elapsed:0,duration:Math.min(2.42,.39+Math.abs(t-target)*.205)};
  controls();schedule()
 }
 for(let b of all('[data-step],[data-to]'))b.addEventListener('click',()=>seek(Number(b.dataset.step??b.dataset.to)));
 q('[data-next]').addEventListener('click',()=>seek((mode+1)%4));
 q('[data-prev]').addEventListener('click',()=>seek((mode+3)%4));
 play.addEventListener('click',()=>{
  prepare();manual=true;run=!run;fly=null;prev=0;if(t>=end)t=0;controls();schedule()
 });
 for(let link of links){
  link.addEventListener('click',e=>{
   if(e.metaKey||e.shiftKey||e.altKey||e.ctrlKey)return;
   e.preventDefault();prepare();select(link.dataset.key);seek(3)
  });
  const point=()=>{hover=link.dataset.key;draw()};
  const leave=()=>{hover='';prev=0;draw();schedule()};
  link.addEventListener('pointerenter',e=>{if(e.pointerType==='mouse'&&e.movementX+e.movementY!==0)point()});
  link.addEventListener('pointermove',e=>{if(e.pointerType==='mouse'&&!hover)point()});
  link.addEventListener('pointerleave',leave);
  link.addEventListener('focus',point);link.addEventListener('blur',leave)
 }
 root.addEventListener('keydown',e=>{
  if(e.key==='ArrowRight'||e.key==='ArrowLeft'){
   e.preventDefault();const index=(mode+(e.key==='ArrowRight'?1:3))%4;seek(index);chapters[index].focus({preventScroll:true})
  }
 });
 const warmUp=new IntersectionObserver(([entry])=>{if(entry.isIntersecting){prepare();warmUp.disconnect()}},{rootMargin:'500px'});
 const observe=new IntersectionObserver(([entry])=>{
  visible=entry.isIntersecting&&entry.intersectionRatio>=.3;prev=0;
  if(visible){prepare();schedule()}
 },{threshold:[0,.3]});
 const reset=()=>{
  prepare();manual=true;fly=null;t=0;run=true;prev=0;controls();draw();schedule()
 };
 document.addEventListener('visibilitychange',()=>{prev=0;schedule()});
 still.addEventListener('change',()=>{if(still.matches){run=false;fly=null;controls()}else if(!manual){run=true;controls();schedule()}});
 stage.classList.add('ready');controls();draw();warmUp.observe(root);observe.observe(root);
 return reset
}
