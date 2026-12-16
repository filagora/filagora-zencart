<?php

declare(strict_types=1);

use Filagora\Entitlements\Models\UserEntitlementGrant;
use Filagora\Plugins\Enums\ModerationAction;
use Filagora\Plugins\Enums\PluginStatus;
use Filagora\Plugins\Exceptions\ReleaseRefused;
use Filagora\Plugins\Models\PluginType;
use Filagora\Plugins\Release\ReleaseInput;
use Filagora\Plugins\Services\Moderation;
use Filagora\Plugins\Services\Releases;
use Filagora\ZenCart\Enums\Encapsulated;
use Filagora\ZenCart\Models\Plugin;
use Filagora\ZenCart\Models\ZcVersion;
use Filagora\ZenCart\Plugins\ManifestPluginId;
use Filagora\ZenCart\Tests\Support\TestUser;
use Filagora\ZenCart\Tests\Support\Zips;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    Storage::fake('local');
    config(['filagora-plugins.storage.disk' => 'local', 'filagora-plugins.mail.enabled' => false]);
});

function grantKey(TestUser $user, string $key): TestUser
{
    UserEntitlementGrant::create(['user_id' => $user->id, 'entitlement_key' => $key, 'grant_type' => 'manual']);

    return $user;
}

function uploader(bool $autoPublish = true): TestUser
{
    $user = TestUser::make('Ada');

    return $autoPublish ? grantKey($user, 'operator.plugin.auto_publish') : $user;
}

function uploadInput(array $entries, string $version = '1.0.0', array $extra = []): ReleaseInput
{
    return new ReleaseInput($version, Zips::upload($entries), 'Changes', false, $extra);
}

function submitNew(TestUser $user, ReleaseInput $input, string $name = 'Skynet Scanner')
{
    $type = PluginType::firstOrCreate(['slug' => 'plugin'], ['name' => 'Plugin']);

    return app(Releases::class)->submitPlugin($user, ['name' => $name, 'plugin_type_id' => $type->id], $input);
}

function refusedWithDetail(callable $callback): string
{
    try {
        $callback();
    } catch (ReleaseRefused $refused) {
        return $refused->getMessage();
    }

    throw new RuntimeException('Expected a refusal.');
}

function archiveOf($release): string
{
    return Storage::disk('local')->path($release->zip_path);
}

it('stores the encapsulated flag, version folder, install folder and Zen Cart versions of an upload', function () {
    $v210 = ZcVersion::create(['version' => 'v2.1.0']);
    $v220 = ZcVersion::create(['version' => 'v2.2.0']);

    $release = submitNew(uploader(), uploadInput(Zips::encapsulated('skynet_scanner', 'v1.0.0'), '1.0.0', ['encapsulated' => 'yes', 'zc_versions' => [$v210->id, $v220->id]]));

    expect($release->encapsulated)->toBe(Encapsulated::YES)
        ->and($release->version_folder)->toBe('v1.0.0')
        ->and($release->zcVersions->pluck('version')->sort()->values()->all())->toBe(['v2.1.0', 'v2.2.0'])
        ->and($release->plugin->zip_root)->toBe('skynet_scanner');
});

it('writes the plugin\'s id into the manifest when an author who may publish uploads, and records the changed file', function () {
    $release = submitNew(uploader(), uploadInput(Zips::encapsulated('skynet_scanner'), '1.0.0', ['encapsulated' => 'yes']));
    $path = archiveOf($release);

    expect($release->status)->toBe(PluginStatus::ACTIVE)
        ->and((new ManifestPluginId)->read($path))->toBe($release->plugin->id)
        ->and($release->zip_size)->toBe(filesize($path))
        ->and($release->checksum_sha256)->toBe(hash_file('sha256', $path));
});

it('uses the old library id for the manifest when the plugin has one', function () {
    $author = uploader();
    $first = submitNew($author, uploadInput(Zips::encapsulated('skynet_scanner'), '1.0.0', ['encapsulated' => 'yes']));
    Plugin::whereKey($first->plugin_id)->update(['legacy_vbulletin_file_id' => 2431]);

    $second = app(Releases::class)->submitRelease($author, Plugin::find($first->plugin_id), uploadInput(Zips::encapsulated('skynet_scanner', 'v1.1.0'), '1.1.0', ['encapsulated' => 'yes']));

    expect((new ManifestPluginId)->read(archiveOf($second)))->toBe(2431);
});

it('leaves the archive alone while the release waits for review, and stamps it on approval', function () {
    $release = submitNew(uploader(autoPublish: false), uploadInput(Zips::encapsulated('skynet_scanner'), '1.0.0', ['encapsulated' => 'yes']));
    $path = archiveOf($release);
    $checksum = $release->checksum_sha256;

    expect($release->status)->toBe(PluginStatus::MODERATED)
        ->and((new ManifestPluginId)->read($path))->toBe(0);

    $moderator = grantKey(TestUser::make('Mo'), 'operator.plugin.moderate');
    app(Moderation::class)->moderateRelease($moderator, $release->plugin, $release, ModerationAction::APPROVE);

    expect((new ManifestPluginId)->read($path))->toBe($release->plugin->id)
        ->and($release->refresh()->checksum_sha256)->not->toBe($checksum)
        ->and($release->checksum_sha256)->toBe(hash_file('sha256', $path));
});

it('stamps the new archive when the file of a live release is replaced', function () {
    $release = submitNew(uploader(), uploadInput(Zips::encapsulated('skynet_scanner'), '1.0.0', ['encapsulated' => 'yes']));
    $moderator = grantKey(TestUser::make('Mo'), 'operator.plugin.moderate');

    $replaced = app(Releases::class)->replaceFile($moderator, $release, Zips::upload(Zips::encapsulated('skynet_scanner')));
    $path = archiveOf($replaced);

    expect((new ManifestPluginId)->read($path))->toBe($replaced->plugin->id)
        ->and($replaced->encapsulated)->toBe(Encapsulated::YES)
        ->and($replaced->version_folder)->toBe('v1.0.0')
        ->and($replaced->checksum_sha256)->toBe(hash_file('sha256', $path))
        ->and($replaced->zip_size)->toBe(filesize($path));
});

it('refuses a replacement file whose version folder or install folder does not match', function () {
    $release = submitNew(uploader(), uploadInput(Zips::encapsulated('skynet_scanner'), '1.0.0', ['encapsulated' => 'yes']));
    $moderator = grantKey(TestUser::make('Mo'), 'operator.plugin.moderate');

    expect(refusedWithDetail(fn () => app(Releases::class)->replaceFile($moderator, $release, Zips::upload(Zips::encapsulated('skynet_scanner', 'v2.0.0')))))->toContain('version folder')
        ->and(refusedWithDetail(fn () => app(Releases::class)->replaceFile($moderator, $release, Zips::upload(Zips::encapsulated('other_folder')))))->toContain('install folder');
});

it('does not touch stored archives when stamping is switched off', function () {
    config(['filagora-zencart.plugins.stamp_manifest_id' => false]);

    $release = submitNew(uploader(), uploadInput(Zips::encapsulated('skynet_scanner'), '1.0.0', ['encapsulated' => 'yes']));

    expect((new ManifestPluginId)->read(archiveOf($release)))->toBe(0);
});

it('leaves an archive with no pluginId in its manifest as it was uploaded', function () {
    $release = submitNew(uploader(), uploadInput(['zc_plugins/w/v1.0.0/manifest.php' => '<?php return [];'], '1.0.0', ['encapsulated' => 'yes']));

    expect($release->checksum_sha256)->toBe(hash_file('sha256', archiveOf($release)));
});

it('refuses a version that is not the version folder in the archive, and stores nothing', function () {
    $message = refusedWithDetail(fn () => submitNew(uploader(), uploadInput(Zips::encapsulated('skynet_scanner', 'v1.0.1'), '1.0.2', ['encapsulated' => 'yes'])));

    expect($message)->toContain('does not match the version folder')->toContain('1.0.2')->toContain('1.0.1')
        ->and(Plugin::count())->toBe(0);
});

it('accepts a version folder written differently from the typed version when they are the same version', function () {
    $release = submitNew(uploader(), uploadInput(Zips::encapsulated('skynet_scanner', 'V1.0.0'), 'v1.0.0', ['encapsulated' => 'yes']));

    expect($release->version_folder)->toBe('V1.0.0');
});

it('refuses an install folder another plugin already uses', function () {
    submitNew(uploader(), uploadInput(Zips::encapsulated('skynet_scanner'), '1.0.0', ['encapsulated' => 'yes']), 'First');

    $message = refusedWithDetail(fn () => submitNew(uploader(), uploadInput(Zips::encapsulated('skynet_scanner'), '1.0.0', ['encapsulated' => 'yes']), 'Second'));

    expect($message)->toContain('already used by another plugin')->and(Plugin::count())->toBe(1);
});

it('keeps a plugin\'s later releases in the install folder it already has', function () {
    $author = uploader();
    $first = submitNew($author, uploadInput(Zips::encapsulated('skynet_scanner'), '1.0.0', ['encapsulated' => 'yes']));

    $message = refusedWithDetail(fn () => app(Releases::class)->submitRelease($author, Plugin::find($first->plugin_id), uploadInput(Zips::encapsulated('other_folder', 'v1.1.0'), '1.1.0', ['encapsulated' => 'yes'])));

    expect($message)->toContain('keep the existing install folder "skynet_scanner"');
});

it('refuses an encapsulated archive whose layout is ambiguous', function () {
    $message = refusedWithDetail(fn () => submitNew(uploader(), uploadInput(Zips::encapsulated('one') + Zips::encapsulated('two'), '1.0.0', ['encapsulated' => 'yes'])));

    expect($message)->toContain('must resolve to one install folder')->toContain('ambiguous');
});

it('does not look inside an archive that is not encapsulated, or whose layout is not known', function (string $flag) {
    $release = submitNew(uploader(), uploadInput(['readme.txt' => 'x', 'other/a.php' => 'y'], '1.0.0', ['encapsulated' => $flag]));

    expect($release->encapsulated->value)->toBe($flag)
        ->and($release->version_folder)->toBeNull()
        ->and($release->plugin->zip_root)->toBeNull();
})->with(['no', 'unknown']);

it('takes an upload that says nothing about it as unknown', function () {
    $release = submitNew(uploader(), uploadInput(['readme.txt' => 'x']));

    expect($release->encapsulated)->toBe(Encapsulated::UNKNOWN);
});

it('refuses a flag that is not yes, no or unknown', function () {
    expect(refusedWithDetail(fn () => submitNew(uploader(), uploadInput(['readme.txt' => 'x'], '1.0.0', ['encapsulated' => 'maybe']))))->toContain('yes, no or unknown');
});

it('refuses a Zen Cart version that does not exist, and stores nothing', function () {
    $real = ZcVersion::create(['version' => 'v2.1.0']);

    $message = refusedWithDetail(fn () => submitNew(uploader(), uploadInput(['readme.txt' => 'x'], '1.0.0', ['zc_versions' => [$real->id, 999]])));

    expect($message)->toContain('does not exist')->and(Plugin::count())->toBe(0);
});

it('counts a Zen Cart version chosen twice once', function () {
    $v = ZcVersion::create(['version' => 'v2.1.0']);

    $release = submitNew(uploader(), uploadInput(['readme.txt' => 'x'], '1.0.0', ['zc_versions' => [$v->id, (string) $v->id]]));

    expect($release->zcVersions)->toHaveCount(1);
});

/** A release from someone who waits for review, of an archive that installs under `$root`. */
function waitingUpload(string $root, string $name = 'Waiting')
{
    return submitNew(uploader(autoPublish: false), uploadInput(Zips::encapsulated($root), '1.0.0', ['encapsulated' => 'yes']), $name);
}

function decide($release, ModerationAction $action = ModerationAction::APPROVE): void
{
    app(Moderation::class)->moderateRelease(grantKey(TestUser::make('Mo'.uniqid()), 'operator.plugin.moderate'), $release->plugin, $release, $action, 'Decided');
}

it('gives a plugin its install folder only when a release of it goes live', function () {
    $release = waitingUpload('later');

    expect($release->plugin->zip_root)->toBeNull();

    decide($release);

    expect($release->plugin->refresh()->zip_root)->toBe('later');
});

it('leaves the install folder free when a release is rejected', function () {
    $release = waitingUpload('refused');

    decide($release, ModerationAction::REJECT_PERMANENTLY);

    expect($release->plugin->refresh()->zip_root)->toBeNull()
        ->and(submitNew(uploader(), uploadInput(Zips::encapsulated('refused'), '1.0.0', ['encapsulated' => 'yes']), 'Genuine')->plugin->zip_root)->toBe('refused');
});

it('gives the folder when staff set the release live from the list', function () {
    $release = waitingUpload('listed');

    $release->update(['status' => PluginStatus::ACTIVE]);

    expect($release->plugin->refresh()->zip_root)->toBe('listed');
});

it('does not let a plugin that is waiting or rejected hold a folder against others', function (PluginStatus $status) {
    $release = submitNew(uploader(), uploadInput(['readme.txt' => 'x']), 'First');
    $stale = Plugin::forceCreate(['name' => 'Stale', 'slug' => 'stale', 'plugin_type_id' => $release->plugin->plugin_type_id, 'status' => $status, 'zip_root' => 'held']);

    $taken = submitNew(uploader(), uploadInput(Zips::encapsulated('held'), '1.0.0', ['encapsulated' => 'yes']), 'Genuine');

    expect($taken->plugin->zip_root)->toBe('held')->and($stale->refresh()->zip_root)->toBeNull();
})->with([PluginStatus::MODERATED, PluginStatus::REJECTED_FINAL]);

it('does not give a plugin an install folder that another live plugin took while it waited', function () {
    $release = waitingUpload('contested');
    Plugin::forceCreate(['name' => 'Taker', 'slug' => 'taker', 'plugin_type_id' => $release->plugin->plugin_type_id, 'status' => PluginStatus::ACTIVE, 'zip_root' => 'contested']);

    decide($release);

    expect($release->plugin->refresh()->zip_root)->toBeNull();
});

it('refuses an upload with a PHP file that does not parse, naming the file and line', function () {
    $broken = "<?php\n\$a = 1;\n\$b = '1/4' ' : ' . \"x\";\n";

    $detail = refusedWithDetail(fn () => submitNew(uploader(), uploadInput(['includes/classes/scale.php' => $broken, 'readme.txt' => 'hello'])));

    expect($detail)->toContain('do not parse')
        ->and($detail)->toContain('includes/classes/scale.php line 3')
        ->and(Plugin::count())->toBe(0);
});

it('accepts valid PHP, other file types that only look broken, and files too big to check', function () {
    $valid = "<?php\nnamespace A;\nfinal class B { public function c(): string { return \"x\"; } }\n";
    $input = uploadInput([
        'includes/classes/b.php' => $valid,
        'readme.txt' => '<?php this is only text',
        'docs/example.md' => "```php\n\$a = ;\n```",
        'zc_plugins/x/v1/manifest.php' => "<?php\nreturn ['pluginVersion' => 'v1'];\n",
    ]);

    expect(submitNew(uploader(), $input)->status)->toBe(PluginStatus::ACTIVE);
});

it('lists the first broken files and counts the rest', function () {
    $entries = [];

    foreach (range(1, 5) as $i) {
        $entries["file{$i}.php"] = "<?php\n\$x = ;\n";
    }

    $detail = refusedWithDetail(fn () => submitNew(uploader(), uploadInput($entries)));

    expect($detail)->toContain('file1.php line 2')->toContain('file3.php line 2')->not->toContain('file4.php')->toContain('and 2 more');
});

it('lets a broken PHP file through when the check is switched off', function () {
    config(['filagora-zencart.plugins.refuse_php_syntax_errors' => false]);

    expect(submitNew(uploader(), uploadInput(['broken.php' => "<?php\n\$x = ;\n"]))->status)->toBe(PluginStatus::ACTIVE);
});
