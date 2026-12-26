import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import { createRequire } from 'node:module';
import test from 'node:test';
import { pathToFileURL } from 'node:url';
import React from 'react';
import { renderToStaticMarkup } from 'react-dom/server';
import ts from 'typescript';

const require = createRequire(import.meta.url);
const modules = new Map();
async function moduleUrl(relative) {
    if (modules.has(relative)) return modules.get(relative);
    const source = await readFile(
        new URL(`../../resources/js/${relative}`, import.meta.url),
        'utf8',
    );
    let output = ts.transpileModule(source, {
        compilerOptions: {
            module: ts.ModuleKind.ESNext,
            jsx: ts.JsxEmit.React,
        },
    }).outputText;
    for (const match of output.matchAll(/from ['"]([^'"]+)['"]/g)) {
        const specifier = match[1];
        let target;
        if (specifier.startsWith('@/')) {
            const path = specifier.slice(2);
            target = await moduleUrl(
                `${path}.${path.startsWith('components/') ? 'tsx' : 'ts'}`,
            );
        } else {
            target = pathToFileURL(require.resolve(specifier)).href;
            if (specifier === 'lucide-react')
                target = target.replace('/cjs/', '/esm/');
            if (specifier.startsWith('@radix-ui/'))
                target = target.replace('/index.js', '/index.mjs');
            if (specifier === 'class-variance-authority')
                target = target.replace('/index.js', '/index.mjs');
        }
        output = output.replace(match[0], `from '${target}'`);
    }
    if (!/import \* as React|import React/.test(output)) {
        output = `import React from '${pathToFileURL(require.resolve('react')).href}';\n${output}`;
    }
    const url = `data:text/javascript;base64,${Buffer.from(output).toString('base64')}`;
    modules.set(relative, url);
    return url;
}
const load = async (path) => import(await moduleUrl(path));
const { accountDetailFields, formatAccountDetail } = await load(
    'lib/account-details.ts',
);
const { default: AccountPersonalDetails } = await load(
    'components/accounts/account-personal-details.tsx',
);
const { default: AccountIdentity } = await load(
    'components/accounts/account-identity.tsx',
);
const { default: AccountStatusBadges } = await load(
    'components/accounts/account-status-badges.tsx',
);
const { default: AccountDetailsDialog } = await load(
    'components/accounts/account-details-dialog.tsx',
);
const { default: QualificationList } = await load(
    'components/accounts/qualification-list.tsx',
);

void test('read-only qualification rows show capacity and both statuses without edit controls', () => {
    const markup = renderToStaticMarkup(
        React.createElement(QualificationList, {
            qualifications: ['qualified', 'disqualified'].map((status) => ({
                qualification_id: status,
                net_type_id: status,
                type_name: `NET ${status}`,
                weekly_capacity: 25,
                status,
                net_type_status: 'active',
            })),
        }),
    );

    assert.match(markup, /25\/week/);
    assert.match(markup, /Qualified/);
    assert.match(markup, /Disqualified/);
    assert.doesNotMatch(markup, /<button|Edit|Delete|Add Qualification/);
});

void test('Supervisor qualification rows retain their pencil-and-Edit control', () => {
    const markup = renderToStaticMarkup(
        React.createElement(QualificationList, {
            qualifications: [
                {
                    qualification_id: 'skill-one',
                    net_type_id: 'net-one',
                    type_name: 'Synthetic NET',
                    weekly_capacity: 30,
                    status: 'qualified',
                    net_type_status: 'active',
                },
            ],
            onEdit: () => {},
        }),
    );

    assert.match(markup, /aria-label="Edit qualification Synthetic NET"/);
    assert.match(markup, /Edit/);
    assert.doesNotMatch(markup, /Delete/);
});

function dialogTree(props) {
    let tree;
    function Probe() {
        tree = AccountDetailsDialog(props);
        return null;
    }
    renderToStaticMarkup(React.createElement(Probe));
    return tree;
}

const account = {
    user_id: 'worker-one',
    name: 'Synthetic Worker',
    email: 'worker@example.test',
    role: 'outside_worker',
    account_status: 'active',
    employee_code: 'OW001',
    contact_no: null,
    nic: null,
    description: null,
    worker_zone_name: 'Test zone',
    address: 'A long fictional address\nwith a second line',
    latitude: 0,
    longitude: 80,
    driver_zone_name: 'Driver zone',
    licence_no: 'LIC-01',
    vehicle_number: 'TEST-01',
    vehicle_status: 'available',
    supervisor_zone_name: 'Supervisor zone',
    profile_state: 'complete',
    two_factor_enabled: false,
    profile_pic: null,
    password: 'NEVER-RENDER',
    two_factor_secret: 'NEVER-RENDER',
};

for (const [role, required, excluded] of [
    [
        'outside_worker',
        ['Employee code', 'Address', 'Latitude', 'Longitude'],
        ['Driving licence', 'Vehicle', 'Assigned zone'],
    ],
    [
        'delivery_staff',
        ['Employee code', 'Driving licence', 'Vehicle', 'Zone'],
        ['Address', 'Latitude', 'Assigned zone'],
    ],
    [
        'supervisor',
        ['Employee code', 'Assigned zone'],
        ['Address', 'Latitude', 'Vehicle'],
    ],
    [
        'manager',
        ['Employee code', 'Contact number', 'NIC'],
        ['Zone', 'Assigned zone', 'Vehicle', 'Latitude'],
    ],
    [
        'admin',
        ['Contact number', 'NIC', 'Security level'],
        ['Employee code', 'Zone', 'Assigned zone', 'Vehicle'],
    ],
]) {
    void test(`${String(role)} renders its applicable details without unrelated or secret fields`, () => {
        const value = { ...account, role };
        const labels = accountDetailFields(value).map((field) => field.label);
        const markup = renderToStaticMarkup(
            React.createElement(AccountPersonalDetails, { account: value }),
        );

        for (const label of required) assert.ok(labels.includes(label), label);
        for (const label of excluded) assert.ok(!labels.includes(label), label);
        assert.doesNotMatch(markup, /NEVER-RENDER/);
        assert.match(markup, /grid-cols-1/);
        assert.match(markup, /sm:grid-cols-2/);
        assert.match(markup, /Security level/);
        assert.match(markup, /Onboarding/);
    });
}

void test('optional values have a consistent fallback while zero coordinates remain visible', () => {
    for (const value of [null, undefined, '', '  '])
        assert.equal(formatAccountDetail(value), 'Not provided');
    assert.equal(formatAccountDetail(0), '0');
    const fields = accountDetailFields({
        ...account,
        role: 'supervisor',
        supervisor_zone_name: null,
    });
    assert.equal(
        fields.find((field) => field.label === 'Assigned zone').value,
        'Unassigned',
    );
});

void test('identity escapes user content and uses an avatar fallback without a photo', () => {
    const markup = renderToStaticMarkup(
        React.createElement(AccountIdentity, {
            account: { ...account, name: '<script>Example</script>' },
            roleLabel: 'Outside Worker',
        }),
    );

    assert.match(markup, /&lt;script&gt;Example&lt;\/script&gt;/);
    assert.doesNotMatch(markup, /<script>/);
    assert.match(markup, /Outside Worker/);
    assert.match(markup, /worker@example.test/);
    assert.match(markup, /data-slot="avatar-fallback"/);
});

void test('verification and activation badges preserve independent states', () => {
    const markup = renderToStaticMarkup(
        React.createElement(AccountStatusBadges, {
            status: 'inactive',
            verified: false,
        }),
    );

    assert.match(markup, /Deactivated/);
    assert.match(markup, /Not verified/);
    assert.doesNotMatch(markup, /Good - 2FA/);
});

void test('all roles share one dialog layout; only Workers receive tabs and qualification slots', () => {
    for (const role of [
        'admin',
        'manager',
        'supervisor',
        'delivery_staff',
        'outside_worker',
    ]) {
        const action = React.createElement(
            'button',
            {},
            'Existing permitted action',
        );
        const qualifications = React.createElement(
            'p',
            {},
            'Existing qualification controls',
        );
        const tree = dialogTree({
            account: { ...account, role },
            roleLabel: role,
            verified: true,
            open: true,
            onOpenChange: () => {},
            tab: 'qualifications',
            onTabChange: () => {},
            actions: action,
            qualifications,
        });
        const content = tree.props.children;
        const [header, body] = content.props.children;

        assert.match(content.props.className, /sm:max-w-\[960px\]/);
        assert.match(content.props.className, /overflow-hidden/);
        assert.match(body.props.className, /overflow-y-auto/);
        assert.equal(
            Boolean(header.props.children.at(-1)),
            role === 'outside_worker',
        );
        const [personal, qualificationPanel, renderedAction] =
            body.props.children;
        assert.equal(personal.props.hidden, role === 'outside_worker');
        assert.equal(Boolean(qualificationPanel), role === 'outside_worker');
        if (role === 'outside_worker')
            assert.equal(qualificationPanel.props.children, qualifications);
        assert.equal(renderedAction, action);
    }
});

void test('switching accounts renders the new identity and fields without retaining the previous account', () => {
    const markup = renderToStaticMarkup(
        React.createElement(AccountPersonalDetails, {
            account: {
                ...account,
                employee_code: 'OW-SECOND',
                address: 'Second address',
            },
        }),
    );

    assert.match(markup, /OW-SECOND/);
    assert.match(markup, /Second address/);
    assert.doesNotMatch(markup, /OW001|A long fictional address/);
});
