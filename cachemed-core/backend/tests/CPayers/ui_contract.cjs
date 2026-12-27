'use strict';
const fs=require('node:fs'),path=require('node:path'),vm=require('node:vm'),assert=require('node:assert/strict');
const root=path.resolve(__dirname,'../..');
const source=fs.readFileSync(path.join(root,'public/c-payers-assets/workspace.js'),'utf8'),html=fs.readFileSync(path.join(root,'dashboard/c-payers.html'),'utf8');
const ids=new Map(),calls=[];let handlers={},n=0,attempt=0;
class Elem{
 constructor(tag){this.tagName=tag;this.children=[];this.value='';this.hidden=false;this.checked=false;this.disabled=false;this.textContent='';this.handlers={};this.className='';}
 append(...a){this.children.push(...a);if(this.tagName==='select'&&(!this.value||!this.children.some(x=>x.value===this.value)))this.value=this.children[0]?.value||'';}
 replaceChildren(...a){this.children=[];if(this.tagName==='select')this.value='';this.append(...a);}
 addEventListener(name,fn){this.handlers[name]=fn;}
 querySelector(tag){return descendants(this).find(x=>x.tagName===tag);}
 click(){return this.handlers.click?.({target:this,preventDefault(){}});}
}
function descendants(e){return e.children.flatMap(x=>[x,...descendants(x)]);}
const doc={getElementById:id=>{if(!ids.has(id))ids.set(id,new Elem(['mode','account'].includes(id)?'select':'div'));return ids.get(id)},createElement:t=>new Elem(t)};
const organization='payer-org',provider='provider-org',patient='patient-id';
const claim={claim_id:'claim-id',share_id:'share-id',provider_organization_id:provider,service_code:'CONSULT',currency:'EUR',amount_cents:'7000',paid_cents:'0',decision:'unreviewed',ledger_status:'exported'};
const ctx=vm.createContext({document:doc,window:{addEventListener:(event,fn)=>handlers[event]=fn},console,Date,JSON,Error,URL,Blob,crypto:require('node:crypto').webcrypto,fetch:async(url,opt)=>{
 calls.push({url,opt});
 if(url.endsWith('/auth/login'))return {status:200,ok:true,json:async()=>({token:'synthetic-token'})};
 if(url.endsWith('/organizations'))return {status:200,ok:true,json:async()=>({payers:[{id:organization,name:'Payer <img>',type:'government',role:'owner'}],providers:[{id:provider,name:'Provider'}],patients:[{id:patient}]})};
 if(url.includes('/views/claims'))return {status:200,ok:true,json:async()=>({items:[claim]})};
 if(url.includes('/eligibility'))return {status:200,ok:true,json:async()=>({items:[{coverage_id:'coverage-id',max_minor:7000}]})};
 if(url.includes('/operations/claim.decide')){attempt++;if(attempt===1)throw Error('lost response');return {status:200,ok:true,json:async()=>({id:'decision-id',status:'approved',replayed:true})};}
 if(url.includes('/patients/'))return {status:200,ok:true,json:async()=>({coverage:[{id:'cov',organization_id:organization,name:'Payer',status:'active'}],claims:[{claim_id:'claim-id',payer_type:'patient',amount_cents:'1000'}]})};
 if(url.includes('/providers/'))return {status:200,ok:true,json:async()=>({items:[{...claim,payer_organization_id:organization,decision:'needs_information',decision_id:'query-id',response_received:false}]})};
 if(url.includes('/directory'))return {status:200,ok:true,json:async()=>({items:[{id:'plan-id',organization_id:organization,name:'Payer',terms_ref:'TERM-REF-01'}]})};
 return {status:200,ok:true,json:async()=>({items:[]})};
}});
function check(v,label){assert.ok(v,label);n++;console.log('PASS '+label);}
const get=id=>doc.getElementById(id);
const descendantsBy=(id,pred)=>descendants(get(id)).filter(pred);
const tick=()=>new Promise(resolve=>setImmediate(resolve));
const button=(id,label)=>descendantsBy(id,e=>e.tagName==='button'&&e.textContent===label)[0];
(async()=>{
 get('login-form').append(new Elem('button'));
 vm.runInContext(source,ctx);
 check(typeof get('login-form').handlers.submit==='function','actual workspace script registers sign-in');
 get('email').value='synthetic@example.invalid';get('password').value='synthetic-secret';
 await get('login-form').handlers.submit({target:get('login-form'),preventDefault(){}});await tick();
 check(get('password').value===''&&get('login').hidden&&!get('workspace').hidden,'sign-in clears password and opens workspace');
 check(get('account').value===organization,'authorized organization selected');
 check(button('tabs','Government record funding')&&button('tabs','Funding requests'),'government funding views available');
 check(button('table','Open'),'claim queue renders');
 button('table','Open').click();
 check(button('detail','Check matching coverage'),'eligibility control available');
 await button('detail','Check matching coverage').click();await tick();
 const form=descendantsBy('detail',e=>e.tagName==='form').find(x=>descendants(x).some(b=>b.textContent==='Confirm approve allocated share'));
 check(!!form,'matching coverage creates approval form');
 const input=descendants(form).find(x=>x.tagName==='input'&&x.type==='text');input.value='SYNTH-EVIDENCE';
 const c=descendants(form).find(x=>x.tagName==='input'&&x.type==='checkbox');c.checked=true;
 await form.handlers.submit({preventDefault(){}});check(get('status').textContent.includes('lost response'),'uncertain write retained');
 await form.handlers.submit({preventDefault(){}});await tick();
 const posts=calls.filter(x=>x.url.includes('/operations/claim.decide'));
 check(posts.length===2&&posts[0].opt.body===posts[1].opt.body&&posts[0].opt.headers['Idempotency-Key']===posts[1].opt.headers['Idempotency-Key'],'exact retry preserves body and idempotency key');
 check(JSON.parse(posts[0].opt.body).coverage_id==='coverage-id'&&JSON.parse(posts[0].opt.body).confirm===true,'approval posts exact selected coverage and confirmation');
 check(calls.every(x=>x.opt.redirect==='error'&&x.opt.credentials==='omit'&&x.opt.cache==='no-store'),'no redirects cookies or browser caching');
 get('mode').value='provider';get('mode').handlers.change();await tick();
 button('table','Open').click();
 check(button('detail','Confirm submit evidence reference'),'provider evidence response action rendered');
 get('mode').value='patient';get('mode').handlers.change();await tick();
 check(button('tabs','Coverage directory'),'patient directory available');
 button('tabs','Coverage directory').click();await tick();
 button('table','Open').click();
 check(button('detail','Confirm request coverage'),'patient coverage request action rendered');
 check(!source.includes('innerHTML')&&!source.includes('localStorage')&&!source.includes('sessionStorage'),'no DOM HTML injection or persistent tokens');
 get('logout').click();
 check(get('workspace').hidden&&!get('login').hidden&&get('table').children.length===0,'sign out clears views');
 check(typeof handlers.pagehide==='function','pagehide clears session');
 for(const id of ['login','login-form','workspace','mode','account','tabs','view-title','table','detail','month','export','logout','status','previous','next','metrics'])check(html.includes('id="'+id+'"'),'DOM hook '+id);
 console.log(n+' C Payers UI checks passed (mock DOM/network, not physical browser).');
})().catch(e=>{console.error(e);process.exitCode=1;});
