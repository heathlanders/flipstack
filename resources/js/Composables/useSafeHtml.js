import DOMPurify from 'dompurify'

// Marketplace/AI/user-provided HTML (descriptions) before it reaches v-html.
export function sanitizeHtml(html) {
    if (!html) return ''
    return DOMPurify.sanitize(html)
}

export function escapeHtml(text) {
    return String(text)
        .replace(/&/g, '&amp;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;')
        .replace(/"/g, '&quot;')
        .replace(/'/g, '&#39;')
}

// Escapes the text, then wraps matches of the query in <mark>. Safe for v-html.
export function highlightMatch(text, query) {
    if (!text) return ''
    const escaped = escapeHtml(text)
    if (!query) return escaped
    const pattern = escapeHtml(query).replace(/[.*+?^${}()|[\]\\]/g, '\\$&')
    return escaped.replace(
        new RegExp(`(${pattern})`, 'gi'),
        '<mark class="bg-yellow-200 dark:bg-yellow-800 px-0.5 rounded">$1</mark>',
    )
}
