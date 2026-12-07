<?php
// ============================================================
// API - FILAS DOS PEDIDOS (Gerenciar Pedidos)
// Arquivo: /cgp/api_filas.php   (sobe junto das outras APIs, mesmo banco)
//
// O que guarda:
//   pedidos_filas             -> as filas (principais = esteira; sub = ex.: Instalação pela loja)
//   pedidos_filas_estado      -> em que fila cada pedido (tarefa) está + sub-fila
//   pedidos_instalacao        -> datas e etapa do fluxo da sub-fila "Instalação pela loja" (medição, medição recebida, data da instalação)
//   pedidos_itens             -> itens do pedido lidos do PDF do SENSIO (grupos/itens + totais de portas), mostrados nos Detalhes
//   pedidos_grupos            -> grupos de permissão (ex.: CGP, Instalação pela loja)
//   pedidos_grupos_filas      -> em quais filas cada grupo pode mexer (ou "todas")
//   pedidos_grupos_membros    -> quais usuários fazem parte de cada grupo
//   pedidos_filas_retorno     -> de onde o pedido saiu ao virar pendência (para devolvê-lo à fila certa)
//   pedidos_alarmes           -> alarmes dos pedidos, UM POR PESSOA (cada usuário tem o seu; toca só para quem criou)
//
// ROTAS (?route=...):
//   GET    config&usuario=NOME     -> { filas, grupos, meus_grupos, minhas }
//   GET    filas | POST filas | PUT filas/:id | POST filas/ordem | DELETE filas/:id
//   GET    estados[&desde=...]     -> { agora, estados:[...] } (desde = só o que mudou)
//   PUT    estados/:tarefa_id      -> grava fila/sub-fila do pedido
//   DELETE estados/:tarefa_id
//   GET    grupos | POST grupos | PUT grupos/:id | DELETE grupos/:id
//   GET    membros&usuario=NOME    -> { usuario, grupos:[chaves] }
//   PUT    membros                 -> {usuario, grupos:[chaves]} substitui os grupos do usuário
//   GET/PUT/DELETE retorno/:pendencia_id
//   GET    alarmes                 -> { agora, alarmes:[...] } todos os alarmes ativos (de todos: o pedido mostra quem mais tem alarme)
//   GET    alarmes/meus            -> só os do usuário (X-Usuario); é o que o index.html confere para tocar
//   POST   alarmes                 -> {tarefa_id, tipo:'unico'|'diario', quando | hora} cria/troca o alarme DO USUÁRIO
//   DELETE alarmes/:id             -> remove (só o dono ou admin)
//   POST   alarmes/:id/disparado   -> o dono marca que tocou (devolve claimed:true só para quem "ganhou": não toca duas vezes)
//   POST   alarmes/:id/adiar       -> {quando} o dono adia um alarme único
// ============================================================

header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, POST, PUT, PATCH, DELETE, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization, X-Usuario, X-User-Role');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') { http_response_code(200); exit; }

// ---- CONEXÃO ----
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/auth.php';
porteiro([], [], true);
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

function resp($dados, $codigo = 200) {
    http_response_code($codigo);
    echo json_encode($dados, JSON_UNESCAPED_UNICODE);
    exit;
}

// ---- CRIAÇÃO AUTOMÁTICA DAS TABELAS ----
function criarTabelas($pdo) {
    $pdo->exec("CREATE TABLE IF NOT EXISTS `pedidos_filas` (
        `id` INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
        `chave` VARCHAR(40) NOT NULL,
        `nome` VARCHAR(80) NOT NULL,
        `tipo` VARCHAR(10) NOT NULL DEFAULT 'principal',
        `ordem` INT NOT NULL DEFAULT 0,
        `cor` VARCHAR(9) NOT NULL DEFAULT '#3B7BDB',
        `ativo` TINYINT(1) NOT NULL DEFAULT 1,
        `criado_em` DATETIME DEFAULT CURRENT_TIMESTAMP,
        UNIQUE KEY `uk_chave` (`chave`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    // alarmes por pessoa: a mesma tarefa pode ter um alarme único e um diário PARA CADA usuário
    $pdo->exec("CREATE TABLE IF NOT EXISTS `pedidos_alarmes` (
        `id` INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
        `tarefa_id` INT NOT NULL,
        `usuario` VARCHAR(80) NOT NULL,
        `tipo` VARCHAR(10) NOT NULL,
        `quando` DATETIME NULL,
        `hora` VARCHAR(5) NULL,
        `disparado` TINYINT(1) NOT NULL DEFAULT 0,
        `ultimo_disparo` DATE NULL,
        `criado_em` DATETIME DEFAULT CURRENT_TIMESTAMP,
        UNIQUE KEY `uk_alarme` (`tarefa_id`, `usuario`, `tipo`),
        KEY `k_usuario` (`usuario`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    $pdo->exec("CREATE TABLE IF NOT EXISTS `pedidos_filas_estado` (
        `tarefa_id` INT NOT NULL PRIMARY KEY,
        `fila_chave` VARCHAR(40) NOT NULL,
        `subfila_chave` VARCHAR(40) DEFAULT NULL,
        `subfila_status` VARCHAR(20) DEFAULT NULL,
        `atualizado_por` VARCHAR(100) DEFAULT NULL,
        `atualizado_em` DATETIME DEFAULT CURRENT_TIMESTAMP,
        INDEX `idx_atualizado` (`atualizado_em`),
        INDEX `idx_fila` (`fila_chave`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    // Quando o pedido entrou na fila ATUAL (só muda quando a fila muda; atualizado_em muda a cada alteração, até de sub-fila).
    try {
        $temCol = $pdo->query("SHOW COLUMNS FROM `pedidos_filas_estado` LIKE 'fila_desde'")->fetch();
        if (!$temCol) { $pdo->exec("ALTER TABLE `pedidos_filas_estado` ADD COLUMN `fila_desde` DATETIME DEFAULT NULL"); }
    } catch (PDOException $e) { /* sem permissão de ALTER: segue sem a coluna (o tempo na fila usa atualizado_em) */ }

    // Fluxo da "Instalação pela loja": data da medição, medição recebida (quando/quem) e data da instalação
    $pdo->exec("CREATE TABLE IF NOT EXISTS `pedidos_instalacao` (
        `tarefa_id` INT NOT NULL PRIMARY KEY,
        `data_medicao` DATE DEFAULT NULL,
        `medicao_recebida_em` DATETIME DEFAULT NULL,
        `medicao_recebida_por` VARCHAR(100) DEFAULT NULL,
        `data_instalacao` DATE DEFAULT NULL,
        `atualizado_por` VARCHAR(100) DEFAULT NULL,
        `atualizado_em` DATETIME DEFAULT CURRENT_TIMESTAMP,
        INDEX `idx_inst_atualizado` (`atualizado_em`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    // Itens do pedido lidos do PDF (SENSIO): guardados no próprio pedido para aparecerem nos Detalhes (além de irem para o Rastreio)
    $pdo->exec("CREATE TABLE IF NOT EXISTS `pedidos_itens` (
        `tarefa_id` INT NOT NULL PRIMARY KEY,
        `id_pedido` VARCHAR(40) DEFAULT NULL,
        `total_normais` INT NOT NULL DEFAULT 0,
        `total_correr` INT NOT NULL DEFAULT 0,
        `descricao` MEDIUMTEXT DEFAULT NULL,
        `grupos` MEDIUMTEXT DEFAULT NULL,
        `arquivo` VARCHAR(255) DEFAULT NULL,
        `atualizado_por` VARCHAR(100) DEFAULT NULL,
        `atualizado_em` DATETIME DEFAULT CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    $pdo->exec("CREATE TABLE IF NOT EXISTS `pedidos_filas_permissoes` (
        `usuario` VARCHAR(100) NOT NULL,
        `fila_chave` VARCHAR(40) NOT NULL,
        PRIMARY KEY (`usuario`, `fila_chave`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    $pdo->exec("CREATE TABLE IF NOT EXISTS `pedidos_grupos` (
        `id` INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
        `chave` VARCHAR(40) NOT NULL,
        `nome` VARCHAR(80) NOT NULL,
        `rotulo` VARCHAR(40) NOT NULL,
        `todas` TINYINT(1) NOT NULL DEFAULT 0,
        `ativo` TINYINT(1) NOT NULL DEFAULT 1,
        UNIQUE KEY `uk_grupo_chave` (`chave`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    $pdo->exec("CREATE TABLE IF NOT EXISTS `pedidos_grupos_filas` (
        `grupo_chave` VARCHAR(40) NOT NULL,
        `fila_chave` VARCHAR(40) NOT NULL,
        PRIMARY KEY (`grupo_chave`, `fila_chave`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    $pdo->exec("CREATE TABLE IF NOT EXISTS `pedidos_grupos_membros` (
        `usuario` VARCHAR(100) NOT NULL,
        `grupo_chave` VARCHAR(40) NOT NULL,
        PRIMARY KEY (`usuario`, `grupo_chave`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    $pdo->exec("CREATE TABLE IF NOT EXISTS `pedidos_filas_retorno` (
        `pendencia_id` INT NOT NULL PRIMARY KEY,
        `fila_chave` VARCHAR(40) NOT NULL,
        `subfila_chave` VARCHAR(40) DEFAULT NULL,
        `subfila_status` VARCHAR(20) DEFAULT NULL,
        `tarefa_origem_id` INT DEFAULT NULL,
        `criado_por` VARCHAR(100) DEFAULT NULL,
        `criado_em` DATETIME DEFAULT CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    // "dados_extra": o que o pedido tinha ao virar pendência (itens do PDF, datas da instalação, status) para voltar inteiro
    try {
        $temExtra = false;
        foreach ($pdo->query("SHOW COLUMNS FROM `pedidos_filas_retorno`")->fetchAll() as $c) { if ($c['Field'] === 'dados_extra') { $temExtra = true; } }
        if (!$temExtra) { $pdo->exec("ALTER TABLE `pedidos_filas_retorno` ADD COLUMN `dados_extra` MEDIUMTEXT NULL"); }
    } catch (PDOException $e) { /* sem permissão de ALTER: a devolução segue sem os dados extras */ }

    // grupos iniciais: CGP mexe em todas as filas; Instalação pela loja só na fila de instalação
    $totalGrupos = (int)$pdo->query("SELECT COUNT(*) FROM pedidos_grupos")->fetchColumn();
    if ($totalGrupos === 0) {
        $gi = $pdo->prepare("INSERT IGNORE INTO pedidos_grupos (chave, nome, rotulo, todas) VALUES (?, ?, ?, ?)");
        $gi->execute(['cgp', 'Grupo CGP', 'CGP', 1]);
        $gi->execute(['instalacao_loja', 'Grupo Instalação pela loja', 'INSTALAÇÕES', 0]);
        $pdo->prepare("INSERT IGNORE INTO pedidos_grupos_filas (grupo_chave, fila_chave) VALUES (?, ?)")->execute(['instalacao_loja', 'instalacao_loja']);
    }

    // filas iniciais (só na primeira vez; INSERT IGNORE evita erro se duas chamadas chegarem juntas)
    $total = (int)$pdo->query("SELECT COUNT(*) FROM pedidos_filas")->fetchColumn();
    if ($total === 0) {
        $ins = $pdo->prepare("INSERT IGNORE INTO pedidos_filas (chave, nome, tipo, ordem, cor) VALUES (?, ?, ?, ?, ?)");
        $ins->execute(['triagem', 'Triagem', 'principal', 1, '#F59E0B']);
        $ins->execute(['producao', 'Produção', 'principal', 2, '#3B7BDB']);
        $ins->execute(['revisao', 'Revisão', 'principal', 3, '#8B5CF6']);
        $ins->execute(['concluido_cgp', 'Concluído CGP', 'principal', 4, '#10B981']);
        $ins->execute(['instalacao_loja', 'Instalação pela loja', 'sub', 1, '#14B8A6']);
    }

    // Migrações de uma vez só (a marca impede de recriar uma fila que o admin apagou ou renomeou de propósito)
    $pdo->exec("CREATE TABLE IF NOT EXISTS `pedidos_filas_migracoes` (
        `chave` VARCHAR(60) NOT NULL PRIMARY KEY,
        `feito_em` DATETIME DEFAULT CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    // Fila "Marcenaria": entra logo antes de "Concluído CGP" (quem a conclui avança direto para lá)
    $marca = $pdo->prepare("INSERT IGNORE INTO pedidos_filas_migracoes (chave) VALUES (?)");
    $marca->execute(['fila_marcenaria_v1']);
    if ($marca->rowCount() === 1) {
        $tem = $pdo->prepare("SELECT COUNT(*) FROM pedidos_filas WHERE chave = ?");
        $tem->execute(['marcenaria']);
        if ((int)$tem->fetchColumn() === 0) {
            $c = $pdo->prepare("SELECT ordem FROM pedidos_filas WHERE chave = ? AND tipo = 'principal'");
            $c->execute(['concluido_cgp']);
            $ordConcluido = $c->fetchColumn();
            if ($ordConcluido !== false) {
                $ordem = (int)$ordConcluido;
                $pdo->prepare("UPDATE pedidos_filas SET ordem = ordem + 1 WHERE tipo = 'principal' AND ordem >= ?")->execute([$ordem]);
            } else {
                $ordem = (int)$pdo->query("SELECT COALESCE(MAX(ordem), 0) + 1 FROM pedidos_filas WHERE tipo = 'principal'")->fetchColumn();
            }
            $pdo->prepare("INSERT IGNORE INTO pedidos_filas (chave, nome, tipo, ordem, cor) VALUES (?, ?, ?, ?, ?)")
                ->execute(['marcenaria', 'Marcenaria', 'principal', $ordem, '#B45309']);
        }
    }
}

try {
    criarTabelas($pdo);
} catch (Exception $e) {
    resp(['error' => 'Erro ao preparar as tabelas: ' . $e->getMessage()], 500);
}

// ---- ENTRADA ----
$metodo = $_SERVER['REQUEST_METHOD'];
$rota = trim(isset($_GET['route']) ? $_GET['route'] : (isset($_GET['rota']) ? $_GET['rota'] : ''), '/');
$corpo = json_decode(file_get_contents('php://input'), true);
if (!is_array($corpo)) { $corpo = []; }
$usuarioReq = strtoupper(trim(isset($_SERVER['HTTP_X_USUARIO']) ? $_SERVER['HTTP_X_USUARIO'] : ''));

// ---- AUXILIARES ----
function slugFila($texto) {
    $mapa = [
        'á'=>'a','à'=>'a','â'=>'a','ã'=>'a','ä'=>'a','Á'=>'a','À'=>'a','Â'=>'a','Ã'=>'a','Ä'=>'a',
        'é'=>'e','è'=>'e','ê'=>'e','ë'=>'e','É'=>'e','È'=>'e','Ê'=>'e','Ë'=>'e',
        'í'=>'i','ì'=>'i','î'=>'i','ï'=>'i','Í'=>'i','Ì'=>'i','Î'=>'i','Ï'=>'i',
        'ó'=>'o','ò'=>'o','ô'=>'o','õ'=>'o','ö'=>'o','Ó'=>'o','Ò'=>'o','Ô'=>'o','Õ'=>'o','Ö'=>'o',
        'ú'=>'u','ù'=>'u','û'=>'u','ü'=>'u','Ú'=>'u','Ù'=>'u','Û'=>'u','Ü'=>'u',
        'ç'=>'c','Ç'=>'c','ñ'=>'n','Ñ'=>'n'
    ];
    $s = strtolower(strtr(trim($texto), $mapa));
    $s = preg_replace('/[^a-z0-9]+/', '_', $s);
    $s = trim($s, '_');
    if ($s === '') { $s = 'fila'; }
    return substr($s, 0, 32);
}

function usuarioEhAdmin($pdo, $usuario) {
    if ($usuario === '') { return false; }
    if ($usuario === 'ADMIN') { return true; }
    $st = $pdo->prepare("SELECT role FROM usuarios_sistema WHERE nome = ? LIMIT 1");
    $st->execute([$usuario]);
    $role = $st->fetchColumn();
    return $role === 'admin' || $role === 'coordenador';
}

function exigirAdmin($pdo, $usuario) {
    if (!usuarioEhAdmin($pdo, $usuario)) {
        resp(['error' => 'Somente administradores ou coordenadores podem alterar as filas e as permissões.'], 403);
    }
}

function usuarioPodeFila($pdo, $usuario, $chave) {
    if ($chave === null || $chave === '') { return false; }
    if (usuarioEhAdmin($pdo, $usuario)) { return true; }
    $st = $pdo->prepare("SELECT 1 FROM pedidos_grupos g
                         JOIN pedidos_grupos_membros m ON m.grupo_chave = g.chave
                         WHERE m.usuario = ? AND g.ativo = 1
                           AND (g.todas = 1 OR EXISTS (SELECT 1 FROM pedidos_grupos_filas gf WHERE gf.grupo_chave = g.chave AND gf.fila_chave = ?))
                         LIMIT 1");
    $st->execute([$usuario, $chave]);
    return (bool)$st->fetchColumn();
}

// chaves das filas em que o usuário pode mexer (soma dos grupos dele)
function filasPermitidas($pdo, $usuario) {
    $st = $pdo->prepare("SELECT g.chave, g.todas FROM pedidos_grupos g
                         JOIN pedidos_grupos_membros m ON m.grupo_chave = g.chave
                         WHERE m.usuario = ? AND g.ativo = 1");
    $st->execute([$usuario]);
    $grupos = $st->fetchAll();
    $saida = [];
    foreach ($grupos as $g) {
        if ((int)$g['todas'] === 1) {
            foreach ($pdo->query("SELECT chave FROM pedidos_filas")->fetchAll(PDO::FETCH_COLUMN) as $c) { $saida[$c] = true; }
        } else {
            $q = $pdo->prepare("SELECT fila_chave FROM pedidos_grupos_filas WHERE grupo_chave = ?");
            $q->execute([$g['chave']]);
            foreach ($q->fetchAll(PDO::FETCH_COLUMN) as $c) { $saida[$c] = true; }
        }
    }
    return array_keys($saida);
}

function gruposDoUsuario($pdo, $usuario) {
    $st = $pdo->prepare("SELECT grupo_chave FROM pedidos_grupos_membros WHERE usuario = ?");
    $st->execute([$usuario]);
    $l = $st->fetchAll(PDO::FETCH_COLUMN);
    return $l ? $l : [];
}

function listarGrupos($pdo) {
    $linhas = $pdo->query("SELECT id, chave, nome, rotulo, todas, ativo FROM pedidos_grupos ORDER BY id")->fetchAll();
    $filas = $pdo->query("SELECT grupo_chave, fila_chave FROM pedidos_grupos_filas")->fetchAll();
    $membros = $pdo->query("SELECT grupo_chave, usuario FROM pedidos_grupos_membros ORDER BY usuario")->fetchAll();
    $saida = [];
    foreach ($linhas as $g) {
        $g['id'] = (int)$g['id'];
        $g['todas'] = (int)$g['todas'];
        $g['ativo'] = (int)$g['ativo'];
        $g['filas'] = [];
        $g['membros'] = [];
        foreach ($filas as $f) { if ($f['grupo_chave'] === $g['chave']) { $g['filas'][] = $f['fila_chave']; } }
        foreach ($membros as $mb) { if ($mb['grupo_chave'] === $g['chave']) { $g['membros'][] = $mb['usuario']; } }
        $saida[] = $g;
    }
    return $saida;
}

function grupoPorChave($pdo, $chave) {
    $st = $pdo->prepare("SELECT id, chave FROM pedidos_grupos WHERE chave = ? LIMIT 1");
    $st->execute([$chave]);
    $g = $st->fetch();
    return $g ? $g : null;
}

function salvarFilasDoGrupo($pdo, $chaveGrupo, $filas) {
    $pdo->prepare("DELETE FROM pedidos_grupos_filas WHERE grupo_chave = ?")->execute([$chaveGrupo]);
    $ins = $pdo->prepare("INSERT IGNORE INTO pedidos_grupos_filas (grupo_chave, fila_chave) VALUES (?, ?)");
    foreach ($filas as $fc) {
        $fc = trim($fc);
        if ($fc !== '' && buscarFila($pdo, $fc)) { $ins->execute([$chaveGrupo, $fc]); }
    }
}

function normalizarFila($f) {
    $f['id'] = (int)$f['id'];
    $f['ordem'] = (int)$f['ordem'];
    $f['ativo'] = (int)$f['ativo'];
    if (isset($f['em_uso'])) { $f['em_uso'] = (int)$f['em_uso']; }
    return $f;
}

function listarFilas($pdo) {
    $sql = "SELECT f.id, f.chave, f.nome, f.tipo, f.ordem, f.cor, f.ativo,
                   (SELECT COUNT(*) FROM pedidos_filas_estado e WHERE e.fila_chave = f.chave OR e.subfila_chave = f.chave) AS em_uso
            FROM pedidos_filas f
            ORDER BY (f.tipo = 'sub'), f.ordem, f.id";
    $linhas = $pdo->query($sql)->fetchAll();
    $saida = [];
    foreach ($linhas as $l) { $saida[] = normalizarFila($l); }
    return $saida;
}

function buscarFila($pdo, $chave) {
    $st = $pdo->prepare("SELECT id, chave, nome, tipo, ordem, cor, ativo FROM pedidos_filas WHERE chave = ? LIMIT 1");
    $st->execute([$chave]);
    $f = $st->fetch();
    return $f ? normalizarFila($f) : null;
}

// ", fila_desde" se a coluna existir (o ALTER pode ter sido negado), senão vazio
function colDesde($pdo) {
    static $c = null;
    if ($c === null) {
        try { $c = $pdo->query("SHOW COLUMNS FROM `pedidos_filas_estado` LIKE 'fila_desde'")->fetch() ? ', fila_desde' : ''; }
        catch (PDOException $e) { $c = ''; }
    }
    return $c;
}

function estadoDe($pdo, $tarefaId) {
    $st = $pdo->prepare("SELECT tarefa_id, fila_chave, subfila_chave, subfila_status, atualizado_por, atualizado_em" . colDesde($pdo) . " FROM pedidos_filas_estado WHERE tarefa_id = ?");
    $st->execute([$tarefaId]);
    $e = $st->fetch();
    if ($e) { $e['tarefa_id'] = (int)$e['tarefa_id']; }
    return $e ? $e : null;
}

try {

    // ---------- CONFIG (filas + permissões de quem pergunta) ----------
    if ($metodo === 'GET' && $rota === 'config') {
        $u = strtoupper(trim(isset($_GET['usuario']) ? $_GET['usuario'] : $usuarioReq));
        resp([
            'filas' => listarFilas($pdo),
            'grupos' => listarGrupos($pdo),
            'meus_grupos' => gruposDoUsuario($pdo, $u),
            'minhas' => filasPermitidas($pdo, $u)
        ]);
    }

    // ---------- FILAS ----------
    if ($metodo === 'GET' && $rota === 'filas') {
        resp(listarFilas($pdo));
    }

    if ($metodo === 'POST' && $rota === 'filas/ordem') {
        exigirAdmin($pdo, $usuarioReq);
        $ids = isset($corpo['ids']) && is_array($corpo['ids']) ? $corpo['ids'] : [];
        $up = $pdo->prepare("UPDATE pedidos_filas SET ordem = ? WHERE id = ? AND tipo = ?");
        $tipo = isset($corpo['tipo']) && $corpo['tipo'] === 'sub' ? 'sub' : 'principal';
        $pos = 1;
        foreach ($ids as $id) { $up->execute([$pos, (int)$id, $tipo]); $pos++; }
        resp(['success' => true]);
    }

    if ($metodo === 'POST' && $rota === 'filas') {
        exigirAdmin($pdo, $usuarioReq);
        $nome = trim(isset($corpo['nome']) ? $corpo['nome'] : '');
        $tipo = isset($corpo['tipo']) && $corpo['tipo'] === 'sub' ? 'sub' : 'principal';
        if ($nome === '') { resp(['error' => 'Informe o nome da fila.'], 400); }
        if (strlen($nome) > 60) { $nome = substr($nome, 0, 60); }

        $base = slugFila($nome);
        $chave = $base;
        $n = 2;
        while (buscarFila($pdo, $chave)) { $chave = substr($base, 0, 28) . '_' . $n; $n++; }

        $paleta = ['#EF4444', '#EC4899', '#06B6D4', '#84CC16', '#F97316', '#6366F1', '#A855F7', '#0EA5E9'];
        $qtd = (int)$pdo->query("SELECT COUNT(*) FROM pedidos_filas")->fetchColumn();
        $cor = isset($corpo['cor']) && preg_match('/^#[0-9A-Fa-f]{6}$/', $corpo['cor']) ? $corpo['cor'] : $paleta[$qtd % count($paleta)];

        if ($tipo === 'principal') {
            // entra antes da última fila da esteira (Concluído CGP continua sendo a final)
            $max = (int)$pdo->query("SELECT COALESCE(MAX(ordem), 0) FROM pedidos_filas WHERE tipo = 'principal'")->fetchColumn();
            if ($max > 0) {
                $pdo->prepare("UPDATE pedidos_filas SET ordem = ordem + 1 WHERE tipo = 'principal' AND ordem = ?")->execute([$max]);
                $ordem = $max;
            } else {
                $ordem = 1;
            }
        } else {
            $ordem = 1 + (int)$pdo->query("SELECT COALESCE(MAX(ordem), 0) FROM pedidos_filas WHERE tipo = 'sub'")->fetchColumn();
        }
        $pdo->prepare("INSERT INTO pedidos_filas (chave, nome, tipo, ordem, cor) VALUES (?, ?, ?, ?, ?)")->execute([$chave, $nome, $tipo, $ordem, $cor]);
        resp(buscarFila($pdo, $chave), 201);
    }

    if ($metodo === 'PUT' && preg_match('/^filas\/(\d+)$/', $rota, $m)) {
        exigirAdmin($pdo, $usuarioReq);
        $id = (int)$m[1];
        $st = $pdo->prepare("SELECT id, chave, tipo, ativo FROM pedidos_filas WHERE id = ?");
        $st->execute([$id]);
        $atual = $st->fetch();
        if (!$atual) { resp(['error' => 'Fila não encontrada.'], 404); }

        $sets = [];
        $vals = [];
        if (isset($corpo['nome'])) {
            $nome = trim($corpo['nome']);
            if ($nome === '') { resp(['error' => 'O nome da fila não pode ficar vazio.'], 400); }
            $sets[] = 'nome = ?'; $vals[] = substr($nome, 0, 60);
        }
        if (isset($corpo['cor']) && preg_match('/^#[0-9A-Fa-f]{6}$/', $corpo['cor'])) {
            $sets[] = 'cor = ?'; $vals[] = $corpo['cor'];
        }
        if (isset($corpo['ativo'])) {
            $novoAtivo = $corpo['ativo'] ? 1 : 0;
            if ($novoAtivo === 0 && $atual['tipo'] === 'principal') {
                $outras = (int)$pdo->query("SELECT COUNT(*) FROM pedidos_filas WHERE tipo = 'principal' AND ativo = 1 AND id <> " . $id)->fetchColumn();
                if ($outras === 0) { resp(['error' => 'Precisa existir pelo menos uma fila ativa na esteira.'], 409); }
            }
            $sets[] = 'ativo = ?'; $vals[] = $novoAtivo;
        }
        if (count($sets) > 0) {
            $vals[] = $id;
            $pdo->prepare("UPDATE pedidos_filas SET " . implode(', ', $sets) . " WHERE id = ?")->execute($vals);
        }
        resp(buscarFila($pdo, $atual['chave']));
    }

    if ($metodo === 'DELETE' && preg_match('/^filas\/(\d+)$/', $rota, $m)) {
        exigirAdmin($pdo, $usuarioReq);
        $id = (int)$m[1];
        $st = $pdo->prepare("SELECT chave, tipo FROM pedidos_filas WHERE id = ?");
        $st->execute([$id]);
        $f = $st->fetch();
        if (!$f) { resp(['error' => 'Fila não encontrada.'], 404); }
        $uso = $pdo->prepare("SELECT COUNT(*) FROM pedidos_filas_estado WHERE fila_chave = ? OR subfila_chave = ?");
        $uso->execute([$f['chave'], $f['chave']]);
        if ((int)$uso->fetchColumn() > 0) { resp(['error' => 'Há pedidos nesta fila. Desative-a em vez de excluir.'], 409); }
        if ($f['tipo'] === 'principal') {
            $outras = (int)$pdo->query("SELECT COUNT(*) FROM pedidos_filas WHERE tipo = 'principal' AND ativo = 1 AND id <> " . $id)->fetchColumn();
            if ($outras === 0) { resp(['error' => 'Precisa existir pelo menos uma fila ativa na esteira.'], 409); }
        }
        $pdo->prepare("DELETE FROM pedidos_filas_permissoes WHERE fila_chave = ?")->execute([$f['chave']]);
        $pdo->prepare("DELETE FROM pedidos_filas WHERE id = ?")->execute([$id]);
        resp(['success' => true]);
    }

    // ---------- ESTADOS (fila de cada pedido) ----------
    if ($metodo === 'GET' && $rota === 'estados') {
        $agora = $pdo->query("SELECT DATE_FORMAT(NOW(), '%Y-%m-%d %H:%i:%s')")->fetchColumn();
        $desde = isset($_GET['desde']) ? $_GET['desde'] : '';
        if ($desde !== '' && preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $desde)) {
            $st = $pdo->prepare("SELECT tarefa_id, fila_chave, subfila_chave, subfila_status, atualizado_por, atualizado_em" . colDesde($pdo) . "
                                 FROM pedidos_filas_estado WHERE atualizado_em >= DATE_SUB(?, INTERVAL 10 SECOND)");
            $st->execute([$desde]);
            $linhas = $st->fetchAll();
        } else {
            $linhas = $pdo->query("SELECT tarefa_id, fila_chave, subfila_chave, subfila_status, atualizado_por, atualizado_em" . colDesde($pdo) . " FROM pedidos_filas_estado")->fetchAll();
        }
        foreach ($linhas as $i => $l) { $linhas[$i]['tarefa_id'] = (int)$l['tarefa_id']; }
        $inst = [];
        try {
            if ($desde !== '' && preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $desde)) {
                $qi = $pdo->prepare("SELECT tarefa_id, data_medicao, medicao_recebida_em, medicao_recebida_por, data_instalacao, atualizado_por, atualizado_em
                                     FROM pedidos_instalacao WHERE atualizado_em >= DATE_SUB(?, INTERVAL 10 SECOND)");
                $qi->execute([$desde]);
                $inst = $qi->fetchAll();
            } else {
                $inst = $pdo->query("SELECT tarefa_id, data_medicao, medicao_recebida_em, medicao_recebida_por, data_instalacao, atualizado_por, atualizado_em FROM pedidos_instalacao")->fetchAll();
            }
            foreach ($inst as $i => $l) { $inst[$i]['tarefa_id'] = (int)$l['tarefa_id']; }
        } catch (PDOException $e) { $inst = []; }
        resp(['agora' => $agora, 'estados' => $linhas, 'instalacao' => $inst]);
    }

    if ($metodo === 'PUT' && preg_match('/^estados\/(\d+)$/', $rota, $m)) {
        $tarefaId = (int)$m[1];
        $novaFila = isset($corpo['fila_chave']) ? trim($corpo['fila_chave']) : '';
        $novaSub = isset($corpo['subfila_chave']) && $corpo['subfila_chave'] !== '' ? trim($corpo['subfila_chave']) : null;
        $novoSubStatus = isset($corpo['subfila_status']) && $corpo['subfila_status'] !== '' ? trim($corpo['subfila_status']) : null;
        $esperado = isset($corpo['esperado_fila']) && $corpo['esperado_fila'] !== '' ? trim($corpo['esperado_fila']) : null;
        $quem = $usuarioReq !== '' ? $usuarioReq : strtoupper(trim(isset($corpo['usuario']) ? $corpo['usuario'] : ''));

        $filaDef = buscarFila($pdo, $novaFila);
        if (!$filaDef || $filaDef['tipo'] !== 'principal') { resp(['error' => 'Fila inválida.'], 400); }
        if ($novaSub !== null) {
            $subDef = buscarFila($pdo, $novaSub);
            if (!$subDef || $subDef['tipo'] !== 'sub') { resp(['error' => 'Sub-fila inválida.'], 400); }
            if ($novoSubStatus === null) { $novoSubStatus = 'pendente'; }
            if ($novoSubStatus !== 'pendente' && $novoSubStatus !== 'concluida' && $novoSubStatus !== 'aguardando') { $novoSubStatus = 'pendente'; }
        } else {
            $novoSubStatus = null;
        }

        $pdo->beginTransaction();
        $st = $pdo->prepare("SELECT tarefa_id, fila_chave, subfila_chave, subfila_status FROM pedidos_filas_estado WHERE tarefa_id = ? FOR UPDATE");
        $st->execute([$tarefaId]);
        $atual = $st->fetch();

        if ($atual && $esperado !== null && $atual['fila_chave'] !== $esperado) {
            $pdo->rollBack();
            resp(['error' => 'conflito', 'estado' => estadoDe($pdo, $tarefaId)], 409);
        }

        // "situação atual" do pedido: a gravada; se ainda não há registro (pedido antigo), o que a tela
        // informou como ponto de partida (esperado_*)
        $esperadoSub = isset($corpo['esperado_sub']) && $corpo['esperado_sub'] !== '' ? trim($corpo['esperado_sub']) : null;
        $esperadoSubStatus = isset($corpo['esperado_sub_status']) && $corpo['esperado_sub_status'] !== '' ? trim($corpo['esperado_sub_status']) : null;
        $filaAtual = $atual ? $atual['fila_chave'] : ($esperado !== null ? $esperado : $novaFila);
        $subAtual = $atual ? $atual['subfila_chave'] : $esperadoSub;
        $subStatusAtual = $atual ? $atual['subfila_status'] : $esperadoSubStatus;
        $mudouFila = ($filaAtual !== $novaFila);
        $mudouSub = ($subAtual !== $novaSub);
        $mudouSubStatus = ($subStatusAtual !== $novoSubStatus);

        // mover ou trocar a sub-fila exige poder na fila ATUAL (grupo do usuário). Exceção: quem cuida da sub-fila
        // (ex.: grupo Instalação pela loja) pode, com a sub-fila PENDENTE, marcá-la como CONCLUÍDA ("INSTALAÇÃO OK") ou como
        // AGUARDANDO (medição recebida: o pedido vai para a fila escolhida e depois volta) e, junto, escolher a fila de destino.
        // Quem edita a fila atual pode devolver (AGUARDANDO -> PENDENTE).
        $autorizado = usuarioPodeFila($pdo, $quem, $filaAtual);
        if (!$autorizado && !$mudouSub && $subAtual !== null && $subStatusAtual === 'pendente' && ($novoSubStatus === 'concluida' || $novoSubStatus === 'aguardando')) {
            $autorizado = usuarioPodeFila($pdo, $quem, $subAtual);
        }
        // pedido devolvido pela Central de Pendências: ainda não tem registro de fila, quem devolve escolhe a fila
        if (!$autorizado && !$atual && !empty($corpo['origem_externa'])) { $autorizado = true; }
        if (!$autorizado) {
            $pdo->rollBack();
            resp(['error' => 'Você não tem permissão para alterar este pedido na fila atual.'], 403);
        }

        if (colDesde($pdo) !== '') {
            // fila_desde vem ANTES de fila_chave no UPDATE: o MySQL aplica da esquerda para a direita, então ainda compara com a fila antiga
            $up = $pdo->prepare("INSERT INTO pedidos_filas_estado (tarefa_id, fila_chave, subfila_chave, subfila_status, atualizado_por, atualizado_em, fila_desde)
                                 VALUES (?, ?, ?, ?, ?, NOW(), NOW())
                                 ON DUPLICATE KEY UPDATE fila_desde = IF(fila_chave <> VALUES(fila_chave), NOW(), COALESCE(fila_desde, atualizado_em)),
                                 fila_chave = VALUES(fila_chave), subfila_chave = VALUES(subfila_chave),
                                 subfila_status = VALUES(subfila_status), atualizado_por = VALUES(atualizado_por), atualizado_em = NOW()");
        } else {
            $up = $pdo->prepare("INSERT INTO pedidos_filas_estado (tarefa_id, fila_chave, subfila_chave, subfila_status, atualizado_por, atualizado_em)
                                 VALUES (?, ?, ?, ?, ?, NOW())
                                 ON DUPLICATE KEY UPDATE fila_chave = VALUES(fila_chave), subfila_chave = VALUES(subfila_chave),
                                 subfila_status = VALUES(subfila_status), atualizado_por = VALUES(atualizado_por), atualizado_em = NOW()");
        }
        $up->execute([$tarefaId, $novaFila, $novaSub, $novoSubStatus, $quem]);
        $pdo->commit();
        resp(estadoDe($pdo, $tarefaId));
    }

    // Datas do fluxo da Instalação pela loja. Body: { data_medicao?, data_instalacao? ('YYYY-MM-DD' ou ''), medicao_recebida? (true/false) }
    // Pode: quem edita a fila atual do pedido, ou o grupo da sub-fila enquanto ela está PENDENTE.
    if ($metodo === 'PUT' && preg_match('/^instalacao\/(\d+)$/', $rota, $m)) {
        $tarefaId = (int)$m[1];
        $quem = $usuarioReq !== '' ? $usuarioReq : strtoupper(trim(isset($corpo['usuario']) ? $corpo['usuario'] : ''));
        $est = estadoDe($pdo, $tarefaId);
        if ($est) {
            $ok = usuarioPodeFila($pdo, $quem, $est['fila_chave'])
                || ($est['subfila_chave'] !== null && $est['subfila_status'] === 'pendente' && usuarioPodeFila($pdo, $quem, $est['subfila_chave']));
        } else {
            // pedido antigo, ainda sem registro de fila: vale para quem tem acesso a alguma fila
            $ok = usuarioEhAdmin($pdo, $quem) || count(filasPermitidas($pdo, $quem)) > 0;
        }
        if (!$ok) { resp(['error' => 'Você não tem permissão para alterar a instalação deste pedido agora.'], 403); }

        $campos = [];
        $vals = [];
        foreach (['data_medicao', 'data_instalacao'] as $c) {
            if (!array_key_exists($c, $corpo)) { continue; }
            $v = trim((string)$corpo[$c]);
            if ($v === '') { $campos[] = "$c = NULL"; continue; }
            if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) || !checkdate((int)substr($v, 5, 2), (int)substr($v, 8, 2), (int)substr($v, 0, 4))) {
                resp(['error' => 'Data inválida.'], 400);
            }
            $campos[] = "$c = ?";
            $vals[] = $v;
        }
        if (array_key_exists('medicao_recebida', $corpo)) {
            if (!empty($corpo['medicao_recebida'])) {
                $campos[] = "medicao_recebida_em = NOW()";
                $campos[] = "medicao_recebida_por = ?";
                $vals[] = $quem;
            } else {
                $campos[] = "medicao_recebida_em = NULL";
                $campos[] = "medicao_recebida_por = NULL";
            }
        }
        $pdo->prepare("INSERT IGNORE INTO pedidos_instalacao (tarefa_id, atualizado_por) VALUES (?, ?)")->execute([$tarefaId, $quem]);
        if ($campos) {
            $campos[] = "atualizado_por = ?";
            $campos[] = "atualizado_em = NOW()";
            $vals[] = $quem;
            $vals[] = $tarefaId;
            $pdo->prepare("UPDATE pedidos_instalacao SET " . implode(', ', $campos) . " WHERE tarefa_id = ?")->execute($vals);
        }
        $q = $pdo->prepare("SELECT tarefa_id, data_medicao, medicao_recebida_em, medicao_recebida_por, data_instalacao, atualizado_por, atualizado_em FROM pedidos_instalacao WHERE tarefa_id = ?");
        $q->execute([$tarefaId]);
        $linha = $q->fetch();
        $linha['tarefa_id'] = (int)$linha['tarefa_id'];
        resp($linha);
    }

    // Itens do pedido (PDF do SENSIO). GET devolve { encontrado, grupos, totais... }. PUT grava/substitui os itens.
    if ($metodo === 'GET' && preg_match('/^itens\/(\d+)$/', $rota, $m)) {
        $q = $pdo->prepare("SELECT tarefa_id, id_pedido, total_normais, total_correr, descricao, grupos, arquivo, atualizado_por, atualizado_em FROM pedidos_itens WHERE tarefa_id = ?");
        $q->execute([(int)$m[1]]);
        $l = $q->fetch();
        if (!$l) { resp(['encontrado' => false]); }
        $g = json_decode((string)$l['grupos'], true);
        $l['grupos'] = is_array($g) ? $g : [];
        $l['tarefa_id'] = (int)$l['tarefa_id'];
        $l['total_normais'] = (int)$l['total_normais'];
        $l['total_correr'] = (int)$l['total_correr'];
        $l['encontrado'] = true;
        resp($l);
    }

    if ($metodo === 'PUT' && preg_match('/^itens\/(\d+)$/', $rota, $m)) {
        $tarefaId = (int)$m[1];
        $quem = $usuarioReq !== '' ? $usuarioReq : strtoupper(trim(isset($corpo['usuario']) ? $corpo['usuario'] : ''));
        $est = estadoDe($pdo, $tarefaId);
        if ($est) {
            $ok = usuarioPodeFila($pdo, $quem, $est['fila_chave'])
                || ($est['subfila_chave'] !== null && $est['subfila_status'] === 'pendente' && usuarioPodeFila($pdo, $quem, $est['subfila_chave']));
        } else {
            $ok = usuarioEhAdmin($pdo, $quem) || count(filasPermitidas($pdo, $quem)) > 0;
        }
        if (!$ok) { resp(['error' => 'Você não tem permissão para alterar os itens deste pedido na fila atual.'], 403); }
        if (!isset($corpo['grupos']) || !is_array($corpo['grupos'])) { resp(['error' => 'Itens inválidos.'], 400); }
        $json = json_encode($corpo['grupos'], JSON_UNESCAPED_UNICODE);
        if ($json === false || strlen($json) > 4000000) { resp(['error' => 'Lista de itens grande demais.'], 400); }
        $desc = isset($corpo['descricao']) ? (string)$corpo['descricao'] : '';
        $up = $pdo->prepare("INSERT INTO pedidos_itens (tarefa_id, id_pedido, total_normais, total_correr, descricao, grupos, arquivo, atualizado_por, atualizado_em)
                             VALUES (?, ?, ?, ?, ?, ?, ?, ?, NOW())
                             ON DUPLICATE KEY UPDATE id_pedido = VALUES(id_pedido), total_normais = VALUES(total_normais), total_correr = VALUES(total_correr),
                             descricao = VALUES(descricao), grupos = VALUES(grupos), arquivo = VALUES(arquivo), atualizado_por = VALUES(atualizado_por), atualizado_em = NOW()");
        $up->execute([$tarefaId, substr(isset($corpo['id_pedido']) ? (string)$corpo['id_pedido'] : '', 0, 40), (int)(isset($corpo['total_normais']) ? $corpo['total_normais'] : 0),
                      (int)(isset($corpo['total_correr']) ? $corpo['total_correr'] : 0), $desc, $json, substr(isset($corpo['arquivo']) ? (string)$corpo['arquivo'] : '', 0, 255), $quem]);
        $q = $pdo->prepare("SELECT tarefa_id, id_pedido, total_normais, total_correr, descricao, grupos, arquivo, atualizado_por, atualizado_em FROM pedidos_itens WHERE tarefa_id = ?");
        $q->execute([$tarefaId]);
        $l = $q->fetch();
        $l['grupos'] = $corpo['grupos'];
        $l['tarefa_id'] = (int)$l['tarefa_id'];
        $l['total_normais'] = (int)$l['total_normais'];
        $l['total_correr'] = (int)$l['total_correr'];
        $l['encontrado'] = true;
        resp($l);
    }

    if ($metodo === 'DELETE' && preg_match('/^estados\/(\d+)$/', $rota, $m)) {
        $reg = estadoDe($pdo, (int)$m[1]);
        $subPendente = $reg && $reg['subfila_chave'] !== null;
        if ($reg && !usuarioPodeFila($pdo, $usuarioReq, $reg['fila_chave']) && !($subPendente && usuarioPodeFila($pdo, $usuarioReq, $reg['subfila_chave']))) {
            resp(['error' => 'Você não tem permissão para alterar este pedido na fila atual.'], 403);
        }
        $pdo->prepare("DELETE FROM pedidos_filas_estado WHERE tarefa_id = ?")->execute([(int)$m[1]]);
        try { $pdo->prepare("DELETE FROM pedidos_instalacao WHERE tarefa_id = ?")->execute([(int)$m[1]]); } catch (PDOException $e) { /* sem a tabela: nada a limpar */ }
        try { $pdo->prepare("DELETE FROM pedidos_itens WHERE tarefa_id = ?")->execute([(int)$m[1]]); } catch (PDOException $e) { /* sem a tabela: nada a limpar */ }
        resp(['success' => true]);
    }

    // ---------- GRUPOS DE PERMISSÃO ----------
    if ($metodo === 'GET' && $rota === 'grupos') {
        resp(listarGrupos($pdo));
    }

    if ($metodo === 'POST' && $rota === 'grupos') {
        exigirAdmin($pdo, $usuarioReq);
        $nome = trim(isset($corpo['nome']) ? $corpo['nome'] : '');
        if ($nome === '') { resp(['error' => 'Informe o nome do grupo.'], 400); }
        $nome = substr($nome, 0, 80);
        $rotulo = trim(isset($corpo['rotulo']) ? $corpo['rotulo'] : '');
        if ($rotulo === '') { $rotulo = $nome; }
        $rotulo = substr($rotulo, 0, 40);
        $base = slugFila($nome);
        $chave = $base;
        $n = 2;
        while (grupoPorChave($pdo, $chave)) { $chave = substr($base, 0, 28) . '_' . $n; $n++; }
        $todas = !empty($corpo['todas']) ? 1 : 0;
        $pdo->prepare("INSERT INTO pedidos_grupos (chave, nome, rotulo, todas) VALUES (?, ?, ?, ?)")->execute([$chave, $nome, $rotulo, $todas]);
        $filas = isset($corpo['filas']) && is_array($corpo['filas']) ? $corpo['filas'] : [];
        salvarFilasDoGrupo($pdo, $chave, $filas);
        $todos = listarGrupos($pdo);
        foreach ($todos as $g) { if ($g['chave'] === $chave) { resp($g, 201); } }
        resp(['success' => true], 201);
    }

    if ($metodo === 'PUT' && preg_match('/^grupos\/(\d+)$/', $rota, $m)) {
        exigirAdmin($pdo, $usuarioReq);
        $id = (int)$m[1];
        $st = $pdo->prepare("SELECT id, chave FROM pedidos_grupos WHERE id = ?");
        $st->execute([$id]);
        $g = $st->fetch();
        if (!$g) { resp(['error' => 'Grupo não encontrado.'], 404); }
        $sets = [];
        $vals = [];
        if (isset($corpo['nome'])) {
            $nome = trim($corpo['nome']);
            if ($nome === '') { resp(['error' => 'O nome do grupo não pode ficar vazio.'], 400); }
            $sets[] = 'nome = ?'; $vals[] = substr($nome, 0, 80);
        }
        if (isset($corpo['rotulo'])) {
            $rotulo = trim($corpo['rotulo']);
            if ($rotulo === '') { resp(['error' => 'O rótulo do grupo não pode ficar vazio.'], 400); }
            $sets[] = 'rotulo = ?'; $vals[] = substr($rotulo, 0, 40);
        }
        if (isset($corpo['todas'])) { $sets[] = 'todas = ?'; $vals[] = $corpo['todas'] ? 1 : 0; }
        if (isset($corpo['ativo'])) { $sets[] = 'ativo = ?'; $vals[] = $corpo['ativo'] ? 1 : 0; }
        if (count($sets) > 0) {
            $vals[] = $id;
            $pdo->prepare("UPDATE pedidos_grupos SET " . implode(', ', $sets) . " WHERE id = ?")->execute($vals);
        }
        if (isset($corpo['filas']) && is_array($corpo['filas'])) { salvarFilasDoGrupo($pdo, $g['chave'], $corpo['filas']); }
        $todos = listarGrupos($pdo);
        foreach ($todos as $gg) { if ($gg['chave'] === $g['chave']) { resp($gg); } }
        resp(['success' => true]);
    }

    if ($metodo === 'DELETE' && preg_match('/^grupos\/(\d+)$/', $rota, $m)) {
        exigirAdmin($pdo, $usuarioReq);
        $st = $pdo->prepare("SELECT chave FROM pedidos_grupos WHERE id = ?");
        $st->execute([(int)$m[1]]);
        $chave = $st->fetchColumn();
        if (!$chave) { resp(['error' => 'Grupo não encontrado.'], 404); }
        $pdo->prepare("DELETE FROM pedidos_grupos_membros WHERE grupo_chave = ?")->execute([$chave]);
        $pdo->prepare("DELETE FROM pedidos_grupos_filas WHERE grupo_chave = ?")->execute([$chave]);
        $pdo->prepare("DELETE FROM pedidos_grupos WHERE chave = ?")->execute([$chave]);
        resp(['success' => true]);
    }

    // ---------- MEMBROS (quais grupos cada usuário tem) ----------
    if ($metodo === 'GET' && $rota === 'membros') {
        $u = strtoupper(trim(isset($_GET['usuario']) ? $_GET['usuario'] : ''));
        resp(['usuario' => $u, 'grupos' => gruposDoUsuario($pdo, $u)]);
    }

    if ($metodo === 'PUT' && $rota === 'membros') {
        exigirAdmin($pdo, $usuarioReq);
        $u = strtoupper(trim(isset($corpo['usuario']) ? $corpo['usuario'] : ''));
        if ($u === '') { resp(['error' => 'Informe o usuário.'], 400); }
        $grupos = isset($corpo['grupos']) && is_array($corpo['grupos']) ? $corpo['grupos'] : [];
        $pdo->beginTransaction();
        $pdo->prepare("DELETE FROM pedidos_grupos_membros WHERE usuario = ?")->execute([$u]);
        $ins = $pdo->prepare("INSERT IGNORE INTO pedidos_grupos_membros (usuario, grupo_chave) VALUES (?, ?)");
        foreach ($grupos as $gc) {
            $gc = trim($gc);
            if ($gc !== '' && grupoPorChave($pdo, $gc)) { $ins->execute([$u, $gc]); }
        }
        $pdo->commit();
        resp(['success' => true]);
    }

    // ---------- RETORNO (de onde o pedido saiu ao virar pendência) ----------
    if (preg_match('/^retorno\/(\d+)$/', $rota, $m)) {
        $pendId = (int)$m[1];
        if ($metodo === 'GET') {
            try {
                $st = $pdo->prepare("SELECT pendencia_id, fila_chave, subfila_chave, subfila_status, tarefa_origem_id, criado_por, dados_extra FROM pedidos_filas_retorno WHERE pendencia_id = ?");
                $st->execute([$pendId]);
            } catch (PDOException $e) {
                $st = $pdo->prepare("SELECT pendencia_id, fila_chave, subfila_chave, subfila_status, tarefa_origem_id, criado_por FROM pedidos_filas_retorno WHERE pendencia_id = ?");
                $st->execute([$pendId]);
            }
            $r = $st->fetch();
            if (!$r) { resp(['encontrado' => false]); }
            $ex = isset($r['dados_extra']) ? json_decode((string)$r['dados_extra'], true) : null;
            unset($r['dados_extra']);
            $r['extra'] = is_array($ex) ? $ex : null;
            $r['encontrado'] = true;
            resp($r);
        }
        if ($metodo === 'PUT') {
            $fila = isset($corpo['fila_chave']) ? trim($corpo['fila_chave']) : '';
            if ($fila === '' || !buscarFila($pdo, $fila)) { resp(['error' => 'Fila inválida.'], 400); }
            $sub = isset($corpo['subfila_chave']) && $corpo['subfila_chave'] !== '' ? trim($corpo['subfila_chave']) : null;
            $subSt = isset($corpo['subfila_status']) && $corpo['subfila_status'] !== '' ? trim($corpo['subfila_status']) : null;
            $origem = isset($corpo['tarefa_origem_id']) ? (int)$corpo['tarefa_origem_id'] : null;
            $extraJson = null;
            if (isset($corpo['extra']) && is_array($corpo['extra'])) {
                $j = json_encode($corpo['extra'], JSON_UNESCAPED_UNICODE);
                if ($j !== false && strlen($j) <= 4000000) { $extraJson = $j; }
            }
            try {
                $pdo->prepare("INSERT INTO pedidos_filas_retorno (pendencia_id, fila_chave, subfila_chave, subfila_status, tarefa_origem_id, criado_por, dados_extra)
                               VALUES (?, ?, ?, ?, ?, ?, ?)
                               ON DUPLICATE KEY UPDATE fila_chave = VALUES(fila_chave), subfila_chave = VALUES(subfila_chave),
                               subfila_status = VALUES(subfila_status), tarefa_origem_id = VALUES(tarefa_origem_id), criado_por = VALUES(criado_por), dados_extra = VALUES(dados_extra)")
                    ->execute([$pendId, $fila, $sub, $subSt, $origem, $usuarioReq, $extraJson]);
            } catch (PDOException $e) {
                // coluna dados_extra ainda não existe (sem permissão de ALTER): grava como antes
                $pdo->prepare("INSERT INTO pedidos_filas_retorno (pendencia_id, fila_chave, subfila_chave, subfila_status, tarefa_origem_id, criado_por)
                               VALUES (?, ?, ?, ?, ?, ?)
                               ON DUPLICATE KEY UPDATE fila_chave = VALUES(fila_chave), subfila_chave = VALUES(subfila_chave),
                               subfila_status = VALUES(subfila_status), tarefa_origem_id = VALUES(tarefa_origem_id), criado_por = VALUES(criado_por)")
                    ->execute([$pendId, $fila, $sub, $subSt, $origem, $usuarioReq]);
            }
            resp(['success' => true]);
        }
        if ($metodo === 'DELETE') {
            $pdo->prepare("DELETE FROM pedidos_filas_retorno WHERE pendencia_id = ?")->execute([$pendId]);
            resp(['success' => true]);
        }
    }

    // ---------- ALARMES (um conjunto por pessoa) ----------
    if ($rota === 'alarmes' || strpos($rota, 'alarmes/') === 0) {
        if ($usuarioReq === '') { resp(['error' => 'Identifique o usuário.'], 401); }
        $colsAl = "id, tarefa_id, usuario, tipo, DATE_FORMAT(quando, '%Y-%m-%d %H:%i:%s') AS quando, hora, disparado, DATE_FORMAT(ultimo_disparo, '%Y-%m-%d') AS ultimo_disparo";
        $normAl = function ($linhas) {
            foreach ($linhas as $i => $l) {
                $linhas[$i]['id'] = (int)$l['id'];
                $linhas[$i]['tarefa_id'] = (int)$l['tarefa_id'];
                $linhas[$i]['disparado'] = (int)$l['disparado'];
            }
            return $linhas;
        };
        $agoraAl = $pdo->query("SELECT DATE_FORMAT(NOW(), '%Y-%m-%d %H:%i:%s')")->fetchColumn();
        $reQuando = '/^(\d{4}-\d{2}-\d{2})[ T](\d{2}:\d{2})(:\d{2})?$/';
        $reDia = '/^\d{4}-\d{2}-\d{2}$/';

        if ($metodo === 'GET' && $rota === 'alarmes') {
            $linhas = $pdo->query("SELECT $colsAl FROM pedidos_alarmes ORDER BY tarefa_id, usuario, tipo")->fetchAll();
            resp(['agora' => $agoraAl, 'alarmes' => $normAl($linhas)]);
        }
        if ($metodo === 'GET' && $rota === 'alarmes/meus') {
            $st = $pdo->prepare("SELECT $colsAl FROM pedidos_alarmes WHERE usuario = ? ORDER BY tarefa_id, tipo");
            $st->execute([$usuarioReq]);
            resp(['agora' => $agoraAl, 'alarmes' => $normAl($st->fetchAll())]);
        }

        if ($metodo === 'POST' && $rota === 'alarmes') {
            $tarefaId = isset($corpo['tarefa_id']) ? (int)$corpo['tarefa_id'] : 0;
            $tipo = isset($corpo['tipo']) ? (string)$corpo['tipo'] : '';
            if ($tarefaId < 1) { resp(['error' => 'Pedido inválido.'], 400); }
            $quando = null; $hora = null; $ultimo = null;
            if ($tipo === 'unico') {
                $q = isset($corpo['quando']) ? trim((string)$corpo['quando']) : '';
                if (!preg_match($reQuando, $q, $mq)) { resp(['error' => 'Data e hora do alarme inválidas.'], 400); }
                $quando = $mq[1] . ' ' . $mq[2] . (isset($mq[3]) && $mq[3] !== '' ? $mq[3] : ':00');
            } elseif ($tipo === 'diario') {
                $hora = isset($corpo['hora']) ? trim((string)$corpo['hora']) : '';
                if (!preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $hora)) { resp(['error' => 'Horário do alarme diário inválido.'], 400); }
                // se o horário de hoje já passou, o primeiro toque é amanhã (o cliente manda o dia dele)
                if (!empty($corpo['ja_tocou_hoje']) && isset($corpo['dia']) && preg_match($reDia, (string)$corpo['dia'])) { $ultimo = (string)$corpo['dia']; }
            } else {
                resp(['error' => 'Tipo de alarme inválido.'], 400);
            }
            $pdo->prepare("INSERT INTO pedidos_alarmes (tarefa_id, usuario, tipo, quando, hora, disparado, ultimo_disparo)
                           VALUES (?, ?, ?, ?, ?, 0, ?)
                           ON DUPLICATE KEY UPDATE quando = VALUES(quando), hora = VALUES(hora), disparado = 0, ultimo_disparo = VALUES(ultimo_disparo)")
                ->execute([$tarefaId, $usuarioReq, $tipo, $quando, $hora, $ultimo]);
            $st = $pdo->prepare("SELECT $colsAl FROM pedidos_alarmes WHERE tarefa_id = ? AND usuario = ? AND tipo = ?");
            $st->execute([$tarefaId, $usuarioReq, $tipo]);
            $linhas = $normAl([$st->fetch()]);
            resp(['success' => true, 'alarme' => $linhas[0]]);
        }

        if (preg_match('/^alarmes\/(\d+)(?:\/(disparado|adiar))?$/', $rota, $m)) {
            $alId = (int)$m[1];
            $acaoAl = isset($m[2]) ? $m[2] : '';
            $st = $pdo->prepare("SELECT * FROM pedidos_alarmes WHERE id = ?");
            $st->execute([$alId]);
            $al = $st->fetch();
            if (!$al) { resp(['success' => true, 'claimed' => false, 'inexistente' => true]); }
            $meu = strtoupper(trim($al['usuario'])) === $usuarioReq;

            if ($metodo === 'DELETE' && $acaoAl === '') {
                if (!$meu && !usuarioEhAdmin($pdo, $usuarioReq)) { resp(['error' => 'Você só pode remover o seu próprio alarme.'], 403); }
                $pdo->prepare("DELETE FROM pedidos_alarmes WHERE id = ?")->execute([$alId]);
                resp(['success' => true]);
            }
            if ($metodo === 'POST' && $acaoAl === 'disparado') {
                if (!$meu) { resp(['error' => 'Esse alarme é de outra pessoa.'], 403); }
                if ($al['tipo'] === 'unico') {
                    $up = $pdo->prepare("UPDATE pedidos_alarmes SET disparado = 1 WHERE id = ? AND disparado = 0");
                    $up->execute([$alId]);
                } else {
                    $dia = isset($corpo['dia']) && preg_match($reDia, (string)$corpo['dia']) ? (string)$corpo['dia'] : date('Y-m-d');
                    $up = $pdo->prepare("UPDATE pedidos_alarmes SET ultimo_disparo = ? WHERE id = ? AND (ultimo_disparo IS NULL OR ultimo_disparo < ?)");
                    $up->execute([$dia, $alId, $dia]);
                }
                resp(['success' => true, 'claimed' => $up->rowCount() > 0]);
            }
            if ($metodo === 'POST' && $acaoAl === 'adiar') {
                if (!$meu) { resp(['error' => 'Esse alarme é de outra pessoa.'], 403); }
                $q = isset($corpo['quando']) ? trim((string)$corpo['quando']) : '';
                if ($al['tipo'] !== 'unico' || !preg_match($reQuando, $q, $mq)) { resp(['error' => 'Só dá para adiar um alarme único, com data e hora válidas.'], 400); }
                $novo = $mq[1] . ' ' . $mq[2] . (isset($mq[3]) && $mq[3] !== '' ? $mq[3] : ':00');
                $pdo->prepare("UPDATE pedidos_alarmes SET quando = ?, disparado = 0 WHERE id = ?")->execute([$novo, $alId]);
                resp(['success' => true]);
            }
        }
    }

    resp(['error' => 'Rota não encontrada: ' . $rota], 404);

} catch (Exception $e) {
    if ($pdo->inTransaction()) { $pdo->rollBack(); }
    resp(['error' => $e->getMessage()], 500);
}
