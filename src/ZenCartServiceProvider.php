<?php

declare(strict_types=1);

namespace Filagora\ZenCart;

use Filagora\Ai\Contracts\BillingAnchor;
use Filagora\Ai\Retrieval\RetrievalSources;
use Filagora\Ai\Services\GroundingPrompt;
use Filagora\Cms\BlockTypes\BlockTypeRegistry;
use Filagora\Cms\Navigation\NavigationLinkTypes;
use Filagora\Compliance\Contracts\UserAnonymizer;
use Filagora\Core\Modules\Module;
use Filagora\Core\Modules\ModuleRegistry;
use Filagora\Core\Privacy\PrivacyContributorRegistry;
use Filagora\Core\Schema\PackageSchema;
use Filagora\Core\Schema\SchemaExtension;
use Filagora\Core\Schema\SchemaRegistry;
use Filagora\Entitlements\Contracts\SuperUserCheck;
use Filagora\Forums\Contracts\ContentModerationPolicy;
use Filagora\Forums\Contracts\PaidAccessCheck;
use Filagora\Forums\Contracts\PostSignatureResolver;
use Filagora\Forums\Targeting\TargetingRules;
use Filagora\Newsletters\Contracts\NewsletterMedia;
use Filagora\Notifications\Category;
use Filagora\Notifications\Contracts\EmailSuppression;
use Filagora\Notifications\Enums\CategoryKind;
use Filagora\Notifications\Enums\NotificationChannel;
use Filagora\Notifications\Events\PreferenceChanged;
use Filagora\Notifications\NotificationCategories;
use Filagora\Plugins\Contracts\ApiFields;
use Filagora\Plugins\Contracts\Compatibility;
use Filagora\Plugins\Contracts\PluginIdentifiers;
use Filagora\Plugins\Events\ReleaseFileReplaced;
use Filagora\Plugins\Events\ReleasePublished;
use Filagora\Plugins\Filament\ReleaseScreens;
use Filagora\Plugins\Release\ReleaseExtensions;
use Filagora\Plugins\Support\Models;
use Filagora\Search\Support\SearchIndexRegistry;
use Filagora\ZenCart\Ai\Console\DocsImportCommand;
use Filagora\ZenCart\Ai\Console\IngestCodeCommand;
use Filagora\ZenCart\Ai\Retrieval\CodeRetrievalSource;
use Filagora\ZenCart\Ai\Retrieval\DocsRetrievalSource;
use Filagora\ZenCart\Ai\Retrieval\PluginsRetrievalSource;
use Filagora\ZenCart\Ai\Search\CodeChunkIndex;
use Filagora\ZenCart\Ai\Search\DocPageIndex;
use Filagora\ZenCart\Ai\Search\PluginReleaseVectorIndex;
use Filagora\ZenCart\Ai\Usage\MembershipBillingAnchor;
use Filagora\ZenCart\CacheSync\PushAllCommand;
use Filagora\ZenCart\CacheSync\SyncObserver;
use Filagora\ZenCart\Cms\BlockBackground;
use Filagora\ZenCart\Cms\BlockHeadings;
use Filagora\ZenCart\Cms\BlockIconHelp;
use Filagora\ZenCart\Cms\MembershipRule;
use Filagora\ZenCart\Cms\NotVisitedDaysRule;
use Filagora\ZenCart\Cms\SiteBlockTypes;
use Filagora\ZenCart\Cms\SiteLinkTypes;
use Filagora\ZenCart\Console\StampManifestIdsCommand;
use Filagora\ZenCart\Enums\Encapsulated;
use Filagora\ZenCart\Models\Forum;
use Filagora\ZenCart\Models\Plugin;
use Filagora\ZenCart\Models\PluginRelease;
use Filagora\ZenCart\Models\Post;
use Filagora\ZenCart\Models\PostAttachment;
use Filagora\ZenCart\Models\Reaction;
use Filagora\ZenCart\Models\Thread;
use Filagora\ZenCart\Models\ZcVersion;
use Filagora\ZenCart\Plugins\InstallFolders;
use Filagora\ZenCart\Plugins\LegacyPluginIdentifiers;
use Filagora\ZenCart\Plugins\StampManifestPluginId;
use Filagora\ZenCart\Plugins\ZcVersionCompatibility;
use Filagora\ZenCart\Plugins\ZenCartApiFields;
use Filagora\ZenCart\Plugins\ZenCartReleaseExtension;
use Filagora\ZenCart\Privacy\AccountDataContributor;
use Filagora\ZenCart\Privacy\OldForumDataContributor;
use Filagora\ZenCart\Support\CmsNewsletterMedia;
use Filagora\ZenCart\Support\EntitlementEmailSuppression;
use Filagora\ZenCart\Support\MembershipPaidAccess;
use Filagora\ZenCart\Support\RoleSuperUserCheck;
use Filagora\ZenCart\Support\SyncsLegacyNotificationColumns;
use Filagora\ZenCart\Support\UserFlagsModerationPolicy;
use Filagora\ZenCart\Support\UserSignatureResolver;
use Filagora\ZenCart\Support\ZenCartUserAnonymizer;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class ZenCartServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/filagora-zencart.php', 'filagora-zencart');

        $this->app->bind(SuperUserCheck::class, RoleSuperUserCheck::class);
        $this->app->bind(PaidAccessCheck::class, MembershipPaidAccess::class);
        $this->app->bind(ContentModerationPolicy::class, UserFlagsModerationPolicy::class);
        $this->app->bind(PostSignatureResolver::class, UserSignatureResolver::class);
        $this->app->bind(UserAnonymizer::class, ZenCartUserAnonymizer::class);
        $this->app->bind(EmailSuppression::class, EntitlementEmailSuppression::class);
        $this->app->bind(NewsletterMedia::class, CmsNewsletterMedia::class);
        $this->app->bind(Compatibility::class, ZcVersionCompatibility::class);
        $this->app->bind(ApiFields::class, ZenCartApiFields::class);
        $this->app->bind(PluginIdentifiers::class, LegacyPluginIdentifiers::class);

        $this->useZenCartModels();
        $this->remapGates();
        $this->reservePlanEntitlements();
        $this->extendCms();
    }

    public function boot(): void
    {
        $this->app->make(ModuleRegistry::class)->register(
            new Module('zencart', 'Filagora Zen Cart profile', 'filagora/filagora-zencart', requires: ['core', 'entitlements', 'forums', 'cms', 'compliance', 'messages', 'newsletters', 'notifications', 'plugins']),
        );

        $this->app->make(SchemaRegistry::class)->extend(SchemaExtension::fromFile(
            'zencart',
            'forums',
            __DIR__.'/../database/extensions/forums.php',
            __DIR__.'/../database/migrations',
        ));

        $this->app->make(SchemaRegistry::class)->extend(SchemaExtension::fromFile(
            'zencart',
            'cms',
            __DIR__.'/../database/extensions/cms.php',
            __DIR__.'/../database/migrations/cms',
        ));

        $this->app->make(SchemaRegistry::class)->extend(SchemaExtension::fromFile(
            'zencart',
            'messages',
            __DIR__.'/../database/extensions/messages.php',
            __DIR__.'/../database/migrations/messages',
        ));

        $this->app->make(SchemaRegistry::class)->extend(SchemaExtension::fromFile(
            'zencart',
            'plugins',
            __DIR__.'/../database/extensions/plugins.php',
            __DIR__.'/../database/migrations/plugins',
        ));

        $this->app->make(SchemaRegistry::class)->register(
            PackageSchema::fromFile('zencart', __DIR__.'/../database/schema.php', __DIR__.'/../database/migrations/zc-versions'),
        );

        $this->app->make(SchemaRegistry::class)->register(
            PackageSchema::fromFile('zencart-site', __DIR__.'/../database/schema-site.php', __DIR__.'/../database/migrations/site'),
        );

        $this->app->make(PrivacyContributorRegistry::class)->register(new OldForumDataContributor);
        $this->app->make(PrivacyContributorRegistry::class)->register(new AccountDataContributor);
        $this->exportProfileColumns();

        $this->joinNotifications();
        $this->joinPlugins();
        $this->joinAi();
        $this->registerVersionCheck();
        $this->syncVersionCheckCache();

        $this->loadMigrationsFrom([__DIR__.'/../database/migrations', __DIR__.'/../database/migrations/cms', __DIR__.'/../database/migrations/messages', __DIR__.'/../database/migrations/plugins', __DIR__.'/../database/migrations/zc-versions', __DIR__.'/../database/migrations/site', __DIR__.'/../database/migrations/content']);

        if ($this->app->runningInConsole()) {
            $this->commands([StampManifestIdsCommand::class, PushAllCommand::class]);

            if (self::aiInstalled()) {
                $this->commands([DocsImportCommand::class, IngestCodeCommand::class]);
            }

            $this->publishes([
                __DIR__.'/../config/filagora-zencart.php' => config_path('filagora-zencart.php'),
            ], 'filagora-zencart-config');
        }
    }

    /**
     * Whether `filagora-ai` is installed. The Zen Cart corpora the chat answers from (documentation,
     * code) and their tables are set up only then.
     */
    public static function aiInstalled(): bool
    {
        return class_exists(RetrievalSources::class);
    }

    /**
     * The corpora: their tables, their search indexes (with `filagora-search` installed) and the
     * places the chat looks in them.
     */
    private function joinAi(): void
    {
        if (! self::aiInstalled()) {
            return;
        }

        $this->app->bind(BillingAnchor::class, MembershipBillingAnchor::class);

        $this->app->make(SchemaRegistry::class)->register(
            PackageSchema::fromFile('zencart-ai', __DIR__.'/../database/schema-ai.php', __DIR__.'/../database/migrations/ai'),
        );

        $this->loadMigrationsFrom(__DIR__.'/../database/migrations/ai');

        if (class_exists(SearchIndexRegistry::class) && $this->app->bound(SearchIndexRegistry::class)) {
            $this->app->make(SearchIndexRegistry::class)->register($this->app->make(DocPageIndex::class));
            $this->app->make(SearchIndexRegistry::class)->register(new CodeChunkIndex);
            $this->app->make(SearchIndexRegistry::class)->register(new PluginReleaseVectorIndex);

            // Code first, then documentation: they say how Zen Cart works, where a forum thread is one member's experience of it.
            $this->app->make(RetrievalSources::class)->register($this->app->make(CodeRetrievalSource::class), 100);
            $this->app->make(RetrievalSources::class)->register($this->app->make(DocsRetrievalSource::class), 200);
            $this->app->make(RetrievalSources::class)->register($this->app->make(PluginsRetrievalSource::class), 400);
            $this->app->make(GroundingPrompt::class)->addRules(CodeRetrievalSource::RULES);
        }
    }

    /**
     * The upload checks and fields of a Zen Cart plugin, and the manifest id written into an
     * archive when its release goes live.
     */
    private function joinPlugins(): void
    {
        $this->callAfterResolving(ReleaseScreens::class, function (ReleaseScreens $screens): void {
            $screens->column('zencart.encapsulated', fn () => TextColumn::make('encapsulated')
                ->label('Encapsulated')
                ->formatStateUsing(fn ($state): string => $state instanceof Encapsulated ? $state->label() : (string) $state)
                ->toggleable());

            $screens->column('zencart.zc_versions', fn () => TextColumn::make('zcVersions.version')
                ->label('Zen Cart versions')
                ->badge()
                ->toggleable());

            $screens->filter('zencart.encapsulated', fn () => SelectFilter::make('encapsulated')
                ->label('Encapsulated')
                ->options(collect(Encapsulated::cases())->mapWithKeys(fn (Encapsulated $case): array => [$case->value => $case->label()])->all()));

            $screens->filter('zencart.zc_version', fn () => SelectFilter::make('zc_version')
                ->label('Zen Cart version')
                ->options(fn (): array => ZcVersion::query()->orderBy('position')->pluck('version', 'id')->all())
                ->query(fn (Builder $query, array $data): Builder => filled($data['value'] ?? null)
                    ? $query->whereHas('zcVersions', fn (Builder $versions) => $versions->whereKey($data['value']))
                    : $query));
        });

        $this->callAfterResolving(ReleaseExtensions::class, fn (ReleaseExtensions $extensions) => $extensions->register($this->app->make(ZenCartReleaseExtension::class)));

        Event::listen(ReleasePublished::class, [StampManifestPluginId::class, 'handle']);
        Event::listen(ReleaseFileReplaced::class, [StampManifestPluginId::class, 'handle']);

        $this->app->booted(fn () => Models::class('release')::observe(InstallFolders::class));
    }

    /**
     * The categories only this site has, added after the packages' own so they list after them,
     * and the copy of two choices into the user columns other parts of the site still read.
     */
    private function joinNotifications(): void
    {
        $this->app->booted(function (): void {
            $categories = $this->app->make(NotificationCategories::class);
            $everywhere = [NotificationChannel::EMAIL, NotificationChannel::PUSH, NotificationChannel::IN_APP];

            $categories->register(new Category('plugins.release_updates', 'Updates to plugins you follow', $everywhere, unsubscribable: true));
            $categories->register(new Category('privacy.request_updates', 'Updates to your privacy requests', kind: CategoryKind::REQUIRED));
        });

        Event::listen(PreferenceChanged::class, [SyncsLegacyNotificationColumns::class, 'handle']);
    }

    /**
     * The site's own block types and their old names, its menu link kinds and its announcement
     * targeting rules, added to the packages' registries when they are first built.
     */
    private function extendCms(): void
    {
        $this->callAfterResolving(BlockTypeRegistry::class, function (BlockTypeRegistry $registry): void {
            foreach (SiteBlockTypes::all() as $type) {
                $registry->register($type);
            }

            foreach (SiteBlockTypes::ALIASES as $legacy => $canonical) {
                $registry->alias($legacy, $canonical);
            }

            $registry->extend(BlockHeadings::apply(...));
            $registry->extend(BlockIconHelp::apply(...));
            $registry->extend(BlockBackground::apply(...));
        });

        $this->callAfterResolving(NavigationLinkTypes::class, SiteLinkTypes::register(...));

        // The memberships package adds its own `membership` rule unless one is already there, so
        // registering this one whenever the registry is first used wins in either order.
        $this->callAfterResolving(TargetingRules::class, function (TargetingRules $rules): void {
            $rules->register($this->app->make(MembershipRule::class));
            $rules->register($this->app->make(NotVisitedDaysRule::class));
        });
    }

    /**
     * Point the forum models at the subclasses that know the extra columns. `filagora.models`
     * wins over the package's own map, and a host that set its own class is left alone.
     */
    private function useZenCartModels(): void
    {
        foreach (['forum' => Forum::class, 'thread' => Thread::class, 'post' => Post::class, 'reaction' => Reaction::class, 'post_attachment' => PostAttachment::class, 'plugin' => Plugin::class, 'release' => PluginRelease::class] as $key => $class) {
            if (config("filagora.models.{$key}") === null) {
                config(["filagora.models.{$key}" => $class]);
            }
        }
    }

    /**
     * Gate abilities to `operator.*` entitlement keys. Set during register so that the
     * packages, which read their `gates` config when they boot, see them whichever provider
     * registered first.
     */
    private function remapGates(): void
    {
        foreach ((array) config('filagora-zencart.gates') as $key => $map) {
            config([$key => $map]);
        }
    }

    /**
     * Keep the staff keys out of membership plans. Added to what is already there, whichever
     * provider registered first.
     */
    private function reservePlanEntitlements(): void
    {
        config(['filagora-memberships.reserved_entitlements' => array_values(array_unique(array_merge(
            (array) config('filagora-memberships.reserved_entitlements', []),
            (array) config('filagora-zencart.reserved_plan_entitlements', []),
        )))]);
    }

    /**
     * Added at boot, when the compliance package's own list is in place whichever provider
     * registered first.
     */
    private function exportProfileColumns(): void
    {
        config(['filagora-compliance.exports.user_attributes' => array_values(array_unique(array_merge(
            (array) config('filagora-compliance.exports.user_attributes', []),
            (array) config('filagora-zencart.export_user_attributes', []),
        )))]);
    }

    /**
     * The version-check URLs and the limit on them: per address and plugin, and a cap per address
     * overall. Never keyed on the User-Agent, which carts do not set reliably.
     */
    private function registerVersionCheck(): void
    {
        RateLimiter::for('legacy-plugin-check', function (Request $request): array {
            $pluginId = (int) $request->query('id', 0);

            if ($pluginId <= 0) {
                $path = trim((string) $request->route('legacyPath', ''), '/');

                if (ctype_digit($path)) {
                    $pluginId = (int) $path;
                } elseif (preg_match('#versioncheck/(\d+)#', $path, $matches) === 1) {
                    $pluginId = (int) $matches[1];
                }
            }

            $ip = 'legacy-plugin-check:ip:'.($request->ip() ?: 'unknown');
            $plugin = $ip.':id:'.$pluginId;

            return [
                Limit::perMinute(20)->by('legacy-plugin-check:minute:'.$plugin),
                Limit::perHour(300)->by('legacy-plugin-check:hour:'.$plugin),
                Limit::perMinute(60)->by('legacy-plugin-check:minute:'.$ip),
                Limit::perHour(600)->by('legacy-plugin-check:hour:'.$ip),
            ];
        });

        if ((bool) config('filagora-zencart.versioncheck.routes', true)) {
            $this->loadRoutesFrom(__DIR__.'/../routes/versioncheck.php');
        }
    }

    /**
     * Pushes a plugin's answer to the cache when the plugin or one of its releases changes.
     */
    private function syncVersionCheckCache(): void
    {
        foreach (['plugin', 'release'] as $key) {
            $this->app->booted(fn () => Models::class($key)::observe(SyncObserver::class));
        }

        $this->app->booted(fn () => ZcVersion::observe(SyncObserver::class));
    }
}
