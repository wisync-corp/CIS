import {useEffect,useState,type FormEvent} from 'react';
import {Badge,date,money} from './rh/ui';

const API=import.meta.env.VITE_API_URL||'/api';
type Plan={name:string;code:string;date:string;description:string|null;total:string;revision:number;
 cancelled_at:string|null;reason:string|null;can_cancel:boolean;
 installments:{id:number;due:string;amount:string;paid_on:string|null;reference:string|null}[]};

export default function RhIndemnityPlan({id,token,onClose,onChanged}:{id:number;token:string;onClose:()=>void;onChanged:()=>void}){
 const [plan,setPlan]=useState<Plan|null>(null),[reason,setReason]=useState('');
 const [confirm,setConfirm]=useState(false),[busy,setBusy]=useState(false),[error,setError]=useState(''),[version,setVersion]=useState(0);
 const url=API+'/cis/rh/registos/indemnizacoes/'+id;
 const headers={Authorization:'Bearer '+token,Accept:'application/json','Content-Type':'application/json'};
 useEffect(()=>{
  const ctrl=new AbortController();
  fetch(url+'/plano',{signal:ctrl.signal,headers:{Authorization:'Bearer '+token,Accept:'application/json'}})
   .then(async r=>{const data=await r.json();if(!r.ok)throw Error(data.message);if(!ctrl.signal.aborted)setPlan(data);})
   .catch(e=>{if(!ctrl.signal.aborted)setError(e.message);});
  return ()=>ctrl.abort();
 },[url,token,version]);
 async function cancel(e:FormEvent){
  e.preventDefault();
  if(busy||!plan?.can_cancel||!reason.trim())return;
  setBusy(true);setError('');
  try {
   const r=await fetch(url+'/anular',{method:'POST',headers,body:JSON.stringify({reason:reason.trim(),revision:plan.revision})});
   const data=await r.json();
   if(!r.ok)throw Error(Object.values(data.errors??{}).flat().join(' ')||data.message);
   setPlan(null);setConfirm(false);setReason('');setVersion(v=>v+1);onChanged();
  }catch(e){setError((e as Error).message);}
  finally{setBusy(false);}
 }
 const paid=(plan?.installments??[]).reduce((sum,row)=>sum+(row.paid_on?Math.round(Number(row.amount)*100):0),0);
 return <section className="rh-month-map" aria-label="Plano de indemnização">
  <div className="rh-toolbar"><h3>Plano de indemnização #{id}</h3><button type="button" className="cis-edit-action" disabled={busy} onClick={onClose}>Fechar plano</button></div>
  {error&&<p role="alert" className="cis-table-error">{error}</p>}
  {!plan&&!error&&<p role="status">A carregar o plano…</p>}
  {plan&&<>
   <p><strong>{plan.name}</strong> · {plan.code} · {date(plan.date)}</p>
   {plan.description&&<p>{plan.description}</p>}
   {plan.cancelled_at&&<p><Badge tone="neutral">Anulado</Badge> {date(plan.cancelled_at.slice(0,10))} · {plan.reason}</p>}
   <div className="rh-map-stats"><div>Total <strong>{money(plan.total)}</strong></div><div>Pago <strong>{money(paid/100)}</strong></div>
    <div>Saldo <strong>{money(plan.cancelled_at?0:(Math.round(Number(plan.total)*100)-paid)/100)}</strong></div></div>
   <div className="cis-table-scroll"><table className="rh-table"><thead><tr><th>Prestação</th><th>Vencimento</th><th>Valor</th><th>Estado</th><th>Pago em</th><th>Referência</th></tr></thead>
    <tbody>{plan.installments.length?plan.installments.map((row,index)=><tr key={row.id}><td>{index+1}</td><td>{date(row.due)}</td><td>{money(row.amount)}</td>
     <td>{plan.cancelled_at?'Anulada':row.paid_on?'Paga':'Por pagar'}</td><td>{row.paid_on?date(row.paid_on):'—'}</td><td>{row.reference??'—'}</td></tr>)
     :<tr><td colSpan={6}>Sem prestações registadas.</td></tr>}</tbody></table></div>
   {plan.can_cancel&&(confirm?<form className="rh-form" onSubmit={e=>void cancel(e)}>
    <label className="cis-profile-field"><span>Motivo da anulação</span><textarea required maxLength={255} value={reason} onChange={e=>setReason(e.target.value)}/></label>
    <button type="submit" className="rh-primary" disabled={busy||!reason.trim()}>Confirmar anulação</button>
    <button type="button" className="cis-edit-action" disabled={busy} onClick={()=>setConfirm(false)}>Voltar</button>
   </form>:<button type="button" className="cis-edit-action" onClick={()=>setConfirm(true)}>Anular plano</button>)}
  </>}
 </section>;
}
