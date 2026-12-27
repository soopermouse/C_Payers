'use strict';
(() => {
 const by=id=>document.getElementById(id);
 const node=(tag,text,klass)=>{const e=document.createElement(tag);if(text!==undefined)e.textContent=String(text);if(klass)e.className=klass;return e;};
 const root='/api/v1/c-payers';
 let token='',generation=0,requestSerial=0,accounts={},mode='',view='',offset=0,rows=[],selected=null,retry=null,busy=false;
 const views={payer:['claims','coverage','plans','agreements','remittances','report','reconciliation-report','funding','funding-pending','audit'],provider:['provider','provider-agreements'],patient:['patient','directory']};
 const title={'reconciliation-report':'Settlement report',agreements:'Provider agreements','provider-agreements':'Payer agreements','funding-pending':'Funding requests',claims:'Claims queue',coverage:'Coverage review',plans:'Benefit plans',remittances:'External remittances',report:'Reimbursement report',funding:'Government record funding',audit:'Audit trail',provider:'Provider claim responses',patient:'My coverage and allocations',directory:'Coverage directory'};
 const copy={'reconciliation-report':'Core receipts posted during the month and independently reviewed external settlement dates, reported separately by currency.',agreements:'Propose explicit provider agreements using the existing Core contract ledger.','provider-agreements':'Accept authorized payer agreements using the existing Core contract ledger.','funding-pending':'Review existing government record-funding requests against current programme terms.',claims:'Review exported Core claims and their assigned payer shares. Coverage matches are evidence, not automatic approvals.',coverage:'Review patient-requested coverage against verified programme or policy evidence. Patient identifiers are not displayed.',plans:'Define reviewed service-specific coverage with a currency, cap, validity window and external terms reference.',remittances:'Record settlement evidence and require a second authorized person before the original claims ledger is updated.',report:'Claims created in the selected month; balances are current to date. Currencies remain separate.',funding:'Existing CacheMed record-funding programme and platform invoices. This is not a healthcare benefit decision.',audit:'Recorded workspace activity and review evidence.',provider:'Respond to payer questions or declined determinations using an opaque evidence reference. Do not enter medical records.',patient:'Your coverage requests, billing allocations and recorded settlement. CacheMed patient accounts are free.',directory:'Choose a verified payer plan after reviewing its external terms.'};
 const columns={'reconciliation-report':['currency','receipt_count','ledger_posted_minor','reviewed_count','externally_settled_minor'],agreements:['id','provider_organization_id','country_code','contract_reference','status'],'provider-agreements':['id','payer_organization_id','country_code','contract_reference','status'],'funding-pending':['id','requested_at','terms_version','status'],claims:['claim_id','service_code','provider_organization_id','currency','amount_cents','paid_cents','decision','ledger_status'],coverage:['id','member_ref','service_code','currency','max_minor','start_date','end_date','status'],plans:['id','service_code','currency','max_minor','start_date','end_date','status'],remittances:['id','external_ref','currency','amount_minor','settled_on','review_status','core_receipt_id'],report:['currency','shares','allocated_minor','received_to_date_minor','outstanding_to_date_minor','approved','declined','awaiting_review'],funding:['month','enrolled_records','pending_requests','platform_invoices'],audit:['occurred_at','action','metadata'],provider:['share_id','service_code','currency','amount_cents','paid_cents','decision','reason','response_received'],directory:['name','country_code','service_code','currency','max_minor','start_date','end_date','terms_ref'],patient:['type','name','service_code','payer_type','currency','max_minor','amount_cents','paid_cents','status','ledger_status','decision']};
 const label=k=>({amount_cents:'Allocated',paid_cents:'Recorded',max_minor:'Coverage limit',amount_minor:'Amount',total_cents:'Total claim',allocated_minor:'Allocated',received_to_date_minor:'Recorded to date',outstanding_to_date_minor:'Outstanding to date',ledger_posted_minor:'Ledger posted',externally_settled_minor:'External settlement',id:'Reference',claim_id:'Claim reference',share_id:'Share reference',decision_id:'Decision reference',external_ref:'External receipt reference',organization_id:'Payer reference',provider_organization_id:'Provider reference',review_status:'Review state',ledger_status:'Ledger state',terms_ref:'Terms reference',authority_ref:'Authority evidence',evidence_ref:'Evidence reference'}[k]||k.replaceAll('_',' '));
 const disp=v=>v===null||v===undefined?'—':typeof v==='object'?JSON.stringify(v):String(v);
 const financial=new Set(['amount_cents','paid_cents','max_minor','amount_minor','total_cents','allocated_minor','received_to_date_minor','outstanding_to_date_minor','ledger_posted_minor','externally_settled_minor']);
 const displayValue=(k,v,currency)=>{if(!financial.has(k)||v===null||v===undefined||!currency||!/^\d+$/.test(String(v)))return disp(v);const digits=String(v).padStart(3,'0');return currency+' '+digits.slice(0,-2).replace(/^0+(?=\d)/,'')+'.'+digits.slice(-2);};
 const minor=v=>{if(!/^\d{1,8}(?:\.\d{1,2})?$/.test(v))throw new Error('Enter a positive amount with up to two decimal places.');const [whole,fraction='']=v.split('.');const value=BigInt(whole)*100n+BigInt(fraction.padEnd(2,'0'));if(value<1n||value>1000000000n)throw new Error('Amount outside allowed range.');return Number(value);};
 const show=(message,error=false)=>{by('status').textContent=message;by('status').className=error?'error':'';};
 const select=(el,options)=>{el.replaceChildren();for(const [v,t] of options){const o=node('option',t);o.value=v;el.append(o);}};
 const role=()=>accounts.payers?.find(x=>x.id===by('account').value)?.role;
 const admin=()=>['owner','administrator'].includes(role());
 const finance=()=>admin()||role()==='billing';
 const account=()=>by('account').value;
 const idPath=v=>encodeURIComponent(v);
 async function api(path,method='GET',body=null,key=null,auth=true){
  const h={'Accept':'application/json'};if(auth)h.Authorization='Bearer '+token;if(body!==null)h['Content-Type']='application/json';if(key)h['Idempotency-Key']=key;
  const r=await fetch(path,{method,headers:h,body:body===null?undefined:JSON.stringify(body),credentials:'omit',cache:'no-store',redirect:'error'});
  let v;try{v=await r.json();}catch{throw new Error('Service unavailable');}
  if(!r.ok){const e=new Error(v.error||'Request rejected');e.status=r.status;throw e;}return v;
 }
 function reset(){generation++;requestSerial++;token='';accounts={};retry=null;busy=false;rows=[];selected=null;mode='';view='';by('password').value='';by('email').value='';by('account').replaceChildren();by('mode').replaceChildren();by('table').replaceChildren();by('metrics').replaceChildren();by('create').replaceChildren();by('detail').replaceChildren();by('tabs').replaceChildren();by('workspace').hidden=true;by('login').hidden=false;by('logout').hidden=true;}
 by('logout').addEventListener('click',()=>{reset();show('Signed out.');});
 window.addEventListener('pagehide',reset);
 by('login-form').addEventListener('submit',async e=>{
  e.preventDefault();const g=++generation;show('Signing in…');const btn=e.target.querySelector('button');btn.disabled=true;
  const credentials={email:by('email').value,password:by('password').value};by('password').value='';
  try{const r=await api('/api/v1/auth/login','POST',credentials,null,false);if(g!==generation)return;if(typeof r.token!=='string')throw new Error('Authentication response missing token');token=r.token;accounts=await api(root+'/organizations');if(g!==generation)return;
   const opts=[];if(accounts.payers.length)opts.push(['payer','Payer operations']);if(accounts.providers.length)opts.push(['provider','Provider finance']);if(accounts.patients.length)opts.push(['patient','Patient account']);if(!opts.length)throw new Error('No authorized C Payers account');
   select(by('mode'),opts);by('login').hidden=true;by('workspace').hidden=false;by('logout').hidden=false;setMode();show('');
  }catch(err){if(g===generation){reset();show(err.message,true);}}finally{btn.disabled=false;credentials.password='';}
 });
 function setMode(){mode=by('mode').value;const key=({payer:'payers',provider:'providers',patient:'patients'})[mode];select(by('account'),accounts[key].map(x=>[x.id,x.name||('Patient '+x.id.slice(0,8))]));setAccount();}
 function setAccount(){view=views[mode][0];offset=0;retry=null;load();}
 by('mode').addEventListener('change',setMode);by('account').addEventListener('change',setAccount);
 by('refresh').addEventListener('click',load);by('month').addEventListener('change',()=>{offset=0;load();});
 by('previous').addEventListener('click',()=>{offset=Math.max(0,offset-100);load();});by('next').addEventListener('click',()=>{offset+=100;load();});
 by('month').value=new Date().toISOString().slice(0,7);
 function edit(titleText,action,org,fields,parent,initial={}){
  const form=node('form');form.append(node('h4',titleText));const values={};
  for(const f of fields){
   const l=node('label',f.label||label(f.name));let input;
   if(f.choices){input=node('select');select(input,f.choices.map(x=>Array.isArray(x)?x:[x,x.replaceAll('_',' ')]));}
   else{input=node('input');input.type=f.type==='money'?'text':f.type||'text';if(f.type==='money'){input.inputMode='decimal';input.placeholder='70.00';input.maxLength=12;}if(input.type==='number'){input.min='1';input.max='1000000000';input.step='1';}if(f.type==='date')input.max=f.max||'2099-12-31';if(!f.type||f.type==='text')input.maxLength=120;}
   input.required=!f.optional;if(f.initial!==undefined)input.value=f.initial;l.append(input);form.append(l);values[f.name]=input;
  }
  const confirm=node('label',undefined,'check'),c=node('input');c.type='checkbox';c.required=true;confirm.append(c,node('span','I confirm this action and the referenced evidence.'));form.append(confirm);
  const submit=node('button','Confirm '+titleText.toLowerCase());submit.type='submit';form.append(submit);
  form.addEventListener('submit',async e=>{
   e.preventDefault();if(busy||!c.checked)return;const body={...initial,confirm:true};
   try{for(const f of fields){const v=values[f.name].value;body[f.name]=f.type==='money'?minor(v):f.type==='number'?Number(v):f.nullable&&v===''?null:v;}}catch(err){show(err.message,true);return;}
   const fingerprint=JSON.stringify([org,action,body]);
   if(!retry||retry.fingerprint!==fingerprint)retry={fingerprint,key:crypto.randomUUID()};
   const pending=retry, g=generation, currentMode=mode, currentAccount=account();busy=true;submit.disabled=true;
   try{const r=await api(root+'/'+idPath(org)+'/operations/'+idPath(action),'POST',body,pending.key);if(g!==generation)return;retry=null;show((r.replayed?'Previously recorded: ':'Recorded: ')+r.status);if(mode===currentMode&&account()===currentAccount)await load();}
   catch(err){if(g===generation){if(err.status===401){reset();show('Session expired. Sign in again.',true);}else show(err.message+' · Retry the same action to reuse its request key.',true);}}
   finally{if(g===generation){busy=false;submit.disabled=false;}}
  });parent.append(form);return form;
 }
 const ref=name=>({name,label:label(name)+' (opaque identifier)'});
 function createPanel(){const p=by('create');p.replaceChildren();p.hidden=!(mode==='payer'&&['plans','agreements'].includes(view)&&admin());if(p.hidden)return;if(view==='agreements'){p.append(node('h3','Propose provider agreement'));edit('Propose agreement','agreement.propose',account(),[{name:'provider_id'},ref('contract_ref')],p);return;}p.append(node('h3','Create draft benefit plan'));
  edit('Draft plan','plan.create',account(),[{name:'service_code'},{name:'currency',choices:['EUR','RON','PLN','CZK','HUF','DKK','SEK','BGN']},{name:'max_minor',type:'money',label:'Coverage limit (selected currency)'},{name:'start_date',type:'date'},{name:'end_date',type:'date'},ref('terms_ref'),ref('authority_ref')],p);
 }
 function detail(row){selected=row;const p=by('detail');p.replaceChildren();p.append(node('h3','Review desk'));
  if(!row){p.append(node('p','Select a row to inspect its evidence and available actions.','muted'));return;}
  const dl=node('dl');for(const [k,v] of Object.entries(row)){dl.append(node('dt',label(k)),node('dd',displayValue(k,v,row.currency)));}p.append(dl);
  if(mode==='payer'&&finance()){
   const org=account();
   if(view==='plans'&&admin()&&row.status==='draft')edit('Activate plan','plan.activate',org,[],p,{plan_id:row.id});
   if(view==='plans'&&admin()&&['draft','active'].includes(row.status))edit('Suspend plan','plan.suspend',org,[ref('evidence_ref')],p,{plan_id:row.id});
   if(view==='funding-pending'&&admin()&&row.status==='pending')edit('Review funding request','funding.review',org,[{name:'decision',choices:['approve','reject']},ref('evidence_ref')],p,{funding_id:row.id});
   if(view==='coverage'&&row.status==='requested')edit('Review coverage','coverage.review',org,[{name:'decision',choices:[['active','Authorize recorded coverage'],['declined','Decline']]},ref('evidence_ref')],p,{coverage_id:row.id});
   if(view==='coverage'&&admin()&&row.status==='active')edit('Suspend coverage','coverage.suspend',org,[ref('evidence_ref')],p,{coverage_id:row.id});
   if(view==='claims'&&['exported','partially_reconciled'].includes(row.ledger_status)&&Number(row.paid_cents)<Number(row.amount_cents)){
    if(['unreviewed','reopened','needs_information'].includes(row.decision)){
     const button=node('button','Check matching coverage','secondary');button.type='button';p.append(button);
     button.addEventListener('click',async()=>{button.disabled=true;const g=generation;try{
      const data=await api(root+'/'+idPath(org)+'/claims/'+idPath(row.share_id)+'/eligibility');
      if(g!==generation||selected!==row)return;
      if(data.items.length)edit('Approve allocated share','claim.decide',org,[{name:'coverage_id',choices:data.items.map(x=>[x.coverage_id,x.coverage_id+' · cap '+displayValue('max_minor',x.max_minor,row.currency)])},ref('evidence_ref')],p,{share_id:row.share_id,decision:'approved',reason:'coverage_verified'});
      else p.append(node('p','No currently matching recorded coverage.','muted'));
     }catch(err){if(g===generation&&selected===row)show(err.message,true);}finally{if(g===generation&&selected===row)button.disabled=false;}});
     if(Number(row.paid_cents)===0){
      edit('Request information','claim.decide',org,[{name:'reason',choices:['coverage_evidence_required','provider_evidence_required','allocation_query']},ref('evidence_ref')],p,{share_id:row.share_id,decision:'needs_information',coverage_id:null});
      edit('Decline share','claim.decide',org,[{name:'reason',choices:['not_covered','contract_mismatch','evidence_not_accepted','other_reviewed']},ref('evidence_ref')],p,{share_id:row.share_id,decision:'declined',coverage_id:null});
     }
    }
    if(['approved','declined','needs_information'].includes(row.decision)&&Number(row.paid_cents)===0)edit('Reopen review','claim.reopen',org,[ref('evidence_ref')],p,{share_id:row.share_id});
    if(row.decision==='approved')edit('Propose remittance','remittance.propose',org,[{name:'amount_minor',type:'money',label:'External payment in '+row.currency},ref('external_ref'),ref('evidence_ref'),{name:'settled_on',type:'date',max:new Date().toISOString().slice(0,10)}],p,{share_id:row.share_id,currency:row.currency});
   }
   if(view==='remittances'&&admin()&&row.review_status==='pending_review')edit('Review remittance','remittance.review',org,[{name:'decision',choices:['accepted','declined']},ref('evidence_ref')],p,{remittance_id:row.id});
  }
  if(mode==='provider'&&view==='provider-agreements'&&row.status==='proposed')edit('Accept provider agreement','agreement.accept',row.payer_organization_id,[],p,{provider_id:account(),agreement_id:row.id});
  if(mode==='provider'&&view==='provider'&&['needs_information','declined'].includes(row.decision)&&![true,'t','true',1,'1'].includes(row.response_received))edit('Submit evidence reference','claim.respond',row.payer_organization_id,[ref('evidence_ref')],p,{provider_id:account(),share_id:row.share_id,decision_id:row.decision_id});
  if(mode==='patient'&&view==='directory')edit('Request coverage','coverage.request',row.organization_id,[{name:'member_ref',label:'Payer-issued individual member reference (not national ID)'}],p,{patient_id:account(),plan_id:row.id,terms_ref:row.terms_ref});
  if(mode==='patient'&&view==='patient'&&row.type==='Coverage'&&['requested','active','suspended'].includes(row.status))edit('Withdraw coverage','coverage.withdraw',row.organization_id,[],p,{patient_id:account(),coverage_id:row.id});
 }
 function render(){const t=by('table');t.replaceChildren();detail(null);createPanel();const metrics=by('metrics');metrics.replaceChildren();metrics.hidden=!['report','funding'].includes(view)||!rows.length;
  if(!metrics.hidden)for(const r of rows){const values=view==='report'?[['Allocated '+r.currency,r.allocated_minor],['Recorded '+r.currency,r.received_to_date_minor],['Outstanding '+r.currency,r.outstanding_to_date_minor]]:[['Enrolled records',r.enrolled_records],['Pending requests (up to 100)',r.pending_requests]];for(const [k,v] of values){const el=node('div',undefined,'metric');el.append(node('strong',view==='report'?displayValue('allocated_minor',v,r.currency):disp(v)),node('small',k));metrics.append(el);}}
  if(!rows.length){t.append(node('p','No records in this view.','empty'));return;}
  const table=node('table'),head=node('thead'),header=node('tr'),cols=columns[view];for(const k of cols)header.append(node('th',label(k)));header.append(node('th','Review'));head.append(header);table.append(head);
  const body=node('tbody');for(const row of rows){const tr=node('tr');for(const k of cols){const td=node('td');td.textContent=displayValue(k,row[k],row.currency);if(['status','decision','ledger_status','review_status'].includes(k)&&row[k])td.className='state';tr.append(td);}
   const td=node('td'),b=node('button','Open','secondary');b.type='button';b.addEventListener('click',()=>{for(const r of body.children)r.className='';tr.className='selected';detail(row);});td.append(b);tr.append(td);body.append(tr);}table.append(body);t.append(table);
 }
 async function load(){if(!token||!account())return;const g=generation,n=++requestSerial;rows=[];selected=null;by('table').replaceChildren(node('p','Loading…','muted'));detail(null);by('create').hidden=true;by('workspace-title').textContent=mode==='payer'?'Payer operations':mode==='provider'?'Provider reimbursement':'Patient coverage';
  by('tabs').replaceChildren();for(const v of views[mode]){if(['funding','funding-pending'].includes(v)&&accounts.payers.find(x=>x.id===account())?.type!=='government')continue;const b=node('button',title[v],v===view?'active':'');b.type='button';b.addEventListener('click',()=>{view=v;offset=0;load();});by('tabs').append(b);}
  by('view-title').textContent=title[view];by('description').textContent=copy[view];by('month-label').hidden=!['report','reconciliation-report','funding'].includes(view);by('export').hidden=!['report','reconciliation-report','funding'].includes(view);by('metrics').hidden=true;by('next').disabled=true;by('previous').disabled=offset===0;by('page-label').textContent='Page '+(Math.floor(offset/100)+1);
  const query='?offset='+offset+'&month='+encodeURIComponent(by('month').value);
  let path=mode==='payer'?root+'/'+idPath(account())+'/views/'+view+query:mode==='provider'?root+'/providers/'+idPath(account())+(view==='provider-agreements'?'/agreements':'')+query:view==='directory'?root+'/directory'+query:root+'/patients/'+idPath(account())+query;
  try{const data=await api(path);if(g!==generation||n!==requestSerial)return;
   rows=mode==='patient'&&view==='patient'?[...data.coverage.map(x=>({...x,type:'Coverage'})),...data.claims.map(x=>({...x,type:'Allocation'}))]:data.items;
   render();by('next').disabled=rows.length<100||['report','reconciliation-report','funding'].includes(view);
  }catch(err){if(g!==generation||n!==requestSerial)return;if(err.status===401){reset();show('Session expired. Sign in again.',true);return;}by('table').replaceChildren(node('p',err.message,'empty'));show(err.message,true);}
 }
 by('export').addEventListener('click',()=>{if(!['report','reconciliation-report','funding'].includes(view)||!rows.length)return;const data={schema:'cachemed.c-payers-report.v1',view,month:by('month').value,items:rows};const url=URL.createObjectURL(new Blob([JSON.stringify(data,null,2)],{type:'application/json'})),a=node('a');a.href=url;a.download='c-payers-'+view+'-'+by('month').value+'.json';a.click();URL.revokeObjectURL(url);});
})();
