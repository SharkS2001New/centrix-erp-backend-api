<?php

namespace App\Services\Notifications;

use Illuminate\Database\Eloquent\Builder;

class NotificationWorkspaceFilter
{
    public function apply(Builder $query, ?string $workspace): void
    {
        app(NotificationWorkspaceMatcher::class)->apply($query, $workspace);
    }
}