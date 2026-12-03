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
 account.value={owner:false,unrestricted:true};await nextTick();assert.equal(n.editing.value,false);assert.deepEqual(n.order.value,navigationIds);
});scope.stop();console.log('Owner navigation: owner-only controls, persisted order, rollback on save failure, missing and future entries verified.');
