<?php

namespace App\Policies;

use App\Enums\UserRole;
use App\Models\ServiceJob;
use App\Models\User;
use App\Policies\Concerns\AccessesJobs;

class ServiceJobPolicy
{
    use AccessesJobs;

    /**
     * The full job list (office).
     */
    public function viewAny(User $user): bool
    {
        return $this->isOffice($user);
    }

    /**
     * "My jobs": visits assigned to the user.
     */
    public function viewMine(User $user): bool
    {
        return $this->isFieldMember($user);
    }

    /**
     * The Map tab: everyone who goes on calls (a technician sees only their own visits there).
     */
    public function viewMap(User $user): bool
    {
        return $this->isFieldMember($user);
    }

    /**
     * The calendar: the office sees everyone, a technician only their own schedule (December 23 task).
     */
    public function viewCalendar(User $user): bool
    {
        return $this->isFieldMember($user);
    }

    /**
     * Planning everyone's work: moving and assigning (office).
     */
    public function dispatch(User $user): bool
    {
        return $this->isOffice($user);
    }

    public function view(User $user, ServiceJob $job): bool
    {
        return $this->seesJob($user, $job);
    }

    public function create(User $user): bool
    {
        return $this->isOffice($user);
    }

    public function update(User $user, ServiceJob $job): bool
    {
        return $this->managesJob($user, $job);
    }

    /**
     * Owners and Admins always (an Owner going on calls deletes as the Owner); technicians only on their own jobs
     * and only when the company allows it. Jobs with invoices or payments are never deleted (checked on delete).
     */
    public function delete(User $user, ServiceJob $job): bool
    {
        if ($this->managesJob($user, $job)) {
            return true;
        }

        return currentCompany()->technicians_can_delete_jobs
            && $user->hasRole(UserRole::Technician)
            && $this->inCurrentCompany($job)
            && $job->isAssigned($user);
    }

    /**
     * Deleted jobs (last 30 days) and restoring them: the office.
     */
    public function restore(User $user, ServiceJob $job): bool
    {
        return $this->managesJob($user, $job) && $job->trashed() && $job->isRestorable();
    }

    public function viewTrash(User $user): bool
    {
        return $this->isOffice($user);
    }

    /**
     * Field work on the job: tech notes, appliance details, adding an appliance.
     */
    public function work(User $user, ServiceJob $job): bool
    {
        return $this->seesJob($user, $job);
    }
}
