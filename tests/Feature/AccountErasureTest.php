<?php

declare(strict_types=1);

use Filagora\Compliance\Models\PrivacyRequest;
use Filagora\Compliance\Services\PersonalDataExport;
use Filagora\Compliance\Services\PrivacyRequests;
use Filagora\Core\Support\Tables;
use Filagora\ZenCart\Tests\Support\TestUser;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Everything an account leaves in the site's own tables: an API key, a role, contacts both ways,
 * its own notifications and the ones another member got about it.
 */
function accountWithTraces(TestUser $user, TestUser $friend, string $label): void
{
    $now = now();
    $class = $user->getMorphClass();
    DB::table(Tables::name('personal_access_tokens'))->insert(['tokenable_type' => $class, 'tokenable_id' => $user->id, 'name' => "key of {$label}", 'token' => hash('sha256', "secret {$label}"), 'abilities' => '["plugins:read"]', 'created_at' => $now]);
    $role = DB::table(Tables::name('roles'))->where('name', 'super_admin')->value('id')
        ?? DB::table(Tables::name('roles'))->insertGetId(['name' => 'super_admin', 'guard_name' => 'web']);
    DB::table(Tables::name('model_has_roles'))->insert(['role_id' => $role, 'model_type' => $class, 'model_id' => $user->id]);
    DB::table(Tables::name('contacts'))->insert([
        ['user_id' => $user->id, 'contact_user_id' => $friend->id, 'created_at' => $now],
        ['user_id' => $friend->id, 'contact_user_id' => $user->id, 'created_at' => $now],
    ]);

    foreach ([[$user->id, $friend->id, "to {$label}"], [$friend->id, $user->id, "about {$label}"]] as [$to, $actor, $title]) {
        DB::table(Tables::name('notifications'))->insert(['id' => (string) Str::uuid(), 'type' => 'bell', 'notifiable_type' => $class, 'notifiable_id' => $to, 'data' => json_encode(['title' => $title, 'actor_id' => $actor]), 'created_at' => $now]);
    }
}

/**
 * @return list<string>
 */
function notificationTitles(): array
{
    return DB::table(Tables::name('notifications'))->pluck('data')
        ->map(fn (string $data): string => json_decode($data, true)['title'])->sort()->values()->all();
}

it('leaves an erased account no key, role, contact or notification, and touches nobody else', function () {
    $member = TestUser::make('Member');
    $other = TestUser::make('Other');
    $friend = TestUser::make('Friend');
    accountWithTraces($member, $friend, 'member');
    accountWithTraces($other, $friend, 'other');

    $request = PrivacyRequest::create(['user_id' => $member->id, 'type' => 'erasure', 'request_details' => 'Please'])->refresh();
    app(PrivacyRequests::class)->fulfilErasure($request, TestUser::make('Officer'));

    expect(DB::table(Tables::name('personal_access_tokens'))->pluck('tokenable_id')->all())->toBe([$other->id])
        ->and(DB::table(Tables::name('model_has_roles'))->pluck('model_id')->all())->toBe([$other->id])
        ->and(DB::table(Tables::name('contacts'))->where('user_id', $member->id)->orWhere('contact_user_id', $member->id)->count())->toBe(0)
        ->and(DB::table(Tables::name('contacts'))->count())->toBe(2)
        ->and(notificationTitles())->toBe(['about other', 'to other']);
});

it('exports the account\'s contacts, notifications, keys and roles, without any key\'s secret', function () {
    $member = TestUser::make('Member');
    $friend = TestUser::make('Friend');
    accountWithTraces($member, $friend, 'member');
    accountWithTraces(TestUser::make('Other'), $friend, 'other');

    $export = app(PersonalDataExport::class)->build($member);

    expect($export)->toHaveKey('account')
        ->and(array_column($export['account']['contacts'], 'contact_user_id'))->toBe([$friend->id])
        ->and($export['account']['notifications'])->toHaveCount(1)
        ->and($export['account']['notifications'][0]['data']['title'])->toBe('to member')
        ->and($export['account']['api_keys'])->toHaveCount(1)
        ->and($export['account']['api_keys'][0])->toMatchArray(['name' => 'key of member', 'abilities' => ['plugins:read']])
        ->and($export['account']['roles'])->toBe(['super_admin'])
        ->and(json_encode($export))->not->toContain(hash('sha256', 'secret member'), 'key of other');
});

it('puts the profile fields in the export\'s user section', function () {
    $member = TestUser::make('Member');

    expect(config('filagora-compliance.exports.user_attributes'))
        ->toContain('id', 'email', 'username', 'biography', 'location', 'interests', 'occupation', 'user_title', 'signature', 'timezone')
        ->and(app(PersonalDataExport::class)->build($member)['user'])->toHaveKeys(['username', 'biography']);
});
