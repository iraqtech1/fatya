import fs from 'node:fs/promises';
import path from 'node:path';
import {createHash} from 'node:crypto';

const release=path.resolve('../company-catalog-display-20261203');
const digest=(data,kind='sha256')=>createHash(kind).update(data).digest('hex');
async function live(name){const response=await fetch('https://fatyh.net/'+name,{cache:'no-store'});if(!response.ok)throw Error(name+': '+response.status);return response.text();}
const html=await live(''),mainPath=html.match(/src="([^" ]+\.js)"/)[1].replace(/^\//,'');
let main=await live(mainPath);
const before=digest(main);
function replaceOnce(oldValue,newValue){if(main.split(oldValue).length!==2)throw Error('Inspect current runtime before patching: '+oldValue.slice(0,90));main=main.replace(oldValue,newValue);}
replaceOnce('price:Number(r.price),label:r.title','price:r.price===null?null:Number(r.price),label:r.title');
replaceOnce('async function C(R){var P;s.value=R,r.value=1,u.value="",await Ne(),(P=l.value)==null||P.showModal()}', 'async function C(R){var P;if(S.value[R]?.manual&&!S.value[R]?.purchasable){s.value=null;return;}s.value=R,r.value=1,u.value="",await Ne(),(P=l.value)==null||P.showModal()}');
replaceOnce('<span class="telecom-offer-price">{{number(offer.price)}} <small>{{t(\'د.ع\')}}</small></span>', '<span class="telecom-offer-price"><template v-if="offer.price!==null">{{number(offer.price)}} <small>{{t(\'د.ع\')}}</small></template><span v-else>غير متوفرة</span></span>');
for(const expression of ['child.cards[0].price','card.price'])replaceOnce('{{number('+expression+')}} {{t(\'د.ع\')}}', '<template v-if="'+expression+'!==null">{{number('+expression+')}} {{t(\'د.ع\')}}</template><span v-else>غير متوفرة</span>');
replaceOnce('<div class="web-product-bottom"><span>', '<div class="web-product-bottom"><span v-if="p.catalogOnly">غير متوفرة</span><span v-else>');
const sw=await live('sw.js');
const pattern=new RegExp('(url:["\\\']'+mainPath.replace(/[.*+?^${}()|[\]\\]/g,'\\$&')+'["\\\'],revision:["\\\'])[^"\\\']+(["\\\'])');
if(!pattern.test(sw))throw Error('Missing runtime precache revision');
const updatedSw=sw.replace(pattern,(_match,a,b)=>a+digest(main,'md5')+b);
await fs.mkdir(path.join(release,'public_html/assets'),{recursive:true});
await fs.mkdir(path.join(release,'fatya/app/Services'),{recursive:true});
await fs.writeFile(path.join(release,'public_html',mainPath),main);
await fs.writeFile(path.join(release,'public_html/sw.js'),updatedSw);
for(const name of ['CustomerCatalog.php','CompanyCatalogDisplay.php'])await fs.copyFile('backend/app/Services/'+name,path.join(release,'fatya/app/Services',name));
await fs.writeFile(path.join(release,'manifest.json'),JSON.stringify({mainPath,before,after:digest(main),files:[mainPath,'sw.js','fatya/app/Services/CustomerCatalog.php','fatya/app/Services/CompanyCatalogDisplay.php']},null,2));
console.log(JSON.stringify({release,mainPath,before,after:digest(main)},null,2));
