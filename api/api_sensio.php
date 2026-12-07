<?php
// ============================================================
// API - CONSULTA DE FRETE NO SENSIO
// Arquivo: /cgp/api/api_sensio.php   (sobe junto das outras APIs, mesmo banco)
//
// O SENSIO (app.sensio.com.br) já alimenta o site-gralha com o pedido, mas o valor do frete não vem de lá.
// Esta API entra no SENSIO PELO SERVIDOR (o navegador não consegue: a API deles só aceita o próprio site),
// busca o pedido pelo número e devolve o frete (transportFee do getSaleInfo).
//
// COMO O SENSIO FUNCIONA (descoberto pela gravação HAR, 10/11/2026):
//   POST https://app.sensio.com.br/auth/login  {email, password, neverExpires:false, ...}  -> response.token (JWT)
//   POST <aws>/Sensio/search?value=<numero>&page=0&screen=Home      corpo {"Authorization": token} -> [{_id, code, doc, netTotal, name, date}]
//   POST <aws>/Sensio/sale/getSaleInfo                              corpo {saleId, Authorization: token} -> response.transportFee
//
// LOGIN E SENHA: ficam só no servidor, no arquivo  sensio_config.php  (copie o sensio_config.exemplo.php).
// Nunca coloque no HTML. O token da sessão fica guardado no banco (tabela sensio_sessao) e é renovado sozinho.
//
// QUEM PODE: usuário logado no CGP (token Bearer) que seja admin ou tenha o módulo "fretes" ativo em Admin > Permissões.
//
// ROTAS (?route=...):
//   GET  frete&pedido=33747[&atualizar=1]   -> um pedido
//   POST fretes   { pedidos:["33747","33748"], atualizar?:true }  -> vários (até 25 por chamada)
//   GET  resumo                             -> por mês e por dia da venda: pedidos, frete total, pedidos com frete (sem listar os pedidos)
//   GET  mes&mes=2026-11                    -> os pedidos daquele mês (mes=sem-data: consultas antigas sem data da venda). Só é pedido ao abrir o mês
//   GET  busca&q=texto                      -> procura em TODO o histórico (pedido, cliente ou vendedor), até 500
//   GET  historico[&limite=300]             -> (antigo) últimos pedidos consultados
//   GET  status                             -> (admin) configurado? sessão válida? última falha de login
//   DELETE frete/:pedido                    -> (admin) tira do histórico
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

const SENSIO_APP = 'https://app.sensio.com.br';
const SENSIO_AWS = 'https://ENDERECO-DA-API-SENSIO/Sensio';
const MODULO_FRETES = 'fretes';
const CACHE_MINUTOS = 60;        // dentro disso devolve o que já está no banco (o botão "atualizar" ignora)
const LIMITE_LOTE = 25;
const PAUSA_APOS_FALHA_MIN = 5;  // depois de um login recusado, não tenta de novo por 5 min (evita bloquear a conta)

function resp($dados, $codigo = 200) {
    http_response_code($codigo);
    echo json_encode($dados, JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR);
    exit;
}

// Mesmo segredo do api_proxy.php (assina o token de login do CGP). Lido de lá para não ter uma 3ª cópia.
if (!defined('CGP_TOKEN_SECRET')) {
    $src = @file_get_contents(__DIR__ . '/api_proxy.php');
    $seg = '';
    if ($src && preg_match("/define\(\s*'CGP_TOKEN_SECRET'\s*,\s*'([^']+)'/", $src, $mm)) { $seg = $mm[1]; }
    define('CGP_TOKEN_SECRET', $seg);
}

try {
    $pdo = new PDO('mysql:host=' . CGP_DB_HOST . ';dbname=' . CGP_DB_NAME . ';charset=utf8mb4', CGP_DB_USER, CGP_DB_PASS,
        [PDO::MYSQL_ATTR_INIT_COMMAND => "SET SESSION sql_mode='NO_ENGINE_SUBSTITUTION', time_zone='-03:00'"]);
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    resp(['error' => 'Erro ao conectar ao banco.'], 500);
}

$method = $_SERVER['REQUEST_METHOD'];
$path = isset($_GET['route']) ? trim($_GET['route'], '/') : '';

function corpo() { return json_decode(file_get_contents('php://input'), true) ?: []; }

function cabecalho($nome) {
    $h = function_exists('getallheaders') ? getallheaders() : [];
    foreach ($h as $k => $v) { if (strtolower($k) === strtolower($nome)) return $v; }
    return '';
}

// "Authorization: Bearer <token>" do CGP (mesmo formato do api_proxy.php / api_expedicao.php).
function usuarioDoToken() {
    if (CGP_TOKEN_SECRET === '') { return null; }   // sem segredo, qualquer token seria aceito: recusa
    $auth = cabecalho('Authorization');
    if ($auth === '' && !empty($_SERVER['HTTP_AUTHORIZATION'])) { $auth = $_SERVER['HTTP_AUTHORIZATION']; }
    if ($auth === '' && !empty($_SERVER['REDIRECT_HTTP_AUTHORIZATION'])) { $auth = $_SERVER['REDIRECT_HTTP_AUTHORIZATION']; }
    if (!preg_match('/^Bearer\s+(.+)$/i', trim($auth), $m)) { return null; }
    $partes = explode('.', $m[1]);
    if (count($partes) !== 2) { return null; }
    if (!hash_equals(hash_hmac('sha256', $partes[0], CGP_TOKEN_SECRET), $partes[1])) { return null; }
    $dados = json_decode(base64_decode($partes[0]), true);
    if (!$dados || !isset($dados['exp']) || $dados['exp'] < time()) { return null; }
    return $dados;
}

function ehAdmin($u) {
    return (isset($u['role']) && $u['role'] === 'admin') || strtoupper(trim(isset($u['nome']) ? $u['nome'] : '')) === 'ADMIN';
}

// Admin, ou módulo "fretes" ativo para o usuário (Admin > Permissões).
function exigirPermissao($pdo) {
    if (CGP_TOKEN_SECRET === '') { resp(['error' => 'Servidor sem o segredo do token (api_proxy.php não encontrado).'], 500); }
    $u = usuarioDoToken();
    if (!$u) { resp(['error' => 'Sessão inválida ou expirada. Abra pelo sistema (index.html) já logado.'], 401); }
    if (ehAdmin($u)) { return $u; }
    $nome = strtoupper(trim(isset($u['nome']) ? $u['nome'] : ''));
    $st = $pdo->prepare("SELECT p.ativo FROM permissoes_usuarios p JOIN usuarios_sistema s ON s.id = p.usuario_id WHERE UPPER(s.nome) = ? AND p.modulo = ? LIMIT 1");
    $st->execute([$nome, MODULO_FRETES]);
    $ativo = $st->fetchColumn();
    if ($ativo === false || !$ativo) { resp(['error' => 'Você não tem permissão para consultar fretes.'], 403); }
    return $u;
}

function exigirAdmin($pdo) {
    $u = exigirPermissao($pdo);
    if (!ehAdmin($u)) { resp(['error' => 'Apenas administradores.'], 403); }
    return $u;
}

// ---- TABELAS ----
$pdo->exec("CREATE TABLE IF NOT EXISTS `sensio_fretes` (
    `codigo` VARCHAR(40) NOT NULL PRIMARY KEY,
    `sale_id` VARCHAR(40) DEFAULT NULL,
    `cliente` VARCHAR(200) DEFAULT NULL,
    `data_pedido` VARCHAR(20) DEFAULT NULL,
    `documento` VARCHAR(30) DEFAULT NULL,
    `status` VARCHAR(60) DEFAULT NULL,
    `total` DECIMAL(14,2) DEFAULT NULL,
    `desconto` DECIMAL(14,2) DEFAULT NULL,
    `net_total` DECIMAL(14,2) DEFAULT NULL,
    `frete` DECIMAL(14,2) DEFAULT NULL,
    `frete_aplicado` DECIMAL(14,2) DEFAULT NULL,
    `transportadora` VARCHAR(120) DEFAULT NULL,
    `consultado_em` DATETIME NOT NULL,
    `consultado_por` VARCHAR(100) DEFAULT NULL,
    KEY `idx_consultado` (`consultado_em`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
// colunas novas (data da venda e vendedores) em tabelas já criadas na 1ª versão
$colsFretes = [];
foreach ($pdo->query("SHOW COLUMNS FROM `sensio_fretes`")->fetchAll() as $c) { $colsFretes[$c['Field']] = true; }
if (!isset($colsFretes['data_venda'])) { $pdo->exec("ALTER TABLE `sensio_fretes` ADD COLUMN `data_venda` DATE DEFAULT NULL"); }
if (!isset($colsFretes['vendedores'])) { $pdo->exec("ALTER TABLE `sensio_fretes` ADD COLUMN `vendedores` VARCHAR(300) DEFAULT NULL"); }
$pdo->exec("CREATE TABLE IF NOT EXISTS `sensio_sessao` (
    `id` TINYINT NOT NULL PRIMARY KEY,
    `token` MEDIUMTEXT DEFAULT NULL,
    `expira_em` DATETIME DEFAULT NULL,
    `atualizado_em` DATETIME DEFAULT NULL,
    `falha_em` DATETIME DEFAULT NULL,
    `falha_msg` VARCHAR(200) DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

// ---- SENSIO: HTTP / LOGIN ----
function sensioConfig() {
    $arq = __DIR__ . '/sensio_config.php';
    if (!is_file($arq)) { return null; }
    $c = include $arq;
    if (!is_array($c) || empty($c['email']) || empty($c['senha'])) { return null; }
    return $c;
}

// Devolve [status HTTP, JSON decodificado (ou null), texto cru]
function sensioHttp($url, $metodo, $corpoArr, $tokenHeader) {
    $ch = curl_init($url);
    $h = ['Content-Type: application/json', 'Accept: application/json, text/plain, */*', 'Origin: ' . SENSIO_APP, 'Referer: ' . SENSIO_APP . '/'];
    if ($tokenHeader) { $h[] = 'Authorization: ' . $tokenHeader; }
    curl_setopt_array($ch, [
        CURLOPT_CUSTOMREQUEST => $metodo,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER => $h,
        CURLOPT_TIMEOUT => 25,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_ENCODING => '',
        CURLOPT_USERAGENT => 'Mozilla/5.0 (compatible; CGP-Empresa-Fretes/1.0)',
    ]);
    if ($corpoArr !== null) { curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($corpoArr)); }
    $raw = curl_exec($ch);
    $st = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err = curl_error($ch);
    curl_close($ch);
    if ($raw === false) { throw new Exception('Sem resposta do SENSIO (' . $err . ').'); }
    $j = json_decode($raw, true);
    return [$st, $j, $raw];
}

function jwtExpira($token) {
    $p = explode('.', $token);
    if (count($p) < 2) { return null; }
    $d = json_decode(base64_decode(strtr($p[1], '-_', '+/')), true);
    return ($d && isset($d['exp'])) ? (int)$d['exp'] : null;
}

function sensioLogin($pdo) {
    $cfg = sensioConfig();
    if (!$cfg) { throw new Exception('Falta o arquivo api/sensio_config.php com o login e a senha do SENSIO (copie o sensio_config.exemplo.php).'); }
    $st = $pdo->query("SELECT falha_em, falha_msg FROM sensio_sessao WHERE id = 1");
    $f = $st->fetch();
    if ($f && $f['falha_em'] && strtotime($f['falha_em']) > time() - PAUSA_APOS_FALHA_MIN * 60) {
        throw new Exception('O login no SENSIO foi recusado há pouco (' . $f['falha_msg'] . '). Confira o login/senha em sensio_config.php; nova tentativa automática em alguns minutos.');
    }
    // 1ª tentativa só com e-mail/senha; a 2ª repete com os campos de localização que o site do SENSIO manda
    $tentativas = [
        ['email' => $cfg['email'], 'password' => $cfg['senha'], 'neverExpires' => false],
        ['email' => $cfg['email'], 'password' => $cfg['senha'], 'neverExpires' => false,
         'ip' => isset($_SERVER['SERVER_ADDR']) ? $_SERVER['SERVER_ADDR'] : '', 'city' => '', 'region' => '', 'loc' => ''],
    ];
    $ultima = '';
    foreach ($tentativas as $corpoLogin) {
        list($code, $j) = sensioHttp(SENSIO_APP . '/auth/login', 'POST', $corpoLogin, null);
        if ($code === 200 && is_array($j) && !empty($j['success']) && !empty($j['response']['token'])) {
            $token = $j['response']['token'];
            $exp = jwtExpira($token);
            $expira = date('Y-m-d H:i:s', $exp ? $exp : time() + 50 * 60);
            $pdo->prepare("INSERT INTO sensio_sessao (id, token, expira_em, atualizado_em, falha_em, falha_msg) VALUES (1, ?, ?, NOW(), NULL, NULL)
                ON DUPLICATE KEY UPDATE token = VALUES(token), expira_em = VALUES(expira_em), atualizado_em = NOW(), falha_em = NULL, falha_msg = NULL")
                ->execute([$token, $expira]);
            return $token;
        }
        $ultima = 'HTTP ' . $code . (is_array($j) && !empty($j['message']) ? ' - ' . mb_substr((string)$j['message'], 0, 80) : '');
        if ($code === 429 || $code >= 500) { break; }
    }
    $pdo->prepare("INSERT INTO sensio_sessao (id, falha_em, falha_msg) VALUES (1, NOW(), ?) ON DUPLICATE KEY UPDATE falha_em = NOW(), falha_msg = VALUES(falha_msg)")->execute([$ultima]);
    throw new Exception('O SENSIO recusou o login (' . $ultima . '). Confira o login e a senha em api/sensio_config.php.');
}

function sensioToken($pdo, $forcar) {
    if (!$forcar) {
        $r = $pdo->query("SELECT token, expira_em FROM sensio_sessao WHERE id = 1")->fetch();
        if ($r && $r['token'] && $r['expira_em'] && strtotime($r['expira_em']) > time() + 120) { return $r['token']; }
    }
    return sensioLogin($pdo);
}

function respostaDeAutenticacao($code, $j) {
    if ($code === 401 || $code === 403) { return true; }
    return is_array($j) && isset($j['success']) && $j['success'] === false && isset($j['code']) && in_array((int)$j['code'], [401, 403], true);
}

// Chama a API da AWS (o token vai no corpo). Se o token vencer, entra de novo e repete uma vez.
function sensioAws($pdo, $rota, $query, $extra) {
    for ($t = 0; $t < 2; $t++) {
        $token = sensioToken($pdo, $t === 1);
        $corpoAws = array_merge($extra, ['Authorization' => $token]);
        list($code, $j) = sensioHttp(SENSIO_AWS . $rota . ($query !== '' ? '?' . $query : ''), 'POST', $corpoAws, null);
        if (respostaDeAutenticacao($code, $j)) { continue; }
        return [$code, $j];
    }
    throw new Exception('O SENSIO não aceitou a sessão mesmo depois de entrar de novo.');
}

// "2026-08-13T19:31:00.000Z" (UTC) -> "2026-08-13" no horário de Brasília
function dataBrasilia($iso) {
    if (!is_string($iso) || $iso === '') { return null; }
    try {
        $d = new DateTime($iso);
        $d->setTimezone(new DateTimeZone('America/Sao_Paulo'));
        return $d->format('Y-m-d');
    } catch (Exception $e) { return null; }
}

function num($v) { return is_numeric($v) ? round((float)$v, 2) : null; }

// Busca o pedido pelo número e lê o frete. null = não encontrado.
function sensioConsultar($pdo, $codigo) {
    list($code, $lista) = sensioAws($pdo, '/search', 'value=' . rawurlencode($codigo) . '&page=0&screen=Home', []);
    if ($code !== 200 || !is_array($lista)) { throw new Exception('Busca no SENSIO falhou (HTTP ' . $code . ').'); }
    $achado = null;
    foreach ($lista as $it) {
        if (!is_array($it) || !isset($it['code']) || (string)$it['code'] !== (string)$codigo) { continue; }
        if (isset($it['doc']) && $it['doc'] === 'Pedido') { $achado = $it; break; }
        if ($achado === null) { $achado = $it; }
    }
    if ($achado === null || empty($achado['_id'])) { return null; }
    list($code2, $j2) = sensioAws($pdo, '/sale/getSaleInfo', '', ['saleId' => $achado['_id']]);
    $r = (is_array($j2) && isset($j2['response']) && is_array($j2['response'])) ? $j2['response'] : $j2;
    if ($code2 !== 200 || !is_array($r) || !array_key_exists('transportFee', $r)) { throw new Exception('Detalhe do pedido no SENSIO falhou (HTTP ' . $code2 . ').'); }
    // Data da VENDA = dateSold (a "date" da busca é a do orçamento/última alteração). Sem dateSold, cai para a criação.
    $dataVenda = dataBrasilia(isset($r['dateSold']) ? $r['dateSold'] : null);
    if ($dataVenda === null) { $dataVenda = dataBrasilia(isset($r['dateCreated']) ? $r['dateCreated'] : null); }
    // Vendedores = sellersInfo[].sellerName; se o pedido não tiver vendedor, usa quem lançou (userInfo.name)
    $vend = [];
    if (isset($r['sellersInfo']) && is_array($r['sellersInfo'])) {
        foreach ($r['sellersInfo'] as $sv) { if (is_array($sv) && !empty($sv['sellerName']) && !in_array($sv['sellerName'], $vend, true)) { $vend[] = (string)$sv['sellerName']; } }
    }
    if (!count($vend) && isset($r['userInfo']['name']) && $r['userInfo']['name'] !== '') { $vend[] = (string)$r['userInfo']['name']; }
    $cliente = (isset($r['customer']) && is_string($r['customer']) && $r['customer'] !== '') ? $r['customer'] : (isset($achado['name']) ? (string)$achado['name'] : null);
    return [
        'codigo' => (string)$codigo,
        'sale_id' => (string)$achado['_id'],
        'cliente' => $cliente === null ? null : mb_substr($cliente, 0, 200),
        'data_venda' => $dataVenda,
        'vendedores' => count($vend) ? mb_substr(implode(', ', $vend), 0, 300) : null,
        'data_pedido' => isset($achado['date']) ? (string)$achado['date'] : null,
        'documento' => isset($achado['doc']) ? (string)$achado['doc'] : null,
        'status' => isset($r['status']) && is_string($r['status']) ? mb_substr($r['status'], 0, 60) : null,
        'total' => num(isset($r['total']) ? $r['total'] : null),
        'desconto' => num(isset($r['discount']) ? $r['discount'] : null),
        'net_total' => num(isset($r['netTotal']) ? $r['netTotal'] : (isset($achado['netTotal']) ? $achado['netTotal'] : null)),
        'frete' => num($r['transportFee']),
        'frete_aplicado' => num(isset($r['transportFeeApplied']) ? $r['transportFeeApplied'] : null),
        'transportadora' => isset($r['carrier']) && is_string($r['carrier']) ? mb_substr($r['carrier'], 0, 120) : null,
    ];
}

function gravarFrete($pdo, $d, $usuario) {
    $pdo->prepare("INSERT INTO sensio_fretes (codigo, sale_id, cliente, data_venda, vendedores, data_pedido, documento, status, total, desconto, net_total, frete, frete_aplicado, transportadora, consultado_em, consultado_por)
        VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,NOW(),?)
        ON DUPLICATE KEY UPDATE sale_id=VALUES(sale_id), cliente=VALUES(cliente), data_venda=VALUES(data_venda), vendedores=VALUES(vendedores), data_pedido=VALUES(data_pedido), documento=VALUES(documento), status=VALUES(status),
        total=VALUES(total), desconto=VALUES(desconto), net_total=VALUES(net_total), frete=VALUES(frete), frete_aplicado=VALUES(frete_aplicado),
        transportadora=VALUES(transportadora), consultado_em=NOW(), consultado_por=VALUES(consultado_por)")
        ->execute([$d['codigo'], $d['sale_id'], $d['cliente'], $d['data_venda'], $d['vendedores'], $d['data_pedido'], $d['documento'], $d['status'], $d['total'], $d['desconto'], $d['net_total'], $d['frete'], $d['frete_aplicado'], $d['transportadora'], $usuario]);
}

function linhaParaSaida($r, $doCache) {
    return [
        'pedido' => $r['codigo'], 'encontrado' => true, 'cliente' => $r['cliente'],
        'data_venda' => $r['data_venda'],            // AAAA-MM-DD (data da venda, não a da última movimentação)
        'vendedores' => $r['vendedores'],
        'frete' => $r['frete'] === null ? null : (float)$r['frete'],
        'consultado_em' => $r['consultado_em'], 'do_cache' => $doCache,
    ];
}

// Um pedido: usa o banco se a consulta for recente; senão vai no SENSIO.
function fretePedido($pdo, $codigo, $atualizar, $usuario) {
    if (!preg_match('/^[0-9A-Za-z.\-]{1,30}$/', $codigo)) { return ['pedido' => $codigo, 'encontrado' => false, 'erro' => 'Número de pedido inválido.']; }
    if (!$atualizar) {
        $st = $pdo->prepare("SELECT * FROM sensio_fretes WHERE codigo = ? AND data_venda IS NOT NULL AND consultado_em > DATE_SUB(NOW(), INTERVAL " . CACHE_MINUTOS . " MINUTE)");
        $st->execute([$codigo]);
        $r = $st->fetch();
        if ($r) { return linhaParaSaida($r, true); }
    }
    try {
        $d = sensioConsultar($pdo, $codigo);
    } catch (Exception $e) {
        return ['pedido' => $codigo, 'encontrado' => false, 'erro' => $e->getMessage()];
    }
    if ($d === null) { return ['pedido' => $codigo, 'encontrado' => false, 'erro' => 'Pedido não encontrado no SENSIO.']; }
    gravarFrete($pdo, $d, $usuario);
    $st = $pdo->prepare("SELECT * FROM sensio_fretes WHERE codigo = ?");
    $st->execute([$codigo]);
    return linhaParaSaida($st->fetch(), false);
}

// ---- ROTAS ----
try {
    if ($method === 'GET' && $path === 'frete') {
        $u = exigirPermissao($pdo);
        $codigo = trim(isset($_GET['pedido']) ? $_GET['pedido'] : '');
        if ($codigo === '') { resp(['error' => 'Informe o número do pedido (?pedido=33747).'], 400); }
        $r = fretePedido($pdo, $codigo, !empty($_GET['atualizar']), isset($u['nome']) ? $u['nome'] : '');
        resp($r, isset($r['erro']) && !$r['encontrado'] && strpos($r['erro'], 'não encontrado') === false ? 502 : 200);
    }

    if ($method === 'POST' && $path === 'fretes') {
        $u = exigirPermissao($pdo);
        $b = corpo();
        $lista = isset($b['pedidos']) && is_array($b['pedidos']) ? $b['pedidos'] : [];
        $vistos = [];
        foreach ($lista as $p) { $p = trim((string)$p); if ($p !== '' && !in_array($p, $vistos, true)) { $vistos[] = $p; } }
        if (!count($vistos)) { resp(['error' => 'Informe ao menos um número de pedido.'], 400); }
        if (count($vistos) > LIMITE_LOTE) { resp(['error' => 'No máximo ' . LIMITE_LOTE . ' pedidos por consulta.'], 400); }
        @set_time_limit(120);
        $out = [];
        foreach ($vistos as $p) { $out[] = fretePedido($pdo, $p, !empty($b['atualizar']), isset($u['nome']) ? $u['nome'] : ''); }
        resp(['resultados' => $out]);
    }

    // Resumo leve do banco inteiro: só números por mês e por dia (a tela busca os pedidos de um mês só quando ele é aberto).
    if ($method === 'GET' && $path === 'resumo') {
        exigirPermissao($pdo);
        $linhas = $pdo->query("SELECT data_venda AS dia, COUNT(*) AS pedidos, SUM(COALESCE(frete,0)) AS frete, SUM(CASE WHEN frete > 0 THEN 1 ELSE 0 END) AS com_frete
            FROM sensio_fretes GROUP BY data_venda ORDER BY data_venda")->fetchAll();
        $meses = [];
        $total = 0;
        foreach ($linhas as $l) {
            $mes = $l['dia'] ? substr($l['dia'], 0, 7) : 'sem-data';
            if (!isset($meses[$mes])) { $meses[$mes] = ['mes' => $mes, 'pedidos' => 0, 'frete' => 0.0, 'com_frete' => 0, 'dias' => []]; }
            $meses[$mes]['pedidos'] += (int)$l['pedidos'];
            $meses[$mes]['frete'] += (float)$l['frete'];
            $meses[$mes]['com_frete'] += (int)$l['com_frete'];
            $meses[$mes]['dias'][] = ['dia' => $l['dia'] ? $l['dia'] : 'sem-data', 'pedidos' => (int)$l['pedidos'], 'frete' => round((float)$l['frete'], 2), 'com_frete' => (int)$l['com_frete']];
            $total += (int)$l['pedidos'];
        }
        foreach ($meses as &$m) { $m['frete'] = round($m['frete'], 2); }
        unset($m);
        resp(['meses' => array_values($meses), 'total_pedidos' => $total]);
    }

    // Pedidos de UM mês (chamada feita só quando o mês é aberto na tela).
    if ($method === 'GET' && $path === 'mes') {
        exigirPermissao($pdo);
        $mes = isset($_GET['mes']) ? trim($_GET['mes']) : '';
        if ($mes === 'sem-data') {
            $st = $pdo->query("SELECT * FROM sensio_fretes WHERE data_venda IS NULL ORDER BY codigo LIMIT 5000");
        } elseif (preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $mes)) {
            $ini = $mes . '-01';
            $fim = date('Y-m-d', strtotime($ini . ' +1 month'));
            $st = $pdo->prepare("SELECT * FROM sensio_fretes WHERE data_venda >= ? AND data_venda < ? ORDER BY data_venda, codigo LIMIT 5000");
            $st->execute([$ini, $fim]);
        } else {
            resp(['error' => 'Informe o mês como AAAA-MM (ex.: mes=2026-11).'], 400);
        }
        $out = [];
        foreach ($st->fetchAll() as $r) { $out[] = linhaParaSaida($r, true); }
        resp(['mes' => $mes, 'resultados' => $out]);
    }

    // Busca em todo o histórico (a lista da tela só carrega os meses abertos).
    if ($method === 'GET' && $path === 'busca') {
        exigirPermissao($pdo);
        $q = trim(isset($_GET['q']) ? $_GET['q'] : '');
        if (mb_strlen($q) < 2) { resp(['error' => 'Digite ao menos 2 caracteres.'], 400); }
        $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $q) . '%';
        $st = $pdo->prepare("SELECT * FROM sensio_fretes WHERE codigo LIKE ? OR cliente LIKE ? OR vendedores LIKE ? ORDER BY data_venda DESC, codigo LIMIT 500");
        $st->execute([$like, $like, $like]);
        $out = [];
        foreach ($st->fetchAll() as $r) { $out[] = linhaParaSaida($r, true); }
        resp(['resultados' => $out, 'limitado' => count($out) >= 500]);
    }

    if ($method === 'GET' && $path === 'historico') {
        exigirPermissao($pdo);
        $lim = max(1, min(500, (int)(isset($_GET['limite']) ? $_GET['limite'] : 300)));
        $linhas = $pdo->query("SELECT * FROM sensio_fretes ORDER BY consultado_em DESC LIMIT " . $lim)->fetchAll();
        $out = [];
        foreach ($linhas as $r) { $out[] = linhaParaSaida($r, true); }
        resp(['resultados' => $out]);
    }

    if ($method === 'GET' && $path === 'status') {
        exigirAdmin($pdo);
        $s = $pdo->query("SELECT expira_em, atualizado_em, falha_em, falha_msg FROM sensio_sessao WHERE id = 1")->fetch();
        resp(['configurado' => sensioConfig() !== null, 'curl' => function_exists('curl_init'),
              'sessao_valida_ate' => $s ? $s['expira_em'] : null, 'ultimo_login' => $s ? $s['atualizado_em'] : null,
              'ultima_falha' => $s ? $s['falha_em'] : null, 'ultima_falha_msg' => $s ? $s['falha_msg'] : null]);
    }

    if ($method === 'DELETE' && preg_match('/^frete\/([0-9A-Za-z.\-]{1,30})$/', $path, $m)) {
        exigirAdmin($pdo);
        $pdo->prepare("DELETE FROM sensio_fretes WHERE codigo = ?")->execute([$m[1]]);
        resp(['success' => true]);
    }

    resp(['error' => 'Rota não encontrada.'], 404);
} catch (Exception $e) {
    resp(['error' => $e->getMessage()], 500);
}
