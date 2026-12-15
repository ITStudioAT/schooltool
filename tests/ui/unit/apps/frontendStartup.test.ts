import { readFileSync } from 'node:fs';
import { afterEach, describe, expect, it, vi } from 'vitest';

const view = readFileSync('resources/views/partials/frontend-startup.blade.php', 'utf8');
const script = view.match(/<script[^>]*>([\s\S]*?)<\/script>/)?.[1];

function startPage() {
    document.body.innerHTML = view.slice(0, view.indexOf('<script'));
    const listeners = new AbortController();
    const addEventListener = window.addEventListener.bind(window);
    vi.spyOn(window, 'addEventListener').mockImplementation((type, listener, options) => {
        addEventListener(type, listener, {
            ...(typeof options === 'boolean' ? { capture: options } : options),
            signal: listeners.signal,
        });
    });

    if (!script) {
        throw new Error('The rendered startup view is missing its recovery script.');
    }
    new Function(script)();
    return {
        app: document.querySelector<HTMLElement>('#app')!,
        preloader: document.querySelector<HTMLElement>('#app-preloader')!,
        notice: document.querySelector<HTMLElement>('#frontend-load-error')!,
        listeners,
    };
}

describe('frontend startup recovery', () => {
    let listeners: AbortController | undefined;

    afterEach(() => {
        listeners?.abort();
        vi.useRealTimers();
        vi.restoreAllMocks();
        document.body.replaceChildren();
    });

    it('shows a reload link when an entry module is unavailable', () => {
        vi.useFakeTimers();
        const page = startPage();
        listeners = page.listeners;
        const module = document.createElement('script');
        module.type = 'module';
        document.head.append(module);

        window.dispatchEvent(new ErrorEvent('error', { message: 'A separate script error' }));
        expect(page.notice.hidden).toBe(true);

        module.dispatchEvent(new Event('error'));
        module.remove();
        expect(page.preloader.hidden).toBe(true);
        expect(page.notice.hidden).toBe(false);
        expect(page.notice.querySelector('a')?.textContent).toBe('Seite neu laden');
    });

    it('keeps a successful startup visible and reports a later lazy-loaded page failure', () => {
        vi.useFakeTimers();
        const page = startPage();
        listeners = page.listeners;
        page.app.replaceChildren(document.createTextNode('Anmeldung'));

        vi.advanceTimersByTime(15_000);
        expect(page.notice.hidden).toBe(true);
        window.dispatchEvent(new Event('vite:preloadError'));

        expect(page.notice.hidden).toBe(false);
        expect(page.app.textContent).toBe('Anmeldung');
    });

    it('shows the recovery message if the page never starts', () => {
        vi.useFakeTimers();
        const page = startPage();
        listeners = page.listeners;

        vi.advanceTimersByTime(15_000);

        expect(page.preloader.hidden).toBe(true);
        expect(page.notice.hidden).toBe(false);
    });

    it('dismisses the timeout notice when a slow page finishes starting', async () => {
        vi.useFakeTimers();
        const page = startPage();
        listeners = page.listeners;
        vi.advanceTimersByTime(15_000);

        page.app.replaceChildren(document.createTextNode('Anmeldung'));
        await Promise.resolve();

        expect(page.notice.hidden).toBe(true);
    });

    it('keeps an asset error visible if it follows a startup timeout', async () => {
        vi.useFakeTimers();
        const page = startPage();
        listeners = page.listeners;
        vi.advanceTimersByTime(15_000);

        window.dispatchEvent(new Event('vite:preloadError'));
        page.app.replaceChildren(document.createTextNode('Anmeldung'));
        await Promise.resolve();

        expect(page.notice.hidden).toBe(false);
    });
});
