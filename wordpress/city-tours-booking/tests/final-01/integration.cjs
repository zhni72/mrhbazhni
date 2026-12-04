const assert = require('node:assert/strict');
const base = process.argv[2];
const container = process.argv[3];
const execFile = require('node:util').promisify(require('node:child_process').execFile);
if (!/^final01-web-[a-f0-9]+$/.test(container)) throw new Error('Owned QA container required');
if (!/^http:\/\/127\.0\.0\.1:\d+$/.test(base)) throw new Error('Local QA URL required');
let checks = 0;
const client = () => ({ cookies: new Map() });
async function request(c, path, data, headers = {}) {
    const h = {Cookie:[...c.cookies].map(([k,v]) => `${k}=${v}`).join('; '), ...(data === undefined ? {} : {'Content-Type':'application/json'}), ...headers};
    const input={path,headers:Object.entries(h).map(([k,v])=>`${k}: ${v}`),body:data===undefined?undefined:(typeof data==='string'?data:JSON.stringify(data))};
    const result=await execFile('docker',['exec',container,'php','wp-content/plugins/city-tours-booking/tests/final-01/http-probe.php',Buffer.from(JSON.stringify(input)).toString('base64')],{maxBuffer:4*1024*1024});
    const response=JSON.parse(result.stdout);
    for (const cookie of response.cookies) {
        const part = cookie.split(';')[0]; const p = part.indexOf('=');
        c.cookies.set(part.slice(0,p),part.slice(p+1));
    }
    const text = response.text;
    let json; try { json = JSON.parse(text); } catch (_) {}
    return {status:response.status,json,text};
}
async function action(c, name) {
    const r = await request(c,'/?final01_action='+name);
    assert.equal(r.status,200,`fixture ${name}: ${r.text.slice(0,400)}`);
    assert.equal(r.json?.success,true,`fixture ${name}: ${r.text.slice(0,400)}`);
    return r.json.data;
}
const payload = changes => ({tour_id:27,date:'2099-06-17',slot_id:9,adults:3,children:2,currency:'EUR',total_price:0.01,...changes});
const reserve = (c,p={}) => request(c,'/?rest_route=/city-tours/v1/init-booking',payload(p));
async function add(c, r, changes={}) {
    const d=r.json.data;
    const form = new URLSearchParams({product_id:String(d.wc_product_id),reservation_id:String(d.reservation_id),token:d.reservation_token,custom_price:'0.01',...changes});
    return request(c,'/?wc-ajax=ctb_booking_cart',form.toString(),{'Content-Type':'application/x-www-form-urlencoded'});
}
function ok(condition,label) {assert.ok(condition,label);checks++; console.log('PASS '+label);}
(async()=>{
    const control=client(); await action(control,'reset');
    const a=client(); await action(a,'state');
    const r=await reserve(a);
    ok(r.status===200 && r.json?.data?.total_price===216,'REST server pricing and discount ignore client price');
    const retry=await reserve(a);
    ok(retry.json.data.reservation_id===r.json.data.reservation_id,'persistent REST replay returns same reservation');
    let state=await action(a,'state');
    ok(state.rows.length===1 && state.locks.length===1 && state.rows[0].base_price_adult==='60.00' && state.rows[0].base_price_child==='30.00','required SQL base prices and single pending hold');
    ok((await add(a,r)).json?.success===true,'actual Woo add booking');
    ok((await add(a,r)).json?.success===true,'idempotent Woo add replay');
    state=await action(a,'cart_state');
    ok(state.cart.length===1 && state.cart[0].quantity===1 && Number(state.cart[0].price)===216,'one cart item at authoritative price: '+JSON.stringify(state.cart));
    const stranger=client();await action(stranger,'state');
    ok((await add(stranger,r)).status===409,'another session cannot claim token');
    ok((await add(a,r,{product_id:'999999'})).status===409,'forged product rejected');
    ok((await add(a,r,{token:'f'.repeat(32)})).status===409,'forged token rejected');
    await request(a,'/?clear_cart=1');
    ok((await action(a,'state')).cart.length===1,'GET cannot empty cart');
    const cartPath=new URL(state.cart_url);
    const cartPage=await request(a,cartPath.pathname+cartPath.search);
    ok(cartPage.status===200 && cartPage.text.includes('216'),'real cart page renders authoritative amount');
    const order=await action(a,'order');
    ok(order.status==='on-hold' && order.paid===false,'real Woo order remains unpaid');
    state=await action(a,'state');
    ok(Number(state.rows[0].woocommerce_order_id)===order.order_id && state.rows[0].status==='pending' && state.locks[0].status==='released','exclusive order link replaces hold without confirmation');
    ok(state.gateways.length===0,'no payment gateway enabled');
    await action(a,'cancel');
    ok((await action(a,'state')).rows[0].status==='cancelled','natural Woo cancellation sync');
    ok((await reserve(a)).status===409,'cancelled token is not resurrected');

    for (const bad of [{tour_id:0},{slot_id:999},{date:'2000-01-01'},{date:'2099-02-30'},{adults:0},{children:-1},{adults:13,children:0},{adults:1.5},{currency:'USD'}]) {
        await action(control,'reset');
        const c=client(); const response=await reserve(c,bad);
        ok(response.status>=400 && response.status<500 && (await action(control,'state')).rows.length===0,'invalid request '+JSON.stringify(bad));
    }
    await action(control,'reset'); await action(control,'invalid_slot');
    ok((await reserve(client())).status===400,'inactive time slot rejected');
    await action(control,'reset'); await action(control,'organized');
    ok((await reserve(client())).status===409,'City authority refuses organized departure inventory');

    await action(control,'reset'); await action(control,'last_place');
    const x=client(),y=client(); await action(x,'state');await action(y,'state');
    const race=await Promise.all([reserve(x,{adults:1,children:0,request_id:'1'.repeat(32)}),reserve(y,{adults:1,children:0,request_id:'2'.repeat(32)})]);
    ok(race.filter(r=>r.status===200).length===1 && race.filter(r=>r.status===409).length===1,'two simultaneous HTTP clients: exactly one last-place winner');
    state=await action(control,'state');
    ok(state.rows.length===1 && state.locks.length===1,'concurrent loser leaves no partial reservation');

    await action(control,'reset');
    const same=client();await action(same,'state');
    const repeated=await Promise.all([reserve(same,{request_id:'3'.repeat(32)}),reserve(same,{request_id:'3'.repeat(32)})]);
    ok(repeated.every(r=>r.status===200) && repeated[0].json.data.reservation_id===repeated[1].json.data.reservation_id,'simultaneous same-token requests are idempotent');
    await action(control,'reset');await action(control,'fail_sql');
    ok((await reserve(client())).status===500,'mid-transaction SQL error is controlled');
    state=await action(control,'state');
    ok(state.rows.length===0 && state.locks.length===0,'SQL error rolls back reservation and hold');
    await action(control,'delete_trigger');

    await action(control,'reset');await action(control,'last_place');
    const old=client();await action(old,'state');
    const expired=await reserve(old,{adults:1,children:0});
    await action(control,'expire');
    const fresh=client();await action(fresh,'state');
    const occupied=await reserve(fresh,{adults:1,children:0});
    ok(occupied.status===200 && (await add(old,expired)).status===409,'expired hold cannot steal newly allocated inventory');
    ok((await add(fresh,occupied)).json?.success===true,'new holder can add to cart');
    state=await action(fresh,'state');
    const before=state.locks.find(l=>l.lock_token===occupied.json.data.reservation_token).expires_at;
    const remove=await request(fresh,'/?rest_route=/wc/store/v1/cart/remove-item',{key:state.cart[0].key},{Nonce:state.nonce});
    ok(remove.status===200,'actual Store API removes booking item');
    state=await action(fresh,'state');
    const released=state.locks.find(l=>l.lock_token===occupied.json.data.reservation_token);
    ok(released.status==='released' && released.expires_at===before,'release does not extend ON UPDATE expiry');
    const reacquired=await reserve(old,{adults:1,children:0});
    ok(reacquired.status===200 && reacquired.json.data.reservation_id===expired.json.data.reservation_id,'expired pending request safely reacquires same row and token');
    await add(old,reacquired);state=await action(old,'state');
    const checkout=await request(old,'/?rest_route=/wc/store/v1/checkout',{
        billing_address:{first_name:'Synthetic',last_name:'Customer',email:'qa@example.invalid',phone:'+33123456789',country:'FR',address_1:'QA',city:'Paris',postcode:'75001',state:''},
        shipping_address:{first_name:'Synthetic',last_name:'Customer',country:'FR',address_1:'QA',city:'Paris',postcode:'75001',state:''},payment_method:'',payment_data:[]
    },{Nonce:state.nonce});
    ok(checkout.status>=400 && checkout.status<500,'paid Store API checkout is blocked with gateways disabled');
    console.log('INTEGRATION_ASSERTIONS='+checks+' PASS');
    await action(control,'reset');
})().catch(e=>{console.error(e);process.exitCode=1;});
