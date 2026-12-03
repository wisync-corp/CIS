import {useEffect,useMemo,useState,type FormEvent,type ReactNode} from 'react';
import {ArrowLeft,Save,User,IdCard,Phone,Landmark,Briefcase,FileSignature,CheckCircle2,AlertCircle} from 'lucide-react';
import {useRhRegistration} from './rh/registration';
import {Badge,date,money} from './rh/ui';
const API=import.meta.env.VITE_API_URL||'/api';

// Campos da ficha. Os que começam por «@» são os dados base do colaborador (tabela principal);
// os restantes ficam no perfil cifrado. «select» só aceita a lista; «combo» sugere a lista mas aceita outro valor.
type Kind='text'|'date'|'select'|'combo'|'email'|'phone'|'nuit'|'money'|'integer';
type F={k:string;label:string;type?:Kind;max?:number;opts?:string[];span?:2|3;hint?:string;required?:boolean};
type Section={title:string;text:string;fields:F[]};
type Tab={label:string;icon:typeof User;sections:Section[]};
const DISTRICTS=['KaMpfumo','Nlhamankulu','KaMaxakeni','KaMavota','KaMubukwana','KaTembe','KaNyaka','Matola','Boane','Marracuene','Namaacha','Moamba','Manhiça','Magude','Matutuíne','Xai-Xai','Inhambane','Beira','Chimoio','Tete','Quelimane','Nampula','Pemba','Lichinga'];
const BANKS=['BCI','Millennium bim','Standard Bank','Absa','Moza Banco','FNB','Nedbank','Ecobank','Access Bank','First Capital Bank','UBA','Letshego','Socremo','Banco Mais','Société Générale'];
const TABS:Tab[]=[
 {label:'Dados pessoais',icon:User,sections:[
  {title:'Identificação',text:'Nome como consta no documento de identificação.',fields:[
   {k:'@name',label:'Nome completo',span:2,required:true},{k:'short_name',label:'Nome abreviado',max:60},
   {k:'sex',label:'Sexo',type:'select',opts:['Masculino','Feminino']},{k:'birth',label:'Data de nascimento',type:'date'},
   {k:'civil',label:'Estado civil',type:'select',opts:['Solteiro(a)','Casado(a)','União de facto','Divorciado(a)','Viúvo(a)']}]},
  {title:'Origem e agregado',text:'Usado no IRPS (dependentes) e nos relatórios.',fields:[
   {k:'nationality',label:'Nacionalidade',type:'combo',opts:['Moçambicana','Sul-africana','Zimbabueana','Malawiana','Tanzaniana','Portuguesa']},
   {k:'birthplace',label:'Naturalidade',max:80},{k:'dependents',label:'Dependentes',type:'integer',hint:'N.º de dependentes a cargo'}]},
 ]},
 {label:'Documentos',icon:IdCard,sections:[
  {title:'Documento de identificação',text:'Receba um aviso antes de o documento expirar.',fields:[
   {k:'document_type',label:'Tipo de documento',type:'select',opts:['Bilhete de Identidade','Passaporte','DIRE','Cartão de eleitor','Carta de condução']},
   {k:'document_number',label:'N.º do documento',max:30},{k:'issue_place',label:'Local de emissão',max:80},
   {k:'issued',label:'Data de emissão',type:'date'},{k:'expiry',label:'Validade',type:'date'}]},
  {title:'Fiscal e segurança social',text:'Necessários para a folha salarial e as guias do INSS.',fields:[
   {k:'nuit',label:'NUIT',type:'nuit',hint:'9 dígitos'},{k:'inss',label:'N.º de beneficiário INSS',max:30}]},
 ]},
 {label:'Contactos',icon:Phone,sections:[
  {title:'Contacto',text:'Para avisos de RH e recibos de vencimento.',fields:[
   {k:'phone',label:'Telemóvel',type:'phone',hint:'Ex.: +258 84 123 4567'},{k:'email',label:'E-mail',type:'email',span:2}]},
  {title:'Residência',text:'Morada actual do colaborador.',fields:[
   {k:'locality',label:'Localidade / bairro',max:120,span:2},{k:'district',label:'Distrito',type:'combo',opts:DISTRICTS},{k:'postal',label:'Código postal',max:20}]},
 ]},
 {label:'Dados bancários',icon:Landmark,sections:[
  {title:'Conta do colaborador',text:'Conta onde é pago o salário.',fields:[
   {k:'bank',label:'Banco',type:'combo',opts:BANKS},{k:'bank_code',label:'Código do banco',max:20},
   {k:'account',label:'NIB / n.º de conta',max:40,hint:'NIB de 21 dígitos ou n.º de conta'}]},
  {title:'Dados da empresa',text:'Conta de origem e estabelecimento na transferência.',fields:[
   {k:'company_account',label:'Conta da empresa',max:40},{k:'establishment',label:'Código do estabelecimento',max:20}]},
 ]},
 {label:'Dados profissionais',icon:Briefcase,sections:[
  {title:'Saldo de abertura de férias',text:'Registe o total disponível no fim da data de corte, incluindo os dias já adquiridos e os transitados. Use zero quando o saldo validado for zero.',fields:[
   {k:'leave_opening_date',label:'Data de corte',type:'date'},
   {k:'leave_opening_days',label:'Dias disponíveis',type:'integer'},
   {k:'leave_opening_reason',label:'Justificação',max:255},
  ]},
  {title:'Vínculo',text:'O código é atribuído automaticamente ao guardar; o balcão é um dos balcões activos do CIS.',fields:[
   {k:'@code',label:'Código'},{k:'@branch_id',label:'Balcão',type:'select',required:true},{k:'@admission',label:'Data de admissão',type:'date',required:true},
   {k:'@status',label:'Estado',type:'select',opts:['activo','inactivo']},{k:'contract_type',label:'Tipo de contrato',type:'select',opts:['Prazo indeterminado','Prazo certo','Prazo incerto','Estágio','Prestação de serviços']},
   {k:'professional_status',label:'Situação profissional',type:'select',opts:['Em funções','Em licença','Suspenso','Destacado']}]},
  {title:'Função',text:'Onde trabalha e o que faz.',fields:[
   {k:'@department_id',label:'Departamento',type:'select'},
   {k:'profession',label:'Profissão',max:120},{k:'@category',label:'Categoria'}]},
  {title:'Remuneração',text:'Base da folha salarial.',fields:[
   {k:'pay_regime',label:'Regime de pagamento',type:'select',opts:['Mensal','Hora','Diário']},{k:'base_salary',label:'Vencimento base (MT/mês)',type:'money'},
   {k:'contribute',label:'Desconta para o INSS?',type:'select',opts:['Sim','Não']}]},
  {title:'Saída e reforma',text:'Preencha só quando o colaborador sai ou se reforma.',fields:[
   {k:'retirement',label:'Estado de reforma',type:'select',opts:['Não reformado','Em processo de reforma','Reformado']},
   {k:'departure',label:'Data de saída',type:'date'},{k:'departure_reason',label:'Motivo de saída',max:120}]},
 ]},
 {label:'Contrato e adendas',icon:FileSignature,sections:[]},
];
const STATUS_LABEL:Record<string,string>={activo:'Activo',inactivo:'Inactivo'};
const blank={name:'',company:'',code:'',branch_id:'',department_id:'',category:'',admission:'',status:'activo'};
type Base=typeof blank;
type LeaveBalance={status?:string;opening?:number;acquired?:number;used?:number;reserved?:number;available?:number};
type Profile={leave_balance?:LeaveBalance;employee:Base&{profile_revision:number;branch_name:string|null};profile:Record<string,string|number|null>;contracts:{id:number;kind:string;parent_id:number|null;reference_date:string;review_status:string;details:{rate?:string;end?:string|null;regime?:string}}[]};
const filled=(v:unknown)=>v!=null&&String(v).trim()!=='';
const isBase=(k:string)=>k.startsWith('@');
const baseKey=(k:string)=>k.slice(1) as keyof Base;
const todayIso=()=>new Intl.DateTimeFormat('sv-SE',{timeZone:'Africa/Maputo'}).format(new Date());
const yearsSince=(v:string)=>{const b=new Date(v+'T00:00:00'),n=new Date(todayIso()+'T00:00:00');if(isNaN(+b))return null;let y=n.getFullYear()-b.getFullYear();if(n.getMonth()<b.getMonth()||(n.getMonth()===b.getMonth()&&n.getDate()<b.getDate()))y--;return y;};
const daysUntil=(v:string)=>{const d=(Date.parse(v+'T00:00:00')-Date.parse(todayIso()+'T00:00:00'))/86400000;return Number.isFinite(d)?Math.round(d):null;};

export default function RhEmployeeProfile({token,id,onClose,onSaved}:{token:string;id:number|null;onClose:()=>void;onSaved:()=>void}){
 const [tab,setTab]=useState(0),[base,setBase]=useState(blank),[profile,setProfile]=useState<Profile['profile']>({});
 const [data,setData]=useState<Profile|null>(null),[busy,setBusy]=useState(false),[error,setError]=useState('');
 const [errorTab,setErrorTab]=useState<number|null>(null),[dirty,setDirty]=useState(false),[leaving,setLeaving]=useState(false);
 const {options,optionsError}=useRhRegistration(token);
 const branches=options?.branches??[];
 const departments=options?.departments.filter(d=>String(d.branch_id)===base.branch_id)??[];
 const cannotCreate=id===null&&!!options&&branches.length===0;
 const url=API+'/cis/rh/registos/colaboradores'+(id===null?'':'/'+id+'/ficha');
 useEffect(()=>{
  if(id===null)return;
  const ctrl=new AbortController();
  fetch(url,{signal:ctrl.signal,headers:{Authorization:'Bearer '+token,Accept:'application/json'}})
   .then(async r=>{const body=await r.json();if(!r.ok)throw new Error(body.message);return body as Profile;})
   .then(d=>{if(!ctrl.signal.aborted){setData(d);setBase(Object.fromEntries(Object.keys(blank).map(k=>[k,String(d.employee[k as keyof Base]??'')])) as Base);setProfile(d.profile);}})
   .catch(e=>{if(!ctrl.signal.aborted)setError(e.message);});
  return ()=>ctrl.abort();
 },[url,token,id]);
 const hourly=['Hora','Diário'].includes(String(profile.pay_regime));
 const visible=(f:F)=>!(f.k==='base_salary'&&hourly);
 const counted=(f:F)=>visible(f)&&f.k!=='@code';
 const value=(k:string)=>isBase(k)?base[baseKey(k)]:profile[k];
 // Preenchimento por separador e total (mostra o que falta na ficha).
 const progress=useMemo(()=>TABS.map(t=>{const fs=t.sections.flatMap(s=>s.fields).filter(counted);
  return {done:fs.filter(f=>filled(value(f.k))).length,total:fs.length};}),[profile,base]); // eslint-disable-line react-hooks/exhaustive-deps
 const overall=progress.reduce((a,p)=>({done:a.done+p.done,total:a.total+p.total}),{done:0,total:0});
 const pct=overall.total?Math.round(overall.done*100/overall.total):0;
 const change=(k:string,v:string)=>{
  if(isBase(k))setBase(b=>({...b,[baseKey(k)]:v,...(k==='@branch_id'?{department_id:''}:{})}));
  else setProfile(old=>({...old,[k]:v,...(k==='pay_regime'&&v!=='Mensal'?{base_salary:null}:{})}));
  setDirty(true);
 };
 const note=(f:F):ReactNode=>{
  const v=String(value(f.k)??'');
  if(f.k==='birth'&&v){const y=yearsSince(v);return y!=null&&y>=0?y+' anos':null;}
  if(f.k==='@admission'&&v){const y=yearsSince(v);return y!=null&&y>=0?(y===0?'Menos de 1 ano de casa':y+(y===1?' ano':' anos')+' de casa'):null;}
  if(f.k==='expiry'&&v){const d=daysUntil(v);if(d==null)return null;
   return d<0?<span className="rh-field-bad">Expirado há {-d} dia(s)</span>:d<=60?<span className="rh-field-warn">Expira dentro de {d} dia(s)</span>:<span className="rh-field-ok">Válido</span>;}
  if(f.k==='@code')return id===null?'Numeração automática':'Não pode ser alterado.';
  if(f.k==='@branch_id'&&id!==null&&!base.branch_id)return 'Registo anterior: '+(base.company||'—')+'. Seleccione o balcão.';
  if(f.k==='@department_id'&&!base.branch_id)return 'Escolha primeiro o balcão.';
  if(f.k==='@department_id'&&base.branch_id&&!departments.length)return 'Sem departamentos neste balcão.';
  if(f.k==='base_salary'&&v)return money(v);
  return f.hint??null;
 };
 const control=(f:F)=>{
  if(!visible(f))return null;
  const t=f.type??'text',v=String(value(f.k)??''),locked=f.k==='@code';
  const fid='rh-f-'+f.k.replace('@','b-');
  const opts=f.k==='contract_type'&&options?.contract_types?.length?options.contract_types:f.opts??[];
  const el=f.k==='@branch_id'?<select id={fid} value={v} required disabled={!branches.length} onChange={e=>change(f.k,e.target.value)}>
    <option value="" disabled>Seleccione um balcão</option>
    {v&&!branches.some(b=>String(b.id)===v)&&<option value={v}>{data?.employee.branch_name??'Balcão'} (inactivo)</option>}
    {branches.map(b=><option key={b.id} value={b.id}>{b.nome}</option>)}</select>
   :f.k==='@department_id'?<select id={fid} value={v} disabled={!base.branch_id} onChange={e=>change(f.k,e.target.value)}>
    <option value="">Sem departamento</option>{departments.map(d=><option key={d.id} value={d.id}>{d.name}</option>)}</select>
   :t==='select'?<select id={fid} value={v} required={f.required} onChange={e=>change(f.k,e.target.value)}>
    {f.k!=='@status'&&<option value="">Seleccione</option>}
    {v&&!opts.includes(v)&&<option value={v}>{v}</option>}
    {opts.map(o=><option key={o} value={o}>{STATUS_LABEL[o]??o}</option>)}</select>
   :<input id={fid} readOnly={locked} type={t==='date'||t==='email'?t:t==='money'||t==='integer'?'number':'text'} value={v} required={f.required} placeholder={locked&&id===null?'Atribuído ao guardar':t==='combo'?'Escolha ou escreva':undefined}
    list={t==='combo'?fid+'-list':undefined} maxLength={f.max??(t==='nuit'?9:undefined)} inputMode={t==='nuit'?'numeric':t==='phone'?'tel':undefined}
    min={t==='money'||t==='integer'?'0':undefined} step={t==='money'?'0.01':t==='integer'?'1':undefined}
    max={f.k==='birth'||f.k==='issued'?todayIso():undefined}
    onChange={e=>change(f.k,e.target.value)}/>;
  const n=note(f);
  return <div className={'rh-field'+(f.span?' span-'+f.span:'')} key={f.k}>
   <label htmlFor={fid} title={f.label}>{f.label}{f.required&&<b aria-hidden="true" className="rh-req"> *</b>}</label>
   {el}{t==='combo'&&<datalist id={fid+'-list'}>{opts.map(o=><option key={o} value={o}/>)}</datalist>}
   {n&&<small className="rh-field-note">{n}</small>}
  </div>;
 };
 async function save(e:FormEvent){
  e.preventDefault();if(busy||!options||(id!==null&&!data))return;
  if(!base.name.trim()){setError('Preencha o nome completo.');setTab(0);setErrorTab(0);return;}
  if(cannotCreate||!base.admission||(id===null&&!base.branch_id)){setError('Seleccione o balcão e indique a data de admissão.');setTab(4);setErrorTab(4);return;}
  setBusy(true);setError('');setErrorTab(null);
  const common={name:base.name,category:base.category||null,admission:base.admission,status:base.status,
   ...(base.branch_id&&String(data?.employee.branch_id??'')!==base.branch_id?{branch_id:Number(base.branch_id)}:{}),
   ...(id===null||String(data?.employee.department_id??'')!==base.department_id?{department_id:base.department_id?Number(base.department_id):null}:{}),
   profile:Object.fromEntries(Object.entries(profile).filter(([k])=>k!=='department').map(([k,v])=>[k,v===''?null:v]))};
  try{
   const r=await fetch(url,{method:id===null?'POST':'PUT',headers:{Authorization:'Bearer '+token,Accept:'application/json','Content-Type':'application/json'},
    body:JSON.stringify(id===null?common:{...common,revision:data?.employee.profile_revision})});
   const d=await r.json();if(!r.ok){
    const key=Object.keys(d.errors??{})[0]?.replace('profile.','');
    const index=TABS.findIndex(t=>t.sections.some(s=>s.fields.some(f=>f.k===key||f.k==='@'+key)));
    if(index>=0){setTab(index);setErrorTab(index);}
    throw new Error(Object.values(d.errors??{}).flat().join(' ')||d.message);
   }
   setDirty(false);onSaved();
  }catch(err){setError((err as Error).message);}finally{setBusy(false);}
 }
 const back=()=>{if(dirty&&!leaving){setLeaving(true);return;}onClose();};
 const loading=id!==null&&!data&&!error;
 const initials=(base.name||'?').trim().split(/\s+/).filter(Boolean).map(w=>w[0]).filter((_,i,a)=>i===0||i===a.length-1).join('').toUpperCase()||'?';
 const branchName=branches.find(b=>String(b.id)===base.branch_id)?.nome??data?.employee.branch_name??'';
 const deptName=options?.departments.find(d=>String(d.id)===base.department_id)?.name??'';
 const meta=[base.code,branchName,deptName,base.category].filter(Boolean);
 const current=TABS[tab];
 return <form className="rh-ficha" onSubmit={e=>void save(e)} noValidate>
  <button type="button" className="rh-back" onClick={back}><ArrowLeft size={16}/> Colaboradores</button>
  <header className="rh-ficha-head">
   <div className="rh-avatar" aria-hidden="true">{initials}</div>
   <div className="rh-ficha-id">
    <h4>{id===null?(base.name||'Novo colaborador'):base.name||'—'}</h4>
    <p>{id===null&&!meta.length?'Comece pelo nome e pelos dados profissionais obrigatórios; o resto pode ser completado depois.'
     :meta.join(' · ')+(base.admission?' · admitido em '+date(base.admission):'')}</p>
   </div>
   <div className="rh-ficha-meter" title={overall.done+' de '+overall.total+' campos preenchidos'}>
    <span><b>{pct}%</b> da ficha preenchida</span>
    <div className="rh-progress" aria-hidden="true"><i className={pct===100?'p-ok':'p-info'} style={{width:pct+'%'}}/></div>
   </div>
   {(id===null||data)&&<Badge state={base.status}/>}
  </header>
  {optionsError&&<p role="alert" className="cis-table-error">{optionsError}</p>}
  {cannotCreate&&<p role="alert" className="cis-table-error">Não é possível adicionar colaboradores. Cadastre primeiro um balcão activo em Definições › Agências.</p>}
  {error&&<p role="alert" className="cis-table-error">{error}</p>}
  {leaving&&<ul className="rh-alerts" role="alert"><li className="warn"><div><strong>Há alterações por guardar.</strong><small>Se sair agora, perde-as.</small></div>
   <button type="button" className="cis-edit-action" onClick={onClose}>Sair sem guardar</button><button type="button" className="cis-edit-action" onClick={()=>setLeaving(false)}>Continuar a editar</button></li></ul>}
  {loading&&<p role="status">A carregar a ficha…</p>}
  {(id===null||data)&&<div className="rh-ficha-body">
   <nav className="rh-ficha-nav" role="tablist" aria-label="Separadores da ficha" aria-orientation="vertical">
    {TABS.map((t,i)=>{const p=progress[i],Icon=t.icon,done=p.total>0&&p.done===p.total;return <button type="button" key={t.label} role="tab" id={'rh-ficha-tab-'+i} aria-selected={tab===i}
     aria-controls="rh-ficha-panel" className={tab===i?'selected':''} onClick={()=>setTab(i)} tabIndex={tab===i?0:-1}
     onKeyDown={e=>{if(!['ArrowDown','ArrowUp','ArrowRight','ArrowLeft'].includes(e.key))return;e.preventDefault();const fwd=e.key==='ArrowDown'||e.key==='ArrowRight';const j=(i+(fwd?1:TABS.length-1))%TABS.length;setTab(j);document.getElementById('rh-ficha-tab-'+j)?.focus();}}>
     <Icon size={17} aria-hidden="true"/><span>{t.label}</span>
     {errorTab===i?<AlertCircle size={16} className="rh-nav-bad" aria-label="Há um erro neste separador"/>
      :p.total>0?(done?<CheckCircle2 size={16} className="rh-nav-ok" aria-label="Completo"/>:<em className="rh-tab-dot" title={p.done+' de '+p.total+' campos preenchidos'}>{p.done}/{p.total}</em>)
      :i===5&&data?.contracts.length?<em className="rh-tab-dot">{data.contracts.length}</em>:null}
    </button>;})}
   </nav>
   <fieldset disabled={busy} id="rh-ficha-panel" role="tabpanel" aria-labelledby={'rh-ficha-tab-'+tab} className="rh-ficha-panel">
    <div className="rh-panel-head"><h5>{current.label}</h5>{progress[tab].total>0&&<small>{progress[tab].done} de {progress[tab].total} campos preenchidos</small>}</div>
    {tab===4&&data?.leave_balance&&<section className="rh-sec">
     <h6>Saldo de férias</h6>
     {data.leave_balance.status?<p>{data.leave_balance.status}</p>:<div className="rh-map-stats">
      {([['opening','Abertura'],['acquired','Adquiridos após o corte'],['used','Gozados'],['reserved','Reservados'],['available','Disponíveis']] as const).map(([key,label])=>
       <div key={key}><span>{label}</span><strong>{data.leave_balance?.[key]} dias</strong></div>)}
     </div>}
    </section>}
    {current.sections.map(s=><section className="rh-sec" key={s.title}>
     <div className="rh-sec-head"><strong>{s.title}</strong><small>{s.text}</small></div>
     <div className="rh-grid">{s.fields.map(control)}</div>
    </section>)}
    {tab===5&&(data?.contracts.length?<div className="cis-table-scroll"><table className="rh-table rh-cards"><thead><tr><th>Documento</th><th>Data</th><th>Fim</th><th>Regime</th><th className="num">Valor unitário</th><th>Estado</th></tr></thead><tbody>
     {data.contracts.map(row=><tr key={row.id}><td><strong>{row.kind==='contratos'?'Contrato':'Adenda'} #{row.id}</strong>{row.parent_id?<span className="rh-note">ao contrato #{row.parent_id}</span>:null}</td>
      <td data-label="Data">{date(row.reference_date)}</td><td data-label="Fim">{row.details.end?date(row.details.end):row.kind==='contratos'?<span className="muted">Sem termo</span>:'—'}</td>
      <td data-label="Regime">{({mensal:'Mensal',diario:'Diário',hora:'Hora'} as Record<string,string>)[row.details.regime??'']??'—'}</td>
      <td data-label="Valor unitário" className="num">{row.details.rate!=null?money(row.details.rate):'—'}</td><td data-label="Estado"><Badge state={row.review_status??'pendente'}/></td></tr>)}
    </tbody></table></div>:<div className="rh-empty"><strong>{id===null?'Guarde primeiro a ficha.':'Sem contratos ou adendas.'}</strong><p>{id===null?'Depois de guardar, os contratos e as adendas deste colaborador aparecem aqui.':'Registe o contrato em Pessoas › Contratos de trabalho.'}</p></div>)}
    {tab<5&&<div className="rh-panel-nav">
     {tab>0&&<button type="button" className="cis-edit-action" onClick={()=>setTab(tab-1)}>← {TABS[tab-1].label}</button>}
     <button type="button" className="cis-edit-action" onClick={()=>setTab(tab+1)}>{TABS[tab+1].label} →</button></div>}
   </fieldset>
  </div>}
  <div className="rh-ficha-actions">
   <span className="rh-note">{dirty?'Alterações por guardar.':id!==null&&data?'Sem alterações.':'Campos com * são obrigatórios.'}</span>
   <button type="button" className="cis-edit-action" onClick={back} disabled={busy}>Voltar</button>
   <button type="submit" className="rh-primary" disabled={busy||!options||cannotCreate||(id!==null&&!data)||(id!==null&&!dirty)}><Save size={15}/> {busy?'A guardar…':'Guardar ficha'}</button>
  </div>
 </form>;
}
