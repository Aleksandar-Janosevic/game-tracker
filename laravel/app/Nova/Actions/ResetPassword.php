<?php

namespace App\Nova\Actions;

use App\Models\User;
use Illuminate\Support\Collection;
use Laravel\Nova\Actions\Action;
use Laravel\Nova\Actions\ActionResponse;
use Laravel\Nova\Fields\ActionFields;

class ResetPassword extends Action
{
    public $name = 'Reset password';

    public $confirmText = 'This generates a new password and signs the user out of the website. Their tracker stays connected.';

    public $confirmButtonText = 'Reset password';

    /**
     * @param  Collection<int, User>  $models
     */
    public function handle(ActionFields $fields, Collection $models): ActionResponse
    {
        $user = $models->sole();

        // The component lives in resources/js/nova.js.
        return ActionResponse::modal('new-password-modal', [
            'name' => $user->name,
            'password' => $user->resetPassword(),
        ]);
    }
}
