(() => {
    const residentButton = document.getElementById('bR');
    const adminButton = document.getElementById('bA');
    const roleSelector = document.getElementById('seg');
    const credentials = document.getElementById('s2');
    const username = document.getElementById('u');
    const password = document.getElementById('p');
    const passwordToggle = document.getElementById('eye');
    const subtitle = document.getElementById('sub');
    const recoveryLink = document.getElementById('recover');
    let isAdmin = false;

    function setRole(admin) {
        if (isAdmin === admin) return;
        isAdmin = admin;
        roleSelector.classList.toggle('ad', admin);
        residentButton.classList.toggle('on', !admin);
        adminButton.classList.toggle('on', admin);
        residentButton.setAttribute('aria-pressed', String(!admin));
        adminButton.setAttribute('aria-pressed', String(admin));
        credentials.action = admin ? 'admin/login.php' : 'login.php';
        recoveryLink.href = admin ? 'admin/recover-password.php' : 'forgot-password.php';
        subtitle.textContent = admin ? 'Sign in with your admin username.' : 'Sign in with your resident username.';
        username.value = '';
        password.value = '';
        password.type = 'password';
        passwordToggle.setAttribute('aria-label', 'Show password');
        passwordToggle.setAttribute('aria-pressed', 'false');
    }

    residentButton.addEventListener('click', () => setRole(false));
    adminButton.addEventListener('click', () => setRole(true));
    passwordToggle.addEventListener('click', () => {
        const show = password.type === 'password';
        password.type = show ? 'text' : 'password';
        passwordToggle.setAttribute('aria-label', show ? 'Hide password' : 'Show password');
        passwordToggle.setAttribute('aria-pressed', String(show));
    });
})();
