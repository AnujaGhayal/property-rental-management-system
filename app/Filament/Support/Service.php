<?php

namespace App\Filament\Support;

use Filament\Notifications\Notification;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;

/** Runs a service call from a Filament action and turns domain errors into notifications. */
class Service
{
    /** @return mixed the callable's result, or null when it failed (a notification has been sent) */
    public static function run(callable $fn, ?string $success = null): mixed
    {
        try {
            $result = $fn();
        } catch (ValidationException $e) {
            Notification::make()->danger()->title('Could not complete the action')->body(collect($e->errors())->flatten()->implode(' '))->persistent()->send();
            return null;
        } catch (AuthorizationException $e) {
            Notification::make()->danger()->title('Not allowed')->body($e->getMessage() ?: 'You are not allowed to do this.')->send();
            return null;
        }
        if ($success) Notification::make()->success()->title($success)->send();
        return $result ?? true;
    }

    public static function errors(ValidationException $e): string
    {
        return collect($e->errors())->flatten()->implode(' ');
    }
}
