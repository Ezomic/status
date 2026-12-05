<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\IncidentUpdate;
use App\Models\User;

/**
 * Anyone signed in may post an update, but only its author or an admin may change or
 * remove it once it is on the public page (STAT-68).
 */
class IncidentUpdatePolicy
{
    public function update(User $user, IncidentUpdate $update): bool
    {
        return $user->is_admin === true || $update->user_id === $user->id;
    }

    public function delete(User $user, IncidentUpdate $update): bool
    {
        return $this->update($user, $update);
    }
}
