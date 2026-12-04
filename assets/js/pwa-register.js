// public/js/pwa-register.js

const isAuthOrAdminPage =
    window.location.pathname.startsWith('/login') ||
    window.location.pathname.startsWith('/logout') ||
    window.location.pathname.startsWith('/register') ||
    window.location.pathname.startsWith('/reset-password') ||
    window.location.pathname.startsWith('/admin');

if (!isAuthOrAdminPage && 'serviceWorker' in navigator) {
    window.addEventListener('load', () => {
        navigator.serviceWorker.register('/sw.js')
            .then((registration) => {
                console.log('MyDigitrans PWA : Moteur local ServiceWorker activé avec succès !');
            })
            .catch((error) => {
                console.error('MyDigitrans PWA : Échec de l’enrôlement du ServiceWorker :', error);
            });
    });
}
