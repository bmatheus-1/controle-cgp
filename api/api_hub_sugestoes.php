<?php
// ============================================================
// API - SISTEMA DE CHAMADOS / SUGESTÕES DE MELHORIA (HUB Minha Empresa)
// Arquivo: /cgp/api_hub_sugestoes.php
// Substitui o antigo SAC pós-venda. Tabela própria (hub_sugestoes).
// ============================================================

header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, POST, PUT, PATCH, DELETE, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization, X-Usuario, X-User-Role');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') { http_response_code(200); exit; }

// ---- ONDE FICA A PÁGINA aprovar.php ----
// Deixe '' para usar a mesma pasta desta API (padrão, tudo na Empresa).
// Para hospedar o aprovar.php em OUTRO domínio (ex: SEU-DOMINIO), coloque
// a base aqui: 'https://SEU-DOMINIO'  ->  o link fica SEU-DOMINIO/aprovar.php?t=...
define('APROVAR_BASE_URL', 'https://SEU-DOMINIO/cgp/api');

// ---- CONEXÃO ----
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/auth.php';
porteiro(['GET aprovacao_publica', 'POST aprovacao_publica']);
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
    $pdo->exec("CREATE TABLE IF NOT EXISTS `hub_sugestoes` (
        `id` VARCHAR(20) NOT NULL PRIMARY KEY,
        `titulo` VARCHAR(200) NOT NULL,
        `categoria` VARCHAR(60) DEFAULT NULL,
        `modulo` VARCHAR(120) DEFAULT NULL,
        `descricao` TEXT NOT NULL,
        `problema_atual` TEXT DEFAULT NULL,
        `beneficio` TEXT DEFAULT NULL,
        `prioridade` VARCHAR(20) DEFAULT 'media',
        `status` VARCHAR(30) DEFAULT 'aberta',
        `anexos` LONGTEXT DEFAULT NULL,
        `aprovado_por` VARCHAR(100) DEFAULT NULL,
        `aprovado_em` DATETIME DEFAULT NULL,
        `diretor_autorizou` VARCHAR(60) DEFAULT NULL,
        `autorizacao_img` LONGTEXT DEFAULT NULL,
        `aprovacao_sem_print` TINYINT(1) DEFAULT 0,
        `observacao_aprovacao` TEXT DEFAULT NULL,
        `reprovado_por` VARCHAR(100) DEFAULT NULL,
        `reprovado_em` DATETIME DEFAULT NULL,
        `motivo_reprovacao` TEXT DEFAULT NULL,
        `aprov_token` VARCHAR(80) DEFAULT NULL,
        `aprov_token_diretor` VARCHAR(60) DEFAULT NULL,
        `aprov_token_expira` DATETIME DEFAULT NULL,
        `aprov_token_usado` TINYINT(1) DEFAULT 0,
        `aprov_assinatura_img` LONGTEXT DEFAULT NULL,
        `aprov_ip` VARCHAR(64) DEFAULT NULL,
        `aprov_navegador` VARCHAR(255) DEFAULT NULL,
        `coord_token` VARCHAR(80) DEFAULT NULL,
        `coord_token_nome` VARCHAR(100) DEFAULT NULL,
        `coord_token_expira` DATETIME DEFAULT NULL,
        `coord_token_usado` TINYINT(1) DEFAULT 0,
        `coord_aprovado_por` VARCHAR(100) DEFAULT NULL,
        `coord_aprovado_em` DATETIME DEFAULT NULL,
        `coord_assinatura_img` LONGTEXT DEFAULT NULL,
        `coord_ip` VARCHAR(64) DEFAULT NULL,
        `coord_navegador` VARCHAR(255) DEFAULT NULL,
        `coord_observacao` TEXT DEFAULT NULL,
        `reprovado_etapa` VARCHAR(20) DEFAULT NULL,
        `enviado_ti_em` DATETIME DEFAULT NULL,
        `enviado_ti_por` VARCHAR(100) DEFAULT NULL,
        `data_criacao` DATETIME DEFAULT CURRENT_TIMESTAMP,
        `data_atualizacao` DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        `criado_por` VARCHAR(100) DEFAULT NULL,
        `atualizado_por` VARCHAR(100) DEFAULT NULL,
        `ativo` TINYINT(1) DEFAULT 1,
        INDEX `idx_status` (`status`),
        INDEX `idx_prioridade` (`prioridade`),
        INDEX `idx_ativo` (`ativo`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    $pdo->exec("CREATE TABLE IF NOT EXISTS `hub_feed` (
        `id` INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
        `sugestao_id` VARCHAR(20) NOT NULL,
        `usuario` VARCHAR(100) NOT NULL,
        `mensagem` TEXT NOT NULL,
        `data_criacao` DATETIME DEFAULT CURRENT_TIMESTAMP,
        INDEX `idx_sug` (`sugestao_id`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    $pdo->exec("CREATE TABLE IF NOT EXISTS `hub_historico` (
        `id` INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
        `sugestao_id` VARCHAR(20) NOT NULL,
        `usuario` VARCHAR(100) NOT NULL,
        `acao` VARCHAR(255) NOT NULL,
        `status_anterior` VARCHAR(30) DEFAULT NULL,
        `status_novo` VARCHAR(30) DEFAULT NULL,
        `data_criacao` DATETIME DEFAULT CURRENT_TIMESTAMP,
        INDEX `idx_sug` (`sugestao_id`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    // migração idempotente — adiciona colunas do link de assinatura em bancos já existentes
    $novasCols = [
        "aprov_token VARCHAR(80) DEFAULT NULL",
        "aprov_token_diretor VARCHAR(60) DEFAULT NULL",
        "aprov_token_expira DATETIME DEFAULT NULL",
        "aprov_token_usado TINYINT(1) DEFAULT 0",
        "aprov_assinatura_img LONGTEXT DEFAULT NULL",
        "aprov_ip VARCHAR(64) DEFAULT NULL",
        "aprov_navegador VARCHAR(255) DEFAULT NULL",
        "coord_token VARCHAR(80) DEFAULT NULL",
        "coord_token_nome VARCHAR(100) DEFAULT NULL",
        "coord_token_expira DATETIME DEFAULT NULL",
        "coord_token_usado TINYINT(1) DEFAULT 0",
        "coord_aprovado_por VARCHAR(100) DEFAULT NULL",
        "coord_aprovado_em DATETIME DEFAULT NULL",
        "coord_assinatura_img LONGTEXT DEFAULT NULL",
        "coord_ip VARCHAR(64) DEFAULT NULL",
        "coord_navegador VARCHAR(255) DEFAULT NULL",
        "coord_observacao TEXT DEFAULT NULL",
        "reprovado_etapa VARCHAR(20) DEFAULT NULL"
    ];
    foreach ($novasCols as $col) {
        try { $pdo->exec("ALTER TABLE `hub_sugestoes` ADD COLUMN $col"); } catch (PDOException $e) { /* já existe */ }
    }
}
try { criarTabelas($pdo); } catch (PDOException $e) { /* ignora se já existem */ }

// ---- HELPERS ----
$method = $_SERVER['REQUEST_METHOD'];
$path = isset($_GET['route']) ? trim($_GET['route'], '/') : '';

function usuarioAtual() {
    return !empty($_SERVER['HTTP_X_USUARIO']) ? $_SERVER['HTTP_X_USUARIO'] : 'SISTEMA';
}
function usuarioRole() {
    return !empty($_SERVER['HTTP_X_USER_ROLE']) ? strtolower($_SERVER['HTTP_X_USER_ROLE']) : 'user';
}
function podeAprovar() { $r = usuarioRole(); return $r === 'admin' || $r === 'coordenador'; }
function ehAdmin() { return usuarioRole() === 'admin'; }
function gerarId() { return 'HUB' . date('ymd') . str_pad(rand(1, 999), 3, '0', STR_PAD_LEFT); }
function body() { return json_decode(file_get_contents('php://input'), true) ?: []; }

// ---- UPLOAD DE IMAGENS EM PEDAÇOS (o host tem um limite de tamanho de POST
// bem menor que o post_max_size do PHP — mandar o print inteiro em base64
// numa requisição só estoura 413. O cliente manda em pedaços pequenos pra cá,
// e as rotas que precisam da imagem final (criar/editar/aprovar) só recebem
// o upload_id e a gente remonta o base64 aqui, lendo do disco.) ----
define('HUB_UPLOAD_TMP_DIR', __DIR__ . '/tmp_uploads');

function hubUploadDir() {
    if (!is_dir(HUB_UPLOAD_TMP_DIR)) { @mkdir(HUB_UPLOAD_TMP_DIR, 0755, true); }
    $htaccess = HUB_UPLOAD_TMP_DIR . '/.htaccess';
    if (!file_exists($htaccess)) {
        @file_put_contents($htaccess, "Require all denied\nDeny from all\n");
    }
    return HUB_UPLOAD_TMP_DIR;
}
function hubUploadIdValido($uploadId) {
    return is_string($uploadId) && preg_match('/^[a-zA-Z0-9_-]{6,80}$/', $uploadId);
}
function hubLimparUploadsAntigos() {
    $dir = hubUploadDir();
    foreach (glob($dir . '/*.chunk') ?: [] as $arq) {
        if (filemtime($arq) < time() - 86400) { @unlink($arq); }
    }
}
// Junta os pedaços de um upload em uma única string base64 e apaga os arquivos temporários.
function hubMontarUpload($uploadId) {
    if (!hubUploadIdValido($uploadId)) return null;
    $dir = hubUploadDir();
    $partes = glob($dir . '/' . $uploadId . '_*.chunk') ?: [];
    if (!$partes) return null;
    usort($partes, function ($a, $b) {
        preg_match('/_(\d+)\.chunk$/', $a, $ma);
        preg_match('/_(\d+)\.chunk$/', $b, $mb);
        return (int)($ma[1] ?? 0) - (int)($mb[1] ?? 0);
    });
    $conteudo = '';
    foreach ($partes as $p) { $conteudo .= file_get_contents($p); }
    foreach ($partes as $p) { @unlink($p); }
    return $conteudo !== '' ? $conteudo : null;
}
// Resolve um item de anexo vindo do cliente: {nome, tipo, upload_id} -> {nome, tipo, base64}.
// Mantém compatibilidade com quem ainda mandar {nome, tipo, base64} direto (imagens pequenas).
function hubResolverAnexo($item) {
    if (!is_array($item)) return null;
    if (!empty($item['upload_id'])) {
        $b64 = hubMontarUpload($item['upload_id']);
        if (!$b64) return null;
        return ['nome' => $item['nome'] ?? 'anexo', 'tipo' => $item['tipo'] ?? 'image/jpeg', 'base64' => $b64];
    }
    if (!empty($item['base64'])) {
        return ['nome' => $item['nome'] ?? 'anexo', 'tipo' => $item['tipo'] ?? 'image/jpeg', 'base64' => $item['base64']];
    }
    return null;
}
function hubResolverAnexos($lista) {
    if (!is_array($lista)) return [];
    $out = [];
    foreach (array_slice($lista, 0, 6) as $item) {
        $r = hubResolverAnexo($item);
        if ($r) $out[] = $r;
    }
    return $out;
}
function hist($pdo, $id, $acao, $sa = null, $sn = null) {
    $st = $pdo->prepare("INSERT INTO hub_historico (sugestao_id, usuario, acao, status_anterior, status_novo) VALUES (?, ?, ?, ?, ?)");
    $st->execute([$id, usuarioAtual(), $acao, $sa, $sn]);
}
function touch_sug($pdo, $id) {
    $pdo->prepare("UPDATE hub_sugestoes SET data_atualizacao = NOW() WHERE id = ?")->execute([$id]);
}
function buildLinkUrl($token) {
    if (APROVAR_BASE_URL !== '') {
        $base = rtrim(APROVAR_BASE_URL, '/');
    } else {
        $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
        $base = rtrim($scheme . '://' . ($_SERVER['HTTP_HOST'] ?? 'SEU-DOMINIO') . dirname($_SERVER['SCRIPT_NAME'] ?? '/cgp/'), '/');
    }
    return $base . '/aprovar.php?t=' . $token;
}

try {
    // ====================================================
    // GET /sugestoes  (lista)
    // ====================================================
    if ($method === 'GET' && $path === 'sugestoes') {
        $status = $_GET['status'] ?? null;
        $busca  = $_GET['busca'] ?? null;
        $limit  = isset($_GET['limit']) ? intval($_GET['limit']) : 200;

        $sql = "SELECT s.*,
                (SELECT COUNT(*) FROM hub_feed WHERE sugestao_id = s.id) AS total_feed,
                (SELECT COUNT(*) FROM hub_historico WHERE sugestao_id = s.id) AS total_historico
                FROM hub_sugestoes s WHERE s.ativo = 1";
        $p = [];
        if ($status && $status !== 'todos') { $sql .= " AND s.status = ?"; $p[] = $status; }
        if ($busca) {
            $sql .= " AND (s.titulo LIKE ? OR s.descricao LIKE ? OR s.id LIKE ? OR s.criado_por LIKE ? OR s.modulo LIKE ?)";
            $b = "%$busca%"; array_push($p, $b, $b, $b, $b, $b);
        }
        $sql .= " ORDER BY s.data_criacao DESC LIMIT " . intval($limit);
        $st = $pdo->prepare($sql);
        $st->execute($p);
        // não devolve o base64 pesado na listagem
        $rows = $st->fetchAll();
        foreach ($rows as &$r) {
            $r['tem_autorizacao_img'] = !empty($r['autorizacao_img']) ? 1 : 0;
            $r['tem_assinatura'] = !empty($r['aprov_assinatura_img']) ? 1 : 0;
            // indica em qual etapa tem link pendente, sem expor o token cru
            if (!empty($r['coord_token']) && intval($r['coord_token_usado']) !== 1) {
                $r['link_pendente_etapa'] = 'coordenador';
            } elseif (!empty($r['aprov_token']) && intval($r['aprov_token_usado']) !== 1) {
                $r['link_pendente_etapa'] = 'diretor';
            } else {
                $r['link_pendente_etapa'] = null;
            }
            unset($r['autorizacao_img'], $r['aprov_assinatura_img'], $r['aprov_token'], $r['coord_token'], $r['coord_assinatura_img']);
            $r['qtd_anexos'] = 0;
            if (!empty($r['anexos'])) {
                $a = json_decode($r['anexos'], true);
                $r['qtd_anexos'] = is_array($a) ? count($a) : 0;
            }
            unset($r['anexos']);
        }
        echo json_encode($rows);
        exit;
    }

    // ====================================================
    // GET /sugestoes/check  (polling)
    // ====================================================
    if ($method === 'GET' && $path === 'sugestoes/check') {
        $ultimo = $_GET['ultimo'] ?? null;
        $d = $pdo->query("SELECT COUNT(*) t, MAX(data_atualizacao) u FROM hub_sugestoes WHERE ativo = 1")->fetch();
        $u = $d['u'] ?? 'vazio';
        echo json_encode([
            'hash' => md5(($d['t'] ?? 0) . '-' . $u),
            'ultima_atualizacao' => $u,
            'total' => intval($d['t'] ?? 0),
            'mudou' => ($ultimo !== null && $ultimo !== $u)
        ]);
        exit;
    }

    // ====================================================
    // GET /sugestoes/:id  (detalhe completo)
    // ====================================================
    if ($method === 'GET' && preg_match('#^sugestoes/(.+)$#', $path, $m)) {
        $id = $m[1];
        $st = $pdo->prepare("SELECT * FROM hub_sugestoes WHERE id = ? AND ativo = 1");
        $st->execute([$id]);
        $s = $st->fetch();
        if (!$s) { http_response_code(404); echo json_encode(['error' => 'Sugestão não encontrada']); exit; }

        $s['anexos'] = $s['anexos'] ? (json_decode($s['anexos'], true) ?: []) : [];
        $fq = $pdo->prepare("SELECT * FROM hub_feed WHERE sugestao_id = ? ORDER BY data_criacao ASC");
        $fq->execute([$id]);
        $s['feed'] = $fq->fetchAll();
        $hq = $pdo->prepare("SELECT * FROM hub_historico WHERE sugestao_id = ? ORDER BY data_criacao ASC");
        $hq->execute([$id]);
        $s['historico'] = $hq->fetchAll();

        // 🔒 o link só é visível/copiável por quem pode aprovar (admin/coordenador).
        // O token cru NUNCA sai da API — só a URL já pronta, e só pra quem pode usá-la.
        $s['link_coordenador_url'] = null;
        $s['link_diretor_url'] = null;
        if (podeAprovar()) {
            if (!empty($s['coord_token']) && intval($s['coord_token_usado']) !== 1
                && (!$s['coord_token_expira'] || strtotime($s['coord_token_expira']) >= time())) {
                $s['link_coordenador_url'] = buildLinkUrl($s['coord_token']);
            }
            if (!empty($s['aprov_token']) && intval($s['aprov_token_usado']) !== 1
                && (!$s['aprov_token_expira'] || strtotime($s['aprov_token_expira']) >= time())) {
                $s['link_diretor_url'] = buildLinkUrl($s['aprov_token']);
            }
        }
        unset($s['coord_token'], $s['aprov_token']);

        echo json_encode($s);
        exit;
    }

    // ====================================================
    // POST /sugestoes/anexo_chunk  (recebe um pedaço de uma imagem em base64)
    // body: { upload_id, indice, dados }
    // ====================================================
    if ($method === 'POST' && $path === 'sugestoes/anexo_chunk') {
        $d = body();
        $uploadId = $d['upload_id'] ?? '';
        $indice = (int)($d['indice'] ?? -1);
        $dados = $d['dados'] ?? '';
        if (!hubUploadIdValido($uploadId) || $indice < 0 || $dados === '') {
            http_response_code(400); echo json_encode(['error' => 'Dados de upload inválidos.']); exit;
        }
        hubLimparUploadsAntigos();
        file_put_contents(hubUploadDir() . '/' . $uploadId . '_' . $indice . '.chunk', $dados);
        echo json_encode(['success' => true]);
        exit;
    }

    // ====================================================
    // POST /sugestoes  (criar)
    // ====================================================
    if ($method === 'POST' && $path === 'sugestoes') {
        $d = body();
        foreach (['titulo', 'descricao'] as $c) {
            if (empty(trim($d[$c] ?? ''))) { http_response_code(400); echo json_encode(['error' => "Campo obrigatório: $c"]); exit; }
        }
        $id = gerarId();
        $u = usuarioAtual();
        $anexos = isset($d['anexos']) && is_array($d['anexos']) ? json_encode(hubResolverAnexos($d['anexos'])) : null;

        $st = $pdo->prepare("INSERT INTO hub_sugestoes
            (id, titulo, categoria, modulo, descricao, problema_atual, beneficio, prioridade, status, anexos, criado_por, atualizado_por)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, 'aberta', ?, ?, ?)");
        $st->execute([
            $id, trim($d['titulo']), $d['categoria'] ?? null, $d['modulo'] ?? null,
            trim($d['descricao']), $d['problema_atual'] ?? null, $d['beneficio'] ?? null,
            $d['prioridade'] ?? 'media', $anexos, $u, $u
        ]);
        hist($pdo, $id, 'Sugestão criada', null, 'aberta');
        http_response_code(201);
        echo json_encode(['success' => true, 'id' => $id]);
        exit;
    }

    // ====================================================
    // PUT /sugestoes/:id  (editar conteúdo)
    // ====================================================
    if ($method === 'PUT' && preg_match('#^sugestoes/(.+)$#', $path, $m)) {
        $id = $m[1];
        $d = body();
        $st = $pdo->prepare("SELECT status, criado_por FROM hub_sugestoes WHERE id = ? AND ativo = 1");
        $st->execute([$id]);
        $cur = $st->fetch();
        if (!$cur) { http_response_code(404); echo json_encode(['error' => 'Não encontrada']); exit; }
        if (!podeAprovar() && $cur['criado_por'] !== usuarioAtual()) {
            http_response_code(403); echo json_encode(['error' => 'Sem permissão para editar esta sugestão']); exit;
        }
        if (!podeAprovar() && $cur['status'] !== 'aberta') {
            http_response_code(403); echo json_encode(['error' => 'Sugestão já em análise — não pode mais ser editada']); exit;
        }
        $anexos = isset($d['anexos']) && is_array($d['anexos']) ? json_encode(hubResolverAnexos($d['anexos'])) : null;
        $st = $pdo->prepare("UPDATE hub_sugestoes SET titulo=?, categoria=?, modulo=?, descricao=?, problema_atual=?, beneficio=?, prioridade=?, anexos=COALESCE(?, anexos), atualizado_por=? WHERE id=?");
        $st->execute([
            trim($d['titulo'] ?? ''), $d['categoria'] ?? null, $d['modulo'] ?? null,
            trim($d['descricao'] ?? ''), $d['problema_atual'] ?? null, $d['beneficio'] ?? null,
            $d['prioridade'] ?? 'media', $anexos, usuarioAtual(), $id
        ]);
        hist($pdo, $id, 'Sugestão editada');
        echo json_encode(['success' => true]);
        exit;
    }

    // ====================================================
    // POST /sugestoes/:id/aprovar   (SÓ ADMIN/COORDENADOR)
    // body: { diretor, autorizacao_img|null, sem_print:bool, confirmacao:"CONFIRMAR"|null, observacao }
    // ====================================================
    if ($method === 'POST' && preg_match('#^sugestoes/(.+)/aprovar$#', $path, $m)) {
        $id = $m[1];
        if (!podeAprovar()) { http_response_code(403); echo json_encode(['error' => 'Apenas administradores e coordenadores podem aprovar.']); exit; }
        $d = body();

        $st = $pdo->prepare("SELECT status FROM hub_sugestoes WHERE id = ? AND ativo = 1");
        $st->execute([$id]);
        $cur = $st->fetch();
        if (!$cur) { http_response_code(404); echo json_encode(['error' => 'Não encontrada']); exit; }
        if (in_array($cur['status'], ['aprovada', 'enviada_ti', 'concluida'])) {
            http_response_code(409); echo json_encode(['error' => 'Esta sugestão já foi aprovada.']); exit;
        }

        $diretor = trim($d['diretor'] ?? '');
        if (!in_array($diretor, ['Fábio', 'Domitila'])) {
            http_response_code(400); echo json_encode(['error' => 'Informe o diretor que autorizou (Fábio ou Domitila).']); exit;
        }

        $semPrint = !empty($d['sem_print']);
        $img = $d['autorizacao_img'] ?? null;
        if (empty($img) && !empty($d['autorizacao_upload_id'])) {
            $img = hubMontarUpload($d['autorizacao_upload_id']);
        }

        if ($semPrint) {
            // aprovação sem print: só ADMIN, e com dupla confirmação digitando CONFIRMAR
            if (!ehAdmin()) {
                http_response_code(403); echo json_encode(['error' => 'Apenas administrador pode aprovar sem o print de autorização.']); exit;
            }
            if (strtoupper(trim($d['confirmacao'] ?? '')) !== 'CONFIRMAR') {
                http_response_code(400); echo json_encode(['error' => 'Confirmação inválida. Digite CONFIRMAR para aprovar sem o print.']); exit;
            }
            $img = null;
        } else {
            if (empty($img) || strpos($img, 'data:image') !== 0) {
                http_response_code(400); echo json_encode(['error' => 'Anexe o print da autorização da diretoria (imagem).']); exit;
            }
        }

        $st = $pdo->prepare("UPDATE hub_sugestoes SET
            status='aprovada', aprovado_por=?, aprovado_em=NOW(), diretor_autorizou=?,
            autorizacao_img=?, aprovacao_sem_print=?, observacao_aprovacao=?, atualizado_por=?
            WHERE id=?");
        $st->execute([usuarioAtual(), $diretor, $img, $semPrint ? 1 : 0, $d['observacao'] ?? null, usuarioAtual(), $id]);

        $acao = $semPrint
            ? "✅ APROVADA por " . usuarioAtual() . " (admin, SEM print) — autorização verbal de $diretor"
            : "✅ APROVADA por " . usuarioAtual() . " — autorização de $diretor (print anexado)";
        hist($pdo, $id, $acao, $cur['status'], 'aprovada');
        echo json_encode(['success' => true]);
        exit;
    }

    // ====================================================
    // POST /sugestoes/:id/reprovar   (SÓ ADMIN/COORDENADOR)
    // ====================================================
    if ($method === 'POST' && preg_match('#^sugestoes/(.+)/reprovar$#', $path, $m)) {
        $id = $m[1];
        if (!podeAprovar()) { http_response_code(403); echo json_encode(['error' => 'Apenas administradores e coordenadores podem reprovar.']); exit; }
        $d = body();
        $motivo = trim($d['motivo'] ?? '');
        if ($motivo === '') { http_response_code(400); echo json_encode(['error' => 'Informe o motivo da reprovação.']); exit; }

        $st = $pdo->prepare("SELECT status FROM hub_sugestoes WHERE id = ? AND ativo = 1");
        $st->execute([$id]);
        $cur = $st->fetch();
        if (!$cur) { http_response_code(404); echo json_encode(['error' => 'Não encontrada']); exit; }

        $st = $pdo->prepare("UPDATE hub_sugestoes SET status='reprovada', reprovado_por=?, reprovado_em=NOW(), motivo_reprovacao=?, reprovado_etapa='manual', atualizado_por=? WHERE id=?");
        $st->execute([usuarioAtual(), $motivo, usuarioAtual(), $id]);
        hist($pdo, $id, "❌ REPROVADA por " . usuarioAtual() . " — " . $motivo, $cur['status'], 'reprovada');
        echo json_encode(['success' => true]);
        exit;
    }

    // ====================================================
    // POST /sugestoes/:id/enviar_ti   (SÓ ADMIN/COORDENADOR)
    // ====================================================
    if ($method === 'POST' && preg_match('#^sugestoes/(.+)/enviar_ti$#', $path, $m)) {
        $id = $m[1];
        if (!podeAprovar()) { http_response_code(403); echo json_encode(['error' => 'Apenas administradores e coordenadores podem encaminhar ao T.I.']); exit; }
        $st = $pdo->prepare("SELECT status FROM hub_sugestoes WHERE id = ? AND ativo = 1");
        $st->execute([$id]);
        $cur = $st->fetch();
        if (!$cur) { http_response_code(404); echo json_encode(['error' => 'Não encontrada']); exit; }
        if ($cur['status'] !== 'aprovada') { http_response_code(409); echo json_encode(['error' => 'A sugestão precisa estar APROVADA para ir ao T.I.']); exit; }
        $st = $pdo->prepare("UPDATE hub_sugestoes SET status='enviada_ti', enviado_ti_em=NOW(), enviado_ti_por=?, atualizado_por=? WHERE id=?");
        $st->execute([usuarioAtual(), usuarioAtual(), $id]);
        hist($pdo, $id, "📤 Encaminhada ao setor de T.I por " . usuarioAtual(), 'aprovada', 'enviada_ti');
        echo json_encode(['success' => true]);
        exit;
    }

    // ====================================================
    // POST /sugestoes/:id/gerar_link_coordenador  (SÓ ADMIN/COORDENADOR)
    // 1ª etapa: link de assinatura do coordenador da área.
    // body: { nome, dias? }
    // ====================================================
    if ($method === 'POST' && preg_match('#^sugestoes/(.+)/gerar_link_coordenador$#', $path, $m)) {
        $id = $m[1];
        if (!podeAprovar()) { http_response_code(403); echo json_encode(['error' => 'Apenas administradores e coordenadores podem gerar o link.']); exit; }
        $d = body();
        $nome = trim($d['nome'] ?? '');
        if ($nome === '') { http_response_code(400); echo json_encode(['error' => 'Informe o nome do coordenador.']); exit; }
        $st = $pdo->prepare("SELECT status FROM hub_sugestoes WHERE id = ? AND ativo = 1");
        $st->execute([$id]);
        $cur = $st->fetch();
        if (!$cur) { http_response_code(404); echo json_encode(['error' => 'Não encontrada']); exit; }
        if (!in_array($cur['status'], ['aberta', 'aguardando_coordenador'])) {
            http_response_code(409); echo json_encode(['error' => 'Esta sugestão já passou da etapa do coordenador.']); exit;
        }
        $dias = intval($d['dias'] ?? 7); if ($dias < 1 || $dias > 60) $dias = 7;
        $token = bin2hex(random_bytes(24));
        $exp = (new DateTime())->modify("+$dias days")->format('Y-m-d H:i:s');
        $st = $pdo->prepare("UPDATE hub_sugestoes SET status='aguardando_coordenador', coord_token=?, coord_token_nome=?, coord_token_expira=?, coord_token_usado=0, atualizado_por=? WHERE id=?");
        $st->execute([$token, $nome, $exp, usuarioAtual(), $id]);
        hist($pdo, $id, "🔗 Link de assinatura gerado para o coordenador $nome por " . usuarioAtual() . " (validade $dias dia(s))", $cur['status'], 'aguardando_coordenador');
        echo json_encode(['success' => true, 'nome' => $nome, 'expira' => $exp, 'url' => buildLinkUrl($token)]);
        exit;
    }

    // ====================================================
    // POST /sugestoes/:id/gerar_link  (SÓ ADMIN/COORDENADOR)
    // 2ª etapa: link de assinatura de um diretor (Fábio/Domitila).
    // Só pode ser gerado DEPOIS que o coordenador já aprovou.
    // body: { diretor, dias? }
    // ====================================================
    if ($method === 'POST' && preg_match('#^sugestoes/(.+)/gerar_link$#', $path, $m)) {
        $id = $m[1];
        if (!podeAprovar()) { http_response_code(403); echo json_encode(['error' => 'Apenas administradores e coordenadores podem gerar o link.']); exit; }
        $d = body();
        $diretor = trim($d['diretor'] ?? '');
        if (!in_array($diretor, ['Fábio', 'Domitila'])) {
            http_response_code(400); echo json_encode(['error' => 'Selecione o diretor (Fábio ou Domitila).']); exit;
        }
        $st = $pdo->prepare("SELECT status, coord_aprovado_por FROM hub_sugestoes WHERE id = ? AND ativo = 1");
        $st->execute([$id]);
        $cur = $st->fetch();
        if (!$cur) { http_response_code(404); echo json_encode(['error' => 'Não encontrada']); exit; }
        if (in_array($cur['status'], ['aprovada', 'enviada_ti', 'concluida'])) {
            http_response_code(409); echo json_encode(['error' => 'Esta sugestão já foi aprovada.']); exit;
        }
        if ($cur['status'] !== 'aguardando_diretor' || empty($cur['coord_aprovado_por'])) {
            http_response_code(409); echo json_encode(['error' => 'É necessário a aprovação do coordenador da área primeiro.']); exit;
        }
        $dias = intval($d['dias'] ?? 7); if ($dias < 1 || $dias > 60) $dias = 7;
        $token = bin2hex(random_bytes(24)); // 48 hex, imprevisível
        $exp = (new DateTime())->modify("+$dias days")->format('Y-m-d H:i:s');
        $st = $pdo->prepare("UPDATE hub_sugestoes SET aprov_token=?, aprov_token_diretor=?, aprov_token_expira=?, aprov_token_usado=0, atualizado_por=? WHERE id=?");
        $st->execute([$token, $diretor, $exp, usuarioAtual(), $id]);
        hist($pdo, $id, "🔗 Link de assinatura gerado para $diretor por " . usuarioAtual() . " (validade $dias dia(s))");
        echo json_encode(['success' => true, 'diretor' => $diretor, 'expira' => $exp, 'url' => buildLinkUrl($token)]);
        exit;
    }

    // ====================================================
    // GET  /aprovacao_publica?t=TOKEN   (PÚBLICO — sem login)
    // Retorna os dados da sugestão para a tela de assinatura. Detecta
    // sozinho se o token é da etapa do coordenador ou da diretoria.
    // ====================================================
    if ($method === 'GET' && $path === 'aprovacao_publica') {
        $t = $_GET['t'] ?? '';
        if ($t === '') { http_response_code(400); echo json_encode(['error' => 'Token ausente.']); exit; }

        $st = $pdo->prepare("SELECT * FROM hub_sugestoes WHERE coord_token = ? AND ativo = 1");
        $st->execute([$t]);
        $s = $st->fetch();
        $etapa = 'coordenador';
        if (!$s) {
            $st = $pdo->prepare("SELECT * FROM hub_sugestoes WHERE aprov_token = ? AND ativo = 1");
            $st->execute([$t]);
            $s = $st->fetch();
            $etapa = 'diretor';
        }
        if (!$s) { http_response_code(404); echo json_encode(['error' => 'Link inválido.']); exit; }

        $usado = $etapa === 'coordenador' ? intval($s['coord_token_usado']) : intval($s['aprov_token_usado']);
        $expira = $etapa === 'coordenador' ? $s['coord_token_expira'] : $s['aprov_token_expira'];
        $quem = $etapa === 'coordenador' ? $s['coord_token_nome'] : $s['aprov_token_diretor'];

        if ($usado === 1) {
            $statusFinal = $etapa === 'coordenador'
                ? ($s['status'] === 'reprovada' && $s['reprovado_etapa'] === 'coordenador' ? 'reprovada' : 'aprovada')
                : $s['status'];
            echo json_encode(['ja_respondido' => true, 'status' => $statusFinal, 'quem' => $quem, 'etapa' => $etapa]);
            exit;
        }
        if ($expira && strtotime($expira) < time()) {
            http_response_code(410); echo json_encode(['error' => 'Este link expirou. Peça um novo ao coordenador/administrador.']); exit;
        }
        $anexos = $s['anexos'] ? (json_decode($s['anexos'], true) ?: []) : [];
        echo json_encode([
            'id' => $s['id'],
            'titulo' => $s['titulo'],
            'categoria' => $s['categoria'],
            'modulo' => $s['modulo'],
            'prioridade' => $s['prioridade'],
            'descricao' => $s['descricao'],
            'problema_atual' => $s['problema_atual'],
            'beneficio' => $s['beneficio'],
            'criado_por' => $s['criado_por'],
            'data_criacao' => $s['data_criacao'],
            'etapa' => $etapa,
            'quem' => $quem,
            'anexos' => $anexos
        ]);
        exit;
    }

    // ====================================================
    // POST /aprovacao_publica   (PÚBLICO — sem login)
    // body: { t, decisao:'aprovar'|'reprovar', motivo?, assinatura_img?, observacao? }
    // ====================================================
    if ($method === 'POST' && $path === 'aprovacao_publica') {
        $d = body();
        $t = $d['t'] ?? '';
        $decisao = $d['decisao'] ?? '';
        if ($t === '' || !in_array($decisao, ['aprovar', 'reprovar'])) {
            http_response_code(400); echo json_encode(['error' => 'Requisição inválida.']); exit;
        }

        $st = $pdo->prepare("SELECT * FROM hub_sugestoes WHERE coord_token = ? AND ativo = 1");
        $st->execute([$t]);
        $s = $st->fetch();
        $etapa = 'coordenador';
        if (!$s) {
            $st = $pdo->prepare("SELECT * FROM hub_sugestoes WHERE aprov_token = ? AND ativo = 1");
            $st->execute([$t]);
            $s = $st->fetch();
            $etapa = 'diretor';
        }
        if (!$s) { http_response_code(404); echo json_encode(['error' => 'Link inválido.']); exit; }

        $usado = $etapa === 'coordenador' ? intval($s['coord_token_usado']) : intval($s['aprov_token_usado']);
        $expira = $etapa === 'coordenador' ? $s['coord_token_expira'] : $s['aprov_token_expira'];
        if ($usado === 1) { http_response_code(409); echo json_encode(['error' => 'Este link já foi respondido.']); exit; }
        if ($expira && strtotime($expira) < time()) {
            http_response_code(410); echo json_encode(['error' => 'Este link expirou.']); exit;
        }

        $quem = ($etapa === 'coordenador' ? $s['coord_token_nome'] : $s['aprov_token_diretor']) ?: ($etapa === 'coordenador' ? 'Coordenador' : 'Diretoria');
        $ip = $_SERVER['HTTP_X_FORWARDED_FOR'] ?? $_SERVER['REMOTE_ADDR'] ?? '';
        $ip = substr(trim(explode(',', $ip)[0]), 0, 64);
        $ua = substr($_SERVER['HTTP_USER_AGENT'] ?? '', 0, 255);
        $ass = $d['assinatura_img'] ?? null;
        if ($ass && strpos($ass, 'data:image') !== 0) $ass = null;

        if ($etapa === 'coordenador') {
            if ($decisao === 'aprovar') {
                $st = $pdo->prepare("UPDATE hub_sugestoes SET
                    status='aguardando_diretor', coord_aprovado_por=?, coord_aprovado_em=NOW(),
                    coord_observacao=?, coord_assinatura_img=?, coord_ip=?, coord_navegador=?,
                    coord_token_usado=1, atualizado_por=? WHERE id=?");
                $st->execute([$quem . ' (link)', $d['observacao'] ?? null, $ass, $ip, $ua, $quem . ' (link)', $s['id']]);
                hist($pdo, $s['id'],
                    "✅ Coordenador $quem APROVOU via link — IP $ip" . ($ass ? " — assinatura registrada" : "") . ". Liberado para assinatura da diretoria.",
                    $s['status'], 'aguardando_diretor');
            } else {
                $motivo = trim($d['motivo'] ?? '');
                if ($motivo === '') { http_response_code(400); echo json_encode(['error' => 'Informe o motivo da reprovação.']); exit; }
                $st = $pdo->prepare("UPDATE hub_sugestoes SET
                    status='reprovada', reprovado_por=?, reprovado_em=NOW(), motivo_reprovacao=?, reprovado_etapa='coordenador',
                    coord_assinatura_img=?, coord_ip=?, coord_navegador=?, coord_token_usado=1, atualizado_por=?
                    WHERE id=?");
                $st->execute([$quem . ' (link)', $motivo, $ass, $ip, $ua, $quem . ' (link)', $s['id']]);
                hist($pdo, $s['id'], "❌ Coordenador $quem REPROVOU via link — $motivo (IP $ip)", $s['status'], 'reprovada');
            }
        } else {
            // etapa diretor — só é possível se o coordenador já aprovou (garantido na geração do link)
            if ($decisao === 'aprovar') {
                $st = $pdo->prepare("UPDATE hub_sugestoes SET
                    status='aprovada', aprovado_por=?, aprovado_em=NOW(), diretor_autorizou=?,
                    aprovacao_sem_print=0, observacao_aprovacao=?, aprov_assinatura_img=?,
                    aprov_ip=?, aprov_navegador=?, aprov_token_usado=1, atualizado_por=?
                    WHERE id=?");
                $st->execute([$quem . ' (link)', $quem, $d['observacao'] ?? null, $ass, $ip, $ua, $quem . ' (link)', $s['id']]);
                hist($pdo, $s['id'],
                    "✅ APROVADA por $quem via link de assinatura — IP $ip" . ($ass ? " — assinatura registrada" : ""),
                    $s['status'], 'aprovada');
            } else {
                $motivo = trim($d['motivo'] ?? '');
                if ($motivo === '') { http_response_code(400); echo json_encode(['error' => 'Informe o motivo da reprovação.']); exit; }
                $st = $pdo->prepare("UPDATE hub_sugestoes SET
                    status='reprovada', reprovado_por=?, reprovado_em=NOW(), motivo_reprovacao=?, reprovado_etapa='diretor',
                    aprov_assinatura_img=?, aprov_ip=?, aprov_navegador=?, aprov_token_usado=1, atualizado_por=?
                    WHERE id=?");
                $st->execute([$quem . ' (link)', $motivo, $ass, $ip, $ua, $quem . ' (link)', $s['id']]);
                hist($pdo, $s['id'], "❌ REPROVADA por $quem via link — $motivo (IP $ip)", $s['status'], 'reprovada');
            }
        }
        echo json_encode(['success' => true, 'decisao' => $decisao, 'etapa' => $etapa]);
        exit;
    }

    // ====================================================
    // PATCH /sugestoes/:id   (status simples: concluida / reabrir)
    // ====================================================
    if ($method === 'PATCH' && preg_match('#^sugestoes/(.+)$#', $path, $m)) {
        $id = $m[1];
        $d = body();
        if (!podeAprovar()) { http_response_code(403); echo json_encode(['error' => 'Sem permissão.']); exit; }
        $st = $pdo->prepare("SELECT status FROM hub_sugestoes WHERE id = ? AND ativo = 1");
        $st->execute([$id]);
        $cur = $st->fetch();
        if (!$cur) { http_response_code(404); echo json_encode(['error' => 'Não encontrada']); exit; }
        $permit = ['status', 'prioridade'];
        $sets = []; $p = []; $novo = $cur['status'];
        foreach ($permit as $c) {
            if (isset($d[$c])) { $sets[] = "$c = ?"; $p[] = $d[$c]; if ($c === 'status') $novo = $d[$c]; }
        }
        if (!$sets) { http_response_code(400); echo json_encode(['error' => 'Nada para atualizar']); exit; }
        $p[] = usuarioAtual(); $p[] = $id;
        $pdo->prepare("UPDATE hub_sugestoes SET " . implode(', ', $sets) . ", atualizado_por=? WHERE id=?")->execute($p);
        if ($novo !== $cur['status']) hist($pdo, $id, "Status: {$cur['status']} → {$novo}", $cur['status'], $novo);
        echo json_encode(['success' => true]);
        exit;
    }

    // ====================================================
    // DELETE /sugestoes/:id   (SÓ ADMIN/COORDENADOR)
    // ====================================================
    if ($method === 'DELETE' && preg_match('#^sugestoes/(.+)$#', $path, $m)) {
        $id = $m[1];
        if (!podeAprovar()) { http_response_code(403); echo json_encode(['error' => 'Apenas administradores e coordenadores podem excluir.']); exit; }
        $pdo->prepare("UPDATE hub_sugestoes SET ativo = 0, atualizado_por=? WHERE id=?")->execute([usuarioAtual(), $id]);
        hist($pdo, $id, 'Sugestão excluída');
        echo json_encode(['success' => true]);
        exit;
    }

    // ====================================================
    // POST /sugestoes_feed
    // ====================================================
    if ($method === 'POST' && $path === 'sugestoes_feed') {
        $d = body();
        if (empty($d['sugestao_id']) || empty(trim($d['mensagem'] ?? ''))) {
            http_response_code(400); echo json_encode(['error' => 'Dados inválidos']); exit;
        }
        $pdo->prepare("INSERT INTO hub_feed (sugestao_id, usuario, mensagem) VALUES (?, ?, ?)")
            ->execute([$d['sugestao_id'], usuarioAtual(), trim($d['mensagem'])]);
        hist($pdo, $d['sugestao_id'], '💬 ' . mb_substr(trim($d['mensagem']), 0, 60));
        touch_sug($pdo, $d['sugestao_id']);
        http_response_code(201);
        echo json_encode(['success' => true]);
        exit;
    }

    // ====================================================
    // GET /sugestoes_dashboard
    // ====================================================
    if ($method === 'GET' && $path === 'sugestoes_dashboard') {
        $r = $pdo->query("SELECT status, COUNT(*) t FROM hub_sugestoes WHERE ativo = 1 GROUP BY status")->fetchAll();
        $porStatus = [];
        foreach ($r as $row) $porStatus[$row['status']] = intval($row['t']);
        $total = intval($pdo->query("SELECT COUNT(*) t FROM hub_sugestoes WHERE ativo = 1")->fetch()['t']);
        echo json_encode(['total' => $total, 'status' => $porStatus]);
        exit;
    }

    http_response_code(404);
    echo json_encode(['error' => 'Rota não encontrada: ' . $path]);

} catch (Exception $e) {
    http_response_code(500);
    echo json_encode(['error' => 'Erro no servidor: ' . $e->getMessage()]);
}
