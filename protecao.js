// ============================================================
// 🛡️ PROTEÇÃO DE CONSOLE E CLIQUE DIREITO
// ============================================================

(function() {
    // Verifica se o usuário é ADMIN
    const EH_ADMIN = sessionStorage.getItem('USUARIO_ROLE') === 'admin' || 
                     sessionStorage.getItem('USUARIO_ATUAL') === 'ADMIN';

    // Se for ADMIN, libera tudo
    if (EH_ADMIN) return;

    // Bloqueia clique direito
    document.addEventListener('contextmenu', function(e) {
        e.preventDefault();
        alert('🔒 Acesso restrito a administradores.');
        return false;
    });

    // Bloqueia teclas de atalho (F12, Ctrl+Shift+I, Ctrl+Shift+J, Ctrl+U, Ctrl+Shift+C)
    document.addEventListener('keydown', function(e) {
        const key = e.key;
        const ctrl = e.ctrlKey;
        const shift = e.shiftKey;

        // F12
        if (key === 'F12') {
            e.preventDefault();
            alert('🔒 Acesso restrito a administradores.');
            return false;
        }

        // Ctrl+Shift+I (Inspecionar)
        if (ctrl && shift && (key === 'I' || key === 'i')) {
            e.preventDefault();
            alert('🔒 Acesso restrito a administradores.');
            return false;
        }

        // Ctrl+Shift+J (Console)
        if (ctrl && shift && (key === 'J' || key === 'j')) {
            e.preventDefault();
            alert('🔒 Acesso restrito a administradores.');
            return false;
        }

        // Ctrl+U (Ver código fonte)
        if (ctrl && (key === 'U' || key === 'u')) {
            e.preventDefault();
            alert('🔒 Acesso restrito a administradores.');
            return false;
        }

        // Ctrl+Shift+C (Inspecionar elemento)
        if (ctrl && shift && (key === 'C' || key === 'c')) {
            e.preventDefault();
            alert('🔒 Acesso restrito a administradores.');
            return false;
        }
    });

    // Bloqueia F12 também no keyup (camada extra)
    document.addEventListener('keyup', function(e) {
        if (e.key === 'F12') {
            e.preventDefault();
            alert('🔒 Acesso restrito a administradores.');
            return false;
        }
    });

    // (Opcional) Bloqueia o menu de contexto via tecla (Shift+F10)
    document.addEventListener('keydown', function(e) {
        if (e.shiftKey && e.key === 'F10') {
            e.preventDefault();
            alert('🔒 Acesso restrito a administradores.');
            return false;
        }
    });

    console.log('🛡️ Proteção ativada (Admin não bloqueado).');
})();