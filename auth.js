// Envia o login em toda chamada para a API deste sistema e volta ao login se a sessão acabar.
(function () {
    'use strict';
    if (window.__cgpAuth || !window.fetch) return;
    window.__cgpAuth = true;

    var original = window.fetch.bind(window);
    var pagina = (location.pathname.split('/').pop() || '').toLowerCase();
    // Telas abertas por link/QR, sem conta: nunca redirecionam.
    var publicas = ['login.html', 'rastreio_publico.html', 'expedicao.html', 'carregamento.html', 'marcenaria.html'];

    function token() {
        try { return sessionStorage.getItem('CGP_TOKEN') || ''; } catch (e) { return ''; }
    }

    function sair() {
        try {
            ['CGP_TOKEN', 'USUARIO_LOGADO', 'USUARIO_ATUAL', 'USUARIO_ROLE', 'USUARIO_ID', 'USUARIO_EMAIL']
                .forEach(function (k) { sessionStorage.removeItem(k); });
        } catch (e) {}
        var alvo = new URL('login.html', location.href).href;
        try { window.top.location.href = alvo; } catch (e) { location.href = alvo; }
    }

    window.fetch = function (entrada, opcoes) {
        var url;
        try { url = new URL(typeof entrada === 'string' || entrada instanceof URL ? entrada : entrada.url, location.href); }
        catch (e) { return original(entrada, opcoes); }

        // O token só vai para a pasta api/ DESTE site; nunca para outros endereços.
        var base = new URL('api/', location.href);
        if (url.origin !== base.origin || url.pathname.indexOf(base.pathname) !== 0) return original(entrada, opcoes);

        var novas = Object.assign({}, opcoes);
        var cab = new Headers(novas.headers || (entrada && entrada.headers) || {});
        var atual = (cab.get('Authorization') || '').replace(/^Bearer\s*/i, '').trim();
        if (!atual) {
            if (token()) cab.set('Authorization', 'Bearer ' + token());
            else cab.delete('Authorization');
        }
        novas.headers = cab;

        return original(entrada, novas).then(function (resposta) {
            if (resposta.status === 401 && publicas.indexOf(pagina) === -1) sair();
            return resposta;
        });
    };
})();
