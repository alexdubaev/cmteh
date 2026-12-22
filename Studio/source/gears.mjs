// Sculta's involute sections are lofted into continuous helical teeth in shaft.mjs.
import {exportMesh} from 'sculta-3d';
import fs from 'node:fs';
const gears={};
for(const [n,m] of [[34,2.4],[27,2.4],[22,2.4],[25,1.1],[18,1.7],[30,1.36]]){
 const bytes=await exportMesh('wheel = gear('+n+',module='+m+',h=10,bore=0)','obj');
 const pts=new Map();
 for(const row of new TextDecoder().decode(bytes).split('\n')){
  if(!row.startsWith('v '))continue;
  const [,x,y,z]=row.split(' ').map(Number);
  if(z<0 || Math.hypot(x,y)<6)continue;
  const phi=Math.atan2(y,x);
  pts.set(phi,[x,y]);
 }
 const list=[...pts].sort((a,b)=>a[0]-b[0]).map(e=>e[1]);
 console.log(n,list.length,Math.min(...list.map(([x,y])=>Math.hypot(x,y))),Math.max(...list.map(([x,y])=>Math.hypot(x,y))));
 gears[n]=list;
}
fs.writeFileSync('gears.json',JSON.stringify(gears));
