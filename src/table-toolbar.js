import {ref,onMounted,onUpdated,onBeforeUnmount,nextTick,getCurrentInstance} from 'vue/dist/vue.esm-bundler.js';
import './table-toolbar.css';

// Teleport the existing control; its model, labels and keyboard behavior stay in Vue.
export function useTableToolbar(root,enabled=()=>true){
 const host=ref(null);if(!getCurrentInstance())return host;
 let destination=null,inline=false,disposed=false,queued=false,observer;
 const selectors='.admin-catalog-controls,.admin-panel-title,.report-heading,.proc-actions,.admin-toolbar,.featured-add,[role="tablist"],.admin-filter-toggle';
 function allowed(element){
  return element.getClientRects().length&&!element.closest('.admin-filter-panel,dialog,[role="dialog"],.admin-table-wrap,.admin-page-size,article')&&(!element.closest('.paged-list')||element.closest('.paged-list')===root.value);
 }
 function findTarget(){
  const anchor=root.value;if(!anchor||!anchor.getClientRects().length)return null;
  // Prefer the table's own heading, then the nearest preceding page actions.
  const own=[...anchor.querySelectorAll(selectors)].filter(allowed)[0];if(own)return own;
  for(let scope=anchor.parentElement;scope&&!scope.matches('.admin-shell');scope=scope.parentElement){
   const candidates=[...scope.querySelectorAll(selectors)].filter(e=>allowed(e)&&!anchor.contains(e)&&(e.compareDocumentPosition(anchor)&4));
   const target=candidates.reverse().find(e=>(!e.querySelector('[data-table-size-host]')||e.contains(host.value))&&(!e.nextElementSibling?.matches('[data-table-size-host]')||e.nextElementSibling===host.value));
   if(target)return target;
   if(scope.matches('.admin-content,main'))break;
  }
  return null;
 }
 function clear(){host.value?.remove();host.value=null;if(inline)destination?.classList.remove('table-toolbar-inline');destination=null;inline=false;}
 function sync(){
  queued=false;if(disposed)return;
  const target=enabled()?findTarget():null;if(target===destination)return;
  clear();if(!target)return;
  destination=target;const node=document.createElement('span');node.dataset.tableSizeHost='';node.className='table-page-size-host';
  inline=target.matches('[role="tablist"],.admin-filter-toggle');
  if(inline){target.classList.add('table-toolbar-inline');target.after(node);}else target.append(node);
  host.value=node;
 }
 function schedule(){if(!queued&&!disposed){queued=true;void nextTick(sync);}}
 onMounted(()=>{const scope=root.value?.closest('.admin-content')||root.value?.parentElement;if(scope&&typeof MutationObserver!=='undefined'){observer=new MutationObserver(schedule);observer.observe(scope,{subtree:true,childList:true,attributes:true,attributeFilter:['style','class','hidden']});}window.addEventListener('resize',schedule);schedule();});
 onUpdated(schedule);onBeforeUnmount(()=>{disposed=true;observer?.disconnect();window.removeEventListener('resize',schedule);clear();});
 return host;
}
