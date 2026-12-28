// Alteração de termos no contrato: aplica uma proposta aprovada (o saldo em aberto passa a um novo plano).
import {useEffect,useState} from 'react';
import {CalendarClock,ClipboardCheck,FilePlus2} from 'lucide-react';
import {useCan} from './perms';

const API=import.meta.env.VITE_API_URL||'/api';
type TProposal={id:number;numero:string;estado:string;montante:number;montante_aprovado:number|null;prazo:string;modalidade:string;tipo_juro:string;taxa:number|null;taxa_aprovada:number|null;valida_ate:string|null};
type Plan={contrato:string;proposta:string;valor:string;novo_capital:number;total_juros:number;total_pagar:number;perdao_juros:number;perdao_multa:number;
 saldo:{prestacoes:number;capital:number;juros:number;multa:number;total:number};prazo:string;modalidade:string;
 prestacoes:{parcela:number;vencimento:string;amortizacao:number;juros:number;pagar:number}[]};
const ESTADOS:Record<string,string>={rascunho:'rascunho',submetida:'à espera de decisão',devolvida:'devolvida para correcção'};
const mt=(v:unknown)=>Number(v??0).toLocaleString('pt-MZ',{minimumFractionDigits:2,maximumFractionDigits:2})+' MT';
const dmy=(s:string|null)=>s?s.slice(0,10).split('-').reverse().join('/'):'—';

export default function TermsApply({token,numero,client,onDone}:{token:string;numero:string;client:{id:number;nome:string}|null;onDone:(msg:string)=>void}){
 const can=useCan();
 const [list,setList]=useState<{instalado:boolean;aprovadas:TProposal[];em_curso:{id:number;numero:string;estado:string}[]}|null>(null);
 const [pid,setPid]=useState('');
 const [plan,setPlan]=useState<Plan|null>(null);
 const [reason,setReason]=useState('');
 const [key,setKey]=useState('');
 const [error,setError]=useState('');
 const [busy,setBusy]=useState(false);
 const call=async<T,>(path:string,method='GET',body?:unknown):Promise<T>=>{
  const r=await fetch(API+path,{method,headers:{Authorization:'Bearer '+token,Accept:'application/json',...(body?{'Content-Type':'application/json'}:{})},body:body?JSON.stringify(body):undefined});
  const j=await r.json().catch(()=>({}));
  if(!r.ok)throw new Error((j.errors?Object.values(j.errors as Record<string,string[]>).flat()[0]:undefined)||j.message||'Operação recusada.');
  return j as T;};
 useEffect(()=>{let live=true;call<NonNullable<typeof list>>('/cis/propostas/termos?contrato='+encodeURIComponent(numero))
  .then(r=>{if(!live)return;setList(r);if(r.aprovadas.length===1)setPid(String(r.aprovadas[0].id));}).catch(e=>{if(live){setList({instalado:false,aprovadas:[],em_curso:[]});setError((e as Error).message);}});
  return()=>{live=false;};
 // eslint-disable-next-line react-hooks/exhaustive-deps
 },[numero,token]);
 useEffect(()=>{setPlan(null);setKey('');if(!pid)return;let live=true;setError('');
  call<Plan>('/cis/contractos/'+encodeURIComponent(numero)+'/alteracao-termos','POST',{proposta_id:Number(pid)}).then(r=>{if(live)setPlan(r);}).catch(e=>{if(live)setError((e as Error).message);});
  return()=>{live=false;};
 // eslint-disable-next-line react-hooks/exhaustive-deps
 },[pid,numero]);
 async function confirm(){if(!plan)return;setBusy(true);setError('');
  const k=key||crypto.randomUUID();setKey(k);
  try{const r=await call<{notice:string}>('/cis/contractos/'+encodeURIComponent(numero)+'/alteracao-termos','POST',{proposta_id:Number(pid),confirmar:true,idempotency_key:k,valor_confirmado:plan.valor,motivo:reason.trim()});
   onDone(r.notice);}catch(e){setError((e as Error).message);}finally{setBusy(false);}}
 function newProposal(){window.dispatchEvent(new CustomEvent('cis:proposta-reforco',{detail:{cliente:client&&client.id>0?client:null,contrato:numero,ordem:null,kind:'termos'}}));}

 return <fieldset className="cis-credit-change-form" disabled={busy}>
  <legend>Alteração de termos</legend>
  {!list?<p className="cis-msg-muted">A verificar as propostas de alteração de termos…</p>
  :!list.instalado?<div className="cis-contract-notice"><ClipboardCheck size={17}/><span>As propostas de alteração de termos ainda não estão activadas. Contacte o suporte técnico.</span></div>
  :list.aprovadas.length===0?<div className="cis-reinf-proposal">
    <div className="cis-contract-notice"><ClipboardCheck size={17}/><span><strong>A alteração de termos precisa de uma proposta aprovada.</strong> {list.em_curso.length?'Já existe: '+list.em_curso.map(p=>p.numero+' ('+(ESTADOS[p.estado]??p.estado)+')').join(', ')+'. Quando for aprovada, aparece aqui.':'Crie a proposta; depois de aprovada, aplica-a aqui.'}</span></div>
    {can('propostas.criar')&&<button type="button" className="cis-edit-action" onClick={newProposal}><FilePlus2 size={15}/> Criar proposta de alteração de termos</button>}
   </div>
  :<div className="cis-reinf-proposal"><label><span><ClipboardCheck size={15}/> Proposta aprovada</span><select value={pid} onChange={e=>setPid(e.target.value)}>
    <option value="">Seleccione a proposta</option>
    {list.aprovadas.map(p=><option key={p.id} value={p.id}>{p.numero} · {p.prazo} · {p.modalidade} · {p.tipo_juro} {p.taxa_aprovada??p.taxa}%{p.valida_ate?' · válida até '+dmy(p.valida_ate):''}</option>)}
   </select></label></div>}
  {plan&&<>
   <dl className="cis-collections-preview">
    <div><dt>Em aberto hoje ({plan.saldo.prestacoes} prestação(ões))</dt><dd>{mt(plan.saldo.total)}</dd></div>
    {plan.perdao_juros>0&&<div><dt>Perdão de juros</dt><dd>− {mt(plan.perdao_juros)}</dd></div>}
    {plan.perdao_multa>0&&<div><dt>Perdão de multa</dt><dd>− {mt(plan.perdao_multa)}</dd></div>}
    <div><dt>Novo capital</dt><dd>{mt(plan.novo_capital)}</dd></div>
    <div><dt>Juros do novo plano</dt><dd>{mt(plan.total_juros)}</dd></div>
    <div><dt>Total a pagar</dt><dd>{mt(plan.total_pagar)}</dd></div>
   </dl>
   <div className="cis-terms-table"><table><thead><tr><th>Prestação</th><th>Vencimento</th><th>Amortização</th><th>Juros</th><th>A pagar</th></tr></thead>
    <tbody>{plan.prestacoes.map(p=><tr key={p.parcela}><td>{p.parcela}</td><td>{dmy(p.vencimento)}</td><td>{mt(p.amortizacao)}</td><td>{mt(p.juros)}</td><td>{mt(p.pagar)}</td></tr>)}</tbody></table></div>
   <small className="cis-msg-muted">As prestações em aberto passam a «Reestruturado» (ficam no histórico) e estas são acrescentadas ao contrato. Não há movimento de Caixa.</small>
   <label>Motivo<input value={reason} maxLength={180} onChange={e=>setReason(e.target.value)} placeholder="Ex.: acordo com o mutuário"/></label>
  </>}
  {error&&<p role="alert">{error}</p>}
  {plan&&<button type="button" className="cis-collections-primary" disabled={busy||reason.trim().length<5} onClick={()=>void confirm()}><CalendarClock size={16}/> {busy?'A aplicar…':'Aplicar novos termos'}</button>}
  {plan&&!busy&&reason.trim().length<5&&<small className="cis-credit-missing">Para confirmar, falta: o motivo (mín. 5 caracteres).</small>}
 </fieldset>;
}
