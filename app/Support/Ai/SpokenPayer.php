<?php

namespace App\Support\Ai;

use App\Models\Company;
use App\Models\Customer;
use App\Models\Membership;
use App\Models\User;
use App\Support\Billing\BillTo;
use App\Support\Jobs\JobPayer;
use App\Support\Locale\UnitAddress;
use App\Support\PhoneNumber;

/**
 * Who called, who pays and who goes together, read from a booking said, typed, pasted or photographed (December 23
 * task): "tenant" / "жилец", "bill to {company}" / "счёт на компанию {название}", "billing address …", "manager …",
 * "we go together with {name}" / "едем вместе с {имя}". One set of fields for quick booking, paste from message, the
 * assistant and quick edit. When the AI leaves them out (or is off) the words themselves are read. The person checks
 * the form; nothing is saved here. Must run in a tenant context.
 */
class SpokenPayer
{
    private const ADDRESS = ['line1', 'unit', 'city', 'region', 'postal_code'];

    /** Somebody else's tenant: the caller is the landlord. */
    private const MY_TENANT = '/\b(?:my|our|the|his|her) (?:tenant|renter)|\b(?:tenant|renter) (?:lives|is living)|мо[йеяю][а-яё]* (?:тенант|жил|арендатор|квартирант)/iu';

    private const TENANT = '/\b(?:tenant|renter|occupant)\b|(?<!\p{L})(?:тенант|жилец|жильца|жиличка|арендатор|квартирант)/iu';

    private const OWNER = '/\b(?:landlord|owner|homeowner)\b|(?<!\p{L})(?:лендлорд|хозя[ией]|владел[еь]ц)/iu';

    /** Where a spoken value ends: the next thing said. */
    private const END = '(?=\s*(?:[,;.\n]|$|\b(?:manager|billing address|phone|email|tenant|landlord|job (?:site )?address|address)\b|(?<!\p{L})(?:менеджер|адрес|телефон|жилец|тенант|лендлорд)))';

    /**
     * Fields added to an AI answer's schema.
     *
     * @return array<string, mixed>
     */
    public static function schema(): array
    {
        $text = ['type' => 'string'];

        return [
            'customer_role' => ['type' => 'string', 'enum' => ['owner', 'tenant', 'unknown']],
            'bill_to_kind' => ['type' => 'string', 'enum' => ['landlord', 'company', 'tenant', 'customer', 'unknown']],
            'bill_to_name' => $text,
            'bill_to_manager' => $text,
            'bill_to_phone' => $text,
            'bill_to_email' => $text,
            'bill_to_address' => [
                'type' => 'object',
                'properties' => array_fill_keys(self::ADDRESS, $text),
                'required' => self::ADDRESS,
                'additionalProperties' => false,
            ],
            'together_with' => ['type' => 'array', 'items' => $text],
        ];
    }

    public static function rules(): string
    {
        $team = implode(', ', array_column(self::team(), 'name')) ?: '(none)';

        return <<<TEXT
            Who called, who pays and who goes:
            - customer_role: "tenant" when the person booking (the customer) is a tenant living at the address ("tenant called",
              "жилец", "тенант", "арендатор"); "owner" when they are the owner or landlord ("landlord", "owner", "хозяин",
              "лендлорд"); "unknown" when the text does not say. "My tenant Anna" is said by a landlord: customer_role "owner"
              and Anna is the tenant living there. When both a tenant and a landlord are named with their own details and it is
              not the landlord who calls, the customer is the TENANT (customer_role "tenant") and the landlord goes into the
              bill_to fields (bill_to_kind "landlord"), not into the customer's fields.
            - bill_to_kind: "company" for "bill to {company}", "invoice to {company}", "счёт на компанию {название}"; "landlord"
              when the landlord pays and is named; "tenant" when the tenant pays; "customer" when the customer pays;
              "unknown" when the text does not say. bill_to_name = the company's or the landlord's name, bill_to_manager = the
              company's manager ("manager Tom", "менеджер Том"), bill_to_phone and bill_to_email = theirs; "" when not given.
              None of them ever goes into the customer's, the tenant's or the notes fields.
            - bill_to_address: the billing address ("billing address …", "адрес для счёта …"): where the invoice goes. The job
              address is where the work is done. With two addresses in the text the job address and the billing address are
              never mixed up; with one address it is the job address, unless it is called the billing address.
            - together_with: names of the workers who go on the job TOGETHER with the person speaking ("we go together with
              Alex", "едем вместе с Алексом"), each written exactly as in this list: {$team}. [] when nobody is named so.
            TEXT;
    }

    /**
     * The form's fields: the role, "Bill to" (null when the text says nothing of it) and the people going together.
     *
     * @param  array<string, mixed>  $raw
     * @return array{customer_role: string|null, bill_to: array<string, mixed>|null, together_ids: list<int>}
     */
    public static function read(array $raw, string $text, Company $company, ?User $user): array
    {
        $string = fn (mixed $value, int $max = 200) => is_string($value) && trim($value) !== '' ? mb_substr(trim($value), 0, $max) : null;

        $kind = $string($raw['bill_to_kind'] ?? null);
        $kind = in_array($kind, JobPayer::KINDS, true) ? $kind : null;
        $name = $string($raw['bill_to_name'] ?? null);
        if ($name === null && preg_match('/(?:\bbill(?:ed)?\s+to|\binvoice\s+to|сч[её]т\s+на\s+компани[юи])\s+(?!the\b|tenant\b|customer\b|landlord\b)(.+?)'.self::END.'/iu', $text, $m) === 1) {
            [$name, $kind] = [$string($m[1]), $kind ?? 'company'];
        }
        $manager = $string($raw['bill_to_manager'] ?? null)
            ?? ($name !== null && preg_match('/(?:\bmanager|(?<!\p{L})менеджер)\s*:?\s+(\p{L}[\p{L}\'-]*(?:\s+\p{Lu}[\p{L}\'-]*)?)/iu', $text, $m) === 1 ? $string($m[1]) : null);
        $phone = $string($raw['bill_to_phone'] ?? null, 32);
        $phone = $phone !== null && PhoneNumber::isPossible($phone, $company->country) ? PhoneNumber::normalize($phone, $company->country) : null;
        $email = $string($raw['bill_to_email'] ?? null, 254);
        $email = $email !== null && filter_var($email, FILTER_VALIDATE_EMAIL) ? mb_strtolower($email) : null;
        $billing = self::address(is_array($raw['bill_to_address'] ?? null) ? $raw['bill_to_address'] : []);
        $role = self::role($raw, $text);

        if ($kind === null && $name !== null) {
            $kind = $manager !== null || $role !== JobPayer::TENANT ? 'company' : 'landlord';
        }
        if ($kind === null && $billing !== null) {
            $kind = $role === JobPayer::TENANT ? 'landlord' : 'customer';
        }
        if ($kind === 'landlord' && $role !== JobPayer::TENANT) {
            // The landlord is the customer: they pay themselves.
            $kind = $name === null || $role === JobPayer::OWNER ? 'customer' : 'landlord';
        }

        $saved = $kind === 'company' && $name !== null ? self::savedCompany($name) : null;

        return [
            'customer_role' => $role,
            'bill_to' => $kind === null ? null : [
                'kind' => $kind,
                'customer_id' => $saved['customer_id'] ?? null,
                'company_name' => in_array($kind, ['landlord', 'company'], true) ? ($saved['company_name'] ?? $name ?? '') : '',
                'manager' => $kind === 'company' ? ($manager ?? $saved['manager'] ?? '') : '',
                'phone' => $phone ?? $saved['phone'] ?? '',
                'email' => $email ?? $saved['email'] ?? '',
                'billing' => $billing ?? $saved['billing'] ?? array_fill_keys(self::ADDRESS, ''),
                'same_as_site' => $billing === null && ! in_array($kind, ['landlord', 'company'], true),
            ],
            'together_ids' => self::together($raw, $text, $user),
        ];
    }

    /**
     * @param  array<string, mixed>  $raw
     */
    private static function role(array $raw, string $text): ?string
    {
        $said = $raw['customer_role'] ?? null;
        if (in_array($said, [JobPayer::OWNER, JobPayer::TENANT], true)) {
            return $said;
        }
        if (preg_match(self::MY_TENANT, $text) === 1) {
            return JobPayer::OWNER;
        }
        $tenant = preg_match(self::TENANT, $text) === 1;
        $owner = preg_match(self::OWNER, $text) === 1;
        // A tenant's own name, apart from the customer's: the customer is the landlord.
        $apart = filled($raw['tenant_name'] ?? $raw['occupant_name'] ?? null) && filled($raw['first_name'] ?? null);

        return $tenant && ! $apart ? JobPayer::TENANT : ($owner || $apart ? JobPayer::OWNER : null);
    }

    /**
     * @param  array<string, mixed>  $address
     * @return array<string, string>|null
     */
    private static function address(array $address): ?array
    {
        $values = array_map(fn (string $key) => is_string($address[$key] ?? null) ? mb_substr(trim($address[$key]), 0, 255) : '', array_combine(self::ADDRESS, self::ADDRESS));
        if ($values['line1'] === '') {
            return null;
        }
        $split = UnitAddress::correct($values['line1'], $values['unit'] ?: null, '');

        return [...$values, 'line1' => (string) $split['line1'], 'unit' => (string) $split['unit']];
    }

    /**
     * @return array<string, mixed>|null
     */
    private static function savedCompany(string $name): ?array
    {
        $company = Customer::query()->whereRaw('lower(company_name) = ?', [mb_strtolower($name)])->oldest('id')->first();

        return $company === null ? null : BillTo::payload($company);
    }

    /**
     * @param  array<string, mixed>  $raw
     * @return list<int> The person speaking first; [] when nobody goes together.
     */
    private static function together(array $raw, string $text, ?User $user): array
    {
        $names = array_filter(is_array($raw['together_with'] ?? null) ? $raw['together_with'] : [], 'is_string');
        if ($names === [] && preg_match('/(?:together with|вместе с[о]?)\s+(\p{L}+)/iu', $text, $m) === 1) {
            $names = [$m[1]];
        }

        $ids = [];
        foreach ($names as $name) {
            $name = mb_strtolower(trim($name));
            $match = collect(self::team())->first(fn (array $p) => mb_strtolower($p['name']) === $name)
                ?? collect(self::team())->first(fn (array $p) => mb_strlen($name) > 1 && str_starts_with(mb_strtolower($p['name']), $name));
            if ($match !== null) {
                $ids[] = $match['id'];
            }
        }
        if ($ids === []) {
            return [];
        }
        $me = $user !== null && in_array($user->id, array_column(self::team(), 'id'), true) ? [$user->id] : [];

        return array_values(array_unique([...$me, ...$ids]));
    }

    /**
     * @return list<array{id: int, name: string}>
     */
    private static function team(): array
    {
        return Membership::query()->assignable()->with('user')->get()
            ->filter(fn (Membership $m) => $m->user !== null)
            ->map(fn (Membership $m) => ['id' => (int) $m->user->id, 'name' => $m->user->name])->values()->all();
    }
}
