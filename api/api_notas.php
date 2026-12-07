<?php
// ============================================================
// API - NOTAS DE ATUALIZAÇÃO
// Arquivo: /cgp/api_notas.php   (sobe junto das outras APIs, mesmo banco)
//
// O admin publica a nota pelo admin.html; todo usuário logado no index.html recebe
// um pop-up ("Ciente") e a nota fica no sininho.
//
// ROTAS (?route=...):
//   GET    notas&usuario=NOME   -> { agora, notas:[{id,titulo,versao,mensagem,autor,criado_em,ciente}] } (últimas 30)
//   POST   notas                -> (admin) { titulo, versao?, mensagem }  publica a nota
//   DELETE notas/:id            -> (admin) remove a nota
//   POST   manutencao           -> (admin) { ativa, mensagem? } liga/desliga a tela "manutenção em andamento" (o GET notas devolve "manutencao")
//   POST   forcar               -> (admin) "Forçar atualização": todos os usuários logados recarregam o sistema (o token vai junto no GET notas)
//   POST   notas/:id/ciente     -> { usuario }  marca "ciente" para o usuário
//   GET    notas/:id/cientes    -> (admin) quem já deu ciente
//
// MENÇÕES (@usuario nos comentários do pedido):
//   POST   mencoes             -> { de, para:["NOME",...], tarefa_id, id_pedido, cliente, trecho }  registra uma menção por pessoa
//   GET    mencoes&usuario=NOME -> { agora, mencoes:[...] } não lidas + lidas dos últimos 7 dias (até 40)
//   POST   mencoes/:id/lido    -> { usuario }  "check": marca como lida
// ============================================================

header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, POST, DELETE, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization, X-Usuario');
header('Access-Control-Max-Age: 600');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') { http_response_code(200); exit; }
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/auth.php';
porteiro();

$host = CGP_DB_HOST;
$dbname = CGP_DB_NAME;
$username = CGP_DB_USER;
$password = CGP_DB_PASS;

function resp($dados, $codigo = 200) {
    http_response_code($codigo);
    echo json_encode($dados, JSON_UNESCAPED_UNICODE);
    exit;
}

try {
    $pdo = new PDO("mysql:host=$host;dbname=$dbname;charset=utf8mb4", $username, $password, [PDO::MYSQL_ATTR_INIT_COMMAND => "SET SESSION sql_mode='NO_ENGINE_SUBSTITUTION', time_zone='-03:00'"]);
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    resp(['error' => 'Erro ao conectar ao banco.'], 500);
}

$method = $_SERVER['REQUEST_METHOD'];
$path = isset($_GET['route']) ? trim($_GET['route'], '/') : '';
$usuarioReq = strtoupper(trim(isset($_SERVER['HTTP_X_USUARIO']) ? $_SERVER['HTTP_X_USUARIO'] : ''));

function corpo() { return json_decode(file_get_contents('php://input'), true) ?: []; }

function usuarioEhAdmin($pdo, $usuario) {
    if ($usuario === '') { return false; }
    if ($usuario === 'ADMIN') { return true; }
    $st = $pdo->prepare("SELECT role FROM usuarios_sistema WHERE UPPER(nome) = ? LIMIT 1");
    $st->execute([$usuario]);
    $role = $st->fetchColumn();
    return $role === 'admin';
}

function exigirAdmin($pdo, $usuario) {
    if (!usuarioEhAdmin($pdo, $usuario)) { resp(['error' => 'Somente administradores podem publicar notas de atualização.'], 403); }
}

try {
    $pdo->exec("CREATE TABLE IF NOT EXISTS `cgp_notas_atualizacao` (
        `id` INT AUTO_INCREMENT PRIMARY KEY,
        `titulo` VARCHAR(160) NOT NULL,
        `versao` VARCHAR(40) DEFAULT NULL,
        `mensagem` TEXT NOT NULL,
        `autor` VARCHAR(100) DEFAULT NULL,
        `criado_em` DATETIME NOT NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $pdo->exec("CREATE TABLE IF NOT EXISTS `cgp_notas_ciente` (
        `nota_id` INT NOT NULL,
        `usuario` VARCHAR(100) NOT NULL,
        `ciente_em` DATETIME NOT NULL,
        PRIMARY KEY (`nota_id`, `usuario`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $pdo->exec("CREATE TABLE IF NOT EXISTS `cgp_sync_versao` (
        `id` TINYINT NOT NULL PRIMARY KEY,
        `token` VARCHAR(40) NOT NULL,
        `por` VARCHAR(100) DEFAULT NULL,
        `em` DATETIME NOT NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $pdo->exec("CREATE TABLE IF NOT EXISTS `cgp_manutencao` (
        `id` TINYINT NOT NULL PRIMARY KEY,
        `ativa` TINYINT(1) NOT NULL DEFAULT 0,
        `mensagem` VARCHAR(400) DEFAULT NULL,
        `por` VARCHAR(100) DEFAULT NULL,
        `em` DATETIME DEFAULT NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $pdo->exec("CREATE TABLE IF NOT EXISTS `cgp_mencoes` (
        `id` INT AUTO_INCREMENT PRIMARY KEY,
        `de_usuario` VARCHAR(100) NOT NULL,
        `para_usuario` VARCHAR(100) NOT NULL,
        `tarefa_id` INT DEFAULT NULL,
        `id_pedido` VARCHAR(60) DEFAULT NULL,
        `cliente` VARCHAR(200) DEFAULT NULL,
        `trecho` TEXT,
        `criado_em` DATETIME NOT NULL,
        `lido_em` DATETIME DEFAULT NULL,
        INDEX `idx_para` (`para_usuario`, `lido_em`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
} catch (PDOException $e) {
    resp(['error' => 'Não consegui criar as tabelas das notas: ' . $e->getMessage()], 500);
}

try {
    // ---- lista (com "ciente" do usuário) ----
    if ($method === 'GET' && $path === 'notas') {
        $usuario = strtoupper(trim(isset($_GET['usuario']) ? $_GET['usuario'] : $usuarioReq));
        $st = $pdo->prepare("SELECT n.id, n.titulo, n.versao, n.mensagem, n.autor, n.criado_em,
                (SELECT COUNT(*) FROM cgp_notas_ciente c WHERE c.nota_id = n.id AND c.usuario = ?) AS ciente
            FROM cgp_notas_atualizacao n ORDER BY n.id DESC LIMIT 30");
        $st->execute([$usuario]);
        $notas = $st->fetchAll();
        foreach ($notas as &$n) { $n['id'] = (int)$n['id']; $n['ciente'] = (int)$n['ciente'] > 0 ? 1 : 0; }
        unset($n);
        $forcar = $pdo->query("SELECT token FROM cgp_sync_versao WHERE id = 1")->fetchColumn();
        $man = $pdo->query("SELECT ativa, mensagem FROM cgp_manutencao WHERE id = 1")->fetch();
        resp(['agora' => date('Y-m-d H:i:s'), 'notas' => $notas, 'forcar' => $forcar ? $forcar : '',
              'manutencao' => ['ativa' => $man && (int)$man['ativa'] === 1, 'mensagem' => $man && $man['mensagem'] ? $man['mensagem'] : '']]);
    }

    // ---- modo manutenção (admin): quem não é admin vê a tela "manutenção em andamento" e não consegue usar o sistema ----
    if ($method === 'POST' && $path === 'manutencao') {
        exigirAdmin($pdo, $usuarioReq);
        $b = corpo();
        $ativa = !empty($b['ativa']) ? 1 : 0;
        $msg = mb_substr(trim(isset($b['mensagem']) ? (string)$b['mensagem'] : ''), 0, 400);
        $pdo->prepare("REPLACE INTO cgp_manutencao (id, ativa, mensagem, por, em) VALUES (1, ?, ?, ?, NOW())")->execute([$ativa, $msg !== '' ? $msg : null, $usuarioReq]);
        resp(['success' => true, 'ativa' => $ativa === 1]);
    }

    // ---- publicar (admin) ----
    if ($method === 'POST' && $path === 'notas') {
        exigirAdmin($pdo, $usuarioReq);
        $b = corpo();
        $titulo = trim(isset($b['titulo']) ? $b['titulo'] : '');
        $mensagem = trim(isset($b['mensagem']) ? $b['mensagem'] : '');
        $versao = trim(isset($b['versao']) ? $b['versao'] : '');
        if ($titulo === '' || $mensagem === '') { resp(['error' => 'Informe o título e a mensagem da nota.'], 400); }
        $st = $pdo->prepare("INSERT INTO cgp_notas_atualizacao (titulo, versao, mensagem, autor, criado_em) VALUES (?, ?, ?, ?, NOW())");
        $st->execute([mb_substr($titulo, 0, 160), $versao !== '' ? mb_substr($versao, 0, 40) : null, $mensagem, $usuarioReq]);
        resp(['success' => true, 'id' => (int)$pdo->lastInsertId()], 201);
    }

    // ---- remover (admin) ----
    if ($method === 'DELETE' && preg_match('/^notas\/(\d+)$/', $path, $m)) {
        exigirAdmin($pdo, $usuarioReq);
        $pdo->prepare("DELETE FROM cgp_notas_ciente WHERE nota_id = ?")->execute([$m[1]]);
        $pdo->prepare("DELETE FROM cgp_notas_atualizacao WHERE id = ?")->execute([$m[1]]);
        resp(['success' => true]);
    }

    // ---- ciente ----
    if ($method === 'POST' && preg_match('/^notas\/(\d+)\/ciente$/', $path, $m)) {
        $b = corpo();
        $usuario = strtoupper(trim(isset($b['usuario']) ? $b['usuario'] : $usuarioReq));
        if ($usuario === '') { resp(['error' => 'Usuário não informado.'], 400); }
        $pdo->prepare("INSERT IGNORE INTO cgp_notas_ciente (nota_id, usuario, ciente_em) VALUES (?, ?, NOW())")->execute([$m[1], $usuario]);
        resp(['success' => true]);
    }

    // ---- quem deu ciente (admin) ----
    if ($method === 'GET' && preg_match('/^notas\/(\d+)\/cientes$/', $path, $m)) {
        exigirAdmin($pdo, $usuarioReq);
        $st = $pdo->prepare("SELECT usuario, ciente_em FROM cgp_notas_ciente WHERE nota_id = ? ORDER BY ciente_em");
        $st->execute([$m[1]]);
        resp(['cientes' => $st->fetchAll()]);
    }

    // ---- forçar atualização (admin) ----
    if ($method === 'POST' && $path === 'forcar') {
        exigirAdmin($pdo, $usuarioReq);
        $token = date('YmdHis') . substr(bin2hex(random_bytes(3)), 0, 6);
        $pdo->prepare("REPLACE INTO cgp_sync_versao (id, token, por, em) VALUES (1, ?, ?, NOW())")->execute([$token, $usuarioReq]);
        resp(['success' => true, 'token' => $token]);
    }

    // ---- menções: registrar ----
    if ($method === 'POST' && $path === 'mencoes') {
        $b = corpo();
        $de = strtoupper(trim(isset($b['de']) ? $b['de'] : $usuarioReq));
        $para = isset($b['para']) && is_array($b['para']) ? $b['para'] : [];
        $tarefa = isset($b['tarefa_id']) ? (int)$b['tarefa_id'] : null;
        $idp = mb_substr(trim(isset($b['id_pedido']) ? (string)$b['id_pedido'] : ''), 0, 60);
        $cli = mb_substr(trim(isset($b['cliente']) ? (string)$b['cliente'] : ''), 0, 200);
        $trecho = mb_substr(trim(isset($b['trecho']) ? (string)$b['trecho'] : ''), 0, 600);
        if ($de === '' || !count($para)) { resp(['error' => 'Informe quem marcou e quem foi marcado.'], 400); }
        $st = $pdo->prepare("INSERT INTO cgp_mencoes (de_usuario, para_usuario, tarefa_id, id_pedido, cliente, trecho, criado_em) VALUES (?, ?, ?, ?, ?, ?, NOW())");
        $feitos = [];
        foreach ($para as $nome) {
            $nome = strtoupper(trim((string)$nome));
            if ($nome === '' || $nome === $de || in_array($nome, $feitos, true)) { continue; }
            $st->execute([$de, $nome, $tarefa ?: null, $idp !== '' ? $idp : null, $cli !== '' ? $cli : null, $trecho]);
            $feitos[] = $nome;
        }
        resp(['success' => true, 'marcados' => $feitos], 201);
    }

    // ---- menções: listar as do usuário ----
    if ($method === 'GET' && $path === 'mencoes') {
        $usuario = strtoupper(trim(isset($_GET['usuario']) ? $_GET['usuario'] : $usuarioReq));
        if ($usuario === '') { resp(['error' => 'Usuário não informado.'], 400); }
        $st = $pdo->prepare("SELECT id, de_usuario, para_usuario, tarefa_id, id_pedido, cliente, trecho, criado_em, lido_em
            FROM cgp_mencoes WHERE para_usuario = ? AND (lido_em IS NULL OR lido_em > DATE_SUB(NOW(), INTERVAL 7 DAY))
            ORDER BY id DESC LIMIT 40");
        $st->execute([$usuario]);
        $l = $st->fetchAll();
        foreach ($l as &$m) { $m['id'] = (int)$m['id']; $m['tarefa_id'] = $m['tarefa_id'] !== null ? (int)$m['tarefa_id'] : null; }
        unset($m);
        resp(['agora' => date('Y-m-d H:i:s'), 'mencoes' => $l]);
    }

    // ---- menções: check (lida) ----
    if ($method === 'POST' && preg_match('/^mencoes\/(\d+)\/lido$/', $path, $m)) {
        $b = corpo();
        $usuario = strtoupper(trim(isset($b['usuario']) ? $b['usuario'] : $usuarioReq));
        $pdo->prepare("UPDATE cgp_mencoes SET lido_em = NOW() WHERE id = ? AND para_usuario = ? AND lido_em IS NULL")->execute([$m[1], $usuario]);
        resp(['success' => true]);
    }
} catch (PDOException $e) {
    resp(['error' => $e->getMessage()], 500);
}

resp(['error' => 'Rota não encontrada: ' . $path], 404);
