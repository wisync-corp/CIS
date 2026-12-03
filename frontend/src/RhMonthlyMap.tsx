import {useEffect,useState} from 'react';
import {Badge,date,money} from './rh/ui';

const API=import.meta.env.VITE_API_URL||'/api';
const dayMs=86400000;
const week=['Seg','Ter','Qua','Qui','Sex','Sáb','Dom'];
type Person={id:number;name:string;code:string};
type Leave=Person&{start:string;end:string;status:'pendente'|'aprovado'|'rejeitado';calendar_days:number;holidays:string[];leave_days:number|null};
type Installment=Person&{cancelled:boolean;plan:number;due:string;amount_cents:number;paid_on:string|null;payment_reference:string|null};
const iso=(d:Date)=>d.toISOString().slice(0,10);
const localToday=()=>new Intl.DateTimeFormat('sv-SE',{timeZone:'Africa/Maputo'}).format(new Date());
const during=(date:string|null,month:string)=>!!date&&date.slice(0,7)===month;
const sum=(rows:Installment[])=>rows.reduce((total,row)=>total+row.amount_cents,0)/100;

export default function RhMonthlyMap({token,kind,revision,onPlan}:{token:string;onPlan:(id:number)=>void;kind:'ferias'|'indemnizacoes';revision:number}){
 const [month,setMonth]=useState(()=>localToday().slice(0,7));
 const [data,setData]=useState<{month:string;revision:number;items:Leave[]|Installment[]}|null>(null);
 const [error,setError]=useState('');
 useEffect(()=>{
  if(!month)return;
  const controller=new AbortController();
  setError('');
  fetch(API+'/cis/rh/registos/mapa?'+new URLSearchParams({month,kind}),{
   signal:controller.signal,headers:{Authorization:'Bearer '+token,Accept:'application/json'},
  }).then(async r=>{
   const body=await r.json();
   if(!r.ok)throw new Error(body.message||'Não foi possível carregar o mapa.');
   if(!controller.signal.aborted)setData({month,revision,items:body.items});
  }).catch(e=>{if(!controller.signal.aborted)setError(e.message);});
  return ()=>controller.abort();
 },[month,kind,token,revision]);
 const items=data?.month===month&&data.revision===revision?data.items:null;
 return <section className="rh-month-map" aria-label={kind==='ferias'?'Mapa de férias':'Mapa de indemnizações'}>
  <div className="rh-toolbar">
   <h3>{kind==='ferias'?'Mapa de férias':'Mapa de indemnizações'}</h3>
   <label className="cis-profile-field"><span>Mês do mapa</span>
    <input type="month" value={month} onChange={e=>setMonth(e.target.value)}/>
   </label>
  </div>
  {error&&<p role="alert" className="cis-table-error">{error}</p>}
  {!month?<p>Seleccione um mês.</p>:!items&&!error?<p role="status">A carregar o mapa…</p>:null}
  {items&&(kind==='ferias'
   ?<LeaveMap key={month} month={month} rows={items as Leave[]}/>
   :<IndemnityMap key={month} month={month} rows={items as Installment[]} onPlan={onPlan}/>)}
 </section>;
}

function LeaveMap({month,rows}:{month:string;rows:Leave[]}){
 const [selected,setSelected]=useState<string|null>(null);
 const [status,setStatus]=useState<'todos'|Leave['status']>('todos');
 const first=new Date(month+'-01T00:00:00Z');
 const last=new Date(Date.UTC(first.getUTCFullYear(),first.getUTCMonth()+1,0));
 const days=last.getUTCDate();
 const offset=(first.getUTCDay()+6)%7;
 const filtered=rows.filter(row=>status==='todos'||row.status===status);
 const visible=selected?filtered.filter(row=>row.start<=selected&&row.end>=selected&&!row.holidays.includes(selected)):filtered;
 return <>
  <div className="rh-map-stats">
   {(['aprovado','pendente','rejeitado'] as const).map(k=><div key={k}><Badge state={k}/> <strong>{rows.filter(row=>row.status===k).length}</strong></div>)}
  </div>
  <div className="rh-toolbar">
   <label className="cis-profile-field"><span>Estado dos pedidos</span>
    <select value={status} onChange={e=>setStatus(e.target.value as typeof status)}>
     <option value="todos">Todos os estados</option><option value="aprovado">Aprovados</option>
     <option value="pendente">Pendentes</option><option value="rejeitado">Rejeitados</option>
    </select>
   </label>
   {selected&&<button type="button" className="cis-edit-action" onClick={()=>setSelected(null)}>Ver mês completo</button>}
  </div>
  <div className="rh-map-calendar" aria-label="Calendário de férias">
   {week.map(label=><strong key={label}>{label}</strong>)}
   {Array.from({length:offset},(_,i)=><span key={'space'+i} aria-hidden="true"/>)}
   {Array.from({length:days},(_,i)=>{
    const value=iso(new Date(first.getTime()+i*dayMs));
    const count=filtered.filter(row=>row.start<=value&&row.end>=value&&!row.holidays.includes(value)).length;
    return <button key={value} type="button" className="cis-edit-action" aria-pressed={selected===value}
     aria-label={date(value)+' · '+count+' pedido(s)'} onClick={()=>setSelected(selected===value?null:value)}>
     {i+1}{count>0&&<small>{count}</small>}
    </button>;
   })}
  </div>
  <div className="cis-table-scroll"><table className="rh-table">
   <thead><tr><th>Colaborador</th><th>Início</th><th>Fim</th><th>Dias corridos</th><th>Feriados</th><th>Dias de férias no mês</th><th>Estado</th></tr></thead>
   <tbody>{visible.length?visible.map(row=><tr key={row.id}><td><strong>{row.name}</strong> · {row.code}</td><td>{date(row.start)}</td>
    <td>{date(row.end)}</td><td>{row.calendar_days}</td><td>{row.leave_days===null?'—':row.holidays.length}</td>
    <td>{row.leave_days??'Calendário por configurar'}</td><td><Badge state={row.status}/></td></tr>)
    :<tr><td colSpan={7}>Sem pedidos para o período e estado escolhidos.</td></tr>}</tbody>
  </table></div>
 </>;
}

function IndemnityMap({month,rows,onPlan}:{month:string;rows:Installment[];onPlan:(id:number)=>void}){
 const [filter,setFilter]=useState('todos');
 const today=localToday();
 const scheduled=rows.filter(row=>!row.cancelled&&during(row.due,month));
 const paid=rows.filter(row=>during(row.paid_on,month));
 const open=scheduled.filter(row=>!row.paid_on);
 const visible=filter==='previstas'?scheduled:filter==='pagas'?paid:filter==='abertas'?open:rows;
 return <>
  <div className="rh-map-stats">
   <div><span>Previsto no mês</span><strong>{money(sum(scheduled))}</strong></div>
   <div><span>Pago no mês</span><strong>{money(sum(paid))}</strong></div>
   <div><span>Por pagar com vencimento no mês</span><strong>{money(sum(open))}</strong></div>
  </div>
  <label className="cis-profile-field rh-map-filter"><span>Mostrar prestações</span>
   <select value={filter} onChange={e=>setFilter(e.target.value)}>
    <option value="todos">Vencimentos e pagamentos do mês</option><option value="previstas">Vencimentos do mês</option>
    <option value="pagas">Pagamentos do mês</option><option value="abertas">Por pagar no mês</option>
   </select>
  </label>
  <div className="cis-table-scroll"><table className="rh-table">
   <thead><tr><th>Colaborador</th><th>Plano</th><th>Vencimento</th><th className="num">Valor</th><th>Estado</th><th>Pago em</th><th>Referência</th></tr></thead>
   <tbody>{visible.length?visible.map(row=><tr key={row.id}><td><strong>{row.name}</strong> · {row.code}</td>
    <td><button type="button" className="cis-edit-action" onClick={()=>onPlan(row.plan)}>Abrir plano #{row.plan}</button></td><td>{date(row.due)}</td><td className="num">{money(row.amount_cents/100)}</td>
    <td>{row.cancelled?<Badge tone="neutral">Anulada</Badge>:row.paid_on?<Badge tone="ok">Paga</Badge>:row.due<today?<Badge tone="warn">Em atraso</Badge>:<Badge tone="info">Por pagar</Badge>}</td>
    <td>{row.paid_on?date(row.paid_on):'—'}</td><td>{row.payment_reference??'—'}</td></tr>)
    :<tr><td colSpan={7}>Sem prestações ou pagamentos para a selecção.</td></tr>}</tbody>
  </table></div>
 </>;
}
