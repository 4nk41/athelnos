import DOMPurify from 'dompurify';
import { marked } from 'marked';

function isLoopbackHost(hostname: string): boolean {
    const host = hostname.replace(/^\[|\]$/g, '');
    return (
        host === 'localhost' ||
        host.endsWith('.localhost') ||
        host === '::1' ||
        /^127(?:\.\d{1,3}){3}$/.test(host)
    );
}

function contentHosts(hostname: string): string[] {
    if (hostname.startsWith('[') || /^\d+(?:\.\d+){3}$/.test(hostname)) {
        return [];
    }

    const labels = hostname.split('.');
    const bases =
        labels.length > 2 ? [hostname, labels.slice(1).join('.')] : [hostname];

    return bases.flatMap((base) => [`docs.${base}`, `status.${base}`]);
}

export function allowed(href: string): boolean {
    try {
        const url = new URL(href, window.location.href);
        if (url.protocol === 'mailto:') return true;
        if (url.protocol !== 'http:' && url.protocol !== 'https:') return false;
        if (url.origin === window.location.origin) return true;
        if (isLoopbackHost(url.hostname)) return true;

        return (
            url.protocol === 'https:' &&
            contentHosts(window.location.hostname).includes(url.hostname)
        );
    } catch {
        return false;
    }
}

// No DOM under SSR: DOMPurify can't sanitise there, so renderMarkdown returns ''.
if (DOMPurify.isSupported)
    DOMPurify.addHook('afterSanitizeAttributes', (node) => {
        if (node.tagName !== 'A') return;

        if (!allowed(node.getAttribute('href') ?? '')) {
            node.removeAttribute('href');
            return;
        }
        const href = node.getAttribute('href') ?? '';
        const url = new URL(href, window.location.href);
        if (node.textContent === href && url.protocol === 'https:') {
            node.textContent = (url.host + url.pathname).replace(/\/$/, '');
        }
        if (
            url.host === window.location.host &&
            url.pathname === '/register' &&
            !url.searchParams.has('utm_source') &&
            !window.location.hostname.startsWith('docs.')
        ) {
            url.searchParams.set('utm_source', 'ask-athelnos');
            url.searchParams.set('utm_medium', 'chat');
            node.setAttribute('href', url.toString());
        }
        if (url.host !== window.location.host) {
            node.setAttribute('target', '_blank');
            node.setAttribute('rel', 'noopener');
        }
    });

export function forbiddenAttributes(untrusted = false): string[] {
    return [
        'style',
        'srcset',
        'background',
        'poster',
        ...(untrusted ? ['class', 'id', 'name'] : []),
    ];
}

/**
 * Untrusted text (an agent's summary of what it saw on a machine) also loses
 * class and id, so its HTML can't borrow the page's own styles to draw a
 * fake screen over it.
 */
export function renderMarkdown(markdown: string, untrusted = false): string {
    if (!DOMPurify.isSupported) return '';

    const plain = markdown
        .replace(/ *[\u2013\u2014] +/g, ', ')
        .replace(/[\u2013\u2014]/g, '-');

    return DOMPurify.sanitize(
        marked.parse(plain, { gfm: true, breaks: true, async: false }),
        {
            // No images or media: fetching a URL from an answer could leak what the model read.
            FORBID_TAGS: [
                'img',
                'picture',
                'source',
                'video',
                'audio',
                'track',
                'svg',
                'math',
                'iframe',
                'object',
                'embed',
                'form',
                'input',
                'button',
                'style',
            ],
            FORBID_ATTR: forbiddenAttributes(untrusted),
        },
    );
}
