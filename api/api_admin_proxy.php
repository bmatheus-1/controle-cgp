<?php
// ============================================================
// 🔐 API ADMIN - MINHA EMPRESA CGP (MYSQL)
// ============================================================
// ROTAS DISPONÍVEIS:
// - GET /admin/usuarios
// - POST /admin/usuarios
// - PUT /admin/usuarios/:id
// - DELETE /admin/usuarios/:id
// - PATCH /admin/usuarios/:id/senha
// - POST /admin/permissoes
// - DELETE /admin/permissoes/:usuario_id
// - GET /admin/permissoes/:usuario_id
// ============================================================

header('Content-Type: application/json');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, POST, PUT, DELETE, PATCH, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization, X-Usuario, X-Requested-With');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit();
}

// ============================================================
// 🔐 CONEXÃO COM O MYSQL (LOCAWEB)
// ============================================================
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/auth.php';
porteiro([], ['#.#'], true);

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

// ============================================================
// 📋 ROTA: GET /admin/usuarios (LISTAR TODOS)
// ============================================================

if ($method === 'GET' && ($path === 'admin/usuarios' || $path === 'admin/usuarios/')) {
    try {
        $stmt = $pdo->query("SELECT id, nome, email, role, ativo, created_at, updated_at FROM usuarios_sistema ORDER BY nome");
        $data = $stmt->fetchAll();
        echo json_encode($data);
    } catch (Exception $e) {
        http_response_code(500);
        echo json_encode(['error' => $e->getMessage()]);
    }
    exit();
}

// ============================================================
// 📋 ROTA: GET /admin/usuarios/:id (BUSCAR UM)
// ============================================================

if ($method === 'GET' && preg_match('/^admin\/usuarios\/(\d+)$/', $path, $matches)) {
    try {
        $id = $matches[1];
        $stmt = $pdo->prepare("SELECT id, nome, email, role, ativo, created_at, updated_at FROM usuarios_sistema WHERE id = ?");
        $stmt->execute([$id]);
        $data = $stmt->fetch();
        
        echo json_encode($data ?: null);
    } catch (Exception $e) {
        http_response_code(500);
        echo json_encode(['error' => $e->getMessage()]);
    }
    exit();
}

// ============================================================
// 📝 ROTA: POST /admin/usuarios (CRIAR USUÁRIO)
// ============================================================

if ($method === 'POST' && $path === 'admin/usuarios') {
    try {
        $input = json_decode(file_get_contents('php://input'), true);
        if (!$input || !isset($input['nome']) || !isset($input['senha_hash'])) {
            http_response_code(400);
            echo json_encode(['error' => 'Nome e senha são obrigatórios']);
            exit();
        }
        
        // Verificar se já existe
        $stmt = $pdo->prepare("SELECT id FROM usuarios_sistema WHERE nome = ?");
        $stmt->execute([strtoupper(trim($input['nome']))]);
        if ($stmt->fetch()) {
            http_response_code(409);
            echo json_encode(['error' => 'Usuário já existe']);
            exit();
        }
        
        $query = "INSERT INTO usuarios_sistema (nome, email, senha_hash, role, ativo, created_at, updated_at)
                  VALUES (?, ?, ?, ?, ?, NOW(), NOW())";
        
        $stmt = $pdo->prepare($query);
        $stmt->execute([
            strtoupper(trim($input['nome'])),
            $input['email'] ?? '',
            $input['senha_hash'],
            $input['role'] ?? 'user',
            isset($input['ativo']) ? (int)$input['ativo'] : 1
        ]);
        
        $id = $pdo->lastInsertId();
        
        $stmt = $pdo->prepare("SELECT id, nome, email, role, ativo, created_at, updated_at FROM usuarios_sistema WHERE id = ?");
        $stmt->execute([$id]);
        $data = $stmt->fetch();
        
        http_response_code(201);
        echo json_encode($data);
    } catch (Exception $e) {
        http_response_code(500);
        echo json_encode(['error' => $e->getMessage()]);
    }
    exit();
}

// ============================================================
// ✏️ ROTA: PUT /admin/usuarios/:id (ATUALIZAR USUÁRIO)
// ============================================================

if ($method === 'PUT' && preg_match('/^admin\/usuarios\/(\d+)$/', $path, $matches)) {
    try {
        $id = $matches[1];
        $input = json_decode(file_get_contents('php://input'), true);
        if (!$input) {
            http_response_code(400);
            echo json_encode(['error' => 'Dados inválidos']);
            exit();
        }
        
        // Verificar se é o ADMIN (não pode mudar role)
        $stmt = $pdo->prepare("SELECT nome FROM usuarios_sistema WHERE id = ?");
        $stmt->execute([$id]);
        $user = $stmt->fetch();
        
        if ($user && strtoupper($user['nome']) === 'ADMIN') {
            // ADMIN só pode mudar email, não role
            $query = "UPDATE usuarios_sistema SET 
                      email = ?, updated_at = NOW()
                      WHERE id = ?";
            $stmt = $pdo->prepare($query);
            $stmt->execute([
                $input['email'] ?? '',
                $id
            ]);
        } else {
            $query = "UPDATE usuarios_sistema SET 
                      nome = ?, email = ?, role = ?, ativo = ?, updated_at = NOW()
                      WHERE id = ?";
            
            $stmt = $pdo->prepare($query);
            $stmt->execute([
                strtoupper(trim($input['nome'])),
                $input['email'] ?? '',
                $input['role'] ?? 'user',
                isset($input['ativo']) ? (int)$input['ativo'] : 1,
                $id
            ]);
        }
        
        $stmt = $pdo->prepare("SELECT id, nome, email, role, ativo, created_at, updated_at FROM usuarios_sistema WHERE id = ?");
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
// 🗑️ ROTA: DELETE /admin/usuarios/:id (EXCLUIR USUÁRIO)
// ============================================================

if ($method === 'DELETE' && preg_match('/^admin\/usuarios\/(\d+)$/', $path, $matches)) {
    try {
        $id = $matches[1];
        
        // Verificar se não é o ADMIN
        $stmt = $pdo->prepare("SELECT nome FROM usuarios_sistema WHERE id = ?");
        $stmt->execute([$id]);
        $user = $stmt->fetch();
        
        if ($user && strtoupper($user['nome']) === 'ADMIN') {
            http_response_code(403);
            echo json_encode(['error' => 'Não é possível excluir o usuário ADMIN']);
            exit();
        }
        
        // Remover permissões primeiro
        $stmt = $pdo->prepare("DELETE FROM permissoes_usuarios WHERE usuario_id = ?");
        $stmt->execute([$id]);
        
        // Depois remover o usuário
        $stmt = $pdo->prepare("DELETE FROM usuarios_sistema WHERE id = ?");
        $stmt->execute([$id]);
        
        echo json_encode(['success' => true]);
    } catch (Exception $e) {
        http_response_code(500);
        echo json_encode(['error' => $e->getMessage()]);
    }
    exit();
}

// ============================================================
// 🔄 ROTA: PATCH /admin/usuarios/:id/senha (ALTERAR SENHA)
// ============================================================

if ($method === 'PATCH' && preg_match('/^admin\/usuarios\/(\d+)\/senha$/', $path, $matches)) {
    try {
        $id = $matches[1];
        $input = json_decode(file_get_contents('php://input'), true);
        
        if (!$input || !isset($input['senha_hash'])) {
            http_response_code(400);
            echo json_encode(['error' => 'senha_hash é obrigatório']);
            exit();
        }
        
        $query = "UPDATE usuarios_sistema SET senha_hash = ?, updated_at = NOW() WHERE id = ?";
        $stmt = $pdo->prepare($query);
        $stmt->execute([$input['senha_hash'], $id]);
        
        echo json_encode(['success' => true]);
    } catch (Exception $e) {
        http_response_code(500);
        echo json_encode(['error' => $e->getMessage()]);
    }
    exit();
}

// ============================================================
// 📋 ROTA: GET /admin/permissoes/:usuario_id (BUSCAR PERMISSÕES)
// ============================================================

if ($method === 'GET' && preg_match('/^admin\/permissoes\/(\d+)$/', $path, $matches)) {
    try {
        $usuario_id = $matches[1];
        // 🔥 ATUALIZADO: Buscar a coluna nivel_permissao
        $stmt = $pdo->prepare("SELECT modulo, ativo, nivel_permissao FROM permissoes_usuarios WHERE usuario_id = ?");
        $stmt->execute([$usuario_id]);
        $data = $stmt->fetchAll();
        
        echo json_encode($data);
    } catch (Exception $e) {
        http_response_code(500);
        echo json_encode(['error' => $e->getMessage()]);
    }
    exit();
}

// ============================================================
// 📝 ROTA: POST /admin/permissoes (SALVAR PERMISSÕES)
// ============================================================

if ($method === 'POST' && $path === 'admin/permissoes') {
    try {
        $input = json_decode(file_get_contents('php://input'), true);
        if (!$input || !isset($input['permissoes']) || !is_array($input['permissoes'])) {
            http_response_code(400);
            echo json_encode(['error' => 'Lista de permissões inválida']);
            exit();
        }
        
        $inseridos = 0;
        // 🔥 ATUALIZADO: Inserir a coluna nivel_permissao
        $stmt = $pdo->prepare("INSERT INTO permissoes_usuarios (usuario_id, modulo, ativo, nivel_permissao, created_at) VALUES (?, ?, ?, ?, NOW())");
        
        foreach ($input['permissoes'] as $permissao) {
            if (!isset($permissao['usuario_id']) || !isset($permissao['modulo'])) continue;
            
            $stmt->execute([
                $permissao['usuario_id'],
                $permissao['modulo'],
                isset($permissao['ativo']) ? (int)$permissao['ativo'] : 1,
                isset($permissao['nivel_permissao']) ? $permissao['nivel_permissao'] : 'view'
            ]);
            $inseridos++;
        }
        
        echo json_encode(['success' => true, 'inseridos' => $inseridos]);
    } catch (Exception $e) {
        http_response_code(500);
        echo json_encode(['error' => $e->getMessage()]);
    }
    exit();
}

// ============================================================
// 🗑️ ROTA: DELETE /admin/permissoes/:usuario_id (REMOVER PERMISSÕES)
// ============================================================

if ($method === 'DELETE' && preg_match('/^admin\/permissoes\/(\d+)$/', $path, $matches)) {
    try {
        $usuario_id = $matches[1];
        
        $stmt = $pdo->prepare("DELETE FROM permissoes_usuarios WHERE usuario_id = ?");
        $stmt->execute([$usuario_id]);
        
        echo json_encode(['success' => true]);
    } catch (Exception $e) {
        http_response_code(500);
        echo json_encode(['error' => $e->getMessage()]);
    }
    exit();
}

// ============================================================
// 🔧 ROTA NÃO ENCONTRADA
// ============================================================

http_response_code(404);
echo json_encode(['error' => 'Rota Admin não encontrada: ' . $path]);