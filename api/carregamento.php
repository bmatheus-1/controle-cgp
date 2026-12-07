<?php
// ============================================================
// SEPARAÇÃO PARA CARREGAMENTO  (pedido pronto na marcenaria -> o que levar no caminhão)
// Arquivo: /cgp/api/carregamento.php   (incluído pelo api_expedicao.php; sobe junto dele)
//
// Fluxo: no pedidos.html, ao clicar em "Liberado para expedição", o CGP manda a lista de itens do pedido
// (portas montadas, fechaduras/ferragens e itens avulsos). Aqui ela vira uma "foto" guardada com um
// link público (SEU-DOMINIO/cgp/carregamento.html?c=TOKEN) para quem está na marcenaria
// separar tudo, informando quantos separou e quem separou (nome + IP + aparelho ficam registrados).
//
// ROTAS (?route=):
//  CGP (X-Usuario, como as demais rotas do pedidos.html)
//  - POST carregamento_liberar   { tarefa_id, id_pedido, cliente, itens:[...], usuario }  cria ou atualiza a lista (mantém o que já foi separado)
//  - GET  carregamento_status    lista resumida de todos  |  ?tarefa_id=N  detalhe (itens, link, histórico)
//  - POST carregamento_reabrir   { tarefa_id, usuario }  reabre uma separação finalizada
//  Público (o token do link é a prova)
//  - GET  carregamento_publico   ?t=TOKEN
//  - POST carregamento_separar   { t, k, sep, pessoa }   quantidade já separada do item (valor absoluto)
//  - POST carregamento_extra     { t, nome, qtd, pessoa } item que não estava na lista
//  - POST carregamento_obs       { t, obs, pessoa }
//  - POST carregamento_concluir  { t, pessoa, obs, incompleto }  finaliza (só com tudo separado; ou "incompleto" + observação)
// ============================================================

const CARREGAMENTO_LINK = 'https://SEU-DOMINIO/cgp/carregamento.html';

function carregamentoGarantirTabelas($pdo) {
    $pdo->exec("CREATE TABLE IF NOT EXISTS `carregamento_pedidos` (
        `tarefa_id` INT NOT NULL PRIMARY KEY,
        `id_pedido` VARCHAR(40) DEFAULT NULL,
        `cliente` VARCHAR(255) DEFAULT NULL,
        `token` VARCHAR(40) NOT NULL,
        `itens` MEDIUMTEXT,
        `obs` TEXT,
        `status` VARCHAR(15) NOT NULL DEFAULT 'aguardando',
        `criado_por` VARCHAR(100) DEFAULT NULL,
        `criado_em` DATETIME NOT NULL,
        `atualizado_em` DATETIME NOT NULL,
        `concluido_em` DATETIME DEFAULT NULL,
        `concluido_por` VARCHAR(80) DEFAULT NULL,
        `concluido_ip` VARCHAR(45) DEFAULT NULL,
        `concluido_aparelho` VARCHAR(160) DEFAULT NULL,
        `incompleto` TINYINT(1) NOT NULL DEFAULT 0,
        UNIQUE KEY `uk_carreg_token` (`token`),
        INDEX `idx_carreg_status` (`status`)
    ) DEFAULT CHARSET=utf8mb4");
    $pdo->exec("CREATE TABLE IF NOT EXISTS `carregamento_log` (
        `id` INT AUTO_INCREMENT PRIMARY KEY,
        `tarefa_id` INT NOT NULL,
        `acao` VARCHAR(20) NOT NULL,
        `item_chave` VARCHAR(160) DEFAULT NULL,
        `item_nome` VARCHAR(200) DEFAULT NULL,
        `qtd` INT DEFAULT NULL,
        `pessoa` VARCHAR(80) DEFAULT NULL,
        `ip` VARCHAR(45) DEFAULT NULL,
        `aparelho` VARCHAR(160) DEFAULT NULL,
        `aparelho_id` VARCHAR(40) DEFAULT NULL,
        `detalhe` VARCHAR(500) DEFAULT NULL,
        `criado_em` DATETIME NOT NULL,
        INDEX `idx_carreg_log_tarefa` (`tarefa_id`)
    ) DEFAULT CHARSET=utf8mb4");
}

function carregamentoLog($pdo, $tarefaId, $acao, $item, $qtd, $pessoa, $ap, $detalhe) {
    try {
        $pdo->prepare("INSERT INTO carregamento_log (tarefa_id, acao, item_chave, item_nome, qtd, pessoa, ip, aparelho, aparelho_id, detalhe, criado_em) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)")
            ->execute([
                (int)$tarefaId, $acao,
                $item ? textoLimpo(isset($item['k']) ? $item['k'] : '', 160) : null,
                $item ? textoLimpo(isset($item['nome']) ? $item['nome'] : '', 200) : null,
                $qtd, $pessoa !== '' ? $pessoa : null,
                isset($ap['ip']) ? $ap['ip'] : null,
                isset($ap['texto']) ? $ap['texto'] : null,
                (isset($ap['id']) && $ap['id'] !== '') ? $ap['id'] : null,
                $detalhe !== null ? textoLimpo($detalhe, 500) : null,
                date('Y-m-d H:i:s')
            ]);
    } catch (PDOException $e) { /* o histórico nunca pode impedir a separação */ }
}

// Valida a lista vinda do pedidos.html: só os campos conhecidos, tamanhos limitados.
function carregamentoLimparItens($itens) {
    $saida = [];
    if (!is_array($itens)) return $saida;
    $secoes = ['portas', 'ferragens', 'avulsos'];
    $vistos = [];
    foreach ($itens as $i) {
        if (!is_array($i)) continue;
        $k = textoLimpo(isset($i['k']) ? $i['k'] : '', 120);
        $nome = textoLimpo(isset($i['nome']) ? $i['nome'] : '', 200);
        if ($k === '' || $nome === '' || isset($vistos[$k])) continue;
        $vistos[$k] = true;
        $secao = isset($i['secao']) && in_array($i['secao'], $secoes, true) ? $i['secao'] : 'avulsos';
        $qtd = (int)round((float)(isset($i['qtd']) ? $i['qtd'] : 1));
        if ($qtd < 1) $qtd = 1;
        if ($qtd > 9999) $qtd = 9999;
        $grupos = [];
        if (isset($i['grupos']) && is_array($i['grupos'])) {
            foreach ($i['grupos'] as $g) { $g = textoLimpo($g, 120); if ($g !== '' && count($grupos) < 40) $grupos[] = $g; }
        }
        $saida[] = [
            'k' => $k, 'secao' => $secao,
            'tipo' => textoLimpo(isset($i['tipo']) ? $i['tipo'] : '', 20),
            'nome' => $nome,
            'codigo' => textoLimpo(isset($i['codigo']) ? $i['codigo'] : '', 40),
            'grupo' => textoLimpo(isset($i['grupo']) ? $i['grupo'] : '', 160),
            'grupos' => $grupos,
            'obs' => textoLimpo(isset($i['obs']) ? $i['obs'] : '', 200),
            'qtd' => $qtd, 'sep' => 0
        ];
    }
    return $saida;
}

function carregamentoItensDaLinha($row) {
    $l = json_decode((string)$row['itens'], true);
    return is_array($l) ? $l : [];
}

function carregamentoResumo($itens) {
    $total = 0; $feito = 0; $completos = 0;
    foreach ($itens as $i) {
        $q = (int)$i['qtd']; $s = min((int)(isset($i['sep']) ? $i['sep'] : 0), $q);
        $total += $q; $feito += $s;
        if ($s >= $q) $completos++;
    }
    return ['itens' => count($itens), 'completos' => $completos, 'total' => $total, 'feito' => $feito];
}

function carregamentoLinkDe($token) { return CARREGAMENTO_LINK . '?c=' . $token; }

function carregamentoBuscarToken($pdo, $token, $travar) {
    $token = preg_replace('/[^A-Za-z0-9]/', '', (string)$token);
    if ($token === '' || strlen($token) > 40) return null;
    $st = $pdo->prepare("SELECT * FROM carregamento_pedidos WHERE token = ?" . ($travar ? " FOR UPDATE" : ""));
    $st->execute([$token]);
    $r = $st->fetch();
    return $r ? $r : null;
}

// O que a tela pública recebe (sem token, sem IP de ninguém).
function carregamentoPublico($pdo, $row) {
    $itens = carregamentoItensDaLinha($row);
    $lista = [];
    foreach ($itens as $i) {
        $lista[] = [
            'k' => $i['k'], 'secao' => $i['secao'], 'tipo' => isset($i['tipo']) ? $i['tipo'] : '', 'nome' => $i['nome'],
            'codigo' => isset($i['codigo']) ? $i['codigo'] : '', 'grupo' => isset($i['grupo']) ? $i['grupo'] : '',
            'grupos' => isset($i['grupos']) ? $i['grupos'] : [], 'obs' => isset($i['obs']) ? $i['obs'] : '',
            'qtd' => (int)$i['qtd'], 'sep' => min((int)(isset($i['sep']) ? $i['sep'] : 0), (int)$i['qtd']),
            'por' => isset($i['por']) ? $i['por'] : '', 'em' => isset($i['em']) ? $i['em'] : '',
            'extra' => !empty($i['extra'])
        ];
    }
    return [
        'id_pedido' => $row['id_pedido'], 'cliente' => $row['cliente'], 'status' => $row['status'],
        'obs' => (string)$row['obs'], 'itens' => $lista, 'resumo' => carregamentoResumo($itens),
        'concluido_em' => $row['concluido_em'], 'concluido_por' => $row['concluido_por'], 'incompleto' => (int)$row['incompleto'] === 1,
        'responsaveis' => listaResponsaveis($pdo), 'agora' => date('Y-m-d H:i:s')
    ];
}

function carregamentoStatusPeloProgresso($itens) {
    $r = carregamentoResumo($itens);
    return $r['feito'] > 0 ? 'separando' : 'aguardando';
}

// Trata a rota; devolve true se era uma rota de carregamento (e já respondeu).
function carregamentoRotas($pdo, $method, $path) {
    if (strpos($path, 'carregamento_') !== 0) return false;
    carregamentoGarantirTabelas($pdo);
    $agora = date('Y-m-d H:i:s');

    // ---------------- CGP: liberar / atualizar a lista ----------------
    if ($method === 'POST' && $path === 'carregamento_liberar') {
        $b = body();
        $tid = (int)(isset($b['tarefa_id']) ? $b['tarefa_id'] : 0);
        if ($tid <= 0) responder(['error' => 'Pedido não informado.'], 400);
        $idPedido = textoLimpo(isset($b['id_pedido']) ? $b['id_pedido'] : '', 40);
        $cliente = textoLimpo(isset($b['cliente']) ? $b['cliente'] : '', 255);
        $usuario = textoLimpo(isset($b['usuario']) ? $b['usuario'] : usuarioAtual(), 100);
        $novos = carregamentoLimparItens(isset($b['itens']) ? $b['itens'] : []);

        $pdo->beginTransaction();
        try {
            $st = $pdo->prepare("SELECT * FROM carregamento_pedidos WHERE tarefa_id = ? FOR UPDATE");
            $st->execute([$tid]);
            $ja = $st->fetch();
            if (!$ja) {
                $token = bin2hex(random_bytes(16));
                $pdo->prepare("INSERT INTO carregamento_pedidos (tarefa_id, id_pedido, cliente, token, itens, obs, status, criado_por, criado_em, atualizado_em) VALUES (?, ?, ?, ?, ?, '', 'aguardando', ?, ?, ?)")
                    ->execute([$tid, $idPedido, $cliente, $token, json_encode($novos), $usuario, $agora, $agora]);
                $status = 'aguardando';
                $criado = true;
            } else {
                // mantém o que já foi separado (mesma chave) e os itens que a marcenaria acrescentou
                $antigos = carregamentoItensDaLinha($ja);
                $porChave = [];
                foreach ($antigos as $a) { $porChave[$a['k']] = $a; }
                $merge = [];
                foreach ($novos as $n) {
                    if (isset($porChave[$n['k']])) {
                        $a = $porChave[$n['k']];
                        $n['sep'] = min((int)(isset($a['sep']) ? $a['sep'] : 0), (int)$n['qtd']);
                        foreach (['por', 'em', 'ip', 'ap'] as $c) { if (isset($a[$c])) $n[$c] = $a[$c]; }
                    }
                    $merge[] = $n;
                }
                foreach ($antigos as $a) { if (!empty($a['extra'])) $merge[] = $a; }
                $status = $ja['status'];
                $resumo = carregamentoResumo($merge);
                if ($status === 'separado' && $resumo['completos'] < $resumo['itens']) $status = 'separando';
                if ($status !== 'separado') $status = carregamentoStatusPeloProgresso($merge);
                $token = $ja['token'];
                $pdo->prepare("UPDATE carregamento_pedidos SET id_pedido = ?, cliente = ?, itens = ?, status = ?, atualizado_em = ? WHERE tarefa_id = ?")
                    ->execute([$idPedido !== '' ? $idPedido : $ja['id_pedido'], $cliente !== '' ? $cliente : $ja['cliente'], json_encode($merge), $status, $agora, $tid]);
                $novos = $merge;
                $criado = false;
            }
            $pdo->commit();
        } catch (Exception $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }
        carregamentoLog($pdo, $tid, $criado ? 'liberar' : 'atualizar', null, count($novos), $usuario, ['ip' => ipDoVisitante(), 'texto' => '', 'id' => ''], 'Lista com ' . count($novos) . ' item(ns)');
        responder(['success' => true, 'criado' => $criado, 'token' => $token, 'link' => carregamentoLinkDe($token), 'status' => $status, 'resumo' => carregamentoResumo($novos)]);
    }

    // ---------------- CGP: status (lista resumida ou detalhe de um) ----------------
    if ($method === 'GET' && $path === 'carregamento_status') {
        $tid = (int)(isset($_GET['tarefa_id']) ? $_GET['tarefa_id'] : 0);
        if ($tid > 0) {
            $st = $pdo->prepare("SELECT * FROM carregamento_pedidos WHERE tarefa_id = ?");
            $st->execute([$tid]);
            $row = $st->fetch();
            if (!$row) responder(['encontrado' => false]);
            $log = $pdo->prepare("SELECT acao, item_nome, qtd, pessoa, ip, aparelho, detalhe, criado_em FROM carregamento_log WHERE tarefa_id = ? ORDER BY id DESC LIMIT 60");
            $log->execute([$tid]);
            $dados = carregamentoPublico($pdo, $row);
            $dados['encontrado'] = true;
            $dados['tarefa_id'] = $tid;
            $dados['token'] = $row['token'];
            $dados['link'] = carregamentoLinkDe($row['token']);
            $dados['criado_por'] = $row['criado_por'];
            $dados['criado_em'] = $row['criado_em'];
            $dados['atualizado_em'] = $row['atualizado_em'];
            $dados['concluido_ip'] = $row['concluido_ip'];
            $dados['concluido_aparelho'] = $row['concluido_aparelho'];
            $dados['historico'] = $log->fetchAll();
            responder($dados);
        }
        $lista = [];
        foreach ($pdo->query("SELECT tarefa_id, id_pedido, cliente, status, itens, concluido_em, concluido_por, incompleto, atualizado_em FROM carregamento_pedidos")->fetchAll() as $r) {
            $resumo = carregamentoResumo(carregamentoItensDaLinha($r));
            $lista[] = ['tarefa_id' => (int)$r['tarefa_id'], 'id_pedido' => $r['id_pedido'], 'status' => $r['status'], 'resumo' => $resumo,
                        'concluido_em' => $r['concluido_em'], 'concluido_por' => $r['concluido_por'], 'incompleto' => (int)$r['incompleto'] === 1, 'atualizado_em' => $r['atualizado_em']];
        }
        responder(['agora' => $agora, 'itens' => $lista]);
    }

    // ---------------- CGP: reabrir ----------------
    if ($method === 'POST' && $path === 'carregamento_reabrir') {
        $b = body();
        $tid = (int)(isset($b['tarefa_id']) ? $b['tarefa_id'] : 0);
        $usuario = textoLimpo(isset($b['usuario']) ? $b['usuario'] : usuarioAtual(), 100);
        $st = $pdo->prepare("SELECT * FROM carregamento_pedidos WHERE tarefa_id = ?");
        $st->execute([$tid]);
        $row = $st->fetch();
        if (!$row) responder(['error' => 'Este pedido ainda não tem separação para carregamento.'], 404);
        $novoStatus = carregamentoStatusPeloProgresso(carregamentoItensDaLinha($row));
        $pdo->prepare("UPDATE carregamento_pedidos SET status = ?, concluido_em = NULL, concluido_por = NULL, concluido_ip = NULL, concluido_aparelho = NULL, incompleto = 0, atualizado_em = ? WHERE tarefa_id = ?")
            ->execute([$novoStatus, $agora, $tid]);
        carregamentoLog($pdo, $tid, 'reabrir', null, null, $usuario, ['ip' => ipDoVisitante(), 'texto' => '', 'id' => ''], 'Separação reaberta pelo CGP');
        responder(['success' => true, 'status' => $novoStatus]);
    }

    // ---------------- Público: dados da tela ----------------
    if ($method === 'GET' && $path === 'carregamento_publico') {
        $row = carregamentoBuscarToken($pdo, isset($_GET['t']) ? $_GET['t'] : '', false);
        if (!$row) responder(['error' => 'Link inválido. Peça um novo link para o administrativo.'], 404);
        responder(carregamentoPublico($pdo, $row));
    }

    // ---------------- Público: ações (todas com o token) ----------------
    if ($method === 'POST' && in_array($path, ['carregamento_separar', 'carregamento_extra', 'carregamento_obs', 'carregamento_concluir'], true)) {
        $b = body();
        $pessoa = textoLimpo(isset($b['pessoa']) ? $b['pessoa'] : '', 80);
        if ($pessoa === '') responder(['error' => 'Informe o seu nome (quem está separando).'], 400);
        $ap = identificarAparelho($pdo, true, $pessoa);

        $pdo->beginTransaction();
        try {
            $row = carregamentoBuscarToken($pdo, isset($b['t']) ? $b['t'] : '', true);
            if (!$row) { $pdo->rollBack(); responder(['error' => 'Link inválido. Peça um novo link para o administrativo.'], 404); }
            $tid = (int)$row['tarefa_id'];
            if ($row['status'] === 'separado') {
                $pdo->rollBack();
                responder(['error' => 'Esta separação já foi finalizada por ' . $row['concluido_por'] . '. Se algo mudou, avise o administrativo.'], 409);
            }
            $itens = carregamentoItensDaLinha($row);
            $obs = (string)$row['obs'];
            $status = $row['status'];
            $concluidoEm = null; $incompleto = 0;

            if ($path === 'carregamento_separar') {
                $k = isset($b['k']) ? (string)$b['k'] : '';
                $sep = (int)(isset($b['sep']) ? $b['sep'] : 0);
                $achou = false;
                foreach ($itens as $idx => $i) {
                    if ($i['k'] !== $k) continue;
                    $achou = true;
                    $q = (int)$i['qtd'];
                    if ($sep < 0) $sep = 0;
                    if ($sep > $q) $sep = $q;
                    $antes = (int)(isset($i['sep']) ? $i['sep'] : 0);
                    $itens[$idx]['sep'] = $sep;
                    $itens[$idx]['por'] = $pessoa;
                    $itens[$idx]['em'] = $agora;
                    $itens[$idx]['ip'] = $ap['ip'];
                    $itens[$idx]['ap'] = $ap['texto'];
                    carregamentoLog($pdo, $tid, $sep >= $antes ? 'separar' : 'desfazer', $i, $sep, $pessoa, $ap, 'de ' . $antes . ' para ' . $sep . ' de ' . $q);
                    break;
                }
                if (!$achou) { $pdo->rollBack(); responder(['error' => 'Item não encontrado nesta lista. Atualize a página.'], 404); }
                $status = carregamentoStatusPeloProgresso($itens);
            } elseif ($path === 'carregamento_extra') {
                $nome = textoLimpo(isset($b['nome']) ? $b['nome'] : '', 200);
                $qtd = (int)(isset($b['qtd']) ? $b['qtd'] : 1);
                if ($nome === '') { $pdo->rollBack(); responder(['error' => 'Escreva o nome do item.'], 400); }
                if ($qtd < 1) $qtd = 1;
                if ($qtd > 999) $qtd = 999;
                $novoItem = ['k' => 'x|' . substr(bin2hex(random_bytes(6)), 0, 10), 'secao' => 'avulsos', 'tipo' => 'extra', 'nome' => $nome, 'codigo' => '', 'grupo' => '',
                             'grupos' => [], 'obs' => 'Adicionado por ' . $pessoa, 'qtd' => $qtd, 'sep' => $qtd, 'por' => $pessoa, 'em' => $agora, 'ip' => $ap['ip'], 'ap' => $ap['texto'], 'extra' => true];
                $itens[] = $novoItem;
                carregamentoLog($pdo, $tid, 'extra', $novoItem, $qtd, $pessoa, $ap, 'Item acrescentado pela marcenaria');
                $status = carregamentoStatusPeloProgresso($itens);
            } elseif ($path === 'carregamento_obs') {
                $obs = textoLimpo(isset($b['obs']) ? $b['obs'] : '', 1000);
                carregamentoLog($pdo, $tid, 'obs', null, null, $pessoa, $ap, $obs);
            } else { // concluir
                $incompleto = !empty($b['incompleto']) ? 1 : 0;
                $obsNova = textoLimpo(isset($b['obs']) ? $b['obs'] : '', 1000);
                if ($obsNova !== '') $obs = $obsNova;
                $faltam = [];
                foreach ($itens as $i) {
                    $falta = (int)$i['qtd'] - min((int)(isset($i['sep']) ? $i['sep'] : 0), (int)$i['qtd']);
                    if ($falta > 0) $faltam[] = ['nome' => $i['nome'], 'falta' => $falta];
                }
                if (count($faltam) && !$incompleto) {
                    $pdo->rollBack();
                    responder(['error' => 'Ainda faltam itens para separar.', 'faltam' => $faltam], 409);
                }
                if (count($faltam) && $obs === '') {
                    $pdo->rollBack();
                    responder(['error' => 'Para finalizar com itens faltando, explique o motivo na observação.', 'faltam' => $faltam], 400);
                }
                if (!count($faltam)) $incompleto = 0;
                $status = 'separado';
                $concluidoEm = $agora;
                carregamentoLog($pdo, $tid, 'concluir', null, count($faltam), $pessoa, $ap, $incompleto ? 'Finalizado com itens faltando (' . count($faltam) . ')' : 'Tudo separado');
            }

            if ($path === 'carregamento_obs') {
                $pdo->prepare("UPDATE carregamento_pedidos SET obs = ?, atualizado_em = ? WHERE tarefa_id = ?")->execute([$obs, $agora, $tid]);
            } elseif ($path === 'carregamento_concluir') {
                $pdo->prepare("UPDATE carregamento_pedidos SET itens = ?, obs = ?, status = 'separado', concluido_em = ?, concluido_por = ?, concluido_ip = ?, concluido_aparelho = ?, incompleto = ?, atualizado_em = ? WHERE tarefa_id = ?")
                    ->execute([json_encode($itens), $obs, $concluidoEm, $pessoa, $ap['ip'], $ap['texto'], $incompleto, $agora, $tid]);
            } else {
                $pdo->prepare("UPDATE carregamento_pedidos SET itens = ?, status = ?, atualizado_em = ? WHERE tarefa_id = ?")->execute([json_encode($itens), $status, $agora, $tid]);
            }
            $pdo->commit();
        } catch (Exception $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }
        $st = $pdo->prepare("SELECT * FROM carregamento_pedidos WHERE tarefa_id = ?");
        $st->execute([$tid]);
        responder(carregamentoPublico($pdo, $st->fetch()));
    }

    return false;
}
