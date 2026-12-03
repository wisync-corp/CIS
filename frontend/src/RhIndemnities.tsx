import RhIndemnityPlan from './RhIndemnityPlan';
// Indemnizações de RH: resumo, plano de pagamentos por colaborador, nova indemnização com prévia e pagamentos.
import {useEffect,useMemo,useState,type FormEvent} from 'react';
import {AlertTriangle,CalendarClock,CheckCircle2,ChevronDown,HandCoins,Plus,Scale,Wallet,X} from 'lucide-react';
import RhMonthlyMap from './RhMonthlyMap';
import {Badge,Chips,Empty,Pager,SearchBar,date,money,monthName} from './rh/ui';

const API=import.meta.env.VITE_API_URL||'/api';
type Inst={id:number;reference_date:string;revision:number;details:{amount:string;text?:string;paid_on?:string;payment_reference?:string}};
type Indemnity={id:number;employee_id:number;reference_date:string;name:string;code:string;company:string;
 details:{amount:string;salary_base?:string;years?:number|string;text?:string;cancelled_at?:string};payment_totals:{planned:number;paid:number;balance:number};installments:Inst[]};
type Summary={total:number;liquidadas:number;planeado:number;pago:number;saldo:number;vencidas:{n:number;valor:number};este_mes:{n:number;valor:number}};
type Employee={id:number;name:string;code:string;company:string;branch_name?:string|null;status:string};
type Plan={signature:string;years:number;total_cents:number;base_cents?:number;installments:{date:string;cents:number}[]};
type Filter='todas'|'em_pagamento'|'liquidadas'|'vencidas';
const today=()=>new Intl.DateTimeFormat('sv-SE',{timeZone:'Africa/Maputo'}).format(new Date());
const initials=(n:string)=>n.trim().split(/\s+/).filter((_,i,a)=>i===0||i===a.length-1).map(w=>w[0]).join('').toUpperCase();
const c2=(cents:number)=>money(cents/100);
const H=(token:string)=>({Authorization:'Bearer '+token,Accept:'application/json','Content-Type':'application/json'});

export default function RhIndemnities({token}:{token:string}){
 const [rows,setRows]=useState<Indemnity[]|null>(null),[summary,setSummary]=useState<Summary|null>(null);
 const [page,setPage]=useState(1),[last,setLast]=useState(1),[query,setQuery]=useState(''),[search,setSearch]=useState('');
 const [filter,setFilter]=useState<Filter>('todas'),[open,setOpen]=useState<number|null>(null),[creating,setCreating]=useState(false);
 const [paying,setPaying]=useState<{inst:Inst;row:Indemnity}|null>(null);
 const [planDetail,setPlanDetail]=useState<number|null>(null);
 const [error,setError]=useState(''),[notice,setNotice]=useState(''),[rev,setRev]=useState(0);
 useEffect(()=>{
  const c=new AbortController();setError('');
  fetch(API+'/cis/rh/registos?'+new URLSearchParams({page:String(page),q:search,kind:'indemnizacoes'}),{headers:H(token),signal:c.signal})
   .then(async r=>{const y=await r.json();if(!r.ok)throw new Error(y.message||'Não foi possível carregar as indemnizações.');return y;})
   .then(y=>{if(c.signal.aborted)return;setRows(y.records?.data??[]);setLast(y.records?.last_page??1);setSummary(y.indemnity_summary??null);})
   .catch(e=>{if(!c.signal.aborted)setError(e.message);});
  return ()=>c.abort();
 },[token,page,search,rev]);
 const t=today();
 const stateOf=(r:Indemnity)=>r.payment_totals.balance<=0?'liquidadas':r.installments.some(i=>!i.details.paid_on&&i.reference_date<t)?'vencidas':'em_pagamento';
 const list=rows??[];
 const shown=filter==='todas'?list:list.filter(r=>filter==='em_pagamento'?stateOf(r)!=='liquidadas':stateOf(r)===filter);
 const chips:{id:Filter;label:string;n:number;tone?:'bad'}[]=[{id:'todas',label:'Todas',n:list.length},{id:'em_pagamento',label:'Em pagamento',n:list.filter(r=>stateOf(r)!=='liquidadas').length},
  {id:'vencidas',label:'Com prestações vencidas',n:list.filter(r=>stateOf(r)==='vencidas').length,tone:'bad'},{id:'liquidadas',label:'Liquidadas',n:list.filter(r=>stateOf(r)==='liquidadas').length}];
 const done=(msg:string)=>{setNotice(msg);setRev(v=>v+1);};
 const s=summary;
 return <section className="cis-panel cis-proposals rh-ind">
  {error&&<p className="cis-table-error" role="alert">{error}</p>}
  {notice&&<p className="cis-msg-notice" role="status">{notice}</p>}
  {s&&<div className="rh-summary">
   <div className="rh-summary-item"><Scale size={18}/><div><b>{s.total}</b><span>Indemnizações</span><small>{s.liquidadas} liquidada(s)</small></div></div>
   <div className="rh-summary-item"><Wallet size={18}/><div><b>{c2(s.planeado)}</b><span>Total planeado</span><small>{c2(s.pago)} já pagos</small></div></div>
   <div className="rh-summary-item"><HandCoins size={18}/><div><b>{c2(s.saldo)}</b><span>Por pagar</span><small>{s.planeado?Math.round(s.pago*100/s.planeado):0}% do plano pago</small></div></div>
   <div className="rh-summary-item"><CalendarClock size={18}/><div><b>{c2(s.este_mes.valor)}</b><span>Vencem este mês</span><small>{s.este_mes.n} prestação(ões)</small></div></div>
   <div className={'rh-summary-item'+(s.vencidas.n?' bad':'')}><AlertTriangle size={18}/><div><b>{c2(s.vencidas.valor)}</b><span>Vencidas por pagar</span><small>{s.vencidas.n} prestação(ões)</small></div></div>
  </div>}

  {creating&&<NewIndemnity token={token} onClose={()=>setCreating(false)} onSaved={()=>{setCreating(false);setPage(1);done('Indemnização e plano de pagamentos guardados.');}}/>}
  {paying&&<PayInstallment token={token} inst={paying.inst} row={paying.row} onClose={()=>setPaying(null)} onSaved={()=>{setPaying(null);done('Pagamento registado.');}}/>}

  <div className="rh-toolbar">
   <SearchBar value={query} onChange={setQuery} onSubmit={()=>{setPage(1);setSearch(query.trim());}} placeholder="Pesquisar por nome ou código do colaborador"/>
   <div className="rh-toolbar-end"><Chips label="Filtrar indemnizações" items={chips} value={filter} onChange={setFilter}/>
    <button type="button" className="rh-primary" disabled={creating||!!paying} onClick={()=>{setCreating(true);setNotice('');}}><Plus size={16}/> Nova indemnização</button></div>
  </div>
  {!rows&&!error&&<p role="status">A carregar…</p>}
  {rows&&(!list.length?<Empty title={search?'Nenhuma indemnização para «'+search+'».':'Ainda não há indemnizações.'} text={search?'Verifique o nome ou o código.':'Use «Nova indemnização» para calcular e guardar o primeiro plano.'}/>
   :!shown.length?<Empty title="Nenhuma indemnização com este estado nesta página."/>
   :<div className="rh-ind-list">{shown.map(r=>{
    const st=stateOf(r),pct=r.payment_totals.planned?Math.round(r.payment_totals.paid*100/r.payment_totals.planned):0;
    const next=r.installments.find(i=>!i.details.paid_on);
    const paidN=r.installments.filter(i=>i.details.paid_on).length;
    const isOpen=open===r.id;
    return <article key={r.id} className={'rh-ind-card'+(isOpen?' open':'')}>
     <button type="button" className="rh-ind-head" aria-expanded={isOpen} onClick={()=>setOpen(isOpen?null:r.id)}>
      <span className="rh-avatar-sm" aria-hidden="true">{initials(r.name)}</span>
      <span className="rh-ind-who"><strong>{r.name}</strong><small>{r.code} · {r.company} · indemnização de {date(r.reference_date)}{r.details.years!=null?' · '+r.details.years+' ano(s) de casa':''}</small>{r.details.text&&<em>{r.details.text}</em>}</span>
      <span className="rh-ind-progress"><span className="rh-progress"><i className={st==='liquidadas'?'p-ok':st==='vencidas'?'p-bad':'p-info'} style={{width:pct+'%'}}/></span>
       <small>{paidN} de {r.installments.length} prestações pagas · {pct}%</small></span>
      <span className="rh-ind-amounts"><b>{r.details.cancelled_at?'Anulada':r.payment_totals.balance>0?c2(r.payment_totals.balance):'Liquidada'}</b><small>{r.payment_totals.balance>0?'por pagar de '+money(r.details.amount):money(r.details.amount)+' pagos'}</small></span>
      <span className="rh-ind-next">{r.details.cancelled_at?<Badge tone="neutral">Anulada</Badge>:st==='liquidadas'?<Badge tone="ok">Liquidada</Badge>:next?<><Badge tone={next.reference_date<t?'bad':'warn'}>{next.reference_date<t?'Vencida':'Próxima'}</Badge><small>{date(next.reference_date)} · {money(next.details.amount)}</small></>:null}</span>
      <ChevronDown size={18} className="rh-ind-chev"/>
     </button>
     {isOpen&&<div className="rh-ind-plan">
      <button type="button" className="cis-edit-action" onClick={()=>setPlanDetail(r.id)}>Abrir plano completo</button>
      {r.details.salary_base&&<p className="rh-note">Vencimento base usado no cálculo: <b>{money(r.details.salary_base)}</b> · total da indemnização <b>{money(r.details.amount)}</b>.</p>}
      <ol className="rh-ind-steps">{r.installments.map((i,k)=>{const paid=!!i.details.paid_on,late=!paid&&i.reference_date<t;
       return <li key={i.id} className={paid?'paid':late?'late':''}>
        <span className="rh-ind-dot">{paid?<CheckCircle2 size={16}/>:k+1}</span>
        <span className="rh-ind-step"><strong>{i.details.text||'Prestação '+(k+1)}</strong><small>{paid?'Paga em '+date(i.details.paid_on)+(i.details.payment_reference?' · '+i.details.payment_reference:''):(late?'Venceu em ':'Vence em ')+date(i.reference_date)}</small></span>
        <b>{money(i.details.amount)}</b>
        {r.details.cancelled_at?<Badge tone="neutral">Anulada</Badge>:paid?<Badge state="paga"/>:<button type="button" className="cis-edit-action" disabled={!!paying||creating} onClick={()=>setPaying({inst:i,row:r})}>Registar pagamento</button>}
       </li>;})}</ol>
     </div>}
    </article>;})}</div>)}
  <Pager page={page} last={last} onPage={setPage}/>
  {last>1&&filter!=='todas'&&<p className="rh-note">O filtro aplica-se à página apresentada; o resumo do topo conta todas as indemnizações.</p>}
  {planDetail!==null&&<RhIndemnityPlan key={planDetail} id={planDetail} token={token} onClose={()=>setPlanDetail(null)} onChanged={()=>done('Plano anulado.')}/>}
  <RhMonthlyMap token={token} kind="indemnizacoes" revision={rev} onPlan={setPlanDetail}/>
 </section>;
}

function NewIndemnity({token,onClose,onSaved}:{token:string;onClose:()=>void;onSaved:()=>void}){
 const [candidate,setCandidate]=useState(''),[matches,setMatches]=useState<Employee[]>([]),[chosen,setChosen]=useState<Employee|null>(null);
 const [f,setF]=useState({reference_date:today(),text:'',salary_base:'',months:'1',due_day:'',first_month:''});
 const [plan,setPlan]=useState<Plan|null>(null),[busy,setBusy]=useState(false),[calc,setCalc]=useState(false),[error,setError]=useState('');
 useEffect(()=>{
  if(!candidate.trim()||chosen){setMatches([]);return;}
  const c=new AbortController();
  const tm=window.setTimeout(()=>{
   fetch(API+'/cis/rh/registos?'+new URLSearchParams({q:candidate.trim()}),{headers:H(token),signal:c.signal})
    .then(async r=>{const y=await r.json();if(!r.ok)throw new Error(y.message);return y;})
    .then(y=>{if(!c.signal.aborted)setMatches(y.employees.data.slice(0,6));}).catch(e=>{if(!c.signal.aborted)setError(e.message);});
  },300);
  return ()=>{c.abort();window.clearTimeout(tm);};
 },[token,candidate,chosen]);
 const ready=!!chosen&&!!f.reference_date&&f.text.trim().length>0&&Number(f.salary_base)>0&&Number(f.months)>=1&&Number(f.due_day)>=1&&Number(f.due_day)<=31&&/^\d{4}-\d{2}$/.test(f.first_month);
 const body=useMemo(()=>({employee_id:chosen?.id,reference_date:f.reference_date,text:f.text.trim(),salary_base:f.salary_base,months:Number(f.months),due_day:Number(f.due_day),first_month:f.first_month}),[chosen,f]);
 // Prévia automática: o servidor calcula os anos completos, o total e as prestações.
 useEffect(()=>{
  setPlan(null);if(!ready)return;
  const c=new AbortController();
  const tm=window.setTimeout(async()=>{
   setCalc(true);setError('');
   try{const r=await fetch(API+'/cis/rh/registos/indemnizacoes/previa',{method:'POST',headers:H(token),body:JSON.stringify(body),signal:c.signal});
    const y=await r.json();if(!r.ok)throw new Error(Object.values(y.errors??{}).flat().join(' ')||y.message||'Não foi possível calcular.');
    if(!c.signal.aborted)setPlan(y);}
   catch(e){if(!c.signal.aborted)setError((e as Error).message);}
   finally{if(!c.signal.aborted)setCalc(false);}
  },450);
  return ()=>{c.abort();window.clearTimeout(tm);};
 },[token,ready,body]);
 async function save(e:FormEvent){
  e.preventDefault();if(!plan||busy)return;setBusy(true);setError('');
  try{const r=await fetch(API+'/cis/rh/registos/indemnizacoes/plano',{method:'POST',headers:H(token),body:JSON.stringify({...body,signature:plan.signature,confirm:true})});
   const y=await r.json();if(!r.ok)throw new Error(Object.values(y.errors??{}).flat().join(' ')||y.message||'Não foi possível guardar.');onSaved();}
  catch(err){setError((err as Error).message);}finally{setBusy(false);}
 }
 const set=(k:keyof typeof f,v:string)=>setF(x=>({...x,[k]:v}));
 const per=plan&&plan.installments.length?plan.installments[0].cents:0;
 const equal=plan?plan.installments.every(i=>i.cents===per):true;
 return <form className="rh-ind-new" onSubmit={e=>void save(e)}>
  <div className="rh-form-head"><h4>Nova indemnização</h4><button type="button" className="cis-edit-action" onClick={onClose} disabled={busy}><X size={14}/> Fechar</button></div>
  <div className="rh-ind-new-grid">
   <div className="rh-ind-new-form">
    <section><h5><span>1</span> Colaborador</h5>
     {chosen?<div className="rh-ind-chosen"><span className="rh-avatar-sm">{initials(chosen.name)}</span><span><strong>{chosen.name}</strong><small>{chosen.code} · {chosen.branch_name??chosen.company}</small></span>
      <button type="button" className="rh-link" onClick={()=>{setChosen(null);setCandidate('');}}>Trocar</button></div>
     :<><div className="rh-field"><label>Pesquisar colaborador</label><input autoFocus value={candidate} placeholder="Nome ou código" onChange={e=>setCandidate(e.target.value)}/></div>
      {matches.length>0&&<ul className="rh-ind-matches">{matches.map(m=><li key={m.id}><button type="button" onClick={()=>setChosen(m)}>
       <span className="rh-avatar-sm">{initials(m.name)}</span><span><strong>{m.name}</strong><small>{m.code} · {m.branch_name??m.company}{m.status!=='activo'?' · inactivo':''}</small></span></button></li>)}</ul>}</>}
    </section>
    <section><h5><span>2</span> Motivo</h5>
     <div className="rh-grid rh-ind-g2">
      <div className="rh-field"><label>Data da indemnização</label><input type="date" required value={f.reference_date} onChange={e=>set('reference_date',e.target.value)}/></div>
      <div className="rh-field"><label>Motivo</label><input required maxLength={255} placeholder="Ex.: rescisão por iniciativa da empresa" value={f.text} onChange={e=>set('text',e.target.value)}/></div>
     </div>
    </section>
    <section><h5><span>3</span> Cálculo e pagamento</h5>
     <div className="rh-grid">
      <div className="rh-field"><label>Vencimento base (MT)</label><input type="number" min="0" step="0.01" required value={f.salary_base} onChange={e=>set('salary_base',e.target.value)}/></div>
      <div className="rh-field"><label>Número de prestações</label><input type="number" min="1" max="120" step="1" required value={f.months} onChange={e=>set('months',e.target.value)}/></div>
      <div className="rh-field"><label>Dia de vencimento</label><input type="number" min="1" max="31" step="1" required placeholder="1 a 31" value={f.due_day} onChange={e=>set('due_day',e.target.value)}/></div>
      <div className="rh-field"><label>Primeiro mês</label><input type="month" required value={f.first_month} onChange={e=>set('first_month',e.target.value)}/></div>
     </div>
    </section>
   </div>
   <aside className="rh-ind-preview" aria-live="polite">
    <div className="rh-sim-hero"><span>Total da indemnização</span><strong className={calc?'loading':''}>{plan?c2(plan.total_cents):'— MT'}</strong>
     <small>{plan?plan.years+' ano(s) completos de casa · '+plan.installments.length+' prestação(ões)'+(equal&&per?' de '+c2(per):''):ready?'A calcular…':'Preencha os três passos para ver o plano.'}</small></div>
    {plan&&<ol className="rh-ind-steps compact">{plan.installments.map((i,k)=><li key={i.date}><span className="rh-ind-dot">{k+1}</span>
     <span className="rh-ind-step"><strong>{monthName(i.date.slice(0,7))}</strong><small>Vence em {date(i.date)}</small></span><b>{c2(i.cents)}</b></li>)}</ol>}
    {error&&<div className="rh-sim-alert bad"><AlertTriangle size={16}/><span>{error}</span></div>}
    <button type="submit" className="rh-primary rh-ind-save" disabled={!plan||busy||calc}>{busy?'A guardar…':'Guardar indemnização e plano'}</button>
    <p className="rh-note">O cálculo é feito no servidor com os anos completos de casa; o plano só é guardado com a prévia actual.</p>
   </aside>
  </div>
 </form>;
}

function PayInstallment({token,inst,row,onClose,onSaved}:{token:string;inst:Inst;row:Indemnity;onClose:()=>void;onSaved:()=>void}){
 const [d,setD]=useState(today()),[ref,setRef]=useState(''),[busy,setBusy]=useState(false),[error,setError]=useState('');
 async function save(e:FormEvent){
  e.preventDefault();if(busy)return;setBusy(true);setError('');
  try{const r=await fetch(API+'/cis/rh/registos/prestacoes/'+inst.id+'/pagar',{method:'POST',headers:H(token),body:JSON.stringify({revision:inst.revision,paid_on:d,reference:ref.trim(),confirm:true})});
   const y=await r.json();if(!r.ok)throw new Error(Object.values(y.errors??{}).flat().join(' ')||y.message);onSaved();}
  catch(err){setError((err as Error).message);}finally{setBusy(false);}
 }
 return <form className="rh-param-form" onSubmit={e=>void save(e)}>
  <div className="rh-form-head"><h4>Registar pagamento · {inst.details.text||'Prestação'} de {row.name}</h4><button type="button" className="cis-edit-action" onClick={onClose}><X size={14}/> Fechar</button></div>
  <p className="rh-note">Valor <b>{money(inst.details.amount)}</b> · vencimento {date(inst.reference_date)}. Regista em RH um pagamento já efectuado.</p>
  <div className="rh-grid">
   <div className="rh-field"><label>Data efectiva do pagamento</label><input type="date" required max={today()} value={d} onChange={e=>setD(e.target.value)}/></div>
   <div className="rh-field span-2"><label>Referência do comprovativo</label><input required minLength={4} maxLength={120} placeholder="Ex.: transferência BIM 123456" value={ref} onChange={e=>setRef(e.target.value)}/></div>
  </div>
  {error&&<p role="alert" className="cis-table-error">{error}</p>}
  <div className="cis-prop-actions"><button type="submit" className="rh-primary" disabled={busy}>{busy?'A registar…':'Confirmar pagamento'}</button></div>
 </form>;
}
