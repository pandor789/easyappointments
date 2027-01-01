// OWAVI V4, adapted from the supplied V3. Production has no synthetic slot generator.
(() => {
'use strict';
const $=id=>document.getElementById(id);
const all=s=>[...document.querySelectorAll(s)];
const cap=s=>s[0].toLocaleUpperCase('fr-FR')+s.slice(1);
const DAY=86400000;
let duration=0;
const zones=$('zones'),clock=Date.now();
const format=(ms,opts,zone=zones.value)=>new Intl.DateTimeFormat('fr-FR',{...opts,timeZone:zone}).format(ms);
const key=(ms,zone=zones.value)=>new Intl.DateTimeFormat('sv-SE',{timeZone:zone,year:'numeric',month:'2-digit',day:'2-digit'}).format(ms);
const time=ms=>format(ms,{hour:'2-digit',minute:'2-digit'});
const interval=ms=>time(ms)+' – '+time(ms+duration)+(key(ms)!==key(ms+duration)?' (+1 j)':'');
const dateText=(ms,year=false)=>cap(format(ms,{weekday:'long',day:'numeric',month:'long',...(year?{year:'numeric'}:{})})).replace(/\b1 (?=[a-zà-ÿ])/i,'1er ');
const monthTitle=ym=>cap(format(Date.parse(ym+'-01T12:00Z'),{year:'numeric',month:'long'},'UTC'));
const checkIcon='<svg class="icon check" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m5 12 4.5 4.5L19 7"/></svg>';
const number=ms=>parseInt(key(ms).slice(-2),10);
const zoneOffset=(ms,zone)=>{
 const parts=new Intl.DateTimeFormat('en-GB',{timeZone:zone,hourCycle:'h23',hour:'2-digit',minute:'2-digit'}).formatToParts(ms);
 const get=type=>Number(parts.find(x=>x.type===type).value);
 return Date.parse(key(ms,zone)+'T00:00Z')+(get('hour')*60+get('minute'))*60000-Math.floor(ms/60000)*60000;
};
function zoneText(at){
 const label=zones.selectedOptions[0].textContent;
 if(zones.value==='UTC')return label;
 const delta=zoneOffset(at,zones.value)/60000;
 const h=Math.floor(Math.abs(delta)/60);
 const m=String(Math.abs(delta)%60).padStart(2,'0');
 return label+' (UTC'+(delta<0?'−':'+')+h+':'+m+')';
}
function sync(){
 const at=selected??first[0]??clock;
 $('cityName').textContent=zoneText(at);
 $('zones').title='Fuseau horaire · '+zoneText(at);
 $('go').disabled=selected===null;
 $('chosenInfo').textContent=selected?dateText(selected,true)+' · '+interval(selected):'';
 $('chosenInfo').hidden=!selected;
 $('recap').hidden=!selected;
 if(selected)$('recap').querySelector('span').textContent=format(selected,{day:'numeric',month:'long'})+' · '+time(selected);
}
function option(ms,compact){
 const label=document.createElement('label');
 label.className=compact?'slot':'hour';
 const radio=document.createElement('input');
 radio.type='radio';radio.name=compact?'choice':'hour';radio.value=String(ms);radio.checked=ms===selected;
 radio.setAttribute('aria-label',dateText(ms,true)+', de '+time(ms)+' à '+time(ms+duration));
 radio.addEventListener('change',()=>{
   selected=ms;
   if(!compact) dayInView=key(ms);
   sync();
 });
 const month=format(ms,{month:'short'}).replace('.','');
 const weekday=cap(format(ms,{weekday:'long'}));
 const dayShort=cap(format(ms,{weekday:'short'}))+' '+number(ms);
 label.innerHTML=compact?
   '<span class="mini" aria-hidden="true"><b>'+number(ms)+'</b><small>'+month+'</small></span><span class="weekday">'+weekday+'</span><span class="hourslot">'+interval(ms)+'</span><span class="mark">'+checkIcon+'</span>':
   '<span class="shortDate">'+dayShort+'</span><span class="timeOnly">'+time(ms)+'</span><span class="tick">'+checkIcon+'</span>';
 label.prepend(radio);
 return label;
}
const cfg = $('portal-data') ? JSON.parse($('portal-data').textContent) : window.owaviPreview;
let step=0, selected=null, first=[], dayInView='', month='', min='', max='', revision=0, busy=false;
let entries=new Map(), byDate=new Map(), service;
const params=new URLSearchParams(location.search);
if(cfg.manage){
 params.set('service',cfg.manage.service);
 params.set('provider',cfg.manage.provider);
 $('cancel-open').onclick=()=>$('cancel-dialog').showModal();
 $('cancel-back').onclick=()=>$('cancel-dialog').close();
 $('cancel-dialog').querySelector('form').onsubmit=()=>{$('cancel-dialog').querySelector('[type=submit]').disabled=true;};
}
const list=(select,rows)=>select.replaceChildren(...rows.map(([id,text])=>new Option(text,id)));
const serviceSelect=$('service'), providerSelect=$('provider');
const providers=cfg.providers.filter(p=>p.services?.length);
const services=cfg.services.filter(s=>providers.some(p=>p.services.map(Number).includes(Number(s.id))));
const providerName=p=>[p?.first_name,p?.last_name].filter(Boolean).join(' ');
const offsetMonth=(ym,n)=>{
 const [year,m]=ym.split('-').map(Number);
 return new Date(Date.UTC(year,m-1+n,1)).toISOString().slice(0,7);
};
function notice(text='',retry=false){
 $('status').textContent=text;
 $('status').hidden=!text;
 $('retry').hidden=!retry;
}
function focusTitle(el){
 el.focus({preventScroll:true});
 if(el.getBoundingClientRect().top<8||el.getBoundingClientRect().top>innerHeight*.52)el.scrollIntoView({block:'start'});
}
function show(n){
 step=n;
 ['schedule','contact','confirm'].forEach((id,i)=>{$(id).hidden=i!==n;});
 all('.steps li').forEach((item,i)=>{
  if(i===n)item.setAttribute('aria-current','step');else item.removeAttribute('aria-current');
  item.classList.toggle('done',i<n);
  item.querySelector('.num').innerHTML=i<n?checkIcon:String(i+1);
 });
 $('bookingError').hidden=true;
 sync();focusTitle($(['slotTitle','detailsTitle','checkTitle'][n]));
}
function updateFormat(){
 const video=cfg.jitsi || service.meeting_mode==='video' ||
  (service.meeting_mode==='choice'&&document.querySelector('[name=meeting]:checked').value==='video');
 $('format').textContent=video?'Visioconférence':'En Présentiel';
 const icon=document.querySelector('.facts .video');
 if(!video) icon.innerHTML='<path d="M20 10c0 6-8 12-8 12S4 16 4 10a8 8 0 1 1 16 0"/><circle cx="12" cy="10" r="2.6"/>';
 else icon.innerHTML='<rect x="2" y="5" width="14" height="14" rx="3"/><path d="m16 10 6-4v12l-6-4z"/>';
 return video?'video':'onsite';
}
async function post(url,body){
 const res=await fetch(url,{method:'POST',headers:{'X-Requested-With':'XMLHttpRequest'},body:new URLSearchParams({...body,csrf_token:cfg.csrf}),
  cache:'no-store',credentials:'same-origin',redirect:'error'});
 if(!res.ok)throw Error('http');
 return res.json();
}
function load(ym,quick){
 const args={service:serviceSelect.value,provider:providerSelect.value,zone:zones.value,month:ym,quick:quick?'1':'0'};
 if(cfg.manage)args.appointment_hash=cfg.manage.hash;
 return cfg.preview ? cfg.load(args) : post(cfg.slotsUrl,args);
}
function pickDay(date){
 dayInView=date;
 if(selected&&key(selected)!==date)selected=null;
 for(const b of $('days').querySelectorAll('button:enabled'))b.setAttribute('aria-pressed',String(b.dataset.date===date));
 const times=byDate.get(date)||[];
 $('chosenDay').textContent=times.length?cap(format(times[0],{weekday:'short',day:'numeric',month:'short'})):'Aucun horaire';
 $('times').replaceChildren(...times.map(ms=>option(ms,false)));
 $('times').scrollTop=0;
 const row=$('times').querySelector('input:checked')?.parentElement;
 if(row)$('times').scrollTop=Math.max(0,row.offsetTop-20);
 sync();
}
function drawCalendar(){
 $('month').textContent=monthTitle(month);
 $('prev').disabled=month<=min;$('next').disabled=month>=max;
 const [yy,mm]=month.split('-').map(Number);
 const offset=(new Date(Date.UTC(yy,mm-1,1)).getUTCDay()+6)%7;
 const count=new Date(Date.UTC(yy,mm,0)).getUTCDate();
 const root=$('days');root.replaceChildren();
 for(let d=1;d<=count;d++){
   const date=month+'-'+String(d).padStart(2,'0');
   const hours=byDate.get(date);
   const b=document.createElement('button');b.type='button';b.className='day';
   b.textContent=d;b.disabled=!hours;b.dataset.date=date;
   if(d===1)b.style.gridColumnStart=String(offset+1);
   b.setAttribute('aria-label',d+' '+monthTitle(month)+(hours?', '+hours.length+' horaires':' · indisponible'));
   if(hours)b.onclick=()=>pickDay(date);
   root.append(b);
 }
 pickDay(selected?key(selected):(byDate.has(dayInView)?dayInView:byDate.keys().next().value));
}
async function readAvailability(full=false,ym='',keep=false){
 const serial=++revision;
 const desired=keep?selected:null;
 selected=null;first=[];entries.clear();byDate.clear();
 $('schedule').setAttribute('aria-busy','true');
 $('short').hidden=full;$('planner').hidden=!full;
 for(const id of ['three','days','times'])$(id).replaceChildren();
 $('go').disabled=$('prev').disabled=$('next').disabled=true;
 $('more').setAttribute('aria-expanded',String(full));
 $('slotTitle').textContent=full?'Toutes les disponibilités':'Nos prochaines disponibilités';
 $('instructions').textContent=full?'Choisissez un jour, puis un horaire.':'Choisissez le créneau qui vous convient.';
 $('more').disabled=true;
 $('chosenDay').textContent='Horaires de début';
 $('month').textContent=ym?monthTitle(ym):'';
 notice('Recherche des disponibilités…');sync();
 try{
  let nextMonth=ym;
  for(let n=0;n<4;n++){
    const data=await load(nextMonth,!full);
    if(serial!==revision)return;
    if(!Array.isArray(data.slots)||+data.duration!==+service.duration)throw Error('changed');
    month=data.month;min=data.min;max=data.max;
    for(const slot of data.slots){
      const ms=slot.stamp*1000;
      const date=key(ms);
      if(!byDate.has(date))byDate.set(date,[]);
      byDate.get(date).push(ms);
      entries.set(ms,slot);
    }
    if(full||byDate.size>=3||month>=max||entries.size>=3)break;
    nextMonth=offsetMonth(month,1);
  }
  if(serial!==revision)return;
  selected=entries.has(desired)?desired:null;
  if(!full && desired && selected===null){
   const check=await load(key(desired).slice(0,7),false);
   if(serial!==revision)return;
   const candidate=check.slots.find(slot=>slot.stamp*1000===desired);
   if(candidate){entries.set(desired,candidate);selected=desired;}
  }
  const empty=!entries.size;
  if(full)drawCalendar();
  else{
   first=[...byDate.values()].slice(0,3).map(a=>a[0]);
   for(const ms of entries.keys())if(first.length<3&&!first.includes(ms))first.push(ms);
   if(selected&&!first.includes(selected))first.splice(2,1,selected);
   first.sort((a,b)=>a-b);
   $('three').replaceChildren(...first.map(ms=>option(ms,true)));
   $('more').disabled=false;
  }
  if(desired&&!selected)notice('Ce créneau n’est plus disponible. Choisissez un autre horaire.');
  else notice(empty?(full?'Aucun créneau disponible ce mois-ci.':'Aucun créneau proche. Consultez les autres dates.'):'');
 }catch(e){
  if(serial===revision)notice('Impossible de vérifier les disponibilités. Réessayez dans quelques instants.',true);
 }finally{
  if(serial===revision){$('schedule').setAttribute('aria-busy','false');sync();}
 }
}
function selectService(initial=false){
 service=services.find(s=>String(s.id)===serviceSelect.value);
 duration=Number(service.duration)*60000;
 const choices=providers.filter(p=>p.services.map(Number).includes(Number(service.id)));
 const items=choices.map(p=>[p.id,providerName(p)]);
 if(cfg.any&&items.length>1)items.unshift([0,'Sans préférence']);
 list(providerSelect,items);
 if(initial&&items.some(([id])=>String(id)===params.get('provider')))providerSelect.value=params.get('provider');
 $('providerBox').hidden=items.length<2;
 $('serviceName').textContent=service.name;
 $('duration').textContent=service.duration+' minutes';
 $('formatBox').hidden=service.meeting_mode!=='choice';
 $('price').hidden=!(Number(service.price)>0);
 $('price').textContent=$('price').hidden?'':Number(service.price).toLocaleString('fr-FR')+' '+(service.currency||'');
 updateFormat();readAvailability();
}
function addFields(){
 const types={email:'email',phone_number:'tel'};
 const auto={first_name:'given-name',last_name:'family-name',email:'email',phone_number:'tel',address:'street-address',zip_code:'postal-code',city:'address-level2'};
 for(const [name,title,required] of cfg.fields){
  const label=document.createElement('label');
  label.textContent=title+' ';
  if(!required){const hint=document.createElement('small');hint.textContent='(facultatif)';label.append(hint);}
  const input=document.createElement('input');
  input.type=types[name]||'text';input.name=name;input.required=required;input.maxLength=({phone_number:60,zip_code:40,first_name:100})[name]||120;
  if(required&&input.type==='text')input.pattern='.*\\S.*';
  input.autocomplete=cfg.preview?'off':auto[name]||'off';
  if(cfg.preview)input.value=cfg.examples[name]||'';
  label.append(input);
  $('orgField').before(label);
 }
 if(!cfg.displayNotes&&!cfg.requireNotes)$('topicField').remove();
 else if(cfg.requireNotes){$('topicField').querySelector('small').remove();document.querySelector('[name=topic]').required=true;}
}
const collect=()=>Object.fromEntries([...new FormData($('details'))].map(([k,v])=>[k,String(v).trim()]));
function review(e){
 e.preventDefault();if(!selected)return;
 const info=collect(), slot=entries.get(selected);
 $('dateFinal').textContent=dateText(selected,true);
 $('hourFinal').textContent=interval(selected)+' · '+zoneText(selected);
 $('modalityFinal').textContent=$('format').textContent+' · '+$('duration').textContent;
 $('serviceFinal').textContent=[service.name,providerName(providers.find(p=>+p.id===+slot.provider)),$('price').textContent].filter(Boolean).join(' · ');
 $('locationFinal').textContent=updateFormat()==='onsite'?(service.location||''):'';
 $('who').textContent=[info.first_name,info.last_name].filter(Boolean).join(' ');
 $('mail').textContent=info.email||'';
 $('company').textContent=info.org;
 $('subject').textContent=info.topic||'';
 $('extra').textContent=cfg.fields.filter(([name])=>!['first_name','last_name','email'].includes(name)&&info[name])
   .map(([name,label])=>label+' · '+info[name]).join('\n');
 if($('altcha-widget')&&!$('altcha-widget').childElementCount)App.Utils.Altcha.initialize('altcha-widget');
 show(2);
}
function failure(message){
 $('bookingError').textContent=message;
 $('bookingError').hidden=false;
 $('bookingError').focus();
}
function refreshCaptcha(){
 if($('captcha')){$('captcha').value='';$('captcha-img').src=$('captcha-img').src.split('?')[0]+'?t='+Date.now();}
 if($('altcha-widget'))App.Utils.Altcha.reset('altcha-widget');
}
async function book(){
 if(!selected||busy||step!==2)return;
 if(cfg.preview){cfg.finish(dateText(selected,true),interval(selected)+' · '+zoneText(selected));return;}
 for(const field of all('#checks input[required]'))if(!field.reportValidity())return;
 if($('altcha-payload')&&!$('altcha-payload').value)return failure('Veuillez terminer la vérification.');
 busy=true;
 let leaving=false;
 const slot=entries.get(selected);
 const {org,topic,...customer}=collect();
 customer.timezone=zones.value;
 const values={
  'post_data[portal]':'owavi','post_data[stamp]':slot.stamp,'post_data[manage_mode]':'0',
  'post_data[meeting_format]':cfg.jitsi?'onsite':updateFormat(),
  captcha:$('captcha')?.value||'',altcha_payload:$('altcha-payload')?.value||'',
 };
 const appointment={id_users_provider:slot.provider,id_services:service.id,start_datetime:slot.start,
  end_datetime:slot.end,notes:topic||'',owavi_organisation:org};
 if(cfg.manage){
  values['post_data[manage_mode]']='1'; values['post_data[appointment_hash]']=cfg.manage.hash;
  appointment.id=cfg.manage.id;
 }
 for(const [type,obj] of Object.entries({appointment,customer}))
  for(const [k,v] of Object.entries(obj))values['post_data['+type+']['+k+']']=v;
 for(const c of all('#checks input[type=checkbox]'))values['post_data['+c.name+']']=c.checked?'1':'0';
 $('bookingError').hidden=true;
 for(const button of all('#confirm button'))button.disabled=true;
 $('book').setAttribute('aria-busy','true');
 try{
  const result=await post(cfg.registerUrl,values);
  if(result.captcha_verification===false||result.altcha_verification===false){
   refreshCaptcha();failure('Le code de vérification est incorrect ou expiré.');return;
  }
  if(!result.appointment_hash)throw Error('response');
  const success=cfg.confirmationUrl.replace(/\/$/,'')+'/'+encodeURIComponent(result.appointment_hash);
  leaving=true;window.location.replace(success+'?zone='+encodeURIComponent(zones.value));
 }catch(e){
  leaving=false;refreshCaptcha();
  failure('Réservation non confirmée. Vérifiez vos messages et les disponibilités avant de recommencer.');
 }finally{
  if(!leaving){
   busy=false;
   for(const button of all('#confirm button'))button.disabled=false;
   $('book').removeAttribute('aria-busy');
  }
 }
}
if(!services.length){notice('Aucune prestation disponible actuellement.');$('more').hidden=true;return;}
const known=new Set(all('#zones option').map(opt=>opt.value));
for(const zone of cfg.zones){
 if(known.has(zone))continue;
 try{new Intl.DateTimeFormat('fr',{timeZone:zone});zones.add(new Option(zone.replaceAll('_',' '),zone));known.add(zone);}catch{}
}
const visitor=Intl.DateTimeFormat().resolvedOptions().timeZone;
zones.value=[visitor,cfg.timezone,'Europe/Paris'].find(z=>known.has(z));
list(serviceSelect,services.map(s=>[s.id,s.name]));
$('serviceBox').hidden=services.length===1;
if(services.some(s=>String(s.id)===params.get('service')))serviceSelect.value=params.get('service');
else if(params.get('provider')){
 const preferred=providers.find(p=>String(p.id)===params.get('provider'));
 const match=services.find(s=>preferred?.services.map(Number).includes(Number(s.id)));
 if(match)serviceSelect.value=match.id;
}
addFields();
if(cfg.manage){
 if(known.has(cfg.manage.zone))zones.value=cfg.manage.zone;
 const form=$('details').elements;
 for(const [name,value] of Object.entries(cfg.manage.contact))if(form.namedItem(name))form.namedItem(name).value=value||'';
 form.namedItem('org').value=cfg.manage.org;
 if(form.namedItem('topic'))form.namedItem('topic').value=cfg.manage.topic;
 if(cfg.manage.video)document.querySelector('[name=meeting][value=video]').checked=true;
}
serviceSelect.onchange=()=>selectService();
providerSelect.onchange=()=>readAvailability();
$('formatBox').onchange=updateFormat;
zones.onchange=()=>readAvailability(!$('planner').hidden,selected?key(selected).slice(0,7):'',true);
$('prev').onclick=()=>readAvailability(true,offsetMonth(month,-1));
$('next').onclick=()=>readAvailability(true,offsetMonth(month,1));
$('retry').onclick=()=>readAvailability();
$('more').onclick=()=>{readAvailability(true,first.length?key(selected||first[0]).slice(0,7):month,true);focusTitle($('slotTitle'));};
$('fewer').onclick=()=>{readAvailability(false,'',true);focusTitle($('slotTitle'));};
$('go').onclick=()=>{if(selected!==null)show(1);};
$('back1').onclick=$('changeTime').onclick=()=>show(0);
$('back2').onclick=$('changeContact').onclick=()=>show(1);
$('details').addEventListener('submit',review);
$('book').onclick=book;
if($('refreshCaptcha'))$('refreshCaptcha').onclick=refreshCaptcha;
selectService(true);

})();
