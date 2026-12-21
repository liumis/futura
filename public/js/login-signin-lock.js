(() => {
    if (window.__ssLoginSignInLockBound) {
        return;
    }

    window.__ssLoginSignInLockBound = true;

    const FORM_SELECTOR = 'form[wire\\:submit="authenticate"]';
    let pendingClick = false;
    let submitAccepted = false;

    const loginForms = () => [...document.querySelectorAll(FORM_SELECTOR)];

    const submitButtons = () => loginForms().flatMap((form) => [
        ...form.querySelectorAll('button[type="submit"]'),
    ]);

    const setButtonsDisabled = (disabled) => {
        submitButtons().forEach((button) => {
            button.disabled = disabled;
            button.setAttribute('aria-disabled', disabled ? 'true' : 'false');
            button.classList.toggle('fi-disabled', disabled);
        });
    };

    const unlockIfStillOnLogin = () => {
        if (! document.querySelector(FORM_SELECTOR)) {
            return;
        }

        pendingClick = false;
        submitAccepted = false;
        setButtonsDisabled(false);
    };

    document.addEventListener('click', (event) => {
        const button = event.target instanceof Element
            ? event.target.closest('button[type="submit"]')
            : null;

        if (! button || ! button.closest(FORM_SELECTOR)) {
            return;
        }

        if (submitAccepted || pendingClick) {
            event.preventDefault();
            event.stopImmediatePropagation();

            return;
        }

        pendingClick = true;

        window.setTimeout(() => {
            if (! submitAccepted) {
                pendingClick = false;
            }
        }, 0);
    }, true);

    document.addEventListener('submit', (event) => {
        const form = event.target;

        if (! (form instanceof HTMLFormElement) || ! form.matches(FORM_SELECTOR)) {
            return;
        }

        if (submitAccepted) {
            event.preventDefault();
            event.stopImmediatePropagation();

            return;
        }

        submitAccepted = true;
        pendingClick = true;
        queueMicrotask(() => setButtonsDisabled(true));
    }, true);

    const bindLivewire = () => {
        if (! window.Livewire || typeof window.Livewire.hook !== 'function') {
            return;
        }

        window.Livewire.hook('commit', ({ commit, succeed, fail }) => {
            const calls = Array.isArray(commit?.calls) ? commit.calls : [];
            const isAuthenticate = calls.some((call) => call?.method === 'authenticate');

            if (! isAuthenticate) {
                return;
            }

            submitAccepted = true;
            pendingClick = true;
            setButtonsDisabled(true);

            succeed(() => {
                queueMicrotask(unlockIfStillOnLogin);
            });

            fail(() => {
                unlockIfStillOnLogin();
            });
        });
    };

    if (window.Livewire) {
        bindLivewire();
    } else {
        document.addEventListener('livewire:init', bindLivewire, { once: true });
    }
})();
