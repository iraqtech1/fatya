export function packageCatalogGroups(offers=[]){
 const groups=new Map();
 for(const offer of offers){
  const path=offer.groupPath||[],key=offer.type+':'+(path.length?path.map(g=>g.remote_id).join('/'):'root');
  if(!groups.has(key))groups.set(key,{key,title:path.length?path.map(g=>g.name).join(' / '):({topup:'شحن الرصيد',bundle:'الباقات',bill:'الفواتير'}[offer.type]||offer.type),rows:[]});
  groups.get(key).rows.push(offer);
 }
 return [...groups.values()];
}
