(() => {
    const sidebar = document.querySelector('#portal-nav');
    const mobile = matchMedia('(max-width: 768px)');
    const toggle = document.querySelector('.mobile-menu-toggle');
    const close = sidebar.querySelector('.close-nav');
    const main = document.querySelector('.main-content');
    const shade = document.createElement('div');
    shade.className = 'nav-shade';
    document.body.append(shade);
    function drawer(open) {
        sidebar.classList.toggle('active', open);
        sidebar.inert = mobile.matches && !open;
        main.inert = open;
        shade.hidden = !open;
        toggle.setAttribute('aria-expanded', String(open));
        if (open) close.focus();
    }
    function dismiss() {
        drawer(false);
        toggle.focus();
    }
    drawer(false);
    mobile.addEventListener('change', () => drawer(false));
    toggle.onclick = () => drawer(true);
    shade.onclick = close.onclick = dismiss;

    const dialog = document.createElement('dialog');
    dialog.className = 'quick-dialog';
    dialog.setAttribute('aria-label', 'Go to page');
    dialog.innerHTML = '<form method="dialog"><input type="search" placeholder="Find a page…" aria-label="Find a page"><button class="btn">Close</button></form><nav></nav><p hidden>No matching pages</p>';
    document.body.append(dialog);
    const input = dialog.querySelector('input');
    const options = [...sidebar.querySelectorAll('a[href]')].map(link => {
        const item = document.createElement('a');
        item.textContent = link.querySelector('span:not(.icon)')?.textContent || link.textContent.trim();
        item.href = link.href;
        dialog.querySelector('nav').append(item);
        return item;
    });
    function filter() {
        for (const link of options) {
            link.hidden = !link.textContent.toLowerCase().includes(input.value.trim().toLowerCase());
        }
        dialog.querySelector('p').hidden = options.some(item => !item.hidden);
    }
    function openSearch() {
        if (mobile.matches) dismiss();
        input.value = '';
        filter();
        dialog.showModal();
        input.focus();
    }
    sidebar.querySelector('.quick-open').onclick = openSearch;
    input.oninput = filter;
    input.onkeydown = event => {
        if (event.key === 'Escape') {
            event.preventDefault();
            dialog.close();
        }
        if (event.key === 'Enter') {
            event.preventDefault();
            options.find(item => !item.hidden)?.click();
        }
    };
    document.addEventListener('keydown', event => {
        if (event.key === 'Escape' && !dialog.open && sidebar.classList.contains('active')) dismiss();
        if ((event.ctrlKey || event.metaKey) && event.key.toLowerCase() === 'k' &&
            !event.target.closest('input,textarea,[contenteditable]')) {
            event.preventDefault();
            openSearch();
        }
    });
})();