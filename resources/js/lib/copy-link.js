export async function copyText(value) {
    const text = String(value ?? '').trim();

    if (text === '') {
        return false;
    }

    try {
        await navigator.clipboard.writeText(text);

        return true;
    } catch {
        const held = document.activeElement;
        const input = document.createElement('input');
        const write = (event) => {
            event.clipboardData?.setData('text/plain', text);
            event.preventDefault();
            event.stopImmediatePropagation();
        };

        input.type = 'text';
        input.value = text;
        input.setAttribute('readonly', 'readonly');
        input.style.position = 'fixed';
        input.style.opacity = '0';
        document.body.appendChild(input);
        input.select();
        input.setSelectionRange(0, text.length);
        window.addEventListener('copy', write, true);

        try {
            return document.execCommand('copy');
        } catch {
            return false;
        } finally {
            window.removeEventListener('copy', write, true);
            document.body.removeChild(input);
            held?.focus?.({ preventScroll: true });
        }
    }
}
