<?php
// ============================================================
// API EXPEDIÇÃO + MARCENARIA + NOTIFICAÇÕES
// Arquivo: /cgp/api_expedicao.php  (junto de producao.html, expedicao.html e marcenaria.html)
//
// ROTAS (?route=):
//  Expedição (link público)
//  - GET  expedicao_publico?t=TOKEN   dados do pedido pra tela pública (o token é a prova)
//  - POST expedicao_separar           { t }  botão "Separado" da tela pública -> PRODUZINDO
//  - POST expedicao_status            { id, status, updated_by }  troca de status (inclui
//                                     os status novos: EXPEDICAO, PARADO, PAUSADO)
//  - POST expedicao_link              { id }  devolve (e cria, se faltar) o link público
//
//  - POST pedido_urgente              { id, urgente: true|false, updated_by }  marca/desmarca o pedido como URGENTE
//  - POST expedicao_justificar        { id, justificado: true|false, motivo, updated_by }  justifica (ou remove a justificativa de) o
//                                     atraso de um pedido que está na expedição (ex.: falta de material)
//  - POST expedicao_justificar_link   { t, motivo, nome? }  pedido de justificativa pelo link público da expedição (token = prova):
//                                     vira uma solicitação (tipo 'justificativa') que alguém do CGP precisa aceitar (solicitacao_decidir)
//
//  Marcenaria (tela pública tipo "painel de cozinha")
//  - GET  marcenaria_lista            pedidos em PRODUZINDO + concluídos recentes + responsáveis
//  - POST marcenaria_concluir         { id, registrado_por, vaga, chave }  conclui o pedido;
//                                     "chave" é o conteúdo do QR de liberação
//    (também aceita chave = "GAPED:<token>", o QR individual do pedido: conclui sem o QR fixo da marcenaria)
//  - GET  marcenaria_qr_pedidos       (só admin logado) token do QR individual de cada pedido em produção
//  - GET  marcenaria_qr_token         (logado) ?numero=N  token do QR individual de um pedido (mini QR da OP)
//  - GET  marcenaria_admin            (só admin logado) QR de liberação, link e responsáveis
//  - POST marcenaria_qr_regenerar     (só admin logado) gera um QR novo e invalida o antigo
//  - POST marcenaria_responsaveis     (só admin logado) { lista: ["Nome", ...] }
//  - GET  marcenaria_aparelhos        (só admin logado) aparelhos que abriram a marcenaria (IP, modelo, último acesso)
//  - POST marcenaria_aparelho_nome    (só admin logado) { aparelho_id, apelido }  nome amigável do aparelho
//    (a tela manda ?ap=<id do aparelho>&ad=<descrição> em todas as chamadas; concluir/solicitar gravam IP + aparelho)
//
//  Fila "Marcenaria" do Gerenciar Pedidos (pedidos.html) — usa o mesmo calendário/tabela do producao.html
//  - GET  marcenaria_carga            ?inicio=&fim=  serviços (M+U+C) e pedidos de cada dia, para o mini-calendário
//  - GET  marcenaria_pedido           ?id_pedido=  situação do pedido na marcenaria (data, status, quem concluiu, vaga) + responsáveis
//  - GET  marcenaria_situacoes        lançamentos abertos (não concluídos) com status e desde quando estão nele (para o "tempo na fila" / atrasos)
//  - POST marcenaria_agendar          { id_pedido, cliente, vendedor, data, montagem, usinagem, corte, usuario }  cria (EXPEDICAO = aguardando separação) ou reagenda
//  - POST marcenaria_concluir_cgp     { id, registrado_por, vaga, usuario }  conclui pelo CGP (sem QR) gravando vaga e marceneiro
//    (produzindo/pausado/parado continuam pela rota expedicao_status)
//
//  Alteração de pedido pedida pela marcenaria (precisa do QR e da aprovação de alguém logado no CGP)
//  - POST marcenaria_solicitar        { id, tipo: vaga|reabrir|outro, vaga_nova?, detalhe?, motivo, solicitante, chave }
//  - GET  solicitacoes_pendentes      (login) pedidos de alteração aguardando decisão
//  - POST solicitacao_decidir         (login) { id, decisao: aceitar|recusar, observacao? }
//
//  Separação para carregamento (carregamento.php): carregamento_liberar / _status / _reabrir (CGP) e
//  carregamento_publico / _separar / _extra / _obs / _concluir (link público com token)
//
//  Notificações do sininho (index.html)
//  - GET  notificacoes                não lidas: pedidos separados e concluídos na marcenaria
//  - POST notificacoes_ler            { ids:[..] } ou { tipo } ou { todas:true }
//
//  Site-gralha como validador (gralha_sync.php) — configurado no Painel Admin (admin.html)
//  - GET  gralha_sync                 (admin logado OU ?chave=) compara com o site-gralha e relata; só grava no modo AUTOMÁTICO
//                                     (Expedição -> Produzindo -> Concluído, sem vaga); &simular=1 força só relatório
//  - GET  gralha_pedido?numero=   (login) card do pedido no site-gralha (para importar no pedidos.html)
//  - POST gralha_status           (login) { numeros:[..] } etapa de cada pedido no site-gralha (coluna da grade)
//  - GET/POST gralha_modo             (admin) lê / troca o modo manual|automatico
//  - POST gralha_credenciais          (admin) usuário/senha (criptografada) do site-gralha e trava de lote
//  - POST gralha_chave                (admin) nova chave para o cron  |  POST gralha_testar (admin) testa o login
//
// Se auto-migra: coluna token_expedicao na tabela `producao`, troca do tipo da coluna
// `status` de ENUM para VARCHAR (se ainda for ENUM) e cria as tabelas cgp_notificacoes
// e marcenaria_config. A vaga e quem concluiu ficam dentro do status_history do pedido.
// ============================================================

header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization, X-Usuario');
header('Access-Control-Max-Age: 600');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') { http_response_code(200); exit; }

const STATUS_VALIDOS = ['NAO_INICIADO', 'EXPEDICAO', 'PRODUZINDO', 'CONCLUIDO', 'PARADO', 'PAUSADO'];
const PREFIXO_QR = 'GAMARC:';
const PREFIXO_QR_PEDIDO = 'GAPED:';   // QR individual do pedido (impresso junto da porta): abre a marcenaria já no pedido
const LIMITE_SERVICOS_DIA = 50;     // dia da marcenaria com mais que isso de serviços = sobrecarregado, o pedido pula pro dia seguinte

// Mesmo segredo do api_proxy.php (assina o token de login do CGP). Só é usado aqui pra
// reconhecer o admin logado nas rotas marcenaria_admin / qr_regenerar / responsaveis.
// Se um dia trocar o segredo no api_proxy.php, troque aqui também.
require_once __DIR__ . '/config.php'; // CGP_TOKEN_SECRET fica no config.php
require_once __DIR__ . '/auth.php';
$publicas = [
    // link com token
    'GET expedicao_publico', 'POST expedicao_separar', 'POST expedicao_justificar_link',
    'GET carregamento_publico', 'POST carregamento_separar', 'POST carregamento_extra', 'POST carregamento_obs', 'POST carregamento_concluir',
    // tela da marcenaria (concluir/solicitar exigem o QR de liberação)
    'GET marcenaria_lista', 'POST marcenaria_concluir', 'POST marcenaria_solicitar',
];
// agendador (cron): a própria rota confere a chave
if (!empty($_GET['chave'])) { $publicas[] = 'GET gralha_sync'; $publicas[] = 'POST gralha_sync'; }
porteiro($publicas);

// ---- CONEXÃO (mesmo banco do api_producao.php / api_pedidos.php) ----
require_once __DIR__ . '/config.php';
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

// ---- HELPERS ----
$method = $_SERVER['REQUEST_METHOD'];
$path = isset($_GET['route']) ? trim($_GET['route'], '/') : '';

function body() { return json_decode(file_get_contents('php://input'), true) ?: []; }

function cabecalho($nome) {
    $h = function_exists('getallheaders') ? getallheaders() : [];
    foreach ($h as $k => $v) { if (strtolower($k) === strtolower($nome)) return $v; }
    return '';
}

function usuarioAtual() {
    $u = isset($_SERVER['HTTP_X_USUARIO']) ? $_SERVER['HTTP_X_USUARIO'] : '';
    return $u !== '' ? $u : 'SISTEMA';
}

// Lê o "Authorization: Bearer <token>" do CGP (mesmo formato do api_proxy.php).
function usuarioDoToken() {
    $auth = cabecalho('Authorization');
    if ($auth === '' && !empty($_SERVER['HTTP_AUTHORIZATION'])) $auth = $_SERVER['HTTP_AUTHORIZATION'];
    if ($auth === '' && !empty($_SERVER['REDIRECT_HTTP_AUTHORIZATION'])) $auth = $_SERVER['REDIRECT_HTTP_AUTHORIZATION'];
    if (!preg_match('/^Bearer\s+(.+)$/i', trim($auth), $m)) return null;

    $partes = explode('.', $m[1]);
    if (count($partes) !== 2) return null;
    if (!hash_equals(hash_hmac('sha256', $partes[0], CGP_TOKEN_SECRET), $partes[1])) return null;

    $dados = json_decode(base64_decode($partes[0]), true);
    if (!$dados || !isset($dados['exp']) || $dados['exp'] < time()) return null;
    return $dados;
}

function exigirLogin() {
    $u = usuarioDoToken();
    if (!$u) responder(['error' => 'Sessão inválida ou expirada. Abra pelo sistema (index.html) já logado.'], 401);
    return $u;
}

// Mesma regra do index.html: role admin ou o super admin ADMIN.
function exigirAdmin() {
    $u = exigirLogin();
    $ehAdmin = (isset($u['role']) && $u['role'] === 'admin') || strtoupper(trim(isset($u['nome']) ? $u['nome'] : '')) === 'ADMIN';
    if (!$ehAdmin) responder(['error' => 'Apenas administradores podem fazer isso.'], 403);
    return $u;
}

// As telas públicas ficam uma pasta acima desta API (/cgp/expedicao.html; a API fica em /cgp/api).
function linkDaPasta($arquivo) {
    $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
    $host = isset($_SERVER['HTTP_HOST']) ? $_SERVER['HTTP_HOST'] : 'SEU-DOMINIO';
    $dir = rtrim(dirname(dirname(isset($_SERVER['SCRIPT_NAME']) ? $_SERVER['SCRIPT_NAME'] : '/cgp/api/api_expedicao.php')), '/');
    return $scheme . '://' . $host . $dir . '/' . $arquivo;
}

function linkPublico($token) { return linkDaPasta('expedicao.html?t=' . $token); }

function garantirEstrutura($pdo) {
    $cols = [];
    foreach ($pdo->query("SHOW COLUMNS FROM `producao`")->fetchAll() as $c) { $cols[$c['Field']] = $c; }

    if (!isset($cols['token_expedicao'])) {
        try { $pdo->exec("ALTER TABLE `producao` ADD COLUMN `token_expedicao` VARCHAR(64) DEFAULT NULL"); } catch (PDOException $e) { /* já existe */ }
        try { $pdo->exec("ALTER TABLE `producao` ADD INDEX `idx_token_expedicao` (`token_expedicao`)"); } catch (PDOException $e) { /* já existe */ }
    }

    // Pedido URGENTE: a marcenaria vê na frente de todos (o proxy antigo ignora essa coluna, por isso a rota pedido_urgente).
    if (!isset($cols['urgente'])) {
        try { $pdo->exec("ALTER TABLE `producao` ADD COLUMN `urgente` TINYINT(1) NOT NULL DEFAULT 0"); } catch (PDOException $e) { /* já existe */ }
    }

    // Com a coluna como ENUM('NAO_INICIADO','PRODUZINDO','CONCLUIDO') o banco recusa
    // EXPEDICAO/PARADO/PAUSADO — troca por VARCHAR mantendo nulidade e default.
    if (isset($cols['status']) && stripos($cols['status']['Type'], 'enum') === 0) {
        $aceitaNulo = (isset($cols['status']['Null']) ? $cols['status']['Null'] : 'NO') === 'YES';
        $padrao = isset($cols['status']['Default']) ? $cols['status']['Default'] : null;
        $padraoSql = $padrao !== null ? 'DEFAULT ' . $pdo->quote($padrao) : ($aceitaNulo ? 'DEFAULT NULL' : '');
        try {
            $pdo->exec("ALTER TABLE `producao` MODIFY `status` VARCHAR(20) " . ($aceitaNulo ? 'NULL' : 'NOT NULL') . " $padraoSql");
        } catch (PDOException $e) { /* sem permissão de ALTER: segue, mas os status novos podem falhar */ }
    }

}

// Sininho do index.html + configuração da marcenaria (chave do QR e lista de responsáveis).
// Só roda nas rotas que usam essas tabelas, e uma falha aqui (ex.: banco sem permissão de CREATE)
// não pode derrubar as rotas antigas da expedição.
function garantirTabelasAuxiliares($pdo) {
    try {
    $pdo->exec("CREATE TABLE IF NOT EXISTS `cgp_notificacoes` (
        `id` INT AUTO_INCREMENT PRIMARY KEY,
        `tipo` VARCHAR(30) NOT NULL,
        `producao_id` INT DEFAULT NULL,
        `id_pedido` VARCHAR(60) DEFAULT NULL,
        `cliente` VARCHAR(255) DEFAULT NULL,
        `detalhe` VARCHAR(255) DEFAULT NULL,
        `criado_em` DATETIME NOT NULL,
        `lido` TINYINT(1) NOT NULL DEFAULT 0,
        `lido_por` VARCHAR(80) DEFAULT NULL,
        `lido_em` DATETIME DEFAULT NULL,
        INDEX `idx_lido_tipo` (`lido`, `tipo`)
    ) DEFAULT CHARSET=utf8mb4");
    $pdo->exec("CREATE TABLE IF NOT EXISTS `marcenaria_solicitacoes` (
        `id` INT AUTO_INCREMENT PRIMARY KEY,
        `producao_id` INT NOT NULL,
        `id_pedido` VARCHAR(60) DEFAULT NULL,
        `cliente` VARCHAR(255) DEFAULT NULL,
        `tipo` VARCHAR(20) NOT NULL,
        `vaga_nova` VARCHAR(40) DEFAULT NULL,
        `detalhe` VARCHAR(300) DEFAULT NULL,
        `motivo` VARCHAR(500) NOT NULL,
        `solicitante` VARCHAR(80) NOT NULL,
        `status` VARCHAR(15) NOT NULL DEFAULT 'pendente',
        `criado_em` DATETIME NOT NULL,
        `decidido_por` VARCHAR(80) DEFAULT NULL,
        `decidido_em` DATETIME DEFAULT NULL,
        `observacao` VARCHAR(300) DEFAULT NULL,
        INDEX `idx_sol_status` (`status`),
        INDEX `idx_sol_producao` (`producao_id`)
    ) DEFAULT CHARSET=utf8mb4");
    $pdo->exec("CREATE TABLE IF NOT EXISTS `marcenaria_config` (
        `chave` VARCHAR(40) NOT NULL PRIMARY KEY,
        `valor` TEXT
    ) DEFAULT CHARSET=utf8mb4");
    // Aparelhos que abriram a marcenaria (IP + tipo de aparelho + apelido dado pelo admin).
    $pdo->exec("CREATE TABLE IF NOT EXISTS `marcenaria_aparelhos` (
        `aparelho_id` VARCHAR(40) NOT NULL PRIMARY KEY,
        `apelido` VARCHAR(60) DEFAULT NULL,
        `descricao` VARCHAR(160) DEFAULT NULL,
        `ip` VARCHAR(45) DEFAULT NULL,
        `origem` VARCHAR(90) DEFAULT NULL,
        `ultimo_responsavel` VARCHAR(80) DEFAULT NULL,
        `primeiro_acesso` DATETIME NOT NULL,
        `ultimo_acesso` DATETIME NOT NULL,
        `acessos` INT NOT NULL DEFAULT 1,
        INDEX `idx_apar_ultimo` (`ultimo_acesso`)
    ) DEFAULT CHARSET=utf8mb4");
    // De onde veio cada pedido de alteração (a tabela já existe nos servidores que rodaram a versão anterior).
    $colsSol = [];
    foreach ($pdo->query("SHOW COLUMNS FROM `marcenaria_solicitacoes`")->fetchAll() as $c) { $colsSol[$c['Field']] = true; }
    if (!isset($colsSol['ip'])) { try { $pdo->exec("ALTER TABLE `marcenaria_solicitacoes` ADD COLUMN `ip` VARCHAR(45) DEFAULT NULL"); } catch (PDOException $e) { /* sem permissão: segue sem */ } }
    if (!isset($colsSol['aparelho'])) { try { $pdo->exec("ALTER TABLE `marcenaria_solicitacoes` ADD COLUMN `aparelho` VARCHAR(160) DEFAULT NULL"); } catch (PDOException $e) { /* sem permissão: segue sem */ } }
    } catch (PDOException $e) { /* as rotas novas devolvem o erro do banco se a tabela realmente não existir */ }
}

function lerConfig($pdo, $chave, $padrao = null) {
    $st = $pdo->prepare("SELECT valor FROM marcenaria_config WHERE chave = ?");
    $st->execute([$chave]);
    $r = $st->fetch();
    return $r ? $r['valor'] : $padrao;
}

function gravarConfig($pdo, $chave, $valor) {
    $pdo->prepare("INSERT INTO marcenaria_config (chave, valor) VALUES (?, ?) ON DUPLICATE KEY UPDATE valor = VALUES(valor)")->execute([$chave, $valor]);
}

// IP de quem chamou a API. Atrás do Cloudflare/proxy o REMOTE_ADDR seria o do proxy, então vale o cabeçalho que ele manda.
// (É só pra registro/auditoria — nunca usado pra liberar nada.)
function ipDoVisitante() {
    foreach (['HTTP_CF_CONNECTING_IP', 'HTTP_X_REAL_IP', 'HTTP_X_FORWARDED_FOR', 'REMOTE_ADDR'] as $k) {
        if (empty($_SERVER[$k])) continue;
        $ip = trim(explode(',', $_SERVER[$k])[0]);
        if (filter_var($ip, FILTER_VALIDATE_IP)) return $ip;
    }
    return '';
}

// Identifica o aparelho que fez a chamada: id sorteado e guardado no próprio aparelho + descrição ("Samsung SM-A546 • Android 14 • Chrome")
// mandados pela tela (?ap=&ad=), mais o IP visto aqui no servidor. Devolve ['id','texto','ip','origem'].
// $registrar = true grava/atualiza a linha do aparelho (no máximo 1 gravação por minuto por aparelho nos "só olhando").
function identificarAparelho($pdo, $registrar, $responsavel = '') {
    $id = isset($_GET['ap']) ? (string)$_GET['ap'] : '';
    if (!preg_match('/^[A-Za-z0-9-]{8,40}$/', $id)) $id = '';
    $desc = textoLimpo(isset($_GET['ad']) ? $_GET['ad'] : '', 160);
    $ip = ipDoVisitante();
    $u = usuarioDoToken();
    $origem = $u && !empty($u['nome']) ? 'CGP: ' . textoLimpo($u['nome'], 70) : 'Link público';
    $apelido = '';

    if ($id !== '') {
        try {
            $st = $pdo->prepare("SELECT apelido, ultimo_acesso FROM marcenaria_aparelhos WHERE aparelho_id = ?");
            $st->execute([$id]);
            $ja = $st->fetch();
            $agora = date('Y-m-d H:i:s');
            if (!$ja) {
                if ($registrar) {
                    $pdo->prepare("INSERT INTO marcenaria_aparelhos (aparelho_id, descricao, ip, origem, ultimo_responsavel, primeiro_acesso, ultimo_acesso, acessos) VALUES (?, ?, ?, ?, ?, ?, ?, 1)")
                        ->execute([$id, $desc, $ip, $origem, $responsavel !== '' ? $responsavel : null, $agora, $agora]);
                }
            } else {
                $apelido = (string)$ja['apelido'];
                $velho = strtotime($ja['ultimo_acesso']) < time() - 60;
                if ($registrar && ($velho || $responsavel !== '')) {
                    $pdo->prepare("UPDATE marcenaria_aparelhos SET descricao = ?, ip = ?, origem = ?, ultimo_acesso = ?, acessos = acessos + 1,
                            ultimo_responsavel = COALESCE(?, ultimo_responsavel) WHERE aparelho_id = ?")
                        ->execute([$desc, $ip, $origem, $agora, $responsavel !== '' ? $responsavel : null, $id]);
                }
            }
        } catch (PDOException $e) { /* o registro de aparelhos nunca pode derrubar a tela da marcenaria */ }
    }

    $texto = $apelido !== '' ? $apelido . ($desc !== '' ? ' (' . $desc . ')' : '') : $desc;
    return ['id' => $id, 'texto' => textoLimpo($texto, 160), 'ip' => $ip, 'origem' => $origem];
}

function listaResponsaveis($pdo) {
    $l = json_decode((string)lerConfig($pdo, 'responsaveis', '[]'), true);
    return is_array($l) ? array_values($l) : [];
}

// Chave do QR de liberação: criada na primeira vez que o admin abre a tela.
function chaveQr($pdo, $criarSeFaltar) {
    $k = lerConfig($pdo, 'chave_qr');
    if (($k === null || $k === '') && $criarSeFaltar) {
        $k = bin2hex(random_bytes(16));
        gravarConfig($pdo, 'chave_qr', $k);
    }
    return $k;
}

// Token do QR individual do pedido: HMAC do número do pedido com a chave do QR de liberação.
// Gerar um QR novo de liberação (marcenaria_qr_regenerar) também invalida os QRs individuais já impressos.
function tokenQrPedido($pdo, $idPedido) {
    $chave = chaveQr($pdo, true);
    return substr(hash_hmac('sha256', 'pedido:' . trim((string)$idPedido), (string)$chave), 0, 20);
}

// Confere o conteúdo lido do QR com a chave guardada no servidor (responde o erro e encerra se não bater).
function exigirChaveQr($pdo, $recebida) {
    $real = chaveQr($pdo, false);
    if ($real === null || $real === '') {
        responder(['error' => 'O QR de liberação ainda não foi gerado. Peça ao administrador para abrir o menu Pedidos marcenaria no CGP.'], 503);
    }
    $recebida = trim((string)$recebida);
    if (strpos($recebida, PREFIXO_QR) === 0) $recebida = substr($recebida, strlen(PREFIXO_QR));
    if (!hash_equals($real, $recebida)) {
        responder(['error' => 'QR de liberação inválido. Escaneie o QR oficial da marcenaria.'], 403);
    }
}

function anexarHistorico($row, $status, $usuario, $extra = [], $entradasExtras = []) {
    $h = [];
    if (!empty($row['status_history'])) {
        $h = json_decode($row['status_history'], true);
        if (!is_array($h)) $h = [];
    }
    $h[] = array_merge(['status' => $status, 'data_hora' => date('Y-m-d H:i:s'), 'usuario' => $usuario], $extra);
    foreach ($entradasExtras as $e) $h[] = $e;
    return json_encode($h);
}

// Data de hoje no horário de Brasília (o servidor pode estar em outro fuso; depois das 21h o "hoje" dele já seria amanhã).
function hojeBrasil($dias = 0) {
    try { $d = new DateTime('now', new DateTimeZone('America/Sao_Paulo')); } catch (Exception $e) { $d = new DateTime('now'); }
    if ($dias) $d->modify(($dias > 0 ? '+' : '') . $dias . ' day');
    return $d->format('Y-m-d');
}

// Prazo da marcenaria: 24h depois da separação (= amanhã). Nunca antecipa um prazo que a administração
// já tinha marcado mais adiante. Se o dia escolhido já tem mais de LIMITE_SERVICOS_DIA serviços (pedidos
// ainda não concluídos), pula pro dia seguinte, e assim por diante até achar um dia com folga.
// Devolve ['data' => 'Y-m-d', 'puladas' => quantos dias foram pulados por sobrecarga].
function calcularNovaDataProducao($pdo, $row) {
    $alvo = hojeBrasil(1);
    $planejada = substr((string)$row['data_producao'], 0, 10);
    if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $planejada) && $planejada > $alvo) $alvo = $planejada;

    $puladas = 0;
    $st = $pdo->prepare("SELECT COALESCE(SUM(montagem + usinagem + corte), 0) FROM producao WHERE data_producao = ? AND id <> ? AND status <> 'CONCLUIDO'");
    for ($i = 0; $i < 60; $i++) {
        $st->execute([$alvo, (int)$row['id']]);
        if ((int)$st->fetchColumn() <= LIMITE_SERVICOS_DIA) break;
        $alvo = date('Y-m-d', strtotime($alvo . ' +1 day'));
        $puladas++;
    }
    return ['data' => $alvo, 'puladas' => $puladas];
}

// Quando o pedido saiu da Expedição (data_hora da transição seguinte à última entrada em EXPEDICAO).
function dataSaidaExpedicao($statusHistory) {
    $h = json_decode((string)$statusHistory, true);
    if (!is_array($h)) return null;
    $ultimaEntrada = -1;
    foreach ($h as $i => $e) {
        if (isset($e['status']) && $e['status'] === 'EXPEDICAO') $ultimaEntrada = $i;
    }
    if ($ultimaEntrada === -1) return null;
    // só conta troca de status de verdade (eventos como JUSTIFICATIVA, URGENCIA, REAGENDADO e ALTERACAO ficam no meio do caminho)
    for ($j = $ultimaEntrada + 1; $j < count($h); $j++) {
        if (isset($h[$j]['status']) && $h[$j]['status'] !== 'EXPEDICAO' && in_array($h[$j]['status'], STATUS_VALIDOS, true)) {
            return isset($h[$j]['data_hora']) ? $h[$j]['data_hora'] : null;
        }
    }
    return null;
}

// Última entrada do histórico com esse status (ou null).
function ultimaEntrada($statusHistory, $status) {
    $h = json_decode((string)$statusHistory, true);
    if (!is_array($h)) return null;
    for ($i = count($h) - 1; $i >= 0; $i--) {
        if (isset($h[$i]['status']) && $h[$i]['status'] === $status) return $h[$i];
    }
    return null;
}

// Justificativa de atraso vigente na passagem atual do pedido pela expedição (a última entrada JUSTIFICATIVA depois do último
// EXPEDICAO; justificado:false remove). Devolve ['motivo','usuario','data_hora'] ou null.
function justificativaAtual($statusHistory) {
    $h = json_decode((string)$statusHistory, true);
    if (!is_array($h)) return null;
    $just = null;
    foreach ($h as $e) {
        if (!isset($e['status'])) continue;
        if ($e['status'] === 'EXPEDICAO') $just = null;
        elseif ($e['status'] === 'JUSTIFICATIVA') {
            $just = (isset($e['justificado']) && $e['justificado'] === false) ? null : [
                'motivo' => isset($e['motivo']) ? $e['motivo'] : '',
                'usuario' => isset($e['usuario']) ? $e['usuario'] : '',
                'aprovado_por' => isset($e['aprovado_por']) ? $e['aprovado_por'] : null,
                'data_hora' => isset($e['data_hora']) ? $e['data_hora'] : null
            ];
        }
    }
    return $just;
}

// Grava (ou remove) a justificativa de atraso de um pedido que está na expedição — usada pelo producao.html e pelo link da expedição.
// Devolve ['ok' => true] ou ['erro' => mensagem, 'codigo' => http].
function aplicarJustificativa($pdo, $id, $justificado, $motivo, $usuario, $extra = [], $atualizadoPor = null) {
    $pdo->beginTransaction();
    try {
        $st = $pdo->prepare("SELECT * FROM producao WHERE id = ? FOR UPDATE");
        $st->execute([$id]);
        $row = $st->fetch();
        if (!$row) { $pdo->rollBack(); return ['erro' => 'Produção não encontrada.', 'codigo' => 404]; }
        if ($row['status'] !== 'EXPEDICAO') { $pdo->rollBack(); return ['erro' => 'Este pedido não está mais na expedição.', 'codigo' => 409]; }

        $dados = array_merge(['justificado' => $justificado], $extra);
        if ($justificado) $dados['motivo'] = $motivo;
        $hist = anexarHistorico($row, 'JUSTIFICATIVA', $usuario, $dados);
        $pdo->prepare("UPDATE producao SET status_history = ?, updated_by = ?, updated_at = NOW() WHERE id = ?")
            ->execute([$hist, $atualizadoPor !== null ? $atualizadoPor : $usuario, $id]);
        $pdo->commit();
        return ['ok' => true];
    } catch (Exception $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}

function buscarPorToken($pdo, $token) {
    if (!preg_match('/^[a-f0-9]{16,64}$/', $token)) return null;
    $st = $pdo->prepare("SELECT * FROM producao WHERE token_expedicao = ?");
    $st->execute([$token]);
    $row = $st->fetch();
    return $row ? $row : null;
}

// Troca o status com histórico. $somenteSe: só troca se o status atual for esse (evita
// corrida entre o link público e a troca manual na tela de produção).
// $extras['historico']: campos a mais na entrada do histórico (ex.: vaga, registrado_por).
// $extras['campos']: colunas a gravar junto (ex.: data_producao).
function mudarStatus($pdo, $id, $novo, $usuario, $somenteSe = null, $extras = []) {
    $pdo->beginTransaction();
    try {
        $st = $pdo->prepare("SELECT * FROM producao WHERE id = ? FOR UPDATE");
        $st->execute([$id]);
        $row = $st->fetch();
        if (!$row) { $pdo->rollBack(); return ['erro' => 'nao_encontrado']; }

        $atual = $row['status'];
        if ($somenteSe !== null && $atual !== $somenteSe) { $pdo->rollBack(); return ['erro' => 'status_diferente', 'row' => $row]; }

        $mudou = ($atual !== $novo);
        $sets = ['updated_by = ?', 'updated_at = NOW()'];
        $vals = [$usuario];
        $reagendado = null;
        if ($mudou) {
            // Separado pela expedição: o pedido ganha 24h de prazo na marcenaria (e vai pro dia certo do calendário).
            $entradasExtras = [];
            if ($atual === 'EXPEDICAO' && $novo === 'PRODUZINDO') {
                $nova = calcularNovaDataProducao($pdo, $row);
                $anterior = substr((string)$row['data_producao'], 0, 10);
                if ($nova['data'] !== $anterior) {
                    $sets[] = 'data_producao = ?';
                    $vals[] = $nova['data'];
                    $motivo = 'Prazo de 24h para a marcenaria a partir da separação';
                    if ($nova['puladas'] > 0) {
                        $motivo .= ' (pulou ' . $nova['puladas'] . ($nova['puladas'] === 1 ? ' dia' : ' dias') . ' porque o dia estava com mais de ' . LIMITE_SERVICOS_DIA . ' serviços)';
                    }
                    $entradasExtras[] = ['status' => 'REAGENDADO', 'data_hora' => date('Y-m-d H:i:s'), 'usuario' => 'Sistema',
                                         'de' => $anterior, 'para' => $nova['data'], 'motivo' => $motivo, 'puladas' => $nova['puladas']];
                    $reagendado = ['de' => $anterior, 'para' => $nova['data'], 'puladas' => $nova['puladas']];
                }
            }
            // Concluído: o pedido passa a contar no dia em que foi concluído (mesmo que o previsto fosse mais adiante),
            // por qualquer caminho (QR da marcenaria, CGP, producao.html). Só não mexe se quem chamou já definiu a data.
            if ($novo === 'CONCLUIDO' && !isset($extras['campos']['data_producao'])) {
                $hoje = hojeBrasil();
                $anteriorConc = substr((string)$row['data_producao'], 0, 10);
                if ($anteriorConc !== $hoje) {
                    $sets[] = 'data_producao = ?';
                    $vals[] = $hoje;
                }
            }
            $sets[] = 'status = ?';
            $vals[] = $novo;
            $sets[] = 'status_history = ?';
            $vals[] = anexarHistorico($row, $novo, $usuario, isset($extras['historico']) ? $extras['historico'] : [], $entradasExtras);
        }
        if (!empty($extras['campos'])) {
            foreach ($extras['campos'] as $coluna => $valor) {
                $sets[] = "`$coluna` = ?";
                $vals[] = $valor;
            }
        }
        if ($novo === 'EXPEDICAO' && empty($row['token_expedicao'])) {
            $sets[] = 'token_expedicao = ?';
            $vals[] = bin2hex(random_bytes(16));
        }
        $vals[] = $id;
        $pdo->prepare("UPDATE producao SET " . implode(', ', $sets) . " WHERE id = ?")->execute($vals);
        $pdo->commit();
    } catch (Exception $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }

    $st = $pdo->prepare("SELECT * FROM producao WHERE id = ?");
    $st->execute([$id]);
    return ['row' => $st->fetch(), 'mudou' => $mudou, 'reagendado' => $reagendado];
}

// Aplica no pedido uma alteração pedida pela marcenaria e já aceita. Tudo vai pro status_history
// (evento "ALTERACAO" com motivo, solicitante e quem aprovou) — é o que a linha do tempo do producao.html mostra.
// Devolve ['ok' => true] ou ['erro' => 'mensagem'] quando o pedido mudou de situação desde o pedido.
function aplicarAlteracao($pdo, $sol, $quem) {
    // Justificativa de atraso pedida pelo link da expedição: aceitar = gravar a justificativa (fora da média/atrasados)
    if ($sol['tipo'] === 'justificativa') {
        $extra = ['solicitante' => $sol['solicitante'], 'aprovado_por' => $quem];
        if (!empty($sol['ip'])) $extra['ip'] = $sol['ip'];
        $r = aplicarJustificativa($pdo, (int)$sol['producao_id'], true, $sol['motivo'], $sol['solicitante'], $extra, $quem);
        if (isset($r['erro'])) return ['erro' => 'O pedido já saiu da expedição, então a justificativa não pôde ser aplicada.'];
        return ['ok' => true];
    }
    $pdo->beginTransaction();
    try {
        $st = $pdo->prepare("SELECT * FROM producao WHERE id = ? FOR UPDATE");
        $st->execute([(int)$sol['producao_id']]);
        $row = $st->fetch();
        if (!$row) { $pdo->rollBack(); return ['erro' => 'O pedido não existe mais.']; }

        $h = json_decode((string)$row['status_history'], true);
        if (!is_array($h)) $h = [];
        $agora = date('Y-m-d H:i:s');
        $evento = ['status' => 'ALTERACAO', 'data_hora' => $agora, 'usuario' => $quem, 'tipo' => $sol['tipo'],
                   'motivo' => $sol['motivo'], 'solicitante' => $sol['solicitante'], 'aprovado_por' => $quem];
        if (!empty($sol['ip'])) $evento['ip'] = $sol['ip'];
        if (!empty($sol['aparelho'])) $evento['aparelho'] = $sol['aparelho'];
        $novoStatus = null;

        if ($sol['tipo'] === 'vaga' || $sol['tipo'] === 'reabrir') {
            $idx = -1;
            for ($i = count($h) - 1; $i >= 0; $i--) {
                if (isset($h[$i]['status']) && $h[$i]['status'] === 'CONCLUIDO') { $idx = $i; break; }
            }
            if ($row['status'] !== 'CONCLUIDO' || $idx < 0 || !isset($h[$idx]['vaga'])) {
                $pdo->rollBack();
                return ['erro' => 'O pedido não está mais concluído pela marcenaria, então a alteração não pôde ser aplicada.'];
            }
            if ($sol['tipo'] === 'vaga') {
                $evento['de'] = $h[$idx]['vaga'];
                $evento['para'] = $sol['vaga_nova'];
                if (!isset($h[$idx]['vaga_anterior'])) $h[$idx]['vaga_anterior'] = $h[$idx]['vaga'];
                $h[$idx]['vaga'] = $sol['vaga_nova'];
                $h[] = $evento;
            } else {
                $h[] = $evento;
                $h[] = ['status' => 'PRODUZINDO', 'data_hora' => $agora, 'usuario' => 'Reaberto (alteração aceita por ' . $quem . ')'];
                $novoStatus = 'PRODUZINDO';
            }
        } else {
            if ($row['status'] !== 'PRODUZINDO' && $row['status'] !== 'CONCLUIDO') {
                $pdo->rollBack();
                return ['erro' => 'O pedido mudou de situação, então a alteração não pôde ser registrada.'];
            }
            $evento['descricao'] = $sol['detalhe'];
            $h[] = $evento;
        }

        $sets = 'status_history = ?, updated_by = ?, updated_at = NOW()';
        $vals = [json_encode($h), $quem];
        if ($novoStatus !== null) { $sets .= ', status = ?'; $vals[] = $novoStatus; }
        $vals[] = (int)$sol['producao_id'];
        $pdo->prepare("UPDATE producao SET $sets WHERE id = ?")->execute($vals);
        $pdo->commit();
        return ['ok' => true];
    } catch (Exception $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}

// O aviso do sininho é secundário: se falhar, o pedido já mudou de status e a tela pública não deve dar erro.
function criarNotificacao($pdo, $tipo, $row, $detalhe = null) {
    try {
        $pdo->prepare("INSERT INTO cgp_notificacoes (tipo, producao_id, id_pedido, cliente, detalhe, criado_em) VALUES (?, ?, ?, ?, ?, ?)")
            ->execute([$tipo, (int)$row['id'], (string)$row['id_pedido'], (string)$row['cliente'], $detalhe, date('Y-m-d H:i:s')]);
    } catch (PDOException $e) { /* segue sem o aviso */ }
}

function textoLimpo($valor, $max) {
    $t = preg_replace('/[\x00-\x1F\x7F]+/u', ' ', (string)$valor);
    $t = trim(preg_replace('/\s+/u', ' ', (string)$t));
    return function_exists('mb_substr') ? mb_substr($t, 0, $max, 'UTF-8') : substr($t, 0, $max);
}

function tamanhoTexto($t) { return function_exists('mb_strlen') ? mb_strlen($t, 'UTF-8') : strlen($t); }
function minusculo($t) { return function_exists('mb_strtolower') ? mb_strtolower($t, 'UTF-8') : strtolower($t); }

function responder($dados, $codigo = 200) {
    http_response_code($codigo);
    echo json_encode($dados);
    exit;
}

// ---- Fila "Marcenaria" do pedidos.html ----
function colunasProducao($pdo) {
    static $cols = null;
    if ($cols === null) {
        $cols = [];
        foreach ($pdo->query("SHOW COLUMNS FROM `producao`")->fetchAll() as $c) { $cols[$c['Field']] = true; }
    }
    return $cols;
}

function dataValida($d) {
    return is_string($d) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) && checkdate((int)substr($d, 5, 2), (int)substr($d, 8, 2), (int)substr($d, 0, 4));
}

// Últimas vagas usadas (para o usuário tocar em vez de digitar).
function vagasRecentes($pdo) {
    $vagas = [];
    try {
        $q = $pdo->query("SELECT status_history FROM producao WHERE status = 'CONCLUIDO' AND status_history LIKE '%\"vaga\"%' ORDER BY updated_at DESC LIMIT 40");
        foreach ($q->fetchAll() as $r) {
            $e = ultimaEntrada($r['status_history'], 'CONCLUIDO');
            if (!$e || empty($e['vaga'])) continue;
            $k = minusculo($e['vaga']);
            if (!isset($vagas[$k])) $vagas[$k] = $e['vaga'];
            if (count($vagas) >= 6) break;
        }
    } catch (PDOException $e) { /* só uma sugestão: segue sem */ }
    return array_values($vagas);
}

// Situação do pedido (id_pedido) na marcenaria: o lançamento ainda aberto no calendário; se não houver, o último concluído.
function resumoMarcenaria($pdo, $idPedido) {
    $st = $pdo->prepare("SELECT * FROM producao WHERE id_pedido = ? ORDER BY (status = 'CONCLUIDO') ASC, id DESC LIMIT 1");
    $st->execute([$idPedido]);
    $row = $st->fetch();
    $out = ['existe' => false, 'producao' => null, 'responsaveis' => listaResponsaveis($pdo), 'vagas_recentes' => vagasRecentes($pdo)];
    if (!$row) return $out;

    $conc = null;
    if ($row['status'] === 'CONCLUIDO') {
        $e = ultimaEntrada($row['status_history'], 'CONCLUIDO');
        if ($e && !empty($e['vaga'])) {
            $conc = ['vaga' => $e['vaga'], 'registrado_por' => isset($e['registrado_por']) ? $e['registrado_por'] : '',
                     'data_hora' => isset($e['data_hora']) ? $e['data_hora'] : null];
        }
    }
    $out['existe'] = true;
    $out['producao'] = [
        'id' => (int)$row['id'],
        'id_pedido' => $row['id_pedido'],
        'cliente' => $row['cliente'],
        'vendedor' => isset($row['vendedor']) ? $row['vendedor'] : '',
        'data_producao' => substr((string)$row['data_producao'], 0, 10),
        'montagem' => (int)$row['montagem'],
        'usinagem' => (int)$row['usinagem'],
        'corte' => (int)$row['corte'],
        'status' => $row['status'],
        'urgente' => !empty($row['urgente']),
        'concluido' => $conc,
        'atualizado_em' => isset($row['updated_at']) ? $row['updated_at'] : null
    ];
    return $out;
}

try {
    garantirEstrutura($pdo);
    if (strpos($path, 'expedicao_') === 0 || strpos($path, 'marcenaria_') === 0 || strpos($path, 'notificacoes') === 0 || strpos($path, 'solicitac') === 0 || strpos($path, 'gralha_') === 0 || strpos($path, 'carregamento_') === 0) {
        garantirTabelasAuxiliares($pdo);
    }

    // ====================================================
    // GET expedicao_publico?t=  (tela pública da Expedição)
    // ====================================================
    if ($method === 'GET' && $path === 'expedicao_publico') {
        $row = buscarPorToken($pdo, isset($_GET['t']) ? trim($_GET['t']) : '');
        if (!$row) responder(['error' => 'Link inválido ou expirado. Peça um novo link para quem enviou.'], 404);

        $status = $row['status'];
        $saiu = dataSaidaExpedicao($row['status_history']);
        if ($status === 'EXPEDICAO') $situacao = 'aguardando';
        elseif ($saiu !== null && ($status === 'PRODUZINDO' || $status === 'CONCLUIDO')) $situacao = 'separado';
        else $situacao = 'indisponivel';

        $m = (int)$row['montagem'];
        $u = (int)$row['usinagem'];
        $c = (int)$row['corte'];

        // pedido de justificativa de atraso: pendente (esperando alguém do escritório) ou recusado nesta passagem pela expedição
        $solic = null;
        if ($situacao === 'aguardando') {
            try {
                $st = $pdo->prepare("SELECT status, motivo, solicitante, criado_em, decidido_por, observacao FROM marcenaria_solicitacoes
                    WHERE producao_id = ? AND tipo = 'justificativa' ORDER BY id DESC LIMIT 1");
                $st->execute([(int)$row['id']]);
                $ult = $st->fetch();
                $ent = ultimaEntrada($row['status_history'], 'EXPEDICAO');
                $desdeEntrada = $ent && !empty($ent['data_hora']) ? $ent['data_hora'] : '';
                if ($ult && ($ult['status'] === 'pendente' || ($ult['status'] === 'recusada' && $ult['criado_em'] >= $desdeEntrada))) $solic = $ult;
            } catch (PDOException $e) { /* sem a tabela ainda: segue sem a solicitação */ }
        }
        responder([
            'id_pedido' => $row['id_pedido'],
            'cliente' => $row['cliente'],
            'montagem' => $m,
            'usinagem' => $u,
            'corte' => $c,
            'total_servicos' => $m + $u + $c,
            'situacao' => $situacao,
            'separado_em' => $situacao === 'separado' ? $saiu : null,
            'justificativa' => $situacao === 'aguardando' ? justificativaAtual($row['status_history']) : null,
            'solicitacao' => $solic
        ]);
    }

    // ====================================================
    // POST expedicao_separar  (botão "Separado" — o token no body é a prova)
    // ====================================================
    if ($method === 'POST' && $path === 'expedicao_separar') {
        $b = body();
        $row = buscarPorToken($pdo, isset($b['t']) ? trim($b['t']) : '');
        if (!$row) responder(['error' => 'Link inválido ou expirado.'], 404);

        $r = mudarStatus($pdo, (int)$row['id'], 'PRODUZINDO', 'Expedição (link)', 'EXPEDICAO');
        if (isset($r['erro'])) {
            if ($r['erro'] === 'status_diferente') {
                $atual = $r['row']['status'];
                if ($atual === 'PRODUZINDO' || $atual === 'CONCLUIDO') responder(['success' => true, 'ja_separado' => true]);
                responder(['error' => 'Este pedido não está mais aguardando separação.'], 409);
            }
            responder(['error' => 'Pedido não encontrado.'], 404);
        }
        // Avisa o sininho do CGP (só quando foi pelo link — a troca manual não precisa avisar).
        $detalheAviso = 'Separado pela expedição';
        $prazoAviso = substr((string)$r['row']['data_producao'], 0, 10);
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $prazoAviso)) {
            $detalheAviso .= ' — prazo da marcenaria: ' . date('d/m/Y', strtotime($prazoAviso));
        }
        criarNotificacao($pdo, 'separado', $r['row'], $detalheAviso);
        responder(['success' => true, 'ja_separado' => false]);
    }

    // ====================================================
    // POST expedicao_justificar_link  (tela pública da expedição — o token no body é a prova)
    // Não grava a justificativa direto: cria uma SOLICITAÇÃO (mesma fila do pop-up de "alteração" da marcenaria, tipo
    // 'justificativa'). Só quando alguém logado no CGP aceita (solicitacao_decidir) ela vira o evento JUSTIFICATIVA
    // no pedido — fora da média de separação e dos atrasados. Body: { t, motivo, nome? }
    // ====================================================
    if ($method === 'POST' && $path === 'expedicao_justificar_link') {
        $b = body();
        $row = buscarPorToken($pdo, isset($b['t']) ? trim($b['t']) : '');
        if (!$row) responder(['error' => 'Link inválido ou expirado.'], 404);

        $motivo = textoLimpo(isset($b['motivo']) ? $b['motivo'] : '', 300);
        $nome = textoLimpo(isset($b['nome']) ? $b['nome'] : '', 60);
        if (tamanhoTexto($motivo) < 5) responder(['error' => 'Explique o motivo do atraso (pelo menos algumas palavras).'], 400);
        if ($row['status'] !== 'EXPEDICAO') responder(['error' => 'Este pedido não está mais aguardando separação.'], 409);

        $st = $pdo->prepare("SELECT id FROM marcenaria_solicitacoes WHERE producao_id = ? AND tipo = 'justificativa' AND status = 'pendente' LIMIT 1");
        $st->execute([(int)$row['id']]);
        if ($st->fetch()) responder(['error' => 'Já existe uma justificativa esperando o escritório aceitar.'], 409);

        $solicitante = $nome !== '' ? 'Expedição — ' . $nome : 'Expedição (link)';
        $ip = ipDoVisitante();
        $valores = [(int)$row['id'], (string)$row['id_pedido'], (string)$row['cliente'], 'justificativa', null, null, $motivo, $solicitante, date('Y-m-d H:i:s')];
        try {
            $pdo->prepare("INSERT INTO marcenaria_solicitacoes (producao_id, id_pedido, cliente, tipo, vaga_nova, detalhe, motivo, solicitante, status, criado_em, ip)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, 'pendente', ?, ?)")
                ->execute(array_merge($valores, [$ip !== '' ? $ip : null]));
        } catch (PDOException $e) {
            // banco sem a coluna ip (sem permissão de ALTER): grava sem ela em vez de recusar o pedido
            $pdo->prepare("INSERT INTO marcenaria_solicitacoes (producao_id, id_pedido, cliente, tipo, vaga_nova, detalhe, motivo, solicitante, status, criado_em)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, 'pendente', ?)")->execute($valores);
        }
        responder(['success' => true, 'pendente' => true, 'id' => (int)$pdo->lastInsertId(), 'solicitante' => $solicitante]);
    }

    // ====================================================
    // POST expedicao_status  (tela de produção — aceita os 6 status)
    // ====================================================
    if ($method === 'POST' && $path === 'expedicao_status') {
        $b = body();
        $id = (int)(isset($b['id']) ? $b['id'] : 0);
        $novo = strtoupper(trim(isset($b['status']) ? $b['status'] : ''));
        if ($id <= 0 || !in_array($novo, STATUS_VALIDOS, true)) {
            responder(['error' => 'Informe "id" e um "status" válido: ' . implode(', ', STATUS_VALIDOS)], 400);
        }
        $usuario = trim(isset($b['updated_by']) ? $b['updated_by'] : '');
        if ($usuario === '') $usuario = usuarioAtual();

        $r = mudarStatus($pdo, $id, $novo, $usuario);
        if (isset($r['erro'])) responder(['error' => 'Produção não encontrada.'], 404);

        $row = $r['row'];
        $row['link_expedicao'] = (!empty($row['token_expedicao']) && $row['status'] === 'EXPEDICAO') ? linkPublico($row['token_expedicao']) : null;
        $row['reagendado'] = $r['reagendado'];
        responder($row);
    }

    // ====================================================
    // POST expedicao_link  (devolve o link público; cria o token se ainda não existir)
    // ====================================================
    if ($method === 'POST' && $path === 'expedicao_link') {
        $b = body();
        $id = (int)(isset($b['id']) ? $b['id'] : 0);
        $st = $pdo->prepare("SELECT id, status, token_expedicao FROM producao WHERE id = ?");
        $st->execute([$id]);
        $row = $st->fetch();
        if (!$row) responder(['error' => 'Produção não encontrada.'], 404);

        $token = $row['token_expedicao'];
        if (empty($token)) {
            $token = bin2hex(random_bytes(16));
            $pdo->prepare("UPDATE producao SET token_expedicao = ? WHERE id = ?")->execute([$token, $id]);
        }
        responder(['token' => $token, 'link' => linkPublico($token), 'status' => $row['status']]);
    }

    // ====================================================
    // POST pedido_urgente  (tela de produção — urgente passa na frente de todos na marcenaria)
    // ====================================================
    if ($method === 'POST' && $path === 'pedido_urgente') {
        $b = body();
        $id = (int)(isset($b['id']) ? $b['id'] : 0);
        $v = isset($b['urgente']) ? $b['urgente'] : false;
        $urgente = ($v === true || $v === 1 || $v === '1' || $v === 'true');
        $usuario = textoLimpo(isset($b['updated_by']) ? $b['updated_by'] : usuarioAtual(), 80);
        if ($id <= 0) responder(['error' => 'Informe o "id" da produção.'], 400);

        $pdo->beginTransaction();
        try {
            $st = $pdo->prepare("SELECT * FROM producao WHERE id = ? FOR UPDATE");
            $st->execute([$id]);
            $row = $st->fetch();
            if (!$row) { $pdo->rollBack(); responder(['error' => 'Produção não encontrada.'], 404); }

            $mudou = ((int)$row['urgente'] !== ($urgente ? 1 : 0));
            if ($mudou) {
                $hist = anexarHistorico($row, 'URGENCIA', $usuario, ['urgente' => $urgente]);
                $pdo->prepare("UPDATE producao SET urgente = ?, status_history = ?, updated_by = ?, updated_at = NOW() WHERE id = ?")
                    ->execute([$urgente ? 1 : 0, $hist, $usuario, $id]);
            }
            $pdo->commit();
        } catch (Exception $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }
        responder(['success' => true, 'urgente' => $urgente, 'mudou' => $mudou]);
    }

    // ====================================================
    // POST expedicao_justificar  (tela de produção — justifica o atraso de um pedido que está na expedição)
    // Falta de material, item que ainda vai chegar etc.: o pedido continua na expedição, mas o atraso fica marcado como
    // JUSTIFICADO (não entra na média de separação nem no alerta de atrasados). Fica no status_history como evento
    // JUSTIFICATIVA { justificado: true|false, motivo }; vale pra passagem atual pela expedição.
    // ====================================================
    if ($method === 'POST' && $path === 'expedicao_justificar') {
        $b = body();
        $id = (int)(isset($b['id']) ? $b['id'] : 0);
        $v = isset($b['justificado']) ? $b['justificado'] : true;
        $justificado = !($v === false || $v === 0 || $v === '0' || $v === 'false');
        $motivo = textoLimpo(isset($b['motivo']) ? $b['motivo'] : '', 300);
        $usuario = textoLimpo(isset($b['updated_by']) ? $b['updated_by'] : usuarioAtual(), 80);
        if ($id <= 0) responder(['error' => 'Informe o "id" da produção.'], 400);
        if ($justificado && tamanhoTexto($motivo) < 5) responder(['error' => 'Explique o motivo do atraso (pelo menos algumas palavras).'], 400);

        $r = aplicarJustificativa($pdo, $id, $justificado, $motivo, $usuario);
        if (isset($r['erro'])) responder(['error' => $r['erro']], $r['codigo']);
        responder(['success' => true, 'justificado' => $justificado, 'motivo' => $justificado ? $motivo : null]);
    }

    // ====================================================
    // GET marcenaria_lista  (painel público da marcenaria)
    // ====================================================
    if ($method === 'GET' && $path === 'marcenaria_lista') {
        $agora = time();
        identificarAparelho($pdo, true);   // só registra quem abriu a tela (IP + aparelho)

        $pedidos = [];
        foreach ($pdo->query("SELECT * FROM producao WHERE status = 'PRODUZINDO' ORDER BY id ASC")->fetchAll() as $row) {
            $entrada = ultimaEntrada($row['status_history'], 'PRODUZINDO');
            $desde = $entrada && !empty($entrada['data_hora']) ? $entrada['data_hora'] : (!empty($row['updated_at']) ? $row['updated_at'] : $row['created_at']);
            $ts = strtotime($desde);
            $segundos = $ts ? max(0, $agora - $ts) : 0;
            $m = (int)$row['montagem'];
            $u = (int)$row['usinagem'];
            $c = (int)$row['corte'];
            $pedidos[] = [
                'id' => (int)$row['id'],
                'id_pedido' => $row['id_pedido'],
                'cliente' => $row['cliente'],
                'vendedor' => isset($row['vendedor']) ? $row['vendedor'] : '',
                'montagem' => $m,
                'usinagem' => $u,
                'corte' => $c,
                'total_servicos' => $m + $u + $c,
                'urgente' => !empty($row['urgente']),
                'prazo' => substr((string)$row['data_producao'], 0, 10),
                'produzindo_desde' => $desde,
                'segundos_em_producao' => $segundos,
                'atrasado' => substr((string)$row['data_producao'], 0, 10) < hojeBrasil()
            ];
        }
        // Urgentes primeiro (passam na frente até dos atrasados); depois quem tem o prazo mais perto ou já vencido;
        // no mesmo dia, quem espera há mais tempo.
        usort($pedidos, function ($a, $b) {
            if ($a['urgente'] !== $b['urgente']) return $a['urgente'] ? -1 : 1;
            $c = strcmp($a['prazo'], $b['prazo']);
            return $c !== 0 ? $c : $b['segundos_em_producao'] <=> $a['segundos_em_producao'];
        });

        // Concluídos pela marcenaria nos últimos 7 dias (a entrada do histórico guarda vaga e responsável).
        $concluidos = [];
        $q = $pdo->query("SELECT * FROM producao WHERE status = 'CONCLUIDO' AND status_history LIKE '%\"vaga\"%' ORDER BY updated_at DESC LIMIT 150");
        foreach ($q->fetchAll() as $row) {
            $e = ultimaEntrada($row['status_history'], 'CONCLUIDO');
            if (!$e || !isset($e['vaga'])) continue;
            $ts = isset($e['data_hora']) ? strtotime($e['data_hora']) : 0;
            if (!$ts || ($agora - $ts) > 7 * 86400) continue;
            $concluidos[] = [
                'id' => (int)$row['id'],
                'id_pedido' => $row['id_pedido'],
                'cliente' => $row['cliente'],
                'vaga' => $e['vaga'],
                'registrado_por' => isset($e['registrado_por']) ? $e['registrado_por'] : '',
                'concluido_em' => $e['data_hora']
            ];
        }
        usort($concluidos, function ($a, $b) { return strcmp($b['concluido_em'], $a['concluido_em']); });

        // Pedidos de alteração (pendentes + decididos há menos de 7 dias) — a marcenaria vê o andamento.
        $desde = date('Y-m-d H:i:s', $agora - 7 * 86400);
        $st = $pdo->prepare("SELECT id, producao_id, id_pedido, tipo, vaga_nova, detalhe, motivo, solicitante, status, criado_em, decidido_por, decidido_em, observacao
            FROM marcenaria_solicitacoes WHERE (status = 'pendente' OR criado_em >= ?) AND tipo <> 'justificativa' ORDER BY id DESC LIMIT 150");
        $st->execute([$desde]);
        $solicitacoes = $st->fetchAll();
        foreach ($solicitacoes as &$sl) { $sl['id'] = (int)$sl['id']; $sl['producao_id'] = (int)$sl['producao_id']; }
        unset($sl);

        $chaveAtual = chaveQr($pdo, false);
        responder([
            'pedidos' => $pedidos,
            'concluidos' => array_slice($concluidos, 0, 80),
            'solicitacoes' => $solicitacoes,
            'responsaveis' => listaResponsaveis($pdo),
            'qr_configurado' => $chaveAtual !== null && $chaveAtual !== '',
            'servidor_agora' => date('Y-m-d H:i:s')
        ]);
    }

    // ====================================================
    // GET marcenaria_carga  (mini-calendário da fila Marcenaria no pedidos.html: mesma conta do calendário do producao.html)
    // ====================================================
    if ($method === 'GET' && $path === 'marcenaria_carga') {
        $ini = isset($_GET['inicio']) ? trim($_GET['inicio']) : '';
        $fim = isset($_GET['fim']) ? trim($_GET['fim']) : '';
        if (!dataValida($ini)) $ini = date('Y-m-01');
        if (!dataValida($fim) || $fim < $ini) $fim = date('Y-m-d', strtotime($ini . ' +45 days'));
        if (strtotime($fim) - strtotime($ini) > 120 * 86400) $fim = date('Y-m-d', strtotime($ini . ' +120 days'));

        $st = $pdo->prepare("SELECT DATE(data_producao) AS dia, COUNT(*) AS pedidos, COALESCE(SUM(montagem), 0) AS m,
                COALESCE(SUM(usinagem), 0) AS u, COALESCE(SUM(corte), 0) AS c
            FROM producao WHERE DATE(data_producao) BETWEEN ? AND ? GROUP BY DATE(data_producao) ORDER BY dia");
        $st->execute([$ini, $fim]);
        $dias = [];
        foreach ($st->fetchAll() as $r) {
            $m = (int)$r['m']; $u = (int)$r['u']; $c = (int)$r['c'];
            $dias[] = ['data' => $r['dia'], 'pedidos' => (int)$r['pedidos'], 'm' => $m, 'u' => $u, 'c' => $c, 'total' => $m + $u + $c];
        }
        responder(['inicio' => $ini, 'fim' => $fim, 'hoje' => hojeBrasil(), 'dias' => $dias]);
    }

    // ====================================================
    // GET marcenaria_situacoes  (grade do pedidos.html: quem está na expedição há mais de 24h úteis etc.)
    // ====================================================
    if ($method === 'GET' && $path === 'marcenaria_situacoes') {
        $out = [];
        // Abertos + concluídos dos últimos 60 dias (o pedidos.html usa os concluídos para o status "Marcenaria Ok, Liberar Exp":
        // 'completo' = concluído com vaga e quem informou, pronto para a tarefa "Liberado para expedição").
        foreach ($pdo->query("SELECT id, id_pedido, status, data_producao, status_history FROM producao WHERE status <> 'CONCLUIDO' OR updated_at >= (NOW() - INTERVAL 60 DAY) ORDER BY id")->fetchAll() as $r) {
            $e = ultimaEntrada($r['status_history'], $r['status']);
            $item = [
                'id' => (int)$r['id'],
                'id_pedido' => $r['id_pedido'],
                'status' => $r['status'],
                'data_producao' => substr((string)$r['data_producao'], 0, 10),
                'desde' => ($e && !empty($e['data_hora'])) ? $e['data_hora'] : null,
                'justificado' => $r['status'] === 'EXPEDICAO' && justificativaAtual($r['status_history']) !== null
            ];
            if ($r['status'] === 'CONCLUIDO') {
                $item['completo'] = ($e && !empty($e['vaga']) && !empty($e['registrado_por']));
                $item['vaga'] = ($e && !empty($e['vaga'])) ? (string)$e['vaga'] : '';                     // a grade do pedidos.html mostra a vaga fora do card
                $item['registrado_por'] = ($e && !empty($e['registrado_por'])) ? (string)$e['registrado_por'] : '';
            }
            $out[] = $item;
        }
        responder(['agora' => date('Y-m-d H:i:s'), 'situacoes' => $out]);
    }

    // ====================================================
    // GET marcenaria_pedido?id_pedido=  (situação do pedido na marcenaria + lista de marceneiros + vagas recentes)
    // ====================================================
    if ($method === 'GET' && $path === 'marcenaria_pedido') {
        $idp = textoLimpo(isset($_GET['id_pedido']) ? $_GET['id_pedido'] : '', 60);
        if ($idp === '') responder(['error' => 'Informe o "id_pedido".'], 400);
        responder(resumoMarcenaria($pdo, $idp));
    }

    // ====================================================
    // POST marcenaria_agendar  (tarefa 1 da fila Marcenaria: registra o pedido no calendário da marcenaria)
    // Sem lançamento aberto para o ID do pedido: cria um novo em EXPEDICAO (aguardando separação; o link de "Separado" é opcional). Com lançamento aberto: só muda dia e serviços
    // (o status continua o que estava — a separação da expedição, se houver, não é pulada).
    // ====================================================
    if ($method === 'POST' && $path === 'marcenaria_agendar') {
        $b = body();
        $idp = textoLimpo(isset($b['id_pedido']) ? $b['id_pedido'] : '', 60);
        $cliente = textoLimpo(isset($b['cliente']) ? $b['cliente'] : '', 150);
        $vendedor = textoLimpo(isset($b['vendedor']) ? $b['vendedor'] : '', 100);
        $data = isset($b['data']) ? trim((string)$b['data']) : '';
        $mm = max(0, min(999, (int)(isset($b['montagem']) ? $b['montagem'] : 0)));
        $uu = max(0, min(999, (int)(isset($b['usinagem']) ? $b['usinagem'] : 0)));
        $cc = max(0, min(999, (int)(isset($b['corte']) ? $b['corte'] : 0)));
        $usuario = textoLimpo(isset($b['usuario']) ? $b['usuario'] : usuarioAtual(), 80);

        if ($idp === '') responder(['error' => 'Pedido não informado.'], 400);
        if (!dataValida($data)) responder(['error' => 'Escolha o dia da marcenaria no calendário.'], 400);
        if (date('w', strtotime($data)) === '0') responder(['error' => 'Domingo não é permitido para cadastro na marcenaria.'], 400);
        if ($mm + $uu + $cc <= 0) responder(['error' => 'Informe a quantidade de serviços (montagem, usinagem ou corte).'], 400);

        $cols = colunasProducao($pdo);
        $criado = false;
        $reagendado = null;
        $pdo->beginTransaction();
        try {
            $st = $pdo->prepare("SELECT * FROM producao WHERE id_pedido = ? AND status <> 'CONCLUIDO' ORDER BY id DESC LIMIT 1 FOR UPDATE");
            $st->execute([$idp]);
            $row = $st->fetch();
            $anterior = $row ? substr((string)$row['data_producao'], 0, 10) : '';
            if ($data < hojeBrasil() && $data !== $anterior) {
                $pdo->rollBack();
                responder(['error' => 'Escolha um dia de hoje em diante.'], 400);
            }

            if ($row) {
                $h = json_decode((string)$row['status_history'], true);
                if (!is_array($h)) $h = [];
                if ($anterior !== $data) {
                    $h[] = ['status' => 'REAGENDADO', 'data_hora' => date('Y-m-d H:i:s'), 'usuario' => $usuario, 'de' => $anterior, 'para' => $data,
                            'motivo' => 'Agendado pelo Gerenciar Pedidos (fila Marcenaria)', 'puladas' => 0];
                    $reagendado = ['de' => $anterior, 'para' => $data];
                }
                $sets = 'data_producao = ?, montagem = ?, usinagem = ?, corte = ?, status_history = ?, updated_by = ?, updated_at = NOW()';
                $vals = [$data, $mm, $uu, $cc, json_encode($h), $usuario];
                if ($vendedor !== '' && isset($cols['vendedor'])) { $sets .= ', vendedor = ?'; $vals[] = $vendedor; }
                $vals[] = (int)$row['id'];
                $pdo->prepare("UPDATE producao SET $sets WHERE id = ?")->execute($vals);
            } else {
                $hist = json_encode([['status' => 'EXPEDICAO', 'data_hora' => date('Y-m-d H:i:s'), 'usuario' => $usuario,
                                      'motivo' => 'Agendado pelo Gerenciar Pedidos (fila Marcenaria)']]);
                $campos = ['data_producao', 'id_pedido', 'cliente', 'montagem', 'usinagem', 'corte', 'status', 'status_history', 'created_by', 'updated_by'];
                $vals = [$data, $idp, $cliente !== '' ? $cliente : $idp, $mm, $uu, $cc, 'EXPEDICAO', $hist, $usuario, $usuario];
                if (isset($cols['vendedor'])) { $campos[] = 'vendedor'; $vals[] = $vendedor; }
                $marcas = implode(', ', array_fill(0, count($campos), '?'));
                $pdo->prepare("INSERT INTO producao (`" . implode('`, `', $campos) . "`) VALUES ($marcas)")->execute($vals);
                $criado = true;
            }
            $pdo->commit();
        } catch (Exception $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }
        responder(array_merge(['success' => true, 'criado' => $criado, 'reagendado' => $reagendado], resumoMarcenaria($pdo, $idp)));
    }

    // ====================================================
    // GET producao_mover_info?id=  (producao.html: dados para o botão "Mover de data" — marceneiros, vagas recentes e a conclusão atual)
    // ====================================================
    if ($method === 'GET' && $path === 'producao_mover_info') {
        $id = (int)(isset($_GET['id']) ? $_GET['id'] : 0);
        $st = $pdo->prepare("SELECT * FROM producao WHERE id = ?");
        $st->execute([$id]);
        $row = $st->fetch();
        if (!$row) responder(['error' => 'Pedido não encontrado.'], 404);
        $e = $row['status'] === 'CONCLUIDO' ? ultimaEntrada($row['status_history'], 'CONCLUIDO') : null;
        responder([
            'id' => (int)$row['id'], 'status' => $row['status'],
            'data_producao' => substr((string)$row['data_producao'], 0, 10),
            'concluido' => $e ? ['vaga' => isset($e['vaga']) ? $e['vaga'] : '', 'registrado_por' => isset($e['registrado_por']) ? $e['registrado_por'] : '',
                                 'data_hora' => isset($e['data_hora']) ? $e['data_hora'] : null] : null,
            'responsaveis' => listaResponsaveis($pdo),
            'vagas_recentes' => vagasRecentes($pdo)
        ]);
    }

    // ====================================================
    // POST producao_mover  { id, data, registrado_por?, vaga?, usuario }
    // Move o pedido para outra data do calendário, em qualquer status (inclusive CONCLUIDO — para corrigir os que não foram
    // movidos sozinhos). Se estiver concluído e vier marceneiro/vaga, corrige também quem finalizou e a vaga na conclusão.
    // ====================================================
    if ($method === 'POST' && $path === 'producao_mover') {
        $b = body();
        $id = (int)(isset($b['id']) ? $b['id'] : 0);
        $data = trim(isset($b['data']) ? (string)$b['data'] : '');
        $por = textoLimpo(isset($b['registrado_por']) ? $b['registrado_por'] : '', 80);
        $vaga = textoLimpo(isset($b['vaga']) ? $b['vaga'] : '', 40);
        $usuario = textoLimpo(isset($b['usuario']) ? $b['usuario'] : usuarioAtual(), 80);
        if ($id <= 0) responder(['error' => 'Pedido não informado.'], 400);
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $data) || !checkdate((int)substr($data, 5, 2), (int)substr($data, 8, 2), (int)substr($data, 0, 4))) {
            responder(['error' => 'Informe uma data válida.'], 400);
        }

        $pdo->beginTransaction();
        try {
            $st = $pdo->prepare("SELECT * FROM producao WHERE id = ? FOR UPDATE");
            $st->execute([$id]);
            $row = $st->fetch();
            if (!$row) { $pdo->rollBack(); responder(['error' => 'Pedido não encontrado.'], 404); }

            $anterior = substr((string)$row['data_producao'], 0, 10);
            $h = json_decode((string)$row['status_history'], true);
            if (!is_array($h)) $h = [];
            $mudouData = ($anterior !== $data);
            $mudouConclusao = false;

            if ($mudouData) {
                $h[] = ['status' => 'REAGENDADO', 'data_hora' => date('Y-m-d H:i:s'), 'usuario' => $usuario,
                        'de' => $anterior, 'para' => $data, 'motivo' => 'Movido manualmente por ' . $usuario, 'puladas' => 0];
            }

            if ($row['status'] === 'CONCLUIDO' && ($por !== '' || $vaga !== '')) {
                for ($i = count($h) - 1; $i >= 0; $i--) {
                    if (isset($h[$i]['status']) && $h[$i]['status'] === 'CONCLUIDO') {
                        $velhoPor = isset($h[$i]['registrado_por']) ? $h[$i]['registrado_por'] : '';
                        $velhaVaga = isset($h[$i]['vaga']) ? $h[$i]['vaga'] : '';
                        if ($por !== '' && $por !== $velhoPor) { $h[$i]['registrado_por'] = $por; $mudouConclusao = true; }
                        if ($vaga !== '' && $vaga !== $velhaVaga) { $h[$i]['vaga'] = $vaga; $mudouConclusao = true; }
                        if ($mudouConclusao) { $h[$i]['corrigido_por'] = $usuario; $h[$i]['corrigido_em'] = date('Y-m-d H:i:s'); }
                        break;
                    }
                }
            }

            if ($mudouData || $mudouConclusao) {
                $pdo->prepare("UPDATE producao SET data_producao = ?, status_history = ?, updated_by = ?, updated_at = NOW() WHERE id = ?")
                    ->execute([$data, json_encode($h), $usuario, $id]);
            }
            $pdo->commit();
        } catch (Exception $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }
        responder(['success' => true, 'de' => $anterior, 'para' => $data, 'mudou_data' => $mudouData, 'mudou_conclusao' => $mudouConclusao]);
    }

    // ====================================================
    // POST marcenaria_concluir_cgp  (tarefa 2 da fila Marcenaria: conclui pelo CGP, sem QR, gravando marceneiro e vaga)
    // Grava a mesma entrada de histórico da conclusão pelo celular da marcenaria, então o painel da marcenaria,
    // o producao.html e o sininho enxergam igual.
    // ====================================================
    if ($method === 'POST' && $path === 'marcenaria_concluir_cgp') {
        $b = body();
        $id = (int)(isset($b['id']) ? $b['id'] : 0);
        $por = textoLimpo(isset($b['registrado_por']) ? $b['registrado_por'] : '', 80);
        $vaga = textoLimpo(isset($b['vaga']) ? $b['vaga'] : '', 40);
        $usuario = textoLimpo(isset($b['usuario']) ? $b['usuario'] : usuarioAtual(), 80);
        if ($id <= 0) responder(['error' => 'Pedido não informado.'], 400);
        if ($por === '') responder(['error' => 'Informe o marceneiro que finalizou.'], 400);
        if ($vaga === '') responder(['error' => 'Informe a vaga em que a porta está (ex.: Vaga 01, Vaga rampa).'], 400);

        $pdo->beginTransaction();
        try {
            $st = $pdo->prepare("SELECT * FROM producao WHERE id = ? FOR UPDATE");
            $st->execute([$id]);
            $row = $st->fetch();
            if (!$row) { $pdo->rollBack(); responder(['error' => 'Pedido não encontrado na marcenaria.'], 404); }

            $jaConcluido = $row['status'] === 'CONCLUIDO';
            $hist = anexarHistorico($row, 'CONCLUIDO', 'Marcenaria (' . $por . ') via CGP', ['vaga' => $vaga, 'registrado_por' => $por, 'registrado_no_cgp_por' => $usuario]);
            $sets = 'status = ?, status_history = ?, updated_by = ?, updated_at = NOW()';
            $vals = ['CONCLUIDO', $hist, $usuario];
            if (!$jaConcluido) {
                // igual à conclusão pelo celular: o pedido passa a contar no dia em que foi concluído
                $sets .= ', data_producao = ?';
                $vals[] = hojeBrasil();
            }
            $vals[] = $id;
            $pdo->prepare("UPDATE producao SET $sets WHERE id = ?")->execute($vals);
            $pdo->commit();
        } catch (Exception $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }
        if (!$jaConcluido) criarNotificacao($pdo, 'concluido_marcenaria', $row, $vaga . ' • por ' . $por);
        responder(array_merge(['success' => true], resumoMarcenaria($pdo, $row['id_pedido'])));
    }

    // ====================================================
    // POST marcenaria_concluir  (público, mas só com o QR de liberação)
    // ====================================================
    if ($method === 'POST' && $path === 'marcenaria_concluir') {
        $b = body();
        $id = (int)(isset($b['id']) ? $b['id'] : 0);
        $por = textoLimpo(isset($b['registrado_por']) ? $b['registrado_por'] : '', 80);
        $vaga = textoLimpo(isset($b['vaga']) ? $b['vaga'] : '', 40);
        $chaveRecebida = trim(isset($b['chave']) ? (string)$b['chave'] : '');

        if ($id <= 0) responder(['error' => 'Pedido não informado.'], 400);
        if ($por === '') responder(['error' => 'Informe quem está registrando a conclusão.'], 400);
        if ($vaga === '') responder(['error' => 'Informe a vaga em que a porta está (ex.: Vaga 01, Vaga rampa).'], 400);

        if (strpos($chaveRecebida, PREFIXO_QR_PEDIDO) === 0) {
            // QR individual do pedido: vale só para este pedido
            $stT = $pdo->prepare("SELECT id_pedido FROM producao WHERE id = ?");
            $stT->execute([$id]);
            $idPedidoT = $stT->fetchColumn();
            if ($idPedidoT === false) responder(['error' => 'Pedido não encontrado.'], 404);
            $recT = substr($chaveRecebida, strlen(PREFIXO_QR_PEDIDO));
            if (!hash_equals(tokenQrPedido($pdo, $idPedidoT), $recT)) {
                responder(['error' => 'QR do pedido inválido. Escaneie o QR impresso deste pedido.'], 403);
            }
        } else {
            exigirChaveQr($pdo, $chaveRecebida);
        }

        $ap = identificarAparelho($pdo, true, $por);
        $r = mudarStatus($pdo, $id, 'CONCLUIDO', 'Marcenaria (' . $por . ')', 'PRODUZINDO', [
            'historico' => ['vaga' => $vaga, 'registrado_por' => $por, 'ip' => $ap['ip'], 'aparelho' => $ap['texto']],
            // igual à conclusão manual: o pedido passa a contar no dia em que foi concluído
            'campos' => ['data_producao' => hojeBrasil()]
        ]);
        if (isset($r['erro'])) {
            if ($r['erro'] === 'status_diferente') {
                $atual = $r['row']['status'];
                responder(['error' => $atual === 'CONCLUIDO' ? 'Este pedido já foi concluído.' : 'Este pedido não está mais em produção.'], 409);
            }
            responder(['error' => 'Pedido não encontrado.'], 404);
        }

        $row = $r['row'];
        criarNotificacao($pdo, 'concluido_marcenaria', $row, $vaga . ' • por ' . $por);
        $e = ultimaEntrada($row['status_history'], 'CONCLUIDO');
        responder([
            'success' => true,
            'id_pedido' => $row['id_pedido'],
            'cliente' => $row['cliente'],
            'vaga' => $vaga,
            'registrado_por' => $por,
            'concluido_em' => $e ? $e['data_hora'] : date('Y-m-d H:i:s')
        ]);
    }

    // ====================================================
    // Admin da marcenaria (precisa do login do CGP)
    // ====================================================
    // GET marcenaria_qr_token&numero=N: token do QR individual de UM pedido (qualquer usuário logado no CGP).
    // Usado pelo mapaproducao.html para imprimir o mini QR na OP, antes mesmo de o pedido ir para a produção.
    if ($method === 'GET' && $path === 'marcenaria_qr_token') {
        exigirLogin();
        $numeroT = preg_replace('/\D/', '', isset($_GET['numero']) ? (string)$_GET['numero'] : '');
        if ($numeroT === '' || strlen($numeroT) > 12) responder(['error' => 'Informe o número do pedido (só números).'], 400);
        responder(['numero' => $numeroT, 'token' => tokenQrPedido($pdo, $numeroT)]);
    }

    // GET marcenaria_qr_pedidos: tokens dos QRs individuais (só admin; quem tem o token conclui o pedido sem o QR fixo)
    if ($method === 'GET' && $path === 'marcenaria_qr_pedidos') {
        exigirAdmin();
        $itens = [];
        foreach ($pdo->query("SELECT id, id_pedido, cliente FROM producao WHERE status = 'PRODUZINDO' ORDER BY id ASC")->fetchAll() as $r) {
            $itens[] = ['id' => (int)$r['id'], 'id_pedido' => $r['id_pedido'], 'cliente' => $r['cliente'], 'token' => tokenQrPedido($pdo, $r['id_pedido'])];
        }
        responder(['itens' => $itens]);
    }

    if ($method === 'GET' && $path === 'marcenaria_admin') {
        exigirAdmin();
        $chave = chaveQr($pdo, true);
        responder([
            'qr_payload' => PREFIXO_QR . $chave,
            'link_publico' => linkDaPasta('marcenaria.html'),
            'responsaveis' => listaResponsaveis($pdo)
        ]);
    }

    if ($method === 'POST' && $path === 'marcenaria_qr_regenerar') {
        exigirAdmin();
        $nova = bin2hex(random_bytes(16));
        gravarConfig($pdo, 'chave_qr', $nova);
        responder(['qr_payload' => PREFIXO_QR . $nova]);
    }

    if ($method === 'POST' && $path === 'marcenaria_responsaveis') {
        exigirAdmin();
        $b = body();
        $bruta = isset($b['lista']) && is_array($b['lista']) ? $b['lista'] : [];
        $limpa = [];
        foreach ($bruta as $nome) {
            $n = textoLimpo($nome, 60);
            if (tamanhoTexto($n) < 2) continue;
            $dup = false;
            foreach ($limpa as $ja) { if (minusculo($ja) === minusculo($n)) { $dup = true; break; } }
            if (!$dup) $limpa[] = $n;
            if (count($limpa) >= 40) break;
        }
        gravarConfig($pdo, 'responsaveis', json_encode($limpa, JSON_UNESCAPED_UNICODE));
        responder(['success' => true, 'responsaveis' => $limpa]);
    }

    // Aparelhos que abriram a marcenaria (admin): IP, tipo de aparelho, origem, último acesso e o apelido que o admin deu.
    if ($method === 'GET' && $path === 'marcenaria_aparelhos') {
        exigirAdmin();
        $itens = $pdo->query("SELECT aparelho_id, apelido, descricao, ip, origem, ultimo_responsavel, primeiro_acesso, ultimo_acesso, acessos
            FROM marcenaria_aparelhos ORDER BY ultimo_acesso DESC LIMIT 100")->fetchAll();
        foreach ($itens as &$i) { $i['acessos'] = (int)$i['acessos']; }
        unset($i);
        responder(['itens' => $itens, 'agora' => date('Y-m-d H:i:s')]);
    }

    if ($method === 'POST' && $path === 'marcenaria_aparelho_nome') {
        exigirAdmin();
        $b = body();
        $idAp = isset($b['aparelho_id']) ? (string)$b['aparelho_id'] : '';
        if (!preg_match('/^[A-Za-z0-9-]{8,40}$/', $idAp)) responder(['error' => 'Aparelho inválido.'], 400);
        $apelido = textoLimpo(isset($b['apelido']) ? $b['apelido'] : '', 60);
        $st = $pdo->prepare("UPDATE marcenaria_aparelhos SET apelido = ? WHERE aparelho_id = ?");
        $st->execute([$apelido !== '' ? $apelido : null, $idAp]);
        responder(['success' => true, 'apelido' => $apelido]);
    }

    // ====================================================
    // POST marcenaria_solicitar  (público, só com o QR — vira um pop-up no CGP pra alguém aprovar)
    // ====================================================
    if ($method === 'POST' && $path === 'marcenaria_solicitar') {
        $b = body();
        $id = (int)(isset($b['id']) ? $b['id'] : 0);
        $tipo = strtolower(trim(isset($b['tipo']) ? (string)$b['tipo'] : ''));
        $por = textoLimpo(isset($b['solicitante']) ? $b['solicitante'] : '', 80);
        $motivo = textoLimpo(isset($b['motivo']) ? $b['motivo'] : '', 500);
        $vagaNova = textoLimpo(isset($b['vaga_nova']) ? $b['vaga_nova'] : '', 40);
        $detalhe = textoLimpo(isset($b['detalhe']) ? $b['detalhe'] : '', 300);

        if ($id <= 0) responder(['error' => 'Pedido não informado.'], 400);
        if (!in_array($tipo, ['vaga', 'reabrir', 'outro'], true)) responder(['error' => 'Escolha o tipo de alteração.'], 400);
        if ($por === '') responder(['error' => 'Informe quem está pedindo a alteração.'], 400);
        if (tamanhoTexto($motivo) < 5) responder(['error' => 'Explique o motivo da alteração (pelo menos algumas palavras).'], 400);
        if ($tipo === 'vaga' && $vagaNova === '') responder(['error' => 'Informe a nova vaga.'], 400);
        if ($tipo === 'outro' && tamanhoTexto($detalhe) < 3) responder(['error' => 'Descreva o que precisa ser alterado.'], 400);

        exigirChaveQr($pdo, isset($b['chave']) ? $b['chave'] : '');

        $st = $pdo->prepare("SELECT * FROM producao WHERE id = ?");
        $st->execute([$id]);
        $row = $st->fetch();
        if (!$row) responder(['error' => 'Pedido não encontrado.'], 404);

        $e = ultimaEntrada($row['status_history'], 'CONCLUIDO');
        $concluidoNaMarcenaria = $row['status'] === 'CONCLUIDO' && $e && isset($e['vaga']);
        if (($tipo === 'vaga' || $tipo === 'reabrir') && !$concluidoNaMarcenaria) {
            responder(['error' => 'Só dá para pedir isso em pedido concluído pela marcenaria.'], 409);
        }
        if ($tipo === 'outro' && $row['status'] !== 'PRODUZINDO' && $row['status'] !== 'CONCLUIDO') {
            responder(['error' => 'Este pedido não está mais na marcenaria.'], 409);
        }
        if ($tipo === 'vaga' && minusculo($vagaNova) === minusculo((string)$e['vaga'])) {
            responder(['error' => 'Essa já é a vaga registrada.'], 400);
        }

        $st = $pdo->prepare("SELECT id FROM marcenaria_solicitacoes WHERE producao_id = ? AND tipo = ? AND status = 'pendente' LIMIT 1");
        $st->execute([$id, $tipo]);
        if ($st->fetch()) responder(['error' => 'Já existe um pedido igual esperando aprovação.'], 409);

        $ap = identificarAparelho($pdo, true, $por);
        $valores = [$id, (string)$row['id_pedido'], (string)$row['cliente'], $tipo,
                    $tipo === 'vaga' ? $vagaNova : null, $tipo === 'outro' ? $detalhe : null, $motivo, $por, date('Y-m-d H:i:s')];
        try {
            $pdo->prepare("INSERT INTO marcenaria_solicitacoes (producao_id, id_pedido, cliente, tipo, vaga_nova, detalhe, motivo, solicitante, status, criado_em, ip, aparelho)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, 'pendente', ?, ?, ?)")
                ->execute(array_merge($valores, [$ap['ip'] !== '' ? $ap['ip'] : null, $ap['texto'] !== '' ? $ap['texto'] : null]));
        } catch (PDOException $e) {
            // banco sem as colunas novas (sem permissão de ALTER): grava sem IP/aparelho em vez de recusar o pedido
            $pdo->prepare("INSERT INTO marcenaria_solicitacoes (producao_id, id_pedido, cliente, tipo, vaga_nova, detalhe, motivo, solicitante, status, criado_em)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, 'pendente', ?)")->execute($valores);
        }
        responder(['success' => true, 'id' => (int)$pdo->lastInsertId()]);
    }

    // ====================================================
    // GET solicitacoes_pendentes  (logado no CGP — alimenta o pop-up e o sininho)
    // ====================================================
    if ($method === 'GET' && $path === 'solicitacoes_pendentes') {
        exigirLogin();
        $q = $pdo->query("SELECT s.*, p.status AS status_pedido, p.status_history
            FROM marcenaria_solicitacoes s LEFT JOIN producao p ON p.id = s.producao_id
            WHERE s.status = 'pendente' ORDER BY s.id ASC LIMIT 50");
        $itens = [];
        foreach ($q->fetchAll() as $r) {
            $e = ultimaEntrada($r['status_history'], 'CONCLUIDO');
            $r['vaga_atual'] = ($e && isset($e['vaga'])) ? $e['vaga'] : null;
            unset($r['status_history']);
            $r['id'] = (int)$r['id'];
            $r['producao_id'] = (int)$r['producao_id'];
            $itens[] = $r;
        }
        responder(['itens' => $itens, 'agora' => date('Y-m-d H:i:s')]);
    }

    // ====================================================
    // POST solicitacao_decidir  (logado no CGP — aceitar grava no timeline do pedido)
    // ====================================================
    if ($method === 'POST' && $path === 'solicitacao_decidir') {
        $u = exigirLogin();
        $quem = textoLimpo(isset($u['nome']) ? $u['nome'] : 'USUARIO', 80);
        $b = body();
        $id = (int)(isset($b['id']) ? $b['id'] : 0);
        $decisao = strtolower(trim(isset($b['decisao']) ? (string)$b['decisao'] : ''));
        $obs = textoLimpo(isset($b['observacao']) ? $b['observacao'] : '', 300);
        if ($id <= 0 || !in_array($decisao, ['aceitar', 'recusar'], true)) responder(['error' => 'Informe "id" e "decisao" (aceitar ou recusar).'], 400);

        $st = $pdo->prepare("SELECT * FROM marcenaria_solicitacoes WHERE id = ?");
        $st->execute([$id]);
        $sol = $st->fetch();
        if (!$sol) responder(['error' => 'Solicitação não encontrada.'], 404);

        $jaDecidida = function ($atual) {
            $rotulo = ['aceita' => 'aceita', 'recusada' => 'recusada', 'invalida' => 'encerrada'];
            return ['error' => 'Esta solicitação já foi ' . (isset($rotulo[$atual['status']]) ? $rotulo[$atual['status']] : $atual['status'])
                . ($atual['decidido_por'] ? ' por ' . $atual['decidido_por'] : '') . '.',
                'ja_decidida' => true, 'status' => $atual['status'], 'decidido_por' => $atual['decidido_por']];
        };
        if ($sol['status'] !== 'pendente') responder($jaDecidida($sol), 409);

        // "Pega" a solicitação de forma atômica: se duas pessoas clicarem juntas, só uma ganha.
        $novoStatus = $decisao === 'aceitar' ? 'aceita' : 'recusada';
        $st = $pdo->prepare("UPDATE marcenaria_solicitacoes SET status = ?, decidido_por = ?, decidido_em = ?, observacao = ? WHERE id = ? AND status = 'pendente'");
        $st->execute([$novoStatus, $quem, date('Y-m-d H:i:s'), $obs !== '' ? $obs : null, $id]);
        if ($st->rowCount() === 0) {
            $st = $pdo->prepare("SELECT * FROM marcenaria_solicitacoes WHERE id = ?");
            $st->execute([$id]);
            responder($jaDecidida($st->fetch()), 409);
        }

        if ($decisao === 'aceitar') {
            try {
                $r = aplicarAlteracao($pdo, $sol, $quem);
            } catch (Exception $e) {
                // não conseguiu gravar: devolve pra fila pra alguém tentar de novo
                $pdo->prepare("UPDATE marcenaria_solicitacoes SET status = 'pendente', decidido_por = NULL, decidido_em = NULL WHERE id = ?")->execute([$id]);
                throw $e;
            }
            if (isset($r['erro'])) {
                $pdo->prepare("UPDATE marcenaria_solicitacoes SET status = 'invalida', observacao = ? WHERE id = ?")->execute([$r['erro'], $id]);
                responder(['error' => $r['erro']], 409);
            }
        }
        responder(['success' => true, 'status' => $novoStatus, 'decidido_por' => $quem]);
    }

    // ====================================================
    // Notificações do sininho
    // ====================================================
    if ($method === 'GET' && $path === 'notificacoes') {
        $itens = $pdo->query("SELECT id, tipo, producao_id, id_pedido, cliente, detalhe, criado_em
            FROM cgp_notificacoes WHERE lido = 0 ORDER BY id DESC LIMIT 100")->fetchAll();
        foreach ($itens as &$i) { $i['id'] = (int)$i['id']; $i['producao_id'] = (int)$i['producao_id']; }
        unset($i);
        responder(['itens' => $itens, 'agora' => date('Y-m-d H:i:s')]);
    }

    if ($method === 'POST' && $path === 'notificacoes_ler') {
        $b = body();
        $quem = textoLimpo(isset($b['usuario']) ? $b['usuario'] : usuarioAtual(), 80);
        $agoraSql = date('Y-m-d H:i:s');
        $feitas = 0;

        if (!empty($b['todas'])) {
            $st = $pdo->prepare("UPDATE cgp_notificacoes SET lido = 1, lido_por = ?, lido_em = ? WHERE lido = 0");
            $st->execute([$quem, $agoraSql]);
            $feitas = $st->rowCount();
        } elseif (!empty($b['tipo'])) {
            $st = $pdo->prepare("UPDATE cgp_notificacoes SET lido = 1, lido_por = ?, lido_em = ? WHERE lido = 0 AND tipo = ?");
            $st->execute([$quem, $agoraSql, (string)$b['tipo']]);
            $feitas = $st->rowCount();
        } elseif (!empty($b['ids']) && is_array($b['ids'])) {
            $ids = array_values(array_filter(array_map('intval', $b['ids']), function ($x) { return $x > 0; }));
            if ($ids) {
                $marcas = implode(',', array_fill(0, count($ids), '?'));
                $st = $pdo->prepare("UPDATE cgp_notificacoes SET lido = 1, lido_por = ?, lido_em = ? WHERE lido = 0 AND id IN ($marcas)");
                $st->execute(array_merge([$quem, $agoraSql], $ids));
                $feitas = $st->rowCount();
            }
        } else {
            responder(['error' => 'Informe "ids", "tipo" ou "todas".'], 400);
        }

        // limpeza: o que já foi lido há mais de 30 dias não precisa ficar
        $pdo->exec("DELETE FROM cgp_notificacoes WHERE lido = 1 AND lido_em < (NOW() - INTERVAL 30 DAY)");
        responder(['success' => true, 'atualizados' => $feitas]);
    }

    // ====================================================
    // Site-gralha como validador (gralha_sync.php) — tudo configurável no Painel Admin (admin.html)
    //  - GET/POST gralha_sync         (admin logado OU ?chave= do cron) confere o CGP com o site-gralha.
    //                                 Só GRAVA se o modo estiver em AUTOMÁTICO; &simular=1 força só relatório.
    //  - GET  gralha_modo             (admin) modo, usuário, chave do cron, última execução (a senha nunca volta)
    //  - POST gralha_modo             (admin) { modo: 'automatico'|'manual' }
    //  - POST gralha_credenciais      (admin) { usuario?, senha?, limite?, intervalo? }  senha em branco = mantém a atual (fica criptografada)
    //  - POST gralha_mensagens        (admin) { ligado?, textos? }  mensagens automáticas ao cliente (rastreio)
//  - POST gralha_chave            (admin) gera uma chave nova para o cron (a antiga deixa de valer)
    //  - POST gralha_testar           (admin) testa só o login com o usuário/senha salvos
    // ====================================================
    if (strpos($path, 'gralha_') === 0) {
        if (!is_file(__DIR__ . '/gralha_sync.php')) responder(['error' => 'Falta subir o gralha_sync.php para a mesma pasta do api_expedicao.php.'], 500);
        require_once __DIR__ . '/gralha_sync.php';
        $cfgSync = gralhaConfig($pdo);
        if (isset($cfgSync['__erro'])) responder(['error' => $cfgSync['__erro']], 500);

        // ---- usadas pelo pedidos.html (qualquer usuário logado no CGP) ----
        if ($path === 'gralha_pedido' && $method === 'POST') {   // importação pela sessão do navegador (botão de link do pedidos.html)
            exigirLogin();
            $bP = body();
            $numeroNav = preg_replace('/\D/', '', isset($bP['numero']) ? (string)$bP['numero'] : '');
            if ($numeroNav === '' || strlen($numeroNav) > 12) responder(['error' => 'Informe o número do pedido (só números).'], 400);
            $preP = [];
            if (!empty($bP['pre64'])) { $j64 = json_decode((string)base64_decode((string)$bP['pre64'], true), true); if (is_array($j64)) $preP = $j64; }
            $preP = gralhaPreMesclar(isset($bP['sessao']) ? $bP['sessao'] : '', $preP);
            try {
                $achP = gralhaPedidoNavegador($pdo, $numeroNav, $preP);
            } catch (Throwable $e) {
                responder(['error' => 'Erro ao consultar o site-gralha: ' . $e->getMessage()], 500);
            }
            if (isset($achP['pendentes_urls'])) responder($achP);
            if (isset($achP['erro'])) responder(['error' => $achP['erro']], $achP['codigo']);
            responder($achP['pedido']);
        }

        if ($path === 'gralha_pedido' && $method === 'GET') {
            exigirLogin();
            if (!gralhaConfigurado($cfgSync)) responder(['error' => 'O site-gralha ainda não está configurado. Peça a um administrador (Painel Admin → Site-gralha → Conta de acesso).'], 503);
            $numeroBusca = preg_replace('/\D/', '', isset($_GET['numero']) ? (string)$_GET['numero'] : '');
            if ($numeroBusca === '' || strlen($numeroBusca) > 12) responder(['error' => 'Informe o número do pedido (só números).'], 400);
            $GLOBALS['gralha_inicio'] = microtime(true);
            $GLOBALS['gralha_limite_tempo'] = 20;
            try {
                $ach = gralhaBuscarPedido($pdo, $cfgSync, $numeroBusca);
            } catch (Throwable $e) {
                responder(['error' => 'Erro ao consultar o site-gralha: ' . $e->getMessage()], 500);
            }
            if (isset($ach['erro'])) responder(['error' => $ach['erro']], $ach['codigo']);
            responder($ach['pedido']);
        }

        if ($path === 'gralha_status' && $method === 'POST') {
            exigirLogin();
            $b = body();
            $numsSt = isset($b['numeros']) ? $b['numeros'] : [];
            try {
                if (!empty($b['navegador'])) {   // consulta feita pelo navegador (botão "Atualizar site-gralha" do pedidos.html)
                    $preSt = [];
                    if (!empty($b['pre64'])) { $j64 = json_decode((string)base64_decode((string)$b['pre64'], true), true); if (is_array($j64)) $preSt = $j64; }
                    $preSt = gralhaPreMesclar(isset($b['sessao']) ? $b['sessao'] : '', $preSt);
                    $rSt = gralhaStatusNavegador($pdo, $numsSt, $preSt, !empty($b['forcar']));
                    responder($rSt);
                }
                if (!gralhaConfigurado($cfgSync)) responder(gralhaStatusSoCache($pdo, $numsSt));
                responder(gralhaStatusLote($pdo, $cfgSync, $numsSt));
            } catch (Throwable $e) {
                responder(['itens' => [], 'pendentes' => 0, 'aviso' => 'Erro ao consultar o site-gralha: ' . $e->getMessage()]);
            }
        }

        if ($path === 'gralha_modo' && ($method === 'GET' || $method === 'POST')) {
            $quem = exigirAdmin();
            if ($method === 'POST') {
                $b = body();
                $novo = isset($b['modo']) ? (string)$b['modo'] : '';
                if ($novo !== 'automatico' && $novo !== 'manual') responder(['error' => 'Modo inválido (use "automatico" ou "manual").'], 400);
                if ($novo === 'automatico' && !gralhaConfigurado($cfgSync)) responder(['error' => 'Antes de ativar o automático, salve o usuário e a senha do site-gralha.'], 409);
                gravarConfig($pdo, 'gralha_modo', $novo);
                gravarConfig($pdo, 'gralha_modo_por', textoLimpo(isset($quem['nome']) ? $quem['nome'] : 'admin', 60));
                gravarConfig($pdo, 'gralha_modo_em', date('Y-m-d H:i:s'));
            }
            responder(gralhaEstado($pdo, $cfgSync));
        }

        if ($path === 'gralha_credenciais' && $method === 'POST') {
            exigirAdmin();
            $b = body();
            if (isset($b['usuario'])) {
                $u = textoLimpo($b['usuario'], 80);
                if ($u === '') responder(['error' => 'Informe o usuário do site-gralha.'], 400);
                gravarConfig($pdo, 'gralha_usuario', $u);
            }
            if (isset($b['senha']) && (string)$b['senha'] !== '') {
                $cif = gralhaCifrar((string)$b['senha']);
                if ($cif === null) responder(['error' => 'Este servidor não tem a extensão openssl para guardar a senha com segurança. Peça para ativar, ou use o gralha_config.php.'], 500);
                gravarConfig($pdo, 'gralha_senha', $cif);
            }
            if (!empty($b['remover_chave_api'])) gravarConfig($pdo, 'gralha_chave_api', '');
            if (isset($b['chave_api']) && trim((string)$b['chave_api']) !== '') {
                $cifK = gralhaCifrar(trim((string)$b['chave_api']));
                if ($cifK === null) responder(['error' => 'Este servidor não tem a extensão openssl para guardar a chave com segurança.'], 500);
                gravarConfig($pdo, 'gralha_chave_api', $cifK);
            }
            if (isset($b['limite'])) {
                $l = (int)$b['limite'];
                if ($l < 1 || $l > 200) responder(['error' => 'A trava de lote deve ficar entre 1 e 200.'], 400);
                gravarConfig($pdo, 'gralha_limite', (string)$l);
            }
            if (isset($b['intervalo'])) {
                $iv = (int)$b['intervalo'];
                if ($iv < 1 || $iv > 60) responder(['error' => 'O intervalo de conferência do rastreio deve ficar entre 1 e 60 minutos.'], 400);
                gravarConfig($pdo, 'gralha_rast_intervalo', (string)$iv);
            }
            // se a senha foi apagada de vez (ex.: troca do segredo), o automático não pode continuar ligado
            $cfgSync = gralhaConfig($pdo);
            if (!gralhaConfigurado($cfgSync) && gralhaModoAutomatico($pdo)) gravarConfig($pdo, 'gralha_modo', 'manual');
            responder(gralhaEstado($pdo, $cfgSync));
        }

        if ($path === 'gralha_mensagens' && $method === 'POST') {
            exigirAdmin();
            $b = body();
            if (isset($b['ligado'])) gravarConfig($pdo, 'gralha_msg_ligado', $b['ligado'] ? '1' : '0');
            if (isset($b['textos']) && is_array($b['textos'])) {
                $padroes = gralhaMensagensPadrao();
                foreach ($b['textos'] as $chave => $texto) {
                    if (!isset($padroes[$chave])) continue;                 // só as etapas conhecidas
                    $limpo = textoLimpo((string)$texto, 400);
                    if (tamanhoTexto($limpo) > 0 && tamanhoTexto($limpo) < 10) responder(['error' => 'A mensagem "' . $chave . '" está curta demais. Escreva uma frase completa ou deixe em branco para não avisar.'], 400);
                    gravarConfig($pdo, 'gralha_msg_' . $chave, $limpo);
                }
            }
            responder(gralhaEstado($pdo, gralhaConfig($pdo)));
        }

        if ($path === 'gralha_chave' && $method === 'POST') {
            exigirAdmin();
            gravarConfig($pdo, 'gralha_chave_cron', bin2hex(random_bytes(16)));
            responder(gralhaEstado($pdo, gralhaConfig($pdo)));
        }

        // GET gralha_diagnostico (admin): IP de saída + como o site-gralha responde. &login=1 faz UMA tentativa real de login.
        if ($path === 'gralha_diagnostico' && $method === 'GET') {
            exigirAdmin();
            try { responder(gralhaDiagnosticar($pdo, $cfgSync, isset($_GET['login']) && $_GET['login'] === '1')); }
            catch (Throwable $e) { responder(['error' => 'Erro no diagnóstico: ' . $e->getMessage()], 500); }
        }

        if ($path === 'gralha_testar' && $method === 'POST') {
            exigirAdmin();
            try { responder(gralhaTestarLogin($cfgSync)); }
            catch (Throwable $e) { responder(['ok' => false, 'erro' => $e->getMessage()]); }
        }

        // Token vindo do login feito no iframe do site-gralha (admin.html): confere no /auth/me e guarda no mesmo cache do robô.
        // Se houver chave de integração salva, ela continua valendo no lugar deste token.
        if ($path === 'gralha_token' && $method === 'POST') {
            exigirAdmin();
            $b = body();
            $tokenIframe = trim((string)($b['token'] ?? ''));
            if ($tokenIframe === '' || strlen($tokenIframe) > 4000) responder(['ok' => false, 'erro' => 'Token inválido.'], 400);
            $me = gralhaHttp('GET', gralhaBase($cfgSync) . '/auth/me', null, $tokenIframe);
            if ($me['status'] !== 200) responder(['ok' => false, 'erro' => 'O site-gralha não aceitou este token (HTTP ' . $me['status'] . (is_array($me['dados']) && !empty($me['dados']['code']) ? ', código ' . $me['dados']['code'] : '') . (is_array($me['dados']) && !empty($me['dados']['error']) ? ': ' . $me['dados']['error'] : '') . ').'], 400);
            $cifIframe = gralhaCifrar($tokenIframe);
            if (!$cifIframe) responder(['ok' => false, 'erro' => 'Não consegui guardar o token com segurança.'], 500);
            $ateIframe = gralhaValidadeToken($tokenIframe);
            gravarConfig($pdo, 'gralha_token', $cifIframe);
            gravarConfig($pdo, 'gralha_token_ate', (string)$ateIframe);
            gravarConfig($pdo, 'gralha_login_bloqueado_ate', '0');
            $usuarioSite = is_array($me['dados']) ? ($me['dados']['username'] ?? ($me['dados']['user']['username'] ?? '')) : '';
            responder(['ok' => true, 'valido_ate' => date('Y-m-d H:i:s', $ateIframe), 'usuario' => $usuarioSite]);
        }

        // Relogin sem intervenção humana (chamado pela página gralha_login_auto.html a cada 5 min):
        // só entra de novo se o token faltar ou estiver para vencer (< 10 min), com o usuário/senha salvos no servidor.
        if ($path === 'gralha_relogar' && $method === 'POST') {
            exigirAdmin();
            $b = body();
            $forcar = !empty($b['forcar']);
            if (!empty($cfgSync['chave_api'])) responder(['ok' => true, 'renovado' => false, 'motivo' => 'Há uma chave de integração salva: não precisa de login.']);
            $ateRel = (int)lerConfig($pdo, 'gralha_token_ate', 0);
            if (!$forcar && lerConfig($pdo, 'gralha_token', '') && $ateRel > time() + 600) {
                responder(['ok' => true, 'renovado' => false, 'valido_ate' => date('Y-m-d H:i:s', $ateRel)]);
            }
            if (!gralhaConfigurado($cfgSync)) responder(['ok' => false, 'erro' => 'Salve o usuário e a senha do site-gralha no Painel Admin primeiro.']);
            $tk = gralhaTokenCache($pdo, $cfgSync, true);
            if (isset($tk['erro'])) responder(['ok' => false, 'erro' => $tk['erro']]);
            responder(['ok' => true, 'renovado' => true, 'valido_ate' => date('Y-m-d H:i:s', (int)lerConfig($pdo, 'gralha_token_ate', 0))]);
        }

        // GET gralha_log (admin): histórico das execuções (lista leve) ou, com &id=, o relatório completo de uma execução.
        if ($path === 'gralha_log' && $method === 'GET') {
            exigirAdmin();
            try { responder(gralhaLogListar($pdo, isset($_GET['id']) ? (int)$_GET['id'] : 0)); }
            catch (Throwable $e) { responder(['error' => 'Erro ao ler o log: ' . $e->getMessage()], 500); }
        }

        if ($path === 'gralha_sync' && ($method === 'GET' || $method === 'POST')) {
            $chaveRecebida = isset($_GET['chave']) ? (string)$_GET['chave'] : '';
            $viaCron = !empty($cfgSync['chave_cron']) && $chaveRecebida !== '' && hash_equals((string)$cfgSync['chave_cron'], $chaveRecebida);
            if (!$viaCron) exigirAdmin();
            // "Sincronizar e aplicar" do admin (&aplicar=1) grava mesmo no modo manual; o cron só grava no automático.
            $aplicarManual = !$viaCron && isset($_GET['aplicar']) && $_GET['aplicar'] === '1';
            $aplicarSync = (gralhaModoAutomatico($pdo) || $aplicarManual) && !(isset($_GET['simular']) && $_GET['simular'] === '1');
            // Modo navegador: o admin.html consulta o site-gralha com a sessão que já está aberta e manda as respostas (POST {navegador, pre}).
            if (!$viaCron && $method === 'POST') {
                $bNav = body();
                if (!empty($bNav['navegador'])) {
                    try {
                        $preNav = [];
                        if (!empty($bNav['pre64'])) { $j64 = json_decode((string)base64_decode((string)$bNav['pre64'], true), true); if (is_array($j64)) $preNav = $j64; }
                        elseif (isset($bNav['pre']) && is_array($bNav['pre'])) $preNav = $bNav['pre'];
                        $preNav = gralhaPreMesclar(isset($bNav['sessao']) ? $bNav['sessao'] : '', $preNav);
                        $relNav = gralhaSincronizarNavegador($pdo, $aplicarSync, $preNav);
                        if (empty($relNav['pendentes'])) {
                            gravarConfig($pdo, 'gralha_ultima', json_encode(gralhaResumo($relNav)));
                            $origemNav = (isset($_GET['origem']) && in_array($_GET['origem'], ['auto', 'conferir', 'sincronizar'], true)) ? $_GET['origem'] : 'manual';
                            gralhaRegistrarExecucao($pdo, $relNav, $origemNav);
                        }
                        responder($relNav);
                    } catch (Throwable $e) {
                        responder(['error' => 'Erro na sincronização: ' . $e->getMessage() . ' (linha ' . $e->getLine() . ' de ' . basename($e->getFile()) . ')'], 500);
                    }
                }
            }
            try {
                $relSync = gralhaSincronizar($pdo, $aplicarSync, !$viaCron);
                gravarConfig($pdo, 'gralha_ultima', json_encode(gralhaResumo($relSync)));
                gralhaRegistrarExecucao($pdo, $relSync, $viaCron ? 'cron' : 'manual');
                responder($relSync);
            } catch (Throwable $e) {   // PHP 7+: qualquer erro fatal vira mensagem legível (e não o 500 em branco)
                responder(['error' => 'Erro na sincronização: ' . $e->getMessage() . ' (linha ' . $e->getLine() . ' de ' . basename($e->getFile()) . ')'], 500);
            }
        }
    }

    // Separação para carregamento (pedido liberado da marcenaria): rotas em carregamento.php
    if (strpos($path, 'carregamento_') === 0) {
        require_once __DIR__ . '/carregamento.php';
        carregamentoRotas($pdo, $method, $path);
    }

    responder(['error' => 'Rota não encontrada: ' . $path], 404);
} catch (PDOException $e) {
    responder(['error' => 'Erro no banco: ' . $e->getMessage()], 500);
} catch (Exception $e) {
    responder(['error' => $e->getMessage()], 500);
}
