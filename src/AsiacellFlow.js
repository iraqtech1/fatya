import {useViewHistory} from './view-history.js';
import {ref,computed,nextTick,onBeforeUnmount,onMounted} from 'vue/dist/vue.esm-bundler.js';
import {ArrowRight,ChevronLeft,CreditCard,Smartphone,Wifi,X,Check,Plus,Minus,RotateCcw} from 'lucide-vue-next';
import {t} from './i18n.js';
import {limitPhoneInput} from './phone-input.js';
import PaymentMethods from './PaymentMethods.js';
import {ASIACELL_SERVICES,serviceOffers,buildAsiacellCheckout} from './asiacell-services.js';
import './asiacell-flow.css';

export default {
  components:{ArrowRight,ChevronLeft,CreditCard,Smartphone,Wifi,X,Check,Plus,Minus,RotateCcw,PaymentMethods},
  props:{product:{type:Object,required:true},preview:Boolean,initialDraft:Object},
  emits:['back','checkout'],
  setup(props,{emit}){
    const draft=props.initialDraft;
    const service=ref(draft?.service||''),index=ref(draft?.index??null),quantity=ref(draft?.quantity||1),recipient=ref(draft?.recipient||''),method=ref(draft?.method||'Qi');
    const sheet=ref(null),heading=ref(null),error=ref('');
    const icons={CreditCard,Smartphone,Wifi};
    const refundNotice=props.preview?'إذا فشل طلبك نقوم باسترداد المبلغ تلقائياً خلال أقل من 24 ساعة.':'النتيجة غير المؤكدة تُراجع مع الشركة؛ لا يُعاد الشراء تلقائياً. الاسترجاع حسب مراجعة الدفع.';
    const isNativeAsiacell=/اسياسيل|آسياسيل|asiacell/i.test(props.product.name+' '+props.product.en);
    const services=computed(()=>isNativeAsiacell?ASIACELL_SERVICES:ASIACELL_SERVICES.map(s=>({...s,label:s.label.replace('آسياسيل',props.product.name),description:s.description.replace('آسياسيل',props.product.name)})));
    const brandLabel=isNativeAsiacell?'Asiacell':props.product.en||props.product.name;
    const current=computed(()=>services.value.find(item=>item.id===service.value));
    const offers=computed(()=>serviceOffers(props.product,service.value,props.preview));
    const selected=computed(()=>offers.value[index.value]);
    const total=computed(()=>(selected.value?.price||0)*(service.value==='cards'?quantity.value:1));
    const number=value=>new Intl.NumberFormat('en-US').format(value);
    const offerTitle=offer=>offer.label?(offer.customLabel?offer.label:t(offer.label)):number(offer.value)+' '+t(props.product.unit||'د.ع');
    async function focusHeading(){await nextTick();heading.value?.focus();}
    function chooseService(id){service.value=id;index.value=null;quantity.value=1;error.value='';focusHeading();}
    useViewHistory('asiacell',()=>({service:service.value,index:index.value}),state=>{
      service.value=services.value.some(s=>s.id===state.service)?state.service:'';index.value=Number.isInteger(state.index)?state.index:null;
    });
    function back(){if(props.initialDraft?.fromCatalog){emit('back');return;}if(service.value){service.value='';index.value=null;focusHeading();}else emit('back');}
    async function chooseOffer(value){if(offers.value[value]?.manual&&!offers.value[value]?.purchasable){index.value=null;return;}index.value=value;quantity.value=1;error.value='';await nextTick();sheet.value?.showModal();}
    onMounted(()=>{if(index.value!==null)chooseOffer(index.value);});
    function closeSheet(){sheet.value?.close();error.value='';}
    async function reopen(){error.value='';await nextTick();sheet.value?.showModal();}
    function proceed(){try{
      const checkout=buildAsiacellCheckout(props.product,{service:service.value,index:index.value,quantity:quantity.value,recipient:recipient.value,method:method.value},props.preview);
      closeSheet();emit('checkout',checkout);
    }catch(e){error.value=e.message;}}
    onBeforeUnmount(()=>sheet.value?.close());
    return {brandLabel,refundNotice,limitPhoneInput,t,services,icons,service,index,quantity,recipient,method,sheet,heading,error,current,offers,selected,total,number,offerTitle,chooseService,chooseOffer,back,closeSheet,reopen,proceed};
  },
  template:`<section class="asiacell-flow" :aria-label="(product.translations?product.name:t(product.name))">
    <div class="telecom-breadcrumb"><button type="button" @click="back"><ArrowRight :size="18"/><span>{{service?(product.translations?product.name:t(product.name)):t('رجوع')}}</span></button><span v-if="service">{{t(current.label)}}</span></div>
    <div class="telecom-title"><div><p>{{t('اتصالات')}}</p><h1 ref="heading" tabindex="-1">{{service?t(current.label):(product.translations?product.name:t(product.name))}}</h1></div><span class="asiacell-wordmark" dir="ltr">{{brandLabel}}</span></div>
    <template v-if="!service">
      <div class="telecom-services"><button v-for="item in services" :key="item.id" type="button" class="telecom-service" @click="chooseService(item.id)"><span class="telecom-service-icon"><component :is="icons[item.icon]" :size="24"/></span><span class="telecom-service-copy"><strong>{{t(item.label)}}</strong><small>{{t(item.description)}}</small></span><ChevronLeft :size="19"/></button></div>
    </template>
    <template v-else>
      <div v-if="offers.length" class="telecom-offers" role="radiogroup" :aria-label="t(current.label)"><label v-for="(offer,i) in offers" :key="offer.value" class="telecom-offer" :class="{'is-selected':index===i}"><input type="radio" name="asiacell-offer" :disabled="offer.manual&&!offer.purchasable" :checked="index===i" @change="chooseOffer(i)"/><img v-if="offer.image" class="telecom-provider-image" :src="offer.image" :alt="offer.label" loading="lazy" referrerpolicy="no-referrer" @error="$event.target.hidden=true"/><span class="telecom-offer-copy"><strong>{{offerTitle(offer)}}</strong><small v-if="offer.manual&&!offer.purchasable">غير متاحة للطلب حالياً</small><small v-if="offer.description">{{offer.customDescription?offer.description:t(offer.description)}}</small><small v-for="(info,j) in offer.serviceInfo||[]" :key="j" dir="auto">{{info.label}}: {{info.value}}</small></span><span class="telecom-offer-price"><template v-if="offer.price!==null">{{number(offer.price)}} <small>{{t('د.ع')}}</small></template><span v-else>غير متوفرة</span></span></label></div>
      <div v-else class="telecom-unavailable"><Wifi :size="30"/><h2>{{t('هذه الخدمة قيد التجهيز')}}</h2><p>{{t('تظهر الفئات والأسعار بعد تفعيل الخدمة')}}</p></div>
      <p v-if="offers.length" class="telecom-refund-note" role="note"><RotateCcw :size="16" aria-hidden="true"/><span>{{t(refundNotice)}}</span></p>
      <button v-if="selected" type="button" class="primary wide telecom-continue" @click="reopen">{{t('متابعة')}} · {{number(total)}} {{t('د.ع')}}</button>
    </template>
    <dialog ref="sheet" class="telecom-sheet" @cancel="error=''" :aria-label="t('تفاصيل الطلب')"><template v-if="selected"><div class="telecom-sheet-heading"><div><p>{{t(current.label)}}</p><h2>{{offerTitle(selected)}}</h2></div><button type="button" @click="closeSheet" :aria-label="t('إغلاق')"><X :size="20"/></button></div>
      <form @submit.prevent="proceed">
        <label v-if="service!=='cards'" class="telecom-recipient">{{t('رقم الهاتف المستفيد')}}<input v-model="recipient" @input="recipient=limitPhoneInput($event)" type="tel" inputmode="numeric" autocomplete="tel-national" dir="ltr" minlength="11" maxlength="11" pattern="07[0-9]{9}" required placeholder="07700000000"/><small>{{t('تأكد من الرقم قبل المتابعة')}}</small></label>
        <div v-else class="quantity-row"><span>{{t('الكمية')}}</span><div class="stepper"><button type="button" :disabled="quantity<=1" @click="quantity--" :aria-label="t('تقليل الكمية')"><Minus :size="18"/></button><span>{{quantity}}</span><button type="button" :disabled="quantity>=20" @click="quantity++" :aria-label="t('زيادة الكمية')"><Plus :size="18"/></button></div></div>
        <p v-if="selected.manual" class="telecom-refund-note">الدفع يدوي: أرسل الطلب ثم تواصل مع الإدارة لتسديد المبلغ. الشحن يبدأ بعد تأكيد الاستلام.</p><PaymentMethods v-else v-model="method"/><div class="total"><span>{{t('المجموع')}}</span><strong>{{number(total)}} <small>{{t('د.ع')}}</small></strong></div><p v-if="error" class="telecom-error" role="alert">{{t(error)}}</p><p class="telecom-refund-note" role="note"><RotateCcw :size="16" aria-hidden="true"/><span>{{t(refundNotice)}}</span></p><button type="submit" class="primary wide">{{selected.manual?'إرسال طلب دفع يدوي':t('متابعة للدفع')}}</button>
      </form></template></dialog>
  </section>`
};
