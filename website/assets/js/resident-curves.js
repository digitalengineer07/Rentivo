(() => {
'use strict';
const $ = (selector, root = document) => root.querySelector(selector);
const all = (selector, root = document) => Array.from(root.querySelectorAll(selector));
function el(tag, cls, text) {
    const node = document.createElement(tag);
    if (cls) node.className = cls;
    if (text != null) node.textContent = text;
    return node;
}
function button(label, action, cls = '') {
    const node = el('button', cls, label);
    node.type = 'button';
    node.addEventListener('click', action);
    return node;
}
function link(label, href) {
    const node = el('a', '', label);
    node.href = href;
    return node;
}
function activate(node, label) {
    if (!node || node.matches('a,button,input,select,textarea')) return;
    node.tabIndex = 0;
    node.setAttribute('role', 'button');
    if (label) node.setAttribute('aria-label', label);
    node.addEventListener('keydown', event => {
        if (event.target === node && ['Enter',' '].includes(event.key)) {
            event.preventDefault();
            node.click();
        }
    });
}
function dialog(title, detail = false) {
    const box = el('dialog', 'rc-dialog' + (detail ? ' rc-detail' : ''));
    box.setAttribute('aria-label', title);
    const close = button('×', () => box.close(), 'rc-close');
    close.setAttribute('aria-label', 'Close');
    box.append(close, el('h2','',title));
    box.onclick = event => {
        const b = box.getBoundingClientRect();
        if (event.target === box && (event.clientX < b.left || event.clientX > b.right || event.clientY < b.top || event.clientY > b.bottom)) box.close();
    };
    box.onclose = () => box.remove();
    document.body.append(box);
    return box;
}
function toast(text) {
    const pill = el('div','rc-toast',text);
    pill.setAttribute('role','status');
    document.body.append(pill);
    setTimeout(() => pill.remove(), 3500);
}
const side = $('aside.sidebar');
const active = $('.sidebar .nav-item.active');
const pageName = active?.querySelector('span')?.textContent || document.title.split('|')[0];
const icon = $('i',active || side || document)?.className || 'bx bx-home';
function palette() {
    if ($('dialog[open]')) return;
    const box = dialog('Search MalikSync');
    const input = el('input');
    input.placeholder = 'Search pages and actions';
    input.setAttribute('aria-label',input.placeholder);
    const results = el('nav');
    box.append(input,results);
    const choices = all('.nav-menu a',side).map(a => [$('span',a).textContent,a.href]);
    choices.push(['Pay dues','my-bills.php'],['Ask your landlord','queries.php']);
    input.oninput = () => {
        results.replaceChildren();
        choices.filter(([name]) => name.toLowerCase().includes(input.value.trim().toLowerCase()))
            .forEach(([name,url]) => results.append(link(name,url)));
        if (!results.children.length) results.append('No matches. Try “bills” or “profile”.');
    };
    box.onkeydown = e => {
        const entries = all('a',results);
        if (e.key === 'Enter' && e.target === input) entries[0]?.click();
        if (entries.length && ['ArrowDown','ArrowUp'].includes(e.key)) {
            e.preventDefault();
            const i = entries.indexOf(e.target);
            entries[i < 0 ? (e.key === 'ArrowDown' ? 0 : entries.length-1) :
                (i + (e.key === 'ArrowDown' ? 1 : -1) + entries.length) % entries.length].focus();
        }
    };
    input.oninput();
    box.showModal();
    input.focus();
}
if (side) {
    const mobile = matchMedia('(max-width:860px)');
    const collapse = $('.rc-collapse',side);
    const syncMenu = () => {
        collapse.setAttribute('aria-label',mobile.matches ? 'Close menu' : document.body.classList.contains('rc-mini') ? 'Expand menu' : 'Collapse menu');
        if (!mobile.matches) window.closeMobileSidebar?.();
    };
    document.body.classList.toggle('rc-mini',localStorage.getItem('residentRail') === 'mini');
    collapse.onclick = () => {
        if (mobile.matches) return window.closeMobileSidebar?.();
        localStorage.setItem('residentRail',document.body.classList.toggle('rc-mini') ? 'mini' : 'full');
        syncMenu();
    };
    syncMenu();
    mobile.addEventListener('change',syncMenu);
    all('.nav-item',side).forEach(a => a.setAttribute('aria-label',$('span',a).textContent));
    active?.setAttribute('aria-current','page');
    const bar = el('nav','rc-bar');
    bar.setAttribute('aria-label','Quick navigation');
    for (const [name,glyph,url] of [['Home','home','dashboard'],['Bills','receipt','my-bills'],['Pay','wallet','my-payments'],['Queries','message-dots','queries'],['More','menu']]) {
        const item = url ? link(name,url+'.php') : button(name,e => {window.openMobileSidebar?.(e);collapse.focus()});
        item.prepend(el('i','bx bx-'+glyph));
        if (active && item.href === active.href) item.setAttribute('aria-current','page');
        bar.append(item);
    }
    document.body.append(bar);
    document.addEventListener('keydown',e => {
        if ((e.ctrlKey || e.metaKey) && e.key.toLowerCase() === 'k') {e.preventDefault();palette()}
        if (e.key === 'Escape') {
            window.closeMobileSidebar?.();
            for (const n of all('#notifDropdown,#profileDropdown')) n.style.display='none';
        }
    });
    const primary = {
        'my-bills.php':['View payments','my-payments.php'],
        'my-payments.php':['Track approval','payment-approvals.php'],
        'payment-history.php':['View bills','my-bills.php'],
        'electricity-record.php':['View bills','my-bills.php'],
        'notices.php':['Ask a question','queries.php'],
        'documents.php':['View profile','profile.php']
    }[location.pathname.split('/').pop()];
    if (primary) {
        const action = link(...primary);
        action.className = 'rc-cta';
        $('.desktop-view-wrapper .header-actions')?.prepend(action);
    }
    const crumb = el('div','rc-crumb','Resident › '+pageName);
    crumb.prepend(el('i',icon));
    $('.desktop-view-wrapper .header-greeting')?.prepend(crumb);
    for (const actions of all('.desktop-view-wrapper .header-actions,.premium-header-pill .m-header-right')) {
        const search = button('',palette,'rc-search');
        search.setAttribute('aria-label','Search pages');
        search.append(el('i','bx bx-search'),el('span','','Search'),el('kbd','','Ctrl K'));
        actions.prepend(search);
    }
    const date = $('#rc-date');
    if (date && $('.rc-next')) {
        $('.rc-next b').textContent = 'Next due';
        $('.rc-next strong').textContent = date.textContent;
        $('.rc-next strong').after(el('span',Number(date.dataset.days) < 0 ? 'status-badge status-overdue' : 'status-badge status-pending',date.dataset.when));
    }
    if ($('.rc-summary')) {
        const place = () => {
            const header = $(mobile.matches ? '.premium-header-pill' : '.top-header');
            header?.after($('.rc-summary'));
        };
        place();
        mobile.addEventListener('change',place);
    }
    for (const [selector,label] of [['.bell-icon','Notifications'],['#themeToggle,#themeToggleMobile','Toggle theme'],['.user-profile-pill','Account menu'],['.m-header-left','Open menu'],['.header-icon-btn:not(#themeToggleMobile)','Notifications'],['.header-profile-btn','Profile']]) {
        all(selector).forEach(n => activate(n,label));
    }
    const dropdown = $('#notifDropdown');
    if (dropdown && typeof window.dismissNotification === 'function' && $('.notif-item',dropdown)) {
        const items = all('.notif-item[data-id]',dropdown);
        items.slice(4).forEach(n => n.classList.add('rc-hidden'));
        if (items.length > 4) dropdown.append(button('Show all',e => {
            items.forEach(n => n.classList.remove('rc-hidden'));e.target.remove();
        },'rc-btn'));
        dropdown.prepend(button('Mark all read',e => {
            items.forEach(n => window.dismissNotification(n.dataset.id,n));
            e.target.remove();
            toast('Notifications marked as read');
        },'rc-btn'));
    }
}
const mobileNotifications = all('.m-notif-item');
if (mobileNotifications.length && typeof window.dismissNotificationMobile === 'function') {
    const heading = $('.m-notif-header');
    mobileNotifications.slice(4).forEach(n => n.classList.add('rc-hidden'));
    if (mobileNotifications.length > 4) $('.m-notif-body')?.append(button('Show all',e => {
        mobileNotifications.forEach(n => n.classList.remove('rc-hidden'));
        e.target.remove();
    },'rc-btn'));
    heading?.append(button('Mark all read',e => {
        mobileNotifications.filter(n => n.isConnected).forEach(n => window.dismissNotificationMobile(n.id.slice(8)));
        e.target.remove();
    },'rc-btn'));
}
if (!matchMedia('(prefers-reduced-motion: reduce)').matches) {
    for (const amount of all('.kpi-amount,.kpi-info h2,.kpi-min-info h2,.m-kpi-value')) {
        const text = amount.textContent.trim();
        if (amount.children.length || !amount.offsetWidth || !/^(?:\u20b9)?[\d,]+(?:\.\d{2})?$/.test(text)) continue;
        const value = Number(text.replace(/[^0-9.]/g,''));
        if (!value || !Number.isSafeInteger(Math.trunc(value))) continue;
        const format = new Intl.NumberFormat('en-IN',{minimumFractionDigits:text.includes('.') ? 2 : 0,maximumFractionDigits:text.includes('.') ? 2 : 0});
        const start = performance.now();
        function frame(now) {
            const fraction = Math.min(1, Math.max(0,now-start)/420);
            if (fraction === 1) {amount.textContent = text;return}
            amount.textContent = (text.startsWith('\u20b9') ? '\u20b9' : '') + format.format(value * (1-(1-fraction)**3));
            requestAnimationFrame(frame);
        }
        requestAnimationFrame(frame);
    }
}
const list = $('#notice-list-container');
if (list && $('.notice-item',list)) {
    const reader = el('article','rc-reader');
    reader.setAttribute('aria-live','polite');
    list.closest('.notice-layout')?.append(reader);
    all('.notice-item',list).forEach(item => activate(item));
    if (matchMedia('(min-width:861px)').matches) window.loadDetails($('.notice-item',list).dataset.id);
}
for (const area of all('textarea[maxlength]')) {
    const count = el('small');
    area.after(count);
    const update = () => count.textContent = area.value.length+' / '+area.maxLength;
    area.addEventListener('input',update);
    update();
}
for (const input of all('input[type=file]')) {
    const drop = input.closest('.upload-box,.upload-area,label') || input.parentElement;
    drop.addEventListener('dragover',e => {e.preventDefault();drop.classList.add('rc-drop')});
    drop.addEventListener('dragleave',() => drop.classList.remove('rc-drop'));
    drop.addEventListener('drop',e => {
        e.preventDefault();
        drop.classList.remove('rc-drop');
        if (e.dataTransfer.files.length !== 1) return toast('Choose one file at a time');
        input.files = e.dataTransfer.files;
        input.dispatchEvent(new Event('change',{bubbles:true}));
    });
}
for (const form of all('#paymentNotifyForm,#approvalForm')) {
    const steps = el('div','rc-steps');
    const choose = link('1. Choose bill','my-bills.php');
    choose.title = 'Return to the bill list';
    steps.append(choose,el('strong','','2. Method'),el('span','','3. Confirm'));
    form.prepend(steps);
    form.addEventListener('submit',event => {
        if (form.dataset.confirmed) {
            delete form.dataset.confirmed;
            return;
        }
        event.preventDefault();
        event.stopImmediatePropagation();
        const fields = new FormData(form);
        const box = dialog('Confirm payment request');
        const send = button('Send for approval',() => {
            box.close();
            form.dataset.confirmed = 'yes';
            form.requestSubmit(event.submitter || undefined);
            delete form.dataset.confirmed;
        });
        send.setAttribute('aria-pressed','true');
        box.append(el('p','','₹'+fields.get('amount')+' · '+fields.get('payment_method')+' · '+(fields.get('bill_month') || $('#paymentTitle')?.textContent || 'Payment')),
            el('p','','Only submit if you have already paid. Your landlord will verify this payment.'),send);
        box.append(button('Change method',() => box.close()));
        box.showModal();
    },true);
}
for (const node of all('.desktop-view-wrapper .bx-check-circle')) {
    const message = node.parentElement;
    if (message.textContent.includes('Payment approval request submitted successfully')) {
        const success = dialog('Request sent');
        success.append(el('p','',message.textContent.trim()),link('Track approval','payment-approvals.php'));
        success.showModal();
        break;
    }
}
const payee = $('#pmQrText2');
if (payee && payee.textContent.trim()) payee.after(button('Copy UPI ID',async () => {
    try {await navigator.clipboard.writeText(payee.textContent.trim());toast('UPI ID copied')}
    catch {toast('Select and copy the UPI ID above')}
},'rc-btn'));


// Preserve the existing bill, monthly payment and history pagers.
function enhanceTable(table) {
    const body = table.tBodies[0];
    if (!body || !table.tHead) return;
    const fields = Array.from(table.tHead.rows[0].cells);
    const labels = fields.map(th => th.textContent.trim());
    const bills = body.id === 'billsTableBody';
    const monthly = location.pathname.endsWith('/my-payments.php');
    const native = bills || monthly || location.pathname.endsWith('/payment-history.php');
    const approvals = !!table.closest('.approvals-table-container');
    const tools = el('div','rc-tools');
    const tabs = el('div','rc-tabs');
    const bulk = el('div','rc-bulk');
    const pager = el('div','rc-pager');
    const empty = el('div','rc-empty rc-hidden','No matching records. ');
    const board = el('div','rc-board rc-hidden');
    const existing = table.closest('.payments-container')?.querySelector('input[type=search]');
    const query = existing || el('input');
    query.type = 'search';
    query.placeholder = 'Search '+pageName.toLowerCase();
    query.setAttribute('aria-label',query.placeholder);
    const size = el('select');
    size.setAttribute('aria-label',monthly ? 'Months per page' : 'Rows per page');
    for (const n of monthly ? [3,6,12] : [5,10,25,50]) size.add(new Option(n+(monthly ? ' months' : ' rows'),n));
    const scroll = el('div','rc-scroll');
    table.before(tabs,tools,bulk,scroll,empty,board,pager);
    scroll.append(table);
    const rows = () => Array.from(body.rows).filter(r => r.cells.length >= fields.length && !r.matches('.month-divider') && !r.querySelector('[colspan]'));
    const cells = r => Array.from(r.cells).slice(0,fields.length).map(c => c.textContent.trim().replace(/\s+/g,' '));
    const statusIndex = labels.findIndex(t => /status/i.test(t));
    const status = r => cells(r)[statusIndex] || 'Other';
    const selected = new Map();
    let page = 1, filter = '', boardMode = false, order;
    const allCheck = el('input');
    allCheck.type = 'checkbox';
    allCheck.setAttribute('aria-label','Select visible rows');
    const head = el('th');
    head.append(allCheck);
    table.tHead.rows[0].append(head);
    const visible = () => rows().filter(r => !r.classList.contains('rc-hidden') && r.style.display !== 'none');
    function download(records) {
        const quote = value => '"' + value.replace(/^(?=\s*[=+@-]|[\t\r])/,"'").replaceAll('"','""') + '"';
        const csv = [labels,...records].map(record => record.map(quote).join(',')).join('\r\n');
        const a = link('CSV',URL.createObjectURL(new Blob(['\ufeff',csv],{type:'text/csv;charset=utf-8'})));
        a.download = 'MalikSync-'+pageName+'.csv';
        a.click();
        setTimeout(() => URL.revokeObjectURL(a.href),1000);
    }
    function selection() {
        bulk.replaceChildren();
        if (selected.size) bulk.append(selected.size+' selected',button('Export selected',() => download([...selected.values()])),
            button('Clear selection',() => {selected.clear();decorate()}));
        const current = visible();
        allCheck.checked = !!current.length && current.every(r => $('.rc-check',r)?.checked);
        allCheck.indeterminate = !allCheck.checked && current.some(r => $('.rc-check',r)?.checked);
    }
    function details(row) {
        const values = cells(row);
        const box = dialog(pageName,true);
        const options = el('div','rc-tabs');
        const data = el('dl');
        const footer = el('footer');
        const show = (name,pattern) => {
            data.replaceChildren();
            all('button',options).forEach(b => b.setAttribute('aria-pressed',String(b.textContent === name)));
            labels.forEach((label,i) => {
                if (pattern.test(label) && values[i]) data.append(el('dt','',label),el('dd','',values[i]));
            });
            if (!data.children.length) data.append('No '+name.toLowerCase()+' recorded.');
        };
        for (const [name,pattern] of [['Overview',/.*/],['Activity',/date|period|month|status|time/i],['Notes',/note|description|remark/i]]) {
            options.append(button(name,() => show(name,pattern)));
        }
        show('Overview',/.*/);
        if (bills) footer.append(button('View bill details',() => {box.close();$('.bill-details-panel')?.scrollIntoView()}));
        for (const a of all('a,button',row)) footer.append(button(a.textContent.trim() || a.title || 'Open',() => {box.close();a.click()}));
        footer.append(button('Done',() => box.close()));
        box.append(options,data,footer);
        box.showModal();
    }
    function decorate() {
        for (const row of rows()) {
            let check = $('.rc-check',row);
            if (!check) {
                check = el('input','rc-check');
                check.type = 'checkbox';
                check.setAttribute('aria-label','Select record');
                const td = row.insertCell();
                td.append(check);
                td.onclick = e => e.stopPropagation();
                row.tabIndex = 0;
                row.addEventListener('click',e => {
                    if (!e.target.closest('a,button,input,select,[onclick]:not(tr)')) details(row);
                });
                row.addEventListener('keydown',e => {if (e.target === row && e.key === 'Enter') row.click()});
            }
            const key = bills ? row.id : row;
            check.checked = selected.has(key);
            check.onchange = () => {
                if (check.checked) selected.set(key,cells(row));
                else selected.delete(key);
                selection();
            };
        }
        selection();
    }
    allCheck.onchange = () => {
        const checked = allCheck.checked;
        for (const row of visible()) {
            const c = $('.rc-check',row);
            if (c && c.checked !== checked) c.click();
        }
    };
    function render() {
        const term = query.value.trim().toLowerCase();
        if (native) {
            table.dispatchEvent(new CustomEvent('resident-filter',{detail:{query:term,size:Number(size.value),order}}));
        } else {
            const matches = rows().filter(r => (!filter || status(r) === filter) && r.textContent.toLowerCase().includes(term));
            const limit = Number(size.value);
            const pages = Math.max(1,Math.ceil(matches.length/limit));
            page = Math.min(page,pages);
            const current = new Set(matches.slice((page-1)*limit,page*limit));
            rows().forEach(r => r.classList.toggle('rc-hidden',!current.has(r)));
            empty.classList.toggle('rc-hidden',matches.length > 0);
            const prev = button('Previous',() => {page--;render()});
            const next = button('Next',() => {page++;render()});
            prev.disabled = page === 1;
            next.disabled = page === pages;
            pager.replaceChildren(prev,page+' / '+pages,next);
            tabs.replaceChildren();
            for (const value of ['',...new Set(statusIndex < 0 ? [] : rows().map(status))]) {
                const count = value ? rows().filter(r => status(r) === value).length : rows().length;
                const tab = button((value || 'All')+' · '+count,() => {filter=value;page=1;render()});
                tab.setAttribute('aria-pressed',String(value === filter));
                tabs.append(tab);
            }
            if (boardMode) {
                board.replaceChildren();
                for (const value of new Set(matches.map(status))) {
                    const lane = el('section');
                    lane.append(el('h3','',value));
                    matches.filter(r => status(r) === value).forEach(r => lane.append(button(cells(r).join('\n'),() => details(r))));
                    board.append(lane);
                }
            }
        }
        decorate();
    }
    empty.append(button('Reset filters',() => {query.value='';filter='';page=1;render()},'rc-btn'),link('Get help','queries.php'));
    if (!existing) query.addEventListener('input',() => {page=1;render()});
    size.onchange = () => {page=1;render()};
    const dense = button('Compact',() => dense.setAttribute('aria-pressed',String(table.classList.toggle('rc-dense'))));
    if (!existing) tools.append(query);
    tools.append(size,dense,button('Export page',() => download(visible().map(cells))),button('Refresh',() => location.reload()));
    if (approvals) {
        const mode = button('Board',() => {
            boardMode = !boardMode;
            mode.textContent = boardMode ? 'Table' : 'Board';
            board.classList.toggle('rc-hidden',!boardMode);
            for (const node of [scroll,pager,size,dense,bulk]) node.classList.toggle('rc-hidden',boardMode);
            render();
        });
        tools.append(mode);
    }
    const collator = new Intl.Collator('en-IN',{numeric:true,sensitivity:'base'});
    fields.forEach((th,i) => {
        if (!labels[i] || /action/i.test(labels[i])) return;
        let dir = -1;
        const sort = () => {
            dir *= -1;
            fields.forEach(h => h.removeAttribute('aria-sort'));
            th.setAttribute('aria-sort',dir === 1 ? 'ascending' : 'descending');
            const compare = (a,b) => {
                const number = value => String(value).replace(/[\u20b9,\s]/g,'');
                if (/date|paid on|uploaded|period/i.test(labels[i]) && [a,b].every(v => Number.isFinite(Date.parse(v)))) {
                    return dir * (Date.parse(a) - Date.parse(b));
                }
                if ([a,b].every(v => /^\d+(\.\d+)?$/.test(number(v)))) return dir * (Number(number(a)) - Number(number(b)));
                return dir * collator.compare(a,b);
            };
            if (bills && typeof allBills !== 'undefined') {
                const key = ['period','type','due_date','balance'][i];
                selected.clear();
                order = (a,b) => compare(a[key],b[key]);
            } else {
                const groups = new Map();
                for (const row of rows()) {
                    const key = monthly ? row.dataset.period : '';
                    if (!groups.has(key)) groups.set(key,[]);
                    groups.get(key).push(row);
                }
                for (const group of groups.values()) {
                    const order = group.slice().sort((a,b) => compare(cells(a)[i],cells(b)[i]));
                    const slots = group.map(row => {const slot=document.createComment('');row.replaceWith(slot);return slot});
                    slots.forEach((slot,j) => slot.replaceWith(order[j]));
                }
            }
            page=1;render();
        };
        th.append(' ↕');
        th.onclick = sort;
        activate(th,'Sort by '+labels[i]);
    });
    if (native) {
        const updateEmpty = () => {
            empty.classList.toggle('rc-hidden',visible().length > 0 || !query.value);
            if (bills) $('.bill-details-panel')?.classList.toggle('rc-hidden',!rows().length);
        };
        table.addEventListener('resident-filter',updateEmpty);
        existing?.addEventListener('input',updateEmpty);
        if (existing) table.closest('.payments-container').querySelector('.bx-reset')?.closest('button').addEventListener('click',updateEmpty);
        for (const tab of all('.desktop-view-wrapper .tab-btn[data-filter]')) {
            const type = tab.dataset.filter;
            const count = bills && typeof allBills !== 'undefined'
                ? allBills.filter(b => type === 'all' || b.filter_type === type).length
                : rows().filter(r => type === 'all' ? !monthly || r.dataset.filterType === 'all-aggregate' : r.dataset.filterType === type).length;
            tab.dataset.count = String(count);
        }
        decorate();
        new MutationObserver(() => {decorate();updateEmpty()}).observe(body,{childList:true});
    } else render();
}
all('.desktop-view-wrapper table').forEach(enhanceTable);
const requests = all('.mobile-view-wrapper .approval-card');
if (requests.length) {
    const lanes = el('div','rc-board rc-hidden');
    const mode = button('Board',() => {
        const expanded = lanes.classList.toggle('rc-hidden') === false;
        mode.textContent = expanded ? 'List' : 'Board';
        mode.setAttribute('aria-pressed',String(expanded));
        if (expanded) {
            const groups = new Map();
            for (const card of requests) {
                const label = $('.status-badge',card).textContent.trim();
                if (!groups.has(label)) {
                    const lane = el('section');
                    lane.append(el('h3','',label));
                    groups.set(label,lane);
                    lanes.append(lane);
                }
                groups.get(label).append(card);
            }
        } else {
            lanes.after(...requests);
            lanes.replaceChildren();
        }
    },'rc-btn');
    requests[0].before(mode,lanes);
}
for (const form of all('form[method=post i]')) {
    form.addEventListener('submit',e => {
        const target = e.submitter;
        if (!target) return;
        if (form.getAttribute('aria-busy') === 'true') {e.preventDefault();return}
        queueMicrotask(() => {
            if (e.defaultPrevented) return;
            form.setAttribute('aria-busy','true');
            target.classList.add('rc-pending');
            target.setAttribute('aria-disabled','true');
        });
    });
}
window.addEventListener('pageshow',() => {
    all('.rc-pending').forEach(target => {
        target.form?.removeAttribute('aria-busy');
        target.classList.remove('rc-pending');
        target.removeAttribute('aria-disabled');
    });
});
for (const node of all('.notice-item,.query-item,[onclick]:not(a,button,input,select,tr)')) {
    if (!node.hasAttribute('tabindex') && !node.querySelector('input,button,a')) activate(node,node.title || undefined);
}
for (const control of all('button,a.page-btn,a.action-btn')) {
    if (!control.textContent.trim() && !control.hasAttribute('aria-label')) {
        const glyph = $('i',control)?.className.split(' ').find(c => c.startsWith('bx-'));
        control.setAttribute('aria-label',control.title || glyph?.slice(3).replaceAll('-',' ') || 'Open details');
    }
}
})();
