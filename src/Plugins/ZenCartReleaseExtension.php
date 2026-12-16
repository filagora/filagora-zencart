<?php

declare(strict_types=1);

namespace Filagora\ZenCart\Plugins;

use Filagora\Plugins\Contracts\ReleaseExtension;
use Filagora\Plugins\Enums\ReleaseRefusal;
use Filagora\Plugins\Exceptions\ReleaseRefused;
use Filagora\Plugins\Models\Plugin;
use Filagora\Plugins\Models\PluginRelease;
use Filagora\Plugins\Release\ReleaseInput;
use Filagora\Plugins\Support\PluginVersion;
use Filagora\ZenCart\CacheSync\PushVersioncheckCache;
use Filagora\ZenCart\Enums\Encapsulated;
use Filagora\ZenCart\Models\ZcVersion;

/**
 * What a Zen Cart plugin upload adds. The submitter says whether the archive is encapsulated and
 * which Zen Cart versions it works with (`encapsulated` and `zc_versions` in the input's extra
 * values). For an encapsulated archive the install folder must be one the archive makes plain and
 * that no other plugin uses, and the version folder inside it must be the version typed: deployed
 * carts compare that folder against the version check, so a mismatch would mislead every install.
 */
final class ZenCartReleaseExtension implements ReleaseExtension
{
    public function __construct(private readonly ZipInspector $zip, private readonly InstallFolders $folders, private readonly PhpSyntaxCheck $syntax) {}

    public function prepare(?Plugin $plugin, ReleaseInput $input, string $canonicalVersion): array
    {
        $encapsulated = $this->encapsulated($input);
        $this->assertVersionsExist($this->zcVersionIds($input));
        $this->assertPhpParses($input);

        if ($encapsulated !== Encapsulated::YES) {
            return ['encapsulated' => $encapsulated, 'version_folder' => null];
        }

        $inspection = $this->zip->inspect($input->file->getRealPath() ?: $input->file->getPathname());
        $root = $inspection['root'];

        if ($root === null) {
            throw $this->refuse('An encapsulated plugin archive must resolve to one install folder. '.$inspection['reason']);
        }

        $existing = $this->zip->normalizeRoot($plugin?->getAttribute('zip_root'));

        if ($existing !== null && $existing !== $root) {
            throw $this->refuse('Encapsulated releases of this plugin must keep the existing install folder "'.$existing.'".');
        }

        if ($this->folders->claimedByAnother($plugin, $root)) {
            throw $this->refuse('The install folder "'.$root.'" is already used by another plugin.');
        }

        $folder = $inspection['version_folder'];

        if ($folder !== null && PluginVersion::canonical($folder) !== $canonicalVersion) {
            throw $this->refuse('The version typed ('.$canonicalVersion.') does not match the version folder in the archive ('.(PluginVersion::canonical($folder) ?? $folder).').');
        }

        return ['encapsulated' => $encapsulated, 'version_folder' => $folder];
    }

    public function created(Plugin $plugin, PluginRelease $release, ReleaseInput $input): void
    {
        $ids = $this->zcVersionIds($input);

        if ($ids !== [] && method_exists($release, 'zcVersions')) {
            $release->zcVersions()->sync($ids);

            // The release was saved before its versions were stored, so the push that save queued
            // may have read it without them.
            PushVersioncheckCache::queueFor($plugin);
        }
    }

    private function encapsulated(ReleaseInput $input): Encapsulated
    {
        $value = $input->extra['encapsulated'] ?? Encapsulated::UNKNOWN->value;
        $value = $value instanceof Encapsulated ? $value : Encapsulated::tryFrom((string) $value);

        return $value ?? throw $this->refuse('Say whether the archive is encapsulated: yes, no or unknown.');
    }

    /**
     * Refuse an archive with a PHP file that does not parse, naming the first few so the author can
     * fix them. `plugins.refuse_php_syntax_errors` switches it off.
     */
    private function assertPhpParses(ReleaseInput $input): void
    {
        if (! config('filagora-zencart.plugins.refuse_php_syntax_errors', true)) {
            return;
        }

        $errors = $this->syntax->errorsIn($input->file->getRealPath() ?: $input->file->getPathname());

        if ($errors === []) {
            return;
        }

        $listed = array_map(
            fn (array $error): string => $error['file'].' line '.$error['line'].': '.mb_strimwidth($error['message'], 0, 160, '…'),
            array_slice($errors, 0, 3),
        );
        $more = count($errors) > 3 ? ' and '.(count($errors) - 3).' more' : '';

        throw $this->refuse('The archive has PHP files that do not parse (php -l fails): '.implode('; ', $listed).$more.'. Fix them and upload again.');
    }

    /**
     * @return list<int>
     */
    private function zcVersionIds(ReleaseInput $input): array
    {
        return array_values(array_unique(array_map('intval', (array) ($input->extra['zc_versions'] ?? []))));
    }

    /**
     * @param  list<int>  $ids
     */
    private function assertVersionsExist(array $ids): void
    {
        if ($ids !== [] && ZcVersion::query()->whereKey($ids)->count() !== count($ids)) {
            throw $this->refuse('One of the Zen Cart versions chosen does not exist.');
        }
    }

    private function refuse(string $detail): ReleaseRefused
    {
        return new ReleaseRefused(ReleaseRefusal::REJECTED_BY_EXTENSION, $detail);
    }
}
