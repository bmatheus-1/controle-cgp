<?php
// ============================================================
// 🏭 API PROXY - MINHA EMPRESA CGP (VERSÃO COMPLETA COM ARQUIVADAS)
// ============================================================
// ESTE É UM PROXY QUE PERMITE ACESSO EXTERNO
// TODAS AS ROTAS DO API.PHP ORIGINAL ESTÃO AQUI
// ============================================================

// 🔥 HEADERS CORS PARA PERMITIR ACESSO EXTERNO
header('Content-Type: application/json');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, POST, PUT, DELETE, PATCH, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization, X-Usuario, X-Requested-With');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit();
}

// ============================================================
// 📋 FUNÇÕES AUXILIARES
// ============================================================

function getUsuarioAtual() {
    return strtoupper(trim(!empty($_SERVER['HTTP_X_USUARIO']) ? $_SERVER['HTTP_X_USUARIO'] : 'SISTEMA'));
}

// ============================================================
// 🔐 SESSAO / TOKEN (adicionado — antes NADA aqui verificava
// login nem cargo; qualquer requisicao era aceita como valida)
// ============================================================

// Chave usada para assinar o token. So existe aqui no servidor,
// nunca e enviada ao navegador. Se algum dia vazar, gere outra.
require_once __DIR__ . '/config.php'; // CGP_TOKEN_SECRET fica no config.php
require_once __DIR__ . '/auth.php';
porteiro(['POST login'], ['#^POST config_menus#', '#^POST reconstruir_historico#', '#^DELETE remover_erros_ranking#'], true);
define('CGP_TOKEN_VALIDADE_SEG', 12 * 3600); // 12 horas

// Chama isso no login bem-sucedido pra gerar o token que o
// navegador vai guardar e reenviar nas proximas chamadas.
function cgp_emitirToken(array $user): string {
    $payload = base64_encode(json_encode([
        'uid'  => (int) $user['id'],
        'nome' => $user['nome'],
        'role' => $user['role'] ?: 'user',
        'exp'  => time() + CGP_TOKEN_VALIDADE_SEG,
    ]));
    $assinatura = hash_hmac('sha256', $payload, CGP_TOKEN_SECRET);
    return $payload . '.' . $assinatura;
}

// Le o header "Authorization: Bearer <token>", confere a
// assinatura e a validade. Devolve null se nao houver sessao
// valida — NUNCA confia em nada que o cliente mande sem isso.
function cgp_usuarioDoToken(): ?array {
    $headers = getallheaders();
    $auth = $headers['Authorization'] ?? $headers['authorization'] ?? '';
    if (!preg_match('/^Bearer\s+(.+)$/i', trim($auth), $m)) return null;

    $partes = explode('.', $m[1]);
    if (count($partes) !== 2) return null;
    $payload = $partes[0];
    $assinatura = $partes[1];

    $esperada = hash_hmac('sha256', $payload, CGP_TOKEN_SECRET);
    if (!hash_equals($esperada, $assinatura)) return null; // token forjado/adulterado

    $dados = json_decode(base64_decode($payload), true);
    if (!$dados || !isset($dados['exp']) || $dados['exp'] < time()) return null; // expirado

    return $dados;
}

// Bloqueia a rota se nao houver sessao valida. Chame no INICIO
// do bloco da rota que voce quer proteger.
function cgp_exigirLogin(): array {
    $u = cgp_usuarioDoToken();
    if (!$u) {
        http_response_code(401);
        echo json_encode(['success' => false, 'error' => 'Sessão inválida ou expirada. Faça login novamente.']);
        exit();
    }
    return $u;
}

// Mesma coisa, mas exige role = admin.
function cgp_exigirAdmin(): array {
    $u = cgp_exigirLogin();
    if ($u['role'] !== 'admin') {
        http_response_code(403);
        echo json_encode(['success' => false, 'error' => 'Apenas administradores podem fazer isso.']);
        exit();
    }
    return $u;
}

// Para exibição no frontend (formato BR)
function getCurrentDateTimeBR() {
    return date('d/m/Y H:i:s');
}

// Para gravação no banco (formato ISO)
function getCurrentDateTimeISO() {
    return date('Y-m-d H:i:s');
}

function getCurrentTimestamp() {
    return date('Y-m-d H:i:s');
}

function getCurrentDate() {
    return date('Y-m-d');
}

function debugLog($mensagem) {
    error_log("[API] " . $mensagem);
}

// ============================================================
// 🔐 CONEXÃO COM O MYSQL (LOCAWEB)
// ============================================================
require_once __DIR__ . '/config.php';

$host = CGP_DB_HOST;
$port = CGP_DB_PORT;
$dbname = CGP_DB_NAME;
$user = CGP_DB_USER;
$password = CGP_DB_PASS;

try {
    $pdo = new PDO("mysql:host=$host;port=$port;dbname=$dbname;charset=utf8mb4", $user, $password, [PDO::MYSQL_ATTR_INIT_COMMAND => "SET SESSION sql_mode='NO_ENGINE_SUBSTITUTION', time_zone='-03:00'"]);
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
    $pdo->setAttribute(PDO::ATTR_EMULATE_PREPARES, false);
} catch (PDOException $e) {
    http_response_code(500);
    echo json_encode(['error' => 'Erro de conexão com o banco.']);
    exit();
}

// ============================================================
// 📋 ROTAS DA API
// ============================================================

$method = $_SERVER['REQUEST_METHOD'];
$path = $_GET['route'] ?? $_GET['rota'] ?? $_POST['route'] ?? $_POST['rota'] ?? 'home';

debugLog("=== NOVA REQUISIÇÃO ===");
debugLog("Method: " . $method);
debugLog("Path: " . $path);
debugLog("GET: " . print_r($_GET, true));

// ============================================================
// 👤 ROTA: GET /usuarios
// ============================================================

if ($method === 'GET' && ($path === 'usuarios' || $path === 'usuarios/')) {
    try {
        $stmt = $pdo->query("SELECT id, nome, email, role, ativo FROM usuarios_sistema WHERE ativo = 1 ORDER BY nome");
        $data = $stmt->fetchAll();
        echo json_encode($data);
    } catch (Exception $e) {
        echo json_encode([]);
    }
    exit();
}

// ============================================================
// 👤 ROTA: GET /usuarios/:nome
// ============================================================

if ($method === 'GET' && preg_match('/^usuarios\/(.+)$/', $path, $matches)) {
    try {
        $nome = urldecode($matches[1]);
        $stmt = $pdo->prepare("SELECT id, nome, email, role, ativo FROM usuarios_sistema WHERE nome = ?");
        $stmt->execute([$nome]);
        $data = $stmt->fetch();
        
        echo json_encode($data ?: null);
    } catch (Exception $e) {
        echo json_encode(null);
    }
    exit();
}

// ============================================================
// 👤 ROTA: GET /permissoes
// ============================================================

if ($method === 'GET' && $path === 'permissoes') {
    try {
        $usuario_id = $_GET['usuario_id'] ?? 0;
        
        if (!$usuario_id) {
            echo json_encode([]);
            exit();
        }
        
        $stmt = $pdo->prepare("SELECT modulo, ativo, nivel_permissao FROM permissoes_usuarios WHERE usuario_id = ?");
        $stmt->execute([$usuario_id]);
        $data = $stmt->fetchAll();
        
        $result = [];
        foreach ($data as $row) {
            $result[] = [
                'modulo' => $row['modulo'],
                'ativo' => (bool) $row['ativo'],
                'nivel_permissao' => $row['nivel_permissao'] ?? 'view'
            ];
        }
        
        echo json_encode($result);
    } catch (Exception $e) {
        echo json_encode([]);
    }
    exit();
}

// ============================================================
// 👤 ROTA: GET /permissoes/:usuario_id
// ============================================================

if ($method === 'GET' && preg_match('/^permissoes\/(\d+)$/', $path, $matches)) {
    try {
        $usuario_id = $matches[1];
        $stmt = $pdo->prepare("SELECT modulo, ativo, nivel_permissao FROM permissoes_usuarios WHERE usuario_id = ?");
        $stmt->execute([$usuario_id]);
        $data = $stmt->fetchAll();
        
        echo json_encode($data);
    } catch (Exception $e) {
        echo json_encode([]);
    }
    exit();
}

// ============================================================
// 👤 ROTA: POST /login
// ============================================================

if ($method === 'POST' && $path === 'login') {
    try {
        $input = json_decode(file_get_contents('php://input'), true);
        if (!$input || !isset($input['usuario']) || !isset($input['senha'])) {
            http_response_code(400);
            echo json_encode(['error' => 'Usuário e senha são obrigatórios']);
            exit();
        }
        
        porteiro_limite_login($pdo);
        $usuario = strtoupper(trim($input['usuario']));
        $senha = $input['senha'];
        
        $stmt = $pdo->prepare("SELECT id, nome, email, senha_hash, role, ativo FROM usuarios_sistema WHERE nome = ? AND ativo = 1");
        $stmt->execute([$usuario]);
        $user = $stmt->fetch();
        
        if (!$user) {
            http_response_code(401);
            porteiro_falha_login($pdo);
            echo json_encode(['error' => 'Usuário ou senha incorretos']);
            exit();
        }
        
        $senhaValida = false;
        if (password_verify($senha, $user['senha_hash'])) {
            $senhaValida = true;
        } elseif (strlen($user['senha_hash']) === 32 && hash_equals($user['senha_hash'], md5($senha))) {
            // NOVO: formato usado pelo login.html/login.js (MD5 puro, sem salt).
            // Sem este ramo, esta rota rejeitava toda conta ainda nesse formato.
            $senhaValida = true;
            $hash = password_hash($senha, PASSWORD_DEFAULT);
            $stmt = $pdo->prepare("UPDATE usuarios_sistema SET senha_hash = ? WHERE id = ?");
            $stmt->execute([$hash, $user['id']]);
        } elseif (!preg_match('/^([a-f0-9]{32}$|\$)/i', $user['senha_hash']) && hash_equals($user['senha_hash'], $senha)) {
            $senhaValida = true;
            $hash = password_hash($senha, PASSWORD_DEFAULT);
            $stmt = $pdo->prepare("UPDATE usuarios_sistema SET senha_hash = ? WHERE id = ?");
            $stmt->execute([$hash, $user['id']]);
        }
        
        if (!$senhaValida) {
            http_response_code(401);
            porteiro_falha_login($pdo);
            echo json_encode(['error' => 'Usuário ou senha incorretos']);
            exit();
        }
        
        unset($user['senha_hash']);
        $user['token'] = cgp_emitirToken($user); // NOVO: sessao real, assinada pelo servidor
        echo json_encode($user);
    } catch (Exception $e) {
        http_response_code(500);
        echo json_encode(['error' => $e->getMessage()]);
    }
    exit();
}

// ============================================================
// 🔍 ROTA: GET /tarefas (APENAS ATIVAS - EXCLUI ARQUIVADAS)
// ============================================================

if ($method === 'GET' && $path === 'tarefas') {
    try {
        $usuario = $_GET['usuario'] ?? 'TODOS';
        $status = $_GET['status'] ?? null;
        $buscar = $_GET['buscar'] ?? null;
        $data_conclusao = isset($_GET['data_conclusao']) ? $_GET['data_conclusao'] : null;
        
        // 🔥 EXCLUI TAREFAS ARQUIVADAS (status = 'Arquivado')
        $query = "SELECT * FROM tarefas WHERE status != 'Arquivado'";
        $params = [];
        
        if ($usuario && $usuario !== 'TODOS' && $usuario !== 'all') {
            $query .= " AND owner = ?";
            $params[] = $usuario;
        }
        
        if ($status && $status !== 'all' && $status !== 'todos') {
            $query .= " AND status = ?";
            $params[] = $status;
        }
        
        if ($data_conclusao) {
            $query .= " AND DATE(data_conclusao) = ?";
            $params[] = $data_conclusao;
        }
        
        if ($buscar) {
            $query .= " AND (titulo LIKE ? OR id_pedido LIKE ? OR nome_cliente LIKE ? OR descricao LIKE ? OR solicitante LIKE ?)";
            $search = "%$buscar%";
            $params[] = $search;
            $params[] = $search;
            $params[] = $search;
            $params[] = $search;
            $params[] = $search;
        }
        
        $query .= " ORDER BY id DESC";
        
        $stmt = $pdo->prepare($query);
        $stmt->execute($params);
        $data = $stmt->fetchAll();
        
        foreach ($data as &$row) {
            if (isset($row['reminder_triggered'])) {
                $row['reminder_triggered'] = (bool) $row['reminder_triggered'];
            }
            if (isset($row['transferencia_confirmada'])) {
                $row['transferencia_confirmada'] = (bool) $row['transferencia_confirmada'];
            }
        }
        
        echo json_encode($data);
    } catch (Exception $e) {
        echo json_encode([]);
    }
    exit();
}

// ============================================================
// 🔍 ROTA: GET /tarefas_arquivadas (NOVA - BUSCA ARQUIVADAS)
// ============================================================

if ($method === 'GET' && $path === 'tarefas_arquivadas') {
    try {
        $usuario = $_GET['usuario'] ?? null;
        $buscar = $_GET['buscar'] ?? null;
        
        $sql = "SELECT * FROM tarefas_arquivadas WHERE 1=1";
        $params = [];
        
        if ($usuario && $usuario !== 'TODOS' && $usuario !== 'all') {
            $sql .= " AND owner = ?";
            $params[] = $usuario;
        }
        
        if ($buscar) {
            $sql .= " AND (titulo LIKE ? OR id_pedido LIKE ? OR nome_cliente LIKE ? OR descricao LIKE ? OR solicitante LIKE ?)";
            $like = "%$buscar%";
            $params[] = $like;
            $params[] = $like;
            $params[] = $like;
            $params[] = $like;
            $params[] = $like;
        }
        
        $sql .= " ORDER BY data_arquivamento DESC";
        
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $data = $stmt->fetchAll();
        
        foreach ($data as &$row) {
            if (isset($row['reminder_triggered'])) {
                $row['reminder_triggered'] = (bool) $row['reminder_triggered'];
            }
            if (isset($row['transferencia_confirmada'])) {
                $row['transferencia_confirmada'] = (bool) $row['transferencia_confirmada'];
            }
        }
        
        echo json_encode($data);
    } catch (Exception $e) {
        echo json_encode([]);
    }
    exit();
}

// ============================================================
// 🔍 ROTA: GET /tarefas/:id
// ============================================================

if ($method === 'GET' && preg_match('/^tarefas\/(\d+)$/', $path, $matches)) {
    try {
        $id = $matches[1];
        $stmt = $pdo->prepare("SELECT * FROM tarefas WHERE id = ?");
        $stmt->execute([$id]);
        $data = $stmt->fetch();
        
        if ($data) {
            if (isset($data['reminder_triggered'])) {
                $data['reminder_triggered'] = (bool) $data['reminder_triggered'];
            }
            if (isset($data['transferencia_confirmada'])) {
                $data['transferencia_confirmada'] = (bool) $data['transferencia_confirmada'];
            }
        }
        
        echo json_encode($data ?: null);
    } catch (Exception $e) {
        echo json_encode(null);
    }
    exit();
}

// ============================================================
// 🔍 ROTA: GET /tarefas_arquivadas/:id (NOVA)
// ============================================================

if ($method === 'GET' && preg_match('/^tarefas_arquivadas\/(\d+)$/', $path, $matches)) {
    try {
        $id = $matches[1];
        $stmt = $pdo->prepare("SELECT * FROM tarefas_arquivadas WHERE id = ?");
        $stmt->execute([$id]);
        $data = $stmt->fetch();
        
        if ($data) {
            if (isset($data['reminder_triggered'])) {
                $data['reminder_triggered'] = (bool) $data['reminder_triggered'];
            }
            if (isset($data['transferencia_confirmada'])) {
                $data['transferencia_confirmada'] = (bool) $data['transferencia_confirmada'];
            }
        }
        
        echo json_encode($data ?: null);
    } catch (Exception $e) {
        echo json_encode(null);
    }
    exit();
}

// ============================================================
// 📝 ROTA: POST /tarefas
// ============================================================

if ($method === 'POST' && $path === 'tarefas') {
    try {
        $input = json_decode(file_get_contents('php://input'), true);
        if (!$input) {
            http_response_code(400);
            echo json_encode(['error' => 'Dados inválidos']);
            exit();
        }
        
        $now = new DateTime();
        $created_at = $now->format('Y-m-d');
        $created_time = $now->format('H:i:s');
        $created_full = $now->format('d/m/Y H:i:s');
        
        $query = "INSERT INTO tarefas (
            titulo, descricao, solicitante, tags, prioridade, status,
            owner, responsavel, tipo_tarefa, id_pedido, nome_cliente,
            created_at, created_time, created_full, last_movement_full,
            data_pedido, reminder, pendencia_origem_id, tipo_pendencia_original,
            transferida_de, transferida_em
        ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)";
        
        $stmt = $pdo->prepare($query);
        $stmt->execute([
            $input['titulo'] ?? null,
            $input['descricao'] ?? '',
            $input['solicitante'] ?? '',
            $input['tags'] ?? '',
            $input['prioridade'] ?? 'Médio',
            $input['status'] ?? 'Não iniciado',
            $input['owner'] ?? 'ADMIN',
            $input['responsavel'] ?? '',
            $input['tipo_tarefa'] ?? 'pessoal',
            $input['id_pedido'] ?? null,
            $input['nome_cliente'] ?? null,
            $created_at,
            $created_time,
            $created_full,
            $created_full,
            $input['data_pedido'] ?? null,
            $input['reminder'] ?? null,
            $input['pendencia_origem_id'] ?? null,
            $input['tipo_pendencia_original'] ?? null,
            $input['transferida_de'] ?? null,
            $input['transferida_em'] ?? null
        ]);
        
        $id = $pdo->lastInsertId();
        
        $stmt = $pdo->prepare("SELECT * FROM tarefas WHERE id = ?");
        $stmt->execute([$id]);
        $data = $stmt->fetch();
        
        if ($data && isset($data['reminder_triggered'])) {
            $data['reminder_triggered'] = (bool) $data['reminder_triggered'];
        }
        
        echo json_encode($data);
    } catch (Exception $e) {
        http_response_code(500);
        echo json_encode(['error' => $e->getMessage()]);
    }
    exit();
}

// ============================================================
// ✏️ ROTA: PUT /tarefas/:id
// ============================================================

if ($method === 'PUT' && preg_match('/^tarefas\/(\d+)$/', $path, $matches)) {
    try {
        $id = $matches[1];
        $input = json_decode(file_get_contents('php://input'), true);
        if (!$input) {
            http_response_code(400);
            echo json_encode(['error' => 'Dados inválidos']);
            exit();
        }
        
        $now = getCurrentDateTimeBR();

        // 🔔 reminder_triggered não estava aqui — por isso, ao trocar o
        // lembrete de uma tarefa já "disparada", o front mandava
        // reminder_triggered:false mas essa UPDATE simplesmente ignorava o
        // campo. A tela mostrava certo na hora (estado local otimista), mas
        // o banco continuava com o valor antigo, e voltava a aparecer
        // "disparado" no próximo refresh/carregamento. COALESCE mantém o
        // valor atual quando o campo não é enviado (edições que não mexem
        // no lembrete não devem resetar isso à toa).
        $reminderTriggeredParam = array_key_exists('reminder_triggered', $input)
            ? ($input['reminder_triggered'] ? 1 : 0)
            : null;

        $query = "UPDATE tarefas SET
            titulo = ?, descricao = ?, solicitante = ?,
            tags = ?, prioridade = ?, status = ?,
            responsavel = ?, id_pedido = ?, nome_cliente = ?,
            data_pedido = ?, reminder = ?,
            reminder_triggered = COALESCE(?, reminder_triggered),
            last_movement_full = ?
        WHERE id = ?";

        $stmt = $pdo->prepare($query);
        $stmt->execute([
            $input['titulo'] ?? null,
            $input['descricao'] ?? '',
            $input['solicitante'] ?? '',
            $input['tags'] ?? '',
            $input['prioridade'] ?? 'Médio',
            $input['status'] ?? 'Não iniciado',
            $input['responsavel'] ?? '',
            $input['id_pedido'] ?? null,
            $input['nome_cliente'] ?? null,
            $input['data_pedido'] ?? null,
            $input['reminder'] ?? null,
            $reminderTriggeredParam,
            $now,
            $id
        ]);
        
        $stmt = $pdo->prepare("SELECT * FROM tarefas WHERE id = ?");
        $stmt->execute([$id]);
        $data = $stmt->fetch();
        
        if ($data && isset($data['reminder_triggered'])) {
            $data['reminder_triggered'] = (bool) $data['reminder_triggered'];
        }
        
        echo json_encode($data);
    } catch (Exception $e) {
        http_response_code(500);
        echo json_encode(['error' => $e->getMessage()]);
    }
    exit();
}

// ============================================================
// 🗑️ ROTA: DELETE /tarefas/:id
// ============================================================

if ($method === 'DELETE' && preg_match('/^tarefas\/(\d+)$/', $path, $matches)) {
    try {
        $id = $matches[1];
        $stmt = $pdo->prepare("DELETE FROM tarefas WHERE id = ?");
        $stmt->execute([$id]);
        
        echo json_encode(['success' => true]);
    } catch (Exception $e) {
        http_response_code(500);
        echo json_encode(['error' => $e->getMessage()]);
    }
    exit();
}

// ============================================================
// 🔄 ROTA: PATCH /tarefas/:id
// ============================================================

if ($method === 'PATCH' && preg_match('/^tarefas\/(\d+)$/', $path, $matches)) {
    try {
        $id = $matches[1];
        $input = json_decode(file_get_contents('php://input'), true);
        if (!$input || empty($input)) {
            http_response_code(400);
            echo json_encode(['error' => 'Dados inválidos']);
            exit();
        }

        $setParts = [];
        $params = [];

        $camposPermitidos = [
            'status', 'reminder_triggered', 'last_movement_full', 'data_conclusao', 'data_arquivamento',
            'responsavel', 'id_pedido', 'nome_cliente', 'titulo', 'descricao',
            'solicitante', 'tags', 'prioridade', 'data_pedido', 'reminder',
            'alarme_recorrente', 'alarme_recorrente_ultimo', 'transferencia_confirmada'
        ];

        foreach ($input as $campo => $valor) {
            if (!in_array($campo, $camposPermitidos)) continue;
            $setParts[] = "$campo = ?";
            $params[] = $valor;
        }

        if (empty($setParts)) {
            http_response_code(400);
            echo json_encode(['error' => 'Nenhum campo válido para atualizar']);
            exit();
        }

        $params[] = $id;
        $query = "UPDATE tarefas SET " . implode(', ', $setParts) . " WHERE id = ?";

        $stmt = $pdo->prepare($query);
        $stmt->execute($params);

        $stmt = $pdo->prepare("SELECT * FROM tarefas WHERE id = ?");
        $stmt->execute([$id]);
        $data = $stmt->fetch();

        if ($data && isset($data['reminder_triggered'])) {
            $data['reminder_triggered'] = (bool) $data['reminder_triggered'];
        }

        echo json_encode($data);
    } catch (Exception $e) {
        http_response_code(500);
        echo json_encode(['error' => $e->getMessage()]);
    }
    exit();
}

// ============================================================
// 🔄 ROTA: PATCH /tarefas/:id/mover
// ============================================================

if ($method === 'PATCH' && preg_match('/^tarefas\/(\d+)\/mover$/', $path, $matches)) {
    try {
        $id = $matches[1];
        
        $rawInput = file_get_contents('php://input');
        $input = json_decode($rawInput, true);
        
        $status = null;
        if ($input && isset($input['status'])) {
            $status = $input['status'];
        } elseif (isset($_GET['status'])) {
            $status = $_GET['status'];
        } elseif (isset($_POST['status'])) {
            $status = $_POST['status'];
        }
        
        if (!$status) {
            http_response_code(400);
            echo json_encode([
                'error' => 'Status é obrigatório',
                'received' => $rawInput,
                'decoded' => $input
            ]);
            exit();
        }
        
        $stmt = $pdo->prepare("SELECT id FROM tarefas WHERE id = ?");
        $stmt->execute([$id]);
        if (!$stmt->fetch()) {
            http_response_code(404);
            echo json_encode(['error' => 'Tarefa não encontrada']);
            exit();
        }
        
        $now = getCurrentDateTimeBR();
        $stmt = $pdo->prepare("UPDATE tarefas SET status = ?, last_movement_full = ? WHERE id = ?");
        $stmt->execute([$status, $now, $id]);
        
        $stmt = $pdo->prepare("SELECT * FROM tarefas WHERE id = ?");
        $stmt->execute([$id]);
        $data = $stmt->fetch();
        
        if ($data && isset($data['reminder_triggered'])) {
            $data['reminder_triggered'] = (bool) $data['reminder_triggered'];
        }
        
        echo json_encode($data);
        
    } catch (Exception $e) {
        http_response_code(500);
        echo json_encode(['error' => $e->getMessage()]);
    }
    exit();
}

// ============================================================
// 📦 ROTA: POST /tarefas/:id/arquivar (NOVA - ARQUIVAR TAREFA)
// ============================================================

if ($method === 'POST' && preg_match('/^tarefas\/(\d+)\/arquivar$/', $path, $matches)) {
    try {
        $id = $matches[1];
        
        // Buscar a tarefa ativa
        $stmt = $pdo->prepare("SELECT * FROM tarefas WHERE id = ?");
        $stmt->execute([$id]);
        $tarefa = $stmt->fetch(PDO::FETCH_ASSOC);
        
        if (!$tarefa) {
            http_response_code(404);
            echo json_encode(['error' => 'Tarefa não encontrada']);
            exit();
        }
        
        // Se já está arquivada, não faz nada
        if ($tarefa['status'] === 'Arquivado') {
            http_response_code(400);
            echo json_encode(['error' => 'Tarefa já está arquivada']);
            exit();
        }
        
        // Inserir na tabela de arquivadas
        $stmt = $pdo->prepare("
            INSERT INTO tarefas_arquivadas (
                tipo_tarefa, titulo, id_pedido, nome_cliente, descricao, solicitante,
                responsavel, tags, prioridade, status, reminder, reminder_triggered,
                owner, transferida_de, transferida_em, created_at, created_time,
                created_full, last_movement_full, data_conclusao, data_arquivamento,
                data_pedido, pendencia_origem_id, tipo_pendencia_original,
                transferencia_confirmada, data_recebimento,
                arquivado_por, data_arquivamento_full
            ) VALUES (
                :tipo_tarefa, :titulo, :id_pedido, :nome_cliente, :descricao, :solicitante,
                :responsavel, :tags, :prioridade, :status, :reminder, :reminder_triggered,
                :owner, :transferida_de, :transferida_em, :created_at, :created_time,
                :created_full, :last_movement_full, :data_conclusao, :data_arquivamento,
                :data_pedido, :pendencia_origem_id, :tipo_pendencia_original,
                :transferencia_confirmada, :data_recebimento,
                :arquivado_por, :data_arquivamento_full
            )
        ");
        
        $dataArquivamento = date('Y-m-d H:i:s');
        $usuario = $_SERVER['HTTP_X_USUARIO'] ?? $_GET['usuario'] ?? 'SISTEMA';
        $dataArquivamentoFull = date('d/m/Y H:i:s');
        
        $stmt->execute([
            ':tipo_tarefa' => $tarefa['tipo_tarefa'],
            ':titulo' => $tarefa['titulo'],
            ':id_pedido' => $tarefa['id_pedido'],
            ':nome_cliente' => $tarefa['nome_cliente'],
            ':descricao' => $tarefa['descricao'],
            ':solicitante' => $tarefa['solicitante'],
            ':responsavel' => $tarefa['responsavel'],
            ':tags' => $tarefa['tags'],
            ':prioridade' => $tarefa['prioridade'],
            ':status' => 'Arquivado',
            ':reminder' => $tarefa['reminder'],
            ':reminder_triggered' => $tarefa['reminder_triggered'],
            ':owner' => $tarefa['owner'],
            ':transferida_de' => $tarefa['transferida_de'],
            ':transferida_em' => $tarefa['transferida_em'],
            ':created_at' => $tarefa['created_at'],
            ':created_time' => $tarefa['created_time'],
            ':created_full' => $tarefa['created_full'],
            ':last_movement_full' => $tarefa['last_movement_full'],
            ':data_conclusao' => $tarefa['data_conclusao'],
            ':data_arquivamento' => $dataArquivamento,
            ':data_pedido' => $tarefa['data_pedido'],
            ':pendencia_origem_id' => $tarefa['pendencia_origem_id'],
            ':tipo_pendencia_original' => $tarefa['tipo_pendencia_original'],
            ':transferencia_confirmada' => $tarefa['transferencia_confirmada'],
            ':data_recebimento' => $tarefa['data_recebimento'],
            ':arquivado_por' => $usuario,
            ':data_arquivamento_full' => $dataArquivamentoFull
        ]);
        
        // Remover da tabela ativa
        $stmt = $pdo->prepare("DELETE FROM tarefas WHERE id = ?");
        $stmt->execute([$id]);
        
        echo json_encode([
            'success' => true, 
            'message' => 'Tarefa arquivada com sucesso',
            'data_arquivamento' => $dataArquivamentoFull,
            'arquivado_por' => $usuario
        ]);
        exit();
        
    } catch (Exception $e) {
        http_response_code(500);
        echo json_encode(['error' => $e->getMessage()]);
    }
    exit();
}

// ============================================================
// 🔄 ROTA: POST /tarefas_arquivadas/:id/restaurar (NOVA - RESTAURAR TAREFA)
// ============================================================

if ($method === 'POST' && preg_match('/^tarefas_arquivadas\/(\d+)\/restaurar$/', $path, $matches)) {
    try {
        $id = $matches[1];
        
        // Buscar a tarefa arquivada
        $stmt = $pdo->prepare("SELECT * FROM tarefas_arquivadas WHERE id = ?");
        $stmt->execute([$id]);
        $tarefa = $stmt->fetch(PDO::FETCH_ASSOC);
        
        if (!$tarefa) {
            http_response_code(404);
            echo json_encode(['error' => 'Tarefa não encontrada']);
            exit();
        }
        
        // Inserir de volta na tabela ativa
        $stmt = $pdo->prepare("
            INSERT INTO tarefas (
                tipo_tarefa, titulo, id_pedido, nome_cliente, descricao, solicitante,
                responsavel, tags, prioridade, status, reminder, reminder_triggered,
                owner, transferida_de, transferida_em, created_at, created_time,
                created_full, last_movement_full, data_conclusao, data_arquivamento,
                data_pedido, pendencia_origem_id, tipo_pendencia_original,
                transferencia_confirmada, data_recebimento
            ) VALUES (
                :tipo_tarefa, :titulo, :id_pedido, :nome_cliente, :descricao, :solicitante,
                :responsavel, :tags, :prioridade, 'Não iniciado', :reminder, :reminder_triggered,
                :owner, :transferida_de, :transferida_em, :created_at, :created_time,
                :created_full, :last_movement_full, :data_conclusao, :data_arquivamento,
                :data_pedido, :pendencia_origem_id, :tipo_pendencia_original,
                :transferencia_confirmada, :data_recebimento
            )
        ");
        
        $stmt->execute([
            ':tipo_tarefa' => $tarefa['tipo_tarefa'],
            ':titulo' => $tarefa['titulo'],
            ':id_pedido' => $tarefa['id_pedido'],
            ':nome_cliente' => $tarefa['nome_cliente'],
            ':descricao' => $tarefa['descricao'],
            ':solicitante' => $tarefa['solicitante'],
            ':responsavel' => $tarefa['responsavel'],
            ':tags' => $tarefa['tags'],
            ':prioridade' => $tarefa['prioridade'],
            ':reminder' => $tarefa['reminder'],
            ':reminder_triggered' => $tarefa['reminder_triggered'],
            ':owner' => $tarefa['owner'],
            ':transferida_de' => $tarefa['transferida_de'],
            ':transferida_em' => $tarefa['transferida_em'],
            ':created_at' => $tarefa['created_at'],
            ':created_time' => $tarefa['created_time'],
            ':created_full' => $tarefa['created_full'],
            ':last_movement_full' => $tarefa['last_movement_full'],
            ':data_conclusao' => $tarefa['data_conclusao'],
            ':data_arquivamento' => $tarefa['data_arquivamento'],
            ':data_pedido' => $tarefa['data_pedido'],
            ':pendencia_origem_id' => $tarefa['pendencia_origem_id'],
            ':tipo_pendencia_original' => $tarefa['tipo_pendencia_original'],
            ':transferencia_confirmada' => $tarefa['transferencia_confirmada'],
            ':data_recebimento' => $tarefa['data_recebimento']
        ]);
        
        $novaId = $pdo->lastInsertId();
        
        // Remover da tabela arquivada
        $stmt = $pdo->prepare("DELETE FROM tarefas_arquivadas WHERE id = ?");
        $stmt->execute([$id]);
        
        // Buscar a tarefa restaurada
        $stmt = $pdo->prepare("SELECT * FROM tarefas WHERE id = ?");
        $stmt->execute([$novaId]);
        $data = $stmt->fetch();
        
        if ($data && isset($data['reminder_triggered'])) {
            $data['reminder_triggered'] = (bool) $data['reminder_triggered'];
        }
        
        echo json_encode([
            'success' => true, 
            'message' => 'Tarefa restaurada com sucesso',
            'id' => $novaId,
            'data' => $data
        ]);
        exit();
        
    } catch (Exception $e) {
        http_response_code(500);
        echo json_encode(['error' => $e->getMessage()]);
    }
    exit();
}

// ============================================================
// 📋 ROTA: GET /feed/:id
// ============================================================

if ($method === 'GET' && preg_match('/^feed\/(\d+)$/', $path, $matches)) {
    try {
        $tarefa_id = $matches[1];
        $stmt = $pdo->prepare("SELECT * FROM feed_tarefas WHERE tarefa_id = ? ORDER BY data_iso ASC");
        $stmt->execute([$tarefa_id]);
        $data = $stmt->fetchAll();
        
        echo json_encode($data);
    } catch (Exception $e) {
        echo json_encode([]);
    }
    exit();
}

// ============================================================
// 📝 ROTA: POST /feed
// ============================================================

if ($method === 'POST' && $path === 'feed') {
    try {
        $input = json_decode(file_get_contents('php://input'), true);
        if (!$input) {
            http_response_code(400);
            echo json_encode(['error' => 'Dados inválidos']);
            exit();
        }
        
        $now = new DateTime();
        $data_hora = $now->format('d/m/Y H:i:s');
        $data_iso = $now->format('Y-m-d H:i:s');
        
        $query = "INSERT INTO feed_tarefas (tarefa_id, mensagem, usuario, data_hora, data_iso)
                  VALUES (?, ?, ?, ?, ?)";
        
        $stmt = $pdo->prepare($query);
        $stmt->execute([
            $input['tarefa_id'],
            $input['mensagem'],
            $input['usuario'] ?? 'SISTEMA',
            $data_hora,
            $data_iso
        ]);
        
        $id = $pdo->lastInsertId();
        
        $stmt = $pdo->prepare("SELECT * FROM feed_tarefas WHERE id = ?");
        $stmt->execute([$id]);
        $data = $stmt->fetch();
        
        echo json_encode($data);
    } catch (Exception $e) {
        http_response_code(500);
        echo json_encode(['error' => $e->getMessage()]);
    }
    exit();
}

// ============================================================
// 📋 ROTA: GET /feed_tarefas/:tarefa_id
// ============================================================

if ($method === 'GET' && preg_match('/^feed_tarefas\/(\d+)$/', $path, $matches)) {
    try {
        $tarefa_id = $matches[1];
        $stmt = $pdo->prepare("SELECT * FROM feed_tarefas WHERE tarefa_id = ? ORDER BY data_iso ASC");
        $stmt->execute([$tarefa_id]);
        $data = $stmt->fetchAll();
        
        echo json_encode($data);
    } catch (Exception $e) {
        echo json_encode([]);
    }
    exit();
}

// ============================================================
// 📋 ROTA: GET /feed_tarefas_completo/:tarefa_id
// ============================================================

if ($method === 'GET' && preg_match('/^feed_tarefas_completo\/(\d+)$/', $path, $matches)) {
    try {
        $tarefa_id = $matches[1];
        
        $stmt = $pdo->prepare("SELECT id, titulo, status, owner FROM tarefas WHERE id = ?");
        $stmt->execute([$tarefa_id]);
        $tarefa = $stmt->fetch();
        
        if (!$tarefa) {
            http_response_code(404);
            echo json_encode(['error' => 'Tarefa não encontrada']);
            exit();
        }
        
        $stmt = $pdo->prepare("SELECT * FROM feed_tarefas WHERE tarefa_id = ? ORDER BY data_iso ASC");
        $stmt->execute([$tarefa_id]);
        $feed = $stmt->fetchAll();
        
        echo json_encode([
            'tarefa' => $tarefa,
            'feed' => $feed,
            'total' => count($feed)
        ]);
    } catch (Exception $e) {
        http_response_code(500);
        echo json_encode(['error' => $e->getMessage()]);
    }
    exit();
}

// ============================================================
// 📋 ROTA: GET /historico_tarefas_completo/:tarefa_id
// ============================================================

if ($method === 'GET' && preg_match('/^historico_tarefas_completo\/(\d+)$/', $path, $matches)) {
    try {
        $tarefa_id = $matches[1];
        
        $stmt = $pdo->prepare("SELECT id, titulo, status, owner FROM tarefas WHERE id = ?");
        $stmt->execute([$tarefa_id]);
        $tarefa = $stmt->fetch();
        
        if (!$tarefa) {
            http_response_code(404);
            echo json_encode(['error' => 'Tarefa não encontrada']);
            exit();
        }
        
        $stmt = $pdo->prepare("SELECT * FROM historico_tarefas WHERE tarefa_id = ? ORDER BY data_iso DESC");
        $stmt->execute([$tarefa_id]);
        $historico = $stmt->fetchAll();
        
        echo json_encode([
            'tarefa' => $tarefa,
            'historico' => $historico,
            'total' => count($historico)
        ]);
    } catch (Exception $e) {
        http_response_code(500);
        echo json_encode(['error' => $e->getMessage()]);
    }
    exit();
}

// ============================================================
// 📝 ROTA: POST /feed_tarefas
// ============================================================

if ($method === 'POST' && $path === 'feed_tarefas') {
    try {
        $input = json_decode(file_get_contents('php://input'), true);
        if (!$input) {
            http_response_code(400);
            echo json_encode(['error' => 'Dados inválidos']);
            exit();
        }
        
        $now = new DateTime();
        $data_hora = $now->format('d/m/Y H:i:s');
        $data_iso = $now->format('Y-m-d H:i:s');
        
        $query = "INSERT INTO feed_tarefas (tarefa_id, mensagem, usuario, data_hora, data_iso)
                  VALUES (?, ?, ?, ?, ?)";
        
        $stmt = $pdo->prepare($query);
        $stmt->execute([
            $input['tarefa_id'],
            $input['mensagem'],
            $input['usuario'] ?? 'SISTEMA',
            $data_hora,
            $data_iso
        ]);
        
        $id = $pdo->lastInsertId();
        
        $stmt = $pdo->prepare("SELECT * FROM feed_tarefas WHERE id = ?");
        $stmt->execute([$id]);
        $data = $stmt->fetch();
        
        echo json_encode($data);
    } catch (Exception $e) {
        http_response_code(500);
        echo json_encode(['error' => $e->getMessage()]);
    }
    exit();
}

// ============================================================
// 📜 ROTA: GET /historico_tarefas/:tarefa_id
// ============================================================

if ($method === 'GET' && preg_match('/^historico_tarefas\/(\d+)$/', $path, $matches)) {
    try {
        $tarefa_id = $matches[1];
        $stmt = $pdo->prepare("SELECT * FROM historico_tarefas WHERE tarefa_id = ? ORDER BY data_iso DESC");
        $stmt->execute([$tarefa_id]);
        $data = $stmt->fetchAll();
        
        echo json_encode($data);
    } catch (Exception $e) {
        echo json_encode([]);
    }
    exit();
}

// ============================================================
// 📝 ROTA: POST /historico
// ============================================================

if ($method === 'POST' && $path === 'historico') {
    try {
        $input = json_decode(file_get_contents('php://input'), true);
        if (!$input) {
            http_response_code(400);
            echo json_encode(['error' => 'Dados inválidos']);
            exit();
        }
        
        $now = new DateTime();
        $data_hora = $now->format('d/m/Y H:i:s');
        $data_iso = $now->format('Y-m-d H:i:s');
        
        $query = "INSERT INTO historico_tarefas (
            tarefa_id, acao, detalhes, usuario, data_hora, data_iso, dados_extras
        ) VALUES (?, ?, ?, ?, ?, ?, ?)";
        
        $stmt = $pdo->prepare($query);
        $stmt->execute([
            $input['tarefa_id'],
            $input['acao'],
            $input['detalhes'],
            $input['usuario'] ?? 'SISTEMA',
            $data_hora,
            $data_iso,
            json_encode($input['dados_extras'] ?? [])
        ]);
        
        $id = $pdo->lastInsertId();
        
        $stmt = $pdo->prepare("SELECT * FROM historico_tarefas WHERE id = ?");
        $stmt->execute([$id]);
        $data = $stmt->fetch();
        
        echo json_encode($data);
    } catch (Exception $e) {
        http_response_code(500);
        echo json_encode(['error' => $e->getMessage()]);
    }
    exit();
}

// ============================================================
// 📝 ROTA: POST /historico_tarefas
// ============================================================

if ($method === 'POST' && $path === 'historico_tarefas') {
    try {
        $input = json_decode(file_get_contents('php://input'), true);
        if (!$input) {
            http_response_code(400);
            echo json_encode(['error' => 'Dados inválidos']);
            exit();
        }
        
        $now = new DateTime();
        $data_hora = $now->format('d/m/Y H:i:s');
        $data_iso = $now->format('Y-m-d H:i:s');
        
        $query = "INSERT INTO historico_tarefas (
            tarefa_id, acao, detalhes, usuario, data_hora, data_iso, dados_extras
        ) VALUES (?, ?, ?, ?, ?, ?, ?)";
        
        $stmt = $pdo->prepare($query);
        $stmt->execute([
            $input['tarefa_id'],
            $input['acao'],
            $input['detalhes'],
            $input['usuario'] ?? 'SISTEMA',
            $data_hora,
            $data_iso,
            json_encode($input['dados_extras'] ?? [])
        ]);
        
        $id = $pdo->lastInsertId();
        
        $stmt = $pdo->prepare("SELECT * FROM historico_tarefas WHERE id = ?");
        $stmt->execute([$id]);
        $data = $stmt->fetch();
        
        echo json_encode($data);
    } catch (Exception $e) {
        http_response_code(500);
        echo json_encode(['error' => $e->getMessage()]);
    }
    exit();
}

// ============================================================
// 📋 ROTA: GET /feed_pendencias_completo/:pendencia_id
// ============================================================

if ($method === 'GET' && preg_match('/^feed_pendencias_completo\/(\d+)$/', $path, $matches)) {
    try {
        $pendencia_id = $matches[1];
        
        $stmt = $pdo->prepare("SELECT id, titulo, tipo_pendencia, status, solicitante FROM pendencias WHERE id = ?");
        $stmt->execute([$pendencia_id]);
        $pendencia = $stmt->fetch();
        
        if (!$pendencia) {
            http_response_code(404);
            echo json_encode(['error' => 'Pendência não encontrada']);
            exit();
        }
        
        $stmt = $pdo->prepare("SELECT * FROM feed_pendencias WHERE pendencia_id = ? ORDER BY data_iso ASC");
        $stmt->execute([$pendencia_id]);
        $feed = $stmt->fetchAll();
        
        echo json_encode([
            'pendencia' => $pendencia,
            'feed' => $feed,
            'total' => count($feed)
        ]);
    } catch (Exception $e) {
        http_response_code(500);
        echo json_encode(['error' => $e->getMessage()]);
    }
    exit();
}

// ============================================================
// 📋 ROTA: GET /historico_pendencias_completo/:pendencia_id
// ============================================================

if ($method === 'GET' && preg_match('/^historico_pendencias_completo\/(\d+)$/', $path, $matches)) {
    try {
        $pendencia_id = $matches[1];
        
        $stmt = $pdo->prepare("SELECT id, titulo, tipo_pendencia, status, solicitante FROM pendencias WHERE id = ?");
        $stmt->execute([$pendencia_id]);
        $pendencia = $stmt->fetch();
        
        if (!$pendencia) {
            http_response_code(404);
            echo json_encode(['error' => 'Pendência não encontrada']);
            exit();
        }
        
        $stmt = $pdo->prepare("SELECT * FROM historico_pendencias WHERE pendencia_id = ? ORDER BY data_iso DESC");
        $stmt->execute([$pendencia_id]);
        $historico = $stmt->fetchAll();
        
        echo json_encode([
            'pendencia' => $pendencia,
            'historico' => $historico,
            'total' => count($historico)
        ]);
    } catch (Exception $e) {
        http_response_code(500);
        echo json_encode(['error' => $e->getMessage()]);
    }
    exit();
}

// ============================================================
// 📋 ROTA: GET /feed_pendencias/:pendencia_id
// ============================================================

if ($method === 'GET' && preg_match('/^feed_pendencias\/(\d+)$/', $path, $matches)) {
    try {
        $pendencia_id = $matches[1];
        $stmt = $pdo->prepare("SELECT * FROM feed_pendencias WHERE pendencia_id = ? ORDER BY data_iso ASC");
        $stmt->execute([$pendencia_id]);
        $data = $stmt->fetchAll();
        
        echo json_encode($data);
    } catch (Exception $e) {
        echo json_encode([]);
    }
    exit();
}

// ============================================================
// 📋 ROTA: GET /historico_pendencias/:pendencia_id
// ============================================================

if ($method === 'GET' && preg_match('/^historico_pendencias\/(\d+)$/', $path, $matches)) {
    try {
        $pendencia_id = $matches[1];
        $stmt = $pdo->prepare("SELECT * FROM historico_pendencias WHERE pendencia_id = ? ORDER BY data_iso DESC");
        $stmt->execute([$pendencia_id]);
        $data = $stmt->fetchAll();
        
        echo json_encode($data);
    } catch (Exception $e) {
        echo json_encode([]);
    }
    exit();
}

// ============================================================
// 📝 ROTA: POST /feed_pendencias
// ============================================================

if ($method === 'POST' && $path === 'feed_pendencias') {
    try {
        $input = json_decode(file_get_contents('php://input'), true);
        if (!$input) {
            http_response_code(400);
            echo json_encode(['error' => 'Dados inválidos']);
            exit();
        }
        
        $now = new DateTime();
        $data_hora = $now->format('d/m/Y H:i:s');
        $data_iso = $now->format('Y-m-d H:i:s');
        
        $query = "INSERT INTO feed_pendencias (pendencia_id, mensagem, usuario, data_hora, data_iso)
                  VALUES (?, ?, ?, ?, ?)";
        
        $stmt = $pdo->prepare($query);
        $stmt->execute([
            $input['pendencia_id'],
            $input['mensagem'],
            $input['usuario'] ?? 'SISTEMA',
            $data_hora,
            $data_iso
        ]);
        
        $id = $pdo->lastInsertId();
        
        $stmt = $pdo->prepare("SELECT * FROM feed_pendencias WHERE id = ?");
        $stmt->execute([$id]);
        $data = $stmt->fetch();
        
        echo json_encode($data);
    } catch (Exception $e) {
        http_response_code(500);
        echo json_encode(['error' => $e->getMessage()]);
    }
    exit();
}

// ============================================================
// 📝 ROTA: POST /historico_pendencias
// ============================================================

if ($method === 'POST' && $path === 'historico_pendencias') {
    try {
        $input = json_decode(file_get_contents('php://input'), true);
        if (!$input) {
            http_response_code(400);
            echo json_encode(['error' => 'Dados inválidos']);
            exit();
        }
        
        $now = new DateTime();
        $data_hora = $now->format('d/m/Y H:i:s');
        $data_iso = $now->format('Y-m-d H:i:s');
        
        $query = "INSERT INTO historico_pendencias (
            pendencia_id, acao, detalhes, usuario, data_hora, data_iso
        ) VALUES (?, ?, ?, ?, ?, ?)";
        
        $stmt = $pdo->prepare($query);
        $stmt->execute([
            $input['pendencia_id'],
            $input['acao'],
            $input['detalhes'],
            $input['usuario'] ?? 'SISTEMA',
            $data_hora,
            $data_iso
        ]);
        
        $id = $pdo->lastInsertId();
        
        $stmt = $pdo->prepare("SELECT * FROM historico_pendencias WHERE id = ?");
        $stmt->execute([$id]);
        $data = $stmt->fetch();
        
        echo json_encode($data);
    } catch (Exception $e) {
        http_response_code(500);
        echo json_encode(['error' => $e->getMessage()]);
    }
    exit();
}

// ============================================================
// 📝 ROTA: POST /historico_tarefas_para_pendencia
// ============================================================

if ($method === 'POST' && $path === 'historico_tarefas_para_pendencia') {
    try {
        $input = json_decode(file_get_contents('php://input'), true);
        if (!$input || !isset($input['tarefa_id']) || !isset($input['pendencia_id'])) {
            http_response_code(400);
            echo json_encode(['error' => 'tarefa_id e pendencia_id são obrigatórios']);
            exit();
        }
        
        $tarefa_id = $input['tarefa_id'];
        $pendencia_id = $input['pendencia_id'];
        
        $stmt = $pdo->prepare("SELECT * FROM historico_tarefas WHERE tarefa_id = ? ORDER BY data_iso ASC");
        $stmt->execute([$tarefa_id]);
        $historico = $stmt->fetchAll();
        
        $copiados = 0;
        
        foreach ($historico as $item) {
            $query = "INSERT INTO historico_pendencias (
                pendencia_id, acao, detalhes, usuario, data_hora, data_iso
            ) VALUES (?, ?, ?, ?, ?, ?)";
            
            $stmt = $pdo->prepare($query);
            $stmt->execute([
                $pendencia_id,
                $item['acao'],
                $item['detalhes'],
                $item['usuario'],
                $item['data_hora'],
                $item['data_iso']
            ]);
            $copiados++;
        }
        
        echo json_encode(['success' => true, 'copiados' => $copiados]);
    } catch (Exception $e) {
        http_response_code(500);
        echo json_encode(['error' => $e->getMessage()]);
    }
    exit();
}

// ============================================================
// 📝 ROTA: POST /historico_pendencias_para_tarefa
// ============================================================

if ($method === 'POST' && $path === 'historico_pendencias_para_tarefa') {
    try {
        $input = json_decode(file_get_contents('php://input'), true);
        if (!$input || !isset($input['pendencia_id']) || !isset($input['tarefa_id'])) {
            http_response_code(400);
            echo json_encode(['error' => 'pendencia_id e tarefa_id são obrigatórios']);
            exit();
        }
        
        $pendencia_id = $input['pendencia_id'];
        $tarefa_id = $input['tarefa_id'];
        
        $stmt = $pdo->prepare("SELECT * FROM historico_pendencias WHERE pendencia_id = ? ORDER BY data_iso ASC");
        $stmt->execute([$pendencia_id]);
        $historico = $stmt->fetchAll();
        
        $copiados = 0;
        
        foreach ($historico as $item) {
            $query = "INSERT INTO historico_tarefas (
                tarefa_id, acao, detalhes, usuario, data_hora, data_iso, dados_extras
            ) VALUES (?, ?, ?, ?, ?, ?, ?)";
            
            $stmt = $pdo->prepare($query);
            $stmt->execute([
                $tarefa_id,
                $item['acao'],
                $item['detalhes'],
                $item['usuario'],
                $item['data_hora'],
                $item['data_iso'],
                json_encode(['origem_pendencia' => $pendencia_id])
            ]);
            $copiados++;
        }
        
        echo json_encode(['success' => true, 'copiados' => $copiados]);
    } catch (Exception $e) {
        http_response_code(500);
        echo json_encode(['error' => $e->getMessage()]);
    }
    exit();
}

// ============================================================
// 📝 ROTA: POST /feed_tarefas_para_pendencia
// ============================================================

if ($method === 'POST' && $path === 'feed_tarefas_para_pendencia') {
    try {
        $input = json_decode(file_get_contents('php://input'), true);
        if (!$input || !isset($input['tarefa_id']) || !isset($input['pendencia_id'])) {
            http_response_code(400);
            echo json_encode(['error' => 'tarefa_id e pendencia_id são obrigatórios']);
            exit();
        }
        
        $tarefa_id = $input['tarefa_id'];
        $pendencia_id = $input['pendencia_id'];
        
        $stmt = $pdo->prepare("SELECT * FROM feed_tarefas WHERE tarefa_id = ? ORDER BY data_iso ASC");
        $stmt->execute([$tarefa_id]);
        $feed = $stmt->fetchAll();
        
        $copiados = 0;
        
        foreach ($feed as $item) {
            $query = "INSERT INTO feed_pendencias (
                pendencia_id, mensagem, usuario, data_hora, data_iso
            ) VALUES (?, ?, ?, ?, ?)";
            
            $stmt = $pdo->prepare($query);
            $stmt->execute([
                $pendencia_id,
                $item['mensagem'],
                $item['usuario'],
                $item['data_hora'],
                $item['data_iso']
            ]);
            $copiados++;
        }
        
        echo json_encode(['success' => true, 'copiados' => $copiados]);
    } catch (Exception $e) {
        http_response_code(500);
        echo json_encode(['error' => $e->getMessage()]);
    }
    exit();
}

// ============================================================
// 📝 ROTA: POST /feed_pendencias_para_tarefa
// ============================================================

if ($method === 'POST' && $path === 'feed_pendencias_para_tarefa') {
    try {
        $input = json_decode(file_get_contents('php://input'), true);
        if (!$input || !isset($input['pendencia_id']) || !isset($input['tarefa_id'])) {
            http_response_code(400);
            echo json_encode(['error' => 'pendencia_id e tarefa_id são obrigatórios']);
            exit();
        }
        
        $pendencia_id = $input['pendencia_id'];
        $tarefa_id = $input['tarefa_id'];
        
        $stmt = $pdo->prepare("SELECT * FROM feed_pendencias WHERE pendencia_id = ? ORDER BY data_iso ASC");
        $stmt->execute([$pendencia_id]);
        $feed = $stmt->fetchAll();
        
        $copiados = 0;
        
        foreach ($feed as $item) {
            $query = "INSERT INTO feed_tarefas (
                tarefa_id, mensagem, usuario, data_hora, data_iso
            ) VALUES (?, ?, ?, ?, ?)";
            
            $stmt = $pdo->prepare($query);
            $stmt->execute([
                $tarefa_id,
                $item['mensagem'],
                $item['usuario'],
                $item['data_hora'],
                $item['data_iso']
            ]);
            $copiados++;
        }
        
        echo json_encode(['success' => true, 'copiados' => $copiados]);
    } catch (Exception $e) {
        http_response_code(500);
        echo json_encode(['error' => $e->getMessage()]);
    }
    exit();
}

// ============================================================
// 🔄 ROTA: POST /contabilizar_erro
// ============================================================

if ($method === 'POST' && $path === 'contabilizar_erro') {
    try {
        $input = json_decode(file_get_contents('php://input'), true);
        if (!$input || !isset($input['pendencia_id'])) {
            http_response_code(400);
            echo json_encode(['error' => 'pendencia_id é obrigatório']);
            exit();
        }
        
        $pendencia_id = $input['pendencia_id'];
        
        $stmt = $pdo->prepare("SELECT * FROM pendencias WHERE id = ?");
        $stmt->execute([$pendencia_id]);
        $pendencia = $stmt->fetch();
        
        if (!$pendencia) {
            http_response_code(404);
            echo json_encode(['error' => 'Pendência não encontrada']);
            exit();
        }
        
        $tipo = $pendencia['tipo_pendencia'] ?? 'TRIAGEM';
        if ($tipo !== 'ERRO') {
            echo json_encode(['error' => 'Apenas pendências do tipo ERRO são contabilizadas', 'tipo' => $tipo]);
            exit();
        }
        
        $solicitante = strtoupper(trim($pendencia['solicitante'] ?? 'NÃO INFORMADO'));
        $data = new DateTime($pendencia['created_at']);
        $ano = (int)$data->format('Y');
        $mes = (int)$data->format('m');
        
        $stmt = $pdo->prepare("SELECT * FROM historico_mensal_pendencias 
                               WHERE ano = ? AND mes = ? AND solicitante = ? AND tipo_pendencia = 'ERRO'");
        $stmt->execute([$ano, $mes, $solicitante]);
        $existente = $stmt->fetch();
        
        if ($existente) {
            $stmt = $pdo->prepare("UPDATE historico_mensal_pendencias 
                                   SET quantidade = quantidade + 1 
                                   WHERE id = ?");
            $stmt->execute([$existente['id']]);
            $quantidade = $existente['quantidade'] + 1;
        } else {
            $stmt = $pdo->prepare("SELECT SUM(quantidade) as total, 
                                   SUM(CASE WHEN tipo_pendencia = 'ERRO' THEN quantidade ELSE 0 END) as total_erros
                                   FROM historico_mensal_pendencias 
                                   WHERE ano = ? AND mes = ?");
            $stmt->execute([$ano, $mes]);
            $totais = $stmt->fetch();
            
            $query = "INSERT INTO historico_mensal_pendencias 
                      (ano, mes, solicitante, tipo_pendencia, quantidade, total_geral_mes, total_erros_mes)
                      VALUES (?, ?, ?, 'ERRO', 1, ?, ?)";
            $stmt = $pdo->prepare($query);
            $stmt->execute([
                $ano, 
                $mes, 
                $solicitante,
                $totais['total'] ?? 0,
                $totais['total_erros'] ?? 0
            ]);
            $quantidade = 1;
        }
        
        echo json_encode([
            'success' => true, 
            'solicitante' => $solicitante,
            'ano' => $ano,
            'mes' => $mes,
            'quantidade' => $quantidade,
            'tipo' => 'ERRO'
        ]);
    } catch (Exception $e) {
        http_response_code(500);
        echo json_encode(['error' => $e->getMessage()]);
    }
    exit();
}

// ============================================================
// 🔄 ROTA: POST /descontabilizar_erro
// ============================================================

if ($method === 'POST' && $path === 'descontabilizar_erro') {
    try {
        $input = json_decode(file_get_contents('php://input'), true);
        if (!$input || !isset($input['pendencia_id'])) {
            http_response_code(400);
            echo json_encode(['error' => 'pendencia_id é obrigatório']);
            exit();
        }
        
        $pendencia_id = $input['pendencia_id'];
        
        $stmt = $pdo->prepare("SELECT * FROM pendencias WHERE id = ?");
        $stmt->execute([$pendencia_id]);
        $pendencia = $stmt->fetch();
        
        if (!$pendencia) {
            http_response_code(404);
            echo json_encode(['error' => 'Pendência não encontrada']);
            exit();
        }
        
        $tipo = $pendencia['tipo_pendencia'] ?? 'TRIAGEM';
        if ($tipo !== 'ERRO') {
            echo json_encode(['error' => 'Apenas pendências do tipo ERRO são descontabilizadas']);
            exit();
        }
        
        $solicitante = strtoupper(trim($pendencia['solicitante'] ?? 'NÃO INFORMADO'));
        $data = new DateTime($pendencia['created_at']);
        $ano = (int)$data->format('Y');
        $mes = (int)$data->format('m');
        
        $stmt = $pdo->prepare("SELECT * FROM historico_mensal_pendencias 
                               WHERE ano = ? AND mes = ? AND solicitante = ? AND tipo_pendencia = 'ERRO'");
        $stmt->execute([$ano, $mes, $solicitante]);
        $existente = $stmt->fetch();
        
        if ($existente) {
            $novaQuantidade = max(0, $existente['quantidade'] - 1);
            if ($novaQuantidade > 0) {
                $stmt = $pdo->prepare("UPDATE historico_mensal_pendencias 
                                       SET quantidade = ? 
                                       WHERE id = ?");
                $stmt->execute([$novaQuantidade, $existente['id']]);
            } else {
                $stmt = $pdo->prepare("DELETE FROM historico_mensal_pendencias WHERE id = ?");
                $stmt->execute([$existente['id']]);
            }
            
            echo json_encode([
                'success' => true,
                'solicitante' => $solicitante,
                'ano' => $ano,
                'mes' => $mes,
                'quantidade' => $novaQuantidade
            ]);
        } else {
            echo json_encode(['success' => true, 'message' => 'Nenhum registro encontrado para descontabilizar']);
        }
    } catch (Exception $e) {
        http_response_code(500);
        echo json_encode(['error' => $e->getMessage()]);
    }
    exit();
}

// ============================================================
// 📊 ROTA: GET /ranking_erros/:ano/:mes
// ============================================================

if ($method === 'GET' && preg_match('/^ranking_erros\/(\d+)\/(\d+)$/', $path, $matches)) {
    try {
        $ano = (int)$matches[1];
        $mes = (int)$matches[2];
        
        $stmt = $pdo->prepare("SELECT solicitante, tipo_pendencia, SUM(quantidade) as total 
                               FROM historico_mensal_pendencias 
                               WHERE ano = ? AND mes = ? AND tipo_pendencia = 'ERRO'
                               GROUP BY solicitante 
                               ORDER BY total DESC");
        $stmt->execute([$ano, $mes]);
        $data = $stmt->fetchAll();
        
        $result = [];
        foreach ($data as $row) {
            $result[] = [
                'solicitante' => $row['solicitante'],
                'quantidade' => (int)$row['total'],
                'tipo_pendencia' => 'ERRO'
            ];
        }
        
        echo json_encode($result);
    } catch (Exception $e) {
        echo json_encode([]);
    }
    exit();
}

// ============================================================
// 🔄 ROTA: POST /reconstruir_historico
// ============================================================

if ($method === 'POST' && $path === 'reconstruir_historico') {
    try {
        $stmt = $pdo->query("SELECT * FROM pendencias");
        $pendencias = $stmt->fetchAll();
        
        $pdo->exec("TRUNCATE TABLE historico_mensal_pendencias");
        
        $agrupado = [];
        $totaisMensais = [];
        $totaisErrosMensais = [];
        
        $errosEncontrados = 0;
        $pendenciasComErro = 0;
        
        foreach ($pendencias as $p) {
            $tipo = $p['tipo_pendencia'] ?? '';
            $tipo = strtoupper(trim($tipo));
            
            if ($tipo !== 'ERRO') continue;
            
            $pendenciasComErro++;
            
            $created_at = $p['created_at'] ?? null;
            if (empty($created_at)) {
                $created_at = date('Y-m-d');
            }
            
            try {
                $data = new DateTime($created_at);
            } catch (Exception $e) {
                $data = new DateTime();
            }
            
            $ano = (int)$data->format('Y');
            $mes = (int)$data->format('m');
            
            $solicitante = trim($p['solicitante'] ?? '');
            if (empty($solicitante)) {
                $solicitante = 'NÃO INFORMADO';
            }
            $solicitante = strtoupper($solicitante);
            
            $chave = "$ano-$mes-$solicitante";
            if (!isset($agrupado[$chave])) {
                $agrupado[$chave] = [
                    'ano' => $ano, 
                    'mes' => $mes, 
                    'solicitante' => $solicitante, 
                    'quantidade' => 0
                ];
            }
            $agrupado[$chave]['quantidade']++;
            $errosEncontrados++;
            
            $chaveMes = "$ano-$mes";
            if (!isset($totaisMensais[$chaveMes])) {
                $totaisMensais[$chaveMes] = 0;
                $totaisErrosMensais[$chaveMes] = 0;
            }
            $totaisMensais[$chaveMes]++;
            $totaisErrosMensais[$chaveMes]++;
        }
        
        $insertStmt = $pdo->prepare("INSERT INTO historico_mensal_pendencias 
            (ano, mes, solicitante, tipo_pendencia, quantidade, total_geral_mes, total_erros_mes) 
            VALUES (?, ?, ?, 'ERRO', ?, ?, ?)");
        
        $inseridos = 0;
        foreach ($agrupado as $item) {
            $chaveMes = $item['ano'] . '-' . $item['mes'];
            $insertStmt->execute([
                $item['ano'],
                $item['mes'],
                $item['solicitante'],
                $item['quantidade'],
                $totaisMensais[$chaveMes] ?? 0,
                $totaisErrosMensais[$chaveMes] ?? 0
            ]);
            $inseridos++;
        }
        
        $resumo = [];
        foreach ($agrupado as $item) {
            $chaveMes = $item['ano'] . '-' . $item['mes'];
            $resumo[] = [
                'ano' => $item['ano'],
                'mes' => $item['mes'],
                'solicitante' => $item['solicitante'],
                'quantidade' => $item['quantidade'],
                'total_erros_mes' => $totaisErrosMensais[$chaveMes] ?? 0
            ];
        }
        
        echo json_encode([
            'success' => true, 
            'registros' => $inseridos,
            'detalhes' => $resumo,
            'total_pendencias_lidas' => count($pendencias),
            'pendencias_com_erro' => $pendenciasComErro,
            'erros_contabilizados' => $errosEncontrados,
            'agrupados' => count($agrupado)
        ]);
        
    } catch (Exception $e) {
        http_response_code(500);
        echo json_encode(['error' => $e->getMessage()]);
    }
    exit();
}

// ============================================================
// 🗑️ ROTA: DELETE /remover_erros_ranking/:solicitante
// ============================================================

if ($method === 'DELETE' && preg_match('/^remover_erros_ranking\/(.+)$/', $path, $matches)) {
    try {
        $solicitante = urldecode($matches[1]);
        
        $stmt = $pdo->prepare("DELETE FROM historico_mensal_pendencias 
                               WHERE solicitante = ? AND tipo_pendencia = 'ERRO'");
        $stmt->execute([strtoupper(trim($solicitante))]);
        
        $deletados = $stmt->rowCount();
        
        echo json_encode(['success' => true, 'deletados' => $deletados]);
    } catch (Exception $e) {
        http_response_code(500);
        echo json_encode(['error' => $e->getMessage()]);
    }
    exit();
}

// ============================================================
// 📋 ROTA: GET /terceiros
// ============================================================

if ($method === 'GET' && $path === 'terceiros') {
    try {
        $arquivado = isset($_GET['arquivado']) ? (int)$_GET['arquivado'] : 0;
        $status = isset($_GET['status']) ? $_GET['status'] : null;
        
        debugLog("GET /terceiros - arquivado: $arquivado, status: $status");
        
        $query = "SELECT * FROM servicos_terceiros WHERE arquivado = ?";
        $params = [$arquivado];
        
        if ($status) {
            $query .= " AND status = ?";
            $params[] = $status;
        }
        
        $query .= " ORDER BY id DESC";
        
        $stmt = $pdo->prepare($query);
        $stmt->execute($params);
        $data = $stmt->fetchAll();
        
        debugLog("GET /terceiros - retornou " . count($data) . " registros");
        echo json_encode($data);
    } catch (Exception $e) {
        debugLog("GET /terceiros - ERRO: " . $e->getMessage());
        echo json_encode([]);
    }
    exit();
}

// ============================================================
// 📝 ROTA: POST /terceiros
// ============================================================

if ($method === 'POST' && $path === 'terceiros') {
    try {
        debugLog("=== POST /terceiros INICIADO ===");
        
        $raw = file_get_contents('php://input');
        debugLog("RAW INPUT: " . $raw);
        
        $input = json_decode($raw, true);
        debugLog("INPUT DECODED: " . print_r($input, true));
        
        if (!$input) {
            debugLog("ERRO: INPUT VAZIO OU INVALIDO");
            http_response_code(400);
            echo json_encode(['error' => 'Dados inválidos']);
            exit();
        }
        
        $data_solicitacao = $input['data_solicitacao'] ?? date('Y-m-d');
        debugLog("DATA_SOLICITACAO ORIGINAL: " . $data_solicitacao);
        
        if (empty($data_solicitacao) || $data_solicitacao === 'null' || $data_solicitacao === 'undefined') {
            $data_solicitacao = date('Y-m-d');
            debugLog("DATA_SOLICITACAO vazia, usando hoje: " . $data_solicitacao);
        }
        
        if (preg_match('/^(\d{2})\/(\d{2})\/(\d{4})/', $data_solicitacao, $matches)) {
            $data_solicitacao = $matches[3] . '-' . $matches[2] . '-' . $matches[1];
            debugLog("DATA_SOLICITACAO convertida de BR para ISO: " . $data_solicitacao);
        }
        
        if (strpos($data_solicitacao, ' ') !== false) {
            $data_solicitacao = explode(' ', $data_solicitacao)[0];
            debugLog("DATA_SOLICITACAO extraída da hora: " . $data_solicitacao);
        }
        
        $dateObj = DateTime::createFromFormat('Y-m-d', $data_solicitacao);
        if (!$dateObj) {
            $dateObj = DateTime::createFromFormat('d/m/Y', $data_solicitacao);
        }
        if (!$dateObj) {
            $data_solicitacao = date('Y-m-d');
            debugLog("DATA_SOLICITACAO INVÁLIDA, usando hoje: " . $data_solicitacao);
        } else {
            $data_solicitacao = $dateObj->format('Y-m-d');
            debugLog("DATA_SOLICITACAO validada: " . $data_solicitacao);
        }
        
        $data_prevista = $input['data_prevista'] ?? null;
        debugLog("DATA_PREVISTA ORIGINAL: " . $data_prevista);
        
        if (!empty($data_prevista) && $data_prevista !== 'null' && $data_prevista !== 'undefined') {
            if (preg_match('/^(\d{2})\/(\d{2})\/(\d{4})/', $data_prevista, $matches)) {
                $data_prevista = $matches[3] . '-' . $matches[2] . '-' . $matches[1];
                debugLog("DATA_PREVISTA convertida de BR para ISO: " . $data_prevista);
            }
            if (strpos($data_prevista, ' ') !== false) {
                $data_prevista = explode(' ', $data_prevista)[0];
            }
            $dateObj = DateTime::createFromFormat('Y-m-d', $data_prevista);
            if (!$dateObj) {
                $data_prevista = null;
                debugLog("DATA_PREVISTA INVÁLIDA, setando null");
            } else {
                $data_prevista = $dateObj->format('Y-m-d');
                debugLog("DATA_PREVISTA validada: " . $data_prevista);
            }
        } else {
            $data_prevista = null;
            debugLog("DATA_PREVISTA vazia, setando null");
        }
        
        $query = "INSERT INTO servicos_terceiros (
            id_pedido, nome_cliente, titulo, terceiro, descricao, tags,
            prioridade, status, data_solicitacao, data_prevista, responsavel, 
            alarme_data, created_at, updated_at
        ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW(), NOW())";
        
        debugLog("QUERY: " . $query);
        
        $params = [
            $input['id_pedido'] ?? null,
            $input['nome_cliente'] ?? null,
            $input['titulo'] ?? null,
            $input['terceiro'] ?? '',
            $input['descricao'] ?? null,
            $input['tags'] ?? null,
            $input['prioridade'] ?? 'MEDIA',
            $input['status'] ?? 'SOLICITADO',
            $data_solicitacao,
            $data_prevista,
            $input['responsavel'] ?? 'SISTEMA',
            $input['alarme_data'] ?? null
        ];
        
        debugLog("PARAMS: " . print_r($params, true));
        
        $stmt = $pdo->prepare($query);
        $stmt->execute($params);
        
        $id = $pdo->lastInsertId();
        debugLog("ID INSERIDO: " . $id);
        
        $stmt = $pdo->prepare("SELECT * FROM servicos_terceiros WHERE id = ?");
        $stmt->execute([$id]);
        $data = $stmt->fetch();
        
        debugLog("DADOS RETORNADOS: " . print_r($data, true));
        debugLog("=== POST /terceiros FINALIZADO ===");
        
        echo json_encode($data);
    } catch (Exception $e) {
        debugLog("=== POST /terceiros ERRO: " . $e->getMessage() . " ===");
        debugLog("TRACE: " . $e->getTraceAsString());
        http_response_code(500);
        echo json_encode(['error' => $e->getMessage()]);
    }
    exit();
}

// ============================================================
// 📋 ROTA: GET /terceiros/:id
// ============================================================

if ($method === 'GET' && preg_match('/^terceiros\/(\d+)$/', $path, $matches)) {
    try {
        $id = $matches[1];
        $stmt = $pdo->prepare("SELECT * FROM servicos_terceiros WHERE id = ?");
        $stmt->execute([$id]);
        $data = $stmt->fetch();
        
        echo json_encode($data ?: null);
    } catch (Exception $e) {
        echo json_encode(null);
    }
    exit();
}

// ============================================================
// ✏️ ROTA: PUT /terceiros/:id
// ============================================================

if ($method === 'PUT' && preg_match('/^terceiros\/(\d+)$/', $path, $matches)) {
    try {
        debugLog("=== PUT /terceiros INICIADO ===");
        
        $raw = file_get_contents('php://input');
        debugLog("RAW INPUT: " . $raw);
        
        $input = json_decode($raw, true);
        debugLog("INPUT DECODED: " . print_r($input, true));
        
        $id = $matches[1];
        debugLog("ID: " . $id);
        
        if (!$input) {
            debugLog("ERRO: INPUT VAZIO OU INVALIDO");
            http_response_code(400);
            echo json_encode(['error' => 'Dados inválidos']);
            exit();
        }
        
        $data_solicitacao = $input['data_solicitacao'] ?? date('Y-m-d');
        if (empty($data_solicitacao) || $data_solicitacao === 'null') {
            $data_solicitacao = date('Y-m-d');
        }
        if (preg_match('/^(\d{2})\/(\d{2})\/(\d{4})/', $data_solicitacao, $matchesData)) {
            $data_solicitacao = $matchesData[3] . '-' . $matchesData[2] . '-' . $matchesData[1];
        }
        if (strpos($data_solicitacao, ' ') !== false) {
            $data_solicitacao = explode(' ', $data_solicitacao)[0];
        }
        $dateObj = DateTime::createFromFormat('Y-m-d', $data_solicitacao);
        if (!$dateObj) {
            $data_solicitacao = date('Y-m-d');
        } else {
            $data_solicitacao = $dateObj->format('Y-m-d');
        }
        
        $data_prevista = $input['data_prevista'] ?? null;
        if (!empty($data_prevista) && $data_prevista !== 'null') {
            if (preg_match('/^(\d{2})\/(\d{2})\/(\d{4})/', $data_prevista, $matchesData)) {
                $data_prevista = $matchesData[3] . '-' . $matchesData[2] . '-' . $matchesData[1];
            }
            if (strpos($data_prevista, ' ') !== false) {
                $data_prevista = explode(' ', $data_prevista)[0];
            }
            $dateObj = DateTime::createFromFormat('Y-m-d', $data_prevista);
            if (!$dateObj) {
                $data_prevista = null;
            } else {
                $data_prevista = $dateObj->format('Y-m-d');
            }
        } else {
            $data_prevista = null;
        }
        
        $query = "UPDATE servicos_terceiros SET 
            id_pedido = ?, nome_cliente = ?, titulo = ?, terceiro = ?,
            descricao = ?, tags = ?, prioridade = ?, status = ?,
            data_solicitacao = ?, data_prevista = ?, responsavel = ?,
            alarme_data = ?, updated_at = NOW()
        WHERE id = ?";
        
        $params = [
            $input['id_pedido'] ?? null,
            $input['nome_cliente'] ?? null,
            $input['titulo'] ?? null,
            $input['terceiro'] ?? '',
            $input['descricao'] ?? null,
            $input['tags'] ?? null,
            $input['prioridade'] ?? 'MEDIA',
            $input['status'] ?? 'SOLICITADO',
            $data_solicitacao,
            $data_prevista,
            $input['responsavel'] ?? 'SISTEMA',
            $input['alarme_data'] ?? null,
            $id
        ];
        
        debugLog("PARAMS: " . print_r($params, true));
        
        $stmt = $pdo->prepare($query);
        $stmt->execute($params);
        
        $stmt = $pdo->prepare("SELECT * FROM servicos_terceiros WHERE id = ?");
        $stmt->execute([$id]);
        $data = $stmt->fetch();
        
        debugLog("DADOS RETORNADOS: " . print_r($data, true));
        debugLog("=== PUT /terceiros FINALIZADO ===");
        
        echo json_encode($data);
    } catch (Exception $e) {
        debugLog("=== PUT /terceiros ERRO: " . $e->getMessage() . " ===");
        http_response_code(500);
        echo json_encode(['error' => $e->getMessage()]);
    }
    exit();
}

// ============================================================
// 🗑️ ROTA: DELETE /terceiros/:id
// ============================================================

if ($method === 'DELETE' && preg_match('/^terceiros\/(\d+)$/', $path, $matches)) {
    try {
        $id = $matches[1];
        
        $stmt = $pdo->prepare("SELECT id FROM servicos_terceiros WHERE id = ?");
        $stmt->execute([$id]);
        if (!$stmt->fetch()) {
            http_response_code(404);
            echo json_encode(['error' => 'Serviço não encontrado']);
            exit();
        }
        
        $stmt = $pdo->prepare("DELETE FROM servicos_terceiros WHERE id = ?");
        $stmt->execute([$id]);
        
        echo json_encode(['success' => true, 'id' => (int)$id]);
    } catch (Exception $e) {
        http_response_code(500);
        echo json_encode(['error' => $e->getMessage()]);
    }
    exit();
}

// ============================================================
// 🔄 ROTA: PATCH /terceiros/:id
// ============================================================

if ($method === 'PATCH' && preg_match('/^terceiros\/(\d+)$/', $path, $matches)) {
    try {
        debugLog("=== PATCH /terceiros INICIADO ===");
        debugLog("ID: " . $matches[1]);
        
        $id = $matches[1];
        $raw = file_get_contents('php://input');
        debugLog("RAW INPUT: " . $raw);
        
        $input = json_decode($raw, true);
        debugLog("INPUT DECODED: " . print_r($input, true));
        
        if (!$input || empty($input)) {
            debugLog("ERRO: INPUT VAZIO OU INVALIDO");
            http_response_code(400);
            echo json_encode(['error' => 'Dados inválidos']);
            exit();
        }

        $stmt = $pdo->prepare("SELECT id FROM servicos_terceiros WHERE id = ?");
        $stmt->execute([$id]);
        if (!$stmt->fetch()) {
            debugLog("ERRO: Serviço não encontrado ID " . $id);
            http_response_code(404);
            echo json_encode(['error' => 'Serviço não encontrado']);
            exit();
        }

        $setParts = [];
        $params = [];

        $camposPermitidos = [
            'id_pedido', 'nome_cliente', 'titulo', 'terceiro', 'descricao', 'tags',
            'prioridade', 'status', 'data_solicitacao', 'data_prevista', 
            'responsavel', 'alarme_data', 'alarme_disparado', 'arquivado'
        ];

        foreach ($input as $campo => $valor) {
            debugLog("PROCESSANDO CAMPO: $campo = " . print_r($valor, true));
            if (!in_array($campo, $camposPermitidos)) {
                debugLog("CAMPO $campo NÃO PERMITIDO");
                continue;
            }
            
            if ($campo === 'data_solicitacao' && !empty($valor)) {
                debugLog("VALIDANDO data_solicitacao: $valor");
                if (preg_match('/^(\d{2})\/(\d{2})\/(\d{4})/', $valor, $matchesData)) {
                    $valor = $matchesData[3] . '-' . $matchesData[2] . '-' . $matchesData[1];
                    debugLog("data_solicitacao convertida BR->ISO: $valor");
                }
                if (strpos($valor, ' ') !== false) {
                    $valor = explode(' ', $valor)[0];
                    debugLog("data_solicitacao extraída da hora: $valor");
                }
                $dateObj = DateTime::createFromFormat('Y-m-d', $valor);
                if (!$dateObj) {
                    debugLog("data_solicitacao INVÁLIDA, ignorando");
                    continue;
                }
                $valor = $dateObj->format('Y-m-d');
                debugLog("data_solicitacao validada: $valor");
            }
            
            if ($campo === 'data_prevista' && !empty($valor) && $valor !== 'null') {
                debugLog("VALIDANDO data_prevista: $valor");
                if (preg_match('/^(\d{2})\/(\d{2})\/(\d{4})/', $valor, $matchesData)) {
                    $valor = $matchesData[3] . '-' . $matchesData[2] . '-' . $matchesData[1];
                    debugLog("data_prevista convertida BR->ISO: $valor");
                }
                if (strpos($valor, ' ') !== false) {
                    $valor = explode(' ', $valor)[0];
                }
                $dateObj = DateTime::createFromFormat('Y-m-d', $valor);
                if (!$dateObj) {
                    debugLog("data_prevista INVÁLIDA, setando null");
                    $valor = null;
                } else {
                    $valor = $dateObj->format('Y-m-d');
                    debugLog("data_prevista validada: $valor");
                }
            }
            
            if ($valor === 'null' || $valor === 'NULL') {
                $valor = null;
            }
            
            $setParts[] = "$campo = ?";
            $params[] = $valor;
            debugLog("CAMPO $campo ADICIONADO COM VALOR: " . print_r($valor, true));
        }

        if (empty($setParts)) {
            debugLog("ERRO: Nenhum campo válido para atualizar");
            http_response_code(400);
            echo json_encode(['error' => 'Nenhum campo válido para atualizar']);
            exit();
        }

        $setParts[] = "updated_at = NOW()";

        $params[] = $id;
        $query = "UPDATE servicos_terceiros SET " . implode(', ', $setParts) . " WHERE id = ?";
        
        debugLog("QUERY: " . $query);
        debugLog("PARAMS: " . print_r($params, true));

        $stmt = $pdo->prepare($query);
        $stmt->execute($params);

        $stmt = $pdo->prepare("SELECT * FROM servicos_terceiros WHERE id = ?");
        $stmt->execute([$id]);
        $data = $stmt->fetch();
        
        debugLog("DADOS RETORNADOS: " . print_r($data, true));
        debugLog("=== PATCH /terceiros FINALIZADO ===");

        echo json_encode($data);
    } catch (Exception $e) {
        debugLog("=== PATCH /terceiros ERRO: " . $e->getMessage() . " ===");
        debugLog("TRACE: " . $e->getTraceAsString());
        http_response_code(500);
        echo json_encode(['error' => $e->getMessage()]);
    }
    exit();
}

// ============================================================
// 📋 ROTA: GET /fechaduras
// ============================================================

if ($method === 'GET' && $path === 'fechaduras') {
    try {
        $stmt = $pdo->query("SELECT * FROM fechaduras ORDER BY id DESC");
        $data = $stmt->fetchAll();
        echo json_encode($data);
    } catch (Exception $e) {
        echo json_encode([]);
    }
    exit();
}

// ============================================================
// 📋 ROTA: GET /fechaduras/:id
// ============================================================

if ($method === 'GET' && preg_match('/^fechaduras\/(\d+)$/', $path, $matches)) {
    try {
        $id = $matches[1];
        $stmt = $pdo->prepare("SELECT * FROM fechaduras WHERE id = ?");
        $stmt->execute([$id]);
        $data = $stmt->fetch();
        
        echo json_encode($data ?: null);
    } catch (Exception $e) {
        echo json_encode(null);
    }
    exit();
}

// ============================================================
// 📋 ROTA: GET /configuracoes/:chave
// ============================================================

if ($method === 'GET' && preg_match('/^configuracoes\/(.+)$/', $path, $matches)) {
    try {
        $chave = $matches[1];
        $stmt = $pdo->prepare("SELECT * FROM configuracoes_sistema WHERE chave = ?");
        $stmt->execute([$chave]);
        $data = $stmt->fetch();
        
        echo json_encode($data ?: null);
    } catch (Exception $e) {
        echo json_encode(null);
    }
    exit();
}

// ============================================================
// 📝 ROTA: POST /configuracoes
// ============================================================

if ($method === 'POST' && $path === 'configuracoes') {
    try {
        $input = json_decode(file_get_contents('php://input'), true);
        if (!$input || !isset($input['chave']) || !isset($input['valor'])) {
            http_response_code(400);
            echo json_encode(['error' => 'Chave e valor são obrigatórios']);
            exit();
        }
        
        $query = "INSERT INTO configuracoes_sistema (chave, valor, atualizado_por, atualizado_em, created_at)
                  VALUES (?, ?, ?, ?, NOW())
                  ON DUPLICATE KEY UPDATE valor = ?, atualizado_por = ?, atualizado_em = NOW()";
        
        $stmt = $pdo->prepare($query);
        $stmt->execute([
            $input['chave'],
            $input['valor'],
            $input['atualizado_por'] ?? 'SISTEMA',
            getCurrentTimestamp(),
            $input['valor'],
            $input['atualizado_por'] ?? 'SISTEMA'
        ]);
        
        $stmt = $pdo->prepare("SELECT * FROM configuracoes_sistema WHERE chave = ?");
        $stmt->execute([$input['chave']]);
        $data = $stmt->fetch();
        
        echo json_encode($data);
    } catch (Exception $e) {
        http_response_code(500);
        echo json_encode(['error' => $e->getMessage()]);
    }
    exit();
}

// ============================================================
// 📋 ROTA: GET /lista_terceiros
// ============================================================

if ($method === 'GET' && $path === 'lista_terceiros') {
    try {
        $stmt = $pdo->query("SELECT id, nome, prazo_padrao FROM lista_terceiros WHERE ativo = 1 ORDER BY nome");
        $data = $stmt->fetchAll();
        echo json_encode($data);
    } catch (Exception $e) {
        echo json_encode([]);
    }
    exit();
}

// ============================================================
// 📝 ROTA: POST /lista_terceiros
// ============================================================

if ($method === 'POST' && $path === 'lista_terceiros') {
    try {
        $input = json_decode(file_get_contents('php://input'), true);
        if (!$input || !isset($input['nome'])) {
            http_response_code(400);
            echo json_encode(['error' => 'Nome é obrigatório']);
            exit();
        }
        
        $nome = strtoupper(trim($input['nome']));
        $prazo_padrao = isset($input['prazo_padrao']) ? (int)$input['prazo_padrao'] : 30;
        
        $stmt = $pdo->prepare("SELECT id FROM lista_terceiros WHERE nome = ?");
        $stmt->execute([$nome]);
        if ($stmt->fetch()) {
            http_response_code(409);
            echo json_encode(['error' => 'Terceiro já cadastrado']);
            exit();
        }
        
        $query = "INSERT INTO lista_terceiros (nome, prazo_padrao, ativo) VALUES (?, ?, 1)";
        $stmt = $pdo->prepare($query);
        $stmt->execute([$nome, $prazo_padrao]);
        
        $id = $pdo->lastInsertId();
        
        $stmt = $pdo->prepare("SELECT id, nome, prazo_padrao FROM lista_terceiros WHERE id = ?");
        $stmt->execute([$id]);
        $data = $stmt->fetch();
        
        echo json_encode($data);
    } catch (Exception $e) {
        http_response_code(500);
        echo json_encode(['error' => $e->getMessage()]);
    }
    exit();
}

// ============================================================
// 🗑️ ROTA: DELETE /lista_terceiros/:id
// ============================================================

if ($method === 'DELETE' && preg_match('/^lista_terceiros\/(\d+)$/', $path, $matches)) {
    try {
        $id = $matches[1];
        
        $stmt = $pdo->prepare("SELECT id FROM lista_terceiros WHERE id = ?");
        $stmt->execute([$id]);
        if (!$stmt->fetch()) {
            http_response_code(404);
            echo json_encode(['error' => 'Terceiro não encontrado']);
            exit();
        }
        
        $stmt = $pdo->prepare("UPDATE lista_terceiros SET ativo = 0 WHERE id = ?");
        $stmt->execute([$id]);
        
        echo json_encode(['success' => true, 'id' => (int)$id]);
    } catch (Exception $e) {
        http_response_code(500);
        echo json_encode(['error' => $e->getMessage()]);
    }
    exit();
}

// ============================================================
// 📋 ROTA: GET /feed_servicos/:servico_id
// ============================================================

if ($method === 'GET' && preg_match('/^feed_servicos\/(\d+)$/', $path, $matches)) {
    try {
        $servico_id = $matches[1];
        $stmt = $pdo->prepare("SELECT * FROM feed_servicos WHERE servico_id = ? ORDER BY data_iso ASC");
        $stmt->execute([$servico_id]);
        $data = $stmt->fetchAll();
        
        echo json_encode($data);
    } catch (Exception $e) {
        echo json_encode([]);
    }
    exit();
}

// ============================================================
// 📝 ROTA: POST /feed_servicos
// ============================================================

if ($method === 'POST' && $path === 'feed_servicos') {
    try {
        $input = json_decode(file_get_contents('php://input'), true);
        if (!$input || !isset($input['servico_id']) || !isset($input['mensagem'])) {
            http_response_code(400);
            echo json_encode(['error' => 'servico_id e mensagem são obrigatórios']);
            exit();
        }
        
        $now = new DateTime();
        $data_hora = $now->format('d/m/Y H:i:s');
        $data_iso = $now->format('Y-m-d H:i:s');
        
        $query = "INSERT INTO feed_servicos (servico_id, mensagem, usuario, data_hora, data_iso)
                  VALUES (?, ?, ?, ?, ?)";
        
        $stmt = $pdo->prepare($query);
        $stmt->execute([
            $input['servico_id'],
            $input['mensagem'],
            $input['usuario'] ?? 'SISTEMA',
            $data_hora,
            $data_iso
        ]);
        
        $id = $pdo->lastInsertId();
        
        $stmt = $pdo->prepare("SELECT * FROM feed_servicos WHERE id = ?");
        $stmt->execute([$id]);
        $data = $stmt->fetch();
        
        echo json_encode($data);
    } catch (Exception $e) {
        http_response_code(500);
        echo json_encode(['error' => $e->getMessage()]);
    }
    exit();
}

// ============================================================
// 📋 ROTA: GET /historico_servicos/:servico_id
// ============================================================

if ($method === 'GET' && preg_match('/^historico_servicos\/(\d+)$/', $path, $matches)) {
    try {
        $servico_id = $matches[1];
        $stmt = $pdo->prepare("SELECT * FROM historico_servicos WHERE servico_id = ? ORDER BY data_iso DESC");
        $stmt->execute([$servico_id]);
        $data = $stmt->fetchAll();
        
        echo json_encode($data);
    } catch (Exception $e) {
        echo json_encode([]);
    }
    exit();
}

// ============================================================
// 📝 ROTA: POST /historico_servicos
// ============================================================

if ($method === 'POST' && $path === 'historico_servicos') {
    try {
        $input = json_decode(file_get_contents('php://input'), true);
        if (!$input || !isset($input['servico_id']) || !isset($input['acao'])) {
            http_response_code(400);
            echo json_encode(['error' => 'servico_id e acao são obrigatórios']);
            exit();
        }
        
        $now = new DateTime();
        $data_hora = $now->format('d/m/Y H:i:s');
        $data_iso = $now->format('Y-m-d H:i:s');
        
        $query = "INSERT INTO historico_servicos (
            servico_id, acao, detalhes, usuario, data_hora, data_iso
        ) VALUES (?, ?, ?, ?, ?, ?)";
        
        $stmt = $pdo->prepare($query);
        $stmt->execute([
            $input['servico_id'],
            $input['acao'],
            $input['detalhes'] ?? '',
            $input['usuario'] ?? 'SISTEMA',
            $data_hora,
            $data_iso
        ]);
        
        $id = $pdo->lastInsertId();
        
        $stmt = $pdo->prepare("SELECT * FROM historico_servicos WHERE id = ?");
        $stmt->execute([$id]);
        $data = $stmt->fetch();
        
        echo json_encode($data);
    } catch (Exception $e) {
        http_response_code(500);
        echo json_encode(['error' => $e->getMessage()]);
    }
    exit();
}

// ============================================================
// 📋 ROTA: GET /compras
// ============================================================

if ($method === 'GET' && $path === 'compras') {
    try {
        $status = isset($_GET['status']) ? $_GET['status'] : null;
        
        $query = "SELECT * FROM ordens_compras WHERE 1=1";
        $params = [];
        
        if ($status) {
            $statusArray = explode(',', $status);
            $placeholders = implode(',', array_fill(0, count($statusArray), '?'));
            $query .= " AND status IN ($placeholders)";
            $params = array_merge($params, $statusArray);
        }
        
        $query .= " ORDER BY id DESC";
        
        $stmt = $pdo->prepare($query);
        $stmt->execute($params);
        $data = $stmt->fetchAll();
        
        echo json_encode($data);
    } catch (Exception $e) {
        echo json_encode([]);
    }
    exit();
}

// ============================================================
// 📋 ROTA: GET /farol_cgp
// ============================================================

if ($method === 'GET' && $path === 'farol_cgp') {
    try {
        $data = isset($_GET['data']) ? $_GET['data'] : null;
        $periodo = isset($_GET['periodo']) ? $_GET['periodo'] : null;
        $data_inicio = isset($_GET['data_inicio']) ? $_GET['data_inicio'] : null;
        $data_fim = isset($_GET['data_fim']) ? $_GET['data_fim'] : null;
        
        $query = "SELECT * FROM farol_cgp WHERE 1=1";
        $params = [];
        
        if ($data) {
            $query .= " AND data = ?";
            $params[] = $data;
        }
        if ($periodo) {
            $query .= " AND periodo = ?";
            $params[] = $periodo;
        }
        if ($data_inicio) {
            $query .= " AND data >= ?";
            $params[] = $data_inicio;
        }
        if ($data_fim) {
            $query .= " AND data <= ?";
            $params[] = $data_fim;
        }
        
        $query .= " ORDER BY data DESC, periodo DESC";
        
        $stmt = $pdo->prepare($query);
        $stmt->execute($params);
        $data = $stmt->fetchAll();
        
        echo json_encode($data);
    } catch (Exception $e) {
        echo json_encode([]);
    }
    exit();
}

// ============================================================
// 📝 ROTA: POST /farol_cgp
// ============================================================

if ($method === 'POST' && $path === 'farol_cgp') {
    try {
        $input = json_decode(file_get_contents('php://input'), true);
        if (!$input || !isset($input['data']) || !isset($input['periodo'])) {
            http_response_code(400);
            echo json_encode(['error' => 'data e periodo são obrigatórios']);
            exit();
        }
        
        $campos = [
            'data', 'periodo', 'pedidos_retirados', 'backlog', 'retorno_ajuste',
            'aguardando_medicao', 'producao_planilha', 'marcenaria_producao',
            'disponivel_entrega', 'entrega_imediata', 'marcenaria_andamento',
            'marcenaria_concluido', 'encomendas_compras', 'aguardando_everaldo',
            'aguardando_chacara', 'buscar_everaldo', 'buscar_encomenda',
            'buscar_chacara', 'usuario', 'horario_local', 'data_hora_local'
        ];
        
        $setParts = [];
        $params = [];
        
        foreach ($campos as $campo) {
            if (isset($input[$campo])) {
                $setParts[] = "$campo = ?";
                $params[] = $input[$campo];
            }
        }
        
        if (empty($setParts)) {
            http_response_code(400);
            echo json_encode(['error' => 'Nenhum dado para salvar']);
            exit();
        }
        
        $params[] = $input['data'];
        $params[] = $input['periodo'];
        
        $query = "INSERT INTO farol_cgp SET " . implode(', ', $setParts) . 
                 " ON DUPLICATE KEY UPDATE " . implode(', ', $setParts);
        
        $stmt = $pdo->prepare($query);
        $stmt->execute($params);
        
        $stmt = $pdo->prepare("SELECT * FROM farol_cgp WHERE data = ? AND periodo = ?");
        $stmt->execute([$input['data'], $input['periodo']]);
        $data = $stmt->fetch();
        
        echo json_encode($data);
    } catch (Exception $e) {
        http_response_code(500);
        echo json_encode(['error' => $e->getMessage()]);
    }
    exit();
}

// ============================================================
// 📋 ROTA: GET /farol_cgp_mensal
// ============================================================

if ($method === 'GET' && $path === 'farol_cgp_mensal') {
    try {
        $stmt = $pdo->query("SELECT * FROM farol_cgp_mensal ORDER BY mes DESC");
        $data = $stmt->fetchAll();
        echo json_encode($data);
    } catch (Exception $e) {
        echo json_encode([]);
    }
    exit();
}

// ============================================================
// 📋 ROTA: GET /consultores
// ============================================================

if ($method === 'GET' && $path === 'consultores') {
    try {
        $stmt = $pdo->query("SELECT * FROM consultores WHERE ativo = 1 ORDER BY nome");
        $data = $stmt->fetchAll();
        echo json_encode($data);
    } catch (Exception $e) {
        echo json_encode([]);
    }
    exit();
}

// ============================================================
// 📝 ROTA: POST /consultores
// ============================================================

if ($method === 'POST' && $path === 'consultores') {
    try {
        $input = json_decode(file_get_contents('php://input'), true);
        if (!$input || !isset($input['nome'])) {
            http_response_code(400);
            echo json_encode(['error' => 'Nome é obrigatório']);
            exit();
        }
        
        $query = "INSERT INTO consultores (nome, ativo) VALUES (?, 1)";
        $stmt = $pdo->prepare($query);
        $stmt->execute([strtoupper(trim($input['nome']))]);
        
        $id = $pdo->lastInsertId();
        
        $stmt = $pdo->prepare("SELECT * FROM consultores WHERE id = ?");
        $stmt->execute([$id]);
        $data = $stmt->fetch();
        
        echo json_encode($data);
    } catch (Exception $e) {
        http_response_code(500);
        echo json_encode(['error' => $e->getMessage()]);
    }
    exit();
}

// ============================================================
// 🗑️ ROTA: DELETE /consultores/:id
// ============================================================

if ($method === 'DELETE' && preg_match('/^consultores\/(\d+)$/', $path, $matches)) {
    try {
        $id = $matches[1];
        $stmt = $pdo->prepare("DELETE FROM consultores WHERE id = ?");
        $stmt->execute([$id]);
        
        echo json_encode(['success' => true]);
    } catch (Exception $e) {
        http_response_code(500);
        echo json_encode(['error' => $e->getMessage()]);
    }
    exit();
}

// ============================================================
// 📋 ROTA: GET /produtividade
// ============================================================

if ($method === 'GET' && $path === 'produtividade') {
    try {
        $data = isset($_GET['data']) ? $_GET['data'] : date('Y-m-d');
        
        $stmt = $pdo->prepare("SELECT * FROM produtividade WHERE data = ? ORDER BY id");
        $stmt->execute([$data]);
        $data = $stmt->fetchAll();
        
        echo json_encode($data);
    } catch (Exception $e) {
        echo json_encode([]);
    }
    exit();
}

// ============================================================
// 📝 ROTA: POST /produtividade
// ============================================================

if ($method === 'POST' && $path === 'produtividade') {
    try {
        $input = json_decode(file_get_contents('php://input'), true);
        if (!$input) {
            http_response_code(400);
            echo json_encode(['error' => 'Dados inválidos']);
            exit();
        }
        
        $query = "INSERT INTO produtividade (data, descricao, responsavel, status, prioridade, created_at)
                  VALUES (?, ?, ?, ?, ?, NOW())";
        
        $stmt = $pdo->prepare($query);
        $stmt->execute([
            $input['data'] ?? date('Y-m-d'),
            $input['descricao'] ?? '',
            $input['responsavel'] ?? 'SISTEMA',
            $input['status'] ?? 'PENDENTE',
            $input['prioridade'] ?? 'MEDIA'
        ]);
        
        $id = $pdo->lastInsertId();
        
        $stmt = $pdo->prepare("SELECT * FROM produtividade WHERE id = ?");
        $stmt->execute([$id]);
        $data = $stmt->fetch();
        
        echo json_encode($data);
    } catch (Exception $e) {
        http_response_code(500);
        echo json_encode(['error' => $e->getMessage()]);
    }
    exit();
}

// ============================================================
// ✏️ ROTA: PUT /produtividade/:id
// ============================================================

if ($method === 'PUT' && preg_match('/^produtividade\/(\d+)$/', $path, $matches)) {
    try {
        $id = $matches[1];
        $input = json_decode(file_get_contents('php://input'), true);
        if (!$input) {
            http_response_code(400);
            echo json_encode(['error' => 'Dados inválidos']);
            exit();
        }
        
        $query = "UPDATE produtividade SET 
            descricao = ?, responsavel = ?, status = ?, prioridade = ?
        WHERE id = ?";
        
        $stmt = $pdo->prepare($query);
        $stmt->execute([
            $input['descricao'] ?? '',
            $input['responsavel'] ?? 'SISTEMA',
            $input['status'] ?? 'PENDENTE',
            $input['prioridade'] ?? 'MEDIA',
            $id
        ]);
        
        $stmt = $pdo->prepare("SELECT * FROM produtividade WHERE id = ?");
        $stmt->execute([$id]);
        $data = $stmt->fetch();
        
        echo json_encode($data);
    } catch (Exception $e) {
        http_response_code(500);
        echo json_encode(['error' => $e->getMessage()]);
    }
    exit();
}

// ============================================================
// 🔄 ROTA: PATCH /produtividade/:id
// ============================================================

if ($method === 'PATCH' && preg_match('/^produtividade\/(\d+)$/', $path, $matches)) {
    try {
        $id = $matches[1];
        $input = json_decode(file_get_contents('php://input'), true);
        if (!$input || empty($input)) {
            http_response_code(400);
            echo json_encode(['error' => 'Dados inválidos']);
            exit();
        }
        
        $setParts = [];
        $params = [];
        
        $camposPermitidos = ['status', 'descricao', 'responsavel', 'prioridade'];
        
        foreach ($input as $campo => $valor) {
            if (!in_array($campo, $camposPermitidos)) continue;
            $setParts[] = "$campo = ?";
            $params[] = $valor;
        }
        
        if (empty($setParts)) {
            http_response_code(400);
            echo json_encode(['error' => 'Nenhum campo válido para atualizar']);
            exit();
        }
        
        $params[] = $id;
        $query = "UPDATE produtividade SET " . implode(', ', $setParts) . " WHERE id = ?";
        
        $stmt = $pdo->prepare($query);
        $stmt->execute($params);
        
        $stmt = $pdo->prepare("SELECT * FROM produtividade WHERE id = ?");
        $stmt->execute([$id]);
        $data = $stmt->fetch();
        
        echo json_encode($data);
    } catch (Exception $e) {
        http_response_code(500);
        echo json_encode(['error' => $e->getMessage()]);
    }
    exit();
}

// ============================================================
// 🗑️ ROTA: DELETE /produtividade/:id
// ============================================================

if ($method === 'DELETE' && preg_match('/^produtividade\/(\d+)$/', $path, $matches)) {
    try {
        $id = $matches[1];
        $stmt = $pdo->prepare("DELETE FROM produtividade WHERE id = ?");
        $stmt->execute([$id]);
        
        echo json_encode(['success' => true]);
    } catch (Exception $e) {
        http_response_code(500);
        echo json_encode(['error' => $e->getMessage()]);
    }
    exit();
}

// ============================================================
// 📋 ROTA: GET /lista_nomes
// ============================================================

if ($method === 'GET' && $path === 'lista_nomes') {
    try {
        $stmt = $pdo->query("SELECT id, nome, criado_em, ativo FROM lista_nomes WHERE ativo = 1 ORDER BY nome");
        $data = $stmt->fetchAll();
        echo json_encode($data);
    } catch (Exception $e) {
        echo json_encode([]);
    }
    exit();
}

// ============================================================
// 📝 ROTA: POST /lista_nomes
// ============================================================

if ($method === 'POST' && $path === 'lista_nomes') {
    try {
        $input = json_decode(file_get_contents('php://input'), true);
        if (!$input || !isset($input['nome']) || trim($input['nome']) === '') {
            http_response_code(400);
            echo json_encode(['error' => 'Nome é obrigatório']);
            exit();
        }

        $nome = strtoupper(trim($input['nome']));

        $stmt = $pdo->prepare("SELECT id FROM lista_nomes WHERE nome = ?");
        $stmt->execute([$nome]);
        if ($stmt->fetch()) {
            http_response_code(409);
            echo json_encode(['error' => 'Nome já cadastrado']);
            exit();
        }

        $stmt = $pdo->prepare("INSERT INTO lista_nomes (nome, criado_em, ativo) VALUES (?, ?, 1)");
        $stmt->execute([$nome, getCurrentTimestamp()]);

        $id = $pdo->lastInsertId();

        $stmt = $pdo->prepare("SELECT id, nome, criado_em, ativo FROM lista_nomes WHERE id = ?");
        $stmt->execute([$id]);
        $data = $stmt->fetch();

        echo json_encode($data);
    } catch (Exception $e) {
        http_response_code(500);
        echo json_encode(['error' => $e->getMessage()]);
    }
    exit();
}

// ============================================================
// 📋 ROTA: GET /pendencias
// ============================================================

if ($method === 'GET' && $path === 'pendencias') {
    try {
        $tipo_pendencia = isset($_GET['tipo_pendencia']) ? $_GET['tipo_pendencia'] : null;
        $status = isset($_GET['status']) ? $_GET['status'] : null;
        $ativo = isset($_GET['ativo']) ? $_GET['ativo'] : '1';
        
        $query = "SELECT * FROM pendencias WHERE 1=1";
        $params = [];
        
        if ($tipo_pendencia) {
            $query .= " AND tipo_pendencia = ?";
            $params[] = $tipo_pendencia;
        }
        if ($status) {
            $query .= " AND status = ?";
            $params[] = $status;
        }
        if ($ativo !== 'all' && $ativo !== '') {
            $query .= " AND ativo = ?";
            $params[] = (int)$ativo;
        }
        
        $query .= " ORDER BY id DESC";
        
        $stmt = $pdo->prepare($query);
        $stmt->execute($params);
        $data = $stmt->fetchAll();
        
        echo json_encode($data);
    } catch (Exception $e) {
        echo json_encode([]);
    }
    exit();
}

// ============================================================
// 📋 ROTA: GET /historico/:id
// ============================================================

if ($method === 'GET' && preg_match('/^historico\/(\d+)$/', $path, $matches)) {
    try {
        $tarefa_id = $matches[1];
        $stmt = $pdo->prepare("SELECT * FROM historico_tarefas WHERE tarefa_id = ? ORDER BY data_iso DESC");
        $stmt->execute([$tarefa_id]);
        $data = $stmt->fetchAll();
        
        echo json_encode($data);
    } catch (Exception $e) {
        echo json_encode([]);
    }
    exit();
}

// ============================================================
// 📝 ROTA: POST /pendencias
// ============================================================

if ($method === 'POST' && $path === 'pendencias') {
    try {
        $input = json_decode(file_get_contents('php://input'), true);
        if (!$input) {
            http_response_code(400);
            echo json_encode(['error' => 'Dados inválidos']);
            exit();
        }
        
        $now = new DateTime();
        $created_at = $now->format('Y-m-d');
        $created_time = $now->format('H:i:s');
        $created_full = $now->format('d/m/Y H:i:s');
        
        $query = "INSERT INTO pendencias (
            titulo, descricao, solicitante, responsavel, pasta_fisica, tags,
            prioridade, reminder, created_at, created_time, created_full,
            last_movement_full, tipo_original, id_pedido_original, nome_cliente_original,
            tipo_pendencia, status, ativo, data_pedido, data_pedido_original, tag_erro
        ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'ativa', 1, ?, ?, ?)";
        
        $stmt = $pdo->prepare($query);
        $stmt->execute([
            $input['titulo'] ?? '',
            $input['descricao'] ?? '',
            $input['solicitante'] ?? '',
            $input['responsavel'] ?? '',
            $input['pasta_fisica'] ?? '',
            $input['tags'] ?? '',
            $input['prioridade'] ?? 'Médio',
            $input['reminder'] ?? null,
            $created_at,
            $created_time,
            $created_full,
            $created_full,
            $input['tipo_original'] ?? null,
            $input['id_pedido_original'] ?? null,
            $input['nome_cliente_original'] ?? null,
            $input['tipo_pendencia'] ?? 'TRIAGEM',
            $input['data_pedido'] ?? null,
            $input['data_pedido_original'] ?? null,
            $input['tag_erro'] ?? null
        ]);
        
        $id = $pdo->lastInsertId();
        
        $stmt = $pdo->prepare("SELECT * FROM pendencias WHERE id = ?");
        $stmt->execute([$id]);
        $data = $stmt->fetch();
        
        echo json_encode($data);
    } catch (Exception $e) {
        http_response_code(500);
        echo json_encode(['error' => $e->getMessage()]);
    }
    exit();
}

// ============================================================
// 🗑️ ROTA: DELETE /pendencias/:id
// ============================================================

if ($method === 'DELETE' && preg_match('/^pendencias\/(\d+)$/', $path, $matches)) {
    try {
        $id = $matches[1];
        
        $stmt = $pdo->prepare("SELECT id FROM pendencias WHERE id = ?");
        $stmt->execute([$id]);
        if (!$stmt->fetch()) {
            http_response_code(404);
            echo json_encode(['error' => 'Pendência não encontrada']);
            exit();
        }
        
        $stmt = $pdo->prepare("DELETE FROM pendencias WHERE id = ?");
        $stmt->execute([$id]);
        
        echo json_encode(['success' => true, 'id' => (int)$id]);
    } catch (Exception $e) {
        http_response_code(500);
        echo json_encode(['error' => $e->getMessage()]);
    }
    exit();
}

// ============================================================
// ✏️ ROTA: PUT /pendencias/:id
// ============================================================

if ($method === 'PUT' && preg_match('/^pendencias\/(\d+)$/', $path, $matches)) {
    try {
        $id = $matches[1];
        $input = json_decode(file_get_contents('php://input'), true);
        if (!$input) {
            http_response_code(400);
            echo json_encode(['error' => 'Dados inválidos']);
            exit();
        }
        
        $now = getCurrentDateTimeBR();
        
        $query = "UPDATE pendencias SET 
            titulo = ?, descricao = ?, solicitante = ?, 
            responsavel = ?, pasta_fisica = ?, tags = ?,
            prioridade = ?, reminder = ?, tipo_pendencia = ?,
            tag_erro = ?,
            last_movement_full = ?, data_pedido = ?, data_pedido_original = ?,
            id_pedido_original = ?, nome_cliente_original = ?
        WHERE id = ?";
        
        $stmt = $pdo->prepare($query);
        $stmt->execute([
            $input['titulo'] ?? '',
            $input['descricao'] ?? '',
            $input['solicitante'] ?? '',
            $input['responsavel'] ?? '',
            $input['pasta_fisica'] ?? '',
            $input['tags'] ?? '',
            $input['prioridade'] ?? 'Médio',
            $input['reminder'] ?? null,
            $input['tipo_pendencia'] ?? 'TRIAGEM',
            $input['tag_erro'] ?? null,
            $now,
            $input['data_pedido'] ?? null,
            $input['data_pedido_original'] ?? null,
            $input['id_pedido_original'] ?? null,
            $input['nome_cliente_original'] ?? null,
            $id
        ]);
        
        $stmt = $pdo->prepare("SELECT * FROM pendencias WHERE id = ?");
        $stmt->execute([$id]);
        $data = $stmt->fetch();
        
        echo json_encode($data);
    } catch (Exception $e) {
        http_response_code(500);
        echo json_encode(['error' => $e->getMessage()]);
    }
    exit();
}

// ============================================================
// 🔄 ROTA: PATCH /pendencias/:id
// ============================================================

if ($method === 'PATCH' && preg_match('/^pendencias\/(\d+)$/', $path, $matches)) {
    try {
        $id = $matches[1];
        $raw = file_get_contents('php://input');
        $input = json_decode($raw, true);
        
        if (!$input || empty($input)) {
            http_response_code(400);
            echo json_encode(['error' => 'Dados inválidos']);
            exit();
        }

        $stmt = $pdo->prepare("SELECT id FROM pendencias WHERE id = ?");
        $stmt->execute([$id]);
        if (!$stmt->fetch()) {
            http_response_code(404);
            echo json_encode(['error' => 'Pendência não encontrada']);
            exit();
        }

        $setParts = [];
        $params = [];

        $camposPermitidos = [
            'titulo', 'descricao', 'solicitante', 'responsavel', 'pasta_fisica',
            'tags', 'prioridade', 'reminder', 'reminder_triggered', 'tipo_pendencia',
            'tag_erro', 'last_movement_full', 'data_pedido', 'data_pedido_original',
            'id_pedido_original', 'nome_cliente_original', 'status', 'transferida_para',
            'transferida_em', 'transferida_por', 'ativo', 'data_transferencia_final',
            'transferida_data'
        ];

        foreach ($input as $campo => $valor) {
            if (!in_array($campo, $camposPermitidos)) continue;
            $setParts[] = "$campo = ?";
            $params[] = $valor;
        }

        if (empty($setParts)) {
            http_response_code(400);
            echo json_encode(['error' => 'Nenhum campo válido para atualizar']);
            exit();
        }

        $params[] = $id;
        $query = "UPDATE pendencias SET " . implode(', ', $setParts) . " WHERE id = ?";

        $stmt = $pdo->prepare($query);
        $stmt->execute($params);

        $stmt = $pdo->prepare("SELECT * FROM pendencias WHERE id = ?");
        $stmt->execute([$id]);
        $data = $stmt->fetch();

        echo json_encode($data);

    } catch (Exception $e) {
        http_response_code(500);
        echo json_encode(['error' => $e->getMessage()]);
    }
    exit();
}

// ============================================================
// 📋 ROTA: GET /config_menus
// ============================================================

if ($method === 'GET' && $path === 'config_menus') {
    try {
        $stmt = $pdo->prepare("SELECT valor FROM config_menus WHERE chave = 'layout_menus'");
        $stmt->execute();
        $data = $stmt->fetch();
        
        if ($data) {
            echo json_encode(['success' => true, 'layout' => json_decode($data['valor'], true)]);
        } else {
            echo json_encode(['success' => false, 'error' => 'Layout não encontrado']);
        }
    } catch (Exception $e) {
        echo json_encode(['success' => false, 'error' => $e->getMessage()]);
    }
    exit();
}

// ============================================================
// 📝 ROTA: POST /config_menus
// ============================================================

if ($method === 'POST' && $path === 'config_menus') {
    cgp_exigirAdmin(); // NOVO: sem isso, qualquer um pelo F12 reescrevia o menu de todo mundo
    try {
        $input = json_decode(file_get_contents('php://input'), true);
        if (!$input || !isset($input['layout'])) {
            http_response_code(400);
            echo json_encode(['success' => false, 'error' => 'Layout é obrigatório']);
            exit();
        }

        $layoutJson = json_encode($input['layout']);
        $usuario = getUsuarioAtual();
        
        $stmt = $pdo->prepare("INSERT INTO config_menus (chave, valor, atualizado_por) 
                               VALUES ('layout_menus', ?, ?) 
                               ON DUPLICATE KEY UPDATE 
                               valor = ?, atualizado_por = ?, atualizado_em = NOW()");
        $stmt->execute([$layoutJson, $usuario, $layoutJson, $usuario]);
        
        echo json_encode(['success' => true, 'message' => 'Layout salvo com sucesso']);
    } catch (Exception $e) {
        http_response_code(500);
        echo json_encode(['success' => false, 'error' => $e->getMessage()]);
    }
    exit();
}

// ============================================================
// 🔧 ROTA NÃO ENCONTRADA
// ============================================================

http_response_code(404);
echo json_encode(['error' => 'Rota não encontrada: ' . $path]);