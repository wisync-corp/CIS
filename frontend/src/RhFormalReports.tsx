import {useRef,useState} from 'react';

const API=import.meta.env.VITE_API_URL||'/api';
const labels={salarial:'Processamento Salarial',encargos:'Encargos Sociais e Fiscais',efectivo:'Quadro de Pessoal',movimentacao:'Movimentação de Pessoal',assiduidade:'Assiduidade e Horas Extra',evolucao:'Custos com Pessoal — 12 meses',indemnizacoes:'Indemnizações'};
type Kind=keyof typeof labels;
type Report={title:string;meta:string[];tables:{title:string;columns:string[];rows:string[][]}[]};
const escape=(s:string)=>String(s).replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;');

function printable(report:Report){
 const tables=report.tables.map(table=>'<section><h2>'+escape(table.title)+'</h2><table><thead><tr>'+
  table.columns.map(c=>'<th>'+escape(c)+'</th>').join('')+'</tr></thead><tbody>'+
  (table.rows.length?table.rows.map(row=>'<tr>'+row.map(cell=>'<td>'+escape(cell)+'</td>').join('')+'</tr>').join('')
   :'<tr><td colspan="'+table.columns.length+'">Sem registos para os filtros seleccionados.</td></tr>')+'</tbody></table></section>').join('');
 return '<!doctype html><html lang="pt"><meta charset="utf-8"><title>'+escape(report.title)+'</title><style>'+
  '@page{size:A4 landscape;margin:12mm}body{font:12px system-ui,sans-serif;color:#211936;margin:16px}'+
  'h1{font-size:22px;margin:0 0 12px}h2{font-size:14px;margin:18px 0 5px;break-after:avoid}p{margin:4px 0}'+
  'table{width:100%;border-collapse:collapse}th,td{padding:5px;border-bottom:1px solid #d6d0df;text-align:left;overflow-wrap:anywhere}'+
  'th{background:#eeeaf6;print-color-adjust:exact}tr{break-inside:avoid}thead{display:table-header-group}footer{margin-top:24px;break-inside:avoid}'+
  '</style><body><h1>'+escape(report.title)+'</h1>'+report.meta.map(line=>'<p>'+escape(line)+'</p>').join('')+
  tables+'<footer>Elaborado por ____________________ &nbsp;&nbsp; Conferido por ____________________</footer></body></html>';
}

export default function RhFormalReports({token,period,company}:{token:string;period:string;company:string}){
 const [kind,setKind]=useState<Kind>('salarial'),[report,setReport]=useState<Report|null>(null);
 const [busy,setBusy]=useState(false),[error,setError]=useState('');
 const frame=useRef<HTMLIFrameElement>(null);
 async function request(word=false){
  setBusy(true);setError('');
  try {
   const params=new URLSearchParams({kind,period,...(company?{company}:{}),...(word?{format:'docx'}:{})});
   const r=await fetch(API+'/cis/rh/relatorios/documento?'+params,{headers:{Authorization:'Bearer '+token,
    Accept:word?'application/vnd.openxmlformats-officedocument.wordprocessingml.document, application/json':'application/json'}});
   if(!r.ok){const data=await r.json().catch(()=>({}));throw Error(data.message||'Não foi possível gerar o relatório.');}
   if(!word){setReport(await r.json());return;}
   const url=URL.createObjectURL(await r.blob());
   const link=document.createElement('a');link.href=url;link.download=kind+'-'+(kind==='efectivo'||kind==='movimentacao'?period.slice(0,4):period)+'.docx';link.click();
   setTimeout(()=>URL.revokeObjectURL(url),1000);
  }catch(e){setError((e as Error).message);}
  finally{setBusy(false);}
 }
 return <section className="rh-month-map" aria-label="Relatórios formais">
  <div className="rh-toolbar"><h3>Relatórios formais</h3><label className="cis-profile-field"><span>Relatório</span>
   <select value={kind} disabled={busy} onChange={e=>{setKind(e.target.value as Kind);setReport(null);setError('');}}>
    {Object.entries(labels).map(([key,label])=><option key={key} value={key}>{label}</option>)}
   </select></label></div>
  {kind==='efectivo'&&<p className="rh-note">O quadro apresenta o cadastro activo à data de emissão.</p>}
  {kind==='movimentacao'&&<p className="rh-note">O relatório abrange o ano {period.slice(0,4)}.</p>}
  <div className="cis-prop-actions">
   <button type="button" className="rh-primary" disabled={busy} onClick={()=>void request()}>Pré-visualizar</button>
   <button type="button" className="cis-edit-action" disabled={busy||!report} onClick={()=>frame.current?.contentWindow?.print()}>Imprimir / Guardar PDF</button>
   <button type="button" className="cis-edit-action" disabled={busy} onClick={()=>void request(true)}>Descarregar Word</button>
  </div>
  {busy&&<p role="status">A preparar o relatório…</p>}
  {error&&<p role="alert" className="cis-table-error">{error}</p>}
  {report&&<iframe ref={frame} title={report.title} srcDoc={printable(report)} style={{width:'100%',minHeight:520,border:'1px solid #d6d0df',marginTop:12}}/>}
 </section>;
}
