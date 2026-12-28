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

    /**
     * Booking (December 29 task): Quick booking, reading a text or photos, finding the caller, the form and saving. The
     * office books for anybody; a technician with "Can book jobs" books for themselves only. It gives nothing else.
     */
    public function book(User $user): bool
    {
        return $this->isOffice($user)
            || ($user->hasRole(UserRole::Technician) && (bool) $user->membershipFor(currentCompany())?->can_book_jobs);
    }

    /**
     * "Finish booking" on a draft: the office, and the technician who saved the draft while they may book.
     */
    public function finishBooking(User $user, ServiceJob $job): bool
    {
        return $this->managesJob($user, $job)
            || ($this->inCurrentCompany($job) && (int) $job->created_by === $user->id && $job->isAssigned($user) && $this->book($user));
    }

    public function update(User $user, ServiceJob $job): bool
    {
        return $this->managesJob($user, $job);
    }

    /**
     * Correcting what is written in the job (December 28 task): the customer's name and contacts, address, tenant,
     * appliance, problem, notes, date and time. The office, and a technician on this job while "Can edit jobs" is on.
     * It gives nothing else: no assigning, deleting, shares or payouts.
     */
    public function correct(User $user, ServiceJob $job): bool
    {
        return $this->managesJob($user, $job)
            || ($this->inCurrentCompany($job)
                && $user->hasRole(UserRole::Technician)
                && $job->isAssigned($user)
                && (bool) $user->membershipFor(currentCompany())?->can_edit_jobs);
    }

    /**
     * Owners and Admins only (December 28 task). Jobs with invoices or payments are never deleted (checked on delete).
     */
    public function delete(User $user, ServiceJob $job): bool
    {
        return $this->managesJob($user, $job);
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
