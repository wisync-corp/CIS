import {rhRegistrationRequest,useRhRegistration} from './rh/registration';
import RhHolidayCalendar from './RhHolidayCalendar';
import {useEffect,useMemo,useState,type FormEvent,type ReactNode} from 'react';
import {Plus,Save,X,Clock,Banknote,Landmark,FileSignature,Palmtree,Building2,SlidersHorizontal,ShieldCheck,History,Pencil,Search} from 'lucide-react';
import {Badge,Empty,date} from './rh/ui';

const API=import.meta.env.VITE_API_URL||'/api';
type Audit={id:number;effective_from:string;reason:string;author:string};
type Scale={lower:string;upper:string|null;coefficient:string;d0:string|null;d1:string|null;d2:string|null;d3:string|null;d4:string|null};
type Def={label:string;area:string;type:'int'|'dec'|'enum'|'text';options:Record<string,string>|null;range:[number,number]|null;default:string|null;used:boolean};
type Current={valor:string|null;desde:string|null;ate:string|null;especificos:number;proxima:{valor:string;desde:string}|null};
type Data={catalogo:Record<string,Def>;vigentes:Record<string,Current>;tax_tables:(Audit&{scales:Scale[]})[]};
type Area='jornada'|'remuneracoes'|'impostos'|'contratos'|'ferias'|'departamentos'|'vigentes'|'permissoes'|'historico';
const AREAS:[Area,string,typeof Clock,string][]=[
 ['jornada','Jornada de trabalho',Clock,'Dias e horas de referência usados nos cálculos.'],
 ['remuneracoes','Remunerações e faltas',Banknote,'Base de remuneração, proporcionalidade, faltas e adicionais.'],
 ['impostos','IRPS e INSS',Landmark,'Taxas, bases, arredondamentos e a tabela de escalões de IRPS.'],
 ['contratos','Tipos de contrato',FileSignature,'Tipos de contrato existentes, colaboradores em cada um e regras de vigência.'],
 ['ferias','Férias e feriados',Palmtree,'Direito, gozo e aprovação de férias, e o calendário de feriados.'],
 ['departamentos','Departamentos',Building2,'Departamentos de cada balcão, usados na ficha do colaborador.'],
 ['vigentes','Parâmetros em vigor',SlidersHorizontal,'Consulte os valores que se aplicam a uma empresa, categoria ou colaborador numa data.'],
 ['permissoes','Permissões e aprovações',ShieldCheck,'Quem consulta, altera e aprova, e como uma alteração entra em vigor.'],
 ['historico','Histórico e auditoria',History,'Todas as alterações às definições, com o valor anterior, o novo e quem alterou.'],
];
const labels:Record<keyof Scale,string>={lower:'Limite inferior (MT)',upper:'Limite superior (MT)',coefficient:'Coeficiente decimal',d0:'0 dependentes',d1:'1 dependente',d2:'2 dependentes',d3:'3 dependentes',d4:'4 ou mais'};
const first:Scale={lower:'0.00',upper:null,coefficient:'',d0:'',d1:'',d2:'',d3:'',d4:''};
const SCOPES:Record<string,string>={global:'Geral',empresa:'Empresa',categoria:'Categoria',colaborador:'Colaborador'};
const todayIso=()=>new Intl.DateTimeFormat('sv-SE',{timeZone:'Africa/Maputo'}).format(new Date());
const show=(d:Def|undefined,v:string|null|undefined)=>v==null||v===''?null:d?.options?.[v]??(d?.type==='dec'&&/MT\)$/.test(d.label)?Number(v).toLocaleString('pt-MZ',{minimumFractionDigits:2,maximumFractionDigits:2})+' MT':v);
const headers=(token:string)=>({Authorization:'Bearer '+token,Accept:'application/json','Content-Type':'application/json'});
async function call<T>(token:string,path:string,init:RequestInit={}):Promise<T>{
 const r=await fetch(API+'/cis/rh/definicoes/'+path,{...init,headers:headers(token)});
 const body=await r.json().catch(()=>({}));
 if(!r.ok)throw new Error(Object.values(body.errors??{}).flat().join(' ')||body.message||'Não foi possível concluir o pedido.');
 return body as T;
}

export default function RhSettingsDesk({token}:{token:string}){
 const [data,setData]=useState<Data|null>(null),[area,setArea]=useState<Area>('jornada');
 const [error,setError]=useState(''),[notice,setNotice]=useState(''),[reload,setReload]=useState(0);
 useEffect(()=>{
  const c=new AbortController();
  fetch(API+'/cis/rh/definicoes',{signal:c.signal,headers:headers(token)})
   .then(async r=>{const body=await r.json();if(!r.ok)throw new Error(body.message||'Não foi possível carregar as definições.');return body as Data;})
   .then(setData).catch(e=>{if(!c.signal.aborted)setError(e.message);});
  return ()=>c.abort();
 },[token,reload]);
 const saved=(msg:string)=>{setNotice(msg);setError('');setReload(x=>x+1);};
 const meta=AREAS.find(a=>a[0]===area)!;
 const count=(a:Area)=>data?Object.values(data.catalogo).filter(d=>d.area===a).length:0;
 return <section className="cis-panel cis-proposals rh-settings">
  {error&&<p role="alert" className="cis-table-error">{error}</p>}
  {notice&&<p role="status" className="cis-msg-notice">{notice}</p>}
  {!data&&!error&&<p role="status">A carregar Definições de RH…</p>}
  {data&&<div className="rh-ficha-body">
   <nav className="rh-ficha-nav" aria-label="Áreas de configuração">
    <p className="rh-nav-caption">Áreas de configuração</p>
    {AREAS.map(([k,l,Icon])=><button key={k} type="button" aria-current={area===k?'page':undefined} className={area===k?'selected':''} onClick={()=>{setArea(k);setNotice('');}}>
     <Icon size={17} aria-hidden="true"/><span>{l}</span>{count(k)>0&&<em className="rh-tab-dot">{count(k)}</em>}</button>)}
   </nav>
   <div className="rh-ficha-panel">
    <div className="rh-panel-head"><div><h5>{meta[1]}</h5><small>{meta[3]}</small></div></div>
    {['jornada','remuneracoes','impostos','contratos','ferias'].includes(area)&&<ParamArea key={area} token={token} area={area} data={data} onSaved={saved}/>}
    {area==='impostos'&&<IrpsTables token={token} tables={data.tax_tables} onSaved={saved}/>}
    {area==='contratos'&&<ContractTypes token={token}/>}
    {area==='ferias'&&<section className="rh-sec"><div className="rh-sec-head"><strong>Calendário de feriados</strong><small>O calendário específico substitui o geral para o mesmo ano. Os feriados nele registados são excluídos dos dias de férias.</small></div><RhHolidayCalendar token={token}/><details className="rh-details"><summary>Referência legal sobre férias remuneradas</summary><p>A modalidade aplica-se aos anos de serviço iniciados durante a sua vigência. Os contratos a prazo superior a três meses e inferior a um ano mantêm o apuramento mensal.</p><ul><li>12 dias no primeiro ano de trabalho efectivo e 30 dias nos anos seguintes.</li><li>Nos contratos a prazo certo de mais de 3 meses e menos de um ano, um dia por mês de serviço efectivo.</li><li>As férias contam em dias de calendário, com exclusão dos feriados. As excepções por doença certificada exigem registo próprio.</li><li>A acumulação por acordo escrito está sujeita aos limites legais.</li></ul><p className="rh-note">Lei n.º 13/2023, artigos 107, 108, 110 e 111.</p></details></section>}
    {area==='departamentos'&&<section className="rh-sec"><RhDepartments token={token}/></section>}
    {area==='vigentes'&&<Resolver token={token} data={data}/>}
    {area==='permissoes'&&<Permissions/>}
    {area==='historico'&&<HistoryView token={token} key={reload}/>}
   </div>
  </div>}
 </section>;
}

/** Cartões dos parâmetros de uma área, com o valor geral em vigor e alteração por nova versão. */
function ParamArea({token,area,data,onSaved}:{token:string;area:string;data:Data;onSaved:(m:string)=>void}){
 const codes=Object.entries(data.catalogo).filter(([,d])=>d.area===area);
 const [editing,setEditing]=useState<string|null>(null);
 const used=codes.filter(([,d])=>d.used).length;
 if(!codes.length)return null;
 return <section className="rh-sec">
  <div className="rh-sec-head"><strong>Parâmetros</strong><small>{used} de {codes.length} já entram no cálculo da folha. Cada alteração cria uma versão com data de início e justificação; a anterior fica no histórico.</small></div>
  {editing&&<ParamForm key={editing} token={token} code={editing} def={data.catalogo[editing]} current={data.vigentes[editing]} onClose={()=>setEditing(null)}
   onSaved={()=>{setEditing(null);onSaved('Nova versão de «'+data.catalogo[editing].label+'» guardada.');}}/>}
  <div className="rh-param-grid">{codes.map(([code,d])=>{const c=data.vigentes[code];const v=show(d,c?.valor??d.default);
   return <article key={code} className={'rh-param'+(editing===code?' editing':'')}>
    <div className="rh-param-top"><span className="rh-param-label">{d.label}</span>
     <button type="button" className="rh-link" onClick={()=>setEditing(code)} disabled={!!editing&&editing!==code}><Pencil size={13}/> Alterar</button></div>
    <strong className={v?'':'muted'}>{v??(d.default!=null?'Por definir · sugerido: '+show(d,d.default):'Por definir')}</strong>
    <small>{c?.desde?'Em vigor desde '+date(c.desde)+(c.ate?' até '+date(c.ate):''):'Sem versão geral registada'}</small>
    <div className="rh-param-tags">
     {d.used?<Badge tone="ok">Usado na folha</Badge>:<Badge tone="neutral" title="Guardado e versionado; ainda não altera o cálculo da folha.">Registado</Badge>}
     {!!c?.especificos&&<Badge tone="info">{c.especificos} específico(s)</Badge>}
     {c?.proxima&&<Badge tone="warn">{show(d,c.proxima.valor)} a partir de {date(c.proxima.desde)}</Badge>}
    </div>
   </article>;})}</div>
 </section>;
}

function ParamForm({token,code,def,current,onClose,onSaved}:{token:string;code:string;def:Def;current?:Current;onClose:()=>void;onSaved:()=>void}){
 const [f,setF]=useState({scope:'global',company:'',category:'',employee_code:'',value:current?.valor??def.default??'',effective_from:todayIso(),effective_to:'',reason:''});
 const [busy,setBusy]=useState(false),[error,setError]=useState('');
 const set=(k:keyof typeof f,v:string)=>setF(x=>({...x,[k]:v}));
 async function save(e:FormEvent){
  e.preventDefault();if(busy)return;setBusy(true);setError('');
  try{await call(token,'parametros',{method:'POST',body:JSON.stringify({...f,code,effective_to:f.effective_to||null})});onSaved();}
  catch(err){setError((err as Error).message);}finally{setBusy(false);}
 }
 const input=(k:keyof typeof f,label:string,type='text',required=true,extra?:ReactNode)=><div className="rh-field"><label>{label}{required&&<b className="rh-req"> *</b>}</label>
  <input type={type} required={required} value={f[k]} onChange={e=>set(k,e.target.value)}/>{extra}</div>;
 return <form className="rh-param-form" onSubmit={e=>void save(e)}>
  <div className="rh-form-head"><h4>Nova versão · {def.label}</h4><button type="button" className="cis-edit-action" onClick={onClose}><X size={14}/> Fechar</button></div>
  <div className="rh-grid">
   <div className="rh-field"><label>Novo valor<b className="rh-req"> *</b></label>
    {def.type==='enum'?<select required value={f.value} onChange={e=>set('value',e.target.value)}><option value="">Seleccione</option>{Object.entries(def.options??{}).map(([k,l])=><option key={k} value={k}>{l}</option>)}</select>
     :<input required type={def.type==='text'?'text':'number'} inputMode={def.type==='text'?undefined:'decimal'} min={def.range?.[0]} max={def.range?.[1]} step={def.type==='int'?1:'any'} value={f.value} onChange={e=>set('value',e.target.value)}/>}
    {def.range&&<small className="rh-field-note">Entre {def.range[0]} e {def.range[1]}{def.type==='int'?' (inteiro)':''}</small>}
   </div>
   <div className="rh-field"><label>Âmbito</label><select value={f.scope} onChange={e=>setF(x=>({...x,scope:e.target.value,company:'',category:'',employee_code:''}))}>
    {Object.entries(SCOPES).filter(([key])=>code!=='FERIAS_MODO_AQUISICAO'||key==='global').map(([k,l])=><option key={k} value={k}>{l}</option>)}</select><small className="rh-field-note">Colaborador › Categoria › Empresa › Geral</small></div>
   {f.scope!=='global'&&input('company','Empresa')}
   {f.scope==='categoria'&&input('category','Categoria')}
   {f.scope==='colaborador'&&input('employee_code','Código do colaborador')}
   {input('effective_from','Em vigor desde','date')}
   {input('effective_to','Até (opcional)','date',false)}
   <div className="rh-field span-2"><label>Justificação<b className="rh-req"> *</b></label><input required maxLength={255} value={f.reason} placeholder="Porque muda este valor?" onChange={e=>set('reason',e.target.value)}/></div>
  </div>
  {current?.valor&&<p className="rh-note">Valor geral actual: <b>{show(def,current.valor)}</b>{current.desde?' desde '+date(current.desde):''}.</p>}
  {error&&<p role="alert" className="cis-table-error">{error}</p>}
  <div className="cis-prop-actions"><button type="submit" className="rh-primary" disabled={busy}><Save size={15}/> {busy?'A guardar…':'Guardar versão'}</button></div>
 </form>;
}

// Lei n.º 11/2025, artigo 65-A, em vigor desde 1 de Janeiro de 2026.
const irps2026:Scale[]=[
 ["0","20249.99","0",null,null,null,null,null],
 ["20250","20749.99","0.10","0",null,null,null,null],
 ["20750","20999.99","0.10","50","0",null,null,null],
 ["21000","21249.99","0.10","75","25","0",null,null],
 ["21250","21749.99","0.10","100","50","25","0",null],
 ["21750","22249.99","0.10","150","100","75","50","0"],
 ["22250","32749.99","0.15","200","150","125","100","50"],
 ["32750","60749.99","0.20","1775","1725","1700","1675","1625"],
 ["60750","144749.99","0.25","7375","7325","7300","7275","7225"],
 ["144750",null,"0.32","28375","28325","28300","28275","28225"],
].map(([lower,upper,coefficient,d0,d1,d2,d3,d4])=>({lower:lower!,upper,coefficient:coefficient!,d0,d1,d2,d3,d4}));

function IrpsTables({token,tables,onSaved}:{token:string;tables:Data['tax_tables'];onSaved:(m:string)=>void}){
 const [adding,setAdding]=useState(false),[taxDate,setTaxDate]=useState(''),[reason,setReason]=useState(''),[scales,setScales]=useState<Scale[]>([first]);
 const [busy,setBusy]=useState(false),[error,setError]=useState('');
 const today=todayIso();
 const has2026=tables.some(t=>t.effective_from==='2026-01-01');
 function loadOfficial(){
  setTaxDate('2026-01-01');
  setReason('Tabela de retenção mensal de IRPS · Lei n.º 11/2025, artigo 65-A.');
  setScales(irps2026);
  setError('');
  setAdding(true);
 }
 async function save(e:FormEvent){
  e.preventDefault();setBusy(true);setError('');
  try{await call(token,'irps',{method:'POST',body:JSON.stringify({effective_from:taxDate,reason,scales:scales.map(row=>Object.fromEntries(Object.entries(row).map(([key,value])=>[key,value===''?null:value])))})});setAdding(false);onSaved('Tabela de IRPS guardada.');}
  catch(err){setError((err as Error).message);}finally{setBusy(false);}
 }
 return <section className="rh-sec">
  <div className="rh-sec-head rh-sec-head-action"><div><strong>Tabela de escalões de IRPS</strong><small>Cada tabela vale a partir da sua data; a folha usa a tabela em vigor na data do período.</small></div>
   {!adding?<div className="cis-prop-actions">
    <button type="button" className="rh-primary" disabled={has2026} onClick={loadOfficial}>Carregar tabela oficial de 2026</button>
    <button type="button" className="cis-edit-action" onClick={()=>{setTaxDate('');setReason('');setScales([first]);setError('');setAdding(true);}}><Plus size={15}/> Nova tabela de IRPS</button>
   </div>:<button type="button" className="cis-edit-action" onClick={()=>setAdding(false)}><X size={14}/> Fechar</button>}</div>
  {adding&&<form className="rh-param-form" onSubmit={e=>void save(e)}>
   <p className="rh-note">O limite inferior de cada escalão começa um cêntimo acima do anterior. Deixe em branco o limite superior do último escalão. Nas colunas de dependentes, um campo vazio indica isenção nesse escalão e zero aplica apenas o coeficiente.</p>
   <div className="rh-grid">
    <div className="rh-field"><label>Em vigor desde<b className="rh-req"> *</b></label><input type="date" required value={taxDate} onChange={e=>setTaxDate(e.target.value)}/></div>
    <div className="rh-field span-2"><label>Justificação<b className="rh-req"> *</b></label><input required maxLength={255} value={reason} onChange={e=>setReason(e.target.value)}/></div>
   </div>
   <div className="cis-table-scroll" style={{marginTop:12}}><table className="rh-table rh-scale"><thead><tr><th>#</th>{Object.values(labels).map(l=><th key={l}>{l}</th>)}<th></th></tr></thead><tbody>
    {scales.map((row,i)=><tr key={i}><td>{i+1}</td>{(Object.keys(labels) as (keyof Scale)[]).map(key=><td key={key}><input aria-label={labels[key]+' do escalão '+(i+1)} type="number" min="0" step={key==='coefficient'?'0.00000001':'0.01'} required={key==='lower'||key==='coefficient'||(key==='upper'&&i<scales.length-1)}
     value={row[key]??''} onChange={e=>setScales(scales.map((r,j)=>j===i?{...r,[key]:e.target.value||null}:r))}/></td>)}
     <td>{scales.length>1&&<button type="button" className="cis-edit-action" aria-label={'Remover escalão '+(i+1)} onClick={()=>setScales(scales.filter((_,j)=>i!==j))}><X size={14}/></button>}</td></tr>)}
   </tbody></table></div>
   {error&&<p role="alert" className="cis-table-error">{error}</p>}
   <div className="cis-prop-actions" style={{marginTop:12}}><button type="button" className="cis-edit-action" disabled={scales.length>=100} onClick={()=>setScales([...scales,{...first,lower:scales[scales.length-1]?.upper?((Math.round(Number(scales[scales.length-1].upper)*100)+1)/100).toFixed(2):''}])}><Plus size={15}/> Adicionar escalão</button>
    <button type="submit" className="rh-primary" disabled={busy}><Save size={15}/> Guardar tabela</button></div>
  </form>}
  {tables.length===0?<Empty title="Sem tabelas de IRPS guardadas."/>:tables.map((t,k)=><details key={t.id} className="rh-card rh-details" open={k===0}><summary><strong>Tabela de {date(t.effective_from)}</strong> {k===0&&t.effective_from<=today?<Badge tone="ok">Em vigor</Badge>:t.effective_from>today?<Badge tone="info">Agendada</Badge>:null} <span className="rh-note" style={{display:'inline'}}>· {t.author} · {t.scales.length} escalão(ões)</span></summary>
   <p className="rh-note">{t.reason}</p><div className="cis-table-scroll"><table className="rh-table"><thead><tr>{Object.values(labels).map(label=><th key={label} className="num">{label}</th>)}</tr></thead>
    <tbody>{t.scales.map((row,i)=><tr key={i}>{(Object.keys(labels) as (keyof Scale)[]).map(k=><td key={k} className="num">{row[k]??(k==='upper'?'Sem limite':'Isento')}</td>)}</tr>)}</tbody></table></div>
  </details>)}
 </section>;
}

type CType={id:number|null;nome:string;duracao:string|null;regime:string|null;periodo_experimental:number|null;activo:boolean;motivo:string|null;autor:string|null;activos:number;inactivos:number;origem:'definicoes'|'ficha'};
function ContractTypes({token}:{token:string}){
 const [d,setD]=useState<{tipos:CType[];colaboradores_activos:number;activos_sem_tipo:number;duracoes:string[]}|null>(null);
 const [error,setError]=useState(''),[rev,setRev]=useState(0),[adding,setAdding]=useState(false),[busy,setBusy]=useState(false);
 const [f,setF]=useState({nome:'',duracao:'Prazo indeterminado',regime:'Mensal',periodo_experimental:'',motivo:''});
 const [toggle,setToggle]=useState<{t:CType;motivo:string}|null>(null);
 useEffect(()=>{call<typeof d>(token,'tipos-contrato').then(setD).catch(e=>setError(e.message));},[token,rev]);
 async function create(e:FormEvent){
  e.preventDefault();setBusy(true);setError('');
  try{await call(token,'tipos-contrato',{method:'POST',body:JSON.stringify({...f,periodo_experimental:f.periodo_experimental===''?null:Number(f.periodo_experimental)})});
   setAdding(false);setF({nome:'',duracao:'Prazo indeterminado',regime:'Mensal',periodo_experimental:'',motivo:''});setRev(x=>x+1);}
  catch(err){setError((err as Error).message);}finally{setBusy(false);}
 }
 async function changeState(e:FormEvent){
  e.preventDefault();if(!toggle?.t.id)return;setBusy(true);setError('');
  try{await call(token,'tipos-contrato/'+toggle.t.id,{method:'PATCH',body:JSON.stringify({activo:!toggle.t.activo,motivo:toggle.motivo})});setToggle(null);setRev(x=>x+1);}
  catch(err){setError((err as Error).message);}finally{setBusy(false);}
 }
 const total=d?.tipos.length??0;
 return <section className="rh-sec">
  <div className="rh-sec-head rh-sec-head-action"><div><strong>Tipos de contrato</strong><small>Os tipos activos aparecem na ficha do colaborador (Dados profissionais › Tipo de contrato).</small></div>
   {!adding?<button type="button" className="rh-primary" onClick={()=>setAdding(true)}><Plus size={15}/> Novo tipo de contrato</button>:<button type="button" className="cis-edit-action" onClick={()=>setAdding(false)}><X size={14}/> Fechar</button>}</div>
  {d&&<div className="rh-summary">
   <div className="rh-summary-item"><FileSignature size={18}/><div><b>{total}</b><span>Tipos de contrato</span><small>{d.tipos.filter(t=>t.origem==='ficha').length} só nas fichas</small></div></div>
   <div className="rh-summary-item"><ShieldCheck size={18}/><div><b>{d.colaboradores_activos}</b><span>Activos</span><small>colaboradores no cadastro</small></div></div>
   <div className="rh-summary-item"><X size={18}/><div><b>{d.activos_sem_tipo}</b><span>Activos sem tipo</span><small>ficha por completar</small></div></div>
  </div>}
  {adding&&<form className="rh-param-form" onSubmit={e=>void create(e)}>
   <div className="rh-grid">
    <div className="rh-field"><label>Designação<b className="rh-req"> *</b></label><input required maxLength={60} placeholder="Ex.: Prazo certo — 12 meses" value={f.nome} onChange={e=>setF({...f,nome:e.target.value})}/></div>
    <div className="rh-field"><label>Duração</label><select value={f.duracao} onChange={e=>setF({...f,duracao:e.target.value})}>{(d?.duracoes??[]).map(x=><option key={x}>{x}</option>)}</select></div>
    <div className="rh-field"><label>Regime de pagamento habitual</label><select value={f.regime} onChange={e=>setF({...f,regime:e.target.value})}><option>Mensal</option><option>Diário</option><option>Hora</option></select></div>
    <div className="rh-field"><label>Período experimental (dias)</label><input type="number" min="0" max="180" step="1" placeholder="Opcional" value={f.periodo_experimental} onChange={e=>setF({...f,periodo_experimental:e.target.value})}/></div>
    <div className="rh-field span-2"><label>Justificação<b className="rh-req"> *</b></label><input required minLength={3} maxLength={255} value={f.motivo} onChange={e=>setF({...f,motivo:e.target.value})}/></div>
   </div>
   <div className="cis-prop-actions"><button type="submit" className="rh-primary" disabled={busy}><Save size={15}/> Guardar tipo</button></div>
  </form>}
  {toggle&&<form className="rh-param-form" onSubmit={e=>void changeState(e)}>
   <div className="rh-form-head"><h4>{toggle.t.activo?'Desactivar':'Reactivar'} «{toggle.t.nome}»</h4><button type="button" className="cis-edit-action" onClick={()=>setToggle(null)}><X size={14}/> Fechar</button></div>
   <p className="rh-note">{toggle.t.activo?'Deixa de aparecer na ficha; os colaboradores que já o têm mantêm-no.':'Volta a aparecer na ficha do colaborador.'}</p>
   <div className="rh-grid"><div className="rh-field span-2"><label>Justificação<b className="rh-req"> *</b></label><input required minLength={3} maxLength={255} value={toggle.motivo} onChange={e=>setToggle({...toggle,motivo:e.target.value})}/></div></div>
   <div className="cis-prop-actions"><button type="submit" className="rh-primary" disabled={busy}>Confirmar</button></div>
  </form>}
  {error&&<p role="alert" className="cis-table-error">{error}</p>}
  {!d&&!error&&<p role="status">A contar os tipos de contrato…</p>}
  {d&&(d.tipos.length===0?<Empty title="Ainda não há tipos de contrato." text="Crie o primeiro com «Novo tipo de contrato»."/>
   :<div className="cis-table-scroll"><table className="rh-table rh-cards"><thead><tr><th>Tipo de contrato</th><th>Condições</th><th className="num">Colaboradores</th><th>Estado</th></tr></thead>
    <tbody>{d.tipos.map(t=><tr key={(t.id??'f')+t.nome} className={t.activo?'':'rh-row-off'}><td><strong>{t.nome}</strong>{t.motivo&&<span className="rh-note">{t.motivo}</span>}</td>
     <td data-label="Condições"><div className="rh-cell2"><span>{t.duracao??'Por registar'}</span><small>{t.regime?'Regime '+t.regime.toLowerCase():'—'}{t.periodo_experimental!=null?' · '+t.periodo_experimental+' dias de experiência':''}</small></div></td>
     <td data-label="Colaboradores" className="num"><div className="rh-cell2" style={{alignItems:'flex-end'}}><span><b>{t.activos}</b> activos</span><small>{t.inactivos} inactivo(s)</small></div></td>
     <td data-label="Estado"><div className="rh-cell2">{t.origem==='ficha'?<Badge tone="warn" title="Escrito nas fichas mas não registado nas Definições">Só nas fichas</Badge>:t.activo?<Badge tone="ok">Activo</Badge>:<Badge tone="neutral">Desactivado</Badge>}
     {t.id!=null?<button type="button" className="rh-link" onClick={()=>setToggle({t,motivo:''})}>{t.activo?'Desactivar':'Reactivar'}</button>
      :<button type="button" className="rh-link" onClick={()=>{setF({...f,nome:t.nome,motivo:'Registar tipo já usado nas fichas'});setAdding(true);}}>Registar</button>}</div></td></tr>)}</tbody></table></div>)}
  <div className="rh-rules"><strong>Regras de vigência dos contratos</strong><ul>
   <li>As vigências de contratos e adendas do mesmo colaborador não se podem sobrepor (validação obrigatória).</li>
   <li>Não há aplicação retroactiva em meses de folha já finalizados.</li>
   <li>Contratos e adendas só entram na folha depois de aprovados.</li></ul></div>
 </section>;
}

function Resolver({token,data}:{token:string;data:Data}){
 const [q,setQ]=useState({date:todayIso(),company:'',category:'',employee_code:''});
 const [r,setR]=useState<{parametros:{Codigo_Parametro:string;Valor:string;Nivel_Aplicacao:string;Empresa:string;Categoria:string;Codigo_Colaborador:string;Vigencia_Inicio:string;Versao:number}[];tabelaIRPS:string|null;escaloes:unknown[]}|null>(null);
 const [error,setError]=useState(''),[busy,setBusy]=useState(false);
 async function run(e?:FormEvent){
  e?.preventDefault();setBusy(true);setError('');
  try{setR(await call(token,'vigentes?'+new URLSearchParams(Object.entries(q).filter(([,v])=>v!==''))));}
  catch(err){setError((err as Error).message);}finally{setBusy(false);}
 }
 useEffect(()=>{void run();},[]); // eslint-disable-line react-hooks/exhaustive-deps
 const rank:Record<string,number>={global:0,empresa:1,categoria:2,colaborador:3};
 const resolved=useMemo(()=>{const m=new Map<string,NonNullable<typeof r>['parametros'][number]>();
  for(const p of r?.parametros??[]){const o=m.get(p.Codigo_Parametro);if(!o||rank[p.Nivel_Aplicacao]>rank[o.Nivel_Aplicacao])m.set(p.Codigo_Parametro,p);}return m;},[r]); // eslint-disable-line react-hooks/exhaustive-deps
 const set=(k:keyof typeof q,v:string)=>setQ(x=>({...x,[k]:v}));
 return <section className="rh-sec">
  <form className="rh-param-form" onSubmit={e=>void run(e)}>
   <div className="rh-grid">
    <div className="rh-field"><label>Data de referência</label><input type="date" required value={q.date} onChange={e=>set('date',e.target.value)}/></div>
    <div className="rh-field"><label>Empresa</label><input value={q.company} placeholder="Todas (só geral)" onChange={e=>set('company',e.target.value)}/></div>
    <div className="rh-field"><label>Categoria</label><input value={q.category} disabled={!q.company} onChange={e=>set('category',e.target.value)}/></div>
    <div className="rh-field"><label>Código do colaborador</label><input value={q.employee_code} disabled={!q.company} onChange={e=>set('employee_code',e.target.value)}/></div>
   </div>
   <div className="cis-prop-actions"><button type="submit" className="rh-primary" disabled={busy}><Search size={15}/> Ver parâmetros em vigor</button></div>
  </form>
  {error&&<p role="alert" className="cis-table-error">{error}</p>}
  {r&&<>
   <p className="rh-note">Tabela de IRPS aplicada: <b>{r.tabelaIRPS?r.tabelaIRPS+' ('+r.escaloes.length+' escalões)':'nenhuma em vigor nesta data'}</b>.</p>
   <div className="cis-table-scroll"><table className="rh-table rh-cards"><thead><tr><th>Parâmetro</th><th>Valor aplicado</th><th>Origem</th></tr></thead>
    <tbody>{Object.entries(data.catalogo).map(([code,d])=>{const p=resolved.get(code);return <tr key={code}><td><strong>{d.label}</strong><span className="rh-note">{AREAS.find(a=>a[0]===d.area)?.[1]}{d.used?' · usado na folha':' · registado'}</span></td>
     <td data-label="Valor aplicado">{p?<strong>{show(d,p.Valor)}</strong>:<span className="muted">Sem valor</span>}</td>
     <td data-label="Origem">{p?<div className="rh-cell2"><span>{SCOPES[p.Nivel_Aplicacao]+([p.Empresa,p.Categoria,p.Codigo_Colaborador].filter(Boolean).length?' · '+[p.Empresa,p.Categoria,p.Codigo_Colaborador].filter(Boolean).join(' · '):'')}</span><small>desde {date(p.Vigencia_Inicio)}</small></div>:'—'}</td>
</tr>;})}</tbody></table></div>
  </>}
 </section>;
}

function Permissions(){
 const rows:[string,string,string,string][]=[
  ['Administrador','Sim','Sim','Sim'],
  ['Utilizador com «Definições da empresa»','Sim','Sim','Não'],
  ['Utilizador com «Gerir utilizadores»','Sim','Não','Sim'],
  ['Restantes perfis','Não','Não','Não'],
 ];
 return <>
  <section className="rh-sec"><div className="rh-sec-head"><strong>Utilizadores e permissões</strong><small>Aprovar = decidir contratos, adendas e férias. As permissões vêm das funções dos utilizadores do CIS (Definições › Utilizadores). O servidor confirma-as em cada pedido.</small></div>
   <div className="cis-table-scroll"><table className="rh-table rh-cards"><thead><tr><th>Perfil</th><th>Consultar RH</th><th>Alterar definições</th><th>Aprovar</th></tr></thead>
    <tbody>{rows.map(r=><tr key={r[0]}><td><strong>{r[0]}</strong></td><td data-label="Consultar RH">{r[1]}</td><td data-label="Alterar definições">{r[2]}</td><td data-label="Aprovar">{r[3]}</td></tr>)}</tbody></table></div></section>
  <section className="rh-sec"><div className="rh-sec-head"><strong>Aprovações</strong><small>Como uma alteração entra em vigor.</small></div>
   <ol className="rh-flow"><li><b>Registo</b><small>Com justificação e data de início</small></li><li><b>Pendente</b><small>Contratos, adendas e férias aguardam decisão</small></li><li><b>Aprovado</b><small>Por quem gere utilizadores</small></li><li><b>Em vigor</b><small>A partir da data indicada</small></li></ol>
   <div className="rh-rules"><strong>Regras gerais</strong><ul>
    <li>Moeda de referência: <b>MZN</b>.</li>
    <li>Herança dos parâmetros: Geral → Empresa → Categoria → Colaborador (o mais específico prevalece).</li>
    <li>Cada alteração a um parâmetro cria uma versão nova com data de início e justificação; nada é apagado.</li>
    <li>Parâmetros e tabelas de IRPS entram em vigor na data indicada; uma data futura fica agendada.</li></ul></div></section>
 </>;
}

type Hist={data:string;tipo:string;item:string;ambito:string;anterior:string|null;novo:string;vigencia:string|null;estado:'em_vigor'|'agendado'|'terminado';utilizador:string;motivo:string};
function HistoryView({token}:{token:string}){
 const [rows,setRows]=useState<Hist[]|null>(null),[error,setError]=useState(''),[tipo,setTipo]=useState('todos'),[q,setQ]=useState(''),[page,setPage]=useState(1);
 useEffect(()=>{call<{historico:Hist[]}>(token,'historico').then(r=>setRows(r.historico)).catch(e=>setError(e.message));},[token]);
 const tipos=[...new Set((rows??[]).map(r=>r.tipo))];
 const shown=(rows??[]).filter(r=>(tipo==='todos'||r.tipo===tipo)&&(!q.trim()||(r.item+' '+r.utilizador+' '+r.motivo+' '+r.ambito).toLowerCase().includes(q.trim().toLowerCase())));
 const per=25,last=Math.max(1,Math.ceil(shown.length/per)),slice=shown.slice((page-1)*per,page*per);
 const when=(v:string)=>v?date(v.slice(0,10))+' '+v.slice(11,16):'—';
 return <section className="rh-sec">
  <div className="rh-toolbar" style={{margin:0}}>
   <div className="rh-search" style={{flex:'1 1 320px'}}><input type="search" placeholder="Pesquisar por parâmetro, utilizador ou justificação" value={q} onChange={e=>{setQ(e.target.value);setPage(1);}}/></div>
   <div className="rh-chips">{['todos',...tipos].map(t=><button key={t} type="button" className="rh-chip" aria-pressed={tipo===t} onClick={()=>{setTipo(t);setPage(1);}}>{t==='todos'?'Todos':t}<span>{t==='todos'?rows?.length??0:(rows??[]).filter(r=>r.tipo===t).length}</span></button>)}</div>
  </div>
  {error&&<p role="alert" className="cis-table-error">{error}</p>}
  {!rows&&!error&&<p role="status">A carregar o histórico…</p>}
  {rows&&(shown.length===0?<Empty title="Sem alterações registadas."/>:<div className="cis-table-scroll"><table className="rh-table rh-cards"><thead><tr><th>Data</th><th>Alteração</th><th>Anterior</th><th>Novo</th><th>Vigência</th></tr></thead>
   <tbody>{slice.map((r,i)=><tr key={i}><td className="nowrap"><div className="rh-cell2"><span>{when(r.data)}</span><small>{r.utilizador}</small></div></td><td data-label="Alteração"><strong>{r.item}</strong><span className="rh-note">{r.tipo} · {r.ambito}{r.motivo?' — '+r.motivo:''}</span></td>
    <td data-label="Anterior">{r.anterior??<span className="muted">—</span>}</td><td data-label="Novo"><strong>{r.novo}</strong></td>
    <td data-label="Vigência" className="nowrap"><div className="rh-cell2"><span>{r.vigencia?r.vigencia.split(' a ').map(v=>/^\d{4}-\d{2}-\d{2}$/.test(v)?date(v):v).join(' a '):'—'}</span>
     {r.estado==='agendado'?<Badge tone="info">Agendado</Badge>:r.estado==='terminado'?<Badge tone="neutral">Terminado</Badge>:<Badge tone="ok">Em vigor</Badge>}</div></td></tr>)}</tbody></table></div>)}
  {last>1&&<nav className="rh-pager"><button type="button" disabled={page<=1} onClick={()=>setPage(page-1)}>Anterior</button><span>Página {page} de {last}</span><button type="button" disabled={page>=last} onClick={()=>setPage(page+1)}>Seguinte</button></nav>}
 </section>;
}

function RhDepartments({token}:{token:string}){
 const {options,optionsError,refresh}=useRhRegistration(token);
 const [branch,setBranch]=useState(''),[name,setName]=useState('');
 const [busy,setBusy]=useState(false),[error,setError]=useState(''),[notice,setNotice]=useState('');
 const departments=options?.departments.filter(d=>String(d.branch_id)===branch)??[];
 async function save(e:FormEvent){
  e.preventDefault();
  if(busy||!branch||!name.trim())return;
  setBusy(true);setError('');setNotice('');
  try{
   await rhRegistrationRequest(token,'departamentos',{method:'POST',body:JSON.stringify({branch_id:Number(branch),name:name.trim()})});
   setName('');setNotice('Departamento cadastrado.');refresh();
  }catch(err){setError((err as Error).message);}finally{setBusy(false);}
 }
 return <>
  {(error||optionsError)&&<p role="alert" className="cis-table-error">{error||optionsError}</p>}
  {notice&&<p role="status">{notice}</p>}
  {!options&&!optionsError&&<p role="status">A carregar os balcões…</p>}
  {options?.branches.length===0&&<p>Cadastre primeiro um balcão activo em Definições › Agências.</p>}
  {!!options?.branches.length&&<form className="rh-param-form" onSubmit={e=>void save(e)}>
   <div className="rh-grid">
    <div className="rh-field"><label>Balcão</label><select required value={branch} disabled={busy} onChange={e=>{setBranch(e.target.value);setError('');setNotice('');}}>
     <option value="">Seleccione um balcão</option>{options.branches.map(b=><option key={b.id} value={b.id}>{b.nome}</option>)}
    </select></div>
    <div className="rh-field"><label>Novo departamento</label><input required maxLength={120} value={name} disabled={busy||!branch} onChange={e=>setName(e.target.value)}/></div>
   </div>
   <div className="cis-prop-actions"><button className="rh-primary" disabled={busy||!branch||!name.trim()}><Plus size={16}/> Adicionar departamento</button></div>
  </form>}
  {branch&&(departments.length?<ul className="rh-dept-list">{departments.map(d=><li key={d.id}><Building2 size={15}/> {d.name}</li>)}</ul>:<p className="rh-note">Este balcão ainda não tem departamentos cadastrados.</p>)}
 </>;
}
