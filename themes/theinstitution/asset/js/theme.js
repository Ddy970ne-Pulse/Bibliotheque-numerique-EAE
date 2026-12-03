/* ============================================================
   The Institution — thème Omeka S
   Interactions : dark/light toggle, langue FR/EN, spotlight,
   composer auto-grow, raccourci ⌘K.
   ============================================================ */
(function () {
    'use strict';

    /* ---- Thème sombre / clair ---- */
    const THEME_KEY = 'institution:theme';
    const saved = localStorage.getItem(THEME_KEY);
    if (saved === 'light') {
        document.documentElement.setAttribute('data-theme', 'light');
    }

    document.addEventListener('click', function (e) {
        const btn = e.target.closest('[data-theme-toggle]');
        if (!btn) return;
        const current = document.documentElement.getAttribute('data-theme');
        if (current === 'light') {
            document.documentElement.removeAttribute('data-theme');
            localStorage.setItem(THEME_KEY, 'dark');
        } else {
            document.documentElement.setAttribute('data-theme', 'light');
            localStorage.setItem(THEME_KEY, 'light');
        }
    });

    /* ---- Langue FR / EN (client-side i18n uniquement pour libellés du thème) ---- */
    const LANG_KEY = 'institution:lang';
    const savedLang = localStorage.getItem(LANG_KEY) || 'fr';

    function applyLang(lang) {
        document.documentElement.setAttribute('lang', lang);
        document.querySelectorAll('[data-i18n]').forEach(function (el) {
            const key = el.getAttribute('data-i18n');
            const val = el.getAttribute('data-i18n-' + lang);
            if (val !== null) el.textContent = val;
        });
        document.querySelectorAll('[data-i18n-placeholder]').forEach(function (el) {
            const val = el.getAttribute('data-i18n-placeholder-' + lang);
            if (val !== null) el.setAttribute('placeholder', val);
        });
        document.querySelectorAll('.seg[data-lang-switch] button').forEach(function (btn) {
            btn.classList.toggle('active', btn.getAttribute('data-lang') === lang);
        });
    }
    applyLang(savedLang);

    document.addEventListener('click', function (e) {
        const btn = e.target.closest('.seg[data-lang-switch] button');
        if (!btn) return;
        const lang = btn.getAttribute('data-lang');
        localStorage.setItem(LANG_KEY, lang);
        applyLang(lang);
    });

    /* ---- Cards spotlight (souris) ---- */
    document.addEventListener('mousemove', function (e) {
        document.querySelectorAll('.card').forEach(function (card) {
            const r = card.getBoundingClientRect();
            card.style.setProperty('--mx', (e.clientX - r.left) + 'px');
            card.style.setProperty('--my', (e.clientY - r.top) + 'px');
        });
    });

    /* ---- Composer auto-grow ---- */
    document.querySelectorAll('.composer textarea').forEach(function (t) {
        t.addEventListener('input', function () {
            t.style.height = 'auto';
            t.style.height = Math.min(t.scrollHeight, 200) + 'px';
        });
    });

    /* ---- Raccourci ⌘K / Ctrl+K → focus composer ---- */
    document.addEventListener('keydown', function (e) {
        if ((e.metaKey || e.ctrlKey) && e.key === 'k') {
            const el = document.querySelector('.composer textarea, .composer input[type="text"]');
            if (el) {
                e.preventDefault();
                el.focus();
            }
        }
    });

    /* ---- Suggestions (chips) → remplissent le composer ---- */
    document.addEventListener('click', function (e) {
        const chip = e.target.closest('.chip[data-suggest]');
        if (!chip) return;
        const el = document.querySelector('.composer textarea, .composer input[type="text"]');
        if (el) {
            el.value = chip.getAttribute('data-suggest');
            el.focus();
            el.dispatchEvent(new Event('input', { bubbles: true }));
        }
    });
})();
