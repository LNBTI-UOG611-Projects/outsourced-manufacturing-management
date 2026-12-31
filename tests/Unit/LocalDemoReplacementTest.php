<?php

use App\Actions\ReplaceLocalDemoIdentities;
use Illuminate\Database\Connection;

function replacementExample(): array
{
    $id = static fn (int $i): string => sprintf('00000000-0000-4000-8000-%012d', $i);
    $local = [];
    for ($i = 101; $i <= 106; $i++) {
        $local[] = ['user_id' => $id($i), 'account_status' => 'active'];
    }
    $source = array_fill_keys(['system_users', 'company_staff', 'admins', 'managers', 'supervisors', 'delivery_staff', 'outside_workers', 'worker_qualifications', 'net_types', 'zones'], []);
    foreach (['admin', 'manager', 'supervisor', 'supervisor', 'delivery_staff', 'delivery_staff', ...array_fill(0, 9, 'outside_worker')] as $index => $role) {
        $user = ['user_id' => $id($index + 1), 'email' => 'synthetic'.$index.'@example.com', 'role' => $role];
        $source['system_users'][] = $user;
        $source[match ($role) {
            'admin' => 'admins', 'manager' => 'managers', 'supervisor' => 'supervisors', 'delivery_staff' => 'delivery_staff', default => 'outside_workers'
        }][] = ['user_id' => $user['user_id']];
        if ($role !== 'admin') {
            $source['company_staff'][] = ['user_id' => $user['user_id'], 'employee_code' => 'SYN'.$index, 'nic' => 'SYN-NIC'.$index, 'contact_no' => 'SYN-PHONE'.$index];
        }
    }
    for ($i = 1; $i <= 4; $i++) {
        $source['net_types'][] = ['net_type_id' => $id($i + 200), 'type_name' => 'Synthetic Net '.$i];
    }
    for ($i = 1; $i <= 2; $i++) {
        $source['zones'][] = ['zone_id' => $id($i + 300), 'zone_name' => 'Synthetic Zone '.$i];
    }
    foreach ($source['outside_workers'] as $index => $worker) {
        foreach ([0, 1] as $net) {
            $source['worker_qualifications'][] = ['qualification_id' => $id(400 + $index * 2 + $net), 'outside_worker_id' => $worker['user_id'], 'net_type_id' => $source['net_types'][$net]['net_type_id'], 'weekly_capacity' => 25];
        }
    }

    return [$local, $source];
}

test('explicit demo replacement preserves unknown legacy establishment until approved deletion', function () {
    [$local, $source] = replacementExample();
    $plan = (new ReplaceLocalDemoIdentities(array_column($local, 'user_id')))->upgradePlan($local, $source);
    expect($plan['users'])->toHaveCount(6);
    foreach ($plan['users'] as $user) {
        expect($user)->toBe(['account_status' => 'active', 'password_set_at' => null]);
    }
});

test('demo replacement rejects an unapproved local UUID', function () {
    [$local, $source] = replacementExample();
    (new ReplaceLocalDemoIdentities(array_slice(array_column($local, 'user_id'), 1)))->upgradePlan($local, $source);
})->throws(RuntimeException::class);

test('demo replacement rejects duplicate source emails', function () {
    [$local, $source] = replacementExample();
    $source['system_users'][1]['email'] = $source['system_users'][0]['email'];
    (new ReplaceLocalDemoIdentities(array_column($local, 'user_id')))->upgradePlan($local, $source);
})->throws(RuntimeException::class);

test('demo replacement rejects qualifications with missing masters', function () {
    [$local, $source] = replacementExample();
    $source['worker_qualifications'][0]['net_type_id'] = 'not-a-source-master';
    (new ReplaceLocalDemoIdentities(array_column($local, 'user_id')))->upgradePlan($local, $source);
})->throws(RuntimeException::class);

test('demo replacement rejects incorrect source role profiles', function () {
    [$local, $source] = replacementExample();
    $source['managers'][0]['user_id'] = $source['admins'][0]['user_id'];
    (new ReplaceLocalDemoIdentities(array_column($local, 'user_id')))->upgradePlan($local, $source);
})->throws(RuntimeException::class);

test('direct demo replacement cannot authorize a protected database', function () {
    [$local, $source] = replacementExample();
    (new ReplaceLocalDemoIdentities(array_column($local, 'user_id')))->replace(Mockery::mock(Connection::class), $source);
})->throws(RuntimeException::class);
