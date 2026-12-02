(() => {
    const redirectRegistration = () => {
        const route = location.hash.slice(1).split(/[?#]/, 1)[0].replace(/\/+$/, '').toLowerCase();
        if (route === '/register' || route === '/sign-up' || route === '/signup') {
            location.replace('/account');
        }
    };

    redirectRegistration();
    window.addEventListener('hashchange', redirectRegistration);

    // The distributed theme owns this markup. Keep its original login and recovery routes.
    const removeRegistrationLinks = () => {
        for (const link of document.querySelectorAll('a[href]')) {
            const url = new URL(link.href, location.href);
            const route = (url.hash.slice(1).split(/[?#]/, 1)[0] || url.pathname).replace(/\/+$/, '').toLowerCase();
            const registration = ['/register', '/sign-up', '/signup'].includes(route);
            const bundledButton = link.getAttribute('href')?.startsWith('javascript:')
                && /^(注册|注册账号|註冊|註冊帳號|register|sign up|create account)$/i.test(link.textContent.trim());
            if ((url.origin === location.origin && registration) || bundledButton) {
                link.hidden = true;
                link.setAttribute('tabindex', '-1');
            }
        }
    };
    document.addEventListener('DOMContentLoaded', () => {
        removeRegistrationLinks();
        new MutationObserver(removeRegistrationLinks).observe(document.body, { subtree: true, childList: true, attributes: true, attributeFilter: ['href'] });
    }, { once: true });
})();
