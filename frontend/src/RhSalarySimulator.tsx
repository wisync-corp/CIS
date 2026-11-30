import {useRef,useState,type FormEvent} from 'react';
import {useRhRegistration} from './rh/registration';
import {date,money} from './rh/ui';

const API=import.meta.env.VITE_API_URL||'/api';
const fields=[
 ['allowances','Subsídios'],
 ['bonus','Prémios'],
 ['overtime','Horas extra (valor)'],
 ['other_earnings','Outros abonos'],
 ['other_deductions','Outros descontos'],
] as const;
const blank={allowances:'',bonus:'',overtime:'',other_earnings:'',other_deductions:''};
const lines=[
 ['gross','Salário bruto base'],
 ['earnings','Total de abonos'],
 ['absence_deduction','Desconto por faltas'],
 ['base','Base de cálculo'],
 ['employee_inss','INSS do colaborador'],
 ['irps','IRPS'],
 ['employer_inss','INSS da entidade empregadora'],
 ['net','Salário líquido'],
] as const;
type Result={amounts:Record<string,string>;rules:{reference:string;tax_table:string|null;scale:unknown}};

export default function RhSalarySimulator({token}:{token:string}){
 const [direction,setDirection]=useState<'gross'|'net'>('gross');
 const [reference,setReference]=useState(()=>new Intl.DateTimeFormat('sv-SE',{timeZone:'Africa/Maputo'}).format(new Date()));
 const {options,optionsError}=useRhRegistration(token);
 const [branch,setBranch]=useState(''),[category,setCategory]=useState(''),[employeeCode,setEmployeeCode]=useState('');
 const [regime,setRegime]=useState('mensal'),[days,setDays]=useState(''),[hours,setHours]=useState(''),[absences,setAbsences]=useState('');
 const [amount,setAmount]=useState(''),[dependents,setDependents]=useState('0');
 const [department,setDepartment]=useState(''),[contribute,setContribute]=useState(true);
 const [extras,setExtras]=useState(blank);
 const [busy,setBusy]=useState(false),[error,setError]=useState(''),[result,setResult]=useState<Result|null>(null);
 const pending=useRef(false);
 async function simulate(event:FormEvent){
  event.preventDefault();
  if(pending.current)return;
  pending.current=true;setBusy(true);setError('');setResult(null);
  try{
   const response=await fetch(API+'/cis/rh/folha/simulador',{
    method:'POST',headers:{Authorization:'Bearer '+token,Accept:'application/json','Content-Type':'application/json'},
    body:JSON.stringify({
     direction,reference,amount:amount||null,dependents,department,contribute,
     branch_id:branch||null,category:branch&&!employeeCode?category:null,employee_code:branch?employeeCode:null,
     ...(direction==='gross'?{regime,days_worked:regime==='hora'?null:days||null,hours_worked:regime==='hora'?hours||null:null,unjustified_absences:absences||null}:{}),
     ...Object.fromEntries(fields.map(([key])=>[key,extras[key]||'0'])),
    }),
   });
   const body=await response.json();
   if(!response.ok)throw new Error(Object.values(body.errors??{}).flat().join(' ')||body.message||'Não foi possível calcular.');
   setResult(body);
  }catch(err){setError((err as Error).message);}
  finally{pending.current=false;setBusy(false);}
 }
 const clear=()=>{setError('');setResult(null);};
 return <section className="cis-panel cis-proposals">
  <h4>Simulador de salário</h4>
  <p className="rh-note">Usa as definições de RH em vigor na data indicada. O cálculo inverso considera um mês completo.</p>
  <form className="rh-form" onSubmit={e=>void simulate(e)} onChange={clear}>
   <fieldset disabled={busy} className="rh-fields">
    <label className="cis-profile-field"><span>Tipo de cálculo</span><select value={direction} onChange={e=>{setDirection(e.target.value==='net'?'net':'gross');setAmount('');}}>
     <option value="gross">Do bruto para o líquido</option><option value="net">Do líquido para o bruto</option>
    </select></label>
    {direction==='gross'&&<label className="cis-profile-field"><span>Regime de pagamento</span><select value={regime} onChange={e=>{setRegime(e.target.value);setAmount('');}}>
     <option value="mensal">Mensal</option><option value="hora">Por hora</option><option value="diario">Diário</option>
    </select></label>}
    <label className="cis-profile-field"><span>{direction==='net'?'Salário líquido pretendido (MT)':({mensal:'Salário mensal base (MT)',hora:'Valor por hora (MT)',diario:'Valor por dia (MT)'}[regime])}</span>
    <input required={direction==='net'||regime!=='hora'} placeholder={direction==='gross'&&regime==='hora'?'Valor das Definições de RH':undefined} type="number" min="0" max="9999999999" step="0.01" value={amount} onChange={e=>setAmount(e.target.value)}/></label>
    <label className="cis-profile-field"><span>Data de referência</span><input required type="date" value={reference} onChange={e=>setReference(e.target.value)}/></label>
    <label className="cis-profile-field"><span>Âmbito</span><select value={branch} onChange={e=>{setBranch(e.target.value);setCategory('');setEmployeeCode('');setDepartment('');}}>
     <option value="">Definições gerais</option>{options?.branches.map(b=><option key={b.id} value={b.id}>{b.nome}</option>)}
    </select></label>
    {branch&&<>
     <label className="cis-profile-field"><span>Categoria (opcional)</span><input disabled={!!employeeCode} maxLength={80} value={category} onChange={e=>setCategory(e.target.value)}/></label>
     <label className="cis-profile-field"><span>Código de colaborador (opcional)</span><input maxLength={32} value={employeeCode} onChange={e=>setEmployeeCode(e.target.value)}/></label>
    </>}
    {direction==='gross'&&<>
     {regime!=='hora'&&<label className="cis-profile-field"><span>Dias trabalhados</span><input required={regime==='diario'} type="number" min="0" max="31" step="0.01" value={days} onChange={e=>setDays(e.target.value)}/></label>}
     {regime==='hora'&&<label className="cis-profile-field"><span>Horas trabalhadas</span><input required type="number" min="0" max="744" step="0.01" value={hours} onChange={e=>setHours(e.target.value)}/></label>}
     <label className="cis-profile-field"><span>Faltas injustificadas (dias)</span><input type="number" min="0" max="31" step="0.01" value={absences} onChange={e=>setAbsences(e.target.value)}/></label>
    </>}
    <label className="cis-profile-field"><span>Dependentes</span><input required type="number" min="0" max="100" value={dependents} onChange={e=>setDependents(e.target.value)}/></label>
    <label className="cis-profile-field"><span>Canalizar INSS</span><select value={contribute?'sim':'nao'} onChange={e=>setContribute(e.target.value==='sim')}><option value="sim">Sim</option><option value="nao">Não</option></select></label>
    <label className="cis-profile-field"><span>Departamento (opcional)</span><input list="sim-departments" maxLength={80} value={department} onChange={e=>setDepartment(e.target.value)}/><datalist id="sim-departments">{options?.departments.filter(d=>String(d.branch_id)===branch).map(d=><option key={d.id} value={d.name}/>)}</datalist></label>
    {fields.map(([key,label])=><label className="cis-profile-field" key={key}><span>{label} (MT)</span><input type="number" min="0" max="9999999999" step="0.01" value={extras[key]} onChange={e=>setExtras({...extras,[key]:e.target.value})}/></label>)}
   </fieldset>
   <button type="submit" className="rh-primary" disabled={busy}>{busy?'A calcular…':'Calcular salário'}</button>
  </form>
  {optionsError&&<p className="rh-note" role="status">Não foi possível carregar os balcões. {optionsError}</p>}
  {error&&<p role="alert" className="cis-table-error">{error}</p>}
  {result&&<div aria-live="polite">
   <p className="rh-note">{date(result.rules.reference)} · {result.rules.scale?result.rules.tax_table:'IRPS isento pelas definições aplicadas'}</p>
   {direction==='net'&&Number(result.amounts.net)>Number(amount)&&<p>Com os dados indicados, o menor bruto que atinge o objectivo produz um líquido superior ao pretendido.</p>}
   <table className="rh-table"><thead><tr><th>Rubrica</th><th className="num">Montante</th></tr></thead>
    <tbody>{lines.map(([key,label])=><tr key={key}><th scope="row">{label}</th><td className="num">{money(result.amounts[key])}</td></tr>)}
     <tr><th scope="row">Outros descontos</th><td className="num">{money(extras.other_deductions||'0')}</td></tr>
    </tbody></table>
  </div>}
 </section>;
}
