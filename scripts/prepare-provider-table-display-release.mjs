import fs from 'node:fs/promises';
import path from 'node:path';
import {createHash} from 'node:crypto';
import {createRequire} from 'node:module';
const require=createRequire(import.meta.url),vr=createRequire(require.resolve('vue/package.json')),{parse}=vr('@babel/parser');
const release=path.resolve(process.argv[2]||'../provider-table-display-20261203');
const hash=(value,kind='sha256')=>createHash(kind).update(value).digest('hex');
async function live(name){const response=await fetch('https://fatyh.net/'+name,{cache:'no-store'});if(!response.ok)throw Error(name+': '+response.status);return response.text();}
const html=await live(''),mainPath=html.match(/src="([^" ]+\.js)"/)[1].replace(/^\//,'');
let main=await live(mainPath);const oldName=main.match(/Dashboard-owner-navigation-[a-f0-9]+\.js/)[0];let dashboard=await live('assets/'+oldName);
const targets=[];
function visit(node){if(!node||typeof node!=='object')return;if(node.type==='ObjectProperty'&&node.key?.name==='template'){const value=node.value.type==='StringLiteral'?node.value.value:node.value.type==='TemplateLiteral'&&node.value.expressions.length===0?node.value.quasis[0].value.cooked:'';if(value.includes('aria-label="جدول فئات وباقات المجهّز"'))targets.push(node.value);}for(const value of Object.values(node)){if(Array.isArray(value))value.forEach(visit);else if(value&&typeof value==='object')visit(value);}}
visit(parse(dashboard,{sourceType:'module'}));if(targets.length!==1)throw Error('Inspect the current provider table template');
const template=(await fs.readFile('src/ProviderCatalogTable.js','utf8')).match(/template:`([\s\S]*?)`/)[1];
if(template.includes('type="checkbox"')||template.includes('PagedList'))throw Error('Selection or pagination still present');
const target=targets[0];dashboard=dashboard.slice(0,target.start)+JSON.stringify(template)+dashboard.slice(target.end);parse(dashboard,{sourceType:'module'});
const newName='Dashboard-owner-navigation-'+hash(dashboard).slice(0,12)+'.js';main=main.replaceAll(oldName,newName);
let sw=await live('sw.js');const entry=new RegExp('(url:["\\\']'+mainPath.replace(/[.*+?^${}()|[\]\\]/g,'\\$&')+'["\\\'],revision:["\\\'])[^"\\\']+(["\\\'])');if(!entry.test(sw))throw Error('Missing runtime precache revision');sw=sw.replace(entry,(_m,a,b)=>a+hash(main,'md5')+b).replaceAll(oldName,newName);
await fs.mkdir(path.join(release,'public_html/assets'),{recursive:true});await fs.writeFile(path.join(release,'public_html',mainPath),main);await fs.writeFile(path.join(release,'public_html/assets',newName),dashboard);await fs.writeFile(path.join(release,'public_html/sw.js'),sw);await fs.writeFile(path.join(release,'manifest.json'),JSON.stringify({mainPath,newName,mainHash:hash(main),dashboardHash:hash(dashboard)},null,2));console.log(JSON.stringify({release,newName},null,2));
