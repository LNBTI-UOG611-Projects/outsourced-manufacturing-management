import assert from 'node:assert/strict';
import { existsSync, readFileSync } from 'node:fs';
import { createRequire } from 'node:module';
import { dirname, resolve } from 'node:path';
import test from 'node:test';
import { fileURLToPath, pathToFileURL } from 'node:url';
import { Script } from 'node:vm';
import React from 'react';
import { renderToStaticMarkup } from 'react-dom/server';
import ts from 'typescript';

const require = createRequire(import.meta.url);
const icons = await import(
    pathToFileURL(require.resolve('lucide-react')).href.replace(
        '/cjs/',
        '/esm/',
    )
);
const avatar = await import(
    pathToFileURL(require.resolve('@radix-ui/react-avatar')).href.replace(
        '/index.js',
        '/index.mjs',
    )
);
const root = fileURLToPath(new URL('../../resources/js/', import.meta.url));
const cache = new Map();
let currentRole = 'supervisor';
const page = () => ({
    url: '/settings/profile?test=active',
    props: {
        auth: {
            user: {
                name: 'Synthetic Viewer',
                email: 'viewer@example.test',
                role: currentRole,
                profile_pic: null,
            },
        },
    },
});

function load(path) {
    const filename = [
        path,
        `${path}.ts`,
        `${path}.tsx`,
        resolve(path, 'index.ts'),
    ].find((candidate) => existsSync(candidate) && /\.tsx?$/.test(candidate));
    if (!filename) throw new Error(`Cannot resolve ${path}`);
    if (cache.has(filename)) return cache.get(filename).exports;
    const module = { exports: {} };
    cache.set(filename, module);
    const compiled = ts.transpileModule(readFileSync(filename, 'utf8'), {
        compilerOptions: {
            module: ts.ModuleKind.CommonJS,
            jsx: ts.JsxEmit.ReactJSX,
        },
    }).outputText;
    function dependency(specifier) {
        if (specifier === 'lucide-react') return icons;
        if (specifier === '@radix-ui/react-avatar') return avatar;
        if (specifier === '@inertiajs/react')
            return {
                usePage: page,
                Link: ({ children, href, as: _as, ...props }) =>
                    React.createElement(
                        'a',
                        {
                            ...props,
                            href: typeof href === 'string' ? href : href.url,
                        },
                        children,
                    ),
            };
        if (specifier.endsWith('.svg')) return { default: '/test-logo.svg' };
        if (specifier.startsWith('@/'))
            return load(resolve(root, specifier.slice(2)));
        if (specifier.startsWith('.'))
            return load(resolve(dirname(filename), specifier));
        return require(specifier);
    }
    const execute = new Script(
        `(function(require, module, exports) { ${compiled}\n})`,
        { filename },
    ).runInThisContext();
    execute(dependency, module, module.exports);
    return module.exports;
}

const { edit: profile } = load(resolve(root, 'routes/profile'));
const { default: Sidebar } = load(
    resolve(root, 'components/application/application-sidebar.tsx'),
);
const { default: Taskbar } = load(
    resolve(root, 'components/application/tablet-taskbar.tsx'),
);

for (const role of ['manager', 'supervisor']) {
    const { [`${role}Navigation`]: navigation } = load(
        resolve(root, `components/application/${role}-navigation.ts`),
    );

    void test(`${role} exposes exactly one My Profile link to the existing self-profile route`, () => {
        const links = navigation
            .flatMap((group) => group.items)
            .filter((item) => item.title === 'My Profile');

        assert.equal(links.length, 1);
        assert.equal(links[0].href, profile.url());
        assert.equal(profile.url(), '/settings/profile');
        assert.ok(links[0].icon);
    });

    for (const [label, Component] of [
        ['desktop sidebar', Sidebar],
        ['tablet taskbar', Taskbar],
    ]) {
        void test(`${role} ${label} renders and highlights My Profile on the existing settings page`, () => {
            currentRole = role;
            const markup = renderToStaticMarkup(
                React.createElement(Component, { navigation }),
            );

            const profileLink = markup
                .match(/<a\b[^>]*>/g)
                .find((link) => link.includes('href="/settings/profile"'));
            assert.match(profileLink, /aria-current="page"/);
            assert.match(markup, /My Profile/);
            assert.doesNotMatch(markup, /settings\/profile\//);
        });
    }

    void test(`${role} retains its operational navigation alongside My Profile`, () => {
        const titles = navigation
            .flatMap((group) => group.items)
            .map((item) => item.title);

        const expected =
            role === 'supervisor'
                ? [
                      'Dashboard',
                      'Zone Staff',
                      'Stock Assignment',
                      'Route Assignment',
                      'Stock Custody',
                  ]
                : [
                      'Dashboard',
                      'Company Staff Account',
                      'Zone Management',
                      'Net Types',
                  ];
        for (const title of expected) assert.ok(titles.includes(title), title);
    });
}
