import '../css/app.css';

import { UiProvider } from './kit';
import { createInertiaApp, http, router } from '@inertiajs/react';
import type { ComponentType } from 'react';
import AppShell from './layouts/AppShell';

// Host applications can have their own Inertia versions and middleware. Only this
// dashboard reads Spinto visits, so host asset version checks cannot redirect them.
http.onRequest((request) => {
    const headers = { ...request.headers };
    delete headers['X-Inertia'];
    return { ...request, headers: { ...headers, 'X-Spinto': 'true' } };
});

document.addEventListener('keydown', (event) => {
    if ((event.metaKey || event.ctrlKey) && event.key.toLowerCase() === 'k' ||
        (event.key === '/' && !(event.target as HTMLElement)?.closest('input, textarea, [contenteditable]'))) {
        if (document.querySelector('[role="dialog"]')) return;
        event.preventDefault();
        const focus = () => document.querySelector<HTMLInputElement>('input[name="search"]')?.focus();
        if (document.querySelector('input[name="search"]')) focus();
        else router.visit(document.getElementById('app')!.dataset.base + '/runs', { onSuccess: () => { focus(); } });
    }
});

// Tests sit beside their pages; they never ship.
const pages = import.meta.glob<{ default: ComponentType }>(['./pages/**/*.tsx', '!./pages/**/*.test.tsx'], { eager: true });

void createInertiaApp({
    resolve: (name) => {
        const page = pages[`./pages/${name}.tsx`];

        if (!page) {
            throw new Error(`Spinto has no page named ${name}.`);
        }

        return page.default;
    },
    // Every page renders inside the shell, which Inertia keeps mounted between visits.
    layout: () => AppShell,
    title: (title) => title || 'Spinto',
    withApp: (app) => <UiProvider>{app}</UiProvider>,
    progress: { color: '#4f46e5', showSpinner: false, delay: 250 },
    // The progress bar's <style> needs the document's CSP nonce, which the root view's scripts carry.
    nonce: document.querySelector<HTMLScriptElement>('script[nonce]')?.nonce,
});
