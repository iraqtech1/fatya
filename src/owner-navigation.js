import {ref,computed,watch} from 'vue/dist/vue.esm-bundler.js';
import navigationIds from '../backend/resources/admin-navigation.json' with {type:'json'};
export {navigationIds};
export function normalizeNavigation(order){return [...new Set([...(Array.isArray(order)?order:[]).filter(id=>navigationIds.includes(id)),...navigationIds])];}
export function moveNavigation(order,id,target){const next=[...order],from=next.indexOf(id),to=next.indexOf(target);if(from<0||to<0||from===to)return next;next.splice(from,1);next.splice(to,0,id);return next;}
export function useOwnerNavigation(access,save){
 const order=ref(normalizeNavigation(access.value?.navigationOrder)),editing=ref(false),dragging=ref(''),busy=ref(false),status=ref('');let previous=[],pointer=null;
 const owner=computed(()=>access.value?.owner===true);
 watch(()=>[owner.value,access.value?.navigationOrder],()=>{if(!owner.value){editing.value=false;dragging.value='';}if(!busy.value&&!dragging.value)order.value=normalizeNavigation(access.value?.navigationOrder);},{deep:true});
 async function persist(){if(!owner.value||busy.value)return;busy.value=true;status.value='جاري حفظ الترتيب…';try{const result=await save([...order.value]);order.value=normalizeNavigation(result.order);status.value='تم حفظ ترتيب الأقسام';}catch(e){order.value=normalizeNavigation(access.value?.navigationOrder);status.value=e.message||'تعذّر حفظ الترتيب';}finally{busy.value=false;}}
 function toggle(){if(!owner.value||busy.value||dragging.value)return;editing.value=!editing.value;status.value='';}
 function start(event,id){if(!owner.value||!editing.value||busy.value||event.button!==0)return;event.preventDefault();previous=[...order.value];dragging.value=id;pointer=event.pointerId;event.currentTarget.setPointerCapture(event.pointerId);}
 function move(event){if(!owner.value||!dragging.value||event.pointerId!==pointer)return;const nav=event.currentTarget.closest('nav');if(!nav)return;const bounds=nav.getBoundingClientRect();if(event.clientY<bounds.top+40)nav.scrollTop-=12;else if(event.clientY>bounds.bottom-40)nav.scrollTop+=12;const row=document.elementFromPoint(event.clientX,event.clientY)?.closest('[data-nav-id]');if(!row||!nav.contains(row))return;const id=row.dataset.navId,from=order.value.indexOf(dragging.value),to=order.value.indexOf(id),middle=row.getBoundingClientRect().top+row.getBoundingClientRect().height/2;if(from<to&&event.clientY<middle||from>to&&event.clientY>middle)return;order.value=moveNavigation(order.value,dragging.value,id);}
 function cancel(){if(dragging.value)order.value=[...previous];dragging.value='';pointer=null;}
 async function finish(event){if(event.pointerId!==pointer)return;const changed=JSON.stringify(previous)!==JSON.stringify(order.value);dragging.value='';pointer=null;if(changed)await persist();}
 function key(event,id){if(!owner.value||!editing.value||busy.value)return;if(event.key==='Escape'){event.preventDefault();cancel();return;}if(!['ArrowUp','ArrowDown'].includes(event.key))return;event.preventDefault();const i=order.value.indexOf(id),target=order.value[i+(event.key==='ArrowUp'?-1:1)];if(target){order.value=moveNavigation(order.value,id,target);void persist();}}
 return {order,editing,dragging,busy,status,owner,toggle,start,move,finish,cancel,key};
}
