// CIS WhatsApp — corre DENTRO do WhatsApp Web.
// Recebe uma mensagem já preparada pelo CIS (a página foi aberta em /send?phone=…&text=…),
// confirma que a sessão está iniciada, carrega em Enviar e verifica o visto de enviada.
// Os selectores do WhatsApp Web mudam com o tempo: estão todos aqui, com alternativas.
(() => {
  if (window.__cisWa) return; window.__cisWa = true;

  const SEL = {
    ready: ['#pane-side', '[data-testid="chat-list"]', 'div[aria-label="Lista de conversas"]', 'div[aria-label="Chat list"]', '#side'],
    qr: ['canvas[aria-label*="QR" i]', '[data-testid="qrcode"]', 'div[data-ref] canvas', '[data-ref]'],
    compose: ['footer div[contenteditable="true"][role="textbox"]', 'footer div[contenteditable="true"]', 'div[contenteditable="true"][data-tab="10"]'],
    send: ['button[aria-label="Enviar"]', 'button[aria-label="Send"]', '[role="button"][aria-label="Enviar"]', '[role="button"][aria-label="Send"]',
      'span[data-icon="wds-ic-send-filled"]', 'span[data-icon="send"]', 'span[data-icon="send-light"]', '[data-testid="send"]', '[data-testid="compose-btn-send"]'],
    dialog: ['div[role="dialog"]', '[data-animate-modal-popup="true"]'],
    outgoing: ['div.message-out', '[data-testid="msg-container"] .message-out'],
    // Ecrã de pré-visualização de imagem (abre depois de colar a imagem na conversa).
    caption: ['div[contenteditable="true"][aria-label*="legenda" i]', 'div[contenteditable="true"][aria-label*="caption" i]', 'div[contenteditable="true"][aria-placeholder*="legenda" i]', 'div[contenteditable="true"][aria-placeholder*="caption" i]'],
    outImage: ['img[src^="blob:"]', 'img[src^="data:"]', '[data-testid="image-thumb"]', 'div[role="button"][aria-label*="imagem" i]', 'div[role="button"][aria-label*="image" i]'],
  };
  const INVALID = /(inv[aá]lid|invalid|n[aã]o est[aá] no whatsapp|not on whatsapp|isn.t on whatsapp)/i;
  const q = (list, root = document) => { for (const s of list) { const el = root.querySelector(s); if (el) return el; } return null; };
  const qa = (list, root = document) => { for (const s of list) { const els = root.querySelectorAll(s); if (els.length) return [...els]; } return []; };
  const sleep = ms => new Promise(r => setTimeout(r, ms));
  // Elemento clicável do botão (o WhatsApp usa <button> ou <div role="button"> com um ícone dentro).
  const clickable = el => el ? (el.closest('button,[role="button"]') || el) : null;
  const disabled = el => !!el && (el.disabled || el.getAttribute('aria-disabled') === 'true');
  // Clique «completo»: alguns botões do WhatsApp só reagem a pointer/mouse down+up, não a .click().
  function press(el) {
    const r = el.getBoundingClientRect();
    const o = {bubbles: true, cancelable: true, view: window, clientX: r.left + r.width / 2, clientY: r.top + r.height / 2, button: 0};
    for (const t of ['pointerdown', 'mousedown', 'pointerup', 'mouseup']) {
      const E = t.startsWith('pointer') && window.PointerEvent ? PointerEvent : MouseEvent;
      el.dispatchEvent(new E(t, {...o, pointerType: 'mouse', isPrimary: true}));
    }
    el.click();
  }
  // Acção real (isTrusted) pedida ao serviço da extensão.
  const trusted = action => new Promise(res => {
    try { chrome.runtime.sendMessage({type: 'cis-wa-trusted', action}, r => res(r || {ok: false, error: chrome.runtime.lastError?.message})); }
    catch (e) { res({ok: false, error: String(e)}); }
  });
  const center = el => { const r = el.getBoundingClientRect(); return {x: Math.round(r.left + r.width / 2), y: Math.round(r.top + r.height / 2)}; };
  // Diagnóstico curto do ecrã (botões e ícones visíveis) para quando o envio falha.
  function diag() {
    const vis = el => el.offsetParent !== null;
    const btns = [...document.querySelectorAll('button[aria-label],[role="button"][aria-label]')].filter(vis).map(b => b.getAttribute('aria-label')).filter(Boolean);
    const icons = [...document.querySelectorAll('span[data-icon]')].filter(vis).map(s => s.getAttribute('data-icon'));
    const uniq = a => [...new Set(a)].slice(-12).join(', ');
    return `botões: ${uniq(btns)} | ícones: ${uniq(icons)}`;
  }
  // Enter no editor (o WhatsApp envia com Enter na caixa de escrita e na legenda da imagem).
  function enter(el) {
    el.focus();
    for (const t of ['keydown', 'keypress', 'keyup']) el.dispatchEvent(new KeyboardEvent(t, {key: 'Enter', code: 'Enter', keyCode: 13, which: 13, bubbles: true, cancelable: true}));
  }

  function state() {
    if (q(SEL.ready)) return 'ready';
    if (q(SEL.qr)) return 'login';
    return 'loading';
  }

  async function waitFor(fn, ms) {
    const end = Date.now() + ms;
    while (Date.now() < end) { const v = fn(); if (v) return v; await sleep(400); }
    return null;
  }

  const norm = s => (s || '').replace(/\s+/g, ' ').trim();
  // Texto sem formatação do WhatsApp, emojis e espaços, para comparar o enviado com o mostrado.
  const plain = s => (s || '').normalize('NFC')
    .replace(/[\p{Extended_Pictographic}\u{1F1E6}-\u{1F1FF}\u{1F3FB}-\u{1F3FF}\uFE0F\u200D\u20E3]/gu, '')
    .replace(/[*_~`]/g, '').replace(/\s+/g, ' ').trim().toLowerCase();

  async function run(job) {
    // 1) Sessão: esperar pela página principal ou pelo código QR.
    const st = await waitFor(() => { const s = state(); return s === 'loading' ? null : s; }, 60000);
    if (st === 'login') return {status: 'login_required'};
    if (!st) return {status: 'error', detail: 'O WhatsApp Web não carregou a tempo.'};

    // 2) Conversa aberta com o texto preenchido, ou aviso de número inválido.
    const res = await waitFor(() => {
      const d = q(SEL.dialog);
      if (d && INVALID.test(d.textContent || '')) return {invalid: d};
      const c = q(SEL.compose);
      if (c && norm(c.textContent).length > 0) return {compose: c};
      return null;
    }, 40000);
    if (!res) return {status: 'error', detail: 'A conversa não abriu (verifique o número).'};
    if (res.invalid) {
      const ok = res.invalid.querySelector('button'); if (ok) ok.click();
      return {status: 'error', detail: 'Número inválido ou sem WhatsApp.'};
    }

    if (job.image) return sendImage(job, res.compose); // imagem ou documento PDF

    // 3) Enviar.
    const existing = new Set(qa(SEL.outgoing));
    const btn = await waitFor(() => { const b = clickable(q(SEL.send, document.querySelector('footer') || document)); return b && !disabled(b) ? b : null; }, 10000);
    if (btn) press(btn); else enter(res.compose);

    // 4) Confirmar. O WhatsApp mostra *negrito*/_itálico_ sem os símbolos e os emojis como imagens,
    //    por isso compara-se só o texto «simples» (letras, números, pontuação básica).
    const want = plain(job.text).slice(0, 40);
    const findMine = () => {
      const outs = qa(SEL.outgoing).slice(-6).reverse();
      return outs.find(el => {
        const got = plain(el.innerText || el.textContent);
        return got && (got.includes(want.slice(0, 25)) || (!existing.has(el) && want.startsWith(got.slice(0, 25))));
      }) || null;
    };
    const composeEmpty = () => { const c = q(SEL.compose); return !c || norm(c.textContent) === ''; };

    // O WhatsApp aceitou o envio quando a caixa de escrita esvazia ou a mensagem aparece.
    let accepted = await waitFor(() => (composeEmpty() || findMine()) ? true : null, 4000);
    if (!accepted) { const c = q(SEL.compose); if (c) enter(c); accepted = await waitFor(() => (composeEmpty() || findMine()) ? true : null, 6000); }
    if (!accepted) { const c = q(SEL.compose); if (c) { c.focus(); await trusted({kind: 'enter'}); } accepted = await waitFor(() => (composeEmpty() || findMine()) ? true : null, 8000); }
    if (!accepted) { const b = clickable(q(SEL.send, document.querySelector('footer') || document)); if (b) { await trusted({kind: 'click', ...center(b)}); accepted = await waitFor(() => (composeEmpty() || findMine()) ? true : null, 8000); } }
    if (!accepted) return {status: 'error', detail: 'O texto ficou na caixa de escrita: a mensagem não saiu. ' + diag()};

    const mine = await waitFor(findMine, 15000);
    if (!mine) return {status: 'sent', detail: 'Enviada (confirmação visual não encontrada na conversa).'};
    const delivered = await waitFor(() => {
      const el = findMine() || mine;
      if (el.querySelector('span[data-icon="msg-time"], [data-icon*="clock" i]')) return null; // ainda a enviar
      return true;
    }, 30000);
    return delivered ? {status: 'sent'} : {status: 'sent', detail: 'Enviada; a aguardar rede (relógio no WhatsApp).'};
  }


  function dataUrlToFile(img) {
    const [head, b64] = String(img.dataUrl).split(',');
    const type = (head.match(/data:([^;]+)/) || [])[1] || img.type || 'image/jpeg';
    const bin = atob(b64); const bytes = new Uint8Array(bin.length);
    for (let i = 0; i < bin.length; i++) bytes[i] = bin.charCodeAt(i);
    return new File([bytes], img.name || (type === 'application/pdf' ? 'documento.pdf' : 'imagem.jpg'), {type});
  }

  // Caixa de legenda = editor que aparece depois de colar e que não é a caixa de escrita da conversa.
  const captionBox = compose => {
    const byLabel = q(SEL.caption);
    if (byLabel && byLabel !== compose) return byLabel;
    const all = [...document.querySelectorAll('div[contenteditable="true"]')].filter(el => el !== compose && !el.closest('footer') && !el.closest('#side') && el.offsetParent !== null);
    return all.length ? all[all.length - 1] : null;
  };
  // Botão Enviar do ecrã de pré-visualização: o mais próximo da caixa de legenda.
  const previewSend = cap => {
    for (let el = cap; el && el !== document.body; el = el.parentElement) {
      const b = clickable(q(SEL.send, el));
      if (b && !b.closest('footer') && b.offsetParent !== null) return b;
    }
    return null;
  };

  async function sendImage(job, compose) {
    const file = dataUrlToFile(job.image);
    const before = new Set(qa(SEL.outgoing));
    // Colar a imagem na conversa (como Ctrl+V); se não abrir, larga-a sobre a conversa.
    compose.focus();
    const dt = new DataTransfer(); dt.items.add(file);
    compose.dispatchEvent(new ClipboardEvent('paste', {clipboardData: dt, bubbles: true, cancelable: true}));
    let cap = await waitFor(() => captionBox(compose), 8000);
    if (!cap) {
      const target = document.querySelector('#main') || compose;
      const dt2 = new DataTransfer(); dt2.items.add(file);
      for (const t of ['dragenter', 'dragover', 'drop']) target.dispatchEvent(new DragEvent(t, {dataTransfer: dt2, bubbles: true, cancelable: true}));
      cap = await waitFor(() => captionBox(compose), 8000);
    }
    if (!cap) return {status: 'error', detail: 'O WhatsApp Web não abriu a pré-visualização do anexo. ' + diag()};

    // O WhatsApp pode transportar a mensagem da conversa para a legenda do anexo.
    // Compara o texto visível, incluindo as quebras entre os blocos do editor.
    const captionText = () => plain(cap.innerText || cap.textContent);
    const expectedCaption = plain(job.text);
    if (captionText() !== expectedCaption) {
      cap.focus();
      const selection = window.getSelection();
      if (!selection) return {status: 'error', detail: 'Não foi possível seleccionar a legenda do anexo.'};
      const range = document.createRange();
      range.selectNodeContents(cap);
      selection.removeAllRanges();
      selection.addRange(range);
      document.execCommand('insertText', false, job.text);
    }
    if (!await waitFor(() => captionText() === expectedCaption, 2000)) {
      return {status: 'error', detail: 'A legenda do anexo difere da mensagem preparada. Confira-a antes de enviar.'};
    }
    // Espera que a imagem esteja pronta (botão activo) e envia; se a pré-visualização não fechar,
    // tenta de novo com Enter na legenda e com um segundo clique.
    await sleep(600);
    const isClosed = () => (!cap.isConnected || cap.offsetParent === null) ? true : null;
    const btn = await waitFor(() => { const b = previewSend(cap); return b && !disabled(b) ? b : null; }, 10000);
    if (btn) press(btn); else enter(cap);
    let closed = await waitFor(isClosed, 8000);
    if (!closed && cap.isConnected) { enter(cap); closed = await waitFor(isClosed, 5000); }
    // O WhatsApp pode ignorar eventos simulados: Enter real na legenda e, por fim, clique real no botão.
    let how = btn ? 'clique' : 'enter';
    if (!closed && cap.isConnected) { cap.focus(); const r = await trusted({kind: 'enter'}); how = r.ok ? 'enter real' : 'enter real falhou (' + r.error + ')'; closed = await waitFor(isClosed, 8000); }
    if (!closed) { const b2 = previewSend(cap); if (b2) { const r = await trusted({kind: 'click', ...center(b2)}); how += r.ok ? ' + clique real' : ' + clique real falhou (' + r.error + ')'; closed = await waitFor(isClosed, 10000); } }
    if (!closed) return {status: 'error', detail: 'O anexo ficou na pré-visualização sem sair (' + how + '). ' + diag()};
    const isDoc = file.type === 'application/pdf';
    const label = isDoc ? 'PDF' : 'imagem';
    const mine = await waitFor(() => qa(SEL.outgoing).slice(-4).reverse().find(el => !before.has(el) && (isDoc || q(SEL.outImage, el))) || null, 20000);
    if (!mine) return {status: 'sent', detail: (isDoc ? 'PDF enviado' : 'Imagem enviada') + ' (confirmação visual não encontrada).'};
    const delivered = await waitFor(() => (mine.isConnected && mine.querySelector('span[data-icon="msg-time"]')) ? null : true, 60000);
    // Limpa o texto que tenha ficado na caixa de escrita da conversa (o /send?text= preenche-a).
    const c = q(SEL.compose); if (c && plain(c.textContent) === plain(job.text)) { c.focus(); document.execCommand('selectAll', false); document.execCommand('delete', false); }
    return delivered ? {status: 'sent', detail: 'Com ' + label + '.'} : {status: 'sent', detail: 'Com ' + label + '; a aguardar rede.'};
  }

  chrome.runtime.onMessage.addListener((msg, _sender, reply) => {
    if (msg?.type === 'cis-wa-state') { reply({state: state()}); return false; }
    if (msg?.type === 'cis-wa-run') { run(msg.job).then(reply, e => reply({status: 'error', detail: String(e?.message || e)})); return true; }
    return false;
  });
})();
