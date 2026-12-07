<?php
// ============================================================
// PORTEIRO DA API: toda rota exige login, menos as listadas como públicas.
// Cada API chama porteiro() logo depois de carregar o config.php.
// ============================================================
require_once __DIR__ . '/config.php';

function porteiro_negar($codigo, $mensagem) {
    http_response_code($codigo);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['success' => false, 'error' => $mensagem]);
    exit;
}

// Usuário do token "Authorization: Bearer <dados>.<assinatura>", ou null.
function porteiro_usuario() {
    if (strlen((string)CGP_TOKEN_SECRET) < 32) {
        porteiro_negar(500, 'Servidor sem CGP_TOKEN_SECRET (mínimo de 32 caracteres no config.php).');
    }
    $auth = '';
    if (!empty($_SERVER['HTTP_AUTHORIZATION'])) {
        $auth = $_SERVER['HTTP_AUTHORIZATION'];
    } elseif (!empty($_SERVER['REDIRECT_HTTP_AUTHORIZATION'])) {
        $auth = $_SERVER['REDIRECT_HTTP_AUTHORIZATION'];
    } elseif (function_exists('getallheaders')) {
        foreach (getallheaders() as $k => $v) {
            if (strtolower($k) === 'authorization') $auth = $v;
        }
    }
    if (!preg_match('/^Bearer\s+(.+)$/i', trim($auth), $m)) return null;

    $partes = explode('.', $m[1]);
    if (count($partes) !== 2) return null;
    if (!hash_equals(hash_hmac('sha256', $partes[0], CGP_TOKEN_SECRET), $partes[1])) return null;

    $dados = json_decode(base64_decode($partes[0]), true);
    if (!is_array($dados) || empty($dados['nome']) || !isset($dados['exp']) || $dados['exp'] < time()) return null;
    return $dados;
}

function porteiro_eh_admin($u) {
    return $u && ((isset($u['role']) && $u['role'] === 'admin') || strtoupper(trim($u['nome'])) === 'ADMIN');
}

/**
 * $publicas: lista de "METODO rota" liberadas sem login (a própria rota confere o token/QR do link).
 * $soAdmin:  lista de expressões regulares testadas contra "METODO rota".
 * $aceitaRota: true nas APIs que também leem ?rota=
 */
function porteiro(array $publicas = [], array $soAdmin = [], $aceitaRota = false) {
    $metodo = isset($_SERVER['REQUEST_METHOD']) ? $_SERVER['REQUEST_METHOD'] : 'GET';
    if ($metodo === 'OPTIONS') return;

    $rota = '';
    if (isset($_GET['route'])) $rota = $_GET['route'];
    elseif ($aceitaRota && isset($_GET['rota'])) $rota = $_GET['rota'];
    // essas APIs também aceitam a rota enviada por formulário: conferir a mesma que elas vão executar
    elseif ($aceitaRota && isset($_POST['route'])) $rota = $_POST['route'];
    elseif ($aceitaRota && isset($_POST['rota'])) $rota = $_POST['rota'];
    $rota = is_string($rota) ? trim($rota, '/') : '';
    $pedido = $metodo . ' ' . $rota;

    $u = porteiro_usuario();

    // A identidade vem SEMPRE do token: o que o navegador disser em X-Usuario / X-User-Role é descartado.
    $_SERVER['HTTP_X_USUARIO'] = $u ? $u['nome'] : '';
    $_SERVER['HTTP_X_USER_ROLE'] = $u ? (porteiro_eh_admin($u) ? 'admin' : (isset($u['role']) ? $u['role'] : 'user')) : '';

    if (in_array($pedido, $publicas, true)) return;
    if (!$u) porteiro_negar(401, 'Sessão inválida ou expirada. Faça login novamente.');

    foreach ($soAdmin as $regra) {
        if (preg_match($regra, $pedido) && !porteiro_eh_admin($u)) {
            porteiro_negar(403, 'Apenas administradores podem fazer isso.');
        }
    }
}

// ---- Freio contra tentativa de adivinhar senha: 10 erros por IP em 15 minutos ----
function porteiro_ip() {
    return substr(isset($_SERVER['REMOTE_ADDR']) ? $_SERVER['REMOTE_ADDR'] : '', 0, 45);
}

function porteiro_limite_login($pdo) {
    $pdo->exec("CREATE TABLE IF NOT EXISTS cgp_login_falhas (
        ip VARCHAR(45) NOT NULL, quando INT NOT NULL, INDEX idx_ip_quando (ip, quando))");
    $st = $pdo->prepare("SELECT COUNT(*) FROM cgp_login_falhas WHERE ip = ? AND quando > ?");
    $st->execute([porteiro_ip(), time() - 900]);
    if ((int)$st->fetchColumn() >= 10) porteiro_negar(429, 'Muitas tentativas. Aguarde 15 minutos.');
}

function porteiro_falha_login($pdo) {
    $pdo->prepare("INSERT INTO cgp_login_falhas (ip, quando) VALUES (?, ?)")->execute([porteiro_ip(), time()]);
}
