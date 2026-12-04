function copyText(input) {
    input.focus();
    input.select();
    input.setSelectionRange(0, input.value.length);
    return document.execCommand('copy');
}

export function initializeTelegramLinkCopy() {
    document.querySelectorAll('[data-telegram-link-copy]').forEach((button) => {
        if (button.dataset.initialized === 'true') return;
        button.dataset.initialized = 'true';

        button.addEventListener('click', async () => {
            const card = button.closest('[data-telegram-link-card]');
            const input = card?.querySelector('[data-telegram-link-value]');
            const status = card?.querySelector('[data-telegram-link-copy-status]');
            if (!input || !status) return;

            try {
                if (window.isSecureContext && navigator.clipboard?.writeText) {
                    await navigator.clipboard.writeText(input.value);
                } else if (!copyText(input)) {
                    throw new Error('clipboard_unavailable');
                }
                status.textContent = 'تم نسخ رابط تيليجرام.';
            } catch {
                input.focus();
                input.select();
                input.setSelectionRange(0, input.value.length);
                status.textContent = 'تعذر النسخ تلقائياً. حدّد الرابط وانسخه يدوياً.';
            }
        });
    });
}
