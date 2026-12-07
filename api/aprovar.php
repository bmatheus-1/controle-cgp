<?php
// Página pública de assinatura/aprovação da diretoria.
// Não exige login — o token da URL É a autenticação.
$token = isset($_GET['t']) ? preg_replace('/[^a-f0-9]/', '', $_GET['t']) : '';
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<meta http-equiv="Cache-Control" content="no-cache, no-store, must-revalidate">
<title>Aprovação da Diretoria — Minha Empresa</title>
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
<link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap" rel="stylesheet">
<style>
    * { margin: 0; padding: 0; box-sizing: border-box; }
    :root {
        --primary: #0F3B5C; --secondary: #1B4F72; --success: #10B981; --danger: #EF4444;
        --gray-50: #F8FAFC; --gray-200: #E2E8F0; --gray-400: #94A3B8; --gray-600: #475569; --gray-800: #1E293B;
    }
    body { font-family: 'Inter', system-ui, sans-serif; background: #EEF2F6; color: var(--gray-800); padding: 18px; min-height: 100vh; }
    .wrap { max-width: 620px; margin: 0 auto; }
    .head {
        background: linear-gradient(135deg, var(--primary), var(--secondary)); color: #fff;
        border-radius: 16px; padding: 22px 24px; box-shadow: 0 10px 30px rgba(0,0,0,.12); margin-bottom: 16px;
    }
    .head h1 { font-size: 1.15rem; display: flex; align-items: center; gap: 9px; }
    .head p { font-size: .82rem; opacity: .85; margin-top: 5px; }
    .card { background: #fff; border: 1px solid var(--gray-200); border-radius: 16px; padding: 22px; box-shadow: 0 4px 14px rgba(0,0,0,.06); margin-bottom: 14px; }
    .badge { display: inline-block; font-size: .68rem; font-weight: 800; text-transform: uppercase; letter-spacing: .5px; background: #DBEAFE; color: #1D4ED8; padding: 3px 10px; border-radius: 50px; }
    .titulo { font-size: 1.25rem; font-weight: 800; margin: 10px 0 4px; }
    .meta { font-size: .78rem; color: var(--gray-600); display: flex; gap: 12px; flex-wrap: wrap; margin-bottom: 6px; }
    .bloco { margin-top: 14px; }
    .bloco h4 { font-size: .68rem; font-weight: 800; text-transform: uppercase; letter-spacing: .5px; color: var(--primary); margin-bottom: 5px; }
    .bloco .txt { font-size: .92rem; line-height: 1.6; color: var(--gray-800); white-space: pre-wrap; background: var(--gray-50); border: 1px solid var(--gray-200); border-radius: 10px; padding: 12px 14px; }
    .gal { display: flex; gap: 8px; flex-wrap: wrap; margin-top: 6px; }
    .gal img { width: 96px; height: 96px; object-fit: cover; border-radius: 8px; border: 1px solid var(--gray-200); cursor: zoom-in; }
    label { display: block; font-size: .72rem; font-weight: 800; text-transform: uppercase; letter-spacing: .5px; color: var(--gray-600); margin-bottom: 6px; }
    textarea { width: 100%; padding: 11px 13px; border: 1px solid var(--gray-200); border-radius: 10px; font-family: inherit; font-size: .92rem; resize: vertical; min-height: 70px; }
    .sig-wrap { border: 2px dashed var(--gray-400); border-radius: 12px; background: #fff; touch-action: none; }
    canvas { display: block; width: 100%; height: 170px; border-radius: 12px; }
    .sig-actions { display: flex; justify-content: space-between; align-items: center; margin-top: 6px; }
    .link-limpar { background: none; border: none; color: var(--gray-600); font-size: .78rem; cursor: pointer; text-decoration: underline; }
    .botoes { display: flex; gap: 12px; margin-top: 18px; flex-wrap: wrap; }
    .btn { flex: 1; min-width: 160px; border: none; border-radius: 50px; padding: 15px; font-weight: 800; font-size: .95rem; cursor: pointer; color: #fff; display: inline-flex; align-items: center; justify-content: center; gap: 8px; font-family: inherit; }
    .btn-ok { background: linear-gradient(135deg, var(--success), #047857); }
    .btn-no { background: linear-gradient(135deg, var(--danger), #B91C1C); }
    .btn:disabled { opacity: .55; }
    .estado { text-align: center; padding: 60px 24px; }
    .estado i { font-size: 3.4rem; display: block; margin-bottom: 16px; }
    .ok-final i { color: var(--success); }
    .no-final i { color: var(--danger); }
    .err i { color: var(--gray-400); }
    .rodape { text-align: center; font-size: .7rem; color: var(--gray-400); margin-top: 10px; }
    .lb { display: none; position: fixed; inset: 0; background: rgba(0,0,0,.9); z-index: 99; justify-content: center; align-items: center; padding: 24px; }
    .lb.open { display: flex; } .lb img { max-width: 100%; max-height: 100%; border-radius: 8px; }
</style>
</head>
<body>
<div class="wrap">
    <div class="head">
        <h1><i class="fas fa-file-signature"></i> Aprovação da Diretoria</h1>
        <p>Sistema de Chamados — Sugestões de Melhoria do HUB · Minha Empresa</p>
    </div>
    <div id="app"><div class="estado"><i class="fas fa-spinner fa-spin"></i> Carregando...</div></div>
    <div class="rodape">Este link é pessoal e de uso único. A decisão fica registrada com data, hora e IP.</div>
</div>
<div class="lb" id="lb" onclick="this.classList.remove('open')"><img id="lbImg" src="" alt=""></div>

<script>
const TOKEN = <?php echo json_encode($token); ?>;
// Endereço da API do sistema de chamados (fica no servidor da Empresa).
// Este arquivo pode ser hospedado em QUALQUER domínio (ex: SEU-DOMINIO) —
// a API já libera CORS (Access-Control-Allow-Origin: *).
const API = 'api_hub_sugestoes.php';
let sug = null;
let assinou = false;

function esc(s){return String(s==null?'':s).replace(/[&<>"']/g,m=>({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[m]));}
function fmt(d){ if(!d) return '—'; const x=new Date(String(d).replace(' ','T')); return isNaN(x)?'—':x.toLocaleDateString('pt-BR')+' '+x.toLocaleTimeString('pt-BR',{hour:'2-digit',minute:'2-digit'}); }
const PRIO={baixa:'Baixa',media:'Média',alta:'Alta',urgente:'Urgente'};

async function init(){
    if(!TOKEN){ return erro('Link inválido.'); }
    let r;
    try { r = await fetch(`${API}?route=aprovacao_publica&t=${TOKEN}`); }
    catch(e){ return erro('Sem conexão. Tente novamente.'); }
    let data=null; try{ data=await r.json(); }catch(e){}
    if(data && data.ja_respondido){
        return finalEstado(data.status==='aprovada'?'ok':'no',
            data.status==='aprovada'?'Esta sugestão já foi APROVADA.':'Esta sugestão já foi REPROVADA.',
            data.quem, data.etapa);
    }
    if(!r.ok || !data || data.error){ return erro((data && data.error) || 'Link inválido ou expirado.'); }
    sug = data;
    render();
}

function erro(msg){ document.getElementById('app').innerHTML = `<div class="card estado err"><i class="fas fa-link-slash"></i><h3>${esc(msg)}</h3></div>`; }
function finalEstado(cls,msg,quem,etapa){
    const papel = etapa==='coordenador' ? 'Coordenador(a)' : 'Diretor(a)';
    document.getElementById('app').innerHTML = `<div class="card estado ${cls==='ok'?'ok-final':'no-final'}">
        <i class="fas fa-circle-${cls==='ok'?'check':'xmark'}"></i>
        <h3>${esc(msg)}</h3>
        ${quem?`<p style="margin-top:8px;color:var(--gray-600);font-size:.85rem;">${papel}: <strong>${esc(quem)}</strong></p>`:''}
        ${(cls==='ok' && etapa==='coordenador')?`<p style="margin-top:6px;color:var(--gray-600);font-size:.82rem;">A sugestão segue agora para a assinatura da diretoria.</p>`:''}
        <p style="margin-top:6px;color:var(--gray-400);font-size:.78rem;">Pode fechar esta página.</p>
    </div>`;
}

function render(){
    const s=sug;
    document.getElementById('app').innerHTML = `
    <div class="card">
        <span class="badge">${esc(s.id)}</span>
        <div class="titulo">${esc(s.titulo)}</div>
        <div class="meta">
            <span><i class="fas fa-user"></i> ${esc(s.criado_por||'—')}</span>
            <span><i class="fas fa-calendar"></i> ${fmt(s.data_criacao)}</span>
            ${s.categoria?`<span><i class="fas fa-tag"></i> ${esc(s.categoria)}</span>`:''}
            ${s.modulo?`<span><i class="fas fa-cube"></i> ${esc(s.modulo)}</span>`:''}
            <span><i class="fas fa-flag"></i> ${PRIO[s.prioridade]||s.prioridade}</span>
        </div>
        <div class="bloco"><h4>Sugestão</h4><div class="txt">${esc(s.descricao)}</div></div>
        ${s.problema_atual?`<div class="bloco"><h4>Problema atual</h4><div class="txt">${esc(s.problema_atual)}</div></div>`:''}
        ${s.beneficio?`<div class="bloco"><h4>Benefício esperado</h4><div class="txt">${esc(s.beneficio)}</div></div>`:''}
        ${(s.anexos&&s.anexos.length)?`<div class="bloco"><h4>Anexos (${s.anexos.length})</h4><div class="gal">${s.anexos.map(a=>`<img src="${a.base64}" onclick="verImg('${a.base64.replace(/'/g,"\\'")}')">`).join('')}</div></div>`:''}
    </div>

    <div class="card">
        <p style="font-size:.9rem;margin-bottom:14px;">
            ${s.etapa==='coordenador'
                ? `Você está avaliando esta sugestão como <strong>coordenador(a) da área</strong> (${esc(s.quem||'')}). Sua aprovação libera a assinatura da diretoria.`
                : `Você está avaliando esta sugestão como <strong>${esc(s.quem||'Diretoria')}</strong>. O coordenador da área já aprovou.`}
        </p>
        <div class="bloco">
            <label>Assinatura (desenhe com o dedo/mouse) — opcional</label>
            <div class="sig-wrap"><canvas id="sig"></canvas></div>
            <div class="sig-actions">
                <span style="font-size:.72rem;color:var(--gray-400);">A assinatura vai junto no comprovante enviado ao T.I.</span>
                <button class="link-limpar" onclick="limparSig()">limpar</button>
            </div>
        </div>
        <div class="bloco" id="motivoWrap" style="display:none;">
            <label>Motivo da reprovação <span style="color:var(--danger)">*</span></label>
            <textarea id="motivo" placeholder="Explique por que não deve seguir agora."></textarea>
        </div>
        <div class="bloco">
            <label>Observação (opcional)</label>
            <textarea id="obs" placeholder="Condições, prazo, prioridade..."></textarea>
        </div>
        <div class="botoes">
            <button class="btn btn-no" id="btnNo" onclick="decidir('reprovar')"><i class="fas fa-xmark"></i> Reprovar</button>
            <button class="btn btn-ok" id="btnOk" onclick="decidir('aprovar')"><i class="fas fa-check"></i> Aprovar</button>
        </div>
    </div>`;
    initCanvas();
}

// ---- canvas de assinatura ----
let ctx, drawing=false, last=null;
function initCanvas(){
    const cv=document.getElementById('sig');
    const rect=cv.getBoundingClientRect();
    cv.width=rect.width*2; cv.height=170*2;
    ctx=cv.getContext('2d'); ctx.scale(2,2);
    ctx.lineWidth=2.2; ctx.lineCap='round'; ctx.strokeStyle='#0F3B5C';
    const pos=e=>{ const r=cv.getBoundingClientRect(); const p=e.touches?e.touches[0]:e; return {x:p.clientX-r.left, y:p.clientY-r.top}; };
    const start=e=>{ drawing=true; assinou=true; last=pos(e); e.preventDefault(); };
    const move=e=>{ if(!drawing) return; const p=pos(e); ctx.beginPath(); ctx.moveTo(last.x,last.y); ctx.lineTo(p.x,p.y); ctx.stroke(); last=p; e.preventDefault(); };
    const end=()=>{ drawing=false; };
    cv.addEventListener('mousedown',start); cv.addEventListener('mousemove',move); window.addEventListener('mouseup',end);
    cv.addEventListener('touchstart',start,{passive:false}); cv.addEventListener('touchmove',move,{passive:false}); cv.addEventListener('touchend',end);
}
function limparSig(){ const cv=document.getElementById('sig'); ctx.clearRect(0,0,cv.width,cv.height); assinou=false; }
function assinaturaDataUrl(){
    if(!assinou) return null;
    const cv=document.getElementById('sig');
    // fundo branco
    const tmp=document.createElement('canvas'); tmp.width=cv.width; tmp.height=cv.height;
    const t=tmp.getContext('2d'); t.fillStyle='#fff'; t.fillRect(0,0,tmp.width,tmp.height); t.drawImage(cv,0,0);
    return tmp.toDataURL('image/png');
}

async function decidir(decisao){
    if(decisao==='reprovar'){
        document.getElementById('motivoWrap').style.display='block';
        const mv=document.getElementById('motivo');
        if(!mv.value.trim()){ mv.focus(); mv.style.borderColor='var(--danger)'; return; }
    }
    const msgConfirma = decisao==='aprovar'
        ? (sug.etapa==='coordenador' ? 'Confirmar sua APROVAÇÃO como coordenador(a)? Isso libera a assinatura da diretoria.' : 'Confirmar APROVAÇÃO desta sugestão? A decisão é registrada e enviada ao T.I.')
        : null;
    if(decisao==='aprovar' && !confirm(msgConfirma)) return;
    const btnOk=document.getElementById('btnOk'), btnNo=document.getElementById('btnNo');
    btnOk.disabled=true; btnNo.disabled=true;
    const payload={
        t: TOKEN, decisao,
        motivo: (document.getElementById('motivo')||{}).value ? document.getElementById('motivo').value.trim() : '',
        observacao: document.getElementById('obs').value.trim(),
        assinatura_img: assinaturaDataUrl()
    };
    try{
        const r=await fetch(`${API}?route=aprovacao_publica`,{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify(payload)});
        const data=await r.json();
        if(!r.ok || data.error) throw new Error(data.error||'Erro ao registrar.');
        finalEstado(decisao==='aprovar'?'ok':'no',
            decisao==='aprovar'?'Aprovação registrada. Obrigado!':'Reprovação registrada.', sug.quem, sug.etapa);
    }catch(e){
        alert('Erro: '+e.message);
        btnOk.disabled=false; btnNo.disabled=false;
    }
}

function verImg(src){ document.getElementById('lbImg').src=src; document.getElementById('lb').classList.add('open'); }
init();
</script>
</body>
</html>
