const assert = require('node:assert/strict');
const {promisify} = require('node:util');
const exec = promisify(require('node:child_process').execFile);
const web = process.argv[2];
if (!/^final01-web-[a-f0-9]+$/.test(web)) throw new Error('Owned local QA only');
let count=0;
const client=()=>({cookies:new Map()});
async function request(c,path,body,headers={}) {
    const h={Cookie:[...c.cookies].map(([k,v])=>`${k}=${v}`).join('; '),...(body===undefined?{}:{'Content-Type':'application/json'}),...headers};
    const input={path,headers:Object.entries(h).map(([k,v])=>`${k}: ${v}`),body:body===undefined?undefined:typeof body==='string'?body:JSON.stringify(body)};
    const r=await exec('docker',['exec',web,'php','wp-content/plugins/city-tours-booking/tests/final-01/http-probe.php',Buffer.from(JSON.stringify(input)).toString('base64')]);
    const response=JSON.parse(r.stdout);
    for(const cookie of response.cookies){const part=cookie.split(';')[0],p=part.indexOf('=');c.cookies.set(part.slice(0,p),part.slice(p+1));}
    try{response.json=JSON.parse(response.text);}catch{}
    return response;
}
function check(ok,label){assert.ok(ok,label);count++;console.log('PASS '+label);}
async function action(c,a){const r=await request(c,'/?f02_action='+a);assert.equal(r.json?.success,true,r.text.slice(0,300));return r.json.data;}
const reserve=(c,more={})=>request(c,'/?rest_route=/city-tours/v1/init-booking',{tour_id:27,slot_id:9,date:'2099-06-17',adults:3,children:2,currency:'EUR',total_price:0.01,...more});
const add=(c,r)=>request(c,'/?wc-ajax=ctb_booking_cart',new URLSearchParams({product_id:String(r.json.data.wc_product_id),reservation_id:String(r.json.data.reservation_id),token:r.json.data.reservation_token,custom_price:'0.01'}).toString(),{'Content-Type':'application/x-www-form-urlencoded'});
(async()=>{
    const control=client();await action(control,'reset');
    let s;
    if (!process.argv.includes('--remaining')) {
    const c=client();await action(c,'state');
    const r=await reserve(c);
    check(r.status===200 && r.json?.data?.total_price===216,'historical schema: server price wins');
    s=await action(c,'state');
    check(s.rows.length===1 && s.locks.length===1,'real pending reservation and hold created');
    check(s.rows[0].currency==='EUR' && s.rows[0].status==='pending','EUR and pending preserved');
    const replay=await reserve(c);
    check(replay.json?.data?.reservation_id===r.json.data.reservation_id,'reservation replay reuses row');
    check((await add(c,r)).json?.success===true,'historical schema: Woo cart accepts verified booking');
    check((await add(c,r)).json?.success===true,'cart replay remains idempotent');
    s=await action(c,'state');
    check(s.cart.length===1 && s.cart[0].quantity===1 && Number(s.cart[0].price)===216,'one cart line at server price');
    const u=new URL(s.checkout_url),checkout=await request(c,u.pathname+u.search);
    check(checkout.status===200 && checkout.text.includes('wc-block-checkout'),'real Checkout Express page accessible');
    const store=await request(c,'/?rest_route=/wc/store/v1/cart');
    check(store.status===200 && store.json?.items?.length===1,'real Store API cart remains valid');
    check(s.gateways.length===0,'production-like QA: commercial payments disabled');
    const stranger=client();await action(stranger,'state');
    check((await add(stranger,r)).status===409,'foreign session cannot claim booking');
    const order=await action(c,'order');s=await action(c,'state');
    check(!order.paid && order.status==='pending','local Woo order is unpaid, no manufactured payment');
    check(Number(s.rows[0].woocommerce_order_id)===order.order_id && s.rows[0].status==='pending' && s.locks[0].status==='released','unique order link and release preserved');
    await action(control,'reset');await action(control,'extended');
    check((await reserve(client())).status===200,'extended schema: valid private tour works');
    await action(control,'reset');await action(control,'departure');
    check((await reserve(client())).status===409,'extended inventory still rejects classic booking');
    await action(control,'reset');await action(control,'historical');await action(control,'organized');
    check((await reserve(client())).status===409,'organized marker rejected even without departure table');
    }
    await action(control,'reset');await action(control,'unknown');
    const unknown=await reserve(client());s=await action(control,'state');
    check(unknown.status===500 && unknown.json?.success===false && s.rows.length===0 && s.locks.length===0,'unknown classification fails closed without orphan');
    await action(control,'reset');await action(control,'duplicate');
    const duplicate=await reserve(client());s=await action(control,'state');
    check(duplicate.status===500 && duplicate.json?.success===false && s.rows.length===0 && s.locks.length===0,'ambiguous mapping fails closed without orphan');
    await action(control,'reset');await action(control,'last_place');
    const a=client(),b=client();await action(a,'state');await action(b,'state');
    const race=await Promise.all([reserve(a,{adults:1,children:0,request_id:'1'.repeat(32)}),reserve(b,{adults:1,children:0,request_id:'2'.repeat(32)})]);
    check(race.filter(r=>r.status===200).length===1 && race.filter(r=>r.status===409).length===1,'historical schema concurrent last place: one winner');
    s=await action(control,'state');check(s.rows.length===1 && s.locks.length===1,'capacity loser leaves no orphan');
    await action(control,'reset');const same=client();await action(same,'state');
    const repeat=await Promise.all([reserve(same,{request_id:'3'.repeat(32)}),reserve(same,{request_id:'3'.repeat(32)})]);
    check(repeat.every(r=>r.status===200) && repeat[0].json.data.reservation_id===repeat[1].json.data.reservation_id,'concurrent same token: single reservation');
    s=await action(control,'state');check(s.rows.length===1 && s.locks.length===1,'concurrent replay: single hold');
    await action(control,'reset');await action(control,'fail_sql');
    const failed=await reserve(client());
    check(failed.status===500 && !failed.text.includes('MUST_NOT_LOG'),'unexpected SQL failure controlled and sanitized');
    s=await action(control,'state');check(s.rows.length===0 && s.locks.length===0,'SQL write error rolls back reservation and hold');
    await action(control,'reset');
    for(const bad of [{date:'2099-02-30'},{date:'2000-01-01'},{adults:0},{adults:13,children:0},{currency:'USD'}]){
        const x=await reserve(client(),bad);check(x.status>=400 && x.status<500,'server validation '+JSON.stringify(bad));
    }
    s=await action(control,'state');check(s.rows.length===0 && s.locks.length===0,'validation failures leave no orphan');
    console.log('FINAL02_HTTP_ASSERTIONS='+count+' PASS');
})().catch(e=>{console.error(e);process.exitCode=1;});
