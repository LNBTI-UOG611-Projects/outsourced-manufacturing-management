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
const packages = new Map();
for (const name of [
    'lucide-react',
    '@radix-ui/react-avatar',
    '@radix-ui/react-dialog',
    '@radix-ui/react-slot',
    '@radix-ui/react-label',
    'class-variance-authority',
]) {
    let url = pathToFileURL(require.resolve(name)).href;
    url =
        name === 'lucide-react'
            ? url.replace('/cjs/', '/esm/')
            : url.replace('/index.js', '/index.mjs');
    packages.set(name, await import(url));
}
const root = fileURLToPath(new URL('../../resources/js/', import.meta.url));
const cache = new Map();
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
        if (packages.has(specifier)) return packages.get(specifier);
        if (specifier === '@inertiajs/react')
            return {
                Form: ({ children, action, method }) =>
                    React.createElement(
                        'form',
                        { action, method },
                        typeof children === 'function'
                            ? children({ processing: false, errors: {} })
                            : children,
                    ),
                Link: ({ children, href }) =>
                    React.createElement(
                        'a',
                        { href: typeof href === 'string' ? href : href.url },
                        children,
                    ),
                useForm: (data) => ({ data, processing: false, errors: {} }),
            };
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

const { default: MyProfileContent } = load(
    resolve(root, 'components/my-profile-content.tsx'),
);
const { default: ProfileHeader } = load(
    resolve(root, 'components/profile-header.tsx'),
);
const { default: ProfileInformation } = load(
    resolve(root, 'components/profile-information.tsx'),
);
const { default: ProfilePersonalEditor } = load(
    resolve(root, 'components/profile-personal-editor.tsx'),
);
const { default: WorkerQualificationsSection } = load(
    resolve(root, 'components/worker-qualifications-section.tsx'),
);
const profile = {
    mustVerifyEmail: true,
    staff: {
        employee_code: 'TEST-01',
        contact_no: 'Test phone',
        nic: 'Test NIC',
    },
    worker: {
        address: 'Fictional workshop',
        zone_name: 'Test worker zone',
        latitude: '7.154200',
        longitude: '80.061000',
    },
    driver: { licence_no: 'TEST-LICENCE', zone_name: 'Test driver zone' },
    hasPhoto: false,
    passwordEstablished: true,
    passwordRules: 'min:8',
    twoFactorStatus: 'disabled',
    qualifications: [
        {
            qualification_id: 'skill-one',
            net_type_id: 'net-one',
            type_name: 'Actual NET',
            weekly_capacity: 25,
            status: 'qualified',
            net_type_status: 'active',
        },
    ],
};
const user = (role) => ({
    user_id: 'self-user',
    role,
    name: 'Synthetic Viewer',
    email: 'self@example.test',
    email_verified_at: '2026-12-26',
    account_status: 'active',
    profile_pic: null,
});
const render = (props) =>
    renderToStaticMarkup(React.createElement(MyProfileContent, props));

for (const role of [
    'admin',
    'manager',
    'supervisor',
    'delivery_staff',
    'outside_worker',
]) {
    void test(`${role} uses the same profile header, personal grid and permitted security controls`, () => {
        const props = { ...profile, user: user(role), photoRequired: false };
        const tree = MyProfileContent(props);
        const markup = render(props);

        assert.equal(tree.props.children[0].type, ProfileHeader);
        assert.equal(tree.props.children[1].type, ProfileInformation);
        assert.match(markup, /Synthetic Viewer/);
        assert.match(markup, /self@example.test/);
        assert.match(markup, /Personal Information/);
        assert.match(markup, /grid-cols-1/);
        assert.match(markup, /sm:grid-cols-2/);
        assert.match(markup, /Change password/);
        assert.match(markup, /Two-factor authentication/i);
        assert.equal(
            markup.includes('id="manufacturing-location"'),
            role === 'outside_worker',
        );
        assert.equal(
            markup.includes('My Qualifications &amp; Weekly Capacity'),
            role === 'outside_worker',
        );
        assert.equal(
            markup.includes('TEST-LICENCE'),
            role === 'delivery_staff',
        );
        assert.equal(
            markup.includes('Fictional workshop'),
            role === 'outside_worker',
        );
        assert.match(tree.props.className, /isolate/);
    });
}

void test('Worker sees real capacities and status in compact read-only qualification rows', () => {
    const markup = renderToStaticMarkup(
        React.createElement(WorkerQualificationsSection, {
            qualifications: [
                ...profile.qualifications,
                {
                    ...profile.qualifications[0],
                    qualification_id: 'skill-two',
                    type_name: 'Disqualified NET',
                    weekly_capacity: 30,
                    status: 'disqualified',
                },
            ],
        }),
    );

    assert.match(markup, /Actual NET — 25\/week/);
    assert.match(markup, /Disqualified NET — 30\/week/);
    assert.match(markup, /Qualified/);
    assert.match(markup, /Disqualified/);
    assert.match(markup, /bg-green-50/);
    assert.doesNotMatch(markup, /<button|<form|Edit|Delete|Add Qualification/);
});

void test('Worker with no qualifications receives an explicit empty state', () => {
    const markup = renderToStaticMarkup(
        React.createElement(WorkerQualificationsSection, {
            qualifications: [],
        }),
    );

    assert.match(markup, /No qualifications have been assigned yet/);
    assert.doesNotMatch(markup, /<button|<form/);
});

void test('refreshed qualification props replace prior capacities without stale local state', () => {
    const first = renderToStaticMarkup(
        React.createElement(WorkerQualificationsSection, {
            qualifications: profile.qualifications,
        }),
    );
    const refreshed = renderToStaticMarkup(
        React.createElement(WorkerQualificationsSection, {
            qualifications: [
                { ...profile.qualifications[0], weekly_capacity: 35 },
            ],
        }),
    );

    assert.match(first, /25\/week/);
    assert.match(refreshed, /35\/week/);
    assert.doesNotMatch(refreshed, /25\/week/);
});

void test('missing GPS keeps the existing location warning and capture action', () => {
    const markup = render({
        ...profile,
        user: user('outside_worker'),
        photoRequired: false,
        worker: { ...profile.worker, latitude: null, longitude: null },
    });

    assert.match(markup, /Location required/);
    assert.match(markup, /Capture My Location/);
    assert.doesNotMatch(markup, /Location recorded/);
});

void test('saved GPS retains location-recorded status and the existing update action', () => {
    const markup = render({
        ...profile,
        user: user('outside_worker'),
        photoRequired: false,
    });

    assert.match(markup, /Location recorded/);
    assert.match(markup, /Update Manufacturing Location/);
});

void test('photo upload retains its existing endpoint, accepted formats and size feedback', () => {
    const markup = renderToStaticMarkup(
        React.createElement(ProfileHeader, {
            user: user('manager'),
            photoRequired: false,
            hasPhoto: false,
            canEdit: true,
        }),
    );

    assert.match(markup, /Add picture/);
    assert.match(markup, /Profile photo \(Optional\)/);
    assert.match(markup, /JPG, PNG or WebP, up to 4 MB/);
    assert.match(markup, /accept="image\/jpeg,image\/png,image\/webp"/);
    assert.match(markup, /action="\/complete-account\/photo"/);
});

void test('unverified accounts retain verification restrictions and do not gain security actions', () => {
    const markup = render({
        ...profile,
        user: { ...user('outside_worker'), email_verified_at: null },
        passwordEstablished: false,
        photoRequired: false,
    });

    assert.match(markup, /Establish your password and verify your email/);
    assert.doesNotMatch(markup, /Change password|Two-factor authentication/i);
    assert.match(markup, /type="submit" disabled=""/);
});

void test('personal edit dialog retains the existing self-profile form and permitted role fields', () => {
    const tree = ProfilePersonalEditor({
        ...profile,
        user: user('outside_worker'),
        open: true,
        onOpenChange: () => {},
    });
    const content = tree.props.children;
    const form = content.props.children[1].props.children;
    const markup = renderToStaticMarkup(
        form.props.children({ processing: false, errors: {} }),
    );

    assert.match(form.props.action, /settings\/profile/);
    assert.equal(form.props.method, 'post');
    assert.match(markup, /name="name"/);
    assert.match(markup, /name="email"/);
    assert.match(markup, /name="contact_no"/);
    assert.match(markup, /name="nic"/);
    assert.match(markup, /name="address"/);
    assert.doesNotMatch(markup, /name="role"|name="qualifications"/);
});
