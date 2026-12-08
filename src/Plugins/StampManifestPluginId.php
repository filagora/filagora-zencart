<?php

declare(strict_types=1);

namespace Filagora\ZenCart\Plugins;

use Filagora\Plugins\Enums\PluginStatus;
use Filagora\Plugins\Events\ReleaseFileReplaced;
use Filagora\Plugins\Events\ReleasePublished;

/**
 * A release going live, by approval or because its author may publish at once, gets its plugin id
 * written into the archive's manifest, and so does a live release whose file is replaced. Switch off with `filagora-zencart.plugins.stamp_manifest_id`.
 */
final class StampManifestPluginId
{
    public function __construct(private readonly ManifestStamper $stamper) {}

    public function handle(ReleasePublished|ReleaseFileReplaced $event): void
    {
        // A replaced file of a release that is not live yet is stamped when it goes live.
        if ($event instanceof ReleaseFileReplaced && $event->release->status !== PluginStatus::ACTIVE) {
            return;
        }

        if (! config('filagora-zencart.plugins.stamp_manifest_id', true)) {
            return;
        }

        $this->stamper->stamp($event->release);
    }
}
