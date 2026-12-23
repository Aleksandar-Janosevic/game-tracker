<?php

namespace App\Nova;

use App\Nova\Actions\ResetPassword;
use App\Nova\Policies\UserPolicy;
use Illuminate\Contracts\Database\Eloquent\Builder;
use Laravel\Nova\Actions\Action;
use Laravel\Nova\Fields\DateTime;
use Laravel\Nova\Fields\Field;
use Laravel\Nova\Fields\Text;
use Laravel\Nova\Http\Requests\NovaRequest;

/**
 * @extends resource<\App\Models\User>
 */
class User extends Resource
{
    public static $model = \App\Models\User::class;

    public static $policy = UserPolicy::class;

    public static $title = 'name';

    public static $search = ['name', 'email', 'last_login_ip'];

    public static $globallySearchable = false;

    public static $perPageOptions = [50, 100];

    /**
     * @return array<int, Field>
     */
    public function fields(NovaRequest $request): array
    {
        return [
            Text::make('Username', 'name')->sortable(),
            Text::make('Email')->sortable(),
            Text::make('IP', 'last_login_ip'),
            DateTime::make('Last login', 'last_login_at')->sortable(),
        ];
    }

    /**
     * Most recent login first, accounts that never logged in last.
     */
    public static function defaultOrderings(Builder $query): Builder
    {
        return $query->orderByRaw('last_login_at DESC NULLS LAST')->orderBy('id');
    }

    /**
     * @return array<int, Action>
     */
    public function actions(NovaRequest $request): array
    {
        return [
            // One user at a time: the new password is shown once, in a modal.
            (new ResetPassword)->onlyInline(),
        ];
    }
}
