<?php
// ============================================================
// API - SISTEMA DE RASTREIO DE PEDIDOS
// Arquivo: /cgp/api_pedidos.php  (fica hospedado na Empresa, junto do banco)
// A tela administrativa (rastreio.html) pode ficar em outro domínio
// (ex: SEU-DOMINIO) e consome esta API via CORS.
// ============================================================

header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, POST, PUT, PATCH, DELETE, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization, X-Usuario, X-User-Role');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') { http_response_code(200); exit; }

// ---- ONDE FICA A TELA PÚBLICA DE RASTREIO DO CLIENTE ----
// De propósito continua na SEU-DOMINIO (link com a marca da Empresa pro cliente).
// O rastreio_publico.html que fica LÁ precisa ter o API_URL absoluto apontando pra esta API
// (SEU-DOMINIO/cgp/api/api_pedidos.php) — é CORS puro (Access-Control-Allow-Origin: * acima).
// Se o link der "expirado"/erro, o problema normalmente é essa página na Empresa estar
// desatualizada (com API_URL relativo, chamando a API velha que saiu de lá).
define('RASTREIO_PUBLICO_BASE_URL', 'https://SEU-DOMINIO/cgp');

// ---- ETAPAS DA FILA (nessa ordem) ----
// Se um dia precisar de etapas internas mais granulares, é só editar aqui
// e ajustar o rótulo em STATUS_LABEL — o cliente sempre vê a versão dele
// mapeada lá no front (rastreio.html / futura tela pública).
const STATUS_ORDER = ['insercao', 'financeiro', 'cgp', 'producao', 'expedicao', 'concluido'];
const STATUS_LABEL = [
    'insercao'   => 'Inserção',
    'financeiro' => 'Financeiro',
    'cgp'        => 'CGP',
    'producao'   => 'Produção',
    'expedicao'  => 'Expedição',
    'concluido'  => 'Concluído',
    'cancelado'  => 'Cancelado'
];

// ---- SUB-ETAPAS DA PRODUÇÃO (o que o cliente vê dentro da etapa "Produção") ----
// 1) "Separando itens para produção": enquanto o pedido está na expedição (producao.html);
// 2) "Em produção na marcenaria": quando a expedição dá baixa pelo link de separação (ou alguém passa o
//    pedido para Produzindo no producao.html). É aqui que aparece a frase padrão do prazo da marcenaria.
// Tudo é lido da tabela `producao` (mesmo banco), então o rastreio acompanha o producao.html sem precisar de aviso extra.
const PRODUCAO_FRASE_PRAZO = 'Prazo de conclusão da marcenaria: 1 a 2 dias úteis.';

// ---- CONEXÃO ----
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/auth.php';
porteiro(['GET rastreio_publico', 'POST rastreio_publico']);
$host = CGP_DB_HOST;
$dbname = CGP_DB_NAME;
$username = CGP_DB_USER;
$password = CGP_DB_PASS;

try {
    $pdo = new PDO("mysql:host=$host;dbname=$dbname;charset=utf8mb4", $username, $password, [PDO::MYSQL_ATTR_INIT_COMMAND => "SET SESSION sql_mode='NO_ENGINE_SUBSTITUTION', time_zone='-03:00'"]);
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    http_response_code(500);
    echo json_encode(['error' => 'Erro ao conectar ao banco.']);
    exit;
}

// ---- CRIAÇÃO AUTOMÁTICA DAS TABELAS ----
function criarTabelas($pdo) {
    $pdo->exec("CREATE TABLE IF NOT EXISTS `pedidos` (
        `id` INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
        `numero_pedido` VARCHAR(30) NOT NULL UNIQUE,
        `cliente_id` VARCHAR(50) DEFAULT NULL,
        `cliente_nome` VARCHAR(150) NOT NULL,
        `cliente_contato` VARCHAR(150) DEFAULT NULL,
        `descricao` TEXT DEFAULT NULL,
        `observacoes` TEXT DEFAULT NULL,
        `qtd_portas_normais` INT DEFAULT 0,
        `qtd_portas_correr` INT DEFAULT 0,
        `status` VARCHAR(30) NOT NULL DEFAULT 'insercao',
        `prazo_data` DATE DEFAULT NULL,
        `prazo_total_dias` INT DEFAULT NULL,
        `prazo_definido_por` VARCHAR(100) DEFAULT NULL,
        `prazo_definido_em` DATETIME DEFAULT NULL,
        `prazo_recalculado_em` DATETIME DEFAULT NULL,
        `conversa_encerrada_em` DATETIME DEFAULT NULL,
        `data_criacao` DATETIME DEFAULT CURRENT_TIMESTAMP,
        `data_status_alterado` DATETIME DEFAULT NULL,
        `concluido_em` DATETIME DEFAULT NULL,
        `cancelado_em` DATETIME DEFAULT NULL,
        `motivo_cancelamento` TEXT DEFAULT NULL,
        `criado_por` VARCHAR(100) DEFAULT NULL,
        `atualizado_em` DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        `token_rastreio` VARCHAR(64) DEFAULT NULL,
        `ativo` TINYINT(1) DEFAULT 1,
        INDEX `idx_status` (`status`),
        INDEX `idx_ativo` (`ativo`),
        INDEX `idx_token` (`token_rastreio`),
        INDEX `idx_cliente_id` (`cliente_id`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    $pdo->exec("CREATE TABLE IF NOT EXISTS `pedidos_historico` (
        `id` INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
        `pedido_id` INT NOT NULL,
        `usuario` VARCHAR(100) NOT NULL,
        `acao` VARCHAR(255) NOT NULL,
        `status_anterior` VARCHAR(30) DEFAULT NULL,
        `status_novo` VARCHAR(30) DEFAULT NULL,
        `data_criacao` DATETIME DEFAULT CURRENT_TIMESTAMP,
        INDEX `idx_pedido` (`pedido_id`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    // notas de status em tempo real, "presas" na etapa em que foram postadas —
    // aparecem como sub-tópicos dentro da etapa atual pro cliente (sem autor).
    $pdo->exec("CREATE TABLE IF NOT EXISTS `pedidos_atualizacoes` (
        `id` INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
        `pedido_id` INT NOT NULL,
        `etapa` VARCHAR(30) NOT NULL,
        `mensagem` TEXT NOT NULL,
        `usuario` VARCHAR(100) NOT NULL,
        `editado_em` DATETIME DEFAULT NULL,
        `data_criacao` DATETIME DEFAULT CURRENT_TIMESTAMP,
        INDEX `idx_pedido` (`pedido_id`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    // chat do pedido — cliente fala com a equipe e vice-versa. 'tipo'=aviso é
    // usado pra recalculo de prazo (mensagem de desculpa), com destaque visual.
    $pdo->exec("CREATE TABLE IF NOT EXISTS `pedidos_mensagens` (
        `id` INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
        `pedido_id` INT NOT NULL,
        `remetente` VARCHAR(20) NOT NULL,
        `tipo` VARCHAR(20) DEFAULT 'mensagem',
        `mensagem` TEXT DEFAULT NULL,
        `imagem` LONGTEXT DEFAULT NULL,
        `usuario` VARCHAR(100) DEFAULT NULL,
        `lida_equipe` TINYINT(1) DEFAULT 0,
        `data_criacao` DATETIME DEFAULT CURRENT_TIMESTAMP,
        INDEX `idx_pedido` (`pedido_id`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    // migração idempotente — cobre bancos criados antes de alguma coluna nova
    $novasCols = [
        "prazo_total_dias INT DEFAULT NULL",
        "token_rastreio VARCHAR(64) DEFAULT NULL",
        "cliente_id VARCHAR(50) DEFAULT NULL",
        "prazo_recalculado_em DATETIME DEFAULT NULL",
        "conversa_encerrada_em DATETIME DEFAULT NULL",
        "qtd_portas_normais INT DEFAULT 0",
        "qtd_portas_correr INT DEFAULT 0",
        "sync_producao_em DATETIME DEFAULT NULL"
    ];
    foreach ($novasCols as $col) {
        try { $pdo->exec("ALTER TABLE `pedidos` ADD COLUMN $col"); } catch (PDOException $e) { /* já existe */ }
    }
    $novasColsMsg = [
        "imagem LONGTEXT DEFAULT NULL",
        "lida_equipe TINYINT(1) DEFAULT 0"
    ];
    foreach ($novasColsMsg as $col) {
        try { $pdo->exec("ALTER TABLE `pedidos_mensagens` ADD COLUMN $col"); } catch (PDOException $e) { /* já existe */ }
    }
    try { $pdo->exec("ALTER TABLE `pedidos_atualizacoes` ADD COLUMN `editado_em` DATETIME DEFAULT NULL"); } catch (PDOException $e) { /* já existe */ }
}
try { criarTabelas($pdo); } catch (PDOException $e) { /* ignora se já existem */ }

// ---- HELPERS ----
$method = $_SERVER['REQUEST_METHOD'];
$path = isset($_GET['route']) ? trim($_GET['route'], '/') : '';

function usuarioAtual() {
    return !empty($_SERVER['HTTP_X_USUARIO']) ? $_SERVER['HTTP_X_USUARIO'] : 'SISTEMA';
}
function body() { return json_decode(file_get_contents('php://input'), true) ?: []; }
function hist($pdo, $id, $acao, $sa = null, $sn = null) {
    $st = $pdo->prepare("INSERT INTO pedidos_historico (pedido_id, usuario, acao, status_anterior, status_novo) VALUES (?, ?, ?, ?, ?)");
    $st->execute([$id, usuarioAtual(), $acao, $sa, $sn]);
}
function buildLinkPublico($token) {
    if (RASTREIO_PUBLICO_BASE_URL !== '') {
        $base = rtrim(RASTREIO_PUBLICO_BASE_URL, '/');
    } else {
        $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
        $base = rtrim($scheme . '://' . ($_SERVER['HTTP_HOST'] ?? 'SEU-DOMINIO') . dirname($_SERVER['SCRIPT_NAME'] ?? '/cgp/'), '/');
    }
    return $base . '/rastreio_publico.html?t=' . $token;
}
function gerarNumero($pdo) {
    do {
        $n = 'PED' . date('ymd') . str_pad(rand(1, 9999), 4, '0', STR_PAD_LEFT);
        $chk = $pdo->prepare("SELECT id FROM pedidos WHERE numero_pedido = ?");
        $chk->execute([$n]);
    } while ($chk->fetch());
    return $n;
}
function calcularProgresso($p) {
    $p['prazo_percentual'] = null;
    $p['dias_passados'] = null;
    $p['dias_restantes'] = null;
    $p['atrasado'] = false;

    if (!empty($p['prazo_data'])) {
        // se o prazo já foi recalculado (imprevisto), o progresso conta a
        // partir do recálculo — senão o % ficaria estranho usando a criação original
        $baseInicio = !empty($p['prazo_recalculado_em']) ? new DateTime($p['prazo_recalculado_em']) : new DateTime($p['data_criacao']);
        $prazo = new DateTime($p['prazo_data']);
        $hoje = new DateTime();
        $totalDias = max(1, intval($p['prazo_total_dias'] ?: $baseInicio->diff($prazo)->days ?: 1));
        $passados = $baseInicio->diff($hoje)->days;
        $pct = ($passados / $totalDias) * 100;
        if ($pct < 0) $pct = 0;
        if ($pct > 100) $pct = 100;
        $p['prazo_percentual'] = round($pct);
        $p['dias_passados'] = $passados;
        $p['dias_restantes'] = intval($hoje->diff($prazo)->format('%r%a'));
        $p['atrasado'] = ($hoje > $prazo && $p['status'] !== 'concluido' && $p['status'] !== 'cancelado');
    }
    $idx = array_search($p['status'], STATUS_ORDER);
    $p['etapa_percentual'] = $idx !== false ? round((($idx + 1) / count(STATUS_ORDER)) * 100) : null;
    $p['status_label'] = STATUS_LABEL[$p['status']] ?? $p['status'];

    // identificação de conclusão: terminou adiantado, no prazo ou atrasado —
    // e quantos dias levou do início ao fim (pra média do dashboard)
    $p['conclusao_status'] = null;
    $p['dias_diferenca_prazo'] = null;
    $p['dias_para_concluir'] = null;
    if ($p['status'] === 'concluido' && !empty($p['concluido_em'])) {
        $p['dias_para_concluir'] = (new DateTime($p['data_criacao']))->diff(new DateTime($p['concluido_em']))->days;
        if (!empty($p['prazo_data'])) {
            $concluidoDia = new DateTime((new DateTime($p['concluido_em']))->format('Y-m-d'));
            $prazoDia = new DateTime((new DateTime($p['prazo_data']))->format('Y-m-d'));
            $dias = $prazoDia->diff($concluidoDia)->days;
            if ($concluidoDia < $prazoDia) { $p['conclusao_status'] = 'antecipado'; $p['dias_diferenca_prazo'] = $dias; }
            elseif ($concluidoDia > $prazoDia) { $p['conclusao_status'] = 'atrasado'; $p['dias_diferenca_prazo'] = -$dias; }
            else { $p['conclusao_status'] = 'no_prazo'; $p['dias_diferenca_prazo'] = 0; }
        }
    }
    unset($p['token_rastreio']);
    return $p;
}

// O pedido (cliente_id = "ID do Pedido" do producao.html) já foi separado pela expedição?
// Devolve ['separado' => bool, 'data' => quando saiu da expedição|null], ou null se não der pra consultar a produção.
// Vários lançamentos com o mesmo ID: só conta como separado quando todos já saíram da expedição.
function infoSeparacaoProducao($pdo, $clienteId) {
    $clienteId = trim((string)$clienteId);
    if ($clienteId === '') return ['separado' => false, 'data' => null];
    try {
        $st = $pdo->prepare("SELECT status, status_history, data_producao FROM producao WHERE id_pedido = ?");
        $st->execute([$clienteId]);
        $rows = $st->fetchAll();
    } catch (PDOException $e) {
        return null;   // sem a tabela de produção o cliente continua vendo a linha do tempo de sempre
    }
    if (!$rows) return ['separado' => false, 'data' => null];

    $data = null;
    $prazo = null;   // dia da marcenaria no calendário do producao.html (o mais distante, se houver vários lançamentos)
    foreach ($rows as $r) {
        $dp = substr((string)$r['data_producao'], 0, 10);
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $dp) && ($prazo === null || $dp > $prazo)) $prazo = $dp;
        if ($r['status'] === 'EXPEDICAO' || $r['status'] === 'NAO_INICIADO') return ['separado' => false, 'data' => null];
        $h = json_decode((string)$r['status_history'], true);
        if (!is_array($h)) $h = [];
        $ultExp = -1;
        foreach ($h as $i => $e) { if (isset($e['status']) && $e['status'] === 'EXPEDICAO') $ultExp = $i; }
        $sep = null;
        $achou = false;
        for ($j = $ultExp + 1; $j < count($h); $j++) {
            if (isset($h[$j]['status']) && ($h[$j]['status'] === 'PRODUZINDO' || $h[$j]['status'] === 'CONCLUIDO')) {
                $achou = true;
                $sep = isset($h[$j]['data_hora']) ? $h[$j]['data_hora'] : null;
                break;
            }
        }
        // pedido que nunca passou pela expedição (fluxo antigo): estar produzindo/concluído já quer dizer "separado"
        if (!$achou && $ultExp === -1 && ($r['status'] === 'PRODUZINDO' || $r['status'] === 'CONCLUIDO')) $achou = true;
        if (!$achou) return ['separado' => false, 'data' => null];
        if ($sep && ($data === null || $sep > $data)) $data = $sep;
    }
    return ['separado' => true, 'data' => $data, 'prazo' => $prazo];
}

// Sincronização automática com o producao.html: pedido que está na etapa "Produção" do rastreio e já foi
// CONCLUÍDO na produção (todos os lançamentos com o mesmo ID) avança sozinho para a Expedição. Rede de segurança para quando o
// "avançar fila" que o producao.html dispara falha (rede, CORS, pedido cadastrado depois, etc.). Roda a cada leitura do rastreio.
// Só uma vez por pedido (sync_producao_em): se alguém voltar o pedido para Produção de propósito, ele não avança de novo.
function sincronizarComProducao($pdo) {
    try {
        $pend = $pdo->query("SELECT id, cliente_id FROM pedidos
            WHERE ativo = 1 AND status = 'producao' AND sync_producao_em IS NULL AND cliente_id IS NOT NULL AND TRIM(cliente_id) <> ''")->fetchAll();
        if (!$pend) return;
        $st = $pdo->prepare("SELECT status FROM producao WHERE id_pedido = ?");
        foreach ($pend as $p) {
            $st->execute([trim($p['cliente_id'])]);
            $rows = $st->fetchAll();
            if (!$rows) continue;
            $todos = true;
            foreach ($rows as $r) { if ($r['status'] !== 'CONCLUIDO') { $todos = false; break; } }
            if (!$todos) continue;
            $up = $pdo->prepare("UPDATE pedidos SET status = 'expedicao', data_status_alterado = NOW(), sync_producao_em = NOW() WHERE id = ? AND status = 'producao'");
            $up->execute([$p['id']]);
            if ($up->rowCount() > 0) {
                $pdo->prepare("INSERT INTO pedidos_historico (pedido_id, usuario, acao, status_anterior, status_novo) VALUES (?, 'SISTEMA', ?, 'producao', 'expedicao')")
                    ->execute([$p['id'], 'Avançou para Expedição (automático: produção concluída no producao.html)']);
            }
        }
    } catch (PDOException $e) { /* sem a tabela de produção ou coluna ainda não criada: segue sem sincronizar */ }
}

// As 2 sub-etapas da Produção. $etapaConcluida = o pedido já passou da Produção (as duas ficam ✅).
function montarSubetapasProducao($pdo, $p, $dataEntradaProducao, $etapaConcluida) {
    $info = infoSeparacaoProducao($pdo, $p['cliente_id'] ?? '');
    if ($info === null) return null;

    $sep = [
        'chave' => 'separando', 'label' => 'Separando itens para produção',
        'descricao' => 'Estamos conferindo e separando os itens do seu pedido para enviar à marcenaria.',
        'concluida' => false, 'atual' => false, 'data' => $dataEntradaProducao
    ];
    $prod = [
        'chave' => 'em_producao', 'label' => 'Em produção na marcenaria',
        'descricao' => 'Começa assim que a separação dos itens terminar.',
        'concluida' => false, 'atual' => false, 'data' => null
    ];
    if ($etapaConcluida) {
        $sep['concluida'] = true;
        $prod['concluida'] = true;
        $prod['descricao'] = 'Produção na marcenaria finalizada.';
        $prod['data'] = $info['data'];
    } elseif ($info['separado']) {
        $sep['concluida'] = true;
        $prod['atual'] = true;
        // com o dia da marcenaria já marcado no calendário, o cliente vê a data; sem ele, a frase padrão
        $prod['descricao'] = !empty($info['prazo']) ? 'Prazo de conclusão da marcenaria: ' . date('d/m/Y', strtotime($info['prazo'])) . '.' : PRODUCAO_FRASE_PRAZO;
        $prod['data'] = $info['data'];
    } else {
        $sep['atual'] = true;
    }
    return [$sep, $prod];
}

// monta a linha do tempo pública (✅ concluída / ⏳ atual / 🔒 ainda não chegou),
// usando as transições já registradas no histórico — sem expor nomes de
// funcionários nem qualquer outra informação interna do pedido.
function buildEtapasPublicas($pdo, $p, $atualizacoes = []) {
    $h = $pdo->prepare("SELECT status_novo, data_criacao FROM pedidos_historico WHERE pedido_id = ? AND status_novo IS NOT NULL ORDER BY data_criacao ASC");
    $h->execute([$p['id']]);
    $dataPorEtapa = ['insercao' => $p['data_criacao']];
    foreach ($h->fetchAll() as $t) {
        if (!isset($dataPorEtapa[$t['status_novo']])) $dataPorEtapa[$t['status_novo']] = $t['data_criacao'];
    }
    $idxAtual = array_search($p['status'], STATUS_ORDER);
    $concluidoTotal = $p['status'] === 'concluido';
    $cancelado = $p['status'] === 'cancelado';
    $etapas = [];
    foreach (STATUS_ORDER as $i => $chave) {
        $subs = [];
        foreach ($atualizacoes as $a) {
            if ($a['etapa'] === $chave) $subs[] = ['mensagem' => $a['mensagem'], 'data' => $a['data_criacao']];
        }
        $concluidaEtapa = !$cancelado && $idxAtual !== false && ($i < $idxAtual || $concluidoTotal);
        $atualEtapa = !$cancelado && !$concluidoTotal && $idxAtual !== false && $i === $idxAtual;
        $etapa = [
            'chave' => $chave,
            'label' => STATUS_LABEL[$chave],
            'concluida' => $concluidaEtapa,
            'atual' => $atualEtapa,
            'data' => $dataPorEtapa[$chave] ?? null,
            'atualizacoes' => $subs
        ];
        // Produção ganha a sub-linha do tempo (separando itens → em produção na marcenaria) quando já chegou nela
        if ($chave === 'producao' && ($concluidaEtapa || $atualEtapa)) {
            $subetapas = montarSubetapasProducao($pdo, $p, $dataPorEtapa['producao'] ?? null, $concluidaEtapa);
            if ($subetapas) $etapa['subetapas'] = $subetapas;
        }
        $etapas[] = $etapa;
    }
    return $etapas;
}

try {
    if ($method === 'GET' && ($path === 'pedidos' || $path === 'pedidos/check' || $path === 'rastreio_publico' || preg_match('#^pedidos/\d+$#', $path))) {
        sincronizarComProducao($pdo);
    }

    // ====================================================
    // GET /pedidos  (lista — filtro/ordenação ficam no front)
    // ====================================================
    if ($method === 'GET' && $path === 'pedidos') {
        $st = $pdo->query("SELECT p.*,
                (SELECT COUNT(*) FROM pedidos_mensagens m WHERE m.pedido_id = p.id AND m.remetente = 'cliente' AND m.lida_equipe = 0) AS mensagens_nao_lidas
            FROM pedidos p WHERE p.ativo = 1
            ORDER BY FIELD(p.status,'insercao','financeiro','cgp','producao','expedicao','concluido','cancelado'), p.data_criacao DESC");
        $rows = $st->fetchAll();
        $rows = array_map('calcularProgresso', $rows);
        echo json_encode($rows);
        exit;
    }

    // ====================================================
    // GET /pedidos/check  (polling — inclui quais pedidos têm mensagem nova do cliente)
    // ====================================================
    if ($method === 'GET' && $path === 'pedidos/check') {
        $st = $pdo->query("SELECT MAX(atualizado_em) AS m, COUNT(*) AS c FROM pedidos WHERE ativo = 1");
        $r = $st->fetch();
        // inclui mensagens/atualizações no hash — senão um chat novo não acorda o polling
        $msgMax = $pdo->query("SELECT MAX(data_criacao) AS m FROM pedidos_mensagens")->fetch();
        $auMax = $pdo->query("SELECT MAX(data_criacao) AS m FROM pedidos_atualizacoes")->fetch();
        $pend = $pdo->query("SELECT p.id AS pedido_id, p.cliente_id, p.cliente_nome, COUNT(m.id) AS qtd
            FROM pedidos p JOIN pedidos_mensagens m ON m.pedido_id = p.id AND m.remetente = 'cliente' AND m.lida_equipe = 0
            WHERE p.ativo = 1 GROUP BY p.id")->fetchAll();
        echo json_encode([
            'ultima_atualizacao' => md5(($r['m'] ?? '') . '-' . ($r['c'] ?? 0) . '-' . ($msgMax['m'] ?? '') . '-' . ($auMax['m'] ?? '')),
            'mensagens_pendentes' => $pend
        ]);
        exit;
    }

    // ====================================================
    // GET /pedidos/:id  (detalhe + histórico)
    // ====================================================
    if ($method === 'GET' && preg_match('#^pedidos/(\d+)$#', $path, $m)) {
        $st = $pdo->prepare("SELECT * FROM pedidos WHERE id = ?");
        $st->execute([$m[1]]);
        $p = $st->fetch();
        if (!$p) { http_response_code(404); echo json_encode(['error' => 'Pedido não encontrado']); exit; }
        $linkPublico = !empty($p['token_rastreio']) ? buildLinkPublico($p['token_rastreio']) : null;
        $p = calcularProgresso($p);
        $p['link_rastreio_url'] = $linkPublico;
        $h = $pdo->prepare("SELECT * FROM pedidos_historico WHERE pedido_id = ? ORDER BY data_criacao DESC");
        $h->execute([$m[1]]);
        $p['historico'] = $h->fetchAll();
        $au = $pdo->prepare("SELECT * FROM pedidos_atualizacoes WHERE pedido_id = ? ORDER BY data_criacao ASC");
        $au->execute([$m[1]]);
        $p['atualizacoes'] = $au->fetchAll();
        // abrir o detalhe = "ficou ciente" — marca as mensagens do cliente como lidas
        // e some do quadro de atenção da equipe.
        $pdo->prepare("UPDATE pedidos_mensagens SET lida_equipe = 1 WHERE pedido_id = ? AND remetente = 'cliente' AND lida_equipe = 0")->execute([$m[1]]);
        $ms = $pdo->prepare("SELECT * FROM pedidos_mensagens WHERE pedido_id = ? ORDER BY data_criacao ASC");
        $ms->execute([$m[1]]);
        $p['mensagens'] = $ms->fetchAll();
        echo json_encode($p);
        exit;
    }

    // ====================================================
    // POST /pedidos  (cria)
    // ====================================================
    if ($method === 'POST' && $path === 'pedidos') {
        $b = body();
        if (empty($b['cliente_id'])) { http_response_code(400); echo json_encode(['error' => 'ID do cliente é obrigatório.']); exit; }
        if (empty($b['cliente_nome'])) { http_response_code(400); echo json_encode(['error' => 'Nome do cliente é obrigatório.']); exit; }
        $numero = gerarNumero($pdo);
        $token = bin2hex(random_bytes(20));
        $st = $pdo->prepare("INSERT INTO pedidos (numero_pedido, cliente_id, cliente_nome, cliente_contato, descricao, observacoes, qtd_portas_normais, qtd_portas_correr, status, criado_por, token_rastreio)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, 'insercao', ?, ?)");
        $st->execute([$numero, $b['cliente_id'], $b['cliente_nome'], $b['cliente_contato'] ?? null, $b['descricao'] ?? null, $b['observacoes'] ?? null, intval($b['qtd_portas_normais'] ?? 0), intval($b['qtd_portas_correr'] ?? 0), usuarioAtual(), $token]);
        $id = $pdo->lastInsertId();
        hist($pdo, $id, 'Pedido criado', null, 'insercao');
        echo json_encode(['success' => true, 'id' => $id, 'numero_pedido' => $numero]);
        exit;
    }

    // ====================================================
    // PUT /pedidos/:id  (edita dados básicos)
    // ====================================================
    if ($method === 'PUT' && preg_match('#^pedidos/(\d+)$#', $path, $m)) {
        $b = body();
        if (empty($b['cliente_id'])) { http_response_code(400); echo json_encode(['error' => 'ID do cliente é obrigatório.']); exit; }
        if (empty($b['cliente_nome'])) { http_response_code(400); echo json_encode(['error' => 'Nome do cliente é obrigatório.']); exit; }
        $st = $pdo->prepare("SELECT id FROM pedidos WHERE id = ?");
        $st->execute([$m[1]]);
        if (!$st->fetch()) { http_response_code(404); echo json_encode(['error' => 'Pedido não encontrado']); exit; }
        $pdo->prepare("UPDATE pedidos SET cliente_id = ?, cliente_nome = ?, cliente_contato = ?, descricao = ?, observacoes = ?, qtd_portas_normais = ?, qtd_portas_correr = ? WHERE id = ?")
            ->execute([$b['cliente_id'], $b['cliente_nome'], $b['cliente_contato'] ?? null, $b['descricao'] ?? null, $b['observacoes'] ?? null, intval($b['qtd_portas_normais'] ?? 0), intval($b['qtd_portas_correr'] ?? 0), $m[1]]);
        hist($pdo, $m[1], 'Dados do pedido editados');
        echo json_encode(['success' => true]);
        exit;
    }

    // ====================================================
    // POST /pedidos/:id/prazo  (define/atualiza o prazo)
    // ====================================================
    if ($method === 'POST' && preg_match('#^pedidos/(\d+)/prazo$#', $path, $m)) {
        $b = body();
        if (empty($b['prazo_data'])) { http_response_code(400); echo json_encode(['error' => 'Informe a data do prazo.']); exit; }
        $st = $pdo->prepare("SELECT * FROM pedidos WHERE id = ?");
        $st->execute([$m[1]]);
        $p = $st->fetch();
        if (!$p) { http_response_code(404); echo json_encode(['error' => 'Pedido não encontrado']); exit; }
        $criacao = new DateTime($p['data_criacao']);
        $prazo = new DateTime($b['prazo_data']);
        $totalDias = max(1, $criacao->diff($prazo)->days);
        $pdo->prepare("UPDATE pedidos SET prazo_data = ?, prazo_total_dias = ?, prazo_definido_por = ?, prazo_definido_em = NOW() WHERE id = ?")
            ->execute([$b['prazo_data'], $totalDias, usuarioAtual(), $m[1]]);
        hist($pdo, $m[1], 'Prazo definido para ' . $prazo->format('d/m/Y'));
        echo json_encode(['success' => true]);
        exit;
    }

    // ====================================================
    // POST /pedidos/:id/avancar  (próxima etapa da fila)
    // ====================================================
    if ($method === 'POST' && preg_match('#^pedidos/(\d+)/avancar$#', $path, $m)) {
        $st = $pdo->prepare("SELECT * FROM pedidos WHERE id = ?");
        $st->execute([$m[1]]);
        $p = $st->fetch();
        if (!$p) { http_response_code(404); echo json_encode(['error' => 'Pedido não encontrado']); exit; }
        if ($p['status'] === 'cancelado') { http_response_code(409); echo json_encode(['error' => 'Pedido está cancelado.']); exit; }
        $idx = array_search($p['status'], STATUS_ORDER);
        if ($idx === false || $idx >= count(STATUS_ORDER) - 1) { http_response_code(409); echo json_encode(['error' => 'Pedido já está na última etapa.']); exit; }
        $novo = STATUS_ORDER[$idx + 1];
        $extra = $novo === 'concluido' ? ', concluido_em = NOW()' : '';
        $pdo->prepare("UPDATE pedidos SET status = ?, data_status_alterado = NOW()" . $extra . " WHERE id = ?")->execute([$novo, $m[1]]);
        hist($pdo, $m[1], 'Avançou para ' . STATUS_LABEL[$novo], $p['status'], $novo);
        echo json_encode(['success' => true, 'status' => $novo]);
        exit;
    }

    // ====================================================
    // POST /pedidos/:id/voltar  (etapa anterior da fila)
    // ====================================================
    if ($method === 'POST' && preg_match('#^pedidos/(\d+)/voltar$#', $path, $m)) {
        $st = $pdo->prepare("SELECT * FROM pedidos WHERE id = ?");
        $st->execute([$m[1]]);
        $p = $st->fetch();
        if (!$p) { http_response_code(404); echo json_encode(['error' => 'Pedido não encontrado']); exit; }
        if ($p['status'] === 'cancelado') { http_response_code(409); echo json_encode(['error' => 'Pedido está cancelado.']); exit; }
        $idx = array_search($p['status'], STATUS_ORDER);
        if ($idx === false || $idx <= 0) { http_response_code(409); echo json_encode(['error' => 'Pedido já está na primeira etapa.']); exit; }
        $novo = STATUS_ORDER[$idx - 1];
        $pdo->prepare("UPDATE pedidos SET status = ?, data_status_alterado = NOW(), concluido_em = NULL WHERE id = ?")->execute([$novo, $m[1]]);
        hist($pdo, $m[1], 'Voltou para ' . STATUS_LABEL[$novo], $p['status'], $novo);
        echo json_encode(['success' => true, 'status' => $novo]);
        exit;
    }

    // ====================================================
    // POST /pedidos/:id/status  (pula direto para uma etapa)
    // ====================================================
    if ($method === 'POST' && preg_match('#^pedidos/(\d+)/status$#', $path, $m)) {
        $b = body();
        if (empty($b['status']) || !in_array($b['status'], STATUS_ORDER)) { http_response_code(400); echo json_encode(['error' => 'Etapa inválida.']); exit; }
        $st = $pdo->prepare("SELECT * FROM pedidos WHERE id = ?");
        $st->execute([$m[1]]);
        $p = $st->fetch();
        if (!$p) { http_response_code(404); echo json_encode(['error' => 'Pedido não encontrado']); exit; }
        $novo = $b['status'];
        $extra = $novo === 'concluido' ? ', concluido_em = NOW()' : ', concluido_em = NULL';
        $pdo->prepare("UPDATE pedidos SET status = ?, data_status_alterado = NOW()" . $extra . " WHERE id = ?")->execute([$novo, $m[1]]);
        hist($pdo, $m[1], 'Etapa alterada manualmente para ' . STATUS_LABEL[$novo], $p['status'], $novo);
        echo json_encode(['success' => true, 'status' => $novo]);
        exit;
    }

    // ====================================================
    // POST /pedidos/:id/cancelar
    // ====================================================
    if ($method === 'POST' && preg_match('#^pedidos/(\d+)/cancelar$#', $path, $m)) {
        $b = body();
        if (empty($b['motivo'])) { http_response_code(400); echo json_encode(['error' => 'Informe o motivo do cancelamento.']); exit; }
        $st = $pdo->prepare("SELECT * FROM pedidos WHERE id = ?");
        $st->execute([$m[1]]);
        $p = $st->fetch();
        if (!$p) { http_response_code(404); echo json_encode(['error' => 'Pedido não encontrado']); exit; }
        $pdo->prepare("UPDATE pedidos SET status = 'cancelado', cancelado_em = NOW(), motivo_cancelamento = ? WHERE id = ?")->execute([$b['motivo'], $m[1]]);
        hist($pdo, $m[1], 'Pedido cancelado: ' . $b['motivo'], $p['status'], 'cancelado');
        echo json_encode(['success' => true]);
        exit;
    }

    // ====================================================
    // DELETE /pedidos/:id  (exclusão lógica — cadastro errado)
    // ====================================================
    if ($method === 'DELETE' && preg_match('#^pedidos/(\d+)$#', $path, $m)) {
        $pdo->prepare("UPDATE pedidos SET ativo = 0 WHERE id = ?")->execute([$m[1]]);
        hist($pdo, $m[1], 'Pedido excluído');
        echo json_encode(['success' => true]);
        exit;
    }

    // ====================================================
    // POST /pedidos/:id/regerar_token  (invalida o link público antigo e cria outro)
    // ====================================================
    if ($method === 'POST' && preg_match('#^pedidos/(\d+)/regerar_token$#', $path, $m)) {
        $st = $pdo->prepare("SELECT id FROM pedidos WHERE id = ?");
        $st->execute([$m[1]]);
        if (!$st->fetch()) { http_response_code(404); echo json_encode(['error' => 'Pedido não encontrado']); exit; }
        $novo = bin2hex(random_bytes(20));
        $pdo->prepare("UPDATE pedidos SET token_rastreio = ? WHERE id = ?")->execute([$novo, $m[1]]);
        hist($pdo, $m[1], 'Link público de rastreio renovado (link anterior parou de funcionar)');
        echo json_encode(['success' => true, 'url' => buildLinkPublico($novo)]);
        exit;
    }

    // ====================================================
    // POST /pedidos/:id/atualizacao  (nota de status em tempo real, "presa" na etapa atual)
    // ====================================================
    if ($method === 'POST' && preg_match('#^pedidos/(\d+)/atualizacao$#', $path, $m)) {
        $b = body();
        if (empty($b['mensagem'])) { http_response_code(400); echo json_encode(['error' => 'Escreva a atualização.']); exit; }
        $st = $pdo->prepare("SELECT status FROM pedidos WHERE id = ?");
        $st->execute([$m[1]]);
        $p = $st->fetch();
        if (!$p) { http_response_code(404); echo json_encode(['error' => 'Pedido não encontrado']); exit; }
        $pdo->prepare("INSERT INTO pedidos_atualizacoes (pedido_id, etapa, mensagem, usuario) VALUES (?, ?, ?, ?)")
            ->execute([$m[1], $p['status'], $b['mensagem'], usuarioAtual()]);
        hist($pdo, $m[1], 'Atualização postada em ' . (STATUS_LABEL[$p['status']] ?? $p['status']));
        echo json_encode(['success' => true]);
        exit;
    }

    // ====================================================
    // PUT /pedidos/:id/atualizacao/:aid  (corrige uma atualização já postada pro cliente)
    // ====================================================
    if ($method === 'PUT' && preg_match('#^pedidos/(\d+)/atualizacao/(\d+)$#', $path, $m)) {
        $b = body();
        if (empty($b['mensagem'])) { http_response_code(400); echo json_encode(['error' => 'Escreva a atualização.']); exit; }
        $st = $pdo->prepare("SELECT id FROM pedidos_atualizacoes WHERE id = ? AND pedido_id = ?");
        $st->execute([$m[2], $m[1]]);
        if (!$st->fetch()) { http_response_code(404); echo json_encode(['error' => 'Atualização não encontrada']); exit; }
        $pdo->prepare("UPDATE pedidos_atualizacoes SET mensagem = ?, editado_em = NOW() WHERE id = ?")
            ->execute([$b['mensagem'], $m[2]]);
        hist($pdo, $m[1], 'Atualização de status editada');
        echo json_encode(['success' => true]);
        exit;
    }

    // ====================================================
    // POST /pedidos/:id/recalcular_prazo  (imprevisto — nova previsão + desculpa opcional pro cliente)
    // ====================================================
    if ($method === 'POST' && preg_match('#^pedidos/(\d+)/recalcular_prazo$#', $path, $m)) {
        $b = body();
        if (empty($b['prazo_data'])) { http_response_code(400); echo json_encode(['error' => 'Informe a nova data de previsão.']); exit; }
        $st = $pdo->prepare("SELECT id FROM pedidos WHERE id = ?");
        $st->execute([$m[1]]);
        if (!$st->fetch()) { http_response_code(404); echo json_encode(['error' => 'Pedido não encontrado']); exit; }
        $agora = new DateTime();
        $novoPrazo = new DateTime($b['prazo_data']);
        $totalDias = max(1, $agora->diff($novoPrazo)->days);
        $pdo->prepare("UPDATE pedidos SET prazo_data = ?, prazo_total_dias = ?, prazo_definido_por = ?, prazo_definido_em = NOW(), prazo_recalculado_em = NOW() WHERE id = ?")
            ->execute([$b['prazo_data'], $totalDias, usuarioAtual(), $m[1]]);
        hist($pdo, $m[1], 'Previsão recalculada para ' . $novoPrazo->format('d/m/Y') . ' (imprevisto)');
        if (!empty($b['mensagem'])) {
            $pdo->prepare("INSERT INTO pedidos_mensagens (pedido_id, remetente, tipo, mensagem, usuario) VALUES (?, 'equipe', 'aviso', ?, ?)")
                ->execute([$m[1], $b['mensagem'], usuarioAtual()]);
        }
        echo json_encode(['success' => true]);
        exit;
    }

    // ====================================================
    // POST /pedidos/:id/mensagem  (equipe manda mensagem pro cliente)
    // ====================================================
    if ($method === 'POST' && preg_match('#^pedidos/(\d+)/mensagem$#', $path, $m)) {
        $b = body();
        if (empty($b['mensagem'])) { http_response_code(400); echo json_encode(['error' => 'Escreva a mensagem.']); exit; }
        $st = $pdo->prepare("SELECT id FROM pedidos WHERE id = ?");
        $st->execute([$m[1]]);
        if (!$st->fetch()) { http_response_code(404); echo json_encode(['error' => 'Pedido não encontrado']); exit; }
        $pdo->prepare("INSERT INTO pedidos_mensagens (pedido_id, remetente, tipo, mensagem, usuario) VALUES (?, 'equipe', 'mensagem', ?, ?)")
            ->execute([$m[1], $b['mensagem'], usuarioAtual()]);
        echo json_encode(['success' => true]);
        exit;
    }

    // ====================================================
    // GET /pedidos/conversas  (balão flutuante — todas as conversas em aberto)
    // ====================================================
    if ($method === 'GET' && $path === 'pedidos/conversas') {
        $rows = $pdo->query("SELECT p.id AS pedido_id, p.cliente_id, p.cliente_nome, p.status,
                (SELECT COUNT(*) FROM pedidos_mensagens m2 WHERE m2.pedido_id = p.id AND m2.remetente = 'cliente' AND m2.lida_equipe = 0) AS nao_lidas,
                (SELECT mensagem FROM pedidos_mensagens m3 WHERE m3.pedido_id = p.id ORDER BY m3.data_criacao DESC LIMIT 1) AS ultima_mensagem,
                (SELECT imagem FROM pedidos_mensagens m3b WHERE m3b.pedido_id = p.id ORDER BY m3b.data_criacao DESC LIMIT 1) AS ultima_imagem,
                (SELECT data_criacao FROM pedidos_mensagens m4 WHERE m4.pedido_id = p.id ORDER BY m4.data_criacao DESC LIMIT 1) AS ultima_em
            FROM pedidos p
            WHERE p.ativo = 1
              AND EXISTS (SELECT 1 FROM pedidos_mensagens m WHERE m.pedido_id = p.id)
              AND (
                    p.conversa_encerrada_em IS NULL
                    OR EXISTS (SELECT 1 FROM pedidos_mensagens m5 WHERE m5.pedido_id = p.id AND m5.data_criacao > p.conversa_encerrada_em)
              )
            ORDER BY ultima_em DESC")->fetchAll();
        echo json_encode($rows);
        exit;
    }

    // ====================================================
    // POST /pedidos/:id/encerrar_conversa  (some do balão até o cliente mandar outra mensagem)
    // ====================================================
    if ($method === 'POST' && preg_match('#^pedidos/(\d+)/encerrar_conversa$#', $path, $m)) {
        $st = $pdo->prepare("SELECT id FROM pedidos WHERE id = ?");
        $st->execute([$m[1]]);
        if (!$st->fetch()) { http_response_code(404); echo json_encode(['error' => 'Pedido não encontrado']); exit; }
        $pdo->prepare("UPDATE pedidos SET conversa_encerrada_em = NOW() WHERE id = ?")->execute([$m[1]]);
        hist($pdo, $m[1], 'Conversa com o cliente encerrada pela equipe');
        echo json_encode(['success' => true]);
        exit;
    }

    // ====================================================
    // GET /rastreio_publico?t=  (página pública do cliente — o token é a prova, sem X-Usuario)
    // ====================================================
    if ($method === 'GET' && $path === 'rastreio_publico') {
        $token = $_GET['t'] ?? '';
        if ($token === '') { http_response_code(400); echo json_encode(['error' => 'Link inválido.']); exit; }
        $st = $pdo->prepare("SELECT * FROM pedidos WHERE token_rastreio = ? AND ativo = 1");
        $st->execute([$token]);
        $p = $st->fetch();
        if (!$p) { http_response_code(404); echo json_encode(['error' => 'Pedido não encontrado. O link pode ter expirado — fale com quem te enviou pra pedir um novo.']); exit; }
        $prog = calcularProgresso($p);
        $au = $pdo->prepare("SELECT etapa, mensagem, data_criacao FROM pedidos_atualizacoes WHERE pedido_id = ? ORDER BY data_criacao ASC");
        $au->execute([$p['id']]);
        $atualizacoes = $au->fetchAll();
        $ms = $pdo->prepare("SELECT remetente, tipo, mensagem, imagem, usuario, data_criacao FROM pedidos_mensagens WHERE pedido_id = ? ORDER BY data_criacao ASC");
        $ms->execute([$p['id']]);
        echo json_encode([
            'numero_pedido' => $p['numero_pedido'],
            'cliente_id' => $p['cliente_id'],
            'cliente_nome' => $p['cliente_nome'],
            'descricao' => $p['descricao'],
            'qtd_portas_normais' => intval($p['qtd_portas_normais']),
            'qtd_portas_correr' => intval($p['qtd_portas_correr']),
            'status' => $p['status'],
            'status_label' => $prog['status_label'],
            'data_criacao' => $p['data_criacao'],
            'prazo_data' => $p['prazo_data'],
            'prazo_percentual' => $prog['prazo_percentual'],
            'dias_restantes' => $prog['dias_restantes'],
            'atrasado' => $prog['atrasado'],
            'concluido_em' => $p['concluido_em'],
            'cancelado_em' => $p['cancelado_em'],
            'motivo_cancelamento' => $p['motivo_cancelamento'],
            'etapas' => buildEtapasPublicas($pdo, $p, $atualizacoes),
            'mensagens' => $ms->fetchAll()
        ]);
        exit;
    }

    // ====================================================
    // POST /rastreio_publico  (cliente manda mensagem pra equipe — token no body é a prova)
    // ====================================================
    if ($method === 'POST' && $path === 'rastreio_publico') {
        $b = body();
        $token = $b['t'] ?? '';
        $texto = trim($b['mensagem'] ?? '');
        $imagem = $b['imagem'] ?? null;
        if ($token === '') { http_response_code(400); echo json_encode(['error' => 'Link inválido.']); exit; }
        if ($texto === '' && empty($imagem)) { http_response_code(400); echo json_encode(['error' => 'Escreva uma mensagem ou envie uma imagem.']); exit; }
        if (!empty($imagem) && strlen($imagem) > 2000000) { http_response_code(413); echo json_encode(['error' => 'Imagem muito grande. Tente uma foto menor.']); exit; }
        $st = $pdo->prepare("SELECT id FROM pedidos WHERE token_rastreio = ? AND ativo = 1");
        $st->execute([$token]);
        $p = $st->fetch();
        if (!$p) { http_response_code(404); echo json_encode(['error' => 'Link inválido.']); exit; }
        $pdo->prepare("INSERT INTO pedidos_mensagens (pedido_id, remetente, tipo, mensagem, imagem) VALUES (?, 'cliente', 'mensagem', ?, ?)")
            ->execute([$p['id'], $texto !== '' ? $texto : null, $imagem]);
        echo json_encode(['success' => true]);
        exit;
    }

    http_response_code(404);
    echo json_encode(['error' => 'Rota não encontrada: ' . $path]);
} catch (PDOException $e) {
    http_response_code(500);
    echo json_encode(['error' => 'Erro no banco: ' . $e->getMessage()]);
} catch (Exception $e) {
    http_response_code(500);
    echo json_encode(['error' => $e->getMessage()]);
}
