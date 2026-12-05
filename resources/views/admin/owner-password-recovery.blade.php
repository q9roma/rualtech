<!doctype html>
<html lang="ru"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="csrf-token" content="{{ csrf_token() }}"><title>Новый пароль администратора — Алтех</title>
@filamentStyles
{{ \Filament\Support\Facades\FilamentAsset::getTheme('app')->getHtml() }}
</head><body class="fi-body"><div class="fi-simple-layout"><div class="fi-simple-main-ctn"><main class="fi-simple-main fi-width-lg">
    <section class="owner-recovery">
        <h1>Новый пароль администратора</h1>
        <div id="issue-panel" @if($guestRecovery ?? false) hidden @endif>
            <p>Ссылка действует 10 минут и только для вашей текущей сессии администратора. Пароль пока не изменится.</p>
            <x-filament::button id="issue-link" type="button">Получить одноразовую ссылку</x-filament::button>
            <p id="private-link" hidden><a id="open-reset">Открыть форму смены пароля</a></p>
        </div>
        <form id="reset-form" hidden>
            <input type="hidden" name="token">
            <label for="new-password">Новый пароль</label>
            <x-filament::input.wrapper><x-filament::input id="new-password" name="password" type="password" autocomplete="new-password" required minlength="12" /></x-filament::input.wrapper>
            <label for="confirm-password">Повторите новый пароль</label>
            <x-filament::input.wrapper><x-filament::input id="confirm-password" name="password_confirmation" type="password" autocomplete="new-password" required minlength="12" /></x-filament::input.wrapper>
            <p>Не менее 12 символов: строчные и заглавные буквы, цифры и специальный символ.</p>
            <x-filament::button id="save-password" type="submit">Сохранить пароль</x-filament::button>
        </form>
        <p id="recovery-status" role="status" aria-live="polite"></p>
        <p id="recovery-error" role="alert" hidden></p>
        <a id="login-link" href="/admin/login" hidden>Войти с новым паролем</a>
    </section>
    <style>
        .owner-recovery { font-size:14px; line-height:20px; display:grid; gap:16px; }
        .owner-recovery h1 { font-size:20px; line-height:28px; font-weight:600; }
        .owner-recovery form:not([hidden]), .owner-recovery #issue-panel:not([hidden]) { display:grid; gap:12px; }
        .owner-recovery label { font-weight:500; margin-bottom:-4px; }
        .owner-recovery a { text-decoration:underline; text-underline-offset:3px; }
        .owner-recovery [hidden] { display:none !important; }
    </style>
    <script>
        (() => {
            const issue = document.getElementById('issue-link'), form = document.getElementById('reset-form');
            const error = document.getElementById('recovery-error'), status = document.getElementById('recovery-status');
            const showError = text => { error.textContent = text; error.hidden = false; };
            async function post(path, data) {
                const response = await fetch(path, { method:'POST', credentials:'same-origin', headers:{'Content-Type':'application/json','Accept':'application/json','X-CSRF-TOKEN':document.querySelector('meta[name="csrf-token"]').content}, body:JSON.stringify(data) });
                const result = await response.json().catch(() => ({}));
                if (!response.ok) throw new Error(response.status === 419 ? 'Сессия истекла. Откройте ссылку из письма снова.' : Object.values(result.errors || {}).flat().join(' ') || result.message || 'Не удалось выполнить запрос. Повторите попытку.');
                return result;
            }
            function openFragment() {
                const token = new URLSearchParams(location.hash.slice(1)).get('token');
                if (!token) return;
                history.replaceState(null, '', location.pathname);
                if (!/^[a-f0-9]{64}$/.test(token)) { showError('Ссылка недействительна. Получите новую ссылку.'); return; }
                form.elements.token.value = token;
                document.getElementById('open-reset').removeAttribute('href');
                document.getElementById('issue-panel').hidden = true;
                form.hidden = false; form.elements.password.focus();
            }
            issue.addEventListener('click', async () => {
                issue.disabled = true; error.hidden = true;
                try { const result = await post('/admin/security/password/link', {}); document.getElementById('open-reset').href = result.resetUrl; document.getElementById('private-link').hidden = false; }
                catch(e) { showError(e.message); }
                finally { issue.disabled = false; }
            });
            form.addEventListener('submit', async event => {
                event.preventDefault(); const button = document.getElementById('save-password'); button.disabled = true; error.hidden = true;
                try { await post(@json(($guestRecovery ?? false) ? '/admin/recover-password/reset' : '/admin/security/password/reset'), Object.fromEntries(new FormData(form))); form.reset(); form.hidden = true; status.textContent = 'Пароль изменён. Войдите заново с новым паролем.'; document.getElementById('login-link').hidden = false; }
                catch(e) { showError(e.message); }
                finally { button.disabled = false; }
            });
            @if($guestRecovery ?? false)
            if (!location.hash) status.textContent = 'Откройте персональную ссылку из письма для восстановления пароля.';
            @endif
            window.addEventListener('hashchange', openFragment); openFragment();
        })();
    </script>
</main></div></div></body></html>
