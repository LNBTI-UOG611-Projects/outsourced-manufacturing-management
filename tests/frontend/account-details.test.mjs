import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import { existsSync } from 'node:fs';
import { posix } from 'node:path';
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
        } else if (specifier.startsWith('.')) {
            const path = posix.normalize(
                posix.join(posix.dirname(relative), specifier),
            );
            target = await moduleUrl(
                existsSync(
                    new URL(`../../resources/js/${path}.ts`, import.meta.url),
                )
                    ? `${path}.ts`
                    : `${path}/index.ts`,
            );
        } else if (specifier === '@inertiajs/react') {
            target = import.meta.resolve(specifier);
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

void test('Create Zone starts in the shared right-side panel with a two-step header and no delivery-day selector', async () => {
    const { default: CreateZone } = await load(
        'components/accounts/create-zone-panel.tsx',
    );
    let panel;
    function Probe() {
        panel = CreateZone({
            today: '2026-12-28',
            supervisors: [],
            onClose() {},
            onComplete() {},
        });
        return null;
    }
    renderToStaticMarkup(React.createElement(Probe));
    assert.equal(panel.props.title, 'Create Zone');
    assert.equal(panel.props.formId, 'create-zone-wizard');
    const header = renderToStaticMarkup(panel.props.header);
    const content = renderToStaticMarkup(
        React.createElement(React.Fragment, null, panel.props.children),
    );
    const footer = renderToStaticMarkup(panel.props.footer);
    assert.match(header, /Zone Details/);
    assert.match(header, /Assign Supervisor/);
    assert.match(header, /aria-current="step"/);
    assert.match(content, /id="new-zone-name"/);
    assert.doesNotMatch(content, /delivery_day|Delivery day/);
    assert.match(footer, /Next/);
    assert.match(footer, /form="create-zone-wizard"/);
});

void test('zone creation optionally assigns a Supervisor and retries a failed assignment without duplicating the zone', async () => {
    const { saveZonePlan } = await load(
        'components/accounts/create-zone-panel.tsx',
    );
    const created = { zone_id: 'zone-a', zone_name: 'Synthetic Zone' };
    let creates = 0;
    let saved = null;
    let assignments = 0;
    const create = async () => {
        creates++;
        return created;
    };
    const onCreated = (zone) => {
        saved = zone;
    };
    await assert.rejects(
        saveZonePlan({
            saved,
            create,
            onCreated,
            assign: async () => {
                assignments++;
                throw new Error('Supervisor unavailable');
            },
        }),
        /Supervisor unavailable/,
    );
    assert.deepEqual(saved, created);
    const result = await saveZonePlan({
        saved,
        create,
        onCreated,
        assign: async (zone) => {
            assignments++;
            assert.equal(zone.zone_id, 'zone-a');
        },
    });
    assert.deepEqual(result, created);
    assert.equal(creates, 1);
    assert.equal(assignments, 2);
});

void test('Skip creates only the zone and invalid zone names do not attempt Supervisor assignment', async () => {
    const { saveZonePlan } = await load(
        'components/accounts/create-zone-panel.tsx',
    );
    let assignments = 0;
    const created = { zone_id: 'zone-a', zone_name: 'Synthetic Zone' };
    assert.deepEqual(
        await saveZonePlan({
            saved: null,
            create: async () => created,
            onCreated() {},
        }),
        created,
    );
    await assert.rejects(
        saveZonePlan({
            saved: null,
            create: async () => {
                throw new Error('Duplicate name');
            },
            onCreated() {
                throw new Error('Must not report creation');
            },
            assign: async () => {
                assignments++;
            },
        }),
        /Duplicate name/,
    );
    assert.equal(assignments, 0);
});

void test('automatic zone search uses the existing separate icon button and clears draft text without resetting status filters', async () => {
    const { default: SearchInput } = await load(
        'components/accounts/account-search-input.tsx',
    );
    let value = 'Veyangoda';
    const props = {
        automatic: true,
        id: 'zone-search',
        placeholder: 'Search by zone name',
        value,
        appliedValue: '',
        loading: false,
        onChange: (next) => {
            value = next;
        },
        onClear: () => {
            value = '';
        },
    };
    const field = SearchInput(props);
    const markup = renderToStaticMarkup(field);
    assert.match(markup, /id="zone-search"/);
    assert.match(markup, /placeholder="Search by zone name"/);
    assert.match(markup, /aria-label="Clear search"/);
    assert.doesNotMatch(markup, /type="submit"|Apply filters|Clear filters/);
    field.props.children[0].props.onChange({ target: { value: 'Colombo' } });
    assert.equal(value, 'Colombo');
    field.props.children[1].props.onClick();
    assert.equal(value, '');
    const empty = renderToStaticMarkup(
        React.createElement(SearchInput, { ...props, value: '' }),
    );
    assert.doesNotMatch(empty, /aria-label="Clear search"/);
    assert.match(empty, /lucide-search/);
});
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
const { default: AccountDetailsPanel } = await load(
    'components/accounts/account-details-panel.tsx',
);
const { default: AccountPanel } = await load(
    'components/accounts/account-panel.tsx',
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

const { accountVerification } = await load('lib/account-verification.ts');
const { default: AccountCard } = await load(
    'components/accounts/account-card.tsx',
);
const { default: AccountActivation } = await load(
    'components/accounts/account-activation.tsx',
);
const { default: AccountFilterChips } = await load(
    'components/accounts/account-filter-chips.tsx',
);
const { default: AccountStatusSummary } = await load(
    'components/accounts/account-status-summary.tsx',
);
const { default: AccountSearchInput } = await load(
    'components/accounts/account-search-input.tsx',
);
const { VerificationSummary } = await load(
    'components/accounts/account-verification.tsx',
);
const { TooltipProvider } = await load('components/ui/tooltip.tsx');

function componentTree(Component, props) {
    let tree;
    function Probe() {
        tree = Component(props);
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

void test('all roles share one right-side panel layout; only Workers receive tabs and qualification slots', () => {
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
        const details = componentTree(AccountDetailsPanel, {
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
        assert.equal(details.type, AccountPanel);
        const tree = componentTree(AccountPanel, details.props);
        const content = tree.props.children;
        const [, bodyContent] = content.props.children;
        const [body] = bodyContent.props.children;

        assert.equal(content.props.side, 'right');
        assert.match(content.props.className, /h-dvh/);
        assert.match(content.props.className, /sm:w-\[32rem\]/);
        assert.match(content.props.className, /overflow-hidden/);
        assert.match(body.props.className, /overflow-y-auto/);
        assert.equal(
            Boolean(details.props.header.props.children.at(-1)),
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

void test('account forms use the shared side panel with one scrolling body and a separate submit footer', () => {
    let submitted;
    const submit = (event) => {
        submitted = event;
    };
    const footer = React.createElement(
        React.Fragment,
        null,
        React.createElement('button', { type: 'button' }, 'Cancel'),
        React.createElement(
            'button',
            { type: 'submit', disabled: true },
            'Save Changes',
        ),
    );
    const fields = React.createElement(
        React.Fragment,
        null,
        React.createElement('input', {
            name: 'name',
            defaultValue: 'Retained input',
        }),
        React.createElement(
            'p',
            { role: 'alert' },
            'Existing validation error',
        ),
    );
    const tree = componentTree(AccountPanel, {
        title: 'Edit User',
        description: 'Edit account details',
        open: true,
        onOpenChange: () => {},
        formId: 'account-user-form',
        onSubmit: submit,
        footer,
        children: fields,
    });
    const sheet = tree.props.children;
    const [header, form] = sheet.props.children;
    const [body, actions] = form.props.children.props.children;
    assert.match(
        renderToStaticMarkup(
            React.createElement(tree.type, { open: true }, header),
        ),
        /Edit User/,
    );
    assert.equal(form.type, 'form');
    assert.equal(form.props.id, 'account-user-form');
    assert.equal(form.props.onSubmit, submit);
    assert.doesNotMatch(form.props.className, /overflow-y-auto/);
    assert.match(body.props.className, /overflow-y-auto/);
    assert.doesNotMatch(actions.props.className, /overflow-y-auto/);
    assert.equal(actions.props.children, footer);
    assert.equal(body.props.children, fields);
    assert.match(renderToStaticMarkup(body), /Retained input/);
    assert.match(renderToStaticMarkup(body), /Existing validation error/);
    assert.match(renderToStaticMarkup(actions), /type="submit" disabled/);
    const event = { preventDefault() {} };
    form.props.onSubmit(event);
    assert.equal(submitted, event);
});

void test('panel switching does not steal focus from the next panel, then closing returns focus to the directory action', () => {
    const originalDocument = globalThis.document;
    let anotherPanelOpen = true;
    let focused = 0;
    let prevented = 0;
    const target = {
        isConnected: true,
        focus: () => {
            focused += 1;
        },
    };
    try {
        globalThis.document = {
            querySelector: () => (anotherPanelOpen ? {} : null),
        };
        const tree = componentTree(AccountPanel, {
            title: 'Edit User',
            description: 'Existing editor',
            open: true,
            onOpenChange: () => {},
            returnFocus: { current: target },
            children: null,
        });
        const close = tree.props.children.props.onCloseAutoFocus;
        const event = {
            preventDefault: () => {
                prevented += 1;
            },
        };
        close(event);
        assert.equal(focused, 0);
        assert.equal(prevented, 1);
        anotherPanelOpen = false;
        close(event);
        assert.equal(focused, 1);
        assert.equal(prevented, 2);
        target.isConnected = false;
        close(event);
        assert.equal(focused, 1);
    } finally {
        if (originalDocument === undefined) delete globalThis.document;
        else globalThis.document = originalDocument;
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

void test('account card centers existing identity, keeps supplied actions and has no bulk selection or qualification count', () => {
    const { checks, verified } = accountVerification(
        {
            ...account,
            email_verified_at: '2026-12-27',
            password_set_at: '2026-12-27',
        },
        false,
    );
    const html = renderToStaticMarkup(
        React.createElement(
            TooltipProvider,
            {},
            React.createElement(AccountCard, {
                account,
                roleLabel: 'Outside Worker',
                verified,
                checks,
                activation: React.createElement(AccountActivation, {
                    name: account.name,
                    status: 'active',
                }),
                actions: React.createElement('button', {}, 'See More'),
                qualifications: React.createElement(
                    'button',
                    {},
                    'Manage Qualifications',
                ),
            }),
        ),
    );

    assert.match(html, /text-center/);
    assert.match(html, /Synthetic Worker/);
    assert.match(html, /worker@example.test/);
    assert.match(html, /verification details/);
    assert.match(html, /See More/);
    assert.match(html, /Manage Qualifications/);
    assert.doesNotMatch(
        html,
        /checkbox|Can sign in|Sign-in blocked|25\/week|qualification count/,
    );
});

void test('verification uses real requirements, optional photos and valid Worker coordinates', () => {
    const ready = {
        ...account,
        email_verified_at: '2026-12-27',
        password_set_at: '2026-12-27',
        has_profile_photo: false,
    };
    const optional = accountVerification(ready, false);
    assert.equal(optional.verified, true);
    assert.deepEqual(
        optional.checks.map((check) => check.label),
        ['Email', 'Password', 'Location'],
    );
    assert.equal(
        accountVerification({ ...ready, latitude: '' }, false).verified,
        false,
    );
    assert.equal(
        accountVerification({ ...ready, latitude: 0, longitude: 0 }, false)
            .verified,
        true,
    );
    assert.equal(accountVerification(ready, true).verified, false);
    assert.equal(
        accountVerification({ ...ready, role: 'admin' }, false).verified,
        false,
    );
    assert.equal(
        accountVerification({ ...ready, is_verified: false }, false).verified,
        false,
    );
});

void test('verification details expose only outstanding requirements and never authentication material', () => {
    const { checks, verified } = accountVerification(
        {
            ...account,
            email_verified_at: '2026-12-27',
            password_set_at: '2026-12-27',
            latitude: null,
        },
        false,
    );
    const html = renderToStaticMarkup(
        React.createElement(VerificationSummary, { verified, checks }),
    );

    assert.match(html, /Not Verified/);
    assert.match(html, /latitude and longitude/);
    assert.doesNotMatch(
        html,
        /Email verification is pending|has not established|NEVER-RENDER|profile picture/,
    );
});

void test('activation control is a read-only label without an authorized callback', () => {
    const readOnly = renderToStaticMarkup(
        React.createElement(AccountActivation, {
            name: 'Worker',
            status: 'active',
        }),
    );
    const editable = renderToStaticMarkup(
        React.createElement(AccountActivation, {
            name: 'Worker',
            status: 'deactivated',
            onChange: () => {},
        }),
    );

    assert.doesNotMatch(readOnly, /<button|role="switch"/);
    assert.match(editable, /role="switch"/);
    assert.match(editable, /aria-checked="false"/);
    assert.match(editable, /Deactivated/);
    assert.doesNotMatch(editable, /Sign-in blocked/);
});

void test('status summary cards default to All Users and display formatted backend totals', () => {
    const props = {
        counts: {
            statuses: {
                all: 1027,
                active: 1010,
                deactivated: 17,
                verified: 1007,
                not_verified: 20,
            },
            roles: {},
            all_roles: 0,
        },
        status: '',
        loading: false,
        onStatus: () => {},
    };
    const html = renderToStaticMarkup(
        React.createElement(AccountStatusSummary, props),
    );
    const buttons = html.match(/<button[^>]*>[\s\S]*?<\/button>/g);

    assert.equal(buttons.length, 5);
    assert.match(buttons[0], /aria-pressed="true"/);
    assert.match(buttons[0], /All Users/);
    assert.match(buttons[0], /1,027/);
    assert.match(buttons[0], /bg-white\/15/);
    assert.doesNotMatch(buttons[0], /\(1,027\)/);
    assert.match(buttons[0], /whitespace-nowrap/);
    assert.match(buttons[1], /lucide-badge-check/);
    assert.match(buttons[2], /lucide-circle-alert/);
    for (const [index, label] of [
        'All Users',
        'Verified',
        'Not Verified',
        'Active',
        'Deactivated',
    ].entries())
        assert.ok(buttons[index].includes(label));
    assert.match(buttons[3], /1,010/);
});

void test('role chips retain authorized role counts without duplicating status controls', () => {
    const props = {
        counts: {
            statuses: {},
            roles: { outside_worker: 11, delivery_staff: 1007 },
            all_roles: 1018,
        },
        roles: [
            { value: 'outside_worker', label: 'Worker' },
            { value: 'delivery_staff', label: 'Delivery Staff' },
        ],
        role: '',
        loading: false,
        onRole: () => {},
    };
    const html = renderToStaticMarkup(
        React.createElement(AccountFilterChips, props),
    );

    assert.match(html, /All roles/);
    assert.match(html, /Delivery Driver/);
    assert.doesNotMatch(
        html,
        /All Users|Not Verified|Deactivated|Admin|Manager|Supervisor|<select|checkbox/,
    );
});

void test('summary and role filter callbacks select exactly the requested facet', () => {
    let status;
    let role;
    const summary = AccountStatusSummary({
        counts: { statuses: {}, roles: {}, all_roles: 0 },
        status: '',
        loading: false,
        onStatus: (value) => {
            status = value;
        },
    });
    const chips = AccountFilterChips({
        counts: { statuses: {}, roles: {}, all_roles: 0 },
        roles: [{ value: 'outside_worker', label: 'Worker' }],
        role: '',
        loading: false,
        onRole: (value) => {
            role = value;
        },
    });
    summary.props.children[2].props.onClick();
    chips.props.children.props.children[1][0].props.onClick();

    assert.equal(status, 'not_verified');
    assert.equal(role, 'outside_worker');
});

void test('external search action switches to a search-only reset for the applied query', () => {
    const initial = renderToStaticMarkup(
        React.createElement(AccountSearchInput, {
            value: '',
            appliedValue: '',
            loading: false,
            onChange: () => {},
            onClear: () => {},
        }),
    );
    const searched = renderToStaticMarkup(
        React.createElement(AccountSearchInput, {
            value: 'Renuka',
            appliedValue: 'Renuka',
            loading: false,
            onChange: () => {},
            onClear: () => {},
        }),
    );

    assert.match(initial, /type="submit"[^>]*aria-label="Search accounts"/);
    assert.doesNotMatch(initial, /aria-label="Clear search"/);
    assert.match(searched, /aria-label="Clear search"/);
    assert.match(searched, /title="Clear search only"/);
    assert.doesNotMatch(searched, /type="reset"/);
});

void test('search reset invokes its own callback without a global filter reset', () => {
    let value = '';
    let clears = 0;
    const tree = AccountSearchInput({
        value: 'Renuka',
        appliedValue: 'Renuka',
        loading: false,
        onChange: (next) => {
            value = next;
        },
        onClear: () => {
            clears++;
        },
    });
    tree.props.children[0].props.onChange({ target: { value: 'Kusum' } });
    tree.props.children[1].props.onClick();

    assert.equal(value, 'Kusum');
    assert.equal(clears, 1);
    assert.equal(tree.props.children[1].props.type, 'button');
});

void test('editing an applied query switches the external action back to search', () => {
    const html = renderToStaticMarkup(
        React.createElement(AccountSearchInput, {
            value: 'Kusum',
            appliedValue: 'Renuka',
            loading: false,
            onChange: () => {},
            onClear: () => {},
        }),
    );

    assert.match(html, /type="submit"[^>]*aria-label="Search accounts"/);
    assert.doesNotMatch(html, /aria-label="Clear search"/);
});
