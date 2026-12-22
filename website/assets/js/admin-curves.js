(() => {
    const rail = document.getElementById('mainSidebar');
    const main = document.querySelector('main.main');
    if (!rail || !main) return;
    const mobile = matchMedia('(max-width:1024px)');
    const size = document.getElementById('railSize');
    const menu = document.getElementById('sidebarToggle');
    const more = document.querySelector('.owner-dock button');
    const overlay = document.getElementById('sidebarOverlay');
    const links = rail.querySelectorAll('.nav a');
    const groups = {'dashboard.php':'Overview','resident-billing-setup.php':'Property & billing','manage-reminders.php':'Money & reports','manage-announcements.php':'Support'};
    for (const link of links) {
        const title = groups[link.getAttribute('href')];
        if (title) {
            const label = document.createElement('small');
            label.textContent = title;
            link.before(label);
        }
        link.title = Array.from(link.childNodes).filter(n => n.nodeType === Node.TEXT_NODE).map(n => n.textContent.trim()).join(' ').trim() || link.textContent.trim();
        link.setAttribute('aria-label',link.title);
        if (link.classList.contains('active')) link.setAttribute('aria-current','page');
    }
    for (const link of document.querySelectorAll('.owner-dock a')) {
        if (link.pathname === location.pathname) link.setAttribute('aria-current','page');
    }
    let opener;
    function sync() {
        const open = rail.classList.contains('open') && mobile.matches;
        const mini = !mobile.matches && localStorage.getItem('ownerRail') === 'mini';
        document.body.classList.toggle('rail-mini',mini);
        rail.inert = mobile.matches && !open;
        main.inert = open;
        for (const control of [menu,more]) control.setAttribute('aria-expanded',String(open));
        size.setAttribute('aria-label',mobile.matches ? 'Close navigation' : mini ? 'Expand navigation' : 'Collapse navigation');
        if (open) size.focus();
        else if (opener) { opener.focus(); opener = null; }
    }
    menu.addEventListener('click',() => {opener = document.activeElement;sync()});
    more.onclick = () => menu.click();
    overlay.addEventListener('click',sync);
    size.onclick = () => {
        if (mobile.matches) return overlay.click();
        localStorage.setItem('ownerRail',document.body.classList.contains('rail-mini') ? 'full' : 'mini');
        sync();
    };
    mobile.addEventListener('change',() => {overlay.click();sync()});
    document.addEventListener('DOMContentLoaded',sync);
    const active = rail.querySelector('a.active');
    const heading = main.querySelector('h1');
    const hero = main.querySelector('.welcome-header,.page-header-container,.pv-page-header-banner,.owner-banner,.welcome') ||
        heading?.closest('.main > div:has(.page-title)') || heading;
    if (hero && !hero.closest('table,dialog,form,.modal')) {
        hero.classList.add('owner-hero');
        const title = hero.querySelector('h1,h2') || hero;
        const crumb = document.createElement('span');
        crumb.className = 'owner-crumb';
        const icon = document.createElement('i');
        icon.className = active?.querySelector('i')?.className || 'bx bx-buildings';
        crumb.append(icon,'Landlord › '+(active?.title || document.title.split('|')[0]));
        if (title === hero) title.prepend(crumb);
        else title.before(crumb);
    }
    for (const [selector,label] of [['#themeToggle','Toggle colour theme'],['.notif-btn-wrapper','Notifications'],['.admin-profile-dropdown','Account menu'],['#sidebarToggle','Open navigation']]) {
        const control = document.querySelector(selector);
        if (!control) continue;
        control.tabIndex = 0;
        control.setAttribute('role','button');
        control.setAttribute('aria-label',label);
        control.addEventListener('keydown',e => {
            if (e.target === control && ['Enter',' '].includes(e.key)) {e.preventDefault();control.click()}
        });
    }
    document.addEventListener('keydown',e => {
        if (e.key === 'Escape' && rail.classList.contains('open')) overlay.click();
        const search = document.getElementById('globalSearch');
        if ((e.ctrlKey || e.metaKey) && e.key.toLowerCase() === 'k' && search?.offsetWidth) {
            e.preventDefault();search.focus();
        }
    });
    const search = document.getElementById('globalSearch');
    const hint = search?.placeholder;
    const cards = matchMedia('(max-width:768px)');
    const tables = main.querySelectorAll('table');
    const resize = () => {
        if (search) search.placeholder = cards.matches ? 'Search' : hint;
        for (const table of tables) {
            const style = getComputedStyle(table);
            table.parentElement.classList.toggle('owner-cards',style.display === 'block' || style.display === 'grid');
        }
    };
    for (const table of tables) {
        const parent = table.parentElement;
        if (parent.matches('.table-responsive,.table-wrapper,.table-container') || parent.children.length === 1) {
            parent.classList.add('owner-scroll');
        } else {
            const scroll = document.createElement('div');
            scroll.className = 'owner-scroll';
            table.before(scroll);
            scroll.append(table);
        }
        table.parentElement.tabIndex = 0;
    }
    resize();
    cards.addEventListener('change',resize);
})();
