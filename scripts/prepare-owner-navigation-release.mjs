import fs from 'node:fs/promises';
import path from 'node:path';
import {createHash} from 'node:crypto';
const root=process.cwd(),release=path.resolve(root,'../owner-navigation-deploy-20261203'),observed=path.resolve(root,'../tmp/owner-navigation-source');
const hash=s=>createHash('sha256').update(s).digest('hex'),md5=s=>createHash('md5').update(s).digest('hex');
const read=p=>fs.readFile(path.join(root,p),'utf8');
async function live(p){const r=await fetch('https://fatyh.net/'+p+'?owner-navigation=20261203',{cache:'no-store'});if(!r.ok)throw Error(p+': '+r.status);return r.text();}
function replaceOnce(s,a,b){if(s.split(a).length!==2)throw Error('Expected one occurrence: '+a.slice(0,80));return s.replace(a,b);}
await fs.mkdir(path.join(release,'public_html/assets'),{recursive:true});
const html=await live(''),mainPath=html.match(/src="([^" ]+\.js)"/)[1].replace(/^\//,''),main=await live(mainPath),dashName=main.match(/Dashboard-[A-Za-z0-9_-]+\.js/)[0],cssName=main.match(/Dashboard-[A-Za-z0-9_-]+\.css/)[0],dashboard=await live('assets/'+dashName),css=await live('assets/'+cssName),sw=await live('sw.js');
if(dashboard.includes('fatyaOriginalSidebarSetup'))throw Error('Owner navigation is already deployed; review the live baseline before preparing another release');
if(!dashboard.includes('export{Dr as default}')||!dashboard.includes('r as o')||!dashboard.includes('l as O')||!dashboard.includes('w as ie')||!dashboard.includes('await R("/admin/session")'))throw Error('Observed runtime changed; review aliases before deploying');
const ids=JSON.parse(await read('backend/resources/admin-navigation.json'));
let owner=await read('src/owner-navigation.js');owner=owner.replace(/^import .*;\r?\n/gm,'').replace('export {navigationIds};','');owner='import {r as ref,l as computed,w as watch} from "./'+mainPath.split('/').at(-1)+'";\nconst navigationIds='+JSON.stringify(ids)+';\n'+owner;
const ownerName='OwnerNavigation-'+hash(owner).slice(0,12)+'.js';
const localDashboard=await read('src/Dashboard.js');
const oldHeader='<div class="admin-nav-label">الإدارة</div><nav><template v-for="s in visibleSections" :key="s.id">';
const newHeader=localDashboard.slice(localDashboard.indexOf('<div class="admin-nav-label">الإدارة</div>'),localDashboard.indexOf('<template v-if="s.id===managerSections[0]?.id">'));
const newEnd=localDashboard.slice(localDashboard.indexOf('</button></div><span v-if="ownerNavigation.owner.value&&ownerNavigation.editing.value"'),localDashboard.indexOf('</aside>',localDashboard.indexOf('</button></div><span v-if="ownerNavigation.owner.value&&ownerNavigation.editing.value"'))+8);
const extra=`\nimport {useOwnerNavigation as fatyaOwnerNavigation} from './${ownerName}';
const fatyaOriginalSidebarSetup=Dr.setup;
Dr.setup=function(...args){const ctx=fatyaOriginalSidebarSetup.apply(this,args);const nav=fatyaOwnerNavigation(O(()=>G.access),async order=>{const result=await R('/admin/access/navigation/save',{order});G.access={...G.access,navigationOrder:result.order};return result;});return {...ctx,ownerNavigation:nav,navSections:O(()=>{const items=ctx.visibleSections.value.filter(s=>!ctx.managerSections.value.some(i=>i.id===s.id)||s.id===ctx.managerSections.value[0]?.id).filter(s=>!ctx.sliderSections.value.some(i=>i.id===s.id)||s.id===ctx.sliderSections.value[0]?.id);return nav.owner.value?[...items].sort((a,b)=>nav.order.value.indexOf(a.id)-nav.order.value.indexOf(b.id)):items;})};};
Dr.components.GripVertical={template:'<svg xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="9" cy="5" r="1"/><circle cx="9" cy="12" r="1"/><circle cx="9" cy="19" r="1"/><circle cx="15" cy="5" r="1"/><circle cx="15" cy="12" r="1"/><circle cx="15" cy="19" r="1"/></svg>'};
if(!Dr.template.includes(${JSON.stringify(oldHeader)})||!Dr.template.includes('</button></template></nav></aside>'))throw Error('Sidebar template changed');
Dr.template=Dr.template.replace(${JSON.stringify(oldHeader)},${JSON.stringify(newHeader)}).replace('</button></template></nav></aside>',${JSON.stringify(newEnd)});
`;
const nextDashboard=dashboard+extra,nextDashName='Dashboard-owner-navigation-'+hash(nextDashboard).slice(0,12)+'.js';
const styles=await read('src/dashboard-layout.css');const nextCss=css+'\n'+styles.slice(styles.indexOf('.admin-nav-item{')),nextCssName='Dashboard-owner-navigation-'+hash(nextCss).slice(0,12)+'.css';
if(!main.includes(dashName)||!main.includes(cssName))throw Error('Missing runtime imports');const nextMain=main.replaceAll(dashName,nextDashName).replaceAll(cssName,nextCssName);
const revisionPattern=new RegExp('(url:["\\\']'+mainPath.replace(/[.*+?^${}()|[\]\\]/g,'\\$&')+'["\\\'],revision:["\\\'])[^"\\\']+(["\\\'])');
if(!revisionPattern.test(sw))throw Error('Main precache entry missing');const nextSw=sw.replace(revisionPattern,(_m,a,b)=>a+md5(nextMain)+b);
const files={[mainPath]:nextMain,['assets/'+nextDashName]:nextDashboard,['assets/'+ownerName]:owner,['assets/'+nextCssName]:nextCss,'sw.js':nextSw};
const manifest=[];for(const [name,data]of Object.entries(files)){await fs.writeFile(path.join(release,'public_html',name),data);manifest.push({path:name,sha256:hash(data)});}
const backend=[['app/Services/AdminAccess.php',await read('backend/app/Services/AdminAccess.php')],['resources/admin-navigation.json',await read('backend/resources/admin-navigation.json')]];
let policy=await fs.readFile(path.join(observed,'AdminPolicy.php'),'utf8');const localPolicy=await read('backend/app/Services/AdminPolicy.php');const gate=localPolicy.slice(localPolicy.indexOf("        if ($path === 'access/navigation/save'"),localPolicy.indexOf("        if (str_starts_with($path, 'access/'))"));policy=replaceOnce(policy,"        if (str_starts_with($path, 'access/')) {",gate+"        if (str_starts_with($path, 'access/')) {");backend.push(['app/Services/AdminPolicy.php',policy]);
let controller=await fs.readFile(path.join(observed,'AdminAccessController.php'),'utf8');controller=replaceOnce(controller,"            ['GET', 'account'] =>","            ['POST', 'navigation/save'] => $access->saveNavigationOrder($b),\n            ['GET', 'account'] =>");backend.push(['app/Http/Controllers/AdminAccessController.php',controller]);
for(const [name,data]of backend){await fs.mkdir(path.dirname(path.join(release,'fatya',name)),{recursive:true});await fs.writeFile(path.join(release,'fatya',name),data);}
await fs.writeFile(path.join(release,'manifest.json'),JSON.stringify(manifest,null,2));await fs.writeFile(path.join(release,'backend-manifest.json'),JSON.stringify(backend.map(([name,data])=>({path:name,sha256:hash(data.replace(/\s+/g,''))})),null,2));
console.log(JSON.stringify({release,files:manifest.map(x=>x.path),backend:backend.map(x=>x[0]),preservedRuntime:mainPath},null,2));
