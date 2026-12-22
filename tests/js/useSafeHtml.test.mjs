// Run: node --test tests/js/
import { test } from 'node:test'
import assert from 'node:assert/strict'
import { highlightMatch } from '../../resources/js/Composables/useSafeHtml.js'

test('highlightMatch escapes markup in the text', () => {
    const out = highlightMatch('<img src=x onerror=alert(1)> Lamp', 'lamp')
    assert.ok(!out.includes('<img'))
    assert.ok(out.includes('&lt;img src=x onerror=alert(1)&gt;'))
    assert.ok(out.includes('<mark class="bg-yellow-200 dark:bg-yellow-800 px-0.5 rounded">Lamp</mark>'))
})

test('highlightMatch escapes markup in the query', () => {
    const out = highlightMatch('a <b> c', '<b>')
    assert.equal(out, 'a <mark class="bg-yellow-200 dark:bg-yellow-800 px-0.5 rounded">&lt;b&gt;</mark> c')
})

test('highlightMatch treats regex characters literally', () => {
    assert.equal(highlightMatch('1+1', '+'), '1<mark class="bg-yellow-200 dark:bg-yellow-800 px-0.5 rounded">+</mark>1')
})

test('highlightMatch with no query returns escaped text', () => {
    assert.equal(highlightMatch('<script>', ''), '&lt;script&gt;')
    assert.equal(highlightMatch(null, 'x'), '')
})
