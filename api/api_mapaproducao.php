<?php
// ============================================================
// API - MAPA DE PRODUÇÃO (Ordem de Produção da marcenaria Minha Empresa)
// Arquivo: /cgp/api_mapaproducao.php
// Catálogos (vendedores, máquinas, modelos de fechadura, caixilhos,
// serviços com preço) + as próprias Ordens de Produção geradas.
// ============================================================

header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, POST, PUT, DELETE, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization, X-Usuario');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') { http_response_code(200); exit; }

// ---- CONEXÃO (mesmo banco do Hub de Sugestões / Controle CGP) ----
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/auth.php';
porteiro();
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
    foreach (['vendedores', 'maquinas', 'fechaduras', 'caixilhos'] as $t) {
        $pdo->exec("CREATE TABLE IF NOT EXISTS `mapaproducao_$t` (
            `id` INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
            `nome` VARCHAR(150) NOT NULL,
            UNIQUE KEY `uniq_nome` (`nome`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    }

    $pdo->exec("CREATE TABLE IF NOT EXISTS `mapaproducao_servicos` (
        `id` INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
        `nome` VARCHAR(180) NOT NULL,
        `valor` DECIMAL(10,2) NOT NULL DEFAULT 0,
        `codigo` VARCHAR(30) DEFAULT NULL,
        UNIQUE KEY `uniq_nome` (`nome`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    // migração idempotente — banco já existente sem a coluna `codigo`
    try { $pdo->exec("ALTER TABLE `mapaproducao_servicos` ADD COLUMN `codigo` VARCHAR(30) DEFAULT NULL"); } catch (PDOException $e) { /* já existe */ }

    $pdo->exec("CREATE TABLE IF NOT EXISTS `mapaproducao_ordens` (
        `id` INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
        `numero_pedido` VARCHAR(30) NOT NULL,
        `cliente` VARCHAR(180) NOT NULL,
        `vendedor` VARCHAR(150) DEFAULT NULL,
        `data_geracao` VARCHAR(20) DEFAULT NULL,
        `itens` LONGTEXT NOT NULL,
        `total_paginas` INT DEFAULT 1,
        `status` VARCHAR(20) DEFAULT 'gerada',
        `criado_por` VARCHAR(100) DEFAULT NULL,
        `data_criacao` DATETIME DEFAULT CURRENT_TIMESTAMP,
        `data_atualizacao` DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        INDEX `idx_numero` (`numero_pedido`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    // migração idempotente — adiciona colunas novas em bancos já existentes
    foreach (["status VARCHAR(20) DEFAULT 'gerada'", "data_atualizacao DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP"] as $col) {
        try { $pdo->exec("ALTER TABLE `mapaproducao_ordens` ADD COLUMN $col"); } catch (PDOException $e) { /* já existe */ }
    }

    // Conferência de Medição/Pedido x OP — uma por número de pedido (upsert),
    // pra dar pra sair e voltar depois sem perder o que já foi conferido.
    $pdo->exec("CREATE TABLE IF NOT EXISTS `mapaproducao_conferencias` (
        `id` INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
        `numero_pedido` VARCHAR(30) NOT NULL,
        `cliente` VARCHAR(180) NOT NULL,
        `dados` LONGTEXT NOT NULL,
        `total_ambientes` INT DEFAULT 0,
        `ambientes_conferidos` INT DEFAULT 0,
        `criado_por` VARCHAR(100) DEFAULT NULL,
        `data_criacao` DATETIME DEFAULT CURRENT_TIMESTAMP,
        `data_atualizacao` DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        UNIQUE KEY `uniq_numero` (`numero_pedido`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
}
try { criarTabelas($pdo); } catch (PDOException $e) { /* já existem */ }

// ---- HELPERS ----
$method = $_SERVER['REQUEST_METHOD'];
$path = isset($_GET['route']) ? trim($_GET['route'], '/') : '';

function usuarioAtual() {
    return !empty($_SERVER['HTTP_X_USUARIO']) ? $_SERVER['HTTP_X_USUARIO'] : 'SISTEMA';
}
function body() { return json_decode(file_get_contents('php://input'), true) ?: []; }

// tabelas de catálogo simples (só nome) permitidas na rota /catalogos/:tipo
$CATALOGOS_PERMITIDOS = [
    'vendedores' => 'mapaproducao_vendedores',
    'maquinas'   => 'mapaproducao_maquinas',
    'fechaduras' => 'mapaproducao_fechaduras',
    'caixilhos'  => 'mapaproducao_caixilhos'
];

// ============================================================
// CATÁLOGOS SIMPLES (vendedores, máquinas, fechaduras, caixilhos)
// ============================================================

// GET /catalogos/:tipo
if ($method === 'GET' && preg_match('#^catalogos/([a-z]+)$#', $path, $m)) {
    $tipo = $m[1];
    if (!isset($CATALOGOS_PERMITIDOS[$tipo])) { http_response_code(404); echo json_encode(['error' => 'Catálogo inválido.']); exit; }
    $tabela = $CATALOGOS_PERMITIDOS[$tipo];
    $itens = $pdo->query("SELECT id, nome FROM `$tabela` ORDER BY nome ASC")->fetchAll();
    echo json_encode(['success' => true, 'itens' => $itens]);
    exit;
}

// POST /catalogos/:tipo   body: { nome }
if ($method === 'POST' && preg_match('#^catalogos/([a-z]+)$#', $path, $m)) {
    $tipo = $m[1];
    if (!isset($CATALOGOS_PERMITIDOS[$tipo])) { http_response_code(404); echo json_encode(['error' => 'Catálogo inválido.']); exit; }
    $tabela = $CATALOGOS_PERMITIDOS[$tipo];
    $d = body();
    $nome = trim($d['nome'] ?? '');
    if ($nome === '') { http_response_code(400); echo json_encode(['error' => 'Informe um nome.']); exit; }
    try {
        $st = $pdo->prepare("INSERT INTO `$tabela` (nome) VALUES (?)");
        $st->execute([$nome]);
        echo json_encode(['success' => true, 'id' => $pdo->lastInsertId()]);
    } catch (PDOException $e) {
        if ($e->getCode() === '23000') {
            // já existe — não é erro, só devolve como sucesso (idempotente)
            echo json_encode(['success' => true, 'ja_existia' => true]);
        } else {
            http_response_code(500); echo json_encode(['error' => 'Erro ao salvar: ' . $e->getMessage()]);
        }
    }
    exit;
}

// DELETE /catalogos/:tipo   body: { nome } ou { id }
if ($method === 'DELETE' && preg_match('#^catalogos/([a-z]+)$#', $path, $m)) {
    $tipo = $m[1];
    if (!isset($CATALOGOS_PERMITIDOS[$tipo])) { http_response_code(404); echo json_encode(['error' => 'Catálogo inválido.']); exit; }
    $tabela = $CATALOGOS_PERMITIDOS[$tipo];
    $d = body();
    if (!empty($d['id'])) {
        $st = $pdo->prepare("DELETE FROM `$tabela` WHERE id = ?");
        $st->execute([(int)$d['id']]);
    } else {
        $nome = trim($d['nome'] ?? '');
        if ($nome === '') { http_response_code(400); echo json_encode(['error' => 'Informe nome ou id.']); exit; }
        $st = $pdo->prepare("DELETE FROM `$tabela` WHERE nome = ?");
        $st->execute([$nome]);
    }
    echo json_encode(['success' => true]);
    exit;
}

// ============================================================
// SERVIÇOS (nome + valor)
// ============================================================

// GET /servicos
if ($method === 'GET' && $path === 'servicos') {
    $itens = $pdo->query("SELECT id, nome, valor, codigo FROM mapaproducao_servicos ORDER BY nome ASC")->fetchAll();
    echo json_encode(['success' => true, 'itens' => $itens]);
    exit;
}

// POST /servicos   body: { nome, valor, codigo? }
if ($method === 'POST' && $path === 'servicos') {
    $d = body();
    $nome = trim($d['nome'] ?? '');
    $valor = (float)($d['valor'] ?? 0);
    $codigo = trim($d['codigo'] ?? '');
    if ($nome === '') { http_response_code(400); echo json_encode(['error' => 'Informe o nome do serviço.']); exit; }
    try {
        $st = $pdo->prepare("INSERT INTO mapaproducao_servicos (nome, valor, codigo) VALUES (?, ?, ?)
            ON DUPLICATE KEY UPDATE valor = VALUES(valor), codigo = IF(VALUES(codigo) = '', codigo, VALUES(codigo))");
        $st->execute([$nome, $valor, $codigo]);
        echo json_encode(['success' => true]);
    } catch (PDOException $e) {
        http_response_code(500); echo json_encode(['error' => 'Erro ao salvar: ' . $e->getMessage()]);
    }
    exit;
}

// PUT /servicos/:id   body: { nome, valor, codigo? }
if ($method === 'PUT' && preg_match('#^servicos/(\d+)$#', $path, $m)) {
    $d = body();
    $nome = trim($d['nome'] ?? '');
    $valor = (float)($d['valor'] ?? 0);
    $codigo = trim($d['codigo'] ?? '');
    if ($nome === '') { http_response_code(400); echo json_encode(['error' => 'Informe o nome do serviço.']); exit; }
    $st = $pdo->prepare("UPDATE mapaproducao_servicos SET nome = ?, valor = ?, codigo = ? WHERE id = ?");
    $st->execute([$nome, $valor, $codigo, (int)$m[1]]);
    echo json_encode(['success' => true]);
    exit;
}

// DELETE /servicos/:id
if ($method === 'DELETE' && preg_match('#^servicos/(\d+)$#', $path, $m)) {
    $pdo->prepare("DELETE FROM mapaproducao_servicos WHERE id = ?")->execute([(int)$m[1]]);
    echo json_encode(['success' => true]);
    exit;
}

// POST /servicos/importar   multipart/form-data: arquivo (.xlsx) com colunas NOME + VALOR
if ($method === 'POST' && $path === 'servicos/importar') {
    if (empty($_FILES['arquivo']) || $_FILES['arquivo']['error'] !== UPLOAD_ERR_OK) {
        http_response_code(400); echo json_encode(['error' => 'Envie um arquivo .xlsx válido.']); exit;
    }
    $nomeArquivo = $_FILES['arquivo']['name'];
    if (strtolower(pathinfo($nomeArquivo, PATHINFO_EXTENSION)) !== 'xlsx') {
        http_response_code(400); echo json_encode(['error' => 'O arquivo precisa ser .xlsx']); exit;
    }

    $linhas = lerXlsxServicos($_FILES['arquivo']['tmp_name']);
    if ($linhas === false) {
        http_response_code(400); echo json_encode(['error' => 'Não consegui ler o arquivo. Verifique se é um .xlsx válido.']); exit;
    }

    // codigo = '' não apaga um código já cadastrado (útil pra reimportar só
    // pra atualizar o ID, sem precisar repetir os IDs de tudo de novo).
    $st = $pdo->prepare("INSERT INTO mapaproducao_servicos (nome, valor, codigo) VALUES (?, ?, ?)
        ON DUPLICATE KEY UPDATE valor = VALUES(valor), codigo = IF(VALUES(codigo) = '', codigo, VALUES(codigo))");
    $importados = 0;
    foreach ($linhas as $l) {
        if ($l['nome'] === '') continue;
        $st->execute([$l['nome'], $l['valor'], $l['codigo']]);
        $importados++;
    }
    echo json_encode(['success' => true, 'importados' => $importados]);
    exit;
}

// Leitor de XLSX nativo (sem bibliotecas externas), igual ao usado em importar_clientes.php.
// Espera colunas NOME (ou SERVIÇO/SERVICO), VALOR (ou PREÇO/PRECO) e, opcionalmente,
// ID SERVIÇO (ou ID SERVICO/CÓDIGO/CODIGO/ID) — sem cabeçalho reconhecido,
// assume coluna 0 = nome e coluna 1 = valor, sem coluna de ID.
function lerXlsxServicos($arquivo) {
    $zip = new ZipArchive();
    if ($zip->open($arquivo) !== true) return false;

    $sharedStrings = [];
    $xml = $zip->getFromName('xl/sharedStrings.xml');
    if ($xml) {
        $dom = new DOMDocument();
        $dom->loadXML($xml);
        foreach ($dom->getElementsByTagName('t') as $index => $node) {
            $sharedStrings[$index] = $node->nodeValue;
        }
    }

    $xml = $zip->getFromName('xl/worksheets/sheet1.xml');
    $zip->close();
    if (!$xml) return false;

    $dom = new DOMDocument();
    $dom->loadXML($xml);
    $rows = $dom->getElementsByTagName('row');

    $colNome = 0;
    $colValor = 1;
    $colCodigo = null;
    $temCabecalho = false;
    $dados = [];
    $linhaNum = 0;

    foreach ($rows as $row) {
        $cells = $row->getElementsByTagName('c');
        $linha = [];
        foreach ($cells as $cell) {
            $valor = '';
            $tipo = $cell->getAttribute('t');
            $vNode = $cell->getElementsByTagName('v');
            if ($vNode->length > 0) {
                if ($tipo === 's') {
                    $idx = (int)$vNode->item(0)->nodeValue;
                    $valor = $sharedStrings[$idx] ?? '';
                } else {
                    $valor = $vNode->item(0)->nodeValue;
                }
            }
            $linha[] = trim($valor);
        }

        if ($linhaNum === 0) {
            foreach ($linha as $idx => $val) {
                $v = mb_strtoupper(trim($val));
                if (in_array($v, ['NOME', 'SERVIÇO', 'SERVICO'], true)) { $colNome = $idx; $temCabecalho = true; }
                if (in_array($v, ['VALOR', 'PREÇO', 'PRECO'], true)) { $colValor = $idx; $temCabecalho = true; }
                if (in_array($v, ['ID SERVIÇO', 'ID SERVICO', 'ID', 'CÓDIGO', 'CODIGO'], true)) { $colCodigo = $idx; $temCabecalho = true; }
            }
        }

        if ($linhaNum > 0 || !$temCabecalho) {
            $nome = trim($linha[$colNome] ?? '');
            $valorBruto = trim($linha[$colValor] ?? '0');
            $valorBruto = str_replace(['R$', ' '], '', $valorBruto);
            // aceita tanto "45,00" (vírgula decimal) quanto "45.00" (ponto decimal)
            if (strpos($valorBruto, ',') !== false) {
                $valorBruto = str_replace('.', '', $valorBruto);
                $valorBruto = str_replace(',', '.', $valorBruto);
            }
            $valor = is_numeric($valorBruto) ? (float)$valorBruto : 0;
            $codigo = $colCodigo !== null ? trim($linha[$colCodigo] ?? '') : '';
            if ($nome !== '') { $dados[] = ['nome' => $nome, 'valor' => $valor, 'codigo' => $codigo]; }
        }
        $linhaNum++;
    }

    return $dados;
}

// ============================================================
// ORDENS DE PRODUÇÃO GERADAS
// ============================================================

// POST /ordens   body: { id?, numero_pedido, cliente, vendedor, data_geracao, itens: [...], total_paginas, status? }
// Com "id" faz upsert (atualiza a ordem existente) — é o que permite salvar
// rascunhos incrementalmente sem duplicar registro a cada "Salvar".
if ($method === 'POST' && $path === 'ordens') {
    $d = body();
    $numero = trim($d['numero_pedido'] ?? '');
    $cliente = trim($d['cliente'] ?? '');
    if ($numero === '' || $cliente === '') {
        http_response_code(400); echo json_encode(['error' => 'Informe o número do pedido e o cliente.']); exit;
    }
    if (empty($d['itens']) || !is_array($d['itens'])) {
        http_response_code(400); echo json_encode(['error' => 'Adicione pelo menos um item.']); exit;
    }
    $status = in_array($d['status'] ?? 'gerada', ['rascunho', 'gerada'], true) ? $d['status'] : 'gerada';
    $id = !empty($d['id']) ? (int)$d['id'] : null;

    if ($id) {
        $st = $pdo->prepare("UPDATE mapaproducao_ordens SET
            numero_pedido = ?, cliente = ?, vendedor = ?, data_geracao = ?, itens = ?, total_paginas = ?, status = ?
            WHERE id = ?");
        $st->execute([
            $numero, $cliente, $d['vendedor'] ?? null, $d['data_geracao'] ?? null,
            json_encode($d['itens']), (int)($d['total_paginas'] ?? 1), $status, $id
        ]);
    } else {
        $st = $pdo->prepare("INSERT INTO mapaproducao_ordens
            (numero_pedido, cliente, vendedor, data_geracao, itens, total_paginas, status, criado_por)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?)");
        $st->execute([
            $numero, $cliente, $d['vendedor'] ?? null, $d['data_geracao'] ?? null,
            json_encode($d['itens']), (int)($d['total_paginas'] ?? 1), $status, usuarioAtual()
        ]);
        $id = $pdo->lastInsertId();
    }
    echo json_encode(['success' => true, 'id' => $id]);
    exit;
}

// GET /ordens   (lista resumida, mais recentes primeiro)
if ($method === 'GET' && $path === 'ordens') {
    $itens = $pdo->query("SELECT id, numero_pedido, cliente, vendedor, data_geracao, status, criado_por, data_criacao, data_atualizacao
        FROM mapaproducao_ordens ORDER BY id DESC LIMIT 200")->fetchAll();
    echo json_encode(['success' => true, 'itens' => $itens]);
    exit;
}

// GET /ordens/:id   (completa, para reimpressão)
if ($method === 'GET' && preg_match('#^ordens/(\d+)$#', $path, $m)) {
    $st = $pdo->prepare("SELECT * FROM mapaproducao_ordens WHERE id = ?");
    $st->execute([(int)$m[1]]);
    $ordem = $st->fetch();
    if (!$ordem) { http_response_code(404); echo json_encode(['error' => 'Ordem não encontrada.']); exit; }
    $ordem['itens'] = json_decode($ordem['itens'], true) ?: [];
    echo json_encode(['success' => true, 'ordem' => $ordem]);
    exit;
}

// ============================================================
// CONFERÊNCIA (Medição/Pedido x OP) — salva por número de pedido, pra
// dar pra fechar e voltar depois sem perder o progresso já conferido.
// ============================================================

// POST /conferencias   body: { numero_pedido, cliente, medicao, sensio, op, estado }
// Upsert por numero_pedido (ON DUPLICATE KEY UPDATE) — chamada só UMA vez,
// logo depois de comparar os PDFs (o payload com medicao/sensio/op pode
// passar de 50KB num pedido grande). Marcar/desmarcar checkbox depois disso
// usa a rota leve /conferencias/:numero/estado, que manda só o estadinho.
if ($method === 'POST' && $path === 'conferencias') {
    $d = body();
    $numero = trim($d['numero_pedido'] ?? '');
    $cliente = trim($d['cliente'] ?? '');
    if ($numero === '') { http_response_code(400); echo json_encode(['error' => 'Não achei o número do pedido no PDF pra identificar essa conferência.']); exit; }
    $dados = [
        'medicao' => $d['medicao'] ?? null,
        'sensio' => $d['sensio'] ?? null,
        'op' => $d['op'] ?? null,
        'estado' => $d['estado'] ?? null,
    ];
    $totalAmbientes = (int)($d['total_ambientes'] ?? 0);
    $ambientesConferidos = (int)($d['ambientes_conferidos'] ?? 0);
    try {
        $st = $pdo->prepare("INSERT INTO mapaproducao_conferencias
            (numero_pedido, cliente, dados, total_ambientes, ambientes_conferidos, criado_por)
            VALUES (?, ?, ?, ?, ?, ?)
            ON DUPLICATE KEY UPDATE
                cliente = VALUES(cliente), dados = VALUES(dados),
                total_ambientes = VALUES(total_ambientes), ambientes_conferidos = VALUES(ambientes_conferidos)");
        $st->execute([$numero, $cliente ?: '(sem nome)', json_encode($dados), $totalAmbientes, $ambientesConferidos, usuarioAtual()]);
        echo json_encode(['success' => true]);
    } catch (PDOException $e) {
        http_response_code(500); echo json_encode(['error' => 'Erro ao salvar conferência: ' . $e->getMessage()]);
    }
    exit;
}

// POST /conferencias/:numero_pedido/estado   body: { estado, ambientes_conferidos }
// Autosave leve (só o array de checkboxes marcados, uns poucos KB) — chamada
// a cada checkbox marcado/desmarcado, sem reenviar medicao/sensio/op de novo.
if ($method === 'POST' && preg_match('#^conferencias/(.+)/estado$#', $path, $m)) {
    $numero = urldecode($m[1]);
    $d = body();
    // atualiza só o campo "estado" dentro do JSON de dados + o contador, sem
    // tocar em medicao/sensio/op (que só mudam ao comparar de novo)
    $st = $pdo->prepare("SELECT dados FROM mapaproducao_conferencias WHERE numero_pedido = ?");
    $st->execute([$numero]);
    $row = $st->fetch();
    if (!$row) { http_response_code(404); echo json_encode(['error' => 'Essa conferência ainda não foi salva — compare os PDFs primeiro.']); exit; }
    $dados = json_decode($row['dados'], true) ?: [];
    $dados['estado'] = $d['estado'] ?? null;
    $ambientesConferidos = (int)($d['ambientes_conferidos'] ?? 0);
    try {
        $up = $pdo->prepare("UPDATE mapaproducao_conferencias SET dados = ?, ambientes_conferidos = ? WHERE numero_pedido = ?");
        $up->execute([json_encode($dados), $ambientesConferidos, $numero]);
        echo json_encode(['success' => true]);
    } catch (PDOException $e) {
        http_response_code(500); echo json_encode(['error' => 'Erro ao salvar progresso: ' . $e->getMessage()]);
    }
    exit;
}

// GET /conferencias   (lista resumida, mais recentes primeiro)
if ($method === 'GET' && $path === 'conferencias') {
    $itens = $pdo->query("SELECT id, numero_pedido, cliente, total_ambientes, ambientes_conferidos, data_criacao, data_atualizacao
        FROM mapaproducao_conferencias ORDER BY data_atualizacao DESC LIMIT 200")->fetchAll();
    echo json_encode(['success' => true, 'itens' => $itens]);
    exit;
}

// GET /conferencias/:numero_pedido   (completa, pra retomar de onde parou)
if ($method === 'GET' && preg_match('#^conferencias/(.+)$#', $path, $m)) {
    $st = $pdo->prepare("SELECT * FROM mapaproducao_conferencias WHERE numero_pedido = ?");
    $st->execute([urldecode($m[1])]);
    $conf = $st->fetch();
    if (!$conf) { http_response_code(404); echo json_encode(['error' => 'Nenhuma conferência salva pra esse pedido.']); exit; }
    $conf['dados'] = json_decode($conf['dados'], true) ?: [];
    echo json_encode(['success' => true, 'conferencia' => $conf]);
    exit;
}

http_response_code(404);
echo json_encode(['error' => 'Rota não encontrada: ' . $method . ' ' . $path]);
