import {useTableToolbar} from './table-toolbar.js';
import {useViewHistory} from './view-history.js';
import {ref,computed,watch,nextTick} from 'vue/dist/vue.esm-bundler.js';
import {t} from './i18n.js';
import {pageCount,clampPage,pageItems,pageNumbers} from './pagination.js';
import './pagination.css';
export default {
  props:{historyKey:{type:String,default:''},items:{type:Array,required:true},size:{type:Number,default:8},resetKey:{default:''},admin:{type:Boolean,default:false},scroll:{type:Boolean,default:true}},
  setup(props){
    const page=ref(1),root=ref(null),pendingPage=ref(null),selectedSize=ref(10);
    const toolbarHost=useTableToolbar(root,()=>props.admin);
    const pageSize=computed(()=>props.admin?selectedSize.value:props.size);
    const total=computed(()=>pageCount(props.items.length,pageSize.value));
    const current=computed(()=>clampPage(page.value,props.items.length,pageSize.value));
    const visible=computed(()=>pageItems(props.items,current.value,pageSize.value));
    const numbers=computed(()=>pageNumbers(current.value,total.value));
    watch(()=>props.resetKey,()=>{pendingPage.value=null;page.value=1;});
    watch(selectedSize,()=>{pendingPage.value=null;page.value=1;},{flush:'sync'});
    watch(total,()=>{if(pendingPage.value&&props.items.length){page.value=clampPage(pendingPage.value,props.items.length,pageSize.value);pendingPage.value=null;}else page.value=current.value;});
    useViewHistory('pagination:'+props.historyKey,()=>({...props.admin?{size:selectedSize.value}:{},page:pendingPage.value||current.value}),state=>{if(props.admin)selectedSize.value=[10,20,30,40,50].includes(state.size)?state.size:10;const wanted=Number.isInteger(state.page)&&state.page>0?state.page:1;if(!props.items.length){pendingPage.value=wanted;return;}pendingPage.value=null;page.value=clampPage(wanted,props.items.length,pageSize.value);},{enabled:()=>!!props.historyKey});
    const label=text=>props.admin?text:t(text);
    async function change(value){page.value=clampPage(value,props.items.length,pageSize.value);await nextTick();if(props.scroll)root.value?.scrollIntoView({block:'start',behavior:matchMedia('(prefers-reduced-motion: reduce)').matches?'instant':'smooth'});}
    return {page,root,total,current,visible,numbers,label,change,selectedSize,pageSize,toolbarHost};
  },
  template:`<div class="paged-list" ref="root"><Teleport :to="toolbarHost||'body'" :disabled="!toolbarHost"><div v-if="admin" class="admin-page-size"><label>عرض <select v-model.number="selectedSize" aria-label="عدد السجلات في الصفحة"><option v-for="n in [10,20,30,40,50]" :key="n" :value="n">{{n}}</option></select> في الصفحة</label><span role="status">{{items.length?((current-1)*pageSize+1):0}}–{{Math.min(current*pageSize,items.length)}} من {{items.length}}</span></div></Teleport><slot :items="visible" :offset="(current-1)*pageSize"/>
    <nav v-if="total>1" class="pagination" :aria-label="label('التنقل بين الصفحات')">
      <div class="pagination-buttons"><button type="button" :disabled="current===1" @click="change(current-1)">{{label('السابق')}}</button>
      <template v-if="numbers[0]>1"><button type="button" @click="change(1)" :aria-label="label('الصفحة')+' 1'">1</button><span v-if="numbers[0]>2" aria-hidden="true">…</span></template>
      <button type="button" v-for="n in numbers" :key="n" :class="{active:n===current}" :aria-current="n===current?'page':undefined" :aria-label="label('الصفحة')+' '+n" @click="change(n)">{{n}}</button>
      <template v-if="numbers[numbers.length-1]<total"><span v-if="numbers[numbers.length-1]<total-1" aria-hidden="true">…</span><button type="button" @click="change(total)" :aria-label="label('الصفحة')+' '+total">{{total}}</button></template>
      <button type="button" :disabled="current===total" @click="change(current+1)">{{label('التالي')}}</button></div>
      <span class="pagination-summary" role="status">{{label('الصفحة')}} {{current}} {{label('من')}} {{total}}</span>
    </nav></div>`
};
