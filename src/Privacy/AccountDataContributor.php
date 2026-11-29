<?php

declare(strict_types=1);

namespace Filagora\ZenCart\Privacy;

use Closure;
use Filagora\Core\Contracts\PrivacyContributor;
use Filagora\Core\Support\Tables;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use stdClass;

/**
 * What the site's own tables hold about an account, for the person's data export and erasure: their
 * contacts, the notifications they received, and the names of their API keys and roles. Erasure
 * removes the contacts in both directions, their notifications, and the notifications other members
 * received about something they did (those carry their name). Keys and roles are access, so
 * `ZenCartUserAnonymizer` removes them. A table that is not there is passed over.
 */
final class AccountDataContributor implements PrivacyContributor
{
    public function key(): string
    {
        return 'account';
    }

    public function export(Model $user): array
    {
        return [
            'contacts' => $this->rows('contacts', fn (Builder $query) => $query->where('user_id', $user->getKey()))
                ->map(fn (stdClass $row): array => ['contact_user_id' => $row->contact_user_id, 'added_at' => $row->created_at])
                ->all(),
            'notifications' => $this->rows('notifications', fn (Builder $query) => $this->ownedBy($query, 'notifiable', $user))
                ->map(fn (stdClass $row): array => [
                    'type' => $row->type,
                    'data' => json_decode((string) $row->data, true),
                    'received_at' => $row->created_at,
                    'read_at' => $row->read_at,
                ])
                ->all(),
            'api_keys' => $this->rows('personal_access_tokens', fn (Builder $query) => $this->ownedBy($query, 'tokenable', $user))
                ->map(fn (stdClass $row): array => [
                    'name' => $row->name,
                    'abilities' => json_decode((string) $row->abilities, true),
                    'created_at' => $row->created_at,
                    'last_used_at' => $row->last_used_at,
                    'expires_at' => $row->expires_at,
                ])
                ->all(),
            'roles' => $this->roles($user),
        ];
    }

    public function erase(Model $user): void
    {
        $id = $user->getKey();

        if (Schema::hasTable(Tables::name('contacts'))) {
            DB::table(Tables::name('contacts'))->where('user_id', $id)->orWhere('contact_user_id', $id)->delete();
        }

        if (Schema::hasTable(Tables::name('notifications'))) {
            DB::table(Tables::name('notifications'))->where(fn (Builder $query) => $this->ownedBy($query, 'notifiable', $user))->delete();
            DB::table(Tables::name('notifications'))->where('data->actor_id', $id)->delete();
        }
    }

    /**
     * @param  Closure(Builder): mixed  $constrain
     * @return Collection<int, stdClass>
     */
    private function rows(string $table, Closure $constrain): Collection
    {
        if (! Schema::hasTable(Tables::name($table))) {
            return collect();
        }

        return DB::table(Tables::name($table))->where($constrain)->orderBy('created_at')->get();
    }

    private function ownedBy(Builder $query, string $morph, Model $user): Builder
    {
        return $query
            ->where("{$morph}_id", $user->getKey())
            ->whereIn("{$morph}_type", array_unique([$user->getMorphClass(), $user::class]));
    }

    /**
     * @return list<string>
     */
    private function roles(Model $user): array
    {
        if (! Schema::hasTable(Tables::name('roles')) || ! Schema::hasTable(Tables::name('model_has_roles'))) {
            return [];
        }

        $held = DB::table(Tables::name('model_has_roles'))
            ->where(fn (Builder $query) => $this->ownedBy($query, 'model', $user))
            ->pluck('role_id');

        return DB::table(Tables::name('roles'))->whereIn('id', $held)->orderBy('name')->pluck('name')->all();
    }
}
