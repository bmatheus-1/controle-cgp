-- Estrutura do banco do Controle CGP (sem dados).
-- Importe em um banco MySQL/MariaDB vazio.
SET NAMES utf8mb4;
SET SQL_MODE = 'NO_AUTO_VALUE_ON_ZERO';
SET FOREIGN_KEY_CHECKS = 0;

CREATE TABLE `carregamento_log` (
  `id` int(11) NOT NULL,
  `tarefa_id` int(11) NOT NULL,
  `acao` varchar(20) NOT NULL,
  `item_chave` varchar(160) DEFAULT NULL,
  `item_nome` varchar(200) DEFAULT NULL,
  `qtd` int(11) DEFAULT NULL,
  `pessoa` varchar(80) DEFAULT NULL,
  `ip` varchar(45) DEFAULT NULL,
  `aparelho` varchar(160) DEFAULT NULL,
  `aparelho_id` varchar(40) DEFAULT NULL,
  `detalhe` varchar(500) DEFAULT NULL,
  `criado_em` datetime NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE `carregamento_pedidos` (
  `tarefa_id` int(11) NOT NULL,
  `id_pedido` varchar(40) DEFAULT NULL,
  `cliente` varchar(255) DEFAULT NULL,
  `token` varchar(40) NOT NULL,
  `itens` mediumtext DEFAULT NULL,
  `obs` text DEFAULT NULL,
  `status` varchar(15) NOT NULL DEFAULT 'aguardando',
  `criado_por` varchar(100) DEFAULT NULL,
  `criado_em` datetime NOT NULL,
  `atualizado_em` datetime NOT NULL,
  `concluido_em` datetime DEFAULT NULL,
  `concluido_por` varchar(80) DEFAULT NULL,
  `concluido_ip` varchar(45) DEFAULT NULL,
  `concluido_aparelho` varchar(160) DEFAULT NULL,
  `incompleto` tinyint(1) NOT NULL DEFAULT 0
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE `cgp_manutencao` (
  `id` tinyint(4) NOT NULL,
  `ativa` tinyint(1) NOT NULL DEFAULT 0,
  `mensagem` varchar(400) DEFAULT NULL,
  `por` varchar(100) DEFAULT NULL,
  `em` datetime DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE `cgp_mencoes` (
  `id` int(11) NOT NULL,
  `de_usuario` varchar(100) NOT NULL,
  `para_usuario` varchar(100) NOT NULL,
  `tarefa_id` int(11) DEFAULT NULL,
  `id_pedido` varchar(60) DEFAULT NULL,
  `cliente` varchar(200) DEFAULT NULL,
  `trecho` text DEFAULT NULL,
  `criado_em` datetime NOT NULL,
  `lido_em` datetime DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE `cgp_notas_atualizacao` (
  `id` int(11) NOT NULL,
  `titulo` varchar(160) NOT NULL,
  `versao` varchar(40) DEFAULT NULL,
  `mensagem` text NOT NULL,
  `autor` varchar(100) DEFAULT NULL,
  `criado_em` datetime NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE `cgp_notas_ciente` (
  `nota_id` int(11) NOT NULL,
  `usuario` varchar(100) NOT NULL,
  `ciente_em` datetime NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE `cgp_notificacoes` (
  `id` int(11) NOT NULL,
  `tipo` varchar(30) NOT NULL,
  `producao_id` int(11) DEFAULT NULL,
  `id_pedido` varchar(60) DEFAULT NULL,
  `cliente` varchar(255) DEFAULT NULL,
  `detalhe` varchar(255) DEFAULT NULL,
  `criado_em` datetime NOT NULL,
  `lido` tinyint(1) NOT NULL DEFAULT 0,
  `lido_por` varchar(80) DEFAULT NULL,
  `lido_em` datetime DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE `cgp_sync_versao` (
  `id` tinyint(4) NOT NULL,
  `token` varchar(40) NOT NULL,
  `por` varchar(100) DEFAULT NULL,
  `em` datetime NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE `configuracoes_sistema` (
  `id` int(11) NOT NULL,
  `chave` varchar(100) NOT NULL,
  `valor` text NOT NULL,
  `atualizado_por` varchar(100) DEFAULT NULL,
  `atualizado_em` timestamp NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  `created_at` timestamp NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=latin1 COLLATE=latin1_general_ci;

CREATE TABLE `config_menus` (
  `id` int(11) NOT NULL,
  `chave` varchar(50) NOT NULL,
  `valor` longtext NOT NULL,
  `atualizado_por` varchar(100) DEFAULT NULL,
  `atualizado_em` timestamp NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  `created_at` timestamp NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=latin1 COLLATE=latin1_general_ci;

CREATE TABLE `consultores` (
  `id` int(11) NOT NULL,
  `nome` varchar(100) NOT NULL,
  `ativo` tinyint(1) DEFAULT 1,
  `criado_em` timestamp NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=latin1 COLLATE=latin1_general_ci;

CREATE TABLE `farol_cgp` (
  `id` int(11) NOT NULL,
  `data` date NOT NULL,
  `periodo` varchar(10) NOT NULL DEFAULT 'manha',
  `pedidos_retirados` int(11) DEFAULT 0,
  `backlog` int(11) DEFAULT 0,
  `retorno_ajuste` int(11) DEFAULT 0,
  `aguardando_medicao` int(11) DEFAULT 0,
  `producao_planilha` int(11) DEFAULT 0,
  `marcenaria_producao` int(11) DEFAULT 0,
  `disponivel_entrega` int(11) DEFAULT 0,
  `entrega_imediata` int(11) DEFAULT 0,
  `marcenaria_andamento` int(11) DEFAULT 0,
  `marcenaria_concluido` int(11) DEFAULT 0,
  `encomendas_compras` int(11) DEFAULT 0,
  `aguardando_everaldo` int(11) DEFAULT 0,
  `aguardando_chacara` int(11) DEFAULT 0,
  `buscar_everaldo` int(11) DEFAULT 0,
  `buscar_encomenda` int(11) DEFAULT 0,
  `buscar_chacara` int(11) DEFAULT 0,
  `usuario` varchar(50) DEFAULT 'WEB',
  `horario_local` varchar(50) DEFAULT NULL,
  `data_hora_local` varchar(50) DEFAULT NULL,
  `criado_em` timestamp NULL DEFAULT current_timestamp(),
  `atualizado_em` timestamp NULL DEFAULT current_timestamp() ON UPDATE current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE `farol_cgp_mensal` (
  `id` int(11) NOT NULL,
  `mes` date NOT NULL,
  `total_pedidos_retirados` int(11) DEFAULT 0,
  `media_backlog` decimal(10,4) DEFAULT 0.0000,
  `media_retorno_ajuste` decimal(10,4) DEFAULT 0.0000,
  `media_marcenaria_andamento` decimal(10,4) DEFAULT 0.0000,
  `media_encomendas_compras` decimal(10,4) DEFAULT 0.0000,
  `criado_em` timestamp NULL DEFAULT current_timestamp(),
  `atualizado_em` timestamp NULL DEFAULT current_timestamp() ON UPDATE current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE `fechaduras` (
  `id` int(11) NOT NULL,
  `num_pedido` varchar(50) DEFAULT NULL,
  `nome_cliente` text DEFAULT NULL,
  `consultor` text DEFAULT NULL,
  `descricao` text DEFAULT NULL,
  `status` varchar(20) DEFAULT 'CGP',
  `data_recebimento` date DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT current_timestamp(),
  `responsavel` varchar(100) DEFAULT NULL,
  `data_devolucao` date DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=latin1 COLLATE=latin1_general_ci;

CREATE TABLE `feed_pendencias` (
  `id` int(11) NOT NULL,
  `pendencia_id` int(11) NOT NULL,
  `mensagem` text NOT NULL,
  `usuario` text NOT NULL,
  `data_hora` text NOT NULL,
  `data_iso` text NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=latin1 COLLATE=latin1_general_ci;

CREATE TABLE `feed_servicos` (
  `id` int(11) NOT NULL,
  `servico_id` int(11) NOT NULL,
  `mensagem` text NOT NULL,
  `usuario` varchar(100) NOT NULL,
  `data_hora` varchar(50) DEFAULT NULL,
  `data_iso` datetime DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `feed_tarefas` (
  `id` int(11) NOT NULL,
  `tarefa_id` int(11) NOT NULL,
  `mensagem` text NOT NULL,
  `usuario` text NOT NULL,
  `data_hora` text NOT NULL,
  `data_iso` text NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=latin1 COLLATE=latin1_general_ci;

CREATE TABLE `gralha_msgs_enviadas` (
  `pedido_id` int(11) NOT NULL,
  `chave` varchar(20) NOT NULL,
  `enviada_em` datetime NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE `gralha_status_cache` (
  `numero` varchar(30) NOT NULL,
  `etapa` varchar(120) NOT NULL,
  `kanban` varchar(20) DEFAULT NULL,
  `arquivado` tinyint(4) NOT NULL DEFAULT 0,
  `cor` varchar(16) DEFAULT NULL,
  `achado` tinyint(4) NOT NULL DEFAULT 1,
  `atualizado_em` datetime NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE `gralha_sync_log` (
  `id` int(11) NOT NULL,
  `executado_em` datetime NOT NULL,
  `modo` varchar(12) NOT NULL,
  `resumo` mediumtext DEFAULT NULL,
  `origem` varchar(20) DEFAULT NULL,
  `contagens` text DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE `historico_mensal_pendencias` (
  `id` int(11) NOT NULL,
  `ano` int(11) NOT NULL,
  `mes` int(11) NOT NULL,
  `solicitante` varchar(100) NOT NULL,
  `tipo_pendencia` varchar(20) DEFAULT 'ERRO',
  `quantidade` int(11) NOT NULL DEFAULT 0,
  `total_geral_mes` int(11) NOT NULL,
  `total_erros_mes` int(11) DEFAULT 0,
  `data_registro` timestamp NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=latin1 COLLATE=latin1_general_ci;

CREATE TABLE `historico_pendencias` (
  `id` int(11) NOT NULL,
  `pendencia_id` int(11) NOT NULL,
  `acao` text NOT NULL,
  `detalhes` text DEFAULT NULL,
  `usuario` text NOT NULL,
  `data_hora` text DEFAULT NULL,
  `data_iso` text DEFAULT NULL,
  `dados_extras` text DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `historico_servicos` (
  `id` int(11) NOT NULL,
  `servico_id` int(11) NOT NULL,
  `acao` varchar(100) DEFAULT NULL,
  `detalhes` text DEFAULT NULL,
  `status_anterior` varchar(50) DEFAULT NULL,
  `status_novo` varchar(50) DEFAULT NULL,
  `observacao` text DEFAULT NULL,
  `usuario` varchar(100) NOT NULL,
  `data_hora` varchar(50) DEFAULT NULL,
  `data_iso` datetime DEFAULT NULL,
  `data_movimentacao` text DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `historico_tarefas` (
  `id` int(11) NOT NULL,
  `tarefa_id` int(11) NOT NULL,
  `acao` mediumtext NOT NULL,
  `detalhes` mediumtext DEFAULT NULL,
  `usuario` mediumtext NOT NULL,
  `data_hora` mediumtext NOT NULL,
  `data_iso` mediumtext NOT NULL,
  `dados_extras` longtext DEFAULT NULL CHECK (json_valid(`dados_extras`))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `hub_feed` (
  `id` int(11) NOT NULL,
  `sugestao_id` varchar(20) NOT NULL,
  `usuario` varchar(100) NOT NULL,
  `mensagem` text NOT NULL,
  `data_criacao` datetime DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `hub_historico` (
  `id` int(11) NOT NULL,
  `sugestao_id` varchar(20) NOT NULL,
  `usuario` varchar(100) NOT NULL,
  `acao` varchar(255) NOT NULL,
  `status_anterior` varchar(30) DEFAULT NULL,
  `status_novo` varchar(30) DEFAULT NULL,
  `data_criacao` datetime DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `hub_sugestoes` (
  `id` varchar(20) NOT NULL,
  `titulo` varchar(200) NOT NULL,
  `categoria` varchar(60) DEFAULT NULL,
  `modulo` varchar(120) DEFAULT NULL,
  `descricao` text NOT NULL,
  `problema_atual` text DEFAULT NULL,
  `beneficio` text DEFAULT NULL,
  `prioridade` varchar(20) DEFAULT 'media',
  `status` varchar(30) DEFAULT 'aberta',
  `anexos` longtext DEFAULT NULL,
  `aprovado_por` varchar(100) DEFAULT NULL,
  `aprovado_em` datetime DEFAULT NULL,
  `diretor_autorizou` varchar(60) DEFAULT NULL,
  `autorizacao_img` longtext DEFAULT NULL,
  `aprovacao_sem_print` tinyint(1) DEFAULT 0,
  `observacao_aprovacao` text DEFAULT NULL,
  `reprovado_por` varchar(100) DEFAULT NULL,
  `reprovado_em` datetime DEFAULT NULL,
  `motivo_reprovacao` text DEFAULT NULL,
  `enviado_ti_em` datetime DEFAULT NULL,
  `enviado_ti_por` varchar(100) DEFAULT NULL,
  `data_criacao` datetime DEFAULT current_timestamp(),
  `data_atualizacao` datetime DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  `criado_por` varchar(100) DEFAULT NULL,
  `atualizado_por` varchar(100) DEFAULT NULL,
  `ativo` tinyint(1) DEFAULT 1,
  `aprov_token` varchar(80) DEFAULT NULL,
  `aprov_token_diretor` varchar(60) DEFAULT NULL,
  `aprov_token_expira` datetime DEFAULT NULL,
  `aprov_token_usado` tinyint(1) DEFAULT 0,
  `aprov_assinatura_img` longtext DEFAULT NULL,
  `aprov_ip` varchar(64) DEFAULT NULL,
  `aprov_navegador` varchar(255) DEFAULT NULL,
  `coord_token` varchar(80) DEFAULT NULL,
  `coord_token_nome` varchar(100) DEFAULT NULL,
  `coord_token_expira` datetime DEFAULT NULL,
  `coord_token_usado` tinyint(1) DEFAULT 0,
  `coord_aprovado_por` varchar(100) DEFAULT NULL,
  `coord_aprovado_em` datetime DEFAULT NULL,
  `coord_assinatura_img` longtext DEFAULT NULL,
  `coord_ip` varchar(64) DEFAULT NULL,
  `coord_navegador` varchar(255) DEFAULT NULL,
  `coord_observacao` text DEFAULT NULL,
  `reprovado_etapa` varchar(20) DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `lista_nomes` (
  `id` int(11) NOT NULL,
  `nome` varchar(100) NOT NULL,
  `ativo` tinyint(1) DEFAULT 1,
  `criado_em` timestamp NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=latin1 COLLATE=latin1_general_ci;

CREATE TABLE `lista_terceiros` (
  `id` int(11) NOT NULL,
  `nome` varchar(100) NOT NULL,
  `prazo_padrao` int(11) DEFAULT 30,
  `ativo` tinyint(1) DEFAULT 1,
  `created_at` timestamp NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NULL DEFAULT current_timestamp() ON UPDATE current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `mapaproducao_caixilhos` (
  `id` int(11) NOT NULL,
  `nome` varchar(150) NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `mapaproducao_conferencias` (
  `id` int(11) NOT NULL,
  `numero_pedido` varchar(30) NOT NULL,
  `cliente` varchar(180) NOT NULL,
  `dados` longtext NOT NULL,
  `total_ambientes` int(11) DEFAULT 0,
  `ambientes_conferidos` int(11) DEFAULT 0,
  `criado_por` varchar(100) DEFAULT NULL,
  `data_criacao` datetime DEFAULT current_timestamp(),
  `data_atualizacao` datetime DEFAULT current_timestamp() ON UPDATE current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `mapaproducao_fechaduras` (
  `id` int(11) NOT NULL,
  `nome` varchar(150) NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `mapaproducao_maquinas` (
  `id` int(11) NOT NULL,
  `nome` varchar(150) NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `mapaproducao_ordens` (
  `id` int(11) NOT NULL,
  `numero_pedido` varchar(30) NOT NULL,
  `cliente` varchar(180) NOT NULL,
  `vendedor` varchar(150) DEFAULT NULL,
  `data_geracao` varchar(20) DEFAULT NULL,
  `itens` longtext NOT NULL,
  `total_paginas` int(11) DEFAULT 1,
  `criado_por` varchar(100) DEFAULT NULL,
  `data_criacao` datetime DEFAULT current_timestamp(),
  `status` varchar(20) DEFAULT 'gerada',
  `data_atualizacao` datetime DEFAULT current_timestamp() ON UPDATE current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `mapaproducao_servicos` (
  `id` int(11) NOT NULL,
  `nome` varchar(180) NOT NULL,
  `valor` decimal(10,2) NOT NULL DEFAULT 0.00,
  `codigo` varchar(30) DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `mapaproducao_vendedores` (
  `id` int(11) NOT NULL,
  `nome` varchar(150) NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `marcenaria_aparelhos` (
  `aparelho_id` varchar(40) NOT NULL,
  `apelido` varchar(60) DEFAULT NULL,
  `descricao` varchar(160) DEFAULT NULL,
  `ip` varchar(45) DEFAULT NULL,
  `origem` varchar(90) DEFAULT NULL,
  `ultimo_responsavel` varchar(80) DEFAULT NULL,
  `primeiro_acesso` datetime NOT NULL,
  `ultimo_acesso` datetime NOT NULL,
  `acessos` int(11) NOT NULL DEFAULT 1
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE `marcenaria_config` (
  `chave` varchar(40) NOT NULL,
  `valor` text DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE `marcenaria_solicitacoes` (
  `id` int(11) NOT NULL,
  `producao_id` int(11) NOT NULL,
  `id_pedido` varchar(60) DEFAULT NULL,
  `cliente` varchar(255) DEFAULT NULL,
  `tipo` varchar(20) NOT NULL,
  `vaga_nova` varchar(40) DEFAULT NULL,
  `detalhe` varchar(300) DEFAULT NULL,
  `motivo` varchar(500) NOT NULL,
  `solicitante` varchar(80) NOT NULL,
  `status` varchar(15) NOT NULL DEFAULT 'pendente',
  `criado_em` datetime NOT NULL,
  `decidido_por` varchar(80) DEFAULT NULL,
  `decidido_em` datetime DEFAULT NULL,
  `observacao` varchar(300) DEFAULT NULL,
  `ip` varchar(45) DEFAULT NULL,
  `aparelho` varchar(160) DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE `monitoramento_eventos` (
  `id` int(11) NOT NULL,
  `usuario_id` int(11) DEFAULT NULL,
  `usuario_nome` varchar(100) NOT NULL,
  `tipo_evento` varchar(30) NOT NULL,
  `pagina` varchar(100) DEFAULT NULL,
  `pagina_titulo` varchar(150) DEFAULT NULL,
  `detalhe` varchar(255) DEFAULT NULL,
  `ip` varchar(64) DEFAULT NULL,
  `user_agent` varchar(255) DEFAULT NULL,
  `criado_em` datetime NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `monitoramento_presenca` (
  `usuario_nome` varchar(100) NOT NULL,
  `usuario_id` int(11) DEFAULT NULL,
  `pagina` varchar(100) DEFAULT NULL,
  `pagina_titulo` varchar(150) DEFAULT NULL,
  `ip` varchar(64) DEFAULT NULL,
  `ultimo_sinal` datetime NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `pedidos` (
  `id` int(11) NOT NULL,
  `numero_pedido` varchar(30) NOT NULL,
  `cliente_nome` varchar(150) NOT NULL,
  `cliente_contato` varchar(150) DEFAULT NULL,
  `descricao` text DEFAULT NULL,
  `observacoes` text DEFAULT NULL,
  `status` varchar(30) NOT NULL DEFAULT 'insercao',
  `prazo_data` date DEFAULT NULL,
  `prazo_total_dias` int(11) DEFAULT NULL,
  `prazo_definido_por` varchar(100) DEFAULT NULL,
  `prazo_definido_em` datetime DEFAULT NULL,
  `data_criacao` datetime DEFAULT current_timestamp(),
  `data_status_alterado` datetime DEFAULT NULL,
  `concluido_em` datetime DEFAULT NULL,
  `cancelado_em` datetime DEFAULT NULL,
  `motivo_cancelamento` text DEFAULT NULL,
  `criado_por` varchar(100) DEFAULT NULL,
  `atualizado_em` datetime DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  `token_rastreio` varchar(64) DEFAULT NULL,
  `ativo` tinyint(1) DEFAULT 1,
  `cliente_id` varchar(50) DEFAULT NULL,
  `prazo_recalculado_em` datetime DEFAULT NULL,
  `conversa_encerrada_em` datetime DEFAULT NULL,
  `qtd_portas_normais` int(11) DEFAULT 0,
  `qtd_portas_correr` int(11) DEFAULT 0,
  `sync_producao_em` datetime DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `pedidos_acesso_tokens` (
  `token` varchar(64) NOT NULL,
  `usuario` varchar(100) NOT NULL,
  `role` varchar(30) NOT NULL,
  `criado_em` datetime DEFAULT current_timestamp(),
  `expira_em` datetime NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `pedidos_alarmes` (
  `id` int(11) NOT NULL,
  `tarefa_id` int(11) NOT NULL,
  `usuario` varchar(80) NOT NULL,
  `tipo` varchar(10) NOT NULL,
  `quando` datetime DEFAULT NULL,
  `hora` varchar(5) DEFAULT NULL,
  `disparado` tinyint(1) NOT NULL DEFAULT 0,
  `ultimo_disparo` date DEFAULT NULL,
  `criado_em` datetime DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `pedidos_atualizacoes` (
  `id` int(11) NOT NULL,
  `pedido_id` int(11) NOT NULL,
  `etapa` varchar(30) NOT NULL,
  `mensagem` text NOT NULL,
  `usuario` varchar(100) NOT NULL,
  `data_criacao` datetime DEFAULT current_timestamp(),
  `editado_em` datetime DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `pedidos_filas` (
  `id` int(11) NOT NULL,
  `chave` varchar(40) NOT NULL,
  `nome` varchar(80) NOT NULL,
  `tipo` varchar(10) NOT NULL DEFAULT 'principal',
  `ordem` int(11) NOT NULL DEFAULT 0,
  `cor` varchar(9) NOT NULL DEFAULT '#3B7BDB',
  `ativo` tinyint(1) NOT NULL DEFAULT 1,
  `criado_em` datetime DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `pedidos_filas_estado` (
  `tarefa_id` int(11) NOT NULL,
  `fila_chave` varchar(40) NOT NULL,
  `subfila_chave` varchar(40) DEFAULT NULL,
  `subfila_status` varchar(20) DEFAULT NULL,
  `atualizado_por` varchar(100) DEFAULT NULL,
  `atualizado_em` datetime DEFAULT current_timestamp(),
  `fila_desde` datetime DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `pedidos_filas_migracoes` (
  `chave` varchar(60) NOT NULL,
  `feito_em` datetime DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `pedidos_filas_permissoes` (
  `usuario` varchar(100) NOT NULL,
  `fila_chave` varchar(40) NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `pedidos_filas_retorno` (
  `pendencia_id` int(11) NOT NULL,
  `fila_chave` varchar(40) NOT NULL,
  `subfila_chave` varchar(40) DEFAULT NULL,
  `subfila_status` varchar(20) DEFAULT NULL,
  `tarefa_origem_id` int(11) DEFAULT NULL,
  `criado_por` varchar(100) DEFAULT NULL,
  `criado_em` datetime DEFAULT current_timestamp(),
  `dados_extra` mediumtext DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `pedidos_grupos` (
  `id` int(11) NOT NULL,
  `chave` varchar(40) NOT NULL,
  `nome` varchar(80) NOT NULL,
  `rotulo` varchar(40) NOT NULL,
  `todas` tinyint(1) NOT NULL DEFAULT 0,
  `ativo` tinyint(1) NOT NULL DEFAULT 1
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `pedidos_grupos_filas` (
  `grupo_chave` varchar(40) NOT NULL,
  `fila_chave` varchar(40) NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `pedidos_grupos_membros` (
  `usuario` varchar(100) NOT NULL,
  `grupo_chave` varchar(40) NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `pedidos_historico` (
  `id` int(11) NOT NULL,
  `pedido_id` int(11) NOT NULL,
  `usuario` varchar(100) NOT NULL,
  `acao` varchar(255) NOT NULL,
  `status_anterior` varchar(30) DEFAULT NULL,
  `status_novo` varchar(30) DEFAULT NULL,
  `data_criacao` datetime DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `pedidos_instalacao` (
  `tarefa_id` int(11) NOT NULL,
  `data_medicao` date DEFAULT NULL,
  `medicao_recebida_em` datetime DEFAULT NULL,
  `medicao_recebida_por` varchar(100) DEFAULT NULL,
  `data_instalacao` date DEFAULT NULL,
  `atualizado_por` varchar(100) DEFAULT NULL,
  `atualizado_em` datetime DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `pedidos_itens` (
  `tarefa_id` int(11) NOT NULL,
  `id_pedido` varchar(40) DEFAULT NULL,
  `total_normais` int(11) NOT NULL DEFAULT 0,
  `total_correr` int(11) NOT NULL DEFAULT 0,
  `descricao` mediumtext DEFAULT NULL,
  `grupos` mediumtext DEFAULT NULL,
  `arquivo` varchar(255) DEFAULT NULL,
  `atualizado_por` varchar(100) DEFAULT NULL,
  `atualizado_em` datetime DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `pedidos_mensagens` (
  `id` int(11) NOT NULL,
  `pedido_id` int(11) NOT NULL,
  `remetente` varchar(20) NOT NULL,
  `tipo` varchar(20) DEFAULT 'mensagem',
  `mensagem` text NOT NULL,
  `usuario` varchar(100) DEFAULT NULL,
  `data_criacao` datetime DEFAULT current_timestamp(),
  `imagem` longtext DEFAULT NULL,
  `lida_equipe` tinyint(1) DEFAULT 0
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `pendencias` (
  `id` int(11) NOT NULL,
  `titulo` text DEFAULT NULL,
  `descricao` text DEFAULT NULL,
  `solicitante` text DEFAULT NULL,
  `responsavel` text DEFAULT NULL,
  `pasta_fisica` text DEFAULT NULL,
  `tags` text DEFAULT NULL,
  `prioridade` varchar(10) DEFAULT NULL,
  `reminder` datetime DEFAULT NULL,
  `reminder_triggered` tinyint(1) DEFAULT 0,
  `created_at` date DEFAULT NULL,
  `created_time` text DEFAULT NULL,
  `created_full` text DEFAULT NULL,
  `last_movement_full` text DEFAULT NULL,
  `tipo_original` varchar(20) DEFAULT NULL,
  `id_pedido_original` varchar(20) DEFAULT NULL,
  `nome_cliente_original` text DEFAULT NULL,
  `transferido_de` varchar(100) DEFAULT NULL,
  `transferido_em` text DEFAULT NULL,
  `tipo_pendencia` varchar(20) DEFAULT 'TRIAGEM',
  `status` varchar(50) DEFAULT 'ativa',
  `transferida_para` varchar(100) DEFAULT NULL,
  `transferida_por` varchar(100) DEFAULT NULL,
  `ativo` tinyint(1) DEFAULT 1,
  `data_transferencia_final` datetime DEFAULT NULL,
  `transferida_data` datetime DEFAULT NULL,
  `transferida_em` datetime DEFAULT NULL,
  `data_pedido` date DEFAULT NULL,
  `data_pedido_original` date DEFAULT NULL,
  `tag_erro` varchar(100) DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=latin1 COLLATE=latin1_general_ci;

CREATE TABLE `permissoes_usuarios` (
  `id` int(11) NOT NULL,
  `usuario_id` int(11) NOT NULL,
  `modulo` varchar(50) NOT NULL,
  `ativo` tinyint(1) DEFAULT 1,
  `created_at` timestamp NULL DEFAULT current_timestamp(),
  `nivel_permissao` varchar(10) DEFAULT 'view'
) ENGINE=InnoDB DEFAULT CHARSET=latin1 COLLATE=latin1_general_ci;

CREATE TABLE `producao` (
  `id` int(11) NOT NULL,
  `data_producao` date NOT NULL,
  `id_pedido` varchar(50) NOT NULL,
  `cliente` varchar(100) NOT NULL,
  `montagem` int(11) NOT NULL DEFAULT 0,
  `usinagem` int(11) NOT NULL DEFAULT 0,
  `corte` int(11) NOT NULL DEFAULT 0,
  `status` varchar(20) NOT NULL DEFAULT 'NAO_INICIADO',
  `status_history` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`status_history`)),
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  `created_by` varchar(100) DEFAULT NULL,
  `updated_by` varchar(100) DEFAULT NULL,
  `vendedor` varchar(100) DEFAULT NULL,
  `token_expedicao` varchar(64) DEFAULT NULL,
  `urgente` tinyint(1) NOT NULL DEFAULT 0
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `producao_manual` (
  `id` int(11) NOT NULL,
  `ano` int(11) NOT NULL,
  `mes` int(11) NOT NULL,
  `montagem` int(11) NOT NULL DEFAULT 0,
  `usinagem` int(11) NOT NULL DEFAULT 0,
  `corte` int(11) NOT NULL DEFAULT 0,
  `atualizado_por` varchar(100) DEFAULT NULL,
  `atualizado_em` timestamp NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  `created_at` timestamp NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `sac_chamados` (
  `id` varchar(20) NOT NULL,
  `pedido` varchar(20) NOT NULL,
  `cliente` varchar(200) NOT NULL,
  `assunto` varchar(200) NOT NULL,
  `descricao` text NOT NULL,
  `solucao` text DEFAULT NULL,
  `prioridade` varchar(20) DEFAULT 'media',
  `status` varchar(20) DEFAULT 'aberto',
  `setor` varchar(50) DEFAULT NULL,
  `tipo_erro` varchar(50) DEFAULT NULL,
  `observacoes` text DEFAULT NULL,
  `pdf_nome` varchar(255) DEFAULT NULL,
  `pdf_base64` longtext DEFAULT NULL,
  `alarme` datetime DEFAULT NULL,
  `alarme_disparado` tinyint(1) DEFAULT 0,
  `data_criacao` datetime DEFAULT current_timestamp(),
  `data_atualizacao` datetime DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  `criado_por` varchar(100) DEFAULT NULL,
  `atualizado_por` varchar(100) DEFAULT NULL,
  `ativo` tinyint(1) DEFAULT 1
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `sac_feed` (
  `id` int(11) NOT NULL,
  `chamado_id` varchar(20) NOT NULL,
  `usuario` varchar(100) NOT NULL,
  `mensagem` text NOT NULL,
  `data_criacao` datetime DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `sac_historico` (
  `id` int(11) NOT NULL,
  `chamado_id` varchar(20) NOT NULL,
  `usuario` varchar(100) NOT NULL,
  `acao` varchar(200) NOT NULL,
  `status_anterior` varchar(20) DEFAULT NULL,
  `status_novo` varchar(20) DEFAULT NULL,
  `data_criacao` datetime DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `sensio_fretes` (
  `codigo` varchar(40) NOT NULL,
  `sale_id` varchar(40) DEFAULT NULL,
  `cliente` varchar(200) DEFAULT NULL,
  `data_pedido` varchar(20) DEFAULT NULL,
  `documento` varchar(30) DEFAULT NULL,
  `status` varchar(60) DEFAULT NULL,
  `total` decimal(14,2) DEFAULT NULL,
  `desconto` decimal(14,2) DEFAULT NULL,
  `net_total` decimal(14,2) DEFAULT NULL,
  `frete` decimal(14,2) DEFAULT NULL,
  `frete_aplicado` decimal(14,2) DEFAULT NULL,
  `transportadora` varchar(120) DEFAULT NULL,
  `consultado_em` datetime NOT NULL,
  `consultado_por` varchar(100) DEFAULT NULL,
  `data_venda` date DEFAULT NULL,
  `vendedores` varchar(300) DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE `sensio_sessao` (
  `id` tinyint(4) NOT NULL,
  `token` mediumtext DEFAULT NULL,
  `expira_em` datetime DEFAULT NULL,
  `atualizado_em` datetime DEFAULT NULL,
  `falha_em` datetime DEFAULT NULL,
  `falha_msg` varchar(200) DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE `servicos_terceiros` (
  `id` int(11) NOT NULL,
  `id_pedido` varchar(20) DEFAULT NULL,
  `nome_cliente` varchar(100) DEFAULT NULL,
  `titulo` varchar(200) DEFAULT NULL,
  `terceiro` varchar(100) NOT NULL,
  `descricao` text DEFAULT NULL,
  `tags` varchar(200) DEFAULT NULL,
  `prioridade` enum('BAIXA','MEDIA','ALTA') DEFAULT 'MEDIA',
  `status` enum('SOLICITADO','EM_PRODUCAO','ATRASADO','PRONTO') DEFAULT 'SOLICITADO',
  `data_solicitacao` date NOT NULL,
  `data_prevista` date DEFAULT NULL,
  `responsavel` varchar(100) DEFAULT NULL,
  `alarme_data` datetime DEFAULT NULL,
  `alarme_disparado` tinyint(1) DEFAULT 0,
  `arquivado` tinyint(1) DEFAULT 0,
  `created_at` timestamp NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NULL DEFAULT current_timestamp() ON UPDATE current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `tarefas` (
  `id` int(11) NOT NULL,
  `tipo_tarefa` varchar(20) DEFAULT 'pessoal',
  `titulo` text DEFAULT NULL,
  `id_pedido` varchar(20) DEFAULT NULL,
  `nome_cliente` text DEFAULT NULL,
  `descricao` text DEFAULT NULL,
  `solicitante` text DEFAULT NULL,
  `responsavel` text DEFAULT NULL,
  `tags` text DEFAULT NULL,
  `prioridade` varchar(10) DEFAULT 'Médio',
  `status` varchar(20) DEFAULT 'Não iniciado',
  `reminder` datetime DEFAULT NULL,
  `reminder_triggered` tinyint(1) DEFAULT 0,
  `owner` varchar(100) DEFAULT NULL,
  `transferida_de` varchar(100) DEFAULT NULL,
  `transferida_em` text DEFAULT NULL,
  `created_at` date DEFAULT NULL,
  `created_time` text DEFAULT NULL,
  `created_full` text DEFAULT NULL,
  `last_movement_full` text DEFAULT NULL,
  `data_conclusao` datetime DEFAULT NULL,
  `data_arquivamento` datetime DEFAULT NULL,
  `data_pedido` date DEFAULT NULL,
  `pendencia_origem_id` int(11) DEFAULT NULL,
  `tipo_pendencia_original` varchar(20) DEFAULT NULL,
  `transferencia_confirmada` tinyint(1) DEFAULT 0,
  `data_recebimento` datetime DEFAULT NULL,
  `alarme_recorrente` varchar(5) DEFAULT NULL COMMENT 'Alarme diario recorrente no formato HH:MM (NULL = sem alarme)',
  `alarme_recorrente_ultimo` date DEFAULT NULL COMMENT 'Ultima data (YYYY-MM-DD) em que o alarme recorrente ja tocou'
) ENGINE=InnoDB DEFAULT CHARSET=latin1 COLLATE=latin1_general_ci;

CREATE TABLE `tarefas_arquivadas` (
  `id` int(11) NOT NULL,
  `tipo_tarefa` varchar(20) DEFAULT 'pessoal',
  `titulo` text DEFAULT NULL,
  `id_pedido` varchar(20) DEFAULT NULL,
  `nome_cliente` text DEFAULT NULL,
  `descricao` text DEFAULT NULL,
  `solicitante` text DEFAULT NULL,
  `responsavel` text DEFAULT NULL,
  `tags` text DEFAULT NULL,
  `prioridade` varchar(10) DEFAULT 'Médio',
  `status` varchar(20) DEFAULT 'Arquivado',
  `reminder` timestamp NULL DEFAULT NULL,
  `reminder_triggered` tinyint(1) DEFAULT 0,
  `owner` varchar(100) DEFAULT NULL,
  `transferida_de` varchar(100) DEFAULT NULL,
  `transferida_em` text DEFAULT NULL,
  `created_at` date DEFAULT NULL,
  `created_time` text DEFAULT NULL,
  `created_full` text DEFAULT NULL,
  `last_movement_full` text DEFAULT NULL,
  `data_conclusao` timestamp NULL DEFAULT NULL,
  `data_arquivamento` timestamp NULL DEFAULT NULL,
  `data_pedido` date DEFAULT NULL,
  `pendencia_origem_id` int(11) DEFAULT NULL,
  `tipo_pendencia_original` varchar(20) DEFAULT NULL,
  `transferencia_confirmada` tinyint(1) DEFAULT 0,
  `data_recebimento` timestamp NULL DEFAULT NULL,
  `arquivado_por` varchar(100) DEFAULT NULL,
  `data_arquivamento_full` text DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE `usuarios_sistema` (
  `id` int(11) NOT NULL,
  `nome` varchar(100) NOT NULL,
  `email` varchar(255) DEFAULT NULL,
  `senha_hash` varchar(255) NOT NULL,
  `role` varchar(20) DEFAULT 'user',
  `ativo` tinyint(1) DEFAULT 1,
  `created_at` timestamp NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NULL DEFAULT current_timestamp() ON UPDATE current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=latin1 COLLATE=latin1_general_ci;

CREATE TABLE `vendedores` (
  `id` int(11) NOT NULL,
  `nome` varchar(100) DEFAULT NULL,
  `criado_em` varchar(50) DEFAULT NULL,
  `ativo` tinyint(1) DEFAULT 1
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE `carregamento_log`
  ADD PRIMARY KEY (`id`),
  ADD KEY `idx_carreg_log_tarefa` (`tarefa_id`);

ALTER TABLE `carregamento_pedidos`
  ADD PRIMARY KEY (`tarefa_id`),
  ADD UNIQUE KEY `uk_carreg_token` (`token`),
  ADD KEY `idx_carreg_status` (`status`);

ALTER TABLE `cgp_manutencao`
  ADD PRIMARY KEY (`id`);

ALTER TABLE `cgp_mencoes`
  ADD PRIMARY KEY (`id`),
  ADD KEY `idx_para` (`para_usuario`,`lido_em`);

ALTER TABLE `cgp_notas_atualizacao`
  ADD PRIMARY KEY (`id`);

ALTER TABLE `cgp_notas_ciente`
  ADD PRIMARY KEY (`nota_id`,`usuario`);

ALTER TABLE `cgp_notificacoes`
  ADD PRIMARY KEY (`id`),
  ADD KEY `idx_lido_tipo` (`lido`,`tipo`);

ALTER TABLE `cgp_sync_versao`
  ADD PRIMARY KEY (`id`);

ALTER TABLE `configuracoes_sistema`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `chave` (`chave`),
  ADD UNIQUE KEY `idx_chave` (`chave`);

ALTER TABLE `config_menus`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `chave` (`chave`);

ALTER TABLE `consultores`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `nome` (`nome`);

ALTER TABLE `farol_cgp`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `unique_data_periodo` (`data`,`periodo`);

ALTER TABLE `farol_cgp_mensal`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `unique_mes` (`mes`);

ALTER TABLE `fechaduras`
  ADD PRIMARY KEY (`id`);

ALTER TABLE `feed_pendencias`
  ADD PRIMARY KEY (`id`),
  ADD KEY `idx_pendencia` (`pendencia_id`);

ALTER TABLE `feed_servicos`
  ADD PRIMARY KEY (`id`),
  ADD KEY `idx_servico_id` (`servico_id`),
  ADD KEY `idx_data_iso` (`data_iso`);

ALTER TABLE `feed_tarefas`
  ADD PRIMARY KEY (`id`),
  ADD KEY `idx_tarefa` (`tarefa_id`);

ALTER TABLE `gralha_msgs_enviadas`
  ADD PRIMARY KEY (`pedido_id`,`chave`);

ALTER TABLE `gralha_status_cache`
  ADD PRIMARY KEY (`numero`);

ALTER TABLE `gralha_sync_log`
  ADD PRIMARY KEY (`id`);

ALTER TABLE `historico_mensal_pendencias`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `unique_ano_mes_solicitante_tipo` (`ano`,`mes`,`solicitante`,`tipo_pendencia`),
  ADD KEY `idx_ano_mes` (`ano`,`mes`);

ALTER TABLE `historico_pendencias`
  ADD PRIMARY KEY (`id`),
  ADD KEY `idx_pendencia` (`pendencia_id`),
  ADD KEY `idx_usuario` (`usuario`(100));

ALTER TABLE `historico_servicos`
  ADD PRIMARY KEY (`id`),
  ADD KEY `idx_servico_id` (`servico_id`),
  ADD KEY `idx_data_iso` (`data_iso`);

ALTER TABLE `historico_tarefas`
  ADD PRIMARY KEY (`id`),
  ADD KEY `idx_tarefa` (`tarefa_id`);

ALTER TABLE `hub_feed`
  ADD PRIMARY KEY (`id`),
  ADD KEY `idx_sug` (`sugestao_id`);

ALTER TABLE `hub_historico`
  ADD PRIMARY KEY (`id`),
  ADD KEY `idx_sug` (`sugestao_id`);

ALTER TABLE `hub_sugestoes`
  ADD PRIMARY KEY (`id`),
  ADD KEY `idx_status` (`status`),
  ADD KEY `idx_prioridade` (`prioridade`),
  ADD KEY `idx_ativo` (`ativo`);

ALTER TABLE `lista_nomes`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `nome` (`nome`);

ALTER TABLE `lista_terceiros`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `nome` (`nome`),
  ADD KEY `idx_nome` (`nome`),
  ADD KEY `idx_ativo` (`ativo`);

ALTER TABLE `mapaproducao_caixilhos`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `uniq_nome` (`nome`);

ALTER TABLE `mapaproducao_conferencias`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `uniq_numero` (`numero_pedido`);

ALTER TABLE `mapaproducao_fechaduras`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `uniq_nome` (`nome`);

ALTER TABLE `mapaproducao_maquinas`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `uniq_nome` (`nome`);

ALTER TABLE `mapaproducao_ordens`
  ADD PRIMARY KEY (`id`),
  ADD KEY `idx_numero` (`numero_pedido`);

ALTER TABLE `mapaproducao_servicos`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `uniq_nome` (`nome`);

ALTER TABLE `mapaproducao_vendedores`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `uniq_nome` (`nome`);

ALTER TABLE `marcenaria_aparelhos`
  ADD PRIMARY KEY (`aparelho_id`),
  ADD KEY `idx_apar_ultimo` (`ultimo_acesso`);

ALTER TABLE `marcenaria_config`
  ADD PRIMARY KEY (`chave`);

ALTER TABLE `marcenaria_solicitacoes`
  ADD PRIMARY KEY (`id`),
  ADD KEY `idx_sol_status` (`status`),
  ADD KEY `idx_sol_producao` (`producao_id`);

ALTER TABLE `monitoramento_eventos`
  ADD PRIMARY KEY (`id`),
  ADD KEY `idx_usuario` (`usuario_nome`),
  ADD KEY `idx_tipo` (`tipo_evento`),
  ADD KEY `idx_criado` (`criado_em`);

ALTER TABLE `monitoramento_presenca`
  ADD PRIMARY KEY (`usuario_nome`);

ALTER TABLE `pedidos`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `numero_pedido` (`numero_pedido`),
  ADD KEY `idx_status` (`status`),
  ADD KEY `idx_ativo` (`ativo`),
  ADD KEY `idx_token` (`token_rastreio`);

ALTER TABLE `pedidos_acesso_tokens`
  ADD PRIMARY KEY (`token`);

ALTER TABLE `pedidos_alarmes`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `uk_alarme` (`tarefa_id`,`usuario`,`tipo`),
  ADD KEY `k_usuario` (`usuario`);

ALTER TABLE `pedidos_atualizacoes`
  ADD PRIMARY KEY (`id`),
  ADD KEY `idx_pedido` (`pedido_id`);

ALTER TABLE `pedidos_filas`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `uk_chave` (`chave`);

ALTER TABLE `pedidos_filas_estado`
  ADD PRIMARY KEY (`tarefa_id`),
  ADD KEY `idx_atualizado` (`atualizado_em`),
  ADD KEY `idx_fila` (`fila_chave`);

ALTER TABLE `pedidos_filas_migracoes`
  ADD PRIMARY KEY (`chave`);

ALTER TABLE `pedidos_filas_permissoes`
  ADD PRIMARY KEY (`usuario`,`fila_chave`);

ALTER TABLE `pedidos_filas_retorno`
  ADD PRIMARY KEY (`pendencia_id`);

ALTER TABLE `pedidos_grupos`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `uk_grupo_chave` (`chave`);

ALTER TABLE `pedidos_grupos_filas`
  ADD PRIMARY KEY (`grupo_chave`,`fila_chave`);

ALTER TABLE `pedidos_grupos_membros`
  ADD PRIMARY KEY (`usuario`,`grupo_chave`);

ALTER TABLE `pedidos_historico`
  ADD PRIMARY KEY (`id`),
  ADD KEY `idx_pedido` (`pedido_id`);

ALTER TABLE `pedidos_instalacao`
  ADD PRIMARY KEY (`tarefa_id`),
  ADD KEY `idx_inst_atualizado` (`atualizado_em`);

ALTER TABLE `pedidos_itens`
  ADD PRIMARY KEY (`tarefa_id`);

ALTER TABLE `pedidos_mensagens`
  ADD PRIMARY KEY (`id`),
  ADD KEY `idx_pedido` (`pedido_id`);

ALTER TABLE `pendencias`
  ADD PRIMARY KEY (`id`),
  ADD KEY `idx_status` (`status`),
  ADD KEY `idx_ativo` (`ativo`),
  ADD KEY `idx_pendencias_data_pedido` (`data_pedido`),
  ADD KEY `idx_pendencias_data_pedido_original` (`data_pedido_original`);

ALTER TABLE `permissoes_usuarios`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `unique_usuario_modulo` (`usuario_id`,`modulo`),
  ADD KEY `idx_usuario` (`usuario_id`);

ALTER TABLE `producao`
  ADD PRIMARY KEY (`id`),
  ADD KEY `idx_data_producao` (`data_producao`),
  ADD KEY `idx_id_pedido` (`id_pedido`),
  ADD KEY `idx_cliente` (`cliente`),
  ADD KEY `idx_status` (`status`),
  ADD KEY `idx_token_expedicao` (`token_expedicao`);

ALTER TABLE `producao_manual`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `uk_ano_mes` (`ano`,`mes`),
  ADD KEY `idx_ano_mes` (`ano`,`mes`);

ALTER TABLE `sac_chamados`
  ADD PRIMARY KEY (`id`),
  ADD KEY `idx_pedido` (`pedido`),
  ADD KEY `idx_cliente` (`cliente`(100)),
  ADD KEY `idx_status` (`status`),
  ADD KEY `idx_setor` (`setor`),
  ADD KEY `idx_tipo_erro` (`tipo_erro`),
  ADD KEY `idx_prioridade` (`prioridade`),
  ADD KEY `idx_alarme` (`alarme`);

ALTER TABLE `sac_feed`
  ADD PRIMARY KEY (`id`),
  ADD KEY `idx_chamado_id` (`chamado_id`);

ALTER TABLE `sac_historico`
  ADD PRIMARY KEY (`id`),
  ADD KEY `idx_chamado_id` (`chamado_id`);

ALTER TABLE `sensio_fretes`
  ADD PRIMARY KEY (`codigo`),
  ADD KEY `idx_consultado` (`consultado_em`);

ALTER TABLE `sensio_sessao`
  ADD PRIMARY KEY (`id`);

ALTER TABLE `servicos_terceiros`
  ADD PRIMARY KEY (`id`),
  ADD KEY `idx_data_solicitacao` (`data_solicitacao`),
  ADD KEY `idx_terceiro` (`terceiro`),
  ADD KEY `idx_status` (`status`),
  ADD KEY `idx_arquivado` (`arquivado`),
  ADD KEY `idx_id_pedido` (`id_pedido`);

ALTER TABLE `tarefas`
  ADD PRIMARY KEY (`id`),
  ADD KEY `idx_owner` (`owner`),
  ADD KEY `idx_status` (`status`),
  ADD KEY `idx_data_pedido` (`data_pedido`),
  ADD KEY `idx_reminder` (`reminder`);

ALTER TABLE `tarefas_arquivadas`
  ADD PRIMARY KEY (`id`),
  ADD KEY `idx_owner` (`owner`),
  ADD KEY `idx_status` (`status`),
  ADD KEY `idx_data_arquivamento` (`data_arquivamento`);

ALTER TABLE `usuarios_sistema`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `nome` (`nome`),
  ADD KEY `idx_nome` (`nome`),
  ADD KEY `idx_ativo` (`ativo`);

ALTER TABLE `vendedores`
  ADD PRIMARY KEY (`id`);

ALTER TABLE `carregamento_log`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT;

ALTER TABLE `cgp_mencoes`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT;

ALTER TABLE `cgp_notas_atualizacao`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT;

ALTER TABLE `cgp_notificacoes`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT;

ALTER TABLE `configuracoes_sistema`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT;

ALTER TABLE `config_menus`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT;

ALTER TABLE `consultores`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT;

ALTER TABLE `farol_cgp`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT;

ALTER TABLE `farol_cgp_mensal`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT;

ALTER TABLE `fechaduras`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT;

ALTER TABLE `feed_pendencias`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT;

ALTER TABLE `feed_servicos`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT;

ALTER TABLE `feed_tarefas`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT;

ALTER TABLE `gralha_sync_log`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT;

ALTER TABLE `historico_mensal_pendencias`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT;

ALTER TABLE `historico_pendencias`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT;

ALTER TABLE `historico_servicos`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT;

ALTER TABLE `historico_tarefas`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT;

ALTER TABLE `hub_feed`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT;

ALTER TABLE `hub_historico`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT;

ALTER TABLE `lista_nomes`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT;

ALTER TABLE `lista_terceiros`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT;

ALTER TABLE `mapaproducao_caixilhos`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT;

ALTER TABLE `mapaproducao_conferencias`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT;

ALTER TABLE `mapaproducao_fechaduras`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT;

ALTER TABLE `mapaproducao_maquinas`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT;

ALTER TABLE `mapaproducao_ordens`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT;

ALTER TABLE `mapaproducao_servicos`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT;

ALTER TABLE `mapaproducao_vendedores`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT;

ALTER TABLE `marcenaria_solicitacoes`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT;

ALTER TABLE `monitoramento_eventos`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT;

ALTER TABLE `pedidos`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT;

ALTER TABLE `pedidos_alarmes`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT;

ALTER TABLE `pedidos_atualizacoes`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT;

ALTER TABLE `pedidos_filas`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT;

ALTER TABLE `pedidos_grupos`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT;

ALTER TABLE `pedidos_historico`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT;

ALTER TABLE `pedidos_mensagens`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT;

ALTER TABLE `pendencias`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT;

ALTER TABLE `permissoes_usuarios`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT;

ALTER TABLE `producao`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT;

ALTER TABLE `producao_manual`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT;

ALTER TABLE `sac_feed`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT;

ALTER TABLE `sac_historico`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT;

ALTER TABLE `servicos_terceiros`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT;

ALTER TABLE `tarefas`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT;

ALTER TABLE `tarefas_arquivadas`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT;

ALTER TABLE `usuarios_sistema`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT;

ALTER TABLE `vendedores`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT;

ALTER TABLE `feed_pendencias`
  ADD CONSTRAINT `feed_pendencias_ibfk_1` FOREIGN KEY (`pendencia_id`) REFERENCES `pendencias` (`id`) ON DELETE CASCADE;

ALTER TABLE `feed_servicos`
  ADD CONSTRAINT `feed_servicos_ibfk_1` FOREIGN KEY (`servico_id`) REFERENCES `servicos_terceiros` (`id`) ON DELETE CASCADE;

ALTER TABLE `feed_tarefas`
  ADD CONSTRAINT `feed_tarefas_ibfk_1` FOREIGN KEY (`tarefa_id`) REFERENCES `tarefas` (`id`) ON DELETE CASCADE;

ALTER TABLE `historico_servicos`
  ADD CONSTRAINT `historico_servicos_ibfk_1` FOREIGN KEY (`servico_id`) REFERENCES `servicos_terceiros` (`id`) ON DELETE CASCADE;

ALTER TABLE `historico_tarefas`
  ADD CONSTRAINT `historico_tarefas_ibfk_1` FOREIGN KEY (`tarefa_id`) REFERENCES `tarefas` (`id`) ON DELETE CASCADE;

ALTER TABLE `permissoes_usuarios`
  ADD CONSTRAINT `permissoes_usuarios_ibfk_1` FOREIGN KEY (`usuario_id`) REFERENCES `usuarios_sistema` (`id`) ON DELETE CASCADE;

ALTER TABLE `sac_feed`
  ADD CONSTRAINT `fk_sac_feed_chamado` FOREIGN KEY (`chamado_id`) REFERENCES `sac_chamados` (`id`) ON DELETE CASCADE;

ALTER TABLE `sac_historico`
  ADD CONSTRAINT `fk_sac_historico_chamado` FOREIGN KEY (`chamado_id`) REFERENCES `sac_chamados` (`id`) ON DELETE CASCADE;

SET FOREIGN_KEY_CHECKS = 1;
