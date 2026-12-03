<?php

namespace App\Policies;

use App\Enums\UserRole;
use App\Models\Customer;
use App\Models\User;
use App\Policies\Concerns\ManagesCustomers;

class CustomerPolicy
{
    use ManagesCustomers;

    public function viewAny(User $user): bool
    {
        return $this->managesCustomers($user) || $user->hasRole(UserRole::Sales);
    }

    public function view(User $user, Customer $customer): bool
    {
        return $this->inCurrentCompany($customer)
            && ($this->managesCustomers($user) || $this->salesOwns($user, $customer) || $this->seesThroughJobs($user, fn ($q) => $q->where('customer_id', $customer->id)));
    }

    public function create(User $user): bool
    {
        return $this->managesCustomers($user) || $user->hasRole(UserRole::Sales);
    }

    /**
     * Sales change the contacts of their own customers.
     */
    public function update(User $user, Customer $customer): bool
    {
        return $this->inCurrentCompany($customer) && ($this->managesCustomers($user) || $this->salesOwns($user, $customer));
    }

    /**
     * Sales delete nothing.
     */
    public function delete(User $user, Customer $customer): bool
    {
        return $this->inCurrentCompany($customer) && $this->managesCustomers($user);
    }
}
