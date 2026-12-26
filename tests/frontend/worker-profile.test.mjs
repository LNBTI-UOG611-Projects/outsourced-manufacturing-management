import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import { createRequire } from 'node:module';
import test from 'node:test';
import { pathToFileURL } from 'node:url';
import React from 'react';
import { renderToStaticMarkup } from 'react-dom/server';
import ts from 'typescript';

const compile = async (relative, prefix = '') => {
    const source = await readFile(new URL(relative, import.meta.url), 'utf8');
    const compiled = ts.transpileModule(source, {
        compilerOptions: {
            module: ts.ModuleKind.ESNext,
            jsx: ts.JsxEmit.React,
        },
    }).outputText;
    return import(
        `data:text/javascript;base64,${Buffer.from(prefix + compiled).toString('base64')}`
    );
};
const { openWorkerProfile, selectWorkerProfileTab } = await compile(
    '../../resources/js/lib/worker-profile.ts',
);
const require = createRequire(import.meta.url);
const reactUrl = pathToFileURL(require.resolve('react')).href;
const { default: WorkerProfileTabs } = await compile(
    '../../resources/js/components/accounts/worker-profile-tabs.tsx',
    `import React from '${reactUrl}';\n`,
);

void test('See More opens personal information even after managing qualifications', () => {
    const previous = openWorkerProfile('kusum', 'manage-qualifications');
    assert.equal(previous.tab, 'qualifications');
    assert.deepEqual(openWorkerProfile('kusum'), {
        accountId: 'kusum',
        tab: 'personal',
    });
});
void test('Manage Qualifications selects the same Worker and opens its qualification tab', () => {
    assert.deepEqual(openWorkerProfile('kusum', 'manage-qualifications'), {
        accountId: 'kusum',
        tab: 'qualifications',
    });
});
void test('switching tabs preserves the selected Worker and keeps the profile open', () => {
    const original = openWorkerProfile('kusum');
    const switched = selectWorkerProfileTab(original, 'qualifications');
    assert.deepEqual(switched, { accountId: 'kusum', tab: 'qualifications' });
    assert.deepEqual(selectWorkerProfileTab(switched, 'personal'), original);
    assert.equal(original.tab, 'personal');
});
void test('closing then opening a different Worker resets identity and the requested entry tab', () => {
    const closed = openWorkerProfile(null);
    assert.deepEqual(closed, { accountId: null, tab: 'personal' });
    assert.deepEqual(selectWorkerProfileTab(closed, 'qualifications'), closed);
    assert.deepEqual(openWorkerProfile('onethra', 'manage-qualifications'), {
        accountId: 'onethra',
        tab: 'qualifications',
    });
    assert.deepEqual(openWorkerProfile('onethra'), {
        accountId: 'onethra',
        tab: 'personal',
    });
});
void test('the accessible toggler links each tab to its panel and selects the requested tab', () => {
    const markup = renderToStaticMarkup(
        React.createElement(WorkerProfileTabs, {
            accountId: 'kusum',
            value: 'qualifications',
            onChange: () => {},
        }),
    );
    assert.match(markup, /role="tablist"/);
    assert.match(
        markup,
        /id="worker-kusum-tab-personal"[^>]*aria-selected="false"/,
    );
    assert.match(
        markup,
        /id="worker-kusum-tab-qualifications"[^>]*aria-selected="true"/,
    );
    assert.match(markup, /aria-controls="worker-kusum-panel-personal"/);
    assert.match(markup, /aria-controls="worker-kusum-panel-qualifications"/);
    assert.match(markup, /Personal Information/);
    assert.match(markup, /Qualifications &amp; Capacity/);
});

void test('keyboard arrows and Home/End select and focus the appropriate tab', () => {
    let selected;
    let focused;
    let prevented = false;
    const tree = WorkerProfileTabs({
        accountId: 'kusum',
        value: 'personal',
        onChange: (value) => {
            selected = value;
        },
    });
    const buttons = tree.props.children;
    const event = (key) => ({
        key,
        preventDefault: () => {
            prevented = true;
        },
        currentTarget: {
            parentElement: {
                querySelectorAll: () => [
                    {
                        focus: () => {
                            focused = 0;
                        },
                    },
                    {
                        focus: () => {
                            focused = 1;
                        },
                    },
                ],
            },
        },
    });
    buttons[0].props.onKeyDown(event('ArrowRight'));
    assert.equal(selected, 'qualifications');
    assert.equal(focused, 1);
    assert.equal(prevented, true);
    buttons[1].props.onKeyDown(event('Home'));
    assert.equal(selected, 'personal');
    assert.equal(focused, 0);
    buttons[0].props.onKeyDown(event('End'));
    assert.equal(selected, 'qualifications');
    buttons[0].props.onKeyDown(event('ArrowLeft'));
    assert.equal(focused, 1);
    buttons[1].props.onKeyDown(event('ArrowRight'));
    assert.equal(focused, 0);
});

void test('clicking a tab selects it without changing the Worker identity', () => {
    let state = openWorkerProfile('onethra');
    const tree = WorkerProfileTabs({
        accountId: state.accountId,
        value: state.tab,
        onChange: (tab) => {
            state = selectWorkerProfileTab(state, tab);
        },
    });
    tree.props.children[1].props.onClick();
    assert.deepEqual(state, { accountId: 'onethra', tab: 'qualifications' });
});
