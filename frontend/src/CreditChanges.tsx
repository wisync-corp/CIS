import {useEffect,useState} from 'react';
import {ArrowUpRight,Archive,RotateCcw,ChevronRight,Undo2,ClipboardCheck,FilePlus2,CalendarClock} from 'lucide-react';
import TermsApply from './TermsApply';
import {useCan} from './perms';

type Row=Record<string,string|number|null>;
type Operation='reforco'|'abate'|'recuperacao'|'anular_abate'|'termos';
type Result={valor:string;capital?:string;juros?:string;prazo?:string;periodo_referencia?:number|null;origem_taxa?:'manual'|'tabela'|'prestacao';valor_a_pagar?:string;valor_pago?:string;saldo_em_aberto?:string;saldo_recuperavel?:string;saldo_apos_operacao?:string;vencimento?:string;taxa?:number;prestacoes?:number;dias_atraso?:number;dias_minimos?:number;antecipado?:boolean;notice:string};
type Account={id:number;code:string;name:string;status:string};
type RProposal={id:number;numero:string;estado:string;montante:number;montante_aprovado?:number|null;taxa_aprovada?:number|null;prestacao_ref:number|null;valida_ate?:string|null};
type Reinforcements={exige:boolean;aprovadas:RProposal[];em_curso:RProposal[]};
const ESTADOS:Record<string,string>={rascunho:'rascunho',submetida:'à espera de decisão',devolvida:'devolvida para correcção',aprovada:'aprovada'};
const dmy=(s:unknown)=>String(s??'').slice(0,10).split('-').reverse().join('/');
const api=import.meta.env.VITE_API_URL||'/api';
const money=new Intl.NumberFormat('pt-MZ',{minimumFractionDigits:2,maximumFractionDigits:2});
const today=()=>new Date(Date.now()+2*3600e3).toISOString().slice(0,10);

export default function CreditChanges({token,numero,installments,client,onChanged}:{token:string;numero:string;installments:Row[];client?:{id:number;nome:string}|null;onChanged:()=>void}){
 const open=installments.filter(row=>row.Estado==='Pendente'||row.Estado==='Pagamento Atrasado');
 const writtenOff=installments.filter(row=>row.Estado==='Abatido');
 // Só o juro variável fica de fora; «Fixo», «Fixa», «Juro fixo» ou vazio contam como fixo.
 const fixed=open.filter(row=>!String(row['Tipo de Juro']??'').trim().toLowerCase().startsWith('vari'));
 const can=useCan();
 const contractWrittenOff=installments.some(row=>row['Estado do Contrato']==='Abatido')||writtenOff.length>0;
 const [operation,setOperation]=useState<Operation|null>(null);
 const [date,setDate]=useState(today());
 const [early,setEarly]=useState(false);
 const [order,setOrder]=useState('');
 const [amount,setAmount]=useState('');
 const [rate,setRate]=useState<string|null>(null);
 const [accounts,setAccounts]=useState<Account[]>([]);
 const [account,setAccount]=useState('');
 const [reference,setReference]=useState('');
 const [reason,setReason]=useState('');
 const [preview,setPreview]=useState<Result|null>(null);
 const [error,setError]=useState('');
 const [success,setSuccess]=useState('');
 const [saving,setSaving]=useState(false);
 const [requestKey,setRequestKey]=useState('');
 const [reinf,setReinf]=useState<Reinforcements|null>(null);
 const [proposalId,setProposalId]=useState('');
 const proposal=reinf?.aprovadas.find(p=>String(p.id)===proposalId)??null;
 const needsProposal=operation==='reforco'&&(!reinf||reinf.exige);
 const selectedRow=installments.find(row=>String(row.Ordem)===order);
 // Prestação remanescente (após pagamento parcial) começa no vencimento anterior, que pode ser futuro: aí vale o início do contrato.
 const contractStart=installments.map(r=>String(r['Data de Inicio']??'').slice(0,10)).filter(s=>/^\d{4}-\d{2}-\d{2}$/.test(s)).sort()[0]??'';
 const rowStart=operation==='reforco'&&selectedRow?String(selectedRow['Data de Inicio']??'').slice(0,10):'';
 const startDate=rowStart&&rowStart>today()?contractStart:rowStart;
 const dateTooEarly=!!startDate&&/^\d{4}-\d{2}-\d{2}$/.test(startDate)&&date<startDate;
 const cash=operation==='reforco'||operation==='recuperacao';
 const endpoint=api+'/cis/contractos/'+encodeURIComponent(numero)+'/alteracao-credito';
 const normalAmount=amount.trim().replace(',','.');
 const canPreview=operation==='abate'||operation==='anular_abate'||(cash&&!!order&&/^\d+(?:\.\d{1,2})?$/.test(normalAmount)&&Number(normalAmount)>0&&!dateTooEarly&&(!needsProposal||!!proposal));
 const payload=operation&&{operacao:operation,data:date,...(cash?{ordem:Number(order),valor:normalAmount}:{}),...(operation==='abate'&&early?{antecipado:true}:{}),...(operation==='reforco'&&rate!==null&&rate!==''?{taxa:Number(rate)}:{}),...(operation==='reforco'&&proposal?{proposta_id:proposal.id}:{})};
 const headers={Authorization:'Bearer '+token,Accept:'application/json','Content-Type':'application/json'};

 useEffect(()=>{
  if(!cash)return;
  const ctrl=new AbortController();
  fetch(api+'/cis/caixa/contas',{headers:{Authorization:'Bearer '+token,Accept:'application/json'},signal:ctrl.signal})
   .then(r=>r.ok?r.json():null).then(data=>{if(!ctrl.signal.aborted)setAccounts(data?.accounts??[]);}).catch(()=>{});
  return()=>ctrl.abort();
 },[cash,token]);

 useEffect(()=>{
  if(operation!=='reforco'){setReinf(null);return;}
  const ctrl=new AbortController();
  fetch(api+'/cis/propostas/reforco?contrato='+encodeURIComponent(numero),{headers:{Authorization:'Bearer '+token,Accept:'application/json'},signal:ctrl.signal})
   .then(r=>r.ok?r.json():null).then((d:Reinforcements|null)=>{if(ctrl.signal.aborted)return;setReinf(d??{exige:false,aprovadas:[],em_curso:[]});
    if(d?.exige&&d.aprovadas.length===1)pickProposal(d.aprovadas[0]);}).catch(()=>{});
  return()=>ctrl.abort();
 // eslint-disable-next-line react-hooks/exhaustive-deps
 },[operation,numero,token]);

 function pickProposal(p:RProposal|null){
  resetPreview();setProposalId(p?String(p.id):'');
  if(p){setOrder(p.prestacao_ref!=null?String(p.prestacao_ref):'');setAmount(String(p.montante_aprovado??p.montante));setRate(p.taxa_aprovada!=null?String(Math.round(p.taxa_aprovada)):null);}
 }
 function newProposal(){
  window.dispatchEvent(new CustomEvent('cis:proposta-reforco',{detail:{cliente:client&&client.id>0?client:null,contrato:numero,ordem:order?Number(order):(fixed.length===1?Number(fixed[0].Ordem):null)}}));
 }

 useEffect(()=>{
  if(!canPreview||!payload)return;
  const controller=new AbortController();
  const timer=window.setTimeout(async()=>{
   try{
    const response=await fetch(endpoint,{method:'POST',headers,body:JSON.stringify(payload),signal:controller.signal});
    const result=await response.json();
    if(!response.ok)throw new Error(result.message||'Não foi possível calcular a operação.');
    if(!controller.signal.aborted)setPreview(result);
   }catch(e){if(!controller.signal.aborted)setError(e instanceof Error?e.message:'Não foi possível calcular a operação.');}
  },400);
  return()=>{window.clearTimeout(timer);controller.abort();};
 },[endpoint,token,operation,order,normalAmount,rate,canPreview,date,early,proposalId]);

 function resetPreview(){setPreview(null);setError('');setRequestKey('');}
 function choose(value:Operation){resetPreview();setOperation(value);setDate(today());setEarly(false);setOrder('');setAmount('');setRate(null);setReason('');setReference('');setAccount('');setSuccess('');setProposalId('');}

 async function submit(){
  if(!preview||!payload||saving)return;
  setSaving(true);setError('');
  try{
   const key=requestKey||crypto.randomUUID();setRequestKey(key);
   const response=await fetch(endpoint,{method:'POST',headers,body:JSON.stringify({...payload,confirmar:true,
    idempotency_key:key,motivo:reason,valor_confirmado:preview.valor_a_pagar??preview.saldo_apos_operacao??preview.valor,
    ...(cash?{conta_id:Number(account),referencia:reference}:{} )})});
   const result=await response.json();
   if(!response.ok)throw new Error(result.message||'Não foi possível registar a operação.');
   setSuccess(result.notice);setOperation(null);resetPreview();onChanged();
  }catch(e){setError(e instanceof Error?e.message:'Não foi possível registar a operação.');}
  finally{setSaving(false);}
 }

 const choices=operation==='recuperacao'?writtenOff:fixed;
 const actions=[
  {id:'reforco' as const,title:'Reforço de crédito',icon:ArrowUpRight,enabled:fixed.length>0,
   detail:fixed.length?'Aumentar o capital a partir de uma proposta aprovada, mantendo o vencimento e os pagamentos parciais.':open.length?'Requer uma prestação em aberto com juro fixo (não variável).':'Requer uma prestação em aberto.'},
  {id:'termos' as const,title:'Alteração de termos',icon:CalendarClock,enabled:open.length>0,
   detail:open.length?'Aplicar uma proposta aprovada: novo prazo, periodicidade, vencimento, taxa, juros ou perdões sobre o que falta pagar.':'Requer prestações em aberto.'},
  {id:'abate' as const,title:'Abate de crédito',icon:Archive,enabled:open.length>0,
   detail:open.length?'Retirar o saldo da carteira activa e manter a possibilidade de recuperação.':'Não há prestações em aberto para abater.'},
  {id:'recuperacao' as const,title:'Recuperar saldo abatido',icon:RotateCcw,enabled:writtenOff.length>0,
   detail:writtenOff.length?'Registar na Caixa um valor recebido após o abate.':'Disponível após o abate de uma prestação.'},
  {id:'anular_abate' as const,title:'Anular abate',icon:Undo2,enabled:contractWrittenOff,
   detail:contractWrittenOff?'Desfazer um abate feito por engano (sem recuperações registadas).':'Disponível depois de um abate.'},
 ];
 return <section className="cis-collections-panel cis-credit-changes" aria-labelledby="cis-credit-changes-title">
  <div className="cis-collections-sectionhead"><h3 id="cis-credit-changes-title">Alterações de crédito</h3></div>
  <div className="cis-collections-mode-grid cis-credit-change-options">
   {actions.map(({id,title,icon:Icon,enabled,detail})=><button key={id} type="button" disabled={!enabled||saving}
    className={operation===id?'selected':''} aria-pressed={operation===id} onClick={()=>choose(id)}>
    <Icon size={20}/><span><strong>{title}</strong><small>{detail}</small></span>{enabled&&<ChevronRight size={16}/>}
   </button>)}
  </div>
  {success&&<p role="status">{success}</p>}
  {operation==='termos'&&<TermsApply token={token} numero={numero} client={client??null} onDone={msg=>{setSuccess(msg);setOperation(null);onChanged();}}/>}
  {operation&&operation!=='termos'&&<fieldset className="cis-credit-change-form" disabled={saving}>
   <legend>{operation==='reforco'?'Reforço de crédito':operation==='abate'?'Abate do contrato':operation==='anular_abate'?'Anular o abate':'Recuperação de crédito abatido'}</legend>
   {needsProposal&&!reinf&&<p className="cis-msg-muted">A verificar as propostas de reforço…</p>}
   {needsProposal&&reinf&&<div className="cis-reinf-proposal">
    {reinf.aprovadas.length>0?<label><span><ClipboardCheck size={15}/> Proposta de reforço aprovada</span><select value={proposalId} onChange={e=>pickProposal(reinf.aprovadas.find(p=>String(p.id)===e.target.value)??null)}>
      <option value="">Seleccione a proposta</option>
      {reinf.aprovadas.map(p=><option key={p.id} value={p.id}>{p.numero} · {money.format(Number(p.montante_aprovado??p.montante))} MT · prestação {String(installments.find(r=>Number(r.Ordem)===p.prestacao_ref)?.['Nº da Parcela']??p.prestacao_ref)}{p.valida_ate?' · válida até '+dmy(p.valida_ate):''}</option>)}
     </select><small>O montante, a prestação e a taxa aprovada vêm da proposta. Pode reforçar um valor menor, nunca maior.</small></label>
    :<div className="cis-contract-notice"><ClipboardCheck size={17}/><span><strong>O reforço precisa de uma proposta aprovada.</strong> {reinf.em_curso.length?'Já existe: '+reinf.em_curso.map(p=>p.numero+' ('+(ESTADOS[p.estado]??p.estado)+')').join(', ')+'. Quando for aprovada, aparece aqui.':'Crie a proposta de reforço; depois de aprovada, regista o reforço aqui.'}</span></div>}
    {can('propostas.criar')&&reinf.aprovadas.length===0&&<button type="button" className="cis-edit-action" onClick={newProposal}><FilePlus2 size={15}/> Criar proposta de reforço</button>}
   </div>}
   {(!needsProposal||proposal)&&<><div className="cis-collections-fields">
    {operation!=='anular_abate'&&<label>Data da operação<input type="date" value={date} min={startDate||undefined} max={today()} disabled={!can('contratos.data')} onChange={e=>{resetPreview();setDate(e.target.value||today());}}/>{!can('contratos.data')?<small>Só com a data de hoje.</small>:startDate?<small className={dateTooEarly?'cis-field-error':undefined}>{startDate===rowStart?'A prestação '+String(selectedRow?.['Nº da Parcela']??'')+' começou em ':'O contrato começou em '}{dmy(startDate)}{dateTooEarly?': escolha esta data ou posterior.':'.'}</small>:null}</label>}
    {cash&&<>
     <label>Prestação<select value={order} disabled={!!proposal} onChange={e=>{resetPreview();setOrder(e.target.value);setRate(null);}}><option value="">Seleccione</option>
      {choices.map(row=><option key={String(row.Ordem)} value={String(row.Ordem)}>Prestação {row['Nº da Parcela']}{operation==='reforco'&&Number(row['Valor Pago']||0)>0?' · já pago '+money.format(Number(row['Valor Pago']))+' MT':''}</option>)}
     </select></label>
     <label>Montante (MT)<input inputMode="decimal" value={amount} onChange={e=>{resetPreview();setAmount(e.target.value);}}/>{proposal&&<small>Aprovado: até {money.format(Number(proposal.montante_aprovado??proposal.montante))} MT.</small>}</label>
     {operation==='reforco'&&<label>Taxa de juro (%)<input type="number" min="0" max="100" step="1" value={rate??String(preview?.taxa??'')} placeholder="Calculada ao digitar" disabled={!order||proposal?.taxa_aprovada!=null} onBlur={()=>{if(rate==='')setRate(null);}} onChange={e=>{resetPreview();setRate(e.target.value);}}/><small>Sugerida pela faixa do capital após o reforço e pelo prazo em vigor. Pode alterá-la antes de confirmar.</small></label>}
     <label>{operation==='reforco'?'Conta de origem':'Conta receptora'}<select value={account} onChange={e=>{setAccount(e.target.value);setRequestKey('');}}>
      <option value="">Seleccione uma conta activa</option>{accounts.filter(a=>a.status==='activa').map(a=><option value={a.id} key={a.id}>{a.code} · {a.name}</option>)}
     </select></label>
     <label>Referência<input value={reference} maxLength={60} onChange={e=>{setReference(e.target.value);setRequestKey('');}}/></label>
    </>}
    {operation==='abate'&&preview?.antecipado&&<label className="cis-check"><input type="checkbox" checked={early} onChange={e=>{setEarly(e.target.checked);setRequestKey('');}}/> Abate antecipado: o contrato tem {preview.dias_atraso??0} dia(s) de atraso (mínimo {preview.dias_minimos??90})</label>}
    <label>Motivo{operation==='abate'&&early?' (mín. 15 caracteres)':''}<input value={reason} maxLength={180} onChange={e=>setReason(e.target.value)}/></label>
   </div>
   {error&&<p role="alert">{error}</p>}
   {preview&&<div className="cis-collections-quote"><h4>Prévia da operação</h4><dl>
    <div><dt>{operation==='abate'?'Saldo a abater':operation==='anular_abate'?'Saldo que volta à carteira':'Montante da operação'}</dt><dd>{money.format(Number(preview.valor))} MT</dd></div>
    {preview.prestacoes!==undefined&&<div><dt>Prestações afectadas</dt><dd>{preview.prestacoes}</dd></div>}
    {preview.dias_atraso!==undefined&&<div><dt>Atraso máximo</dt><dd>{preview.dias_atraso} dia(s){preview.antecipado?' · abaixo do mínimo de '+(preview.dias_minimos??90):''}</dd></div>}
    {preview.capital!=null&&<div><dt>Capital após o reforço</dt><dd>{money.format(Number(preview.capital))} MT</dd></div>}
    {preview.juros!=null&&<div><dt>Valor dos juros</dt><dd>{money.format(Number(preview.juros))} MT</dd></div>}
    {preview.valor_a_pagar&&<div><dt>Valor da prestação</dt><dd>{money.format(Number(preview.valor_a_pagar))} MT</dd></div>}
    {preview.valor_pago&&Number(preview.valor_pago)>0&&<div><dt>Já pago (parcial)</dt><dd>{money.format(Number(preview.valor_pago))} MT</dd></div>}
    {preview.saldo_em_aberto&&Number(preview.valor_pago||0)>0&&<div><dt>Saldo em aberto após o reforço</dt><dd>{money.format(Number(preview.saldo_em_aberto))} MT</dd></div>}
    {preview.prazo&&<div><dt>Prazo em vigor</dt><dd>{preview.prazo}</dd></div>}
    {preview.vencimento&&<div><dt>Vencimento mantido</dt><dd>{preview.vencimento.split('-').reverse().join('/')}</dd></div>}
    {preview.taxa!==undefined&&<div><dt>Taxa de juro</dt><dd>{preview.taxa}%{preview.origem_taxa==='tabela'?' · Tabela de '+preview.periodo_referencia+' dias':preview.origem_taxa==='manual'?' · Taxa indicada':' · Taxa actual da prestação'}</dd></div>}
    {preview.saldo_apos_operacao&&<div><dt>Saldo recuperável após operação</dt><dd>{money.format(Number(preview.saldo_apos_operacao))} MT</dd></div>}
   </dl></div>}
   <button type="button" className="cis-collections-primary" disabled={saving||!preview||reason.trim().length<(operation==='abate'&&early?15:5)||(operation==='abate'&&!!preview?.antecipado&&!early)||(cash&&(!account||reference.trim().length<4))}
    onClick={()=>void submit()}>{saving?'A registar…':operation==='abate'?'Confirmar abate':operation==='reforco'?'Confirmar reforço':operation==='anular_abate'?'Anular o abate':'Registar recuperação'}</button>
   {!saving&&(()=>{const miss=[
     ...(cash&&!order?['a prestação']:[]),...(cash&&!(Number(normalAmount)>0)?['o montante']:[]),...(dateTooEarly?['uma data igual ou posterior ao início da prestação']:[]),
     ...(cash&&!account?['a conta']:[]),...(cash&&reference.trim().length<4?['a referência (mín. 4 caracteres)']:[]),
     ...(reason.trim().length<(operation==='abate'&&early?15:5)?['o motivo (mín. '+(operation==='abate'&&early?15:5)+' caracteres)']:[]),
     ...(operation==='abate'&&!!preview?.antecipado&&!early?['confirmar o abate antecipado']:[])];
    return miss.length?<small className="cis-credit-missing">Para confirmar, falta: {miss.join(', ')}.</small>:!preview&&!error?<small className="cis-credit-missing">A calcular a prévia…</small>:null;})()}
  </>}
  </fieldset>}
 </section>;
}
