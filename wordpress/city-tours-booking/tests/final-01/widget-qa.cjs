const fs=require('node:fs'), vm=require('node:vm'), assert=require('node:assert/strict'), {webcrypto}=require('node:crypto');
const source=fs.readFileSync(require('node:path').join(__dirname,'../../assets/booking-widget.js'),'utf8');
let checks=0;
function check(value,label){assert.ok(value,label);checks++;console.log('PASS '+label);}
const good={success:true,data:{wc_product_id:10,reservation_id:20,reservation_token:'a'.repeat(32),total_price:216,currency:'EUR'}};
const json=(data,ok=true)=>({ok,status:ok?200:409,headers:{get:()=> 'application/json'},json:async()=>data});
function setup(responses) {
    const calls=[], messages=[], storage=new Map();
    const context={URLSearchParams,Uint8Array,setTimeout(){},console:{log(){},error(){}},
        window:{ctb_ajax:{booking_init_url:'/canonical',booking_cart_url:'/cart-endpoint',checkout_url:'/configured/checkout/',availability_url:'/availability'},crypto:webcrypto,sessionStorage:{getItem:k=>storage.get(k),setItem:(k,v)=>storage.set(k,v)},location:{href:'/tour'}},
        document:{readyState:'loading',addEventListener(){},querySelectorAll(){return[];}},
        fetch:async(url,options)=>{calls.push({url,options});const r=responses.shift();if(r instanceof Error)throw r;return typeof r==='function'?r():r;}
    };
    vm.createContext(context);vm.runInContext(source+'\nthis.Booking=CityToursBooking;this.initialize=initializeAllWidgets;',context);
    context.Booking.prototype.init=function(){};
    const widget=new context.Booking({dataset:{tourId:'27'}});
    widget.setLoadingState=()=>{};widget.showMessage=m=>messages.push(m);
    return {context,widget,calls,messages};
}
const run=w=>w.processBooking('2099-06-17',3,2,9,1);
(async()=>{
    let t=setup([json(good),json({success:true,data:{checkout_url:'/configured/checkout/'}})]);await run(t.widget);
    check(t.context.window.location.href==='/configured/checkout/','localized checkout used');
    check(t.calls.length===2 && t.calls[1].url==='/cart-endpoint' && !t.calls[1].options.body.has('custom_price'),'localized cart URL and no client price');
    check(!t.calls.some(c=>/clear_cart/.test(c.url)),'no destructive clear before successful add');
    for(const responses of [
        [{ok:true,headers:{get:()=> 'text/html'}}],
        [json({success:false,error:'secret SQL backend'})],
        [new Error('private network detail')],
        [json({...good,data:{...good.data,total_price:null}})],
        [json(good),{ok:true,headers:{get:()=> 'text/html'}}],
        [json(good),json({success:false},false)],
        [json(good),{ok:true,headers:{get:()=> 'application/json'},json:async()=>{throw new SyntaxError('private HTML');}}]
    ]) {
        t=setup(responses);await run(t.widget);
        check(t.context.window.location.href==='/tour' && t.widget.submitting===false && t.messages.length===1 && !/secret|private/.test(t.messages[0]),'network/JSON/rejection never redirects or leaks raw errors');
    }
    let release;
    t=setup([()=>new Promise(resolve=>{release=()=>resolve(json(good));}),json({success:true,data:{checkout_url:'/configured/checkout/'}})]);
    const first=run(t.widget);await run(t.widget);check(t.calls.length===1,'double click sends only one init request');release();await first;
    let inits=0;t=setup([]);t.context.Booking.prototype.init=function(){inits++;};
    const root={dataset:{tourId:'27'}};t.context.document.querySelectorAll=()=>[root];t.context.initialize();t.context.initialize();
    check(inits===1,'duplicate initialization is ignored');
    t=setup([new Error('network')]);let display;
    t.widget.getDateData=()=> '2099-06-17';t.widget.getParticipantsData=()=>({total:1});t.widget.updateAvailabilityDisplay=(a,m)=>{display=a;};
    const unavailable=await t.widget.checkAvailability();check(!unavailable.available && display===false,'availability network failure is not advertised as available');
    console.log('WIDGET_ASSERTIONS='+checks+' PASS');
})().catch(e=>{console.error(e);process.exitCode=1;});
