const menu = document.querySelector('.site-toggle');
const links = document.querySelector('.site-nav .nav-links');
function showMenu(open) {
    links.classList.toggle('open', open);
    menu.setAttribute('aria-expanded', String(open));
    menu.textContent = open ? 'Close' : 'Menu';
}
menu.addEventListener('click', () => showMenu(!links.classList.contains('open')));
document.addEventListener('click', event => {
    if (!event.target.closest('.site-nav')) showMenu(false);
});
document.addEventListener('keydown', event => {
    if (event.key === 'Escape' && links.classList.contains('open')) {
        showMenu(false);
        menu.focus();
    }
});
for (const link of links.querySelectorAll('a')) {
    if (link.pathname === location.pathname) link.setAttribute('aria-current','page');
}
document.querySelector('#support-draft')?.addEventListener('submit', event => {
    event.preventDefault();
    const data = new FormData(event.currentTarget);
    const body = data.get('message') + '\n\n' + data.get('sender') + '\n' + data.get('email');
    location.href = 'mailto:support@vibeecodex.com?subject=' + encodeURIComponent(data.get('subject')) + '&body=' + encodeURIComponent(body);
});