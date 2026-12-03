<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One "Request review" sent (December 3 task): it can be sent any number of times per job or invoice; each send has
 * its own tracked link, so the history shows when it went out and whether its link was clicked.
 *
 * @property int $id
 * @property int $company_id
 * @property int|null $service_job_id
 * @property int|null $invoice_id
 * @property int|null $google_profile_id
 * @property string|null $email
 * @property string $token
 * @property Carbon $sent_at
 * @property Carbon|null $clicked_at
 * @property int|null $created_by
 */
class ReviewRequestSend extends Model
{
    use BelongsToCompany;

    protected $fillable = ['service_job_id', 'invoice_id', 'google_profile_id', 'email', 'token', 'sent_at', 'created_by'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'sent_at' => 'datetime',
            'clicked_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<GoogleProfile, $this>
     */
    public function profile(): BelongsTo
    {
        return $this->belongsTo(GoogleProfile::class, 'google_profile_id');
    }
}
