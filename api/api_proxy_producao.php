<?php
// ============================================================
// 🏭 API PRODUÇÃO PROXY - MINHA EMPRESA CGP (VERSÃO COMPLETA)
// ============================================================
// ESTE É UM PROXY QUE PERMITE ACESSO EXTERNO
// TODAS AS ROTAS DO API_PRODUCAO.PHP ORIGINAL ESTÃO AQUI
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
// 🔐 CONEXÃO COM O MYSQL (LOCAWEB)
// ============================================================
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/auth.php';
porteiro([], [], true);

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
// 📋 ROTA: GET /producoes (LISTAR TODAS COM FILTROS)
// ============================================================

if ($method === 'GET' && ($path === 'producoes' || $path === 'producoes/')) {
    try {
        $sql = "SELECT * FROM producao";
        $conditions = [];
        $params = [];
        
        // Filtro por data
        if (isset($_GET['data_inicio']) && isset($_GET['data_fim'])) {
            $conditions[] = "data_producao BETWEEN ? AND ?";
            $params[] = $_GET['data_inicio'];
            $params[] = $_GET['data_fim'];
        } elseif (isset($_GET['data'])) {
            $conditions[] = "data_producao = ?";
            $params[] = $_GET['data'];
        }
        
        // Filtro por status
        if (isset($_GET['status']) && !empty($_GET['status'])) {
            $conditions[] = "status = ?";
            $params[] = $_GET['status'];
        }
        
        // Filtro por cliente
        if (isset($_GET['cliente']) && !empty($_GET['cliente'])) {
            $conditions[] = "cliente LIKE ?";
            $params[] = '%' . $_GET['cliente'] . '%';
        }
        
        // Filtro por id_pedido
        if (isset($_GET['id_pedido']) && !empty($_GET['id_pedido'])) {
            $conditions[] = "id_pedido LIKE ?";
            $params[] = '%' . $_GET['id_pedido'] . '%';
        }
        
        // 🔥 Filtro por vendedor
        if (isset($_GET['vendedor']) && !empty($_GET['vendedor'])) {
            $conditions[] = "vendedor = ?";
            $params[] = $_GET['vendedor'];
        }
        
        if (!empty($conditions)) {
            $sql .= " WHERE " . implode(" AND ", $conditions);
        }
        
        $sql .= " ORDER BY data_producao DESC, id DESC";
        
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $data = $stmt->fetchAll();
        
        echo json_encode($data);
    } catch (Exception $e) {
        http_response_code(500);
        echo json_encode(['error' => $e->getMessage()]);
    }
    exit();
}

// ============================================================
// 📋 ROTA: GET /producoes/:id (BUSCAR UMA PRODUÇÃO ESPECÍFICA)
// ============================================================

if ($method === 'GET' && preg_match('/^producoes\/(\d+)$/', $path, $matches)) {
    try {
        $id = (int)$matches[1];
        
        $stmt = $pdo->prepare("SELECT * FROM producao WHERE id = ?");
        $stmt->execute([$id]);
        $data = $stmt->fetch();
        
        if (!$data) {
            http_response_code(404);
            echo json_encode(['error' => 'Produção não encontrada']);
            exit();
        }
        
        echo json_encode($data);
    } catch (Exception $e) {
        http_response_code(500);
        echo json_encode(['error' => $e->getMessage()]);
    }
    exit();
}

// ============================================================
// 📋 ROTA: GET /producoes/mes/:ano/:mes (BUSCAR POR MÊS)
// ============================================================

if ($method === 'GET' && preg_match('/^producoes\/mes\/(\d+)\/(\d+)$/', $path, $matches)) {
    try {
        $ano = (int)$matches[1];
        $mes = (int)$matches[2];
        
        $sql = "SELECT * FROM producao 
                WHERE YEAR(data_producao) = ? AND MONTH(data_producao) = ? 
                ORDER BY data_producao ASC, id ASC";
        $stmt = $pdo->prepare($sql);
        $stmt->execute([$ano, $mes]);
        $data = $stmt->fetchAll();
        
        echo json_encode($data);
    } catch (Exception $e) {
        http_response_code(500);
        echo json_encode(['error' => $e->getMessage()]);
    }
    exit();
}

// ============================================================
// 📋 ROTA: GET /producoes/status/:status (BUSCAR POR STATUS)
// ============================================================

if ($method === 'GET' && preg_match('/^producoes\/status\/(.+)$/', $path, $matches)) {
    try {
        $status = $matches[1];
        $statusValidos = ['NAO_INICIADO', 'PRODUZINDO', 'CONCLUIDO', 'PARADO', 'PAUSADO'];
        
        if (!in_array($status, $statusValidos)) {
            http_response_code(400);
            echo json_encode(['error' => 'Status inválido. Use: ' . implode(', ', $statusValidos)]);
            exit();
        }
        
        $stmt = $pdo->prepare("SELECT * FROM producao WHERE status = ? ORDER BY data_producao DESC, id DESC");
        $stmt->execute([$status]);
        $data = $stmt->fetchAll();
        
        echo json_encode($data);
    } catch (Exception $e) {
        http_response_code(500);
        echo json_encode(['error' => $e->getMessage()]);
    }
    exit();
}

// ============================================================
// 📋 ROTA: GET /producoes/cliente/:cliente (BUSCAR POR CLIENTE)
// ============================================================

if ($method === 'GET' && preg_match('/^producoes\/cliente\/(.+)$/', $path, $matches)) {
    try {
        $cliente = trim(urldecode($matches[1]));
        
        $stmt = $pdo->prepare("SELECT * FROM producao WHERE cliente LIKE ? ORDER BY data_producao DESC, id DESC");
        $stmt->execute(['%' . $cliente . '%']);
        $data = $stmt->fetchAll();
        
        echo json_encode($data);
    } catch (Exception $e) {
        http_response_code(500);
        echo json_encode(['error' => $e->getMessage()]);
    }
    exit();
}

// ============================================================
// 📋 ROTA: GET /producoes/estatisticas/mes/:ano/:mes (ESTATÍSTICAS DO MÊS)
// ============================================================

if ($method === 'GET' && preg_match('/^producoes\/estatisticas\/mes\/(\d+)\/(\d+)$/', $path, $matches)) {
    try {
        $ano = (int)$matches[1];
        $mes = (int)$matches[2];
        
        $sql = "SELECT 
                    COUNT(*) as total_pedidos,
                    SUM(montagem) as total_montagem,
                    SUM(usinagem) as total_usinagem,
                    SUM(corte) as total_corte,
                    SUM(montagem + usinagem + corte) as total_producao,
                    SUM(CASE WHEN status = 'CONCLUIDO' THEN 1 ELSE 0 END) as concluidos,
                    SUM(CASE WHEN status = 'PRODUZINDO' THEN 1 ELSE 0 END) as produzindo,
                    SUM(CASE WHEN status = 'NAO_INICIADO' THEN 1 ELSE 0 END) as nao_iniciados,
                    SUM(CASE WHEN status = 'PARADO' THEN 1 ELSE 0 END) as parados,
                    SUM(CASE WHEN status = 'PAUSADO' THEN 1 ELSE 0 END) as pausados,
                    COUNT(DISTINCT data_producao) as dias_com_producao,
                    SUM(CASE WHEN data_producao = CURDATE() THEN 1 ELSE 0 END) as producao_hoje,
                    COUNT(DISTINCT vendedor) as total_vendedores
                FROM producao 
                WHERE YEAR(data_producao) = ? AND MONTH(data_producao) = ?";
        $stmt = $pdo->prepare($sql);
        $stmt->execute([$ano, $mes]);
        $data = $stmt->fetch();
        
        // Adicionar valores padrão para campos nulos
        foreach ($data as $key => $value) {
            if ($value === null) {
                $data[$key] = 0;
            }
        }
        
        echo json_encode($data);
    } catch (Exception $e) {
        http_response_code(500);
        echo json_encode(['error' => $e->getMessage()]);
    }
    exit();
}

// ============================================================
// 📝 ROTA: POST /producoes (CRIAR PRODUÇÃO - COM created_by E VENDEDOR)
// ============================================================

if ($method === 'POST' && $path === 'producoes') {
    try {
        $input = json_decode(file_get_contents('php://input'), true);
        
        if (!$input) {
            http_response_code(400);
            echo json_encode(['error' => 'Dados inválidos']);
            exit();
        }
        
        // Validação
        $required = ['data_producao', 'id_pedido', 'cliente'];
        foreach ($required as $field) {
            if (empty($input[$field])) {
                http_response_code(400);
                echo json_encode(['error' => "Campo '{$field}' é obrigatório"]);
                exit();
            }
        }
        
        $data_producao = $input['data_producao'];
        $id_pedido = trim($input['id_pedido']);
        $cliente = trim($input['cliente']);
        $montagem = isset($input['montagem']) ? (int)$input['montagem'] : 0;
        $usinagem = isset($input['usinagem']) ? (int)$input['usinagem'] : 0;
        $corte = isset($input['corte']) ? (int)$input['corte'] : 0;
        $status = isset($input['status']) ? $input['status'] : 'NAO_INICIADO';
        $created_by = isset($input['created_by']) ? trim($input['created_by']) : 'SISTEMA';
        $vendedor = isset($input['vendedor']) ? trim($input['vendedor']) : null;
        
        // Validar status
        $statusValidos = ['NAO_INICIADO', 'PRODUZINDO', 'CONCLUIDO', 'PARADO', 'PAUSADO'];
        if (!in_array($status, $statusValidos)) {
            $status = 'NAO_INICIADO';
        }
        
        // Criar histórico inicial
        $history = [
            [
                'status' => $status,
                'data_hora' => date('Y-m-d H:i:s'),
                'usuario' => $created_by
            ]
        ];
        
        $sql = "INSERT INTO producao (data_producao, id_pedido, cliente, montagem, usinagem, corte, status, status_history, created_by, updated_by, vendedor) 
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)";
        $stmt = $pdo->prepare($sql);
        $stmt->execute([
            $data_producao, 
            $id_pedido, 
            $cliente, 
            $montagem, 
            $usinagem, 
            $corte, 
            $status,
            json_encode($history),
            $created_by,
            $created_by,
            $vendedor
        ]);
        $id = $pdo->lastInsertId();
        
        // Buscar o registro criado
        $stmt = $pdo->prepare("SELECT * FROM producao WHERE id = ?");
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
// 📝 ROTA: POST /producoes/importar (IMPORTAÇÃO EM MASSA - COM VENDEDOR)
// ============================================================

if ($method === 'POST' && $path === 'producoes/importar') {
    try {
        $input = json_decode(file_get_contents('php://input'), true);
        
        if (!$input || !isset($input['itens']) || !is_array($input['itens'])) {
            http_response_code(400);
            echo json_encode(['error' => 'Dados inválidos. Envie um array de itens em "itens"']);
            exit();
        }
        
        $itens = $input['itens'];
        $importados = 0;
        $erros = 0;
        $errosDetalhes = [];
        
        $sql = "INSERT INTO producao (data_producao, id_pedido, cliente, montagem, usinagem, corte, status, created_by, updated_by, vendedor) 
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)";
        $stmt = $pdo->prepare($sql);
        
        $pdo->beginTransaction();
        
        foreach ($itens as $item) {
            try {
                if (empty($item['data_producao']) || empty($item['id_pedido']) || empty($item['cliente'])) {
                    $erros++;
                    $errosDetalhes[] = 'Item com dados obrigatórios faltando: ' . json_encode($item);
                    continue;
                }
                
                $data_producao = $item['data_producao'];
                $id_pedido = trim($item['id_pedido']);
                $cliente = trim($item['cliente']);
                $montagem = isset($item['montagem']) ? (int)$item['montagem'] : 0;
                $usinagem = isset($item['usinagem']) ? (int)$item['usinagem'] : 0;
                $corte = isset($item['corte']) ? (int)$item['corte'] : 0;
                $status = isset($item['status']) ? $item['status'] : 'NAO_INICIADO';
                $created_by = isset($item['created_by']) ? trim($item['created_by']) : 'IMPORTACAO';
                $vendedor = isset($item['vendedor']) ? trim($item['vendedor']) : null;
                
                $statusValidos = ['NAO_INICIADO', 'PRODUZINDO', 'CONCLUIDO', 'PARADO', 'PAUSADO'];
                if (!in_array($status, $statusValidos)) {
                    $status = 'NAO_INICIADO';
                }
                
                $stmt->execute([
                    $data_producao, 
                    $id_pedido, 
                    $cliente, 
                    $montagem, 
                    $usinagem, 
                    $corte, 
                    $status,
                    $created_by,
                    $created_by,
                    $vendedor
                ]);
                $importados++;
            } catch (Exception $e) {
                $erros++;
                $errosDetalhes[] = 'Erro no item ' . ($importados + $erros + 1) . ': ' . $e->getMessage();
            }
        }
        
        $pdo->commit();
        
        http_response_code(200);
        echo json_encode([
            'success' => true,
            'importados' => $importados,
            'erros' => $erros,
            'detalhes_erros' => $errosDetalhes,
            'message' => "$importados itens importados, $erros erros"
        ]);
    } catch (Exception $e) {
        if (isset($pdo)) $pdo->rollBack();
        http_response_code(500);
        echo json_encode(['error' => $e->getMessage()]);
    }
    exit();
}

// ============================================================
// ✏️ ROTA: PUT /producoes/:id (ATUALIZAR PRODUÇÃO - COM VENDEDOR)
// ============================================================

if ($method === 'PUT' && preg_match('/^producoes\/(\d+)$/', $path, $matches)) {
    try {
        $id = (int)$matches[1];
        $input = json_decode(file_get_contents('php://input'), true);
        
        if (!$input) {
            http_response_code(400);
            echo json_encode(['error' => 'Dados inválidos']);
            exit();
        }
        
        // Verificar se existe
        $stmt = $pdo->prepare("SELECT * FROM producao WHERE id = ?");
        $stmt->execute([$id]);
        $existing = $stmt->fetch();
        
        if (!$existing) {
            http_response_code(404);
            echo json_encode(['error' => 'Produção não encontrada']);
            exit();
        }
        
        $fields = [];
        $values = [];
        
        $allowedFields = ['data_producao', 'id_pedido', 'cliente', 'montagem', 'usinagem', 'corte', 'status', 'vendedor'];
        foreach ($allowedFields as $field) {
            if (array_key_exists($field, $input)) {
                if ($field === 'id_pedido' || $field === 'cliente' || $field === 'vendedor') {
                    $fields[] = "$field = ?";
                    $values[] = trim($input[$field]);
                } elseif (in_array($field, ['montagem', 'usinagem', 'corte'])) {
                    $fields[] = "$field = ?";
                    $values[] = (int)$input[$field];
                } elseif ($field === 'status') {
                    $statusValidos = ['NAO_INICIADO', 'PRODUZINDO', 'CONCLUIDO', 'PARADO', 'PAUSADO'];
                    $fields[] = "$field = ?";
                    $values[] = in_array($input[$field], $statusValidos) ? $input[$field] : 'NAO_INICIADO';
                } else {
                    $fields[] = "$field = ?";
                    $values[] = $input[$field];
                }
            }
        }
        
        if (empty($fields)) {
            http_response_code(400);
            echo json_encode(['error' => 'Nenhum campo para atualizar']);
            exit();
        }
        
        $values[] = $id;
        $sql = "UPDATE producao SET " . implode(", ", $fields) . ", updated_at = NOW() WHERE id = ?";
        $stmt = $pdo->prepare($sql);
        $stmt->execute($values);
        
        // Buscar o registro atualizado
        $stmt = $pdo->prepare("SELECT * FROM producao WHERE id = ?");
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
// 🔄 ROTA: PATCH /producoes/:id (ATUALIZAÇÃO PARCIAL - COM updated_by E VENDEDOR)
// ============================================================

if ($method === 'PATCH' && preg_match('/^producoes\/(\d+)$/', $path, $matches)) {
    try {
        $id = (int)$matches[1];
        $input = json_decode(file_get_contents('php://input'), true);
        
        if (!$input || empty($input)) {
            http_response_code(400);
            echo json_encode(['error' => 'Dados inválidos']);
            exit();
        }
        
        // Verificar se existe
        $stmt = $pdo->prepare("SELECT * FROM producao WHERE id = ?");
        $stmt->execute([$id]);
        $existing = $stmt->fetch();
        
        if (!$existing) {
            http_response_code(404);
            echo json_encode(['error' => 'Produção não encontrada']);
            exit();
        }
        
        $fields = [];
        $values = [];
        
        // Campos permitidos para atualização direta
        $allowedFields = ['data_producao', 'id_pedido', 'cliente', 'montagem', 'usinagem', 'corte', 'status', 'vendedor'];
        
        foreach ($allowedFields as $field) {
            if (array_key_exists($field, $input)) {
                if ($field === 'id_pedido' || $field === 'cliente' || $field === 'vendedor') {
                    $fields[] = "$field = ?";
                    $values[] = trim($input[$field]);
                } elseif (in_array($field, ['montagem', 'usinagem', 'corte'])) {
                    $fields[] = "$field = ?";
                    $values[] = (int)$input[$field];
                } elseif ($field === 'status') {
                    $statusValidos = ['NAO_INICIADO', 'PRODUZINDO', 'CONCLUIDO', 'PARADO', 'PAUSADO'];
                    $novoStatus = in_array($input[$field], $statusValidos) ? $input[$field] : 'NAO_INICIADO';
                    $fields[] = "$field = ?";
                    $values[] = $novoStatus;
                } else {
                    $fields[] = "$field = ?";
                    $values[] = $input[$field];
                }
            }
        }
        
        // 🔥 ATUALIZAR status_history (ADICIONAR AO HISTÓRICO)
        $updated_by = isset($input['updated_by']) ? trim($input['updated_by']) : 'SISTEMA';
        
        if (isset($input['status']) && $input['status'] !== $existing['status']) {
            $history = [];
            if ($existing['status_history']) {
                $history = json_decode($existing['status_history'], true);
                if (!is_array($history)) $history = [];
            }
            
            $history[] = [
                'status' => $input['status'],
                'data_hora' => date('Y-m-d H:i:s'),
                'usuario' => $updated_by
            ];
            
            $fields[] = "status_history = ?";
            $values[] = json_encode($history);
        }
        
        // 🔥 ATUALIZAR updated_by
        $fields[] = "updated_by = ?";
        $values[] = $updated_by;
        
        if (empty($fields)) {
            http_response_code(400);
            echo json_encode(['error' => 'Nenhum campo para atualizar']);
            exit();
        }
        
        // 🔥 ATUALIZAR updated_at SEMPRE
        $fields[] = "updated_at = NOW()";
        
        $values[] = $id;
        $sql = "UPDATE producao SET " . implode(", ", $fields) . " WHERE id = ?";
        $stmt = $pdo->prepare($sql);
        $stmt->execute($values);
        
        // Buscar o registro atualizado
        $stmt = $pdo->prepare("SELECT * FROM producao WHERE id = ?");
        $stmt->execute([$id]);
        $data = $stmt->fetch();
        
        http_response_code(200);
        echo json_encode($data);
        
    } catch (Exception $e) {
        http_response_code(500);
        echo json_encode(['error' => $e->getMessage()]);
    }
    exit();
}

// ============================================================
// 🗑️ ROTA: DELETE /producoes/:id (EXCLUIR PRODUÇÃO)
// ============================================================

if ($method === 'DELETE' && preg_match('/^producoes\/(\d+)$/', $path, $matches)) {
    try {
        $id = (int)$matches[1];
        
        // Verificar se existe
        $stmt = $pdo->prepare("SELECT * FROM producao WHERE id = ?");
        $stmt->execute([$id]);
        $existing = $stmt->fetch();
        
        if (!$existing) {
            http_response_code(404);
            echo json_encode(['error' => 'Produção não encontrada']);
            exit();
        }
        
        $stmt = $pdo->prepare("DELETE FROM producao WHERE id = ?");
        $stmt->execute([$id]);
        
        echo json_encode(['success' => true, 'message' => 'Produção excluída com sucesso', 'id' => $id]);
    } catch (Exception $e) {
        http_response_code(500);
        echo json_encode(['error' => $e->getMessage()]);
    }
    exit();
}

// ============================================================
// 🗑️ ROTA: DELETE /producoes (EXCLUIR MÚLTIPLAS)
// ============================================================

if ($method === 'DELETE' && $path === 'producoes') {
    try {
        $input = json_decode(file_get_contents('php://input'), true);
        
        if (!$input || empty($input)) {
            http_response_code(400);
            echo json_encode(['error' => 'Dados inválidos']);
            exit();
        }
        
        $conditions = [];
        $values = [];
        
        if (isset($input['data_producao'])) {
            $conditions[] = "data_producao = ?";
            $values[] = $input['data_producao'];
        }
        
        if (isset($input['id_pedido'])) {
            $conditions[] = "id_pedido = ?";
            $values[] = $input['id_pedido'];
        }
        
        if (isset($input['status'])) {
            $conditions[] = "status = ?";
            $values[] = $input['status'];
        }
        
        if (isset($input['cliente'])) {
            $conditions[] = "cliente = ?";
            $values[] = $input['cliente'];
        }
        
        if (isset($input['vendedor'])) {
            $conditions[] = "vendedor = ?";
            $values[] = $input['vendedor'];
        }
        
        if (isset($input['ids']) && is_array($input['ids'])) {
            $placeholders = implode(',', array_fill(0, count($input['ids']), '?'));
            $conditions[] = "id IN ($placeholders)";
            $values = array_merge($values, $input['ids']);
        }
        
        if (empty($conditions)) {
            http_response_code(400);
            echo json_encode(['error' => 'É necessário especificar um filtro para exclusão em massa']);
            exit();
        }
        
        $sql = "DELETE FROM producao WHERE " . implode(" AND ", $conditions);
        $stmt = $pdo->prepare($sql);
        $stmt->execute($values);
        $deleted = $stmt->rowCount();
        
        echo json_encode(['success' => true, 'deleted' => $deleted, 'message' => "$deleted produção(ões) excluída(s)"]);
    } catch (Exception $e) {
        http_response_code(500);
        echo json_encode(['error' => $e->getMessage()]);
    }
    exit();
}

// ============================================================
// 📊 ROTA: GET /producoes/dashboard (DADOS DO DASHBOARD GERAL)
// ============================================================

if ($method === 'GET' && $path === 'producoes/dashboard') {
    try {
        $sql = "SELECT 
                    COUNT(*) as total_producoes,
                    SUM(montagem) as total_montagem,
                    SUM(usinagem) as total_usinagem,
                    SUM(corte) as total_corte,
                    SUM(montagem + usinagem + corte) as total_producao,
                    SUM(CASE WHEN status = 'CONCLUIDO' THEN 1 ELSE 0 END) as total_concluidos,
                    SUM(CASE WHEN status = 'PRODUZINDO' THEN 1 ELSE 0 END) as total_produzindo,
                    SUM(CASE WHEN status = 'NAO_INICIADO' THEN 1 ELSE 0 END) as total_nao_iniciados,
                    SUM(CASE WHEN status = 'PARADO' THEN 1 ELSE 0 END) as total_parados,
                    SUM(CASE WHEN status = 'PAUSADO' THEN 1 ELSE 0 END) as total_pausados,
                    COUNT(DISTINCT data_producao) as dias_com_producao,
                    COUNT(DISTINCT vendedor) as total_vendedores
                FROM producao";
        $stmt = $pdo->query($sql);
        $data = $stmt->fetch();
        
        // Adicionar valores padrão
        foreach ($data as $key => $value) {
            if ($value === null) $data[$key] = 0;
        }
        
        echo json_encode($data);
    } catch (Exception $e) {
        http_response_code(500);
        echo json_encode(['error' => $e->getMessage()]);
    }
    exit();
}

// ============================================================
// 👤 ROTA: GET /vendedores (LISTAR TODOS DA TABELA VENDEDORES)
// ============================================================

if ($method === 'GET' && $path === 'vendedores') {
    try {
        // Verificar se a tabela existe
        try {
            $stmt = $pdo->query("SELECT 1 FROM vendedores LIMIT 1");
        } catch (Exception $e) {
            // Tabela não existe, criar
            $pdo->exec("CREATE TABLE IF NOT EXISTS vendedores (
                id INT AUTO_INCREMENT PRIMARY KEY,
                nome VARCHAR(100) NOT NULL UNIQUE,
                criado_em TIMESTAMP DEFAULT CURRENT_TIMESTAMP
            )");
        }
        
        $sql = "SELECT * FROM vendedores ORDER BY nome ASC";
        $stmt = $pdo->query($sql);
        $data = $stmt->fetchAll();
        
        echo json_encode([
            'success' => true,
            'vendedores' => $data,
            'total' => count($data)
        ]);
    } catch (Exception $e) {
        http_response_code(500);
        echo json_encode(['error' => $e->getMessage()]);
    }
    exit();
}

// ============================================================
// 👤 ROTA: GET /vendedores/from_producao (BUSCAR VENDEDORES ÚNICOS DA PRODUÇÃO)
// ============================================================

if ($method === 'GET' && $path === 'vendedores/from_producao') {
    try {
        $sql = "SELECT DISTINCT vendedor as nome FROM producao WHERE vendedor IS NOT NULL AND vendedor != '' ORDER BY vendedor ASC";
        $stmt = $pdo->query($sql);
        $data = $stmt->fetchAll();
        
        $vendedores = array_column($data, 'nome');
        
        echo json_encode([
            'success' => true,
            'vendedores' => $vendedores,
            'total' => count($vendedores),
            'fonte' => 'producao'
        ]);
    } catch (Exception $e) {
        http_response_code(500);
        echo json_encode(['error' => $e->getMessage()]);
    }
    exit();
}

// ============================================================
// 👤 ROTA: POST /vendedores (CRIAR VENDEDOR)
// ============================================================

if ($method === 'POST' && $path === 'vendedores') {
    try {
        $input = json_decode(file_get_contents('php://input'), true);
        
        if (!$input || empty($input['nome'])) {
            http_response_code(400);
            echo json_encode(['error' => 'Campo "nome" é obrigatório']);
            exit();
        }
        
        $nome = trim($input['nome']);
        
        // Verificar se a tabela existe
        try {
            $stmt = $pdo->query("SELECT 1 FROM vendedores LIMIT 1");
        } catch (Exception $e) {
            // Tabela não existe, criar
            $pdo->exec("CREATE TABLE IF NOT EXISTS vendedores (
                id INT AUTO_INCREMENT PRIMARY KEY,
                nome VARCHAR(100) NOT NULL UNIQUE,
                criado_em TIMESTAMP DEFAULT CURRENT_TIMESTAMP
            )");
        }
        
        // Verificar se já existe
        $stmt = $pdo->prepare("SELECT id FROM vendedores WHERE nome = ?");
        $stmt->execute([$nome]);
        if ($stmt->fetch()) {
            http_response_code(409);
            echo json_encode(['error' => 'Vendedor "' . $nome . '" já existe']);
            exit();
        }
        
        $sql = "INSERT INTO vendedores (nome) VALUES (?)";
        $stmt = $pdo->prepare($sql);
        $stmt->execute([$nome]);
        $id = $pdo->lastInsertId();
        
        // Buscar o vendedor criado
        $stmt = $pdo->prepare("SELECT * FROM vendedores WHERE id = ?");
        $stmt->execute([$id]);
        $vendedor = $stmt->fetch();
        
        echo json_encode([
            'success' => true,
            'message' => 'Vendedor adicionado com sucesso',
            'vendedor' => $vendedor
        ]);
    } catch (Exception $e) {
        http_response_code(500);
        echo json_encode(['error' => $e->getMessage()]);
    }
    exit();
}


// ============================================================
// 👤 ROTA: DELETE /vendedores (EXCLUIR VENDEDOR POR NOME)
// ============================================================

if ($method === 'DELETE' && $path === 'vendedores') {
    try {
        $input = json_decode(file_get_contents('php://input'), true);
        
        if (!$input || empty($input['nome'])) {
            http_response_code(400);
            echo json_encode(['error' => 'Campo "nome" é obrigatório']);
            exit();
        }
        
        $nome = trim($input['nome']);
        
        // Verificar se existe
        $stmt = $pdo->prepare("SELECT id FROM vendedores WHERE nome = ?");
        $stmt->execute([$nome]);
        if (!$stmt->fetch()) {
            http_response_code(404);
            echo json_encode(['error' => 'Vendedor "' . $nome . '" não encontrado']);
            exit();
        }
        
        $stmt = $pdo->prepare("DELETE FROM vendedores WHERE nome = ?");
        $stmt->execute([$nome]);
        
        echo json_encode([
            'success' => true,
            'message' => 'Vendedor "' . $nome . '" removido com sucesso'
        ]);
    } catch (Exception $e) {
        http_response_code(500);
        echo json_encode(['error' => $e->getMessage()]);
    }
    exit();
}

// ============================================================
// 📊 ROTA: GET /producoes/manual (BUSCAR DADOS MANUAIS)
// ============================================================

if ($method === 'GET' && $path === 'producoes/manual') {
    try {
        $ano = isset($_GET['ano']) ? (int)$_GET['ano'] : date('Y');
        
        $stmt = $pdo->prepare("SELECT * FROM producao_manual WHERE ano = ? ORDER BY mes");
        $stmt->execute([$ano]);
        $data = $stmt->fetchAll();
        
        // Formatar para array com índices por mês
        $resultado = [
            'M' => array_fill(0, 12, 0),
            'U' => array_fill(0, 12, 0),
            'C' => array_fill(0, 12, 0)
        ];
        
        foreach ($data as $row) {
            $mes = (int)$row['mes'] - 1; // MySQL vem 1-12, array 0-11
            if ($mes >= 0 && $mes < 12) {
                $resultado['M'][$mes] = (int)$row['montagem'];
                $resultado['U'][$mes] = (int)$row['usinagem'];
                $resultado['C'][$mes] = (int)$row['corte'];
            }
        }
        
        echo json_encode([
            'success' => true,
            'ano' => $ano,
            'dados' => $resultado,
            'fonte' => 'mysql'
        ]);
    } catch (Exception $e) {
        http_response_code(500);
        echo json_encode(['error' => $e->getMessage()]);
    }
    exit();
}

// ============================================================
// 📝 ROTA: POST /producoes/manual (SALVAR DADOS MANUAIS)
// ============================================================

if ($method === 'POST' && $path === 'producoes/manual') {
    try {
        $input = json_decode(file_get_contents('php://input'), true);
        if (!$input) {
            http_response_code(400);
            echo json_encode(['error' => 'Dados inválidos']);
            exit();
        }
        
        $ano = isset($input['ano']) ? (int)$input['ano'] : date('Y');
        $dados = isset($input['dados']) ? $input['dados'] : null;
        $atualizado_por = isset($input['atualizado_por']) ? trim($input['atualizado_por']) : 'SISTEMA';
        
        if (!$dados || !isset($dados['M']) || !isset($dados['U']) || !isset($dados['C'])) {
            http_response_code(400);
            echo json_encode(['error' => 'Dados inválidos. Envie M, U e C para cada mês.']);
            exit();
        }
        
        // Verificar se os arrays têm 12 posições
        if (count($dados['M']) !== 12 || count($dados['U']) !== 12 || count($dados['C']) !== 12) {
            http_response_code(400);
            echo json_encode(['error' => 'É necessário enviar 12 meses (0-11)']);
            exit();
        }
        
        $pdo->beginTransaction();
        
        $inserted = 0;
        $updated = 0;
        
        $sql_check = "SELECT id FROM producao_manual WHERE ano = ? AND mes = ?";
        $stmt_check = $pdo->prepare($sql_check);
        
        $sql_insert = "INSERT INTO producao_manual (ano, mes, montagem, usinagem, corte, atualizado_por) VALUES (?, ?, ?, ?, ?, ?)";
        $stmt_insert = $pdo->prepare($sql_insert);
        
        $sql_update = "UPDATE producao_manual SET montagem = ?, usinagem = ?, corte = ?, atualizado_por = ?, atualizado_em = NOW() WHERE id = ?";
        $stmt_update = $pdo->prepare($sql_update);
        
        for ($mes = 0; $mes < 12; $mes++) {
            $mesNum = $mes + 1; // MySQL usa 1-12
            $m = (int)$dados['M'][$mes];
            $u = (int)$dados['U'][$mes];
            $c = (int)$dados['C'][$mes];
            
            // Verificar se já existe
            $stmt_check->execute([$ano, $mesNum]);
            $existente = $stmt_check->fetch();
            
            if ($existente) {
                // Atualizar
                $stmt_update->execute([$m, $u, $c, $atualizado_por, $existente['id']]);
                $updated++;
            } else {
                // Inserir
                $stmt_insert->execute([$ano, $mesNum, $m, $u, $c, $atualizado_por]);
                $inserted++;
            }
        }
        
        $pdo->commit();
        
        echo json_encode([
            'success' => true,
            'ano' => $ano,
            'inserted' => $inserted,
            'updated' => $updated,
            'message' => "Dados manuais salvos com sucesso! ($inserted inseridos, $updated atualizados)"
        ]);
        
    } catch (Exception $e) {
        if (isset($pdo)) $pdo->rollBack();
        http_response_code(500);
        echo json_encode(['error' => $e->getMessage()]);
    }
    exit();
}

// ============================================================
// 🗑️ ROTA: DELETE /producoes/manual (RESETAR DADOS MANUAIS)
// ============================================================

if ($method === 'DELETE' && $path === 'producoes/manual') {
    try {
        $ano = isset($_GET['ano']) ? (int)$_GET['ano'] : date('Y');
        
        $stmt = $pdo->prepare("DELETE FROM producao_manual WHERE ano = ?");
        $stmt->execute([$ano]);
        $deleted = $stmt->rowCount();
        
        echo json_encode([
            'success' => true,
            'ano' => $ano,
            'deleted' => $deleted,
            'message' => "Dados manuais resetados com sucesso! ($deleted registros removidos)"
        ]);
        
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
echo json_encode(['error' => 'Rota de Produção não encontrada: ' . $path]);