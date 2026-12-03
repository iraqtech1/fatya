import fs from 'node:fs/promises';
import path from 'node:path';
import {createHash} from 'node:crypto';
import {createRequire} from 'node:module';
const require=createRequire(import.meta.url),vueRequire=createRequire(require.resolve('vue/package.json'));
const {parse}=vueRequire('@babel/parser'),{compile}=vueRequire('@vue/compiler-dom');
const release=path.resolve(process.argv[2]||'../table-toolbar-20261203');
const hash=(s,kind='sha256')=>createHash(kind).update(s).digest('hex');
async function live(p){const r=await fetch('https://fatyh.net/'+p,{cache:'no-store'});if(!r.ok)throw Error(p+': '+r.status);return r.text();}
function walk(node,visit,parent){if(!node||typeof node!=='object')return;visit(node,parent);for(const v of Object.values(node)){if(Array.isArray(v))v.forEach(n=>walk(n,visit,node));else if(v&&typeof v==='object')walk(v,visit,node);}}
function textValue(n){return n?.type==='StringLiteral'?n.value:n?.type==='TemplateLiteral'&&!n.expressions.length?n.quasis[0].value.cooked:'';}
function component(source,marker){const found=[];walk(parse(source,{sourceType:'module'}),n=>{if(n.type==='ObjectExpression'&&n.properties.some(p=>p.key?.name==='template'&&textValue(p.value).includes(marker)))found.push(n);});if(found.length!==1)throw Error('Ambiguous component '+marker);return found[0];}
function rename(source,names){const edits=[];walk(parse(source,{sourceType:'module'}),(n,p)=>{if(n.type!=='Identifier'||!names[n.name])return;if((p?.type==='MemberExpression'&&p.property===n&&!p.computed)||(p?.type==='ObjectProperty'&&p.key===n&&!p.computed&&!p.shorthand))return;edits.push([n.start,n.end,names[n.name]]);});return edits.sort((a,b)=>b[0]-a[0]).reduce((s,[a,b,v])=>s.slice(0,a)+v+s.slice(b),source);}
function replace(source,edits){return edits.sort((a,b)=>b[0]-a[0]).reduce((s,[a,b,v])=>s.slice(0,a)+v+s.slice(b),source);}
const html=await live(''),mainPath=html.match(/src="([^" ]+\.js)"/)[1].replace(/^\//,''),cssPath=html.match(/href="([^" ]+\.css)"/)[1].replace(/^\//,'');
let main=await live(mainPath),css=await live(cssPath),sw=await live('sw.js');
const oldDashboard=main.match(/Dashboard-owner-navigation-[a-f0-9]+\.js/)[0];let dashboard=await live('assets/'+oldDashboard);
// Keep every unrelated deployed component and the shared runtime filename intact.
const pager=component(main,'class="paged-list"'),pagerSetup=pager.properties.find(p=>p.key?.name==='setup');
if(!main.slice(pagerSetup.start,pagerSetup.end).includes('selectedSize=F(10)'))throw Error('Review deployed pagination aliases');
for(const signature of ['et=Ln("m")','Wa=Ln("u")','rt=Ln("bum")'])if(!main.includes(signature))throw Error('Review lifecycle aliases');
const aliases={ref:'F',computed:'Y',watch:'Se',nextTick:'Ne',t:'ye',pageCount:'_m',clampPage:'Ps',pageItems:'mk',pageNumbers:'gk',useViewHistory:'ps',useTableToolbar:'fatyaUseTableToolbar'};
let pagerSource=(await fs.readFile('src/PagedList.js','utf8')).replace(/^import .*;\r?\n/gm,'').replace('export default','const __pager=');
pagerSource=rename(pagerSource,aliases);const pagerAst=parse(pagerSource,{sourceType:'module'}).program.body[0].declarations[0].init;
main=replace(main,[[pager.start,pager.end,pagerSource.slice(pagerAst.start,pagerAst.end)]]);
let helper=(await fs.readFile('src/table-toolbar.js','utf8')).replace(/^import .*;\r?\n/gm,'').replace('export function useTableToolbar','function fatyaUseTableToolbar');
helper=rename(helper,{ref:'F',onMounted:'et',onUpdated:'Wa',onBeforeUnmount:'rt',nextTick:'Ne',getCurrentInstance:'(()=>true)'});
if(main.includes('function fatyaUseTableToolbar(')){const existing=parse(main,{sourceType:'module'}).program.body.find(n=>n.type==='FunctionDeclaration'&&n.id.name==='fatyaUseTableToolbar');if(!existing)throw Error('Missing toolbar helper declaration');main=replace(main,[[existing.start,existing.end,helper]]);}else main+='\n'+helper+'\nexport {fatyaUseTableToolbar};\n';
const staff=component(dashboard,'access-staff-toolbar'),staffTemplate=staff.properties.find(p=>p.key?.name==='template').value,setup=staff.properties.find(p=>p.key?.name==='setup');
let template=textValue(staffTemplate);
template=template.replace('<section class="admin-access-manager"','<section ref="pageSizeRoot" class="admin-access-manager"');
if(!template.includes('<Teleport :to="pageSizeHost')){
const staffControl=template.match(/<div class="access-staff-toolbar">[\s\S]*?<\/div>/)?.[0];if(!staffControl)throw Error('Missing staff size control');
template=template.replace(staffControl,'<Teleport :to="pageSizeHost||\'body\'" :disabled="!pageSizeHost">'+staffControl.replace('class="access-staff-toolbar"','class="admin-page-size access-staff-toolbar"').replace('v-model.number="pageSize"','v-model.number="pageSize" aria-label="عدد السجلات في الصفحة"')+'</Teleport>');
const original='function('+setup.params.map(p=>dashboard.slice(p.start,p.end)).join(',')+')'+dashboard.slice(setup.body.start,setup.body.end);
const wrapped='setup(...args){const state=('+original+')(...args);const pageSizeRoot=o(null),pageSizeHost=fatyaUseTableToolbar(pageSizeRoot,()=>args[0].mode===\'staff\');return {...state,pageSizeRoot,pageSizeHost};}';
dashboard=replace(dashboard,[[staffTemplate.start,staffTemplate.end,JSON.stringify(template)],[setup.start,setup.end,wrapped]]);
dashboard='import {fatyaUseTableToolbar} from "./'+path.basename(mainPath)+'";\n'+dashboard;
}
// These deployed server-paginated screens have their own selectors rather than PagedList.
for(const [marker,kind] of [['report-center','report'],['digital-history-panel','history'],['استعلام عن دورة حياة الكارت','lookup']]){
 const object=component(dashboard,marker),node=object.properties.find(p=>p.key?.name==='template').value;let value=textValue(node);
 if(value.includes('toolbar-row-control'))continue;
 const control=value.match(/<div(?: v-if="kind!=='pin'")? class="admin-page-size">[\s\S]*?<\/div>/)?.[0];if(!control)throw Error('Missing server row selector '+kind);
 let moved=control.replace('class="admin-page-size"','class="admin-page-size toolbar-row-control"');
 moved=kind==='lookup'?moved.replace('v-if="kind!==\'pin\'"','v-if="result&&kind!==\'pin\'"'):moved.replace('<div ','<div v-if="result" ');
 value=value.replace(control,'');
 if(kind==='lookup'){value=value.replace('<form class="proc-grid"','<form class="proc-grid lookup-toolbar"').replace('</form>',moved+'</form>');}
 else {const bar=kind==='report'?'<div class="proc-actions report-export-actions">':'<div class="proc-actions">';if(!value.includes(bar))throw Error('Missing server toolbar '+kind);value=value.replace(bar,bar+moved);}
 dashboard=replace(dashboard,[[node.start,node.end,JSON.stringify(value)]]);
}
const cssExtra=await fs.readFile('src/table-toolbar.css','utf8');css=css.replace(/\n\/\* table-toolbar-v1 \*\/[\s\S]*$/,'');css+='\n/* table-toolbar-v1 */\n'+cssExtra;
for(const [name,source] of [['runtime',main],['dashboard',dashboard]]){const ast=parse(source,{sourceType:'module'});let count=0;walk(ast,n=>{if(n.type==='ObjectProperty'&&n.key?.name==='template'){const value=textValue(n.value);if(value){compile(value,{onError:e=>{throw Error(name+': '+e.message);}});count++;}}});console.log('Validated '+count+' '+name+' templates');}
const newDashboard='Dashboard-owner-navigation-'+hash(dashboard).slice(0,12)+'.js';main=main.replaceAll(oldDashboard,newDashboard);
function revise(p,content){const escaped=p.replace(/[.*+?^${}()|[\]\\]/g,'\\$&'),re=new RegExp('(url:["\\\']'+escaped+'["\\\'],revision:["\\\'])[^"\\\']+(["\\\'])');if(!re.test(sw))throw Error('Missing precache '+p);sw=sw.replace(re,(_m,a,b)=>a+hash(content,'md5')+b);}
revise(mainPath,main);revise(cssPath,css);sw=sw.replaceAll(oldDashboard,newDashboard);
const files={[mainPath]:main,[cssPath]:css,['assets/'+newDashboard]:dashboard,'sw.js':sw};
for(const [p,body] of Object.entries(files)){const out=path.join(release,'public_html',p);await fs.mkdir(path.dirname(out),{recursive:true});await fs.writeFile(out,body);}
await fs.writeFile(path.join(release,'manifest.json'),JSON.stringify({files:Object.entries(files).map(([p,body])=>({path:p,hash:hash(body)}))},null,2));console.log(release);
