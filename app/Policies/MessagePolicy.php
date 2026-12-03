<?php

namespace App\Policies;

use App\Enums\UserRole;
use App\Models\User;

class MessagePolicy
{
    /**
     * Sales text from the company number too, only with their own customers (SmsInbox limits the threads).
     */
    public function viewAny(User $user): bool
    {
        return $user->hasRole(UserRole::Owner, UserRole::Admin, UserRole::Sales);
    }

    public function create(User $user): bool
    {
        return $this->viewAny($user);
    }
}
