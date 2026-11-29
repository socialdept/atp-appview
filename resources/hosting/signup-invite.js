/**
 * Fills the invite code on the PDS's own sign-up page from an invite link
 * (`/account/sign-up?invite=CODE`). The proxy adds this to that page only, as
 * a classic script so it reads the URL before the page's router rewrites it.
 *
 * The field is on the second step, so it is filled when it appears. It is
 * found by `name="inviteCode"`, which upstream keeps stable for password
 * managers and its own tests. It fills the field once, and never over a
 * code already there.
 */
(() => {
    const code =
        document.currentScript?.dataset.invite ||
        new URLSearchParams(window.location.search).get('invite');

    if (!code) {
        return;
    }

    const setValue = Object.getOwnPropertyDescriptor(
        HTMLInputElement.prototype,
        'value',
    ).set;

    const observer = new MutationObserver(() => {
        const input = document.querySelector('input[name="inviteCode"]');

        if (!input) {
            return;
        }

        // Once only: after that the form keeps the value across its steps,
        // and a code the person cleared stays cleared.
        observer.disconnect();

        if (input.value !== '') {
            return;
        }

        setValue.call(input, code);
        input.dispatchEvent(new Event('input', { bubbles: true }));
        input.dispatchEvent(new Event('change', { bubbles: true }));
    });

    observer.observe(document.documentElement, {
        childList: true,
        subtree: true,
    });
})();
