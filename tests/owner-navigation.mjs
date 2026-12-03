import assert from 'node:assert/strict';
import {ref,computed,nextTick,effectScope} from 'vue/dist/vue.esm-bundler.js';
import {navigationIds,normalizeNavigation,moveNavigation,useOwnerNavigation} from '../src/owner-navigation.js';
assert.deepEqual(normalizeNavigation(['orders','orders','unknown']).slice(0,2),['orders','overview']);
assert.equal(normalizeNavigation([]).length,navigationIds.length);
assert.deepEqual(moveNavigation(['a','b','c'],'a','c'),['b','c','a']);
assert.deepEqual(moveNavigation(['a','b','c'],'c','a'),['c','a','b']);
assert.deepEqual(moveNavigation(['a','b'],'missing','a'),['a','b']);
const scope=effectScope();await scope.run(async()=>{
 const account=ref({owner:false,unrestricted:true}),calls=[];let fail=false;
 const n=useOwnerNavigation(computed(()=>account.value),async order=>{calls.push(order);if(fail)throw Error('Save failed');account.value={...account.value,navigationOrder:order};return {order};});
 n.toggle();assert.equal(n.editing.value,false);n.key({key:'ArrowDown',preventDefault(){}},'overview');assert.equal(calls.length,0);
 account.value={owner:true,navigationOrder:[]};await nextTick();n.toggle();assert.equal(n.editing.value,true);
 n.key({key:'ArrowDown',preventDefault(){}},'overview');await nextTick();await nextTick();assert.equal(calls.length,1);assert.equal(n.order.value[1],'overview');assert.equal(n.status.value,'تم حفظ ترتيب الأقسام');
 const restored=useOwnerNavigation(computed(()=>account.value),async()=>{});assert.equal(restored.order.value[1],'overview');
 fail=true;n.key({key:'ArrowDown',preventDefault(){}},'overview');await nextTick();await nextTick();assert.equal(n.status.value,'Save failed');assert.equal(n.order.value[1],'overview');
 // The row's DOM node moves on an upward reorder. Capture must stay on the stable nav.
 fail=false;const listeners=new Map();let captured=null;const nav={closest:()=>nav,scrollTop:0,getBoundingClientRect:()=>({top:0,bottom:500}),contains:()=>true,addEventListener:(type,fn)=>listeners.set(type,fn),removeEventListener:type=>listeners.delete(type),setPointerCapture:id=>{captured=id;},hasPointerCapture:id=>captured===id,releasePointerCapture:()=>{captured=null;}};
 const handle={closest:()=>nav,setPointerCapture(){throw Error('Cannot capture a moving row');}};
 const oldDocument=globalThis.document;let target='overview';globalThis.document={elementFromPoint:()=>({closest:()=>({dataset:{navId:target},getBoundingClientRect:()=>({top:100,height:50})})})};
 try{
  n.start({button:0,pointerId:42,currentTarget:handle,preventDefault(){}},'companies');assert.equal(captured,42);assert.equal(listeners.size,4);
  listeners.get('pointermove')({pointerId:42,currentTarget:nav,clientX:0,clientY:105});assert.ok(n.order.value.indexOf('companies')<n.order.value.indexOf('overview'),'Upward move must stay active');assert.equal(n.dragging.value,'companies');await listeners.get('pointerup')({pointerId:42});assert.equal(n.status.value,'تم حفظ ترتيب الأقسام');assert.equal(listeners.size,0);assert.equal(captured,null);
  target='cards';n.start({button:0,pointerId:43,currentTarget:handle,preventDefault(){}},'companies');listeners.get('pointermove')({pointerId:43,currentTarget:nav,clientX:0,clientY:145});assert.ok(n.order.value.indexOf('companies')>n.order.value.indexOf('cards'),'Downward move remains supported');await listeners.get('pointerup')({pointerId:43});assert.equal(listeners.size,0);
  const saved=[...n.order.value];n.start({button:0,pointerId:44,currentTarget:handle,preventDefault(){}},'companies');target='cards';listeners.get('pointermove')({pointerId:44,currentTarget:nav,clientX:0,clientY:105});listeners.get('pointercancel')();assert.deepEqual(n.order.value,saved);assert.equal(listeners.size,0);
 }finally{if(oldDocument===undefined)delete globalThis.document;else globalThis.document=oldDocument;}
 account.value={owner:false,unrestricted:true};await nextTick();assert.equal(n.editing.value,false);assert.deepEqual(n.order.value,navigationIds);
});scope.stop();console.log('Owner navigation: owner-only controls, persisted order, rollback on save failure, missing and future entries verified.');
