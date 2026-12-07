# Controle CGP

Sistema web de controle de pedidos, produção, expedição, tarefas e pendências.
Feito com HTML, JavaScript, PHP e MySQL.

> **Atenção, leia antes de usar**
>
> - **Segurança:** a API exige login (veja "Segurança" abaixo). Em um servidor de teste foram conferidos o bloqueio de acesso, o login, a abertura das telas principais e a criação de pedido e tarefa; **as demais funções não foram testadas**.

## Requisitos

- Apache com PHP e `pdo_mysql`. No PHP 8.5 ou superior, desligue `display_errors`, senão avisos de código antigo corrompem as respostas
- MySQL ou MariaDB

## Instalação

1. Copie os arquivos para uma pasta do servidor.
2. Copie `api/config.exemplo.php` para `api/config.php` e preencha o banco e o `CGP_TOKEN_SECRET` (32 caracteres aleatórios ou mais).
3. Importe `db/estrutura.sql` em um banco vazio (cria as tabelas, sem dados).
4. Crie o primeiro usuário (troque a senha antes de executar). Ela é convertida para um formato mais seguro no primeiro login:

   ```sql
   INSERT INTO usuarios_sistema (nome, senha_hash, role, ativo)
   VALUES ('ADMIN', MD5('ESCOLHA-UMA-SENHA'), 'admin', 1);
   ```

5. Abra `login.html`.

## O que ajustar

| O quê | Onde |
|---|---|
| Logotipos | `logo_empresa.png`, `LETREIRO_04.png` |
| Endereço público (`SEU-DOMINIO`) | `api/api_pedidos.php`, `api/api_hub_sugestoes.php`, `api/carregamento.php` |
| Supabase (compras, fechaduras, produtividade) | `controle_compras.html`, `controle_fechaduras.html`, `produtividade.html` |
| Senha mestre do menu (`SENHA_MESTRE`) | `index.html` |
| Integrações externas (opcionais) | `sistema-externo.example`, `ENDERECO-DA-API-SENSIO` |

## Segurança

- Toda rota da API exige login (`api/auth.php`). O nome e o perfil do usuário vêm do token, não do navegador.
- Gerenciar usuários e ver o monitoramento exige perfil de administrador.
- Abertos sem conta, por serem links enviados a terceiros: rastreio do cliente, aprovação de sugestão, expedição e carregamento (token no link) e a tela da marcenaria (concluir exige o QR).
- A **lista da tela da marcenaria** (pedidos em produção, com nome de cliente) é visível a quem tiver o endereço.
- Após 10 senhas erradas, o IP espera 15 minutos.
- Use sempre HTTPS.

### Limitações conhecidas

- As permissões por menu valem na tela, mas não na API: quem está logado alcança as demais funções.
- O token vale 12 horas, mesmo que o usuário seja desativado nesse intervalo.
- Senhas criadas pelo painel são gravadas em MD5 até o primeiro login.
- As chaves do Supabase, se configuradas, ficam visíveis no navegador: ative o RLS no Supabase.
- Pela tela pública da marcenaria, concluir um pedido não avança o rastreio automaticamente.

## Licença

MIT. Veja o arquivo [LICENSE](LICENSE).
