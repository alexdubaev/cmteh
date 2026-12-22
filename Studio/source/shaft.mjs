import * as T from 'three';
import sections from './gears.json';
const PI=Math.PI,TAU=2*PI;
const root=document.querySelector('[data-shaft]'), canvas=root?.querySelector('canvas'), slot=root?.querySelector('.shaft-space');
const reduced=matchMedia('(prefers-reduced-motion: reduce)');
let webgl;
try{webgl=canvas.getContext('webgl2',{alpha:true,antialias:true,preserveDrawingBuffer:true})}catch{}
if(root && webgl)build();
else if(root){
 root.classList.add('still');
 const button=root.querySelector('[data-open-shaft]');
 button.onclick=()=>{
  const apart=root.classList.toggle('apart');
  button.setAttribute('aria-pressed',String(apart));
  button.querySelector('span').textContent=apart?'Собрать узел':'Разобрать узел';
 }
}
function build(){
const renderer=new T.WebGLRenderer({canvas,context:webgl,alpha:true,antialias:true});
renderer.setPixelRatio(Math.min(2,devicePixelRatio));
renderer.toneMapping=T.ACESFilmicToneMapping; renderer.toneMappingExposure=.63;
const scene=new T.Scene(),camera=new T.OrthographicCamera(-120,120,75,-75,.1,1000);
camera.position.z=440;
const rig=new T.Group(),spindle=new T.Group();scene.add(rig);rig.add(spindle);
// Large softboxes and black flags reflected in the machined surfaces.
const W=1024,H=512,hdr=new Float32Array(W*H*4);
function strip(x,a,b,f=.018){return Math.max(0,Math.min(1,(x-a)/f,(b-x)/f))}
function box(x,y,a,b,c,d,p){return p*strip(x,a,b)*strip(y,c,d,.023)}
for(let j=0;j<H;j++)for(let i=0;i<W;i++){
 const u=i/W,v=j/H,ix=4*(i+j*W);
 const white=box(u,v,0,1,.66,.736,2.7)+box(u,v,.33,.68,.85,.98,2.4)+box(u,v,.6,.73,.27,.39,3.8)+box(u,v,.01,.095,.35,.82,3.6)+box(u,v,.20,.25,.23,.72,7)+box(u,v,.88,.92,.19,.68,2.3)+box(u,v,.45,.53,.32,.6,3.2);
 const cool=box(u,v,.55,.69,.5,.75,3.2)+box(u,v,0,1,.097,.138,1.75)+box(u,v,.8,.844,.26,.70,4);
 const warm=box(u,v,.12,.17,.26,.58,2)+box(u,v,.765,.79,.43,.69,4.0);
 const base=.016+.012*Math.cos(u*TAU*3)+.073*strip(v,0,.4,.18);
 hdr.set([base+white+cool*.52+warm,base+white+cool*.76+warm*.65,base+white+cool+warm*.28,1],ix)
}
const env=new T.DataTexture(hdr,W,H,T.RGBAFormat,T.FloatType);
env.mapping=T.EquirectangularReflectionMapping;env.needsUpdate=true;
const pm=new T.PMREMGenerator(renderer);scene.environment=pm.fromEquirectangular(env).texture;pm.dispose();env.dispose();
const key=new T.DirectionalLight(0xffefd7,1.3);key.position.set(1,2,2);scene.add(key);
let seed=39;function rnd(){seed=(1664525*seed+1013904223)>>>0;return seed/4294967296}
const grain=new Uint8Array(512*512*4);
for(let y=0;y<512;y++){let l=rnd()*34;for(let x=0;x<512;x++){let b=145+l+rnd()*40;grain.set([b,b,b,255],(y*512+x)*4)}}
const tex=new T.DataTexture(grain,512,512);tex.wrapS=tex.wrapT=T.RepeatWrapping;tex.magFilter=T.LinearFilter;tex.minFilter=T.LinearMipmapLinearFilter;tex.generateMipmaps=true;tex.needsUpdate=true;
const metal=(color,r=.32,m=.97)=>new T.MeshStandardMaterial({color,roughness:r,metalness:m,roughnessMap:tex,bumpMap:tex,bumpScale:.023,side:T.DoubleSide});
const polished=metal(0xb6b8bf,.265),steel=metal(0x929599,.335),deep=metal(0x414244,.46),dark=metal(0x17181a,.5,.86),gold=metal(0xe1882e,.40,.91),bronze=metal(0x703713,.43),black=metal(0x0d1218,.59,.65);
const assemblies=[];
function group(z,travel){
 const g=new T.Group();g.position.z=z;g.userData={z,travel};spindle.add(g);assemblies.push(g);return g
}
function mesh(g,geo,mat){const o=new T.Mesh(geo,mat);g.add(o);return o}
function lathe(g,p,mat=steel,n=144){
 const pts=p.map(x=>new T.Vector2(...x));pts.push(pts[0].clone());
 const geo=new T.LatheGeometry(pts,n);geo.rotateX(PI/2);return mesh(g,geo,mat)
}
function washer(g,z,r,R,h,mat=steel,b=.23){
 const t=h/2;b=Math.min(b,t*.65,(R-r)*.3);
 return lathe(g,[[r+b,z-t],[R-b,z-t],[R,z-t+b],[R,z+t-b],[R-b,z+t],[r+b,z+t],[r,z+t-b],[r,z-t+b]],mat)
}
function loop(g,z,r,t,mat=deep){
 const obj=mesh(g,new T.TorusGeometry(r,t,8,144),mat);obj.position.z=z;return obj
}
function circular(g,z,rad,n,f){for(let i=0;i<n;i++){const a=i*TAU/n,o=f(i);o.position.set(rad*Math.cos(a),rad*Math.sin(a),z);o.rotation.z=a}}
function teeth(g,n,width,twist,r0,mat){
 const profile=sections[n],N=profile.length,half=width/2;
 const a= n===25?.22:.42;
 const bands=[[0,0,r0],[0,1,-a],[a,1,0]];
 for(let i=1;i<9;i++)bands.push([a+(width-2*a)*i/9,1,0]);
 bands.push([width-a,1,0],[width,1,-a],[width,0,r0],[0,0,r0]);
 const xyz=[],uv=[],tri=[],colors=[];const rad=profile.map(([x,y])=>Math.hypot(x,y)),min=Math.min(...rad),max=Math.max(...rad);
 bands.forEach(([z,f,b],j)=>{
  const t=(z/width-.5)*twist;
  profile.forEach(([x,y],i)=>{
    const phi=Math.atan2(y,x)+t,r=Math.hypot(x,y)*f+b;
    const light=f?(.095+.9*Math.pow((rad[i]-min)/(max-min),.68)):0.22;
    const value=(j===1||j===bands.length-3)?Math.min(light+.5,1.15):light;
    colors.push(value,value,value);
    xyz.push(r*Math.cos(phi),r*Math.sin(phi),z-half);uv.push(4*i/N,j/7);
    if(j){let l=j*N+i,k=j*N+(i+1)%N;tri.push(l-N,k-N,l,l,k-N,k)}
  })
 });
 const geo=new T.BufferGeometry();geo.setIndex(tri);geo.setAttribute('position',new T.Float32BufferAttribute(xyz,3));geo.setAttribute('uv',new T.Float32BufferAttribute(uv,2));geo.computeVertexNormals();
 geo.setAttribute("color",new T.Float32BufferAttribute(colors,3));const finish=mat.clone();finish.vertexColors=true;mesh(g,geo,finish)
}
function drivetrain(z,n,R,w,angle,travel){
 const g=group(z,travel),h=w/2;
 teeth(g,n,w,angle,R-4,steel);
 const radius=(R-5.3+16.9)/2;
 const size=(R-5.3-16.9)*.35,holes=n===34?9:7;
 const shape=new T.Shape();shape.absarc(0,0,R-4,0,TAU,false);
 const center=new T.Path();center.absarc(0,0,16.3,0,TAU,true);shape.holes.push(center);
 if(size>1.3)for(let k=0;k<holes;k++){const a=k*TAU/holes,path=new T.Path();path.absarc(radius*Math.cos(a),radius*Math.sin(a),size,0,TAU,true);shape.holes.push(path)}
 const web=new T.ExtrudeGeometry(shape,{depth:w*.56,bevelSegments:2,steps:1,bevelSize:.18,bevelThickness:.18,curveSegments:26});web.translate(0,0,-w*.28);
 mesh(g,web,deep);
 washer(g,0,R-5.3,R-3.96,w+.1,polished,.2);
 washer(g,0,15,16.9,w+1.5,steel,.45);
 for(let side of [-1,1]){
  const face=side*w*.285;
  if(size>1.3){
    const edge=new T.TorusGeometry(size+.18,.115,7,48);
    circular(g,face+.10*side,radius,holes,()=>mesh(g,edge,steel))
  }
  loop(g,side*(h+.04),R-4.8,.064,dark);
  loop(g,side*(h+.75),15.6,.12,deep);
  loop(g,side*(h+.76),14.9,.075,polished)
 }
 return g
}
function bearing(z,travel){
 const g=group(z,travel);
 washer(g,0,14.95,16.5,14,polished,.55);washer(g,0,23,26.8,14,steel,.6);
 for(let k of [-1,1]){
  washer(g,k*5.93,17.1,21.9,.72,gold);washer(g,k*4.85,15.75,23.2,.35,dark);
  loop(g,k*7,25.25,.1,deep);loop(g,k*7,15.43,.075,deep);
  loop(g,k*6.28,17.1,.12,bronze);loop(g,k*6.28,21.88,.12,bronze)
 }
 const r=new T.Group();lathe(r,[[.01,-5.5],[3.14,-5.5],[3.49,-5.14],[3.49,5.14],[3.14,5.5],[.01,5.5]],polished,40);
 circular(g,0,19.5,16,()=>{let o=r.clone();g.add(o);return o});
 const pin=new T.CylinderGeometry(.66,.66,13.1,12).rotateX(PI/2);
 circular(g,0,19.5,16,()=>mesh(g,pin,bronze));g.children.slice(-16).forEach(o=>o.position.applyAxisAngle(new T.Vector3(0,0,1),PI/16));
 return g
}
const core=group(0,0);
lathe(core,[[3,-94],[9,-94],[10,-93],[10,-85],[12,-83],[12,87],[11.3,88],[4.3,88],[3,86.5]],polished);
for(let i=0;i<9;i++)loop(core,-93+i*.83,10,.34,steel);
for(let i=0;i<4;i++)loop(core,82.6+i*1.1,12.04,.18,deep);
washer(core,87.6,.1,4.2,.15,black);
washer(core,88,4.6,10.6,.12,steel);
washer(core,0,11.99,14.94,110,steel);const near=group(68,0);teeth(near,25,26,.0,11.97,steel);
const far=group(-75,0);teeth(far,18,15,0,11.96,deep);
drivetrain(14,34,37.8,20,.29,5);
drivetrain(-17,27,29.4,19,-.32,-14);
drivetrain(-39,22,23.4,16,.39,-34);
bearing(42,43);bearing(-58,-69);
for(const [z,r,w,t] of [[53,16,5,55],[32,19,4.6,26],[28.3,20,1.5,18],[1,17,3.7,0],[-4,16.5,4,-5],[-29,15,2,-23],[-48,16,1.3,-49],[-67,16,3,-80]]){
 const g=group(z,t);washer(g,0,14.95,Math.max(15.7,r),w,deep);washer(g,0,r-.5,r+.13,w*.55,polished)
}
const dog=group(27,17);teeth(dog,30,3.5,0,12.1,deep);
const seat=group(-3,-5);washer(seat,0,12,17.35,.8,gold);
let open=0,target=0,yaw=-1.00,pitch=.43,spin=0,down=null,visible=false,raf=0,animating=!reduced.matches,prev=0;
const expand=root.querySelector('[data-open-shaft]'), play=root.querySelector('[data-rotate]'), reset=root.querySelector('[data-reset]');
// Pin both catalogue links to their own assembly in the exploded view.
const pins=Array.from(root.querySelectorAll('[data-callout]'),link=>{
 const gear=link.dataset.callout==='transmission';
 const g=assemblies.find(g=>g.userData.z===(gear?14:42));
 const leader=root.querySelector('[data-leader="'+link.dataset.callout+'"]');
 return {g,link,gear,line:leader.querySelector('line'),dot:leader.querySelector('circle')};
});
const projected=new T.Vector3(), canLabel=matchMedia('(min-width:1200px)');
let previous='';
function callouts(w,h){
 const show=target===1 && open>.75 && canLabel.matches && Math.abs(yaw+1)<.25 && Math.abs(pitch-.43)<.18;
 root.classList.toggle('labelled',show);
 if(!show){previous='';return}
 const key=[w,h,open,pitch,yaw].join();
 if(key===previous)return;
 previous=key;
 for(const {g,link,gear,line,dot} of pins){
  g.getWorldPosition(projected);projected.project(camera);
  const x=(1+projected.x)*w/2+slot.offsetLeft;
  const y=(1-projected.y)*h/2+slot.offsetTop;
  line.setAttribute('x1',x);line.setAttribute('y1',y);
  line.setAttribute('x2',link.offsetLeft+link.offsetWidth*(gear?.2:.8));
  line.setAttribute('y2',link.offsetTop+link.offsetHeight*.5);
  dot.setAttribute('cx',x);dot.setAttribute('cy',y);
 }
}
function fit(){
 const w=slot.clientWidth,h=slot.clientHeight;if(!w||!h)return;
 renderer.setSize(w,h,false);camera.left=-w/2;camera.right=w/2;camera.top=h/2;camera.bottom=-h/2;
 draw()
}
function draw(){
 const w=slot.clientWidth,h=slot.clientHeight,span=183+116*open;
 rig.rotation.set(0,yaw-.15*open,pitch,'ZXY');spindle.rotation.z=spin;
 camera.zoom=Math.min(w/(span+2),h/(span*Math.abs(Math.sin(pitch))*.72+77));camera.updateProjectionMatrix();
 assemblies.forEach(g=>g.position.z=g.userData.z+g.userData.travel*open);
 rig.position.x=-5-12*open;
 renderer.render(scene,camera); callouts(w,h)
}
function wake(){if(visible&&!raf&&!document.hidden)raf=requestAnimationFrame(frame)}
function frame(now){
 raf=0;if(!visible||document.hidden)return;
 const dt=prev?Math.min(.06,(now-prev)/1000):0;prev=now;
 if(!down&&animating)spin+=dt*.32;
 open+=(target-open)*(1-Math.exp(-dt*5.5));if(Math.abs(target-open)<.001)open=target;
 draw();if(open!==target||animating&&!down)wake()
}
function buttons(){
 expand.setAttribute('aria-pressed',String(!!target));expand.querySelector('span').textContent=target?'Собрать узел':'Разобрать узел';
 play.setAttribute('aria-label',animating?'Остановить вращение':'Включить вращение');play.setAttribute('aria-pressed',String(animating));
 root.classList.toggle('apart',!!target);wake()
}
expand.onclick=()=>{target=1-target;if(reduced.matches)open=target;buttons()};
play.onclick=()=>{animating=!animating;buttons()};
reset.onclick=()=>{yaw=-1.00;pitch=.43;spin=0;target=0;animating=!reduced.matches;buttons()};
canvas.addEventListener('pointerdown',e=>{canvas.setPointerCapture(e.pointerId);down=[e.clientX,e.clientY,yaw,pitch];animating=false;buttons()});
canvas.addEventListener('pointermove',e=>{if(!down)return;yaw=down[2]+(e.clientX-down[0])*.009;pitch=down[3]-(e.clientY-down[1])*.007;wake()});
canvas.addEventListener('lostpointercapture',()=>{down=null;wake()});
canvas.addEventListener('keydown',e=>{if(['ArrowLeft','ArrowRight','ArrowDown','ArrowUp'].includes(e.key)){e.preventDefault();yaw+=e.key==='ArrowLeft'?-.13:e.key==='ArrowRight'?.13:0;pitch+=e.key==='ArrowDown'?-.1:e.key==='ArrowUp'?.1:0;wake()}});
document.addEventListener('visibilitychange',wake);
reduced.addEventListener('change',()=>{animating=!reduced.matches;if(reduced.matches)open=target;buttons()});
new ResizeObserver(fit).observe(slot);
new IntersectionObserver(([entry])=>{visible=entry.isIntersecting;prev=0;wake()}).observe(root);
fit();buttons();root.classList.add('ready')
}