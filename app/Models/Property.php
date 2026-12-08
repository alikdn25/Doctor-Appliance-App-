<?php

namespace App\Models;

use App\Jobs\GeocodeProperty;
use App\Models\Concerns\BelongsToCompany;
use App\Models\Concerns\RecordsChanges;
use App\Support\Locale\AddressFormatter;
use App\Support\Locale\UnitAddress;
use App\Support\Maps\Geocoder;
use App\Support\PhoneNumber;
use Database\Factories\PropertyFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * A service address of a customer. Typed by hand, or picked from Google Places suggestions (then the place ID and
 * coordinates are kept; editing the address by hand clears them).
 *
 * @property int $id
 * @property int $company_id
 * @property int $customer_id
 * @property string|null $label
 * @property string|null $line1
 * @property string|null $line2
 * @property string|null $unit
 * @property string|null $city
 * @property string|null $region State, province, county …
 * @property string|null $postal_code
 * @property string $country
 * @property string|null $latitude
 * @property string|null $longitude
 * @property string|null $google_place_id
 * @property string|null $access_notes
 * @property string|null $gate_code
 * @property string|null $site_contact_name
 * @property string|null $site_contact_phone
 * @property string|null $site_contact_email
 * @property bool $is_primary
 * @property-read string $full_address
 */
class Property extends Model
{
    /** Change log type (owner's task of November 25: every correction is logged). */
    public const AUDIT_TYPE = 'property';

    use BelongsToCompany, RecordsChanges;

    /** @use HasFactory<PropertyFactory> */
    use HasFactory, SoftDeletes;

    /** When the property being restored was deleted (its appliances deleted with it share the time). */
    private ?string $deletedTogetherAt = null;

    protected $fillable = [
        'label',
        'line1',
        'line2',
        'unit',
        'city',
        'region',
        'postal_code',
        'country',
        'access_notes',
        'gate_code',
        'site_contact_name',
        'site_contact_phone',
        'site_contact_email',
        'is_primary',
        'google_place_id',
        'latitude',
        'longitude',
    ];

    protected $attributes = [
        'is_primary' => false,
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'is_primary' => 'boolean',
        ];
    }

    protected static function booted(): void
    {
        static::saving(function (Property $property) {
            // The country of the company unless the address says otherwise.
            $property->country = strtoupper($property->country ?: PhoneNumber::defaultCountry());

            if (filled($property->site_contact_phone)) {
                $property->site_contact_phone = PhoneNumber::normalize($property->site_contact_phone, $property->country);
            }

            if (filled($property->site_contact_email)) {
                $property->site_contact_email = mb_strtolower(trim($property->site_contact_email));
            }

            // A street line typed with its unit ("67-9715 161 St", "9715 161 St #67") keeps the unit in its own field
            // (December 7 task). Only a line typed now: saved addresses are left as they are.
            if (($property->isDirty('line1') || ! $property->exists) && filled($property->line1)) {
                $split = UnitAddress::split($property->line1);
                if ($split['unit'] !== null) {
                    $property->unit = $split['unit'];
                    $property->line1 = $split['street'];
                }
            }
        });

        // An address typed by hand gets its map position from the server (when a server key is set).
        static::saved(function (Property $property) {
            if ($property->latitude === null && Geocoder::enabled() && $property->hasAddress()
                && ($property->wasRecentlyCreated || $property->wasChanged(['line1', 'unit', 'city', 'region', 'postal_code', 'country']))) {
                GeocodeProperty::dispatch($property->id)->afterCommit();
            }
        });

        static::deleted(function (Property $property) {
            if (! $property->isForceDeleting() && $property->deleted_at !== null) {
                $property->softDeleteAt($property->deleted_at);
            }
        });

        static::restoring(function (Property $property) {
            $property->deletedTogetherAt = $property->getRawOriginal('deleted_at');
        });

        static::restored(function (Property $property) {
            if ($property->deletedTogetherAt !== null) {
                Appliance::withoutCompanyScope()->onlyTrashed()
                    ->where('company_id', $property->company_id)
                    ->where('property_id', $property->id)
                    ->where('deleted_at', $property->deletedTogetherAt)
                    ->get()
                    ->each(fn (Appliance $appliance) => $appliance->restore());
            }
        });
    }

    /**
     * Soft-deletes the property and its appliances at the given moment (the moment its customer was deleted).
     */
    public function softDeleteAt(\DateTimeInterface $at): void
    {
        if ($this->getRawOriginal('deleted_at') === null) {
            $this->forceFill(['deleted_at' => $at])->saveQuietly();
        }

        Appliance::withoutCompanyScope()->where('company_id', $this->company_id)->where('property_id', $this->id)
            ->get()->each(fn (Appliance $appliance) => $appliance->forceFill(['deleted_at' => $at])->saveQuietly());
    }

    /**
     * Whether a street address is filled in (a booking may be saved without one).
     */
    public function hasAddress(): bool
    {
        return filled($this->line1);
    }

    /**
     * One-line address in the order of its country, e.g. "Unit 204, 123 Main St, Surrey, BC V3T 1A1".
     */
    public function fullAddress(): string
    {
        // A booking saved without an address keeps an empty one: nothing to show (the job says "No address").
        if (! $this->hasAddress()) {
            return '';
        }

        // "67-9715 161 St" in the US and Canada (unit first, with a dash), "Unit 67, 9715 161 St" elsewhere.
        $street = UnitAddress::join($this->unit, collect([$this->line1, $this->line2])->filter()->implode(', '), $this->country);

        return AddressFormatter::oneLine($street, $this->city, $this->region, $this->postal_code, $this->country);
    }

    /**
     * Whether the unit is written into the street line ("67-9715 161 St") rather than shown beside the address.
     */
    public function unitInStreet(): bool
    {
        return $this->hasAddress() && UnitAddress::dashed($this->unit, (string) $this->line1, $this->country);
    }

    /**
     * Whether a tenant (on-site contact) is saved at this address.
     */
    public function hasTenant(): bool
    {
        return filled($this->site_contact_name) || filled($this->site_contact_phone) || filled($this->site_contact_email);
    }

    /**
     * The tenant of the address for job cards: name and phone (null when there is none).
     *
     * @return array{name: string|null, phone: string|null}|null
     */
    public function tenantCard(): ?array
    {
        if (! filled($this->site_contact_name) && ! filled($this->site_contact_phone)) {
            return null;
        }

        return ['name' => $this->site_contact_name, 'phone' => $this->site_contact_phone];
    }

    /**
     * The address without the unit (shown next to it on its own, December 3 task), e.g. "123 Main St, Surrey, BC".
     */
    public function streetAddress(): string
    {
        if (! $this->hasAddress()) {
            return '';
        }

        $street = collect([$this->line1, $this->line2])->filter()->implode(', ');

        return AddressFormatter::oneLine($street, $this->city, $this->region, $this->postal_code, $this->country);
    }

    /**
     * What Navigate, the day route, the map, trips and every Google Maps link get: only the house number and street,
     * the city and the region (never the unit or the buzzer).
     */
    public function navAddress(): string
    {
        if (! $this->hasAddress()) {
            return '';
        }

        return collect([$this->line1, $this->city, $this->region])->map(fn ($part) => trim((string) $part))->filter()->implode(', ');
    }

    /**
     * "Unit 204 · Buzzer 1234" next to the address (null when neither is set).
     */
    public function accessLine(): ?string
    {
        $parts = array_filter([
            // Written into the address itself where units go first ("67-9715 161 St"): only the buzzer here.
            filled($this->unit) && ! $this->unitInStreet() ? __('properties.unit_prefix', ['unit' => $this->unit]) : null,
            // The buzzer is the property's gate / buzzer code.
            filled($this->gate_code) ? __('properties.buzzer_prefix', ['buzzer' => $this->gate_code]) : null,
        ]);

        return $parts === [] ? null : implode(' · ', $parts);
    }

    /**
     * The address fields every card gets: the shown address ("67-9715 161 St, Surrey" where units go first, else
     * without the unit), the unit and buzzer line, the map address (never the unit) and the tenant.
     *
     * @return array{address: string|null, access: string|null, nav_address: string|null, tenant: array{name: string|null, phone: string|null}|null}
     */
    public static function cardFields(?Property $property): array
    {
        return [
            'address' => $property === null ? null : ($property->unitInStreet() ? $property->fullAddress() : $property->streetAddress()),
            'access' => $property?->accessLine(),
            'nav_address' => $property?->hasAddress() ? $property->navAddress() : null,
            'tenant' => $property?->tenantCard(),
        ];
    }

    /**
     * @return BelongsTo<Customer, $this>
     */
    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    /**
     * @return HasMany<Appliance, $this>
     */
    public function appliances(): HasMany
    {
        return $this->hasMany(Appliance::class)->orderBy('type')->orderBy('id');
    }
}
