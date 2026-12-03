import fs from 'node:fs/promises';
import path from 'node:path';
import {createHash} from 'node:crypto';
const release=path.resolve('../owner-navigation-drag-fix-20261203');
const digest=(data,kind='sha256')=>createHash(kind).update(data).digest('hex');
async function live(name){const r=await fetch('https://fatyh.net/'+name+'?drag-fix=20261203',{cache:'no-store'});if(!r.ok)throw Error(name+': '+r.status);return r.text();}
const html=await live(''),mainPath=html.match(/src="([^" ]+\.js)"/)[1].replace(/^\//,''),main=await live(mainPath);
const dashboardName=main.match(/Dashboard-owner-navigation-[a-f0-9]+\.js/)[0],dashboard=await live('assets/'+dashboardName),ownerName=dashboard.match(/OwnerNavigation-[a-f0-9]+\.js/)[0],previousOwner=await live('assets/'+ownerName),sw=await live('sw.js');
if(!previousOwner.includes('event.currentTarget.setPointerCapture(event.pointerId)'))throw Error('Expected the original moving-handle capture; inspect the current live release');
let owner=await fs.readFile('src/owner-navigation.js','utf8');const ids=JSON.parse(await fs.readFile('backend/resources/admin-navigation.json','utf8'));
owner=owner.replace(/^import .*;\r?\n/gm,'').replace('export {navigationIds};','');owner='import {r as ref,l as computed,w as watch} from "./'+mainPath.split('/').at(-1)+'";\nconst navigationIds='+JSON.stringify(ids)+';\n'+owner;
const newOwnerName='OwnerNavigation-'+digest(owner).slice(0,12)+'.js',newDashboard=dashboard.replaceAll(ownerName,newOwnerName),newDashboardName='Dashboard-owner-navigation-'+digest(newDashboard).slice(0,12)+'.js',newMain=main.replaceAll(dashboardName,newDashboardName);
const pattern=new RegExp('(url:["\\\']'+mainPath.replace(/[.*+?^${}()|[\]\\]/g,'\\$&')+'["\\\'],revision:["\\\'])[^"\\\']+(["\\\'])');if(!pattern.test(sw))throw Error('Missing shared runtime precache entry');const newSw=sw.replace(pattern,(_match,a,b)=>a+digest(newMain,'md5')+b);
const files={[mainPath]:newMain,['assets/'+newDashboardName]:newDashboard,['assets/'+newOwnerName]:owner,'sw.js':newSw};await fs.mkdir(path.join(release,'public_html/assets'),{recursive:true});const manifest=[];
for(const [name,data]of Object.entries(files)){await fs.writeFile(path.join(release,'public_html',name),data);manifest.push({path:name,sha256:digest(data)});}
await fs.writeFile(path.join(release,'manifest.json'),JSON.stringify(manifest,null,2));console.log(JSON.stringify({release,files:manifest.map(f=>f.path)},null,2));
