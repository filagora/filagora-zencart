<?php

declare(strict_types=1);

namespace Filagora\ZenCart\Plugins;

use Filagora\Plugins\Enums\PluginStatus;
use Filagora\Plugins\Models\Plugin;
use Filagora\Plugins\Models\PluginRelease;
use Filagora\Plugins\Support\Models;
use Filagora\ZenCart\CacheSync\PushVersioncheckCache;
use Filagora\ZenCart\Enums\Encapsulated;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Storage;

/**
 * Which plugin installs under which folder (`zip_root`). A plugin without one is given the folder
 * of its first encapsulated release to go live, by approval, at once, or by staff setting it live:
 * a release that is only waiting for review holds nothing. A plugin that is itself waiting or
 * rejected does not keep a folder from anyone else.
 *
 * Observes the release model.
 */
final class InstallFolders
{
    /** Plugin statuses whose folder is not yet, or no longer, theirs to keep. */
    private const NO_CLAIM = [PluginStatus::MODERATED, PluginStatus::REJECTED_FINAL];

    public function __construct(private readonly ZipInspector $zip) {}

    public function saved(PluginRelease $release): void
    {
        if ($release->status !== PluginStatus::ACTIVE || ! ($release->wasRecentlyCreated || $release->wasChanged('status'))) {
            return;
        }

        $encapsulated = $release->getAttribute('encapsulated');

        if (($encapsulated instanceof Encapsulated ? $encapsulated : Encapsulated::tryFrom((string) $encapsulated)) !== Encapsulated::YES) {
            return;
        }

        $plugin = $release->plugin()->first();

        if (! $plugin instanceof Plugin || $this->zip->normalizeRoot($plugin->getAttribute('zip_root')) !== null) {
            return;
        }

        $disk = Storage::disk((string) config('filagora-plugins.storage.disk'));

        if (! $disk->exists($release->zip_path)) {
            return;
        }

        $root = $this->zip->inspect($disk->path($release->zip_path))['root'];

        if ($root === null || $this->claimedByAnother($plugin, $root)) {
            return;
        }

        // The folder is unique in the database: one without a claim to it has to let it go first.
        foreach ($this->others($plugin, $root)->get() as $holder) {
            $this->setRoot($holder, null);
        }

        $this->setRoot($plugin, $root);
        $release->unsetRelation('plugin');

        PushVersioncheckCache::queueFor($plugin);
    }

    /**
     * Whether another plugin holds the folder and may keep it.
     */
    public function claimedByAnother(?Plugin $plugin, string $root): bool
    {
        return $this->others($plugin, $root)
            ->whereNotIn('status', array_map(static fn (PluginStatus $status): string => $status->value, self::NO_CLAIM))
            ->exists();
    }

    /**
     * @return Builder<Plugin>
     */
    private function others(?Plugin $plugin, string $root): Builder
    {
        return Models::class('plugin')::query()
            ->when($plugin !== null, fn ($query) => $query->whereKeyNot($plugin->getKey()))
            ->where('zip_root', $root);
    }

    private function setRoot(Plugin $plugin, ?string $root): void
    {
        $plugin->timestamps = false;
        $plugin->forceFill(['zip_root' => $root])->saveQuietly();
    }
}
