import {useEffect,useRef,useState} from 'react';
import {ArrowRightLeft,CalendarDays,ChevronDown,Info,Minus,Plus,TriangleAlert,Users,Wallet} from 'lucide-react';
import {useRhRegistration} from './rh/registration';
import {date,money} from './rh/ui';

const API=import.meta.env.VITE_API_URL||'/api';
const EXTRAS=[
 ['allowances','Subsídios','+'],
 ['bonus','Prémios','+'],
 ['overtime','Horas extra','+'],
 ['other_earnings','Outros abonos','+'],
 ['other_deductions','Outros descontos','−'],
] as const;
type ExtraKey=typeof EXTRAS[number][0];
const blank:Record<ExtraKey,string>={allowances:'',bonus:'',overtime:'',other_earnings:'',other_deductions:''};
const ASSUMED_LABEL:Record<string,string>={BASE_DIAS_MES:'30 dias base por mês',BASE_HORAS_DIA:'8 horas por dia',INSS_CONDICAO_CANALIZAR:'INSS canalizado quando indicado',
 INSS_TAXA_COLAB:'INSS do colaborador 3%',INSS_TAXA_EMP:'INSS da empresa 4%',INSS_COLAB_ARRED_CASAS:'2 casas decimais no INSS',INSS_EMP_ARRED_CASAS:'2 casas decimais no INSS da empresa',
 IRPS_ARRED_CASAS:'2 casas decimais no IRPS',ARRED_CASAS_DEFAULT:'2 casas decimais',IRPS_DEPENDENTES_MAX:'até 4 dependentes no IRPS',DIAS_TRABALHADOS_MODO:'mês completo quando não indica os dias'};
type Result={amounts:Record<string,string>;rules:{reference:string;tax_table:string|null;scale:unknown};assumidos?:Record<string,string>;sem_tabela_irps?:boolean;dias_trabalhados?:number|string|null};
const n=(v:string|undefined)=>Number(v||0);
const todayIso=()=>new Intl.DateTimeFormat('sv-SE',{timeZone:'Africa/Maputo'}).format(new Date());

export default function RhSalarySimulator({token,onOpenSettings}:{token:string;onOpenSettings?:()=>void}){
 const [direction,setDirection]=useState<'gross'|'net'>('gross');
 const [reference,setReference]=useState(todayIso);
 const {options,optionsError}=useRhRegistration(token);
 const [branch,setBranch]=useState(''),[category,setCategory]=useState(''),[employeeCode,setEmployeeCode]=useState('');
 const [regime,setRegime]=useState<'mensal'|'hora'|'diario'>('mensal'),[days,setDays]=useState(''),[hours,setHours]=useState(''),[absences,setAbsences]=useState('');
 const [amount,setAmount]=useState(''),[dependents,setDependents]=useState(0);
 const [department,setDepartment]=useState(''),[contribute,setContribute]=useState(true);
 const [extras,setExtras]=useState(blank),[showExtras,setShowExtras]=useState(false),[showScope,setShowScope]=useState(false);
 const [busy,setBusy]=useState(false),[error,setError]=useState(''),[result,setResult]=useState<Result|null>(null);
 const seq=useRef(0);
 const gross=direction==='gross';
 const needsAmount=!gross||regime!=='hora';
 const ready=(!needsAmount||/^\d+(\.\d{1,2})?$/.test(amount)&&Number(amount)>0)&&(!gross||regime!=='hora'||hours!=='')&&(!gross||regime!=='diario'||days!=='')&&!!reference;
 // Cálculo automático: actualiza o resultado 450 ms depois da última alteração.
 useEffect(()=>{
  if(!ready){setResult(null);setError('');return;}
  const id=++seq.current;const ctrl=new AbortController();
  const t=window.setTimeout(async()=>{
   setBusy(true);setError('');
   try{
    const r=await fetch(API+'/cis/rh/folha/simulador',{method:'POST',signal:ctrl.signal,
     headers:{Authorization:'Bearer '+token,Accept:'application/json','Content-Type':'application/json'},
     body:JSON.stringify({direction,reference,amount:amount||null,dependents,department,contribute,
      branch_id:branch||null,category:branch&&!employeeCode?category:null,employee_code:branch?employeeCode:null,
      ...(gross?{regime,days_worked:regime==='hora'?null:days||null,hours_worked:regime==='hora'?hours||null:null,unjustified_absences:absences||null}:{}),
      ...Object.fromEntries(EXTRAS.map(([k])=>[k,extras[k]||'0']))})});
    const body=await r.json();
    if(!r.ok)throw new Error(Object.values(body.errors??{}).flat().join(' ')||body.message||'Não foi possível calcular.');
    if(id===seq.current)setResult(body);
   }catch(e){if(!ctrl.signal.aborted&&id===seq.current){setError((e as Error).message);setResult(null);}}
   finally{if(id===seq.current)setBusy(false);}
  },450);
  return ()=>{window.clearTimeout(t);ctrl.abort();};
 },[token,ready,direction,reference,amount,dependents,department,contribute,branch,category,employeeCode,regime,days,hours,absences,extras,gross]);

 const a=result?.amounts;
 const otherDed=n(extras.other_deductions);
 const totalEarn=a?n(a.base):0;
 const parts=a?[
  ['net','Líquido',n(a.net),'var(--cis-accent)'],
  ['inss','INSS',n(a.employee_inss),'var(--cis-primary)'],
  ['irps','IRPS',n(a.irps),'#C98A12'],
  ['other','Outros descontos',otherDed,'var(--cis-input-border)'],
 ] as const:[];
 const extrasTotal=EXTRAS.filter(([,,s])=>s==='+').reduce((t,[k])=>t+n(extras[k]),0);
 const amountLabel=!gross?'Líquido pretendido':regime==='mensal'?'Salário mensal base':regime==='hora'?'Valor por hora':'Valor por dia';
 const assumed=Object.keys(result?.assumidos??{});

 return <div className="rh-sim">
  <div className="rh-sim-inputs">
   <section className="cis-panel rh-sim-card">
    <div className="rh-seg" role="radiogroup" aria-label="Tipo de cálculo">
     <button type="button" role="radio" aria-checked={gross} className={gross?'on':''} onClick={()=>{setDirection('gross');}}>Do bruto para o líquido</button>
     <button type="button" role="radio" aria-checked={!gross} className={!gross?'on':''} onClick={()=>{setDirection('net');}}><ArrowRightLeft size={14}/> Do líquido para o bruto</button>
    </div>
    {gross&&<div className="rh-sim-regime" role="radiogroup" aria-label="Regime de pagamento">
     {([['mensal','Mensal'],['diario','Diário'],['hora','Por hora']] as const).map(([k,l])=><button key={k} type="button" role="radio" aria-checked={regime===k} className={'rh-chip'} aria-pressed={regime===k} onClick={()=>setRegime(k)}>{l}</button>)}
    </div>}
    <label className="rh-sim-amount"><span>{amountLabel}</span>
     <div><input inputMode="decimal" placeholder={gross&&regime==='hora'?'Valor das Definições':'0,00'} value={amount} onChange={e=>setAmount(e.target.value.replace(',','.').replace(/[^\d.]/g,''))}/><em>MT</em></div>
     {!gross&&<small>O cálculo inverso considera um mês completo.</small>}
    </label>
    <div className="rh-grid rh-sim-grid">
     <div className="rh-field"><label><CalendarDays size={13}/> Data de referência</label><input type="date" value={reference} onChange={e=>setReference(e.target.value)}/></div>
     {gross&&regime!=='hora'&&<div className="rh-field"><label>Dias trabalhados</label><input type="number" min="0" max="31" step="0.5" placeholder={regime==='mensal'?'Mês completo':'Obrigatório'} value={days} onChange={e=>setDays(e.target.value)}/></div>}
     {gross&&regime==='hora'&&<div className="rh-field"><label>Horas trabalhadas</label><input type="number" min="0" max="744" step="0.5" placeholder="Obrigatório" value={hours} onChange={e=>setHours(e.target.value)}/></div>}
     {gross&&<div className="rh-field"><label>Faltas injustificadas</label><input type="number" min="0" max="31" step="0.5" placeholder="0 dias" value={absences} onChange={e=>setAbsences(e.target.value)}/></div>}
    </div>
   </section>

   <section className="cis-panel rh-sim-card">
    <div className="rh-sim-row">
     <div><strong>Dependentes</strong><small>Reduzem o IRPS</small></div>
     <div className="rh-stepper"><button type="button" aria-label="Menos um dependente" disabled={dependents<=0} onClick={()=>setDependents(d=>Math.max(0,d-1))}><Minus size={14}/></button>
      <b aria-live="polite">{dependents}</b><button type="button" aria-label="Mais um dependente" disabled={dependents>=100} onClick={()=>setDependents(d=>d+1)}><Plus size={14}/></button></div>
    </div>
    <div className="rh-sim-row">
     <div><strong>Desconta para o INSS</strong><small>3% do colaborador e 4% da empresa, se não houver outro valor</small></div>
     <button type="button" role="switch" aria-checked={contribute} className={'rh-switch'+(contribute?' on':'')} onClick={()=>setContribute(c=>!c)}><i/></button>
    </div>
    <button type="button" className="rh-sim-toggle" aria-expanded={showExtras} onClick={()=>setShowExtras(v=>!v)}>
     <span><strong>Abonos e descontos</strong><small>{extrasTotal||otherDed?'+ '+money(extrasTotal)+(otherDed?' · − '+money(otherDed):''):'Subsídios, prémios, horas extra e outros'}</small></span><ChevronDown size={17}/></button>
    {showExtras&&<div className="rh-grid rh-sim-grid">{EXTRAS.map(([k,l,s])=><div className="rh-field" key={k}><label>{s} {l} (MT)</label>
     <input type="number" min="0" step="0.01" placeholder="0,00" value={extras[k]} onChange={e=>setExtras({...extras,[k]:e.target.value})}/></div>)}</div>}
    <button type="button" className="rh-sim-toggle" aria-expanded={showScope} onClick={()=>setShowScope(v=>!v)}>
     <span><strong>Regras a aplicar</strong><small>{branch?(options?.branches.find(b=>String(b.id)===branch)?.nome??'Balcão')+(employeeCode?' · colaborador '+employeeCode:category?' · '+category:''):'Definições gerais de RH'}{department?' · '+department:''}</small></span><ChevronDown size={17}/></button>
    {showScope&&<div className="rh-grid rh-sim-grid">
     <div className="rh-field"><label>Balcão</label><select value={branch} onChange={e=>{setBranch(e.target.value);setCategory('');setEmployeeCode('');setDepartment('');}}>
      <option value="">Definições gerais</option>{options?.branches.map(b=><option key={b.id} value={b.id}>{b.nome}</option>)}</select></div>
     {branch&&<div className="rh-field"><label>Categoria</label><input disabled={!!employeeCode} maxLength={80} placeholder="Opcional" value={category} onChange={e=>setCategory(e.target.value)}/></div>}
     {branch&&<div className="rh-field"><label>Código do colaborador</label><input maxLength={32} placeholder="Opcional" value={employeeCode} onChange={e=>setEmployeeCode(e.target.value)}/></div>}
     <div className="rh-field"><label>Departamento</label><input list="sim-departments" maxLength={80} placeholder="Opcional" value={department} onChange={e=>setDepartment(e.target.value)}/>
      <datalist id="sim-departments">{options?.departments.filter(d=>!branch||String(d.branch_id)===branch).map(d=><option key={d.id} value={d.name}/>)}</datalist></div>
    </div>}
    {optionsError&&<p className="rh-note">Não foi possível carregar os balcões. {optionsError}</p>}
   </section>
  </div>

  <aside className="rh-sim-result" aria-live="polite" aria-busy={busy}>
   <div className="rh-sim-hero">
    <span>{gross?'Salário líquido':'Salário bruto necessário'}</span>
    <strong className={busy?'loading':''}>{a?money(gross?a.net:a.gross):'— MT'}</strong>
    <small>{a?(gross?'de '+money(a.base)+' de remuneração':'para receber '+money(a.net)+' líquidos'):ready?'A calcular…':needsAmount?'Indique o '+amountLabel.toLowerCase()+' para ver o resultado.':'Indique as horas trabalhadas.'}</small>
    {a&&totalEarn>0&&<div className="rh-sim-bar" aria-hidden="true">{parts.filter(p=>p[2]>0).map(p=><i key={p[0]} style={{width:Math.max(1.5,p[2]*100/Math.max(totalEarn,1))+'%',background:p[3]}}/>)}</div>}
   </div>
   {error&&<div className="rh-sim-alert bad"><TriangleAlert size={16}/><span>{error}</span></div>}
   {a&&<>
    <dl className="rh-sim-lines">
     <div><dt>{regime==='mensal'||!gross?'Vencimento do período':'Vencimento ('+(regime==='hora'?'horas':'dias')+')'}</dt><dd>{money(a.gross)}</dd></div>
     {n(a.earnings)>0&&<div className="plus"><dt>Abonos</dt><dd>+ {money(a.earnings)}</dd></div>}
     {n(a.absence_deduction)>0&&<div className="minus"><dt>Faltas</dt><dd>− {money(a.absence_deduction)}</dd></div>}
     <div className="sub"><dt>Remuneração</dt><dd>{money(a.base)}</dd></div>
     <div className="minus"><dt><i style={{background:'var(--cis-primary)'}}/>INSS do colaborador</dt><dd>− {money(a.employee_inss)}</dd></div>
     <div className="minus"><dt><i style={{background:'#C98A12'}}/>IRPS</dt><dd>{result?.sem_tabela_irps?<span className="muted">não calculado</span>:'− '+money(a.irps)}</dd></div>
     {otherDed>0&&<div className="minus"><dt><i style={{background:'var(--cis-input-border)'}}/>Outros descontos</dt><dd>− {money(otherDed)}</dd></div>}
     <div className="total"><dt><i style={{background:'var(--cis-accent)'}}/>Salário líquido</dt><dd>{money(a.net)}</dd></div>
    </dl>
    <div className="rh-sim-employer"><Wallet size={16}/><span>Custo para a empresa</span><b>{money(n(a.base)+n(a.employer_inss))}</b><small>inclui {money(a.employer_inss)} de INSS da empresa</small></div>
    {result?.sem_tabela_irps&&<div className="rh-sim-alert warn"><TriangleAlert size={16}/><span><b>Sem tabela de IRPS em vigor.</b> O IRPS não foi descontado. Registe a tabela em Definições de RH › IRPS e INSS.{onOpenSettings&&<> <button type="button" className="rh-link" onClick={onOpenSettings}>Abrir Definições</button></>}</span></div>}
    {assumed.length>0&&<div className="rh-sim-alert info"><Info size={16}/><span><b>Valores por omissão</b> (não definidos nas Definições de RH): {assumed.map(k=>ASSUMED_LABEL[k]??k).join(' · ')}.</span></div>}
    <p className="rh-sim-foot"><Users size={13}/> Regras de {date(result!.rules.reference)}{result!.rules.tax_table?' · tabela '+result!.rules.tax_table:''}{result?.dias_trabalhados!=null&&gross&&regime==='mensal'?' · '+result.dias_trabalhados+' dias trabalhados':''}. Simulação: não grava nada.</p>
    {!gross&&n(a.net)>Number(amount)&&<p className="rh-sim-foot">O menor bruto que atinge o objectivo dá um líquido ligeiramente superior ao pretendido.</p>}
   </>}
  </aside>
 </div>;
}
