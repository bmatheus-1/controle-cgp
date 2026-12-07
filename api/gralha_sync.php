<?php
// ============================================================
// SINCRONIZAÇÃO site-gralha -> CGP  (o site-gralha é o "validador")
// Arquivo: /cgp/gralha_sync.php  (junto do api_expedicao.php, que o inclui na rota gralha_sync)
//
// O que faz (a cada execução):
//  1) Entra na API do site-gralha com a conta de serviço de gralha_config.php e lê o calendário da marcenaria
//     (mês anterior + mês atual) e a lista "Em separação".
//  2) Compara, pelo número do pedido (producao.id_pedido), com os pedidos ABERTOS do CGP:
//       - CGP em EXPEDICAO  e o site-gralha já tem o pedido na marcenaria (fora da separação) -> PRODUZINDO
//       - CGP em PRODUZINDO e o site-gralha tem hora de conclusão                            -> CONCLUIDO (sem vaga)
//       - CGP em EXPEDICAO  e o site-gralha já concluiu (pulou a etapa)                      -> PRODUZINDO e CONCLUIDO
//  3) Só ANDA PARA A FRENTE. Nunca volta nem mexe em pedido que o CGP já concluiu/pausou/parou.
//     Divergências que ele não resolve sozinho (ex.: CGP diz PRODUZINDO mas o site-gralha ainda diz separação)
//     só aparecem no relatório.
//
// Segurança:
//  - Começa em modo MANUAL (só relatório). Quem liga o AUTOMÁTICO é um administrador, pelo painel (botão no
//    "Administração da marcenaria"); o modo fica salvo no banco (marcenaria_config.gralha_modo) e pode voltar ao manual.
//  - Trava de lote: se houver mais mudanças que  limite  numa execução, não grava nada e avisa.
//  - Trava de concorrência (GET_LOCK) e mudarStatus() com "somenteSe" (não briga com a tela de produção).
//  - A senha do site-gralha fica no servidor (banco, criptografada), definida no Painel Admin; nunca volta para o navegador.
// ============================================================

const GRALHA_API_PADRAO = 'https://sistema-externo.example/api';
const GRALHA_USUARIO_SISTEMA = 'Site Empresa (automático)';

// ---- Credenciais guardadas no banco, senha CRIPTOGRAFADA (AES-256-CBC + HMAC), chave derivada do segredo do CGP ----
// Se um dia trocar o CGP_TOKEN_SECRET, a senha salva deixa de abrir: é só digitar de novo no Painel Admin.
function gralhaChaveCripto() { return hash('sha256', CGP_TOKEN_SECRET . '|gralha-credenciais', true); }

function gralhaCifrar($texto) {
    if (!function_exists('openssl_encrypt') || !function_exists('random_bytes')) return null;
    $iv = random_bytes(16);
    $c = openssl_encrypt((string)$texto, 'aes-256-cbc', gralhaChaveCripto(), OPENSSL_RAW_DATA, $iv);
    if ($c === false) return null;
    return base64_encode(hash_hmac('sha256', $iv . $c, gralhaChaveCripto(), true) . $iv . $c);
}

function gralhaDecifrar($b64) {
    if (!function_exists('openssl_decrypt')) return null;
    $raw = base64_decode((string)$b64, true);
    if ($raw === false || strlen($raw) < 49) return null;
    $mac = substr($raw, 0, 32); $iv = substr($raw, 32, 16); $c = substr($raw, 48);
    if (!hash_equals(hash_hmac('sha256', $iv . $c, gralhaChaveCripto(), true), $mac)) return null;
    $t = openssl_decrypt($c, 'aes-256-cbc', gralhaChaveCripto(), OPENSSL_RAW_DATA, $iv);
    return $t === false ? null : $t;
}

// Configuração: valores do Painel Admin (banco) valem mais; o gralha_config.php é opcional (serve de reserva).
function gralhaConfig($pdo = null) {
    $c = ['usuario' => '', 'senha' => '', 'chave_cron' => '', 'limite' => 25, 'rastreio_intervalo' => 1];
    $arq = __DIR__ . '/gralha_config.php';
    if (is_file($arq)) {
        try {
            $f = include $arq;
        } catch (Throwable $e) {   // erro de sintaxe no gralha_config.php (PHP 7+): vira mensagem em vez de 500 mudo
            return ['__erro' => 'gralha_config.php com erro: ' . $e->getMessage()];
        }
        if (is_array($f)) $c = array_merge($c, $f);
    }
    if ($pdo) {
        $u = lerConfig($pdo, 'gralha_usuario');
        if ($u !== null && $u !== '') $c['usuario'] = $u;
        $s = lerConfig($pdo, 'gralha_senha');
        if ($s) { $d = gralhaDecifrar($s); if ($d !== null && $d !== '') $c['senha'] = $d; }
        $k = lerConfig($pdo, 'gralha_chave_cron');
        if ($k) $c['chave_cron'] = $k;
        $ka = lerConfig($pdo, 'gralha_chave_api');
        if ($ka) { $d = gralhaDecifrar($ka); if ($d !== null && $d !== '') $c['chave_api'] = $d; }
        $l = (int)lerConfig($pdo, 'gralha_limite', 0);
        if ($l > 0) $c['limite'] = $l;
        $iv = (int)lerConfig($pdo, 'gralha_rast_intervalo', 0);
        if ($iv > 0) $c['rastreio_intervalo'] = $iv;
    }
    return $c;
}

function gralhaConfigurado($cfg) {
    return is_array($cfg) && !isset($cfg['__erro']) && (!empty($cfg['chave_api']) || (!empty($cfg['usuario']) && !empty($cfg['senha'])));
}

// O site-gralha bloqueia login de automação (403 ACESSO_AUTOMATIZADO): o robô usa a chave de integração (cabeçalho X-API-Key)
// criada por um administrador do site-gralha. Internamente ela viaja no lugar do "token" com o prefixo "apikey:".
const GRALHA_PREFIXO_CHAVE = 'apikey:';

// Chamada HTTP simples (curl, ou file_get_contents se o servidor não tiver curl). Devolve status, dados (JSON) e erro.
function gralhaHttp($metodo, $url, $corpo = null, $token = null) {
    // Modo navegador (Conferir/Sincronizar no admin.html): quem consulta o site-gralha é o navegador, com a sessão já aberta lá.
    // Aqui o servidor só anota as URLs que faltam (pendentes) e usa as respostas que o navegador já trouxe ($pre).
    if (isset($GLOBALS['gralha_navegador']) && $metodo === 'GET') {
        if (isset($GLOBALS['gralha_navegador']['pre'][$url]) && is_array($GLOBALS['gralha_navegador']['pre'][$url])) {
            $x = $GLOBALS['gralha_navegador']['pre'][$url];
            return ['status' => (int)(isset($x['status']) ? $x['status'] : 0), 'dados' => isset($x['dados']) ? $x['dados'] : null, 'erro' => null];
        }
        $GLOBALS['gralha_navegador']['pend'][$url] = true;
        return ['status' => 200, 'dados' => [], 'erro' => null];
    }
    $headers = ['Accept: application/json'];
    if ($corpo !== null) $headers[] = 'Content-Type: application/json';
    if ($token && strpos($token, GRALHA_PREFIXO_CHAVE) === 0) $headers[] = 'X-API-Key: ' . substr($token, strlen(GRALHA_PREFIXO_CHAVE));
    elseif ($token) $headers[] = 'Authorization: Bearer ' . $token;

    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST => $metodo,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 25,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_HTTPHEADER => $headers,
        ]);
        if ($corpo !== null) curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($corpo));
        $resp = curl_exec($ch);
        $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $erro = curl_error($ch);
        curl_close($ch);
        if ($resp === false) return ['status' => 0, 'dados' => null, 'erro' => $erro !== '' ? $erro : 'sem resposta'];
    } else {
        $ctx = stream_context_create(['http' => [
            'method' => $metodo,
            'header' => implode("\r\n", $headers),
            'content' => $corpo !== null ? json_encode($corpo) : '',
            'timeout' => 25,
            'ignore_errors' => true,
        ]]);
        $resp = @file_get_contents($url, false, $ctx);
        if ($resp === false) return ['status' => 0, 'dados' => null, 'erro' => 'sem resposta'];
        $status = 0;
        if (isset($http_response_header[0]) && preg_match('/\s(\d{3})\s/', $http_response_header[0], $m)) $status = (int)$m[1];
    }
    return ['status' => $status, 'dados' => json_decode($resp, true), 'erro' => null];
}

function gralhaModoAutomatico($pdo) {
    return lerConfig($pdo, 'gralha_modo', 'manual') === 'automatico';
}

// Resumo curto de uma execução (é o que o painel de administração mostra em "última execução").
function gralhaResumo($rel) {
    return [
        'em' => date('Y-m-d H:i:s'),
        'modo' => isset($rel['modo']) ? $rel['modo'] : null,
        'ok' => !empty($rel['ok']),
        'acoes' => (isset($rel['acoes']) ? count($rel['acoes']) : 0) + (isset($rel['rastreio']) ? count($rel['rastreio']) : 0) + (isset($rel['vagas']) ? count($rel['vagas']) : 0) + (isset($rel['mensagens']) ? count($rel['mensagens']) : 0),
        'divergencias' => (isset($rel['divergencias']) ? count($rel['divergencias']) : 0) + (isset($rel['rastreio_divergencias']) ? count($rel['rastreio_divergencias']) : 0) + (isset($rel['concluidos_nao_entregues']) ? count($rel['concluidos_nao_entregues']) : 0),
        'erros' => isset($rel['erros']) ? count($rel['erros']) : 0,
        'aviso' => isset($rel['erro']) ? $rel['erro'] : (isset($rel['pulado']) ? $rel['pulado'] : null),
    ];
}

// Estado para o painel: modo atual, quem trocou e quando, credenciais (a senha NUNCA volta), chave do cron e última execução.
function gralhaEstado($pdo, $cfg) {
    $ult = json_decode((string)lerConfig($pdo, 'gralha_ultima', ''), true);
    return [
        'modo' => gralhaModoAutomatico($pdo) ? 'automatico' : 'manual',
        'alterado_por' => lerConfig($pdo, 'gralha_modo_por'),
        'alterado_em' => lerConfig($pdo, 'gralha_modo_em'),
        'configurado' => gralhaConfigurado($cfg),
        'usuario' => isset($cfg['usuario']) ? $cfg['usuario'] : '',
        'senha_definida' => !empty($cfg['senha']),
        'chave_api_definida' => !empty($cfg['chave_api']),
        'limite' => isset($cfg['limite']) ? (int)$cfg['limite'] : 25,
        'rastreio_intervalo' => isset($cfg['rastreio_intervalo']) ? (int)$cfg['rastreio_intervalo'] : 1,
        'mensagens' => array_merge(gralhaMensagensConfig($pdo), ['rotulos' => gralhaMensagensRotulos(), 'padroes' => gralhaMensagensPadrao()]),
        'chave_cron' => isset($cfg['chave_cron']) ? $cfg['chave_cron'] : '',
        'ultima' => is_array($ult) ? $ult : null,
    ];
}

// Testa só o login no site-gralha (não lê nem altera nada).
function gralhaTestarLogin($cfg) {
    if (!gralhaConfigurado($cfg)) return ['ok' => false, 'erro' => 'Defina a chave de integração (ou o usuário e a senha) antes de testar.'];
    $base = rtrim(!empty($cfg['api']) ? $cfg['api'] : GRALHA_API_PADRAO, '/');
    if (!empty($cfg['chave_api'])) {   // chave de integração: não há login, só uma leitura simples para ver se ela vale
        $r = gralhaHttp('GET', $base . '/pedidos/search?q=1', null, GRALHA_PREFIXO_CHAVE . $cfg['chave_api']);
        if ($r['status'] === 200) return ['ok' => true];
        if ($r['status'] === 401 || $r['status'] === 403) return ['ok' => false, 'erro' => 'O site-gralha recusou a chave de integração (HTTP ' . $r['status'] . (isset($r['dados']['error']) ? ': ' . $r['dados']['error'] : '') . '). Confira se ela está ativa e com permissão de leitura de pedidos.'];
        return ['ok' => false, 'erro' => 'Não consegui testar a chave (HTTP ' . $r['status'] . ($r['erro'] ? ': ' . $r['erro'] : '') . ').'];
    }
    $lg = gralhaHttp('POST', $base . '/auth/login', ['username' => $cfg['usuario'], 'password' => $cfg['senha']]);
    if ($lg['status'] === 403 && isset($lg['dados']['code']) && $lg['dados']['code'] === 'FORA_DO_HORARIO') {
        return ['ok' => false, 'erro' => 'O site-gralha está fora do horário de acesso agora; tente dentro do horário.'];
    }
    if ($lg['status'] === 429) {
        return ['ok' => false, 'erro' => 'O site-gralha limitou as tentativas de login (HTTP 429): não é senha errada. Espere alguns minutos sem tentar de novo.'];
    }
    if ($lg['status'] !== 200 || empty($lg['dados']['token'])) {
        return ['ok' => false, 'erro' => 'Login recusado (HTTP ' . $lg['status'] . ')' . ($lg['erro'] ? ': ' . $lg['erro'] : '. Confira usuário e senha.')];
    }
    return ['ok' => true];
}

function gralhaGarantirLog($pdo) {
    $pdo->exec("CREATE TABLE IF NOT EXISTS gralha_sync_log (
        id INT AUTO_INCREMENT PRIMARY KEY,
        executado_em DATETIME NOT NULL,
        modo VARCHAR(12) NOT NULL,
        resumo MEDIUMTEXT NULL
    ) DEFAULT CHARSET=utf8mb4");
    foreach (["origem VARCHAR(20) NULL", "contagens TEXT NULL"] as $col) {   // migração idempotente
        try { $pdo->exec("ALTER TABLE gralha_sync_log ADD COLUMN $col"); } catch (PDOException $e) { /* já existe */ }
    }
}

// Números que aparecem na lista do log (o relatório completo só é lido ao tocar em "Detalhar").
function gralhaContagensLog($rel) {
    $n = function ($k) use ($rel) { return (isset($rel[$k]) && is_array($rel[$k])) ? count($rel[$k]) : 0; };
    $rr = (isset($rel['rastreio_resumo']) && is_array($rel['rastreio_resumo'])) ? $rel['rastreio_resumo'] : [];
    $porEtapa = (isset($rr['por_etapa']) && is_array($rr['por_etapa'])) ? $rr['por_etapa'] : [];
    return [
        'acoes' => $n('acoes'), 'vagas' => $n('vagas'), 'rastreio' => $n('rastreio'), 'mensagens' => $n('mensagens'), 'filas' => $n('filas'),
        'divergencias' => $n('divergencias') + $n('rastreio_divergencias') + $n('concluidos_nao_entregues'),
        'nao_achados' => isset($porEtapa['(não achado no site-gralha)']) ? (int)$porEtapa['(não achado no site-gralha)'] : 0,
        'sem_correspondencia' => isset($rel['sem_correspondencia_no_site_gralha']) ? (int)$rel['sem_correspondencia_no_site_gralha'] : 0,
        'erros' => $n('erros'),
        'aviso' => isset($rel['erro']) ? (string)$rel['erro'] : (isset($rel['pulado']) ? (string)$rel['pulado'] : null),
    ];
}

// Guarda uma execução no log do painel. $origem: cron | auto (horários agendados no navegador) | conferir | sincronizar | manual.
// Execuções pelo navegador/botões entram sempre; o cron (a cada minuto) só quando alguma coisa aconteceu, para não encher a tabela.
function gralhaRegistrarExecucao($pdo, $rel, $origem) {
    try {
        $houve = 0;
        foreach (['acoes', 'rastreio', 'vagas', 'mensagens', 'erros'] as $k) { if (!empty($rel[$k]) && is_array($rel[$k])) $houve += count($rel[$k]); }
        if ($origem === 'cron' && !$houve) return;
        gralhaGarantirLog($pdo);
        $rel['origem'] = $origem;
        $pdo->prepare("INSERT INTO gralha_sync_log (executado_em, modo, origem, contagens, resumo) VALUES (NOW(), ?, ?, ?, ?)")
            ->execute([isset($rel['modo']) ? (string)$rel['modo'] : 'relatorio', $origem, json_encode(gralhaContagensLog($rel)), json_encode($rel)]);
        $pdo->exec("DELETE FROM gralha_sync_log WHERE executado_em < (NOW() - INTERVAL 60 DAY)");
    } catch (PDOException $e) { /* o registro é secundário */ }
}

// Lista do log (leve) ou um item completo (?id=).
function gralhaLogListar($pdo, $id = 0) {
    gralhaGarantirLog($pdo);
    if ($id > 0) {
        $st = $pdo->prepare("SELECT id, executado_em, modo, origem, resumo FROM gralha_sync_log WHERE id = ?");
        $st->execute([$id]);
        $r = $st->fetch();
        if (!$r) return ['erro' => 'Registro não encontrado.'];
        $rel = json_decode((string)$r['resumo'], true);
        return ['id' => (int)$r['id'], 'executado_em' => $r['executado_em'], 'modo' => $r['modo'], 'origem' => $r['origem'], 'relatorio' => is_array($rel) ? $rel : []];
    }
    $itens = [];
    foreach ($pdo->query("SELECT id, executado_em, modo, origem, contagens, resumo FROM gralha_sync_log ORDER BY id DESC LIMIT 80")->fetchAll() as $r) {
        $c = json_decode((string)$r['contagens'], true);
        if (!is_array($c)) {   // registros antigos (antes do log detalhado): calcula do relatório
            $rel = json_decode((string)$r['resumo'], true);
            $c = is_array($rel) ? gralhaContagensLog($rel) : [];
        }
        $itens[] = ['id' => (int)$r['id'], 'executado_em' => $r['executado_em'], 'modo' => $r['modo'], 'origem' => $r['origem'] ? $r['origem'] : 'cron', 'contagens' => $c];
    }
    return ['itens' => $itens];
}

// Ponto de entrada: devolve o relatório (array). $aplicar = true grava de verdade.
function gralhaSincronizar($pdo, $aplicar, $forcar = false) {
    $cfg = gralhaConfig($pdo);
    if (isset($cfg['__erro'])) return ['ok' => false, 'erro' => $cfg['__erro']];
    if (!gralhaConfigurado($cfg) && !isset($GLOBALS['gralha_navegador'])) {
        return ['ok' => false, 'erro' => 'Defina o usuário e a senha do site-gralha no Painel Admin (cartão "Sincronização com o site-gralha").'];
    }

    $lock = $pdo->query("SELECT GET_LOCK('gralha_sync', 0)")->fetchColumn();
    if ((int)$lock !== 1) return ['ok' => false, 'erro' => 'Outra sincronização está em andamento.'];
    try {
        @set_time_limit(90);
        $GLOBALS['gralha_inicio'] = microtime(true);
        $GLOBALS['gralha_limite_tempo'] = $forcar ? 55 : 20;
        return gralhaSincronizarInterno($pdo, $cfg, $aplicar, $forcar);
    } finally {
        $pdo->query("SELECT RELEASE_LOCK('gralha_sync')");
    }
}

// Guarda, entre as rodadas, as respostas que o navegador já trouxe (arquivo temporário por sessão), para o navegador mandar só as novas.
function gralhaPreMesclar($sessao, $novo) {
    $dir = sys_get_temp_dir();
    foreach ((array)@glob($dir . '/gralha_pre_*.json') as $f) { if (@filemtime($f) < time() - 7200) @unlink($f); }
    $novo = is_array($novo) ? $novo : [];
    $sessao = preg_replace('/[^a-f0-9]/', '', strtolower((string)$sessao));
    if (strlen($sessao) < 16) return $novo;
    $f = $dir . '/gralha_pre_' . substr($sessao, 0, 40) . '.json';
    $pre = is_file($f) ? json_decode((string)@file_get_contents($f), true) : [];
    if (!is_array($pre)) $pre = [];
    foreach ($novo as $k => $v) $pre[$k] = $v;
    @file_put_contents($f, json_encode($pre));
    return $pre;
}

// Conferência/sincronização usando a sessão do navegador (admin.html). Rodada a rodada: o servidor devolve as URLs que ainda precisa
// ("pendentes"); o navegador consulta o site-gralha com o login dele e manda as respostas em $pre; repete até não faltar nada.
// As rodadas intermediárias nunca gravam; só a última grava (se $aplicar).
function gralhaSincronizarNavegador($pdo, $aplicar, $pre) {
    $cfg = gralhaConfig($pdo);
    $base = gralhaBase(is_array($cfg) ? $cfg : []);
    $GLOBALS['gralha_navegador'] = ['pre' => is_array($pre) ? $pre : [], 'pend' => []];
    try {
        gralhaAtualizarCacheListas($pdo, $base);   // aproveita a mesma ida ao site-gralha para atualizar a coluna "Site-gralha" do pedidos.html
        $rel = gralhaSincronizar($pdo, false, true);
        if (!empty($GLOBALS['gralha_navegador']['pend'])) {
            return ['ok' => true, 'pendentes' => array_map('strval', array_keys($GLOBALS['gralha_navegador']['pend'])), 'base' => $base];
        }
        gralhaDescarregarEscritas($pdo);   // lista de status para a coluna do pedidos.html (só chega aqui sem consultas pendentes)
        if ($aplicar && !empty($rel['ok'])) $rel = gralhaSincronizar($pdo, true, true);
        return $rel;
    } finally {
        unset($GLOBALS['gralha_navegador']);
    }
}

// ---- Leitura dos cards do site-gralha (busca -> card) ----
function gralhaSemTempo() {
    $max = isset($GLOBALS['gralha_limite_tempo']) ? $GLOBALS['gralha_limite_tempo'] : 20;
    return isset($GLOBALS['gralha_inicio']) && (microtime(true) - $GLOBALS['gralha_inicio']) > $max;
}

// "2026-10-15T13:09:53.017Z" (UTC) -> "2026-10-15 10:09:53" (Brasília)
function gralhaUtcParaBrasilia($iso) {
    if (!$iso) return null;
    try {
        $d = new DateTime((string)$iso);
        $d->setTimezone(new DateTimeZone('America/Sao_Paulo'));
        return $d->format('Y-m-d H:i:s');
    } catch (Exception $e) { return null; }
}

// Resumo da busca para o NÚMERO do pedido. O pedido tem versões (V1 arquivada, V2...): vale a de maior id.
// Índice das listas ATIVAS do site-gralha (produção e expedição): número -> item (etapa, kanban...). Usa as mesmas URLs de
// gralhaAtualizarCacheListas(), então no modo navegador as respostas já vêm da mesma ida ao site-gralha (sem consulta extra).
// Resolve os pedidos que a busca (/pedidos/search) não devolve. Devolve null se alguma lista não veio (aí vale só a busca).
// No modo navegador, se as listas ainda estão pendentes, marca $GLOBALS['gralha_indice_pendente'] (a rodada não conclui nada).
function gralhaIndiceListas($base, $token) {
    if (array_key_exists('gralha_indice', $GLOBALS)) return $GLOBALS['gralha_indice'];
    $idx = []; $ok = 0;
    foreach (['producao', 'expedicao'] as $tipo) {
        $url = $base . '/pedidos?tipo=' . $tipo . '&arquivado=false&enxuto=1';
        $r = gralhaHttp('GET', $url, null, $token);
        if (isset($GLOBALS['gralha_navegador']['pend'][$url])) $GLOBALS['gralha_indice_pendente'] = true;
        if ($r['status'] !== 200 || !is_array($r['dados'])) continue;
        $ok++;
        foreach ($r['dados'] as $x) {
            if (!is_array($x) || !isset($x['numero']) || !isset($x['id'])) continue;
            $k = trim((string)$x['numero']);
            if (!isset($idx[$k]) || (int)$x['id'] > (int)$idx[$k]['id']) $idx[$k] = $x;
        }
    }
    $GLOBALS['gralha_indice'] = ($ok === 2 && count($idx) > 0) ? $idx : null;
    return $GLOBALS['gralha_indice'];
}

// Só na lista ativa (sem consultar a busca): item do pedido ou null.
function gralhaResumoDaLista($base, $token, $numero) {
    $idx = gralhaIndiceListas($base, $token);
    return ($idx !== null && isset($idx[(string)$numero])) ? $idx[(string)$numero] : null;
}

// Busca o resumo do pedido pelo número. Se não achar, $motivo explica por quê (aparece no "Detalhar" do admin).
function gralhaBuscarResumo($base, $token, $numero, &$motivo = null) {
    $achar = function ($url) use ($token, $numero, &$motivo) {
        $b = gralhaHttp('GET', $url, null, $token);
        if ($b['status'] !== 200 || !is_array($b['dados'])) { $motivo = 'a busca no site-gralha falhou (HTTP ' . $b['status'] . ')'; return null; }
        $melhor = null; $nums = [];
        foreach ($b['dados'] as $x) {
            if (!is_array($x) || !isset($x['numero']) || !isset($x['id'])) continue;
            $nums[] = trim((string)$x['numero']);
            if (trim((string)$x['numero']) !== (string)$numero) continue;
            if ($melhor === null || (int)$x['id'] > (int)$melhor['id']) $melhor = $x;
        }
        if ($melhor === null) {
            $motivo = count($nums) === 0 ? 'a busca no site-gralha não devolveu nenhum resultado para este número'
                : 'a busca devolveu ' . count($nums) . ' resultado(s), nenhum com este número exato (' . implode(', ', array_slice($nums, 0, 5)) . ')';
        }
        return $melhor;
    };
    $motivo = null;
    $m = $achar($base . '/pedidos/search?q=' . rawurlencode($numero));
    if ($m !== null) return $m;
    // pedidos arquivados podem não vir na busca padrão: tenta incluindo os arquivados
    $m2 = $achar($base . '/pedidos/search?q=' . rawurlencode($numero) . '&arquivado=true');
    if ($m2 !== null) { $motivo = null; return $m2; }
    return null;
}

function gralhaCard($base, $token, $id) {
    $c = gralhaHttp('GET', $base . '/pedidos/' . (int)$id, null, $token);
    return ($c['status'] === 200 && is_array($c['dados'])) ? $c['dados'] : null;
}

// Do card: vaga, quem informou e quando a marcenaria foi concluída (a partir da linha do tempo).
function gralhaInfoMarcenaria($card) {
    $vaga = null; $por = null;
    $tl = isset($card['timeline']) && is_array($card['timeline']) ? $card['timeline'] : [];
    foreach ($tl as $e) {
        if (!is_array($e) || !isset($e['descricao'])) continue;
        // Texto do QR da marcenaria (visto no card 36693): "Marcenaria concluída pelo QR — Colaborador, vaga 21, aparelho SM-A055M · Android 15."
        if (preg_match('/conclu[ií]da\s+pelo\s+QR\s*[—–-]\s*(.+?),\s*vaga\s+([^\s,.;]+)/iu', (string)$e['descricao'], $m)) {
            $n = trim($m[1]); $v = trim($m[2]);
            if ($n !== '') $por = $n;
            if ($v !== '') $vaga = preg_match('/^\d+$/', $v) ? $v : 'Vaga ' . $v;
        }
        if (empty($e['tipo'])) continue;
        if ($e['tipo'] === 'vaga_alterada' && preg_match('/Vaga\s+(.+?)\s+informada/iu', (string)$e['descricao'], $m)) {
            $v = trim($m[1]);
            if ($v !== '') $vaga = preg_match('/^\d+$/', $v) ? $v : 'Vaga ' . $v;
        }
        if ($e['tipo'] === 'qr_manual' && preg_match('/manual por\s+(.+?)\s+[—–-]\s/u', (string)$e['descricao'], $m)) {
            $n = trim($m[1]);
            if ($n !== '') $por = $n;
        }
    }
    $fim = isset($card['fases_concluidas']['marcenaria']) ? $card['fases_concluidas']['marcenaria'] : null;
    return ['vaga' => $vaga, 'por' => $por, 'em' => gralhaUtcParaBrasilia($fim)];
}

function gralhaInfoPorNumero($base, $token, $numero) {
    $res = gralhaBuscarResumo($base, $token, $numero);
    if (!$res) return null;
    $card = gralhaCard($base, $token, $res['id']);
    return $card ? gralhaInfoMarcenaria($card) : null;
}

// Concluídos pelo automático SEM vaga (últimos 14 dias): tenta achar a vaga no card (no máx. 1 tentativa a cada 20 min por pedido).
function gralhaPlanejarVagas($pdo, $base, $token, $forcar, $orcamento) {
    $plano = [];
    $rows = $pdo->query("SELECT * FROM producao WHERE status = 'CONCLUIDO' AND updated_at >= (NOW() - INTERVAL 14 DAY) AND status_history LIKE '%site-gralha%' ORDER BY id DESC LIMIT 60")->fetchAll();
    foreach ($rows as $row) {
        if ($orcamento <= 0 || gralhaSemTempo()) break;
        $e = ultimaEntrada($row['status_history'], 'CONCLUIDO');
        if (!$e || !empty($e['vaga']) || !isset($e['origem']) || $e['origem'] !== 'site-gralha') continue;
        $chave = 'gralha_vaga_tent_' . (int)$row['id'];
        if (!$forcar && (int)lerConfig($pdo, $chave, 0) > time() - 1200) continue;
        $orcamento--;
        gravarConfig($pdo, $chave, (string)time());
        $info = gralhaInfoPorNumero($base, $token, trim((string)$row['id_pedido']));
        if ($info && !empty($info['vaga'])) $plano[] = ['row' => $row, 'info' => $info];
    }
    return $plano;
}

// ============================================================
// Telas do CGP (pedidos.html): importar o pedido do site-gralha e mostrar o andamento real dele
// ============================================================
function gralhaBase($cfg) { return rtrim(!empty($cfg['api']) ? $cfg['api'] : GRALHA_API_PADRAO, '/'); }

// Uma chamada de teste ao site-gralha que guarda o que a gralhaHttp() joga fora: cabeçalhos de resposta, trecho do corpo,
// IP que o servidor usou e em qual etapa a conexão caiu. Não devolve o corpo de respostas 2xx (pode ter token).
function gralhaSonda($metodo, $url, $corpo = null) {
    if (!function_exists('curl_init')) return ['status' => 0, 'erro' => 'Este servidor não tem curl.'];
    $cab = [];
    $h = ['Accept: application/json'];
    if ($corpo !== null) $h[] = 'Content-Type: application/json';
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_CUSTOMREQUEST => $metodo, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 20, CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_HTTPHEADER => $h,
        CURLOPT_HEADERFUNCTION => function ($c, $l) use (&$cab) {
            $p = explode(':', $l, 2);
            if (count($p) === 2) $cab[strtolower(trim($p[0]))] = trim($p[1]);
            return strlen($l);
        },
    ]);
    if ($corpo !== null) curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($corpo));
    $resp = curl_exec($ch);
    $r = [
        'status' => (int)curl_getinfo($ch, CURLINFO_HTTP_CODE),
        'segundos' => round((float)curl_getinfo($ch, CURLINFO_TOTAL_TIME), 2),
        'ip_destino' => (string)curl_getinfo($ch, CURLINFO_PRIMARY_IP),
        'erro' => curl_errno($ch) ? ('curl ' . curl_errno($ch) . ': ' . curl_error($ch)) : null,
    ];
    curl_close($ch);
    $uteis = [];
    foreach ($cab as $k => $v) {
        if (in_array($k, ['server', 'via', 'retry-after', 'content-type', 'www-authenticate', 'cf-ray', 'x-cloud-trace-context', 'x-served-by'], true) || strpos($k, 'ratelimit') !== false) $uteis[$k] = $v;
    }
    $r['cabecalhos'] = $uteis;
    if ($resp !== false && ($r['status'] < 200 || $r['status'] >= 300)) $r['corpo'] = mb_substr(trim(strip_tags((string)$resp)), 0, 300);
    $r['json'] = $resp !== false && json_decode((string)$resp, true) !== null;
    return $r;
}

// Diagnóstico do "login recusado": o problema é o IP deste servidor, o limite de tentativas ou a conta?
// Sem $comLogin NÃO usa a senha (só testa se o servidor consegue chegar na tela de login). Com $comLogin faz UMA tentativa de login
// real, mas só se o robô não estiver em espera por 429 (para não prolongar o bloqueio).
function gralhaDiagnosticar($pdo, $cfg, $comLogin) {
    $base = gralhaBase($cfg);
    $rel = ['servidor' => ['ip_saida' => null, 'host' => php_uname('n')], 'etapas' => [], 'leitura' => []];
    foreach (['https://api.ipify.org', 'https://ifconfig.me/ip'] as $u) {
        $ip = null;
        if (function_exists('curl_init')) {
            $ch = curl_init($u); curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 8]);
            $ip = trim((string)curl_exec($ch)); curl_close($ch);
        }
        if ($ip && preg_match('/^[0-9a-f:.]{3,45}$/i', $ip)) { $rel['servidor']['ip_saida'] = $ip; break; }
    }
    $rel['etapas']['1_alcance'] = gralhaSonda('GET', $base . '/health');
    $rel['etapas']['2_login_sem_senha'] = gralhaSonda('POST', $base . '/auth/login', new stdClass());
    $a = $rel['etapas']['1_alcance'];
    $b = $rel['etapas']['2_login_sem_senha'];
    $L = &$rel['leitura'];

    if ($a['status'] === 0 && $b['status'] === 0) {
        $L[] = 'O servidor NÃO consegue nem abrir conexão com o site-gralha (' . ($b['erro'] ?: 'sem resposta') . '). Isso é firewall/IP bloqueado na rede, ou DNS/saída bloqueada no seu hospedeiro.';
    } elseif ($b['status'] === 403 && !$b['json']) {
        $L[] = 'O login responde 403 com página que NÃO é da API (' . ($b['cabecalhos']['server'] ?? 'sem cabeçalho server') . '): é filtro de rede/WAF na frente da API, ou seja, bloqueio de IP ou de origem. Não é conta nem senha.';
    } elseif ($b['status'] === 403) {
        $L[] = 'O login responde 403 em JSON: a regra vem de dentro da API (ex.: horário de acesso ou política de IP no código), não de firewall.';
    } elseif ($b['status'] === 429) {
        $L[] = 'Mesmo SEM mandar senha, o login já dá 429: o limite é por IP (este servidor é compartilhado com outros sites, ou o TI apertou o limite). Trocar senha não resolve.';
    } elseif (in_array($b['status'], [400, 401, 422], true)) {
        $L[] = 'Este servidor ALCANÇA a tela de login normalmente (resposta ' . $b['status'] . ' esperada para pedido sem senha). Não há bloqueio de IP na porta de entrada.';
    } else {
        $L[] = 'Resposta inesperada do login sem senha: HTTP ' . $b['status'] . '. Veja os cabeçalhos abaixo.';
    }

    if ($comLogin) {
        if (gralhaLoginBloqueadoAte($pdo) > time()) {
            $rel['etapas']['3_login_real'] = ['pulado' => 'Robô em espera até ' . date('H:i', gralhaLoginBloqueadoAte($pdo)) . ' por causa de 429; não vou prolongar.'];
        } elseif (!gralhaConfigurado($cfg)) {
            $rel['etapas']['3_login_real'] = ['pulado' => 'Usuário/senha (ou chave de integração) do site-gralha não estão definidos.'];
        } elseif (!empty($cfg['chave_api'])) {
            $rel['etapas']['3_chave_integracao'] = gralhaTestarLogin($cfg);
            $L[] = !empty($rel['etapas']['3_chave_integracao']['ok']) ? 'A chave de integração (X-API-Key) FUNCIONA: o robô lê o site-gralha sem fazer login.' : 'A chave de integração foi recusada: ' . (isset($rel['etapas']['3_chave_integracao']['erro']) ? $rel['etapas']['3_chave_integracao']['erro'] : '');
        } else {
            $c = gralhaSonda('POST', $base . '/auth/login', ['username' => $cfg['usuario'], 'password' => $cfg['senha']]);
            $rel['etapas']['3_login_real'] = $c;
            if ($c['status'] === 200) $L[] = 'Login real ENTROU (200). O bloqueio não é de IP; era limite de tentativas ou sessão derrubada por outro login da mesma conta.';
            elseif ($c['status'] === 429 && in_array($b['status'], [400, 401, 422], true)) $L[] = 'Sem senha passa, com a conta dá 429: limite por CONTA/usuário (tentativas demais ou sessão única), não por IP.';
            elseif ($c['status'] === 401) $L[] = 'Login real recusado com 401: usuário/senha salvos no CGP não conferem com o site-gralha (o IP está liberado).';
            elseif ($c['status'] === 403 && strpos((string)($c['corpo'] ?? ''), 'ACESSO_AUTOMATIZADO') !== false) $L[] = 'O site-gralha BLOQUEIA login de automação (ACESSO_AUTOMATIZADO) de propósito. Não é IP nem senha: o robô precisa da chave de integração (X-API-Key) criada por um administrador do site-gralha.';
            elseif ($c['status'] === 403 && $c['json']) $L[] = 'Login real recusado com 403 em JSON: regra da conta (horário, perfil ou IP permitido para ESTE usuário).';
        }
    }
    return $rel;
}

// O site-gralha só aceita UMA sessão por conta (um login novo derruba o anterior) e limita as tentativas de login (HTTP 429).
// Por isso a sincronização NÃO pode entrar a cada execução do cron: reaproveita o token guardado até perto de vencer e,
// se o site responder 429, para de tentar login por 15 min (cada tentativa nova só prolonga o bloqueio).
function gralhaLoginBloqueadoAte($pdo) { return (int)lerConfig($pdo, 'gralha_login_bloqueado_ate', 0); }
function gralhaMsgBloqueio($pdo) {
    return 'O site-gralha recusou o login por excesso de tentativas (HTTP 429). Aguardando até ' . date('H:i', gralhaLoginBloqueadoAte($pdo)) . ' para tentar de novo.';
}
// Quando o token é um JWT, usa o "exp" dele (menos 2 min); senão, 20 min.
function gralhaValidadeToken($token) {
    $p = explode('.', (string)$token);
    if (count($p) === 3) {
        $j = json_decode(base64_decode(strtr($p[1], '-_', '+/')), true);
        if (is_array($j) && !empty($j['exp']) && (int)$j['exp'] - 120 > time()) return (int)$j['exp'] - 120;
    }
    return time() + 1200;
}

// Token do site-gralha guardado (criptografado) para não fazer login a cada consulta.
function gralhaTokenCache($pdo, $cfg, $renovar = false) {
    if (isset($GLOBALS['gralha_navegador'])) return ['token' => 'navegador'];   // o navegador usa a própria sessão; o servidor não faz login
    if (!empty($cfg['chave_api'])) return ['token' => GRALHA_PREFIXO_CHAVE . $cfg['chave_api']];   // sem login, sem 429, sem derrubar sessão
    if (!$renovar) {
        $ate = (int)lerConfig($pdo, 'gralha_token_ate', 0);
        $cif = lerConfig($pdo, 'gralha_token', '');
        if ($cif && $ate > time()) {
            $t = gralhaDecifrar($cif);
            if ($t) return ['token' => $t];
        }
    }
    if (gralhaLoginBloqueadoAte($pdo) > time()) return ['erro' => gralhaMsgBloqueio($pdo), 'bloqueado' => true];
    $lg = gralhaHttp('POST', gralhaBase($cfg) . '/auth/login', ['username' => $cfg['usuario'], 'password' => $cfg['senha']]);
    if ($lg['status'] === 403 && isset($lg['dados']['code']) && $lg['dados']['code'] === 'FORA_DO_HORARIO') {
        return ['erro' => 'O site-gralha está fora do horário de acesso agora.', 'fora_horario' => true];
    }
    if ($lg['status'] === 429) {
        gravarConfig($pdo, 'gralha_login_bloqueado_ate', (string)(time() + 900));
        return ['erro' => gralhaMsgBloqueio($pdo), 'bloqueado' => true];
    }
    if ($lg['status'] !== 200 || empty($lg['dados']['token'])) {
        return ['erro' => 'Não consegui entrar no site-gralha (HTTP ' . $lg['status'] . '). Confira a conta no Painel Admin.'];
    }
    $cif = gralhaCifrar($lg['dados']['token']);
    if ($cif) {
        gravarConfig($pdo, 'gralha_token', $cif);
        gravarConfig($pdo, 'gralha_token_ate', (string)gralhaValidadeToken($lg['dados']['token']));
    }
    return ['token' => $lg['dados']['token']];
}

// GET no site-gralha com o token guardado; se ele expirou (401), entra de novo uma vez.
function gralhaGetAuth($pdo, $cfg, $caminho) {
    $t = gralhaTokenCache($pdo, $cfg);
    if (isset($t['erro'])) return ['status' => 0, 'dados' => null, 'erro' => $t['erro']];
    $r = gralhaHttp('GET', gralhaBase($cfg) . $caminho, null, $t['token']);
    if ($r['status'] === 401) {
        $t = gralhaTokenCache($pdo, $cfg, true);
        if (isset($t['erro'])) return ['status' => 0, 'dados' => null, 'erro' => $t['erro']];
        $r = gralhaHttp('GET', gralhaBase($cfg) . $caminho, null, $t['token']);
    }
    return $r;
}

// Entre as versões do mesmo número (V1 arquivada, V2...), vale a de maior id.
function gralhaEscolherVersao($lista, $numero) {
    $melhor = null;
    if (!is_array($lista)) return null;
    foreach ($lista as $x) {
        if (!is_array($x) || !isset($x['numero']) || !isset($x['id'])) continue;
        if (trim((string)$x['numero']) !== (string)$numero) continue;
        if ($melhor === null || (int)$x['id'] > (int)$melhor['id']) $melhor = $x;
    }
    return $melhor;
}

// Itens do card, agrupados como no PDF do SENSIO: [{nome: grupo, itens: [{codigo, nome, obs, qtd}]}]
function gralhaGruposDoCard($card) {
    $linhas = (isset($card['dados']['saleLines']) && is_array($card['dados']['saleLines'])) ? $card['dados']['saleLines'] : [];
    $grupos = []; $ordem = [];
    foreach ($linhas as $l) {
        if (!is_array($l)) continue;
        $nome = trim((string)(isset($l['productName']) ? $l['productName'] : ''));
        if ($nome === '') continue;
        $g = trim((string)(isset($l['groupLine']) ? $l['groupLine'] : ''));
        if ($g === '') $g = '(sem grupo)';
        if (!isset($grupos[$g])) { $grupos[$g] = ['nome' => $g, 'itens' => []]; $ordem[] = $g; }
        $qtd = isset($l['qty']) ? (int)round((float)$l['qty']) : 1;
        if ($qtd < 1) $qtd = 1;
        $obs = (isset($l['details']) && $l['details'] !== null && trim((string)$l['details']) !== '') ? trim((string)$l['details']) : null;
        $it = ['codigo' => isset($l['code']) ? (string)$l['code'] : '', 'nome' => $nome, 'obs' => $obs, 'qtd' => $qtd];
        // KIT: o site-gralha já traz a composição (folha interna, caixilho com código, dobradiça e fechadura quando houver).
        // É isso que permite conferir CAIXILHO com caixilho (nome certinho) em vez de comparar com o nome do kit.
        if (!empty($l['kit'])) {
            $it['kit'] = true;
            if (isset($l['composicao']) && is_array($l['composicao'])) {
                $cmp = $l['composicao'];
                $txt = function ($k) use ($cmp) { return (isset($cmp[$k]) && is_string($cmp[$k]) && trim($cmp[$k]) !== '') ? trim($cmp[$k]) : null; };
                $it['composicao'] = ['caixilho' => $txt('caixilho'), 'caixilho_code' => isset($cmp['caixilhoCode']) ? (string)$cmp['caixilhoCode'] : null,
                                     'folha_interna' => $txt('folhaInterna'), 'dobradica' => $txt('dobradica'), 'fechadura' => $txt('fechadura')];
            }
        }
        $grupos[$g]['itens'][] = $it;
    }
    $saida = [];
    foreach ($ordem as $g) $saida[] = $grupos[$g];
    return $saida;
}

// O que as telas do CGP precisam do card (sem CPF/CNPJ, telefone ou endereço do cliente).
function gralhaPedidoNormalizado($card) {
    $dataVenda = null;
    foreach (['data_venda', 'dados_date_sold'] as $k) {
        if (!empty($card[$k])) { $dataVenda = gralhaUtcParaBrasilia($card[$k]); if ($dataVenda) break; }
    }
    $tags = (isset($card['tags']) && is_array($card['tags'])) ? array_values(array_filter(array_map('trim', array_map('strval', $card['tags'])))) : [];
    $info = gralhaInfoMarcenaria($card);
    $fases = (isset($card['fases_concluidas']) && is_array($card['fases_concluidas'])) ? $card['fases_concluidas'] : [];
    $fasesBr = [];
    foreach (['marcenaria', 'entrega', 'instalacao', 'medicao'] as $f) {
        $fasesBr[$f] = !empty($fases[$f]) ? gralhaUtcParaBrasilia($fases[$f]) : null;
    }
    $ignorar = ['anexo', 'anexo_excluido', 'versionamento', 'atualizacao', 'observacao'];
    $eventos = [];
    $tl = (isset($card['timeline']) && is_array($card['timeline'])) ? $card['timeline'] : [];
    foreach ($tl as $e) {
        if (!is_array($e) || empty($e['data']) || !isset($e['descricao'])) continue;
        if (!empty($e['tipo']) && in_array($e['tipo'], $ignorar, true)) continue;
        $texto = trim((string)$e['descricao']);
        if (function_exists('mb_substr')) $texto = mb_substr($texto, 0, 160, 'UTF-8'); else $texto = substr($texto, 0, 160);
        $eventos[] = ['data' => gralhaUtcParaBrasilia($e['data']), 'tipo' => isset($e['tipo']) ? $e['tipo'] : '', 'descricao' => $texto];
    }
    $eventos = array_slice($eventos, -30);   // linha do tempo do pedido (pedidos.html → Andamento real no site-gralha)
    return [
        'numero' => isset($card['numero']) ? (string)$card['numero'] : '',
        'cliente' => isset($card['cliente']) ? (string)$card['cliente'] : '',
        'vendedor' => isset($card['vendedor']) ? (string)$card['vendedor'] : '',
        'data' => $dataVenda ? substr($dataVenda, 0, 10) : '',
        'tags' => implode(', ', $tags),
        'grupos' => gralhaGruposDoCard($card),
        'etapa' => isset($card['etapa_nome']) ? (string)$card['etapa_nome'] : '',
        'etapa_cor' => isset($card['etapa_cor']) ? (string)$card['etapa_cor'] : '',
        'kanban' => isset($card['kanban_type']) ? (string)$card['kanban_type'] : '',
        'arquivado' => !empty($card['arquivado']),
        'arquivamento_tipo' => isset($card['arquivamento_tipo']) ? $card['arquivamento_tipo'] : null,
        'previsao_marcenaria' => !empty($card['previsao_marcenaria']) ? substr((string)gralhaUtcParaBrasilia($card['previsao_marcenaria']), 0, 10) : null,
        'fases' => $fasesBr,
        'vaga' => $info['vaga'],
        'vaga_por' => $info['por'],
        'eventos' => $eventos,
    ];
}

// Busca o pedido (por NÚMERO) e devolve o card normalizado. ['erro'=>..., 'codigo'=>HTTP] se não achar.
function gralhaBuscarPedido($pdo, $cfg, $numero) {
    $b = gralhaGetAuth($pdo, $cfg, '/pedidos/search?q=' . rawurlencode($numero));
    if (!empty($b['erro'])) return ['erro' => $b['erro'], 'codigo' => 503];
    if ($b['status'] !== 200 || !is_array($b['dados'])) return ['erro' => 'O site-gralha não respondeu à busca (HTTP ' . $b['status'] . ').', 'codigo' => 502];
    $res = gralhaEscolherVersao($b['dados'], $numero);
    if (!$res) return ['erro' => 'O pedido ' . $numero . ' não foi encontrado no site-gralha.', 'codigo' => 404];
    $c = gralhaGetAuth($pdo, $cfg, '/pedidos/' . (int)$res['id']);
    if ($c['status'] !== 200 || !is_array($c['dados'])) return ['erro' => 'Não consegui abrir o card do pedido no site-gralha (HTTP ' . $c['status'] . ').', 'codigo' => 502];
    return ['pedido' => gralhaPedidoNormalizado($c['dados'])];
}

// ---- Status de vários pedidos de uma vez (coluna "Site-gralha" da grade), com cache curto no banco ----
function gralhaGarantirStatusCache($pdo) {
    $pdo->exec("CREATE TABLE IF NOT EXISTS gralha_status_cache (
        numero VARCHAR(30) NOT NULL PRIMARY KEY,
        etapa VARCHAR(120) NOT NULL,
        kanban VARCHAR(20) NULL,
        arquivado TINYINT NOT NULL DEFAULT 0,
        cor VARCHAR(16) NULL,
        achado TINYINT NOT NULL DEFAULT 1,
        atualizado_em DATETIME NOT NULL
    ) DEFAULT CHARSET=utf8mb4");
}

function gralhaGuardarStatus($pdo, $numero, $etapa, $kanban, $arquivado, $cor, $achado) {
    // Modo navegador: nas rodadas em que ainda faltam respostas o servidor enxerga dados vazios; então só guarda na memória e grava na rodada final.
    if (isset($GLOBALS['gralha_navegador'])) {
        $GLOBALS['gralha_navegador']['escritas'][(string)$numero] = [$etapa, $kanban, $arquivado, $cor, $achado];
        return;
    }
    gralhaGuardarStatusReal($pdo, $numero, $etapa, $kanban, $arquivado, $cor, $achado);
}

function gralhaDescarregarEscritas($pdo) {
    if (empty($GLOBALS['gralha_navegador']['escritas'])) return;
    foreach ($GLOBALS['gralha_navegador']['escritas'] as $n => $e) gralhaGuardarStatusReal($pdo, (string)$n, $e[0], $e[1], $e[2], $e[3], $e[4]);
    $GLOBALS['gralha_navegador']['escritas'] = [];
}

function gralhaGuardarStatusReal($pdo, $numero, $etapa, $kanban, $arquivado, $cor, $achado) {
    $pdo->prepare("INSERT INTO gralha_status_cache (numero, etapa, kanban, arquivado, cor, achado, atualizado_em) VALUES (?, ?, ?, ?, ?, ?, NOW())
                   ON DUPLICATE KEY UPDATE etapa = VALUES(etapa), kanban = VALUES(kanban), arquivado = VALUES(arquivado), cor = VALUES(cor), achado = VALUES(achado), atualizado_em = NOW()")
        ->execute([(string)$numero, (string)$etapa, $kanban, $arquivado ? 1 : 0, $cor, $achado ? 1 : 0]);
}

function gralhaStatusLote($pdo, $cfg, $numeros, $forcar = false) {
    gralhaGarantirStatusCache($pdo);
    $GLOBALS['gralha_inicio'] = microtime(true);
    $GLOBALS['gralha_limite_tempo'] = 12;

    $nums = []; $vistos = [];
    foreach ((array)$numeros as $n) {
        $n = preg_replace('/\D/', '', (string)$n);
        if ($n === '' || strlen($n) > 12 || isset($vistos[$n])) continue;
        $vistos[$n] = true; $nums[] = (string)$n;
        if (count($nums) >= 200) break;
    }
    $itens = []; $faltam = [];
    if ($nums) {
        $marcas = implode(',', array_fill(0, count($nums), '?'));
        $st = $pdo->prepare("SELECT *, TIMESTAMPDIFF(SECOND, atualizado_em, NOW()) AS idade FROM gralha_status_cache WHERE numero IN ($marcas)");
        $st->execute($nums);
        $cache = [];
        foreach ($st->fetchAll() as $r) $cache[(string)$r['numero']] = $r;
        foreach ($nums as $n) {
            if (isset($cache[$n])) {
                $r = $cache[$n];
                $ttl = $forcar ? 0 : ((stripos((string)$r['etapa'], 'entregue') === 0) ? 21600 : 90);   // entregue não muda mais
                $itens[$n] = ['etapa' => $r['etapa'], 'kanban' => $r['kanban'], 'arquivado' => (bool)$r['arquivado'], 'cor' => $r['cor'], 'achado' => (bool)$r['achado']];
                if ((int)$r['idade'] < $ttl) continue;     // ainda vale
            }
            $faltam[] = $n;
        }
    }
    $aviso = null;

    // muitos pedidos de uma vez: as listas inteiras do site-gralha saem mais baratas que uma busca por pedido
    if (count($faltam) > 5) {
        $porNumero = [];
        foreach (['producao', 'expedicao'] as $tipo) {
            if (gralhaSemTempo()) break;
            $r = gralhaGetAuth($pdo, $cfg, '/pedidos?tipo=' . $tipo . '&arquivado=false&enxuto=1');
            if (!empty($r['erro'])) { $aviso = $r['erro']; break; }
            if ($r['status'] !== 200 || !is_array($r['dados'])) continue;   // lista não disponível: segue com as buscas
            foreach ($r['dados'] as $x) {
                if (!is_array($x) || !isset($x['numero']) || !isset($x['id'])) continue;
                $k = trim((string)$x['numero']);
                if (!isset($porNumero[$k]) || (int)$x['id'] > (int)$porNumero[$k]['id']) $porNumero[$k] = $x;
            }
        }
        foreach ($porNumero as $k => $x) {
            gralhaGuardarStatus($pdo, $k, isset($x['etapa_nome']) ? $x['etapa_nome'] : '', isset($x['kanban_type']) ? $x['kanban_type'] : null, !empty($x['arquivado']), isset($x['etapa_cor']) ? $x['etapa_cor'] : null, true);
        }
        $ainda = [];
        foreach ($faltam as $n) {
            if (isset($porNumero[$n])) {
                $x = $porNumero[$n];
                $itens[$n] = ['etapa' => isset($x['etapa_nome']) ? $x['etapa_nome'] : '', 'kanban' => isset($x['kanban_type']) ? $x['kanban_type'] : null, 'arquivado' => !empty($x['arquivado']), 'cor' => isset($x['etapa_cor']) ? $x['etapa_cor'] : null, 'achado' => true];
            } else { $ainda[] = $n; }
        }
        $faltam = $ainda;
    }

    // o resto: uma busca por pedido (no máx. 25 por chamada e dentro do tempo)
    $buscas = 0; $pendentes = 0;
    foreach ($faltam as $n) {
        if ($aviso !== null || $buscas >= 25 || gralhaSemTempo()) { $pendentes++; continue; }
        $buscas++;
        $b = gralhaGetAuth($pdo, $cfg, '/pedidos/search?q=' . rawurlencode($n));
        if (!empty($b['erro'])) { $aviso = $b['erro']; $pendentes++; continue; }
        if ($b['status'] !== 200 || !is_array($b['dados'])) { $pendentes++; continue; }
        $x = gralhaEscolherVersao($b['dados'], $n);
        if ($x) {
            gralhaGuardarStatus($pdo, $n, isset($x['etapa_nome']) ? $x['etapa_nome'] : '', isset($x['kanban_type']) ? $x['kanban_type'] : null, !empty($x['arquivado']), isset($x['etapa_cor']) ? $x['etapa_cor'] : null, true);
            $itens[$n] = ['etapa' => isset($x['etapa_nome']) ? $x['etapa_nome'] : '', 'kanban' => isset($x['kanban_type']) ? $x['kanban_type'] : null, 'arquivado' => !empty($x['arquivado']), 'cor' => isset($x['etapa_cor']) ? $x['etapa_cor'] : null, 'achado' => true];
        } else {
            gralhaGuardarStatus($pdo, $n, '', null, false, null, false);
            $itens[$n] = ['etapa' => '', 'kanban' => null, 'arquivado' => false, 'cor' => null, 'achado' => false];
        }
    }
    return ['itens' => $itens, 'pendentes' => $pendentes, 'aviso' => $aviso];
}

// Guarda no cache as listas de pedidos abertos (produção e expedição) do site-gralha. Só tem efeito em modo navegador quando as listas já
// chegaram (nas rodadas em que faltam, gralhaHttp devolve vazio e nada é gravado).
function gralhaAtualizarCacheListas($pdo, $base) {
    gralhaGarantirStatusCache($pdo);
    $total = 0;
    foreach (['producao', 'expedicao'] as $tipo) {
        $r = gralhaHttp('GET', $base . '/pedidos?tipo=' . $tipo . '&arquivado=false&enxuto=1');
        if ($r['status'] !== 200 || !is_array($r['dados'])) continue;
        $porNumero = [];
        foreach ($r['dados'] as $x) {
            if (!is_array($x) || !isset($x['numero']) || !isset($x['id'])) continue;
            $k = trim((string)$x['numero']);
            if (!isset($porNumero[$k]) || (int)$x['id'] > (int)$porNumero[$k]['id']) $porNumero[$k] = $x;
        }
        foreach ($porNumero as $k => $x) {
            gralhaGuardarStatus($pdo, $k, isset($x['etapa_nome']) ? $x['etapa_nome'] : '', isset($x['kanban_type']) ? $x['kanban_type'] : null, !empty($x['arquivado']), isset($x['etapa_cor']) ? $x['etapa_cor'] : null, true);
            $total++;
        }
    }
    return $total;
}

// Status da coluna "Site-gralha" do pedidos.html consultado pelo navegador (mesma ideia da sincronização). Rodadas intermediárias
// não gravam nada (transação desfeita); só a última grava no cache.
function gralhaStatusNavegador($pdo, $numeros, $pre, $forcar) {
    gralhaGarantirStatusCache($pdo);
    $cfg = gralhaConfig($pdo);
    $base = gralhaBase(is_array($cfg) ? $cfg : []);
    $GLOBALS['gralha_navegador'] = ['pre' => is_array($pre) ? $pre : [], 'pend' => []];
    try {
        $r = gralhaStatusLote($pdo, is_array($cfg) ? $cfg : [], $numeros, $forcar);
        if (!empty($GLOBALS['gralha_navegador']['pend'])) {
            return ['pendentes_urls' => array_map('strval', array_keys($GLOBALS['gralha_navegador']['pend'])), 'base' => $base];
        }
        gralhaDescarregarEscritas($pdo);
        return $r;
    } finally {
        unset($GLOBALS['gralha_navegador']);
    }
}

// Importar pedido (tela "Criar novo pedido" do pedidos.html) com a sessão do navegador. Mesma ideia das outras rotas: devolve as URLs que faltam.
function gralhaPedidoNavegador($pdo, $numero, $pre) {
    $cfg = gralhaConfig($pdo);
    $base = gralhaBase(is_array($cfg) ? $cfg : []);
    $GLOBALS['gralha_navegador'] = ['pre' => is_array($pre) ? $pre : [], 'pend' => []];
    try {
        $GLOBALS['gralha_inicio'] = microtime(true);
        $GLOBALS['gralha_limite_tempo'] = 20;
        $ach = gralhaBuscarPedido($pdo, is_array($cfg) ? $cfg : [], $numero);
        if (!empty($GLOBALS['gralha_navegador']['pend'])) {
            return ['pendentes_urls' => array_map('strval', array_keys($GLOBALS['gralha_navegador']['pend'])), 'base' => $base];
        }
        return $ach;
    } finally {
        unset($GLOBALS['gralha_navegador']);
    }
}

// Sem conta no servidor e sem navegador: só devolve o que já está no cache (alimentado pelo Sincronizar do admin e pelo botão do pedidos.html).
function gralhaStatusSoCache($pdo, $numeros) {
    gralhaGarantirStatusCache($pdo);
    $nums = [];
    foreach ((array)$numeros as $n) { $n = preg_replace('/\D/', '', (string)$n); if ($n !== '' && strlen($n) <= 12) $nums[$n] = true; if (count($nums) >= 200) break; }
    $itens = [];
    if ($nums) {
        $ks = array_map('strval', array_keys($nums));
        $st = $pdo->prepare("SELECT * FROM gralha_status_cache WHERE numero IN (" . implode(',', array_fill(0, count($ks), '?')) . ")");
        $st->execute($ks);
        foreach ($st->fetchAll() as $r) $itens[(string)$r['numero']] = ['etapa' => $r['etapa'], 'kanban' => $r['kanban'], 'arquivado' => (bool)$r['arquivado'], 'cor' => $r['cor'], 'achado' => (bool)$r['achado']];
    }
    return ['itens' => $itens, 'pendentes' => 0, 'aviso' => null, 'so_cache' => true];
}

// ---- Mensagens automáticas ao cliente (aparecem no rastreio, dentro da etapa atual) ----
// Os textos ficam no banco e se editam no Painel Admin. Texto em branco = essa etapa não avisa o cliente.
function gralhaMensagensPadrao() {
    return [
        'giro' => '',   // passo interno (pedido pronto aguardando entrega): por padrão não avisa
        'agendamento' => 'Estamos agendando a entrega ou a retirada do seu pedido. Em breve entraremos em contato para combinar o melhor dia.',
        'disponivel' => 'Seu pedido está pronto e a entrega ou a retirada está confirmada, conforme combinado com você.',
        'entregue' => 'Pedido entregue! Obrigado por escolher a Minha Empresa.',
    ];
}

function gralhaMensagensRotulos() {
    return [
        'giro' => 'Pedido pronto (Estoque de Giro)',
        'agendamento' => 'Agendamento de entrega',
        'disponivel' => 'Disponível para entrega ou retirada',
        'entregue' => 'Entregue ao cliente',
    ];
}

function gralhaMensagensConfig($pdo) {
    $textos = [];
    foreach (gralhaMensagensPadrao() as $k => $padrao) {
        $x = lerConfig($pdo, 'gralha_msg_' . $k, null);
        $textos[$k] = ($x === null) ? $padrao : (string)$x;
    }
    return ['ligado' => lerConfig($pdo, 'gralha_msg_ligado', '0') === '1', 'textos' => $textos];
}

// Etapa do site-gralha -> qual mensagem (ou null, quando a etapa não gera aviso: o rastreio já mostra Separando/Marcenaria sozinho).
function gralhaChaveMensagem($etapa) {
    $e = minusculo(trim((string)$etapa));
    if ($e === 'estoque de giro') return 'giro';
    if ($e === 'agendamento de entrega') return 'agendamento';
    if ($e === 'disponível para entrega' || $e === 'disponivel para entrega') return 'disponivel';
    if (strpos($e, 'entregue') === 0) return 'entregue';
    return null;
}

function gralhaGarantirMsgs($pdo) {
    $pdo->exec("CREATE TABLE IF NOT EXISTS gralha_msgs_enviadas (
        pedido_id INT NOT NULL,
        chave VARCHAR(20) NOT NULL,
        enviada_em DATETIME NOT NULL,
        PRIMARY KEY (pedido_id, chave)
    ) DEFAULT CHARSET=utf8mb4");
}

function gralhaMsgJaEnviada($pdo, $pedidoId, $chave) {
    $st = $pdo->prepare("SELECT 1 FROM gralha_msgs_enviadas WHERE pedido_id = ? AND chave = ?");
    $st->execute([(int)$pedidoId, $chave]);
    return (bool)$st->fetchColumn();
}

// Posta a mensagem no rastreio (uma vez por pedido e etapa). Confere a etapa do rastreio no momento de gravar:
// "entregue" só em Concluído; as demais só em Expedição. Devolve true se postou.
function gralhaPostarMensagem($pdo, $m) {
    $id = (int)$m['pedido']['id'];
    $st = $pdo->prepare("SELECT status FROM pedidos WHERE id = ?");
    $st->execute([$id]);
    $p = $st->fetch();
    if (!$p) return false;
    $ok = ($m['chave'] === 'entregue') ? ($p['status'] === 'concluido') : ($p['status'] === 'expedicao');
    if (!$ok) return false;
    $ins = $pdo->prepare("INSERT IGNORE INTO gralha_msgs_enviadas (pedido_id, chave, enviada_em) VALUES (?, ?, NOW())");
    $ins->execute([$id, $m['chave']]);
    if ($ins->rowCount() < 1) return false;   // já tinha sido enviada
    $pdo->prepare("INSERT INTO pedidos_atualizacoes (pedido_id, etapa, mensagem, usuario) VALUES (?, ?, ?, ?)")
        ->execute([$id, $p['status'], $m['texto'], GRALHA_USUARIO_SISTEMA]);
    $pdo->prepare("INSERT INTO pedidos_historico (pedido_id, usuario, acao) VALUES (?, 'SISTEMA', ?)")
        ->execute([$id, 'Atualização postada para o cliente (automática: site-gralha) — ' . $m['chave']]);
    return true;
}

// Data da entrega: 1) fases_concluidas.entrega; 2) último evento da linha do tempo que fala em "Entregue" (ex.: "Movido para Entregue
// Cliente", "Entregue (checkout...)"); 3) sem data (quem grava usa o momento da sincronização). Devolve [data Brasília|null, fonte].
function gralhaDataEntrega($card) {
    if ($card && !empty($card['fases_concluidas']['entrega'])) {
        $d = gralhaUtcParaBrasilia($card['fases_concluidas']['entrega']);
        if ($d) return [$d, 'fases_concluidas'];
    }
    $melhor = null;
    $ignorar = ['anexo', 'anexo_excluido', 'observacao', 'atualizacao', 'versionamento'];
    $tl = ($card && isset($card['timeline']) && is_array($card['timeline'])) ? $card['timeline'] : [];
    foreach ($tl as $e) {
        if (!is_array($e) || empty($e['data']) || !isset($e['descricao'])) continue;
        if (!empty($e['tipo']) && in_array($e['tipo'], $ignorar, true)) continue;
        if (!preg_match('/\bEntregue\b/iu', (string)$e['descricao'])) continue;
        if ($melhor === null || strcmp((string)$e['data'], (string)$melhor) > 0) $melhor = $e['data'];
    }
    if ($melhor !== null) {
        $d = gralhaUtcParaBrasilia($melhor);
        if ($d) return [$d, 'linha_do_tempo'];
    }
    return [null, 'agora'];
}

// Rastreio do cliente. Para cada pedido aberto (Produção/Expedição) pergunta ao site-gralha a etapa:
//  - "Entregue" -> entra no plano (vai para Concluído);
//  - conta quantos estão em cada etapa e aponta divergências (só informativas);
//  - também olha os concluídos nos últimos 14 dias e avisa se o site-gralha NÃO os dá como entregues.
// Cada pedido é conferido no máx. a cada 10 min (o botão do admin ignora esse intervalo).
function gralhaPlanejarRastreio($pdo, $base, $token, $forcar, $orcamento, $intervalo = 60, $textos = []) {
    $saida = ['plano' => [], 'por_etapa' => [], 'por_etapa_pedidos' => [], 'divergencias' => [], 'arquivados_cancelados' => [], 'concluidos_nao_entregues' => [], 'abertos' => 0, 'conferidos' => 0, 'adiados' => 0, 'mensagens' => [], 'mensagens_adiadas' => 0];
    $msgsOk = true;
    try { gralhaGarantirMsgs($pdo); } catch (PDOException $e) { $msgsOk = false; }
    try {
        $abertos = $pdo->query("SELECT id, numero_pedido, cliente_id, cliente_nome, status FROM pedidos WHERE ativo = 1 AND status IN ('producao','expedicao') AND cliente_id IS NOT NULL AND TRIM(cliente_id) <> '' ORDER BY id")->fetchAll();
        $recentes = $pdo->query("SELECT id, numero_pedido, cliente_id, cliente_nome, status FROM pedidos WHERE ativo = 1 AND status = 'concluido' AND concluido_em >= (NOW() - INTERVAL 14 DAY) AND cliente_id IS NOT NULL AND TRIM(cliente_id) <> '' ORDER BY id DESC LIMIT 80")->fetchAll();
    } catch (PDOException $e) { return $saida; }   // banco sem a tabela do rastreio
    $saida['abertos'] = count($abertos);

    $mapa = json_decode((string)lerConfig($pdo, 'gralha_rast_check', ''), true);
    if (!is_array($mapa)) $mapa = [];
    $agora = time(); $novo = [];
    // quem foi conferido há mais tempo vai primeiro: com muitos pedidos e orçamento curto, ninguém fica sem vez
    usort($abertos, function ($a, $b) use ($mapa) {
        $x = isset($mapa[(int)$a['id']]) ? (int)$mapa[(int)$a['id']] : 0;
        $y = isset($mapa[(int)$b['id']]) ? (int)$mapa[(int)$b['id']] : 0;
        return $x < $y ? -1 : ($x > $y ? 1 : 0);
    });
    $etapasExpedicao = ['estoque de giro', 'agendamento de entrega', 'disponível para entrega', 'disponivel para entrega'];

    // listas ativas do site-gralha (1ª fonte): evita "não achado" para quem a busca não devolve
    gralhaIndiceListas($base, $token);
    if (!empty($GLOBALS['gralha_indice_pendente'])) return $saida;   // modo navegador: as listas ainda estão a caminho; a rodada final confere

    $fila = [];
    foreach ($abertos as $r) $fila[] = [$r, false];
    foreach ($recentes as $r) $fila[] = [$r, true];

    foreach ($fila as $par) {
        $r = $par[0]; $recente = $par[1];
        $id = (int)$r['id'];
        $ult = isset($mapa[$id]) ? (int)$mapa[$id] : 0;
        $limiar = $recente ? 900 : $intervalo;   // abertos: no intervalo configurado; concluídos recentes (só informativo): a cada 15 min
        if (!$forcar && $ult > $agora - $limiar) { $novo[$id] = $ult; if (!$recente) $saida['adiados']++; continue; }
        $numeroSite = trim((string)$r['cliente_id']);
        $motivoNaoAchado = null;
        $res = gralhaResumoDaLista($base, $token, $numeroSite);   // na lista ativa: sem custo de busca
        if ($res === null) {
            if ($orcamento <= 0 || gralhaSemTempo()) { if ($ult) $novo[$id] = $ult; if (!$recente) $saida['adiados']++; continue; }
            $orcamento--;
            $res = gralhaBuscarResumo($base, $token, $numeroSite, $motivoNaoAchado);
        }
        $novo[$id] = $agora;
        $etapa = ($res && isset($res['etapa_nome'])) ? trim((string)$res['etapa_nome']) : '';
        // o site-gralha usa mais de um nome para entrega concluída ("Entregue", "Entregue Cliente"): vale qualquer etapa que COMEÇA com "Entregue"
        $entregue = ($etapa !== '' && stripos($etapa, 'entregue') === 0);
        // pedido ARQUIVADO no site-gralha = encerrado lá: o rastreio vai para Concluído (exceto os arquivados como cancelados)
        $arquivado = ($res && !empty($res['arquivado']));

        if ($recente) {
            if ($res && !$entregue && !$arquivado) {
                $saida['concluidos_nao_entregues'][] = ['id_pedido' => $r['cliente_id'], 'cliente' => $r['cliente_nome'], 'site_gralha' => ($etapa !== '' ? $etapa : '(sem etapa)')];
            }
            continue;
        }

        $saida['conferidos']++;
        $rotulo = $res ? ($etapa !== '' ? $etapa : '(sem etapa)') : '(não achado no site-gralha)';
        $saida['por_etapa'][$rotulo] = (isset($saida['por_etapa'][$rotulo]) ? $saida['por_etapa'][$rotulo] : 0) + 1;
        if (!isset($saida['por_etapa_pedidos'][$rotulo])) $saida['por_etapa_pedidos'][$rotulo] = [];
        if (count($saida['por_etapa_pedidos'][$rotulo]) < 300) {   // quais pedidos estão em cada etapa (inclusive os "não achados")
            $item = ['id_pedido' => $r['cliente_id'], 'cliente' => $r['cliente_nome'], 'status_cgp' => $r['status']];
            if (!$res && $motivoNaoAchado) $item['motivo'] = $motivoNaoAchado;
            if ($arquivado) $item['arquivado'] = true;
            $saida['por_etapa_pedidos'][$rotulo][] = $item;
        }

        // mensagem ao cliente para a etapa atual do pedido no site-gralha (só a etapa de agora, nunca as passadas)
        $chaveMsg = ($res && $etapa !== '') ? gralhaChaveMensagem($etapa) : null;
        if ($msgsOk && $chaveMsg !== null && !empty($textos[$chaveMsg]) && !gralhaMsgJaEnviada($pdo, $id, $chaveMsg)) {
            if ($chaveMsg === 'entregue' || $r['status'] === 'expedicao') {
                $saida['mensagens'][] = ['pedido' => $r, 'chave' => $chaveMsg, 'texto' => $textos[$chaveMsg]];
            } else {
                $saida['mensagens_adiadas']++;   // o rastreio ainda está em Produção: a mensagem espera ele chegar na Expedição
            }
        }

        if ($entregue || $arquivado) {
            $card = gralhaCard($base, $token, $res['id']);
            $tipoArq = strtolower(trim((string)(($card && isset($card['arquivamento_tipo'])) ? $card['arquivamento_tipo'] : (isset($res['arquivamento_tipo']) ? $res['arquivamento_tipo'] : ''))));
            if (!$entregue && strpos($tipoArq, 'cancel') !== false) {
                $saida['arquivados_cancelados'][] = ['id_pedido' => $r['cliente_id'], 'cliente' => $r['cliente_nome'], 'site_gralha' => $etapa !== '' ? $etapa : '(sem etapa)', 'tipo' => $tipoArq];
            } else {
                $ent = gralhaDataEntrega($card);
                if (!$entregue && $ent[0] === null && $card) {   // arquivado sem data de entrega: usa a data do arquivamento, se o card trouxer
                    foreach (['arquivado_em', 'data_arquivamento', 'arquivamento_data'] as $kArq) {
                        if (!empty($card[$kArq])) { $dArq = gralhaUtcParaBrasilia($card[$kArq]); if ($dArq) { $ent = [$dArq, 'arquivado']; break; } }
                    }
                }
                $saida['plano'][] = ['pedido' => $r, 'entregue_em' => $ent[0], 'fonte' => ($entregue || $ent[1] !== 'agora') ? $ent[1] : 'arquivado', 'arquivado' => !$entregue];
            }
        } elseif ($r['status'] === 'producao' && in_array(minusculo($etapa), $etapasExpedicao, true)) {
            $saida['divergencias'][] = ['id_pedido' => $r['cliente_id'], 'cliente' => $r['cliente_nome'], 'cgp' => 'Produção', 'site_gralha' => $etapa];
        }
    }
    gravarConfig($pdo, 'gralha_rast_check', json_encode($novo));
    return $saida;
}

// ---- Fila do pedidos.html: marcenaria concluída no site-gralha + Concluído na produção do CGP => AGUARDA a confirmação "Liberado para expedição" ----
// O sync NÃO move a fila: quem confirma (tarefa 3 da fila Marcenaria, no pedidos.html) é uma pessoa, e só então o pedido vai para "Concluído CGP".
// Aqui só se lista o que está esperando (pedidos que ainda não estão em "Concluído CGP").
function gralhaPlanejarFilas($pdo, $pedidosSite, $concluidosAgora) {
    $plano = [];
    try {
        if (!$pdo->query("SHOW TABLES LIKE 'pedidos_filas_estado'")->fetch() || !$pdo->query("SHOW TABLES LIKE 'pedidos_filas'")->fetch()) return $plano;
        $ordC = $pdo->query("SELECT ordem FROM pedidos_filas WHERE chave = 'concluido_cgp' AND tipo = 'principal'")->fetchColumn();
        if ($ordC === false) return $plano;
        $cand = [];   // numero => cliente
        foreach ($pdo->query("SELECT id_pedido, cliente FROM producao WHERE status = 'CONCLUIDO' AND updated_at >= (NOW() - INTERVAL 14 DAY)")->fetchAll() as $r) {
            $n = trim((string)$r['id_pedido']);
            if ($n !== '' && isset($pedidosSite[$n]) && $pedidosSite[$n]['concluido_hora'] !== null) $cand[$n] = (string)$r['cliente'];
        }
        foreach ($concluidosAgora as $n => $cli) $cand[(string)$n] = (string)$cli;   // os que o sync está concluindo agora (site-gralha já confirmou)
        if (!$cand) return $plano;
        $nums = array_map('strval', array_keys($cand));
        foreach (array_chunk($nums, 200) as $lote) {
            $marcas = implode(',', array_fill(0, count($lote), '?'));
            $st = $pdo->prepare("SELECT t.id, TRIM(t.id_pedido) AS numero, e.fila_chave, f.ordem, f.nome AS fila_nome
                                 FROM tarefas t
                                 LEFT JOIN pedidos_filas_estado e ON e.tarefa_id = t.id
                                 LEFT JOIN pedidos_filas f ON f.chave = e.fila_chave
                                 WHERE t.tipo_tarefa = 'pedido' AND TRIM(t.id_pedido) IN ($marcas)");
            $st->execute($lote);
            foreach ($st->fetchAll() as $t) {
                if ($t['fila_chave'] === 'concluido_cgp') continue;
                if ($t['fila_chave'] !== null && $t['ordem'] !== null && (int)$t['ordem'] >= (int)$ordC) continue;   // já está depois (não volta)
                $plano[] = ['tarefa_id' => (int)$t['id'], 'id_pedido' => $t['numero'], 'cliente' => isset($cand[$t['numero']]) ? $cand[$t['numero']] : '',
                            'de' => $t['fila_chave'] === null ? 'Produção (sem registro)' : ($t['fila_nome'] ? $t['fila_nome'] : $t['fila_chave'])];
            }
        }
    } catch (PDOException $e) { /* sem as tabelas das filas: ignora */ }
    return $plano;
}

function gralhaAplicarFila($pdo, $q) {
    $comDesde = (bool)$pdo->query("SHOW COLUMNS FROM `pedidos_filas_estado` LIKE 'fila_desde'")->fetch();
    if ($comDesde) {
        $pdo->prepare("INSERT INTO pedidos_filas_estado (tarefa_id, fila_chave, atualizado_por, atualizado_em, fila_desde) VALUES (?, 'concluido_cgp', ?, NOW(), NOW())
                       ON DUPLICATE KEY UPDATE fila_desde = IF(fila_chave <> 'concluido_cgp', NOW(), COALESCE(fila_desde, atualizado_em)),
                       fila_chave = 'concluido_cgp', atualizado_por = VALUES(atualizado_por), atualizado_em = NOW()")
            ->execute([(int)$q['tarefa_id'], GRALHA_USUARIO_SISTEMA]);
    } else {
        $pdo->prepare("INSERT INTO pedidos_filas_estado (tarefa_id, fila_chave, atualizado_por, atualizado_em) VALUES (?, 'concluido_cgp', ?, NOW())
                       ON DUPLICATE KEY UPDATE fila_chave = 'concluido_cgp', atualizado_por = VALUES(atualizado_por), atualizado_em = NOW()")
            ->execute([(int)$q['tarefa_id'], GRALHA_USUARIO_SISTEMA]);
    }
    try {
        $agora = new DateTime('now', new DateTimeZone('America/Sao_Paulo'));
        $pdo->prepare("INSERT INTO historico_tarefas (tarefa_id, acao, detalhes, usuario, data_hora, data_iso, dados_extras) VALUES (?, ?, ?, ?, ?, ?, ?)")
            ->execute([(int)$q['tarefa_id'], 'Pedido movido de fila', 'Fila: ' . $q['de'] . ' → Concluído CGP (marcenaria concluída no site-gralha)', GRALHA_USUARIO_SISTEMA,
                       $agora->format('d/m/Y H:i:s'), $agora->format('Y-m-d H:i:s'), json_encode(['origem' => 'site-gralha'])]);
    } catch (PDOException $e) { /* o histórico é secundário */ }
}

function gralhaSincronizarInterno($pdo, $cfg, $aplicar, $forcar = false) {
    unset($GLOBALS['gralha_indice'], $GLOBALS['gralha_indice_pendente']);   // listas ativas do site-gralha: valem só nesta execução
    $base = rtrim(!empty($cfg['api']) ? $cfg['api'] : GRALHA_API_PADRAO, '/');
    $limite = isset($cfg['limite']) ? max(1, (int)$cfg['limite']) : 25;
    $rel = ['ok' => true, 'modo' => $aplicar ? 'aplicado' : 'relatorio', 'executado_em' => date('Y-m-d H:i:s'),
            'acoes' => [], 'rastreio' => [], 'vagas' => [], 'filas' => [], 'divergencias' => [], 'erros' => []];

    // 1) token do site-gralha: reaproveita o guardado (só faz login quando precisa; ver gralhaTokenCache)
    $tk = gralhaTokenCache($pdo, $cfg);
    if (!empty($tk['fora_horario'])) {
        return ['ok' => true, 'modo' => $rel['modo'], 'pulado' => 'O site-gralha está fora do horário de acesso; nada foi feito.'];
    }
    if (!empty($tk['bloqueado'])) {
        return ['ok' => true, 'modo' => $rel['modo'], 'pulado' => $tk['erro'] . ' Nada foi feito.'];
    }
    if (isset($tk['erro'])) {
        return ['ok' => false, 'erro' => $tk['erro']];
    }
    $token = $tk['token'];

    // 2) calendário da marcenaria: mês anterior + mês atual (o mês atual é obrigatório)
    $dia = hojeBrasil();
    $meses = [];
    foreach ([['first day of last month', 'last day of last month', false], ['first day of this month', 'last day of this month', true]] as $def) {
        $ini = new DateTime($dia); $ini->modify($def[0]);
        $fim = new DateTime($dia); $fim->modify($def[1]);
        $meses[] = [$ini, $fim, $def[2]];
    }
    $pedidos = [];      // numero => ['estado'=>..., 'concluido_hora'=>...]
    $separacao = [];    // numero => true
    foreach ($meses as $m) {
        $url = $base . '/pedidos/calendario/marcenaria?resumo=tv&data_inicio=' . $m[0]->format('Y-m-d') . '&data_fim=' . $m[1]->format('Y-m-d');
        $r = gralhaHttp('GET', $url, null, $token);
        if ($r['status'] === 401) {   // token vencido ou derrubado por um login em outro lugar: entra de novo uma única vez
            $tk = gralhaTokenCache($pdo, $cfg, true);
            if (!empty($tk['bloqueado']) || !empty($tk['fora_horario'])) return ['ok' => true, 'modo' => $rel['modo'], 'pulado' => $tk['erro'] . ' Nada foi feito.'];
            if (isset($tk['erro'])) return ['ok' => false, 'erro' => $tk['erro']];
            $token = $tk['token'];
            $r = gralhaHttp('GET', $url, null, $token);
        }
        if ($r['status'] !== 200 || !is_array($r['dados'])) {
            if ($m[2]) return ['ok' => false, 'erro' => 'Não consegui ler o calendário do site-gralha (HTTP ' . $r['status'] . '). Nada foi alterado.'];
            continue;
        }
        $lista = isset($r['dados']['pedidos']) && is_array($r['dados']['pedidos']) ? $r['dados']['pedidos'] : [];
        foreach ($lista as $p) {
            $n = trim((string)(isset($p['numero']) ? $p['numero'] : ''));
            if ($n === '') continue;
            $conc = isset($p['concluido_hora']) && $p['concluido_hora'] !== null && $p['concluido_hora'] !== '' ? (string)$p['concluido_hora'] : null;
            if (!isset($pedidos[$n]) || ($conc !== null && $pedidos[$n]['concluido_hora'] === null)) {
                $pedidos[$n] = ['estado' => isset($p['estado']) ? (string)$p['estado'] : '', 'concluido_hora' => $conc];
            }
        }
        if ($m[2]) {
            $grupos = isset($r['dados']['separacao']) && is_array($r['dados']['separacao']) ? $r['dados']['separacao'] : [];
            foreach ($grupos as $g) {
                $ps = isset($g['pedidos']) && is_array($g['pedidos']) ? $g['pedidos'] : [];
                foreach ($ps as $p) { if (isset($p['numero'])) $separacao[trim((string)$p['numero'])] = true; }
            }
        }
    }
    // resposta vazia do outro lado = algo errado; não mexe em nada
    if (count($pedidos) === 0 && count($separacao) === 0) {
        return ['ok' => false, 'erro' => 'O site-gralha devolveu o calendário vazio; por segurança nada foi alterado.'];
    }
    $rel['site_gralha'] = ['pedidos' => count($pedidos), 'em_separacao' => count($separacao)];

    // 3) pedidos abertos do CGP
    $abertos = $pdo->query("SELECT * FROM producao WHERE status IN ('EXPEDICAO','PRODUZINDO') ORDER BY id")->fetchAll();
    $rel['cgp_abertos'] = count($abertos);
    $semCorrespondencia = 0;
    $listaSemCorrespondencia = [];
    $plano = [];   // lista de ['row'=>..., 'passos'=>['PRODUZINDO','CONCLUIDO'], 'hora'=>..., 'info'=>vaga/quem]
    foreach ($abertos as $row) {
        $n = trim((string)$row['id_pedido']);
        $g = isset($pedidos[$n]) ? $pedidos[$n] : null;
        $emSep = isset($separacao[$n]);
        if ($g === null && !$emSep) {
            $semCorrespondencia++;
            if (count($listaSemCorrespondencia) < 300) $listaSemCorrespondencia[] = ['id_pedido' => $n, 'cliente' => $row['cliente'], 'status_cgp' => $row['status'], 'dia' => substr((string)$row['data_producao'], 0, 10)];
            continue;
        }

        $concluidoLa = $g !== null && $g['concluido_hora'] !== null;
        $naMarcenaria = $g !== null && !$emSep && ($concluidoLa || $g['estado'] === 'producao');

        if ($row['status'] === 'EXPEDICAO') {
            if ($naMarcenaria) {
                $plano[] = ['row' => $row, 'passos' => $concluidoLa ? ['PRODUZINDO', 'CONCLUIDO'] : ['PRODUZINDO'], 'hora' => $concluidoLa ? $g['concluido_hora'] : null, 'info' => null];
            }
        } else { // PRODUZINDO
            if ($concluidoLa) {
                $plano[] = ['row' => $row, 'passos' => ['CONCLUIDO'], 'hora' => $g['concluido_hora'], 'info' => null];
            } elseif ($emSep) {
                $rel['divergencias'][] = ['id_pedido' => $n, 'cliente' => $row['cliente'], 'cgp' => 'PRODUZINDO', 'site_gralha' => 'ainda em separação'];
            }
        }
    }
    $rel['sem_correspondencia_no_site_gralha'] = $semCorrespondencia;
    $rel['sem_correspondencia'] = $listaSemCorrespondencia;

    // vaga e quem registrou: vêm do card do site-gralha (só dos pedidos que vão ser concluídos)
    $orcCards = 20;
    foreach ($plano as $k => $p) {
        if (!in_array('CONCLUIDO', $p['passos'], true) || $orcCards <= 0 || gralhaSemTempo()) continue;
        $orcCards--;
        $plano[$k]['info'] = gralhaInfoPorNumero($base, $token, trim((string)$p['row']['id_pedido']));
    }
    foreach ($plano as $p) {
        $rel['acoes'][] = ['id_pedido' => $p['row']['id_pedido'], 'cliente' => $p['row']['cliente'],
                           'de' => $p['row']['status'], 'passos' => implode(' > ', $p['passos']), 'hora_conclusao_site_gralha' => $p['hora'],
                           'vaga' => $p['info'] ? $p['info']['vaga'] : null, 'registrado_por' => $p['info'] ? $p['info']['por'] : null];
    }

    // vaga dos que o automático já concluiu sem vaga + rastreio do cliente (entregue -> concluído)
    $planoVagas = gralhaPlanejarVagas($pdo, $base, $token, $forcar, 8);
    $intervaloRast = isset($cfg['rastreio_intervalo']) ? max(60, (int)$cfg['rastreio_intervalo'] * 60) : 60;
    $msgCfg = gralhaMensagensConfig($pdo);
    $saidaRast = gralhaPlanejarRastreio($pdo, $base, $token, $forcar, $forcar ? 120 : 30, $intervaloRast, $msgCfg['textos']);
    $planoRast = $saidaRast['plano'];
    $rel['rastreio_resumo'] = ['abertos' => $saidaRast['abertos'], 'conferidos' => $saidaRast['conferidos'], 'entregues_no_site' => count($planoRast),
                               'por_etapa' => $saidaRast['por_etapa'], 'por_etapa_pedidos' => $saidaRast['por_etapa_pedidos'], 'adiados' => $saidaRast['adiados']];
    $rel['rastreio_divergencias'] = $saidaRast['divergencias'];
    $rel['rastreio_arquivados_cancelados'] = $saidaRast['arquivados_cancelados'];
    $rel['concluidos_nao_entregues'] = $saidaRast['concluidos_nao_entregues'];
    $rel['mensagens_ativas'] = $msgCfg['ligado'];
    $rel['mensagens_adiadas'] = $saidaRast['mensagens_adiadas'];
    $rel['mensagens'] = [];
    foreach ($saidaRast['mensagens'] as $m) {
        $rel['mensagens'][] = ['id_pedido' => $m['pedido']['cliente_id'], 'cliente' => $m['pedido']['cliente_nome'], 'chave' => $m['chave'], 'texto' => $m['texto']];
    }
    // fila do pedidos.html: quem está concluído (ou vai ficar agora) e com a marcenaria concluída no site-gralha vai para "Concluído CGP"
    $concluidosAgora = [];
    foreach ($plano as $p) { if (in_array('CONCLUIDO', $p['passos'], true)) $concluidosAgora[trim((string)$p['row']['id_pedido'])] = (string)$p['row']['cliente']; }
    $planoFilas = gralhaPlanejarFilas($pdo, $pedidos, $concluidosAgora);
    foreach ($planoFilas as $q) { $rel['filas'][] = ['id_pedido' => $q['id_pedido'], 'cliente' => $q['cliente'], 'de' => $q['de'], 'para' => 'aguarda "Liberado para expedição"']; }
    foreach ($planoVagas as $v) {
        $rel['vagas'][] = ['id_pedido' => $v['row']['id_pedido'], 'cliente' => $v['row']['cliente'], 'vaga' => $v['info']['vaga'], 'registrado_por' => $v['info']['por']];
    }
    foreach ($planoRast as $q) {
        $rel['rastreio'][] = ['id_pedido' => $q['pedido']['cliente_id'], 'cliente' => $q['pedido']['cliente_nome'], 'de' => $q['pedido']['status'],
                              'para' => 'concluido', 'entregue_em' => $q['entregue_em'], 'fonte' => $q['fonte'], 'arquivado' => !empty($q['arquivado'])];
    }

    // 4) grava (só com aplicar), respeitando a trava de lote
    $totalMudancas = count($plano) + count($planoRast) + ($msgCfg['ligado'] ? count($saidaRast['mensagens']) : 0);
    if ($aplicar && $totalMudancas > $limite) {
        $rel['modo'] = 'relatorio';
        $rel['erros'][] = 'Seriam ' . $totalMudancas . ' mudanças de uma vez (limite ' . $limite . '). Nada foi gravado; confira o relatório e, se estiver certo, aumente a "trava de lote" no Painel Admin.';
        $aplicar = false;
    }
    if ($aplicar) {
        foreach ($plano as $p) {
            $id = (int)$p['row']['id'];
            $atual = $p['row']['status'];
            foreach ($p['passos'] as $novo) {
                try {
                    $info = ($novo === 'CONCLUIDO') ? $p['info'] : null;
                    $hist = ['origem' => 'site-gralha'];
                    if ($novo === 'CONCLUIDO') {
                        if ($info && !empty($info['vaga'])) {
                            $hist['vaga'] = $info['vaga'];
                            $hist['registrado_por'] = !empty($info['por']) ? $info['por'] : 'Site Empresa';
                            $hist['registrado_no_cgp_por'] = GRALHA_USUARIO_SISTEMA;
                        } else {
                            $hist['sem_vaga'] = true;
                        }
                        if ($p['hora'] !== null) $hist['hora_conclusao_site_gralha'] = $p['hora'];
                    }
                    $r = mudarStatus($pdo, $id, $novo, GRALHA_USUARIO_SISTEMA, $atual, ['historico' => $hist]);
                    if (isset($r['erro'])) {
                        $rel['erros'][] = 'Pedido ' . $p['row']['id_pedido'] . ': ' . ($r['erro'] === 'status_diferente' ? 'o status mudou no CGP enquanto sincronizava; pulei' : $r['erro']);
                        break;
                    }
                    if (!empty($r['mudou'])) {
                        if ($novo === 'PRODUZINDO') criarNotificacao($pdo, 'separado', $r['row'], 'Separado — confirmado pelo site Empresa');
                        else criarNotificacao($pdo, 'concluido_marcenaria', $r['row'], !empty($hist['vaga']) ? $hist['vaga'] . ' • por ' . $hist['registrado_por'] : 'Concluído no site Empresa (sem vaga)');
                    }
                    $atual = $novo;
                } catch (Exception $e) {
                    $rel['erros'][] = 'Pedido ' . $p['row']['id_pedido'] . ': ' . $e->getMessage();
                    break;
                }
            }
        }

        // completa a vaga dos que já estavam concluídos sem vaga (não muda o status: só acrescenta ao histórico)
        foreach ($planoVagas as $v) {
            try {
                $extra = ['vaga' => $v['info']['vaga'], 'registrado_por' => !empty($v['info']['por']) ? $v['info']['por'] : 'Site Empresa',
                          'registrado_no_cgp_por' => GRALHA_USUARIO_SISTEMA, 'origem' => 'site-gralha', 'complemento' => true];
                if (!empty($v['info']['em'])) $extra['data_hora'] = $v['info']['em'];
                $hist = anexarHistorico($v['row'], 'CONCLUIDO', GRALHA_USUARIO_SISTEMA, $extra);
                $pdo->prepare("UPDATE producao SET status_history = ?, updated_by = ?, updated_at = NOW() WHERE id = ? AND status = 'CONCLUIDO'")
                    ->execute([$hist, GRALHA_USUARIO_SISTEMA, (int)$v['row']['id']]);
            } catch (Exception $e) {
                $rel['erros'][] = 'Vaga do pedido ' . $v['row']['id_pedido'] . ': ' . $e->getMessage();
            }
        }

        // rastreio do cliente: entregue no site-gralha = Concluído
        foreach ($planoRast as $q) {
            try {
                $up = $pdo->prepare("UPDATE pedidos SET status = 'concluido', data_status_alterado = NOW(), concluido_em = ? WHERE id = ? AND status IN ('producao','expedicao')");
                $up->execute([$q['entregue_em'] ? $q['entregue_em'] : date('Y-m-d H:i:s'), (int)$q['pedido']['id']]);
                if ($up->rowCount() > 0) {
                    $pdo->prepare("INSERT INTO pedidos_historico (pedido_id, usuario, acao, status_anterior, status_novo) VALUES (?, 'SISTEMA', ?, ?, 'concluido')")
                        ->execute([(int)$q['pedido']['id'], (!empty($q['arquivado']) ? 'Avançou para Concluído (automático: pedido arquivado no site-gralha)' : 'Avançou para Concluído (automático: entregue no site-gralha)'), $q['pedido']['status']]);
                }
            } catch (PDOException $e) {
                $rel['erros'][] = 'Rastreio do pedido ' . $q['pedido']['cliente_id'] . ': ' . $e->getMessage();
            }
        }

        // mensagens ao cliente (só com o interruptor ligado no Painel Admin)
        if ($msgCfg['ligado']) {
            foreach ($saidaRast['mensagens'] as $m) {
                try {
                    if (gralhaPostarMensagem($pdo, $m)) $rel['mensagens_enviadas'][] = $m['pedido']['cliente_id'] . ':' . $m['chave'];
                } catch (PDOException $e) {
                    $rel['erros'][] = 'Mensagem ao cliente do pedido ' . $m['pedido']['cliente_id'] . ': ' . $e->getMessage();
                }
            }
        }
    }

    // O registro no log do painel é feito por gralhaRegistrarExecucao(), na rodada final (não nas rodadas intermediárias do navegador).
    return $rel;
}
