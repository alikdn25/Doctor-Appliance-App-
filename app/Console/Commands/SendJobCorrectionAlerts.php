<?php

namespace App\Console\Commands;

use App\Support\Jobs\JobCorrections;
use App\Support\Tenancy\CurrentCompany;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/** Tells the Owner what a technician corrected in a job, five minutes after the first correction. */
#[Signature('jobs:correction-alerts')]
#[Description('Notify Owners about jobs corrected by technicians')]
class SendJobCorrectionAlerts extends Command
{
    public function handle(CurrentCompany $tenancy): int
    {
        $this->info('Notices sent: '.JobCorrections::send($tenancy));

        return self::SUCCESS;
    }
}
