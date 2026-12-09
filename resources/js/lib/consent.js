/**
 * Cookie consent banner for the Google Ads tag (KVKK). The tag itself is in
 * the <head> (<x-google-tag />) with Consent Mode defaulting to "denied" and
 * granting a stored acceptance itself; this only asks and stores the choice
 * (localStorage, one year). Does nothing on pages without the tag.
 */
const STORAGE_KEY = 'menitra.consent';
const MAX_AGE_MS = 365 * 24 * 60 * 60 * 1000;

function storedChoice() {
    try {
        const { choice, at } = JSON.parse(localStorage.getItem(STORAGE_KEY) ?? '');

        return ['granted', 'denied'].includes(choice) && Date.now() - at < MAX_AGE_MS ? choice : null;
    } catch {
        return null;
    }
}

export function startConsentBanner() {
    const banner = document.querySelector('[data-consent-banner]');

    if (!banner || typeof window.gtag !== 'function') {
        return;
    }

    const choose = (choice) => {
        try {
            localStorage.setItem(STORAGE_KEY, JSON.stringify({ choice, at: Date.now() }));
        } catch {
            // Storage blocked: the banner simply asks again next time.
        }

        banner.setAttribute('hidden', '');

        const value = choice === 'granted' ? 'granted' : 'denied';
        window.gtag('consent', 'update', { ad_storage: value, ad_user_data: value, ad_personalization: value });
    };

    banner.querySelectorAll('[data-consent]').forEach((button) => {
        button.addEventListener('click', () => choose(button.dataset.consent));
    });

    // "Cookie settings" links (footer) reopen the banner.
    document.querySelectorAll('[data-consent-open]').forEach((button) => {
        button.removeAttribute('hidden');
        button.addEventListener('click', () => banner.removeAttribute('hidden'));
    });

    if (storedChoice() === null) {
        banner.removeAttribute('hidden');
    }
}
