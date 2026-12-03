<?php

namespace App\Http\Requests\Company;

use App\Enums\UserRole;
use App\Models\Membership;
use App\Models\User;
use App\Support\PhoneNumber;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;

class MemberRequest extends FormRequest
{
    public function authorize(): bool
    {
        /** @var Membership|null $membership */
        $membership = $this->route('membership');

        return $membership
            ? $this->user()->can('update', $membership)
            : $this->user()->can('create', Membership::class);
    }

    protected function prepareForValidation(): void
    {
        if ($this->has('is_active')) {
            $this->merge(['is_active' => $this->boolean('is_active')]);
        }
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $creating = $this->route('membership') === null;

        return [
            'name' => [Rule::requiredIf($creating), 'string', 'max:255'],
            'email' => [Rule::requiredIf($creating), 'email', 'max:255'],
            // A new technician gets the password the Owner types (section 1 of the December 3 task).
            'password' => [$creating ? Rule::requiredIf(fn () => $this->input('role') === UserRole::Technician->value && ! $this->existingAccount()) : 'exclude', 'nullable', 'string', 'confirmed', Password::defaults()],
            'phone' => [$creating ? 'nullable' : 'exclude', 'string', 'max:40'],
            'role' => ['required', Rule::enum(UserRole::class)->only($this->user()->hasRole(UserRole::Owner) ? UserRole::assignable() : [UserRole::Technician])],
            'is_active' => [$creating ? 'exclude' : 'required', 'boolean'],
            'shows_in_calendar' => [$creating ? 'exclude' : 'sometimes', 'boolean'],
            'brand_ids' => ['array'],
            'brand_ids.*' => [
                'integer',
                Rule::exists('brands', 'id')->where('company_id', currentCompany()->id)->whereNull('deleted_at'),
            ],
        ];
    }

    /**
     * Only the Owner sets a technician's password, so only the Owner adds technicians.
     */
    public function after(): array
    {
        return [function ($validator) {
            if ($this->route('membership') === null && $this->input('role') === UserRole::Technician->value
                && ! $this->user()->hasRole(UserRole::Owner)) {
                $validator->errors()->add('role', __('team.errors.owner_sets_password'));
            }
        }];
    }

    private function existingAccount(): bool
    {
        $email = mb_strtolower(trim((string) $this->input('email')));

        return $email !== '' && User::withTrashed()->where('email', $email)->exists();
    }

    public function phone(): ?string
    {
        $phone = trim((string) $this->validated('phone', ''));

        return $phone === '' ? null : PhoneNumber::normalize($phone);
    }

    public function role(): UserRole
    {
        return UserRole::from($this->validated('role'));
    }

    /**
     * @return list<int>
     */
    public function brandIds(): array
    {
        return array_map('intval', $this->validated('brand_ids', []));
    }
}
