// Documentos do CIS em PDF para descarregar ou anexar às mensagens.
import {toCanvas} from 'html-to-image';
import {jsPDF} from 'jspdf';

const LIMIT=6_500_000; // a extensão aceita até ~7,5 MB em data URL
// Largura fixa do documento ao gerar o PDF: uma folha A4 (210 mm) a 96 ppp. Assim as tabelas têm
// sempre o mesmo tamanho, seja qual for o ecrã de onde se gera.
const A4_PX=794;

function toBase64(buf:ArrayBuffer){
 const bytes=new Uint8Array(buf);let bin='';
 for(let i=0;i<bytes.length;i+=0x8000)bin+=String.fromCharCode(...bytes.subarray(i,i+0x8000));
 return btoa(bin);
}

export type PdfLayout='paginated'|'continuous';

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
export const fileName=(s:string,ext='pdf')=>s.normalize('NFC').replace(/[^\p{L}\p{M}\p{N}_.-]+/gu,'_').replace(/_+/g,'_')+'.'+ext;
