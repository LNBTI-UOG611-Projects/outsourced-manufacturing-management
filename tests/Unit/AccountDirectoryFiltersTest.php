<?php

use App\Accounts\AccountDirectory;
use App\Accounts\AccountDirectoryFilters;
use App\Models\User;
use Illuminate\Database\ConnectionResolver;
use Illuminate\Database\PostgresConnection;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

uses(TestCase::class);

function directoryFacetGroups(): Collection
{
    return collect([
        ['admin', 'active', false, 2], ['manager', 'active', true, 3],
        ['supervisor', 'deactivated', true, 4], ['delivery_staff', 'active', true, 1000],
        ['outside_worker', 'active', false, 5], ['outside_worker', 'deactivated', false, 6], ['delivery_staff', 'deactivated', false, 7],
    ])->map(fn (array $row): object => (object) ['role' => $row[0], 'account_status' => $row[1], 'directory_verified' => $row[2], 'total' => $row[3]]);
}

test('default All Users facets count every authorized result rather than one page', function () {
    DB::shouldReceive('connection')->never();

    $counts = (new AccountDirectoryFilters)->counts(directoryFacetGroups(), ['admin', 'manager', 'supervisor', 'delivery_staff', 'outside_worker'], '', '');

    expect($counts['statuses'])->toBe(['all' => 1027, 'active' => 1010, 'deactivated' => 17, 'verified' => 1007, 'not_verified' => 20]);
    expect($counts['all_roles'])->toBe(1027);
    expect($counts['roles']['delivery_staff'])->toBe(1007);
});

test('status facets retain selected role and role facets retain selected status', function () {
    DB::shouldReceive('connection')->never();

    $counts = (new AccountDirectoryFilters)->counts(directoryFacetGroups(), ['admin', 'manager', 'supervisor', 'delivery_staff', 'outside_worker'], 'outside_worker', 'verified');

    expect($counts['statuses'])->toBe(['all' => 11, 'active' => 5, 'deactivated' => 6, 'verified' => 0, 'not_verified' => 11]);
    expect($counts['roles'])->toBe(['admin' => 0, 'manager' => 3, 'supervisor' => 4, 'delivery_staff' => 1000, 'outside_worker' => 0]);
    expect($counts['all_roles'])->toBe(1007);
});

test('counts never expose unauthorized roles and activation remains independent of verification', function () {
    DB::shouldReceive('connection')->never();

    $counts = (new AccountDirectoryFilters)->counts(directoryFacetGroups(), ['outside_worker', 'delivery_staff'], '', 'deactivated');

    expect(array_keys($counts['roles']))->toBe(['outside_worker', 'delivery_staff']);
    expect($counts['roles'])->toBe(['outside_worker' => 6, 'delivery_staff' => 7]);
    expect($counts['statuses']['all'])->toBe(1018);
    expect($counts['statuses']['verified'])->toBe(1000);
    expect($counts['statuses']['not_verified'])->toBe(18);
});

test('empty authorized scopes retain zero counts without inventing other roles', function () {
    DB::shouldReceive('connection')->never();

    $counts = (new AccountDirectoryFilters)->counts(collect(), ['outside_worker'], '', '');

    expect($counts['statuses'])->toBe(['all' => 0, 'active' => 0, 'deactivated' => 0, 'verified' => 0, 'not_verified' => 0]);
    expect($counts['roles'])->toBe(['outside_worker' => 0]);
});

test('combined directory filters preserve scope and search, apply before pagination and aggregate only scalars', function () {
    config(['onboarding.profile_photo_required' => false]);
    $original = User::getConnectionResolver();
    $connection = new PostgresConnection(fn () => throw new RuntimeException('This query-construction test must never connect.'), 'iomdms_test', '', ['driver' => 'pgsql']);
    $resolver = new ConnectionResolver(['pgsql' => $connection]);
    $resolver->setDefaultConnection('pgsql');
    User::setConnectionResolver($resolver);
    try {
        $base = AccountDirectory::query()->whereIn('system_users.role', ['outside_worker', 'delivery_staff'])->where('system_users.name', 'ilike', '%Literal%');
        $aggregate = Mockery::mock(Builder::class);
        $captured = '';
        DB::shouldReceive('query')->once()->andReturn($aggregate);
        $aggregate->shouldReceive('fromSub')->once()->withArgs(function ($query, string $alias) use (&$captured): bool {
            $captured = $query->toSql();

            return $alias === 'directory' && $query->getBindings() === ['outside_worker', 'delivery_staff', '%Literal%'];
        })->andReturnSelf();
        $aggregate->shouldReceive('select')->once()->with(['role', 'account_status', 'directory_verified'])->andReturnSelf();
        $aggregate->shouldReceive('selectRaw')->once()->with('count(*) AS total')->andReturnSelf();
        $aggregate->shouldReceive('groupBy')->once()->andReturnSelf();
        $aggregate->shouldReceive('get')->once()->andReturn(collect());

        $result = (new AccountDirectoryFilters)->apply($base, ['role' => 'outside_worker', 'status' => 'not_verified'], ['outside_worker', 'delivery_staff']);

        expect($captured)->toContain('directory_verified', 'latitude', 'longitude', 'email_verified_at', 'password_set_at')->not->toContain('password_hash', 'two_factor_secret', 'limit');
        expect($result['query']->toSql())->toContain('NOT COALESCE', 'AS is_verified')->not->toContain('limit');
        expect($result['query']->getBindings())->toBe(['outside_worker', 'delivery_staff', '%Literal%', 'outside_worker']);
        expect($base->getBindings())->toBe(['outside_worker', 'delivery_staff', '%Literal%']);
    } finally {
        User::setConnectionResolver($original);
    }
});
