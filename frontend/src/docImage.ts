// Documentos do CIS em PDF para descarregar ou anexar às mensagens.
import {toCanvas} from 'html-to-image';
import {jsPDF,AcroFormListBox} from 'jspdf';

const LIMIT=6_500_000; // a extensão aceita até ~7,5 MB em data URL
// Largura fixa do documento ao gerar o PDF: uma folha A4 (210 mm) a 96 ppp. Assim as tabelas têm
// sempre o mesmo tamanho, seja qual for o ecrã de onde se gera.
const A4_PX=794;

function toBase64(buf:ArrayBuffer){
 const bytes=new Uint8Array(buf);let bin='';
 for(let i=0;i<bytes.length;i+=0x8000)bin+=String.fromCharCode(...bytes.subarray(i,i+0x8000));
 return btoa(bin);
}

export type PdfLayout='scroll'|'paginated'|'continuous';

type Region={top:number;bottom:number;headTop:number;headBottom:number};

/** Pontos onde a página pode ser cortada (início de linhas, títulos e blocos) e tabelas com cabeçalho. */
function layoutOf(el:HTMLElement){
 const base=el.getBoundingClientRect().top;
 const y=(n:Element)=>n.getBoundingClientRect().top-base;
 const cuts=new Set<number>();
 el.querySelectorAll('tr, h1, h2, h3, h4, header, section, footer, dl > div, .cis-evidence-summary, p').forEach(n=>cuts.add(Math.round(y(n))));
 const tables:Region[]=[];
 el.querySelectorAll('table').forEach(t=>{
  const head=t.querySelector('thead');if(!head)return;
  const r=t.getBoundingClientRect(),h=head.getBoundingClientRect();
  tables.push({top:r.top-base,bottom:r.bottom-base,headTop:h.top-base,headBottom:h.bottom-base});
 });
 return {cuts:[...cuts].sort((a,b)=>a-b),tables};
}

/**
 * Converte o documento em PDF: A4 vertical com várias páginas (cortes só entre linhas, cabeçalho das
 * tabelas repetido na página seguinte e «Página X de Y») ou numa única página com altura variável.
 */
export async function documentPdf(el:HTMLElement,title:string,layout:PdfLayout='paginated'):Promise<string>{
 // Extractos: largura A4 fixa e todas as linhas visíveis (sem a caixa com scroll do ecrã) durante a captura.
 const saved=el.getAttribute('style');
 const a4=el.classList.contains('cis-evidence');
 el.classList.add('cis-doc-capture');
 if(a4){el.style.width=A4_PX+'px';el.style.maxWidth='none';}
 await new Promise(r=>requestAnimationFrame(()=>r(null)));
 try{
  if(layout==='scroll')return await scrollPdf(el,title);
  const {cuts,tables}=layoutOf(el);
  const opts={backgroundColor:'#ffffff',cacheBust:true,width:el.offsetWidth,height:el.scrollHeight,style:{margin:'0',transform:'none',boxShadow:'none',borderRadius:'0'}};
  for(const [pixelRatio,quality] of [[2,0.9],[1.6,0.85],[1.3,0.8]] as const){
   const canvas=await toCanvas(el,{...opts,pixelRatio});
   const k=canvas.width/el.offsetWidth; // px do canvas por px do documento
   const margin=10,footerMm=7,pageW=210-2*margin,pageH=297-2*margin-footerMm;
   const pxPerMm=canvas.width/pageW;
   const fullHeight=canvas.height/pxPerMm+2*margin;
   // jsPDF limita as dimensões da página a 14.400 pontos (5.080 mm).
   if(layout==='continuous'&&fullHeight>5079)throw new Error('O extracto excede o limite de uma página. Escolha «A4 vertical» ou reduza o período.');
   const pdf=new jsPDF({orientation:'portrait',unit:'mm',format:layout==='continuous'?[210,Math.max(210,fullHeight)]:'a4',compress:true});
   pdf.setProperties({title,creator:'CIS · Powered by WiSync'});
   const draw=(sy:number,h:number,dy:number)=>{
    const part=document.createElement('canvas');part.width=canvas.width;part.height=Math.max(1,Math.round(h));
    const ctx=part.getContext('2d')!;ctx.fillStyle='#fff';ctx.fillRect(0,0,part.width,part.height);
    ctx.drawImage(canvas,0,sy,canvas.width,h,0,0,canvas.width,h);
    pdf.addImage(part.toDataURL('image/jpeg',quality),'JPEG',margin,dy,pageW,h/pxPerMm,undefined,'FAST');
   };
   if(layout==='continuous'){draw(0,canvas.height,margin);}
   else{
    const pageCap=pageH*pxPerMm; // altura útil da página, em px do canvas
    let y=0,page=0;
    while(y<canvas.height-1){
     // Tabela que continua nesta página: repete o cabeçalho no topo.
     const cont=page>0?tables.find(t=>y/k>t.headBottom+1&&y/k<t.bottom-1):undefined;
     const headH=cont?(cont.headBottom-cont.headTop)*k:0;
     const avail=pageCap-headH;
     let end=Math.min(canvas.height,y+avail);
     if(end<canvas.height){
      // Corta no último ponto seguro (início de linha ou bloco) que caiba, sem deixar a página quase vazia.
      const safe=cuts.map(c=>c*k).filter(c=>c>y+avail*0.25&&c<=end);
      if(safe.length)end=safe[safe.length-1];
     }
     if(page>0)pdf.addPage();
     let dy=margin;
     if(cont){draw(cont.headTop*k,headH,dy);dy+=headH/pxPerMm;}
     draw(y,end-y,dy);
     y=end;page++;
    }
    const total=pdf.getNumberOfPages();
    for(let i=1;i<=total;i++){
     pdf.setPage(i);pdf.setFont('helvetica','normal');pdf.setFontSize(8);pdf.setTextColor(102,112,133);
     pdf.text(title,margin,297-margin+1);
     pdf.text('Página '+i+' de '+total,210-margin,297-margin+1,{align:'right'});
    }
   }
   const url='data:application/pdf;base64,'+toBase64(pdf.output('arraybuffer'));
   if(url.length<LIMIT)return url;
  }
  throw new Error('O documento é demasiado grande para enviar; reduza o período do extracto.');
 }finally{
  el.classList.remove('cis-doc-capture');
  if(saved===null)el.removeAttribute('style');else el.setAttribute('style',saved);
 }
}

type Col={label:string;num:boolean;w:number};
/** Formata uma linha em colunas de largura fixa (letra monoespaçada). */
function line(cells:string[],cols:Col[]){
 return cols.map((c,i)=>{let v=(cells[i]??'').replace(/\s+/g,' ').trim();if(v.length>c.w)v=v.slice(0,Math.max(1,c.w-1))+'.';return c.num?v.padStart(c.w):v.padEnd(c.w);}).join(' ');
}
/** Cabeçalho em várias linhas: cada título quebra por palavras dentro da largura da coluna. */
function headLines(cols:Col[]){
 const parts=cols.map(c=>{const out:string[]=[];let cur='';for(const word of c.label.split(' ')){const w=word.length>c.w?word.slice(0,c.w):word;if(!cur)cur=w;else if((cur+' '+w).length<=c.w)cur+=' '+w;else{out.push(cur);cur=w;}}if(cur)out.push(cur);return out;});
 const n=Math.min(3,Math.max(1,...parts.map(p=>p.length)));
 return Array.from({length:n},(_,i)=>line(parts.map(p=>i===n-1?p.slice(i).join(' '):p[i]??''),cols));
}
/** Larguras das colunas (em caracteres) para caber na largura da página. */
function widths(head:string[],rows:string[][],num:boolean[],max:number):Col[]{
 const w=head.map((h,i)=>Math.max(Math.min(Math.max(...h.split(' ').map(x=>x.length)),12),...rows.map(r=>(r[i]??'').replace(/\s+/g,' ').trim().length),3));
 const room=max-(w.length-1);
 while(w.reduce((a,b)=>a+b,0)>room){const i=w.indexOf(Math.max(...w));if(w[i]<=4)break;w[i]--;}
 return head.map((label,i)=>({label,num:num[i],w:w[i]}));
}

/**
 * Uma única folha A4: o topo (cabeçalho, mutuário e totais) como no ecrã e cada tabela numa caixa de
 * tamanho fixo. Se as linhas não couberem, a caixa é uma lista com scroll dentro do PDF
 * (Adobe Reader, Chrome, Edge, Firefox); a folha nunca passa de uma página.
 */
async function scrollPdf(el:HTMLElement,title:string):Promise<string>{
 const base=el.getBoundingClientRect().top;
 const blocks=[...el.querySelectorAll<HTMLElement>('.cis-evidence-tbl')];
 const firstSection=blocks[0]?.closest('section')??null;
 const topEnd=firstSection?firstSection.getBoundingClientRect().top-base:el.scrollHeight;
 const canvas=await toCanvas(el,{backgroundColor:'#ffffff',cacheBust:true,width:el.offsetWidth,height:el.scrollHeight,pixelRatio:2,
  style:{margin:'0',transform:'none',boxShadow:'none',borderRadius:'0'}});
 const k=canvas.width/el.offsetWidth;
 const margin=10,pageW=210-2*margin;
 const pxPerMm=canvas.width/pageW;
 // Sem compressão: com ela o jsPDF grava mal o formulário (as listas com scroll).
 const pdf=new jsPDF({orientation:'portrait',unit:'mm',format:'a4'});
 pdf.setProperties({title,creator:'CIS · Powered by WiSync'});
 // Topo do documento (até à primeira tabela).
 const topH=Math.round(topEnd*k);
 const part=document.createElement('canvas');part.width=canvas.width;part.height=Math.max(1,topH);
 const ctx=part.getContext('2d')!;ctx.fillStyle='#fff';ctx.fillRect(0,0,part.width,part.height);ctx.drawImage(canvas,0,0,canvas.width,topH,0,0,canvas.width,topH);
 const topMm=topH/pxPerMm;
 pdf.addImage(part.toDataURL('image/jpeg',0.92),'JPEG',margin,margin,pageW,topMm,undefined,'FAST');
 // Tabelas lidas do documento.
 const specs=blocks.map(b=>{
  const t=b.querySelector('table')!;
  const head=[...t.querySelectorAll('thead th')].map(th=>(th as HTMLElement).innerText.replace(/\s+/g,' ').trim());
  const num=[...t.querySelectorAll('thead th')].map(th=>th.classList.contains('num'));
  const rows=[...t.querySelectorAll('tbody tr')].map(tr=>[...tr.querySelectorAll('td')].map(td=>(td as HTMLElement).innerText));
  const bodyNum=t.querySelector('tbody tr')?[...t.querySelectorAll('tbody tr:first-child td')].map(td=>td.classList.contains('num')):num;
  const name=(b.closest('section')?.querySelector('h2') as HTMLElement|null)?.innerText.trim()??'';
  return {name,head,num:head.map((_,i)=>num[i]||bodyNum[i]||false),rows};
 });
 const fs=6.6,charMm=fs*0.6*25.4/72,lineMm=fs*1.18*25.4/72;
 const maxChars=Math.floor(pageW/charMm);
 const footerMm=12,titleMm=5;
 const heads=specs.map(sp=>headLines(widths(sp.head,sp.rows,sp.num,maxChars)));
 let y=margin+topMm+2;
 const avail=297-margin-footerMm-y;
 // Altura de cada caixa: o que precisa, sem passar do espaço; o espaço em falta é dividido pelas tabelas grandes.
 const need=specs.map(s=>Math.max(1,s.rows.length)*lineMm+1.5);
 const fixed=heads.reduce((a,h)=>a+titleMm+h.length*lineMm+1.6+3,0);
 let room=avail-fixed;
 const boxes=need.slice();
 if(need.reduce((a,b)=>a+b,0)>room){
  const order=need.map((n,i)=>i).sort((a,b)=>need[a]-need[b]);
  let left=room,count=order.length;
  for(const i of order){const share=left/count;boxes[i]=Math.min(need[i],share);left-=boxes[i];count--;}
 }
 let scrolls=0;
 specs.forEach((s,ti)=>{
  pdf.setFont('helvetica','bold');pdf.setFontSize(8.5);pdf.setTextColor(16,24,40);
  pdf.text(s.name.toUpperCase(),margin,y+3.2);
  const cols=widths(s.head,s.rows,s.num,maxChars);
  const shown=Math.floor((boxes[ti]-1.5)/lineMm);
  const over=s.rows.length>shown;
  if(over){pdf.setFont('helvetica','normal');pdf.setFontSize(7);pdf.setTextColor(102,112,133);
   pdf.text(s.rows.length+' linhas · role dentro da tabela para ver todas',margin+pageW,y+3.2,{align:'right'});}
  y+=titleMm;
  const headMm=heads[ti].length*lineMm+1.6;
  pdf.setFillColor(242,244,247);pdf.rect(margin,y,pageW,headMm,'F');
  pdf.setFont('courier','bold');pdf.setFontSize(fs);pdf.setTextColor(16,24,40);
  heads[ti].forEach((h,i)=>pdf.text(h,margin+0.8,y+lineMm*(i+1)));
  y+=headMm;
  const h=Math.max(lineMm+1.5,boxes[ti]);
  pdf.setDrawColor(208,213,221);pdf.setLineWidth(0.2);pdf.rect(margin,y,pageW,h);
  const texts=s.rows.map(r=>line(r,cols));
  if(!texts.length){pdf.setFont('helvetica','normal');pdf.setFontSize(7);pdf.text('Sem registos.',margin+1,y+lineMm);}
  else if(!over){pdf.setFont('courier','normal');pdf.setFontSize(fs);pdf.setTextColor(16,24,40);
   texts.forEach((t,i)=>pdf.text(t,margin+0.8,y+lineMm*(i+1)));}
  else{
   const lb=new AcroFormListBox();
   lb.fieldName='tabela_'+(ti+1);lb.x=margin+0.3;lb.y=y+0.3;lb.width=pageW-0.6;lb.height=h-0.6;
   lb.fontName='courier';lb.fontSize=fs;lb.setOptions(texts);lb.showWhenPrinted=true;
   pdf.addField(lb);scrolls++;
  }
  y+=h+3;
 });
 // Rodapé.
 const foot=(el.querySelector('footer') as HTMLElement|null)?.innerText.replace(/\s+/g,' ').trim()??'';
 pdf.setFont('helvetica','normal');pdf.setFontSize(7);pdf.setTextColor(102,112,133);
 pdf.line(margin,297-margin-footerMm+2,210-margin,297-margin-footerMm+2);
 pdf.text(pdf.splitTextToSize(foot,pageW),margin,297-margin-footerMm+5.5);
 if(scrolls)pdf.text('As tabelas com muitas linhas têm scroll próprio (Adobe Reader, Chrome, Edge ou Firefox no computador).',margin,297-margin);
 if(scrolls){
  // O jsPDF não grava a fonte das listas: acrescenta-a (/DR) e pede ao leitor que desenhe as listas.
  // O número do objecto da fonte só existe depois de uma primeira geração.
  const root=(pdf.internal as unknown as {acroformPlugin:{acroFormDictionaryRoot:object}}).acroformPlugin.acroFormDictionaryRoot;
  const font=(pdf.internal as unknown as {getFont:(n:string,s:string)=>{id:string;objectNumber?:number}}).getFont('courier','normal');
  Object.defineProperty(root,'NeedAppearances',{value:'true',configurable:false,enumerable:false});
  Object.defineProperty(root,'DR',{get:()=>font.objectNumber?`<< /Font << /${font.id} ${font.objectNumber} 0 R >> >>`:undefined,configurable:false,enumerable:false});
  pdf.output('arraybuffer');
 }
 return 'data:application/pdf;base64,'+toBase64(pdf.output('arraybuffer'));
}

export const fileName=(s:string,ext='pdf')=>s.normalize('NFC').replace(/[^\p{L}\p{M}\p{N}_.-]+/gu,'_').replace(/_+/g,'_')+'.'+ext;
