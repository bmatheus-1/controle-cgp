<?php
// ============================================================
// API - MONITORAMENTO (rastreio de login, páginas acessadas, tentativas de
// botão direito / inspecionar elemento) — Controle CGP / Minha Empresa.
// Arquivo: /cgp/api_monitoramento.php
// Acesso ao painel que consome isso (monitoramento.html) é só para admin,
// mas essa API em si não valida permissão — mesmo padrão de api_mapaproducao.php
// e api_admin.php, onde o controle de acesso é feito no front-end/hub.
// ============================================================

header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization, X-Usuario');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') { http_response_code(200); exit; }

// ---- CONEXÃO (mesmo banco do Controle CGP) ----
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/auth.php';
porteiro([], ['#^GET #']);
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

// ---- CRIAÇÃO AUTOMÁTICA DA TABELA ----
$pdo->exec("CREATE TABLE IF NOT EXISTS `monitoramento_eventos` (
    `id` INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
    `usuario_id` INT NULL,
    `usuario_nome` VARCHAR(100) NOT NULL,
    `tipo_evento` VARCHAR(30) NOT NULL,
    `pagina` VARCHAR(100) NULL,
    `pagina_titulo` VARCHAR(150) NULL,
    `detalhe` VARCHAR(255) NULL,
    `ip` VARCHAR(64) NULL,
    `user_agent` VARCHAR(255) NULL,
    `criado_em` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY `idx_usuario` (`usuario_nome`),
    KEY `idx_tipo` (`tipo_evento`),
    KEY `idx_criado` (`criado_em`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

// Presença "ao vivo" — cada aba aberta do hub manda um sinal a cada minuto;
// isso é sobrescrito (upsert), não somado ao histórico de eventos, senão a
// tabela de eventos ficaria lotada de "estou aqui" sem valor histórico real.
$pdo->exec("CREATE TABLE IF NOT EXISTS `monitoramento_presenca` (
    `usuario_nome` VARCHAR(100) NOT NULL PRIMARY KEY,
    `usuario_id` INT NULL,
    `pagina` VARCHAR(100) NULL,
    `pagina_titulo` VARCHAR(150) NULL,
    `ip` VARCHAR(64) NULL,
    `ultimo_sinal` DATETIME NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

function capturarIp() {
    $ip = $_SERVER['HTTP_X_FORWARDED_FOR'] ?? $_SERVER['REMOTE_ADDR'] ?? '';
    $ip = trim(explode(',', $ip)[0]);
    return substr($ip, 0, 64);
}

$method = $_SERVER['REQUEST_METHOD'];
$path = isset($_GET['route']) ? trim($_GET['route'], '/') : '';

// ---- POST /eventos — registra um evento (login, página vista, botão
// direito, tentativa de devtools) ----
if ($method === 'POST' && $path === 'eventos') {
    $input = json_decode(file_get_contents('php://input'), true) ?? [];

    $usuarioId = isset($input['usuario_id']) && $input['usuario_id'] !== '' ? (int)$input['usuario_id'] : null;
    $usuarioNome = trim($input['usuario_nome'] ?? '');
    $tipoEvento = trim($input['tipo_evento'] ?? '');
    $pagina = isset($input['pagina']) ? substr(trim((string)$input['pagina']), 0, 100) : null;
    $paginaTitulo = isset($input['pagina_titulo']) ? substr(trim((string)$input['pagina_titulo']), 0, 150) : null;
    $detalhe = isset($input['detalhe']) ? substr(trim((string)$input['detalhe']), 0, 255) : null;

    $tiposValidos = ['login', 'pagina', 'clique_direito', 'devtools'];
    if ($usuarioNome === '' || !in_array($tipoEvento, $tiposValidos, true)) {
        http_response_code(400);
        echo json_encode(['error' => 'Dados inválidos (usuario_nome e tipo_evento são obrigatórios).']);
        exit;
    }

    $ip = capturarIp();
    $ua = substr($_SERVER['HTTP_USER_AGENT'] ?? '', 0, 255);

    $stmt = $pdo->prepare("INSERT INTO monitoramento_eventos
        (usuario_id, usuario_nome, tipo_evento, pagina, pagina_titulo, detalhe, ip, user_agent)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?)");
    $stmt->execute([$usuarioId, $usuarioNome, $tipoEvento, $pagina, $paginaTitulo, $detalhe, $ip, $ua]);

    echo json_encode(['success' => true, 'id' => $pdo->lastInsertId()]);
    exit;
}

// ---- POST /presenca — sinal de "ainda estou aqui", mandado periodicamente
// pelo hub enquanto a aba está aberta; alimenta os "usuários online agora" ----
if ($method === 'POST' && $path === 'presenca') {
    $input = json_decode(file_get_contents('php://input'), true) ?? [];

    $usuarioId = isset($input['usuario_id']) && $input['usuario_id'] !== '' ? (int)$input['usuario_id'] : null;
    $usuarioNome = trim($input['usuario_nome'] ?? '');
    $pagina = isset($input['pagina']) ? substr(trim((string)$input['pagina']), 0, 100) : null;
    $paginaTitulo = isset($input['pagina_titulo']) ? substr(trim((string)$input['pagina_titulo']), 0, 150) : null;

    if ($usuarioNome === '') {
        http_response_code(400);
        echo json_encode(['error' => 'usuario_nome é obrigatório.']);
        exit;
    }

    $ip = capturarIp();

    $stmt = $pdo->prepare("INSERT INTO monitoramento_presenca
        (usuario_nome, usuario_id, pagina, pagina_titulo, ip, ultimo_sinal)
        VALUES (?, ?, ?, ?, ?, NOW())
        ON DUPLICATE KEY UPDATE usuario_id = VALUES(usuario_id), pagina = VALUES(pagina),
            pagina_titulo = VALUES(pagina_titulo), ip = VALUES(ip), ultimo_sinal = NOW()");
    $stmt->execute([$usuarioNome, $usuarioId, $pagina, $paginaTitulo, $ip]);

    echo json_encode(['success' => true]);
    exit;
}

// ---- GET /eventos — lista bruta de eventos (com filtros opcionais) ----
if ($method === 'GET' && $path === 'eventos') {
    $limit = isset($_GET['limit']) ? min(500, max(1, (int)$_GET['limit'])) : 200;
    $where = [];
    $params = [];
    if (!empty($_GET['usuario'])) { $where[] = 'usuario_nome = ?'; $params[] = $_GET['usuario']; }
    if (!empty($_GET['tipo'])) { $where[] = 'tipo_evento = ?'; $params[] = $_GET['tipo']; }

    $sql = "SELECT * FROM monitoramento_eventos";
    if ($where) $sql .= " WHERE " . implode(' AND ', $where);
    $sql .= " ORDER BY criado_em DESC LIMIT $limit";

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    echo json_encode(['itens' => $stmt->fetchAll()]);
    exit;
}

// ---- GET /resumo — dashboard: resumo por usuário + páginas mais
// acessadas + feed de eventos recentes + contadores do dia ----
if ($method === 'GET' && $path === 'resumo') {
    $stmtUsuarios = $pdo->query("
        SELECT usuario_nome,
            SUM(tipo_evento = 'login') AS total_logins,
            SUM(tipo_evento = 'pagina') AS total_paginas,
            SUM(tipo_evento = 'clique_direito') AS total_clique_direito,
            SUM(tipo_evento = 'devtools') AS total_devtools,
            MAX(criado_em) AS ultima_atividade
        FROM monitoramento_eventos
        GROUP BY usuario_nome
        ORDER BY ultima_atividade DESC
    ");
    $usuarios = $stmtUsuarios->fetchAll();

    $stmtLogin = $pdo->prepare("SELECT ip, criado_em FROM monitoramento_eventos WHERE usuario_nome = ? AND tipo_evento = 'login' ORDER BY criado_em DESC LIMIT 1");
    $stmtPagina = $pdo->prepare("SELECT pagina_titulo, COUNT(*) AS total FROM monitoramento_eventos WHERE usuario_nome = ? AND tipo_evento = 'pagina' AND pagina_titulo IS NOT NULL AND pagina_titulo <> '' GROUP BY pagina_titulo ORDER BY total DESC LIMIT 1");

    foreach ($usuarios as &$u) {
        $stmtLogin->execute([$u['usuario_nome']]);
        $ultimoLogin = $stmtLogin->fetch();
        $u['ultimo_login'] = $ultimoLogin['criado_em'] ?? null;
        $u['ultimo_ip'] = $ultimoLogin['ip'] ?? null;

        $stmtPagina->execute([$u['usuario_nome']]);
        $paginaTop = $stmtPagina->fetch();
        $u['pagina_mais_acessada'] = $paginaTop['pagina_titulo'] ?? null;
    }
    unset($u);

    $paginasTop = $pdo->query("
        SELECT pagina_titulo, COUNT(*) AS total
        FROM monitoramento_eventos
        WHERE tipo_evento = 'pagina' AND pagina_titulo IS NOT NULL AND pagina_titulo <> ''
        GROUP BY pagina_titulo
        ORDER BY total DESC
        LIMIT 10
    ")->fetchAll();

    $recentes = $pdo->query("SELECT * FROM monitoramento_eventos ORDER BY criado_em DESC LIMIT 150")->fetchAll();

    // "Online agora" = mandou sinal de presença nos últimos 5 minutos.
    $onlineAgora = $pdo->query("
        SELECT usuario_nome, pagina_titulo, ultimo_sinal
        FROM monitoramento_presenca
        WHERE ultimo_sinal >= (NOW() - INTERVAL 5 MINUTE)
        ORDER BY ultimo_sinal DESC
    ")->fetchAll();

    $hoje = $pdo->query("
        SELECT
            SUM(tipo_evento = 'login') AS logins_hoje,
            SUM(tipo_evento = 'clique_direito') AS clique_direito_hoje,
            SUM(tipo_evento = 'devtools') AS devtools_hoje,
            COUNT(DISTINCT usuario_nome) AS usuarios_ativos_hoje
        FROM monitoramento_eventos
        WHERE DATE(criado_em) = CURDATE()
    ")->fetch();

    echo json_encode([
        'usuarios' => $usuarios,
        'paginas_top' => $paginasTop,
        'eventos_recentes' => $recentes,
        'online_agora' => $onlineAgora,
        'hoje' => $hoje
    ]);
    exit;
}

http_response_code(404);
echo json_encode(['error' => 'Rota não encontrada.']);
