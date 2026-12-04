(() => {
    const registrationRoutes = ['/register', '/sign-up', '/signup'];
    const isKnowledge = (route) => route === '/knowledge' || route.startsWith('/knowledge/');
    const redirectRemovedRoutes = () => {
        const route = location.hash.slice(1).split(/[?#]/, 1)[0].replace(/\/+$/, '').toLowerCase();
        if (registrationRoutes.includes(route)) {
            location.replace('/account');
        } else if (isKnowledge(route)) {
            location.replace('/account?section=notices');
        }
    };

    redirectRemovedRoutes();
    window.addEventListener('hashchange', redirectRemovedRoutes);

    // The distributed theme owns this markup. Keep its original login and recovery routes.
    const hideRemovedLinks = () => {
        for (const link of document.querySelectorAll('a[href]')) {
            const url = new URL(link.href, location.href);
            const route = (url.hash.slice(1).split(/[?#]/, 1)[0] || url.pathname).replace(/\/+$/, '').toLowerCase();
            const bundledButton = link.getAttribute('href')?.startsWith('javascript:')
                && /^(注册|注册账号|註冊|註冊帳號|register|sign up|create account)$/i.test(link.textContent.trim());
            if ((url.origin === location.origin && (registrationRoutes.includes(route) || isKnowledge(route))) || bundledButton) {
                link.hidden = true;
                link.setAttribute('data-vasmax-removed-link', '');
                link.setAttribute('tabindex', '-1');
            }
        }
    };
    document.addEventListener('DOMContentLoaded', () => {
        hideRemovedLinks();
        new MutationObserver(hideRemovedLinks).observe(document.body, { subtree: true, childList: true, attributes: true, attributeFilter: ['href'] });
    }, { once: true });
})();
