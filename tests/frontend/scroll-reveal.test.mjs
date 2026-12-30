import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import test from 'node:test';
import ts from 'typescript';
import React from 'react';
import { renderToStaticMarkup } from 'react-dom/server';
import { createRequire } from 'node:module';
import { pathToFileURL } from 'node:url';

const require = createRequire(import.meta.url);
const stateSource = await readFile(
    new URL('../../resources/js/lib/scroll-reveal.ts', import.meta.url),
    'utf8',
);
const compile = (source, jsx = false) =>
    ts.transpileModule(source, {
        compilerOptions: {
            module: ts.ModuleKind.ESNext,
            jsx: jsx ? ts.JsxEmit.React : undefined,
        },
    }).outputText;
const moduleUrl = (source) =>
    `data:text/javascript;base64,${Buffer.from(source).toString('base64')}`;
const stateUrl = moduleUrl(compile(stateSource));
const { scrollRevealState } = await import(stateUrl);

test('scrolling down hides the header and reversing reveals it without returning to the top', () => {
    let state = scrollRevealState({ position: 0, revealed: true }, 500);
    assert.equal(state.revealed, false);
    state = scrollRevealState(state, 475);
    assert.equal(state.revealed, true);
    assert.equal(scrollRevealState(state, 490).revealed, false);
});

test('small scroll jitter does not toggle visibility, but cumulative movement does', () => {
    const state = { position: 500, revealed: false };
    assert.deepEqual(scrollRevealState(state, 497), state);
    assert.deepEqual(scrollRevealState(state, 493), state);
    assert.equal(scrollRevealState(state, 490).revealed, true);
});

test('the header remains visible at the top, including negative overscroll', () => {
    const hidden = { position: 100, revealed: false };
    assert.deepEqual(scrollRevealState(hidden, -20), {
        position: 0,
        revealed: true,
    });
    assert.equal(scrollRevealState(hidden, 8).revealed, true);
});

let directorySource = compile(
    await readFile(
        new URL(
            '../../resources/js/components/application/directory-page.tsx',
            import.meta.url,
        ),
        'utf8',
    ),
    true,
);
directorySource =
    `import React from '${pathToFileURL(require.resolve('react')).href}';\n` +
    directorySource
        .replace(
            "from 'react'",
            `from '${pathToFileURL(require.resolve('react')).href}'`,
        )
        .replace("from '@/lib/scroll-reveal'", `from '${stateUrl}'`);
const { default: DirectoryPage } = await import(moduleUrl(directorySource));

test('the title and conditional filters reveal together while results and pagination stay in page flow', () => {
    const markup = renderToStaticMarkup(
        React.createElement(
            DirectoryPage,
            null,
            React.createElement('h1', null, 'Zone Staff'),
            React.createElement(
                React.Fragment,
                null,
                React.createElement('form', null, 'Worker search'),
                React.createElement(
                    'section',
                    { className: 'application-results' },
                    'Worker cards',
                ),
                React.createElement('nav', null, 'Pagination'),
            ),
        ),
    );
    assert.match(
        markup,
        /application-reveal-header[^>]*><h1>Zone Staff<\/h1><form>Worker search<\/form><\/div><section/,
    );
    assert.match(markup, /<\/section><nav>Pagination<\/nav>/);
});

test('pages without results keep their normal empty state', () => {
    const markup = renderToStaticMarkup(
        React.createElement(
            DirectoryPage,
            null,
            React.createElement('h1', null, 'Stock Assignment'),
            React.createElement('p', null, 'No assigned zone'),
        ),
    );
    assert.match(markup, /No assigned zone/);
    assert.doesNotMatch(markup, /application-reveal-header/);
});
